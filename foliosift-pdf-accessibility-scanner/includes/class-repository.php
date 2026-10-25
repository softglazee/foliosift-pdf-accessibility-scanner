<?php
/**
 * Reads and writes the documents table.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every query on the documents table goes through this class.
 *
 * Rows change on every scan batch, so nothing here is cached: a cached row could be stale by
 * the next batch, and the table is ours alone (blueprint section 10.2).
 */
final class Repository {

	/**
	 * Columns written with %d. Every other column is written with %s.
	 */
	const INT_COLUMNS = array(
		'attachment_id',
		'file_size',
		'file_mtime',
		'scan_attempts',
		'signals_version',
		'page_count',
		'is_tagged',
		'has_struct_tree',
		'is_marked',
		'display_doc_title',
		'text_sample_chars',
		'likely_scanned',
		'has_forms',
		'is_encrypted',
		'parse_ms',
		'parse_peak_mb',
		'usage_active',
		'usage_total',
		'priority_score',
		'assignee',
		'updated_by',
	);

	/**
	 * Columns a caller may write. `id` is never written; `first_seen_gmt` only on insert.
	 */
	const COLUMNS = array(
		'attachment_id',
		'url_hash',
		'url',
		'source',
		'file_rel_path',
		'file_size',
		'file_mtime',
		'file_sha1',
		'uploaded_gmt',
		'first_seen_gmt',
		'content_changed_gmt',
		'posted_override_gmt',
		'scan_status',
		'scan_error',
		'scan_attempts',
		'claimed_gmt',
		'scanned_gmt',
		'signals_version',
		'pdf_version',
		'page_count',
		'is_tagged',
		'has_struct_tree',
		'is_marked',
		'title',
		'title_source',
		'display_doc_title',
		'lang',
		'text_layer',
		'text_sample_chars',
		'likely_scanned',
		'has_forms',
		'is_encrypted',
		'pdfua_part',
		'pdf_created_gmt',
		'pdf_modified_gmt',
		'producer',
		'parse_ms',
		'parse_peak_mb',
		'usage_active',
		'usage_total',
		'answer_in_use',
		'answer_reference_only',
		'answer_unaltered',
		'answer_paper_original',
		'suggestion',
		'suggestion_basis',
		'suggestion_reasons',
		'priority_score',
		'triage',
		'triage_basis',
		'workflow_status',
		'assignee',
		'updated_by',
		'updated_gmt',
	);

	/**
	 * Full name of the documents table on the current site.
	 *
	 * @return string
	 */
	public function table_name() {
		return Installer::table_name( 'documents' );
	}

	/**
	 * The url_hash of a Media Library row.
	 *
	 * A media row is identified by its attachment, not by its URL: the URL changes when the site
	 * moves, and two attachments can point at one file. Keying the hash on the attachment ID keeps
	 * url_hash unique without a URL comparison; linked rows hash their normalised URL instead.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string 40 hex characters.
	 */
	public static function attachment_key( $attachment_id ) {
		return sha1( 'attachment:' . absint( $attachment_id ) );
	}

	/**
	 * Inserts a document row or updates the existing one.
	 *
	 * The row is found by attachment_id when $data has a positive one, otherwise by url_hash.
	 * Keys that are not columns are ignored. first_seen_gmt is written only when the row is new.
	 * A new row without url_hash gets the attachment key; without first_seen_gmt it gets the
	 * current time (UTC).
	 *
	 * @param array<string, mixed> $data Column values.
	 * @return int|false The document ID, or false when $data has no usable key or the write failed.
	 */
	public function upsert( array $data ) {
		$data          = array_intersect_key( $data, array_flip( self::COLUMNS ) );
		$attachment_id = isset( $data['attachment_id'] ) ? absint( $data['attachment_id'] ) : 0;

		if ( $attachment_id > 0 ) {
			$data['attachment_id'] = $attachment_id;
			$existing              = $this->get_by_attachment( $attachment_id );
		} elseif ( isset( $data['url_hash'] ) && self::is_hash( $data['url_hash'] ) ) {
			unset( $data['attachment_id'] );
			$existing = $this->get_by_url_hash( $data['url_hash'] );
		} else {
			return false;
		}

		if ( null !== $existing ) {
			unset( $data['first_seen_gmt'] );
			return $this->update( (int) $existing['id'], $data ) ? (int) $existing['id'] : false;
		}

		if ( ! isset( $data['url_hash'] ) ) {
			$data['url_hash'] = self::attachment_key( $attachment_id );
		}
		if ( ! self::is_hash( $data['url_hash'] ) ) {
			return false;
		}
		if ( ! isset( $data['url'] ) ) {
			$data['url'] = '';
		}
		if ( empty( $data['first_seen_gmt'] ) ) {
			$data['first_seen_gmt'] = current_time( 'mysql', true );
		}

		$id = $this->insert( $data );
		if ( false !== $id ) {
			return $id;
		}

		// Another request inserted the same document between the lookup and the insert.
		$existing = $attachment_id > 0 ? $this->get_by_attachment( $attachment_id ) : $this->get_by_url_hash( $data['url_hash'] );
		if ( null === $existing ) {
			return false;
		}
		unset( $data['first_seen_gmt'] );
		return $this->update( (int) $existing['id'], $data ) ? (int) $existing['id'] : false;
	}

