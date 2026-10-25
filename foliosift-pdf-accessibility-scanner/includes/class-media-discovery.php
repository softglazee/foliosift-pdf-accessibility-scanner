<?php
/**
 * Inventory of the PDF attachments in the Media Library.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds PDF attachments in pages of 200 IDs and records one `media` row for each.
 *
 * Each page is one unit for the scan runner: it starts after a cursor (the last attachment ID
 * handled) and returns the new cursor, so a stopped scan resumes where it was. Nothing here
 * reads a file's content; the file size comes from the attachment metadata or from stat().
 */
final class Media_Discovery {

	/**
	 * Attachments per query (blueprint section 6.2).
	 */
	const PAGE_SIZE = 200;

	/**
	 * Longest file_rel_path the column holds; a longer stored path is not recorded at all, because a cut path would point at the wrong file.
	 */
	const MAX_PATH_LENGTH = 512;

	/**
	 * Document repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * The resolved uploads folder, computed once per instance.
	 *
	 * @var string|null
	 */
	private $uploads_base = null;

	/**
	 * Sets the repository.
	 *
	 * @param Repository|null $repository Repository to write through; a new one when null.
	 */
	public function __construct( $repository = null ) {
		$this->repository = $repository instanceof Repository ? $repository : new Repository();
	}

	/**
	 * Records one page of PDF attachments with IDs above the cursor.
	 *
	 * New attachments get a row with status `queued`; known ones are updated only when a recorded
	 * fact changed, so an unchanged library writes nothing.
	 *
	 * @param int $cursor Last attachment ID handled; 0 to start.
	 * @return array{cursor: int, processed: int, inserted: int, updated: int, done: bool}
	 */
	public function discover_page( $cursor ) {
		$cursor = absint( $cursor );
		$ids    = $this->pdf_attachment_ids( $cursor );
		$result = array(
			'cursor'    => $cursor,
			'processed' => count( $ids ),
			'inserted'  => 0,
			'updated'   => 0,
			'done'      => count( $ids ) < self::PAGE_SIZE,
		);
		if ( empty( $ids ) ) {
			return $result;
		}

		// Loads the page's posts and their meta in two queries, so the per-attachment calls below hit the cache.
		get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'any',
				'post__in'               => $ids,
				'posts_per_page'         => count( $ids ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		$known = $this->repository->get_by_attachments( $ids );

		foreach ( $ids as $id ) {
			$facts = $this->facts( $id );
			if ( null === $facts ) {
				continue;
			}

			if ( ! isset( $known[ $id ] ) ) {
				$facts['source']         = 'media';
				$facts['url_hash']       = Repository::attachment_key( $id );
				$facts['first_seen_gmt'] = current_time( 'mysql', true );
				if ( false !== $this->repository->upsert( $facts ) ) {
					++$result['inserted'];
				}
			} elseif ( self::changed( $known[ $id ], $facts ) ) {
				if ( false !== $this->repository->upsert( $facts ) ) {
					++$result['updated'];
				}
			}
		}

		$result['cursor'] = (int) end( $ids );
		return $result;
	}

	/**
	 * Marks one page of media rows whose attachment no longer exists as `missing`.
	 *
	 * @param int $cursor Last document ID examined; 0 to start.
	 * @return array{cursor: int, marked: int, done: bool}
	 */
	public function mark_missing_page( $cursor ) {
		$page = $this->repository->find_orphaned_media( absint( $cursor ), self::PAGE_SIZE );

		return array(
			'cursor' => $page['last_id'],
			'marked' => $this->repository->mark_missing( $page['ids'] ),
			'done'   => $page['examined'] < self::PAGE_SIZE,
		);
	}

	/**
	 * Runs both passes to the end without a time budget, for WP-CLI and tests.
	 *
	 * The scan runner calls discover_page() and mark_missing_page() itself, one unit per call.
	 *
	 * @return array{found: int, inserted: int, updated: int, missing: int}
	 */
	public function run() {
		$totals = array(
			'found'    => 0,
			'inserted' => 0,
			'updated'  => 0,
			'missing'  => 0,
		);

		$cursor = 0;
		do {
			$page                = $this->discover_page( $cursor );
			$cursor              = $page['cursor'];
			$totals['found']    += $page['processed'];
			$totals['inserted'] += $page['inserted'];
			$totals['updated']  += $page['updated'];
		} while ( ! $page['done'] );

		$cursor = 0;
		do {
			$page               = $this->mark_missing_page( $cursor );
			$cursor             = $page['cursor'];
			$totals['missing'] += $page['marked'];
		} while ( ! $page['done'] );

		return $totals;
	}

	/**
	 * IDs of PDF attachments after the cursor, in ID order. Trashed attachments are left out.
	 *
	 * WP_Query has no "ID greater than" argument, and an offset would skip or repeat rows while
	 * attachments are added during a scan, so the page is read by ID range directly.
	 *
	 * @param int $cursor Last attachment ID handled.
	 * @return int[]
	 */
	private function pdf_attachment_ids( $cursor ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cursor paging by ID range; a cached page would hide new uploads.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type = %s AND post_mime_type = %s AND post_status <> %s AND ID > %d ORDER BY ID ASC LIMIT %d',
				$wpdb->posts,
				'attachment',
				'application/pdf',
				'trash',
				$cursor,
				self::PAGE_SIZE
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The facts recorded for one attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	private function facts( $id ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$relative = get_post_meta( $id, '_wp_attached_file', true );
		$relative = is_string( $relative ) && '' !== $relative && strlen( $relative ) <= self::MAX_PATH_LENGTH ? $relative : null;
		$url      = wp_get_attachment_url( $id );
		$uploaded = '0000-00-00 00:00:00' === $post->post_date_gmt ? null : $post->post_date_gmt;

		return array(
			'attachment_id' => $id,
			'url'           => is_string( $url ) ? $url : '',
			'file_rel_path' => $relative,
			'file_size'     => $this->file_size( $id, $relative ),
			'uploaded_gmt'  => $uploaded,
		);
	}

	/**
	 * The file size in bytes: from the attachment metadata (WordPress 6.0+ stores it), otherwise
	 * from stat() on the file, but only for a .pdf file inside the uploads folder.
	 *
	 * @param int         $id       Attachment ID.
	 * @param string|null $relative Path relative to the uploads folder.
	 * @return int|null
	 */
	private function file_size( $id, $relative ) {
		$meta = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) && isset( $meta['filesize'] ) && is_numeric( $meta['filesize'] ) && (int) $meta['filesize'] > 0 ) {
			return (int) $meta['filesize'];
		}

		if ( null === $relative || 'pdf' !== strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ) ) {
			return null;
		}

