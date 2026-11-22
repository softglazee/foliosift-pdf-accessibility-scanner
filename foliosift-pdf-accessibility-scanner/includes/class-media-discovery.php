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
 * reads a file's content: size and modification time come from stat() of the file inside
 * uploads (Upload_Path), or the size from the attachment metadata when there is no such file.
 *
 * Change detection (blueprint section 5.7): a row whose file moved, changed size or changed
 * modification time since it was read is queued again, here on a full scan and through the
 * wp_update_attachment_metadata filter when another tool replaces the file.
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
	 * Statuses of rows that were read; a changed file in one of them is queued again.
	 */
	const FINISHED = array( 'analysed', 'corrupt', 'encrypted', 'not_pdf', 'too_large', 'failed', 'missing', 'outside_uploads' );

	/**
	 * Document repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Attachments (and missing-pass rows) per unit; PAGE_SIZE unless a test asks for smaller units.
	 *
	 * @var int
	 */
	private $page_size;

	/**
	 * Sets the repository and the unit size.
	 *
	 * @param Repository|null $repository Repository to write through; a new one when null.
	 * @param int             $page_size  Attachments per unit, 1 to PAGE_SIZE.
	 */
	public function __construct( $repository = null, $page_size = self::PAGE_SIZE ) {
		$this->repository = $repository instanceof Repository ? $repository : new Repository();
		$this->page_size  = min( self::PAGE_SIZE, max( 1, absint( $page_size ) ) );
	}

	/**
	 * Hooks the upload handler. It runs on every request type, because PDFs also arrive through
	 * the REST media endpoint and WP-CLI.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ) );
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_update_metadata' ), 10, 2 );
	}

	/**
	 * A new PDF upload is listed at once as `queued`, and its analysis is scheduled a minute
	 * later (blueprint section 5.7) so the upload itself never waits for it.
	 *
	 * @param int $attachment_id New attachment ID.
	 * @return void
	 */
	public static function on_add_attachment( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return;
		}

		// A site of a network-activated install may get its first upload before its first admin
		// request; a site where the plugin is not active (a site being created from another
		// site's request) is left alone, as the content-save hooks leave it.
		if ( ! Installer::ready() ) {
			return;
		}

		$document_id = ( new self() )->record_attachment( $attachment_id );
		if ( false === $document_id ) {
			return;
		}
		Scan_Status::clear_totals();

		if ( ! Settings::get( 'auto_analyse_uploads' ) ) {
			return;
		}
		self::schedule_analysis( (int) $document_id );
	}

	/**
	 * Pass-through filter of wp_update_attachment_metadata: a PDF whose file another tool
	 * replaced (its path, size or modification time changed since it was read) is queued again
	 * and its analysis scheduled. The metadata is returned unchanged.
	 *
	 * @param mixed $data          New attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function on_update_metadata( $data, $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id || 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return $data;
		}
		if ( SOFTGLAZE_PDFT_DB_VERSION !== get_option( Installer::VERSION_OPTION ) ) {
			return $data;
		}

		$discovery = new self();
		$row       = $discovery->repository->get_by_attachment( $attachment_id );
		$facts     = $discovery->facts( $attachment_id );
		if ( null === $row || null === $facts || ! in_array( $row['scan_status'], self::FINISHED, true ) || ! self::file_changed( $row, $facts ) ) {
			return $data;
		}

		$facts['scan_status']   = 'queued';
		$facts['scan_attempts'] = 0;
		if ( false !== $discovery->repository->upsert( $facts ) ) {
			Scan_Status::clear_totals();
			if ( Settings::get( 'auto_analyse_uploads' ) ) {
				self::schedule_analysis( (int) $row['id'] );
			}
		}
		return $data;
	}

	/**
	 * Schedules the analysis of one document a minute from now, unless it is already scheduled.
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	private static function schedule_analysis( $document_id ) {
		$args = array( $document_id );
		if ( false === wp_next_scheduled( Queue_Runner::ANALYSE_NEW_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 60, Queue_Runner::ANALYSE_NEW_HOOK, $args );
		}
	}

	/**
	 * Records one PDF attachment: a new row is `queued`; a known row gets its facts updated and
	 * keeps its scan status.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int|false Document ID.
	 */
	public function record_attachment( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		$facts         = $this->facts( $attachment_id );
		if ( null === $facts ) {
			return false;
		}

		if ( null === $this->repository->get_by_attachment( $attachment_id ) ) {
			$facts['source']         = 'media';
			$facts['scan_status']    = 'queued';
			$facts['url_hash']       = Repository::attachment_key( $attachment_id );
			$facts['first_seen_gmt'] = current_time( 'mysql', true );
		}

		return $this->repository->upsert( $facts );
	}

	/**
	 * How many PDF attachments discovery will page through, for the progress bar.
	 *
	 * @return int
	 */
	public function count_pdf_attachments() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the same ID-range condition as the discovery pages; read once per scan start.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_mime_type = %s AND post_status <> %s',
				$wpdb->posts,
				'attachment',
				'application/pdf',
				'trash'
			)
		);

		return absint( $count );
	}

	/**
	 * Records one page of PDF attachments with IDs above the cursor.
	 *
	 * New attachments get a row with status `queued`; known ones are updated only when a recorded
	 * fact changed, so an unchanged library writes nothing. A known row that was read before and
	 * whose file changed is queued again.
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
			'done'      => count( $ids ) < $this->page_size,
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
				if ( in_array( $known[ $id ]['scan_status'], self::FINISHED, true ) && self::file_changed( $known[ $id ], $facts ) ) {
					$facts['scan_status']   = 'queued';
					$facts['scan_attempts'] = 0;
				}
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
		$page = $this->repository->find_orphaned_media( absint( $cursor ), $this->page_size );

		return array(
			'cursor' => $page['last_id'],
			'marked' => $this->repository->mark_missing( $page['ids'] ),
			'done'   => $page['examined'] < $this->page_size,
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
				$this->page_size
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
		$file     = $this->file_stat( $id, $relative );

		return array(
			'attachment_id' => $id,
			'url'           => is_string( $url ) ? $url : '',
			'file_rel_path' => $relative,
			'file_size'     => $file['size'],
			'file_mtime'    => $file['mtime'],
			'uploaded_gmt'  => $uploaded,
		);
	}

	/**
	 * Size and modification time of the attachment's file: from stat() when Upload_Path finds a
	 * readable .pdf inside uploads, otherwise the size from the attachment metadata (WordPress
	 * 6.0+ stores it) and no time.
	 *
	 * @param int         $id       Attachment ID.
	 * @param string|null $relative Path relative to the uploads folder.
	 * @return array{size: int|null, mtime: int|null}
	 */
	private function file_stat( $id, $relative ) {
		$located = null === $relative ? array( 'path' => null ) : Upload_Path::resolve( $relative );
		if ( null !== $located['path'] ) {
			clearstatcache( true, $located['path'] );
			$size  = filesize( $located['path'] );
			$mtime = filemtime( $located['path'] );
			return array(
				'size'  => false === $size ? null : (int) $size,
				'mtime' => false === $mtime ? null : (int) $mtime,
			);
		}

		$meta = wp_get_attachment_metadata( $id );
		$size = is_array( $meta ) && isset( $meta['filesize'] ) && is_numeric( $meta['filesize'] ) && (int) $meta['filesize'] > 0 ? (int) $meta['filesize'] : null;
		return array(
			'size'  => $size,
			'mtime' => null,
		);
	}

	/**
	 * Whether the file of a row that was read is no longer the file that was read: another path,
	 * another size or another modification time, or a missing file that is back.
	 *
	 * @param array<string, string|null> $row   Stored row.
	 * @param array<string, mixed>       $facts Current facts.
	 * @return bool
	 */
	private static function file_changed( array $row, array $facts ) {
		if ( (string) $row['file_rel_path'] !== (string) $facts['file_rel_path'] ) {
			return true;
		}
		foreach ( array( 'file_size', 'file_mtime' ) as $column ) {
			if ( null !== $facts[ $column ] && null !== $row[ $column ] && (string) $facts[ $column ] !== (string) $row[ $column ] ) {
				return true;
			}
		}
		return 'missing' === $row['scan_status'] && null !== $facts['file_mtime'];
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
