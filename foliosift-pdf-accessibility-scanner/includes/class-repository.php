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
	 * Sources whose files are read on this server: attachments, and files inside uploads that
	 * content links to. outside_uploads and external rows are listed, never read.
	 */
	const READ_SOURCES = array( 'media', 'linked_local' );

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
	 * Updates columns of one row. Keys that are not columns are ignored.
	 *
	 * @param int                  $id   Document ID.
	 * @param array<string, mixed> $data Column values.
	 * @return bool
	 */
	public function save( $id, array $data ) {
		return $this->update( absint( $id ), array_intersect_key( $data, array_flip( self::COLUMNS ) ) );
	}

	/**
	 * Claims a row for one parse: `scanning`, the claim time and one more attempt, but only
	 * while the row is still waiting, so a row can never be claimed twice.
	 *
	 * @param int    $id  Document ID.
	 * @param string $now Claim time, MySQL format, UTC.
	 * @return bool Whether this call claimed it.
	 */
	public function claim( $id, $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the claim must be one conditional statement.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET scan_status = %s, claimed_gmt = %s, scan_attempts = scan_attempts + 1 WHERE id = %d AND scan_status IN (%s, %s)', $this->table_name(), 'scanning', $now, absint( $id ), 'queued', 'deferred_memory' ) );

		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Rows of the sources that are read, in the given statuses, after a document ID, in ID order.
	 *
	 * @param int      $after_id Only rows with a larger ID (the cursor).
	 * @param int      $limit    Most rows.
	 * @param string[] $statuses Scan statuses.
	 * @return array<int, array<string, string|null>>
	 */
	public function rows_after( $after_id, $limit, array $statuses ) {
		global $wpdb;

		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		if ( empty( $statuses ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE source IN (%s, %s) AND id > %d AND scan_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY id ASC LIMIT %d',
				array_merge( array( $this->table_name() ), self::READ_SOURCES, array( absint( $after_id ) ), $statuses, array( max( 1, absint( $limit ) ) ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Queues documents for another read (the Re-analyse bulk action): only rows of the sources
	 * that are read on this server, and not while they are being read or after their file is
	 * gone. Attempts start again from 0, so a file that stopped the worker twice gets two more.
	 *
	 * @param int[] $ids Document IDs.
	 * @return int Rows changed.
	 */
	public function requeue( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one conditional statement for the selection.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET scan_status = %s, scan_attempts = 0, scan_error = NULL, claimed_gmt = NULL WHERE source IN (%s, %s) AND scan_status NOT IN (%s, %s) AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $this->table_name(), 'queued' ), self::READ_SOURCES, array( 'scanning', 'missing' ), $ids )
			)
		);

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Source and scan status of the given documents.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, array{source: string, scan_status: string}> Keyed by document ID, in ID order.
	 */
	public function statuses( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, source, scan_status FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id ASC',
				array_merge( array( $this->table_name() ), $ids )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'source'      => (string) $row['source'],
				'scan_status' => (string) $row['scan_status'],
			);
		}
		return $out;
	}

	/**
	 * How many of the given documents exist, and how many of them are waiting to be read.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array{found: int, queued: int}
	 */
	public function count_selected( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array(
				'found'  => 0,
				'queued' => 0,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS found, SUM(scan_status = %s) AS queued FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( 'queued', $this->table_name() ), $ids )
			),
			ARRAY_A
		);

		return array(
			'found'  => is_array( $row ) ? absint( $row['found'] ) : 0,
			'queued' => is_array( $row ) ? absint( $row['queued'] ) : 0,
		);
	}

	/**
	 * Rows in the given statuses.
	 *
	 * @param string[] $statuses Scan statuses.
	 * @return int
	 */
	public function count_statuses( array $statuses ) {
		global $wpdb;

		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		if ( empty( $statuses ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the counts change every batch.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE scan_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')',
				array_merge( array( $this->table_name() ), $statuses )
			)
		);

		return absint( $count );
	}

	/**
	 * Requeues the rows read with an older signal set (blueprint section 5.7). Rows that
	 * stopped the worker twice (`failed`) are left for staff to re-analyse.
	 *
	 * @param int $version Current signals version.
	 * @return int Rows requeued.
	 */
	public function requeue_old_signals( $version ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one statement for the whole table.
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET scan_status = %s, scan_attempts = 0 WHERE source IN (%s, %s) AND signals_version < %d AND scan_status IN (%s, %s, %s, %s, %s)', $this->table_name(), 'queued', 'media', 'linked_local', absint( $version ), 'analysed', 'corrupt', 'encrypted', 'not_pdf', 'too_large' ) );

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Ends the claims older than $cutoff: a row with fewer than $max_attempts attempts goes back
	 * to `queued`, the others become `failed`. The reason of both is `stopped`.
	 *
	 * @param string $cutoff       Claims before this time are stale, MySQL format, UTC.
	 * @param int    $max_attempts Attempts after which a stop is final.
	 * @param string $now          Current time, MySQL format, UTC.
	 * @param int    $version      Current signals version, written on failed rows.
	 * @return array{requeued: int, failed: int}
	 */
	public function recover_stale( $cutoff, $max_attempts, $now, $version ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; stale claims are ended in one statement each.
		$failed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET scan_status = %s, scan_error = %s, claimed_gmt = NULL, scanned_gmt = %s, signals_version = %d WHERE scan_status = %s AND ( claimed_gmt IS NULL OR claimed_gmt < %s ) AND scan_attempts >= %d', $this->table_name(), 'failed', 'stopped', $now, absint( $version ), 'scanning', $cutoff, absint( $max_attempts ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; stale claims are ended in one statement each.
		$requeued = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET scan_status = %s, scan_error = %s, claimed_gmt = NULL WHERE scan_status = %s AND ( claimed_gmt IS NULL OR claimed_gmt < %s ) AND scan_attempts < %d', $this->table_name(), 'queued', 'stopped', 'scanning', $cutoff, absint( $max_attempts ) ) );

		return array(
			'requeued' => is_int( $requeued ) ? $requeued : 0,
			'failed'   => is_int( $failed ) ? $failed : 0,
		);
	}

	/**
	 * Counts for the Overview signal card, in one query.
	 *
	 * @param string[] $unreadable Statuses counted as "could not be read".
	 * @return array<string, int>
	 */
	public function signal_counts( array $unreadable ) {
		global $wpdb;

		$unreadable = array_values( array_filter( array_map( 'sanitize_key', $unreadable ) ) );
		$keys       = array( 'analysed', 'tagged', 'partly_tagged', 'untagged', 'likely_scanned', 'missing_title', 'missing_language', 'forms', 'encrypted', 'unreadable' );
		if ( empty( $unreadable ) ) {
			$unreadable = array( 'failed' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the counts change every batch.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT SUM(scan_status = %s) AS analysed, SUM(scan_status = %s AND is_tagged = 1) AS tagged, SUM(scan_status = %s AND is_tagged = 2) AS partly_tagged, SUM(scan_status = %s AND is_tagged = 0) AS untagged, SUM(scan_status = %s AND likely_scanned = 1) AS likely_scanned, SUM(scan_status = %s AND title IS NULL) AS missing_title, SUM(scan_status = %s AND lang IS NULL) AS missing_language, SUM(scan_status = %s AND has_forms = 1) AS forms, SUM(scan_status = %s) AS encrypted, SUM(scan_status IN (' . implode( ', ', array_fill( 0, count( $unreadable ), '%s' ) ) . ')) AS unreadable FROM %i',
				array_merge( array_fill( 0, 8, 'analysed' ), array( 'encrypted' ), $unreadable, array( $this->table_name() ) )
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( $keys as $key ) {
			$counts[ $key ] = is_array( $row ) && isset( $row[ $key ] ) ? absint( $row[ $key ] ) : 0;
		}
		return $counts;
	}

	/**
	 * How the documents not marked missing are used (blueprint section 7.5): linked from a
	 * published place outside the archive area; linked only from drafts, private pages, the
	 * archive area or inactive widgets; not linked from anywhere found.
	 *
	 * @return array{active: int, inactive_only: int, none: int}
	 */
	public function usage_counts() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the counts change every batch.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(usage_active > 0) AS active, SUM(usage_active = 0 AND usage_total > 0) AS inactive_only, SUM(usage_total = 0) AS unlinked FROM %i WHERE scan_status <> %s', $this->table_name(), 'missing' ), ARRAY_A );

		return array(
			'active'        => is_array( $row ) ? absint( $row['active'] ) : 0,
			'inactive_only' => is_array( $row ) ? absint( $row['inactive_only'] ) : 0,
			'none'          => is_array( $row ) ? absint( $row['unlinked'] ) : 0,
		);
	}

	/**
	 * Rows per suggestion and per staff decision, for the Overview breakdown. Every row counts,
	 * as in the Documents list the breakdown links to.
	 *
	 * @return array{suggestions: array<string, int>, decisions: array<string, int>} `none` counts rows without a suggestion yet.
	 */
	public function triage_counts() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the counts change with every staff change and batch.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT suggestion, triage, COUNT(*) AS total FROM %i GROUP BY suggestion, triage', $this->table_name() ), ARRAY_A );

		$counts = array(
			'suggestions' => array_fill_keys( array_merge( Classifier::SUGGESTIONS, array( 'none' ) ), 0 ),
			'decisions'   => array_fill_keys( Triage::DECISIONS, 0 ),
		);
		foreach ( (array) $rows as $row ) {
			$suggestion = null === $row['suggestion'] ? 'none' : (string) $row['suggestion'];
			if ( isset( $counts['suggestions'][ $suggestion ] ) ) {
				$counts['suggestions'][ $suggestion ] += (int) $row['total'];
			}
			if ( isset( $counts['decisions'][ (string) $row['triage'] ] ) ) {
				$counts['decisions'][ (string) $row['triage'] ] += (int) $row['total'];
			}
		}
		return $counts;
	}

	/**
	 * Rows per analysis status, suggestion (`none` before one is worked out), staff decision and
	 * staff status, in one query; only values that occur, sorted by name (WP-CLI `status`).
	 *
	 * @return array{analysis: array<string, int>, suggestion: array<string, int>, decision: array<string, int>, workflow: array<string, int>}
	 */
	public function group_counts() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the counts change every batch.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT scan_status, suggestion, triage, workflow_status, COUNT(*) AS total FROM %i GROUP BY scan_status, suggestion, triage, workflow_status', $this->table_name() ), ARRAY_A );

		$counts  = array(
			'analysis'   => array(),
			'suggestion' => array(),
			'decision'   => array(),
			'workflow'   => array(),
		);
		$columns = array(
			'analysis'   => 'scan_status',
			'suggestion' => 'suggestion',
			'decision'   => 'triage',
			'workflow'   => 'workflow_status',
		);
		foreach ( (array) $rows as $row ) {
			foreach ( $columns as $group => $column ) {
				$value                      = null === $row[ $column ] ? 'none' : (string) $row[ $column ];
				$counts[ $group ][ $value ] = ( isset( $counts[ $group ][ $value ] ) ? $counts[ $group ][ $value ] : 0 ) + (int) $row['total'];
			}
		}
		foreach ( $counts as $group => $values ) {
			ksort( $values );
			$counts[ $group ] = $values;
		}
		return $counts;
	}

	/**
	 * The rows with the highest priority score (blueprint section 11.2, "Highest priority").
	 *
	 * @param int $limit Most rows.
	 * @return array<int, array<string, string|null>>
	 */
	public function highest_priority( $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; scores change with every recompute.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, attachment_id, url, source, file_rel_path, suggestion, suggestion_basis, priority_score, triage, triage_basis FROM %i WHERE priority_score IS NOT NULL ORDER BY priority_score DESC, id ASC LIMIT %d', $this->table_name(), max( 1, absint( $limit ) ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The first rows in the given statuses, for the "could not be read" list.
	 *
	 * @param string[] $statuses Scan statuses.
	 * @param int      $limit    Most rows.
	 * @return array<int, array<string, string|null>>
	 */
	public function rows_in_statuses( array $statuses, $limit ) {
		global $wpdb;

		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		if ( empty( $statuses ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, attachment_id, url, file_rel_path, scan_status, scan_error FROM %i WHERE scan_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY id ASC LIMIT %d',
				array_merge( array( $this->table_name() ), $statuses, array( max( 1, absint( $limit ) ) ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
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