		$base = $this->uploads_base();
		if ( '' === $base ) {
			return null;
		}
		$path = realpath( path_join( $base, $relative ) );
		if ( false === $path ) {
			return null;
		}
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, trailingslashit( $base ) ) || ! is_file( $path ) ) {
			return null;
		}

		$size = filesize( $path );
		return false === $size ? null : (int) $size;
	}

	/**
	 * The resolved uploads folder, or '' when it cannot be resolved.
	 *
	 * @return string
	 */
	private function uploads_base() {
		if ( null === $this->uploads_base ) {
			$uploads            = wp_upload_dir( null, false );
			$base               = empty( $uploads['error'] ) ? realpath( $uploads['basedir'] ) : false;
			$this->uploads_base = false === $base ? '' : untrailingslashit( wp_normalize_path( $base ) );
		}
		return $this->uploads_base;
	}

	/**
	 * Whether any recorded fact differs from the stored row.
	 *
	 * @param array<string, string|null> $row   Stored row.
	 * @param array<string, mixed>       $facts Current facts.
	 * @return bool
	 */
	private static function changed( array $row, array $facts ) {
		foreach ( $facts as $column => $value ) {
			$stored = array_key_exists( $column, $row ) ? $row[ $column ] : null;
			if ( null === $value || null === $stored ) {
				if ( $value !== $stored ) {
					return true;
				}
				continue;
			}
			if ( (string) $value !== (string) $stored ) {
				return true;
			}
		}
		return false;
	}
}