	/**
	 * One document row.
	 *
	 * @param int $id Document ID.
	 * @return array<string, string|null>|null
	 */
	public function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table_name(), absint( $id ) ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The row of one attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, string|null>|null
	 */
	public function get_by_attachment( $attachment_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attachment_id = %d', $this->table_name(), absint( $attachment_id ) ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The row with one url_hash.
	 *
	 * @param string $url_hash 40 hex characters.
	 * @return array<string, string|null>|null
	 */
	public function get_by_url_hash( $url_hash ) {
		global $wpdb;

		if ( ! self::is_hash( $url_hash ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url_hash = %s', $this->table_name(), $url_hash ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The rows of several attachments, for one page of discovery.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @return array<int, array<string, string|null>> Rows keyed by attachment ID.
	 */
	public function get_by_attachments( array $attachment_ids ) {
		global $wpdb;

		$attachment_ids = array_values( array_unique( array_filter( array_map( 'absint', $attachment_ids ) ) ) );
		if ( empty( $attachment_ids ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE attachment_id IN (' . implode( ', ', array_fill( 0, count( $attachment_ids ), '%d' ) ) . ')',
				array_merge( array( $this->table_name() ), $attachment_ids )
			),
			ARRAY_A
		);

		$by_attachment = array();
		foreach ( (array) $rows as $row ) {
			$by_attachment[ (int) $row['attachment_id'] ] = $row;
		}
		return $by_attachment;
	}

	/**
	 * Media rows not yet marked missing whose attachment post no longer exists, one page at a time.
	 *
	 * @param int $after_id Only rows with a larger ID (the cursor).
	 * @param int $limit    Rows to examine.
	 * @return array{ids: int[], last_id: int, examined: int} IDs of orphaned rows, the last row ID examined, and how many rows were examined.
	 */
	public function find_orphaned_media( $after_id, $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table joined to posts; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.id, p.ID AS post_id FROM %i AS d LEFT JOIN %i AS p ON p.ID = d.attachment_id AND p.post_type = %s WHERE d.source = %s AND d.scan_status <> %s AND d.id > %d ORDER BY d.id ASC LIMIT %d',
				$this->table_name(),
				$wpdb->posts,
				'attachment',
				'media',
				'missing',
				absint( $after_id ),
				max( 1, absint( $limit ) )
			),
			ARRAY_A
		);

		$ids     = array();
		$last_id = absint( $after_id );
		foreach ( (array) $rows as $row ) {
			$last_id = (int) $row['id'];
			if ( null === $row['post_id'] ) {
				$ids[] = $last_id;
			}
		}

		return array(
			'ids'      => $ids,
			'last_id'  => $last_id,
			'examined' => count( (array) $rows ),
		);
	}

	/**
	 * Marks rows as `missing`. The rows, their signals and their history are kept.
	 *
	 * @param int[] $ids Document IDs.
	 * @return int Rows changed.
	 */
	public function mark_missing( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET scan_status = %s WHERE scan_status <> %s AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $this->table_name(), 'missing', 'missing' ), $ids )
			)
		);

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Row counts grouped by source and scan status, both sorted by name.
	 *
	 * @return array<string, array<string, int>> source => scan_status => count.
	 */
	public function counts() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the counts change every batch.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source, scan_status, COUNT(*) AS total FROM %i GROUP BY source, scan_status', $this->table_name() ), ARRAY_A );

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['source'] ][ (string) $row['scan_status'] ] = (int) $row['total'];
		}
		ksort( $counts );
		foreach ( $counts as $source => $by_status ) {
			ksort( $by_status );
			$counts[ $source ] = $by_status;
		}
		return $counts;
	}

	/**
	 * Inserts one row.
	 *
	 * @param array<string, mixed> $data Column values (already limited to COLUMNS).
	 * @return int|false New ID.
	 */
	private function insert( array $data ) {
		global $wpdb;

		// A unique-key race is handled by the caller; the database error it causes is expected.
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table; wpdb::insert() prepares every value with its format.
		$inserted = $wpdb->insert( $this->table_name(), $data, self::formats( $data ) );
		$wpdb->suppress_errors( $suppress );

		return $inserted ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Updates one row.
	 *
	 * @param int                  $id   Document ID.
	 * @param array<string, mixed> $data Column values (already limited to COLUMNS).
	 * @return bool
	 */
	private function update( $id, array $data ) {
		global $wpdb;

		if ( empty( $data ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; wpdb::update() prepares every value with its format.
		$updated = $wpdb->update( $this->table_name(), $data, array( 'id' => $id ), self::formats( $data ), array( '%d' ) );

		return false !== $updated;
	}

	/**
	 * The wpdb format of each value: %d for integer columns, %s for the rest. wpdb writes NULL for null values.
	 *
	 * @param array<string, mixed> $data Column values.
	 * @return string[]
	 */
	private static function formats( array $data ) {
		$formats = array();
		foreach ( array_keys( $data ) as $column ) {
			$formats[] = in_array( $column, self::INT_COLUMNS, true ) ? '%d' : '%s';
		}
		return $formats;
	}

	/**
	 * Whether a value is a SHA-1 in lower-case hex.
	 *
	 * @param mixed $value Value to test.
	 * @return bool
	 */
	private static function is_hash( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{40}$/', $value );
	}
}
