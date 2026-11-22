<?php
/**
 * The Documents list's view state and the query behind it.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters, search, sort and paging of the documents table (blueprint section 11.3).
 *
 * Every value is allow-listed in sanitize() and reaches the database only as a bound value of
 * one fixed prepared statement: each filter is written as `( %s = '' OR condition )` or as
 * `CASE %s WHEN '' THEN 1 WHEN 'value' THEN condition ... END`, and the sort as
 * `CASE %s WHEN 'column_desc' THEN column END DESC`, so no SQL text is ever assembled from
 * request data and the statement has the same shape for every view. That statement returns
 * the matching IDs in order (so the WHERE clause exists once, for the count and the page);
 * the page's rows are then read by ID.
 */
final class Document_Query {

	/**
	 * View-state keys, in the order they appear in URLs.
	 */
	const KEYS = array( 'signal', 'source', 'scan_status', 'used', 'suggestion', 'decision', 'workflow', 'assignee', 'differs', 'cutoff', 'posted_from', 'posted_to', 's', 'orderby', 'order', 'paged' );

	/**
	 * Keys that filter the list (every key but the sort and the page).
	 */
	const FILTER_KEYS = array( 'signal', 'source', 'scan_status', 'used', 'suggestion', 'decision', 'workflow', 'assignee', 'differs', 'cutoff', 'posted_from', 'posted_to', 's' );

	/**
	 * Suggestion filter values: the suggestions, and `none` for rows not worked out yet.
	 */
	const SUGGESTIONS = array( 'needs_profile', 'probably_exempt', 'archive_candidate', 'fix', 'needs_answers', 'none' );

	/**
	 * "Posted before or after the cut-off" filter values; ignored while no profile is set.
	 */
	const CUTOFF = array( 'before', 'after' );

	/**
	 * Signal filter values. Signals of a file's content match only files that were read.
	 */
	const SIGNALS = array( 'untagged', 'partly_tagged', 'tagged', 'no_title', 'no_language', 'no_text', 'partial_text', 'likely_scanned', 'forms', 'encrypted', 'not_read' );

	/**
	 * "Where used" filter values (blueprint section 7.5).
	 */
	const USED = array( 'active', 'inactive_only', 'none' );

	/**
	 * Analysis status filter values.
	 */
	const SCAN_STATUSES = array( 'queued', 'scanning', 'analysed', 'encrypted', 'corrupt', 'not_pdf', 'too_large', 'deferred_memory', 'failed', 'missing', 'outside_uploads', 'external' );

	/**
	 * Sort columns (blueprint section 11.3). uploaded_gmt sorts by the posted date.
	 */
	const ORDERBY = array( 'priority_score', 'file_size', 'page_count', 'uploaded_gmt', 'usage_active', 'updated_gmt' );

	/**
	 * Sort used when none, or an unknown one, is asked for.
	 */
	const DEFAULT_ORDERBY = 'priority_score';

	/**
	 * Rows per page by default.
	 */
	const PER_PAGE = 20;

	/**
	 * Most rows per page.
	 */
	const MAX_PER_PAGE = 200;

	/**
	 * Longest search term, in characters.
	 */
	const SEARCH_LENGTH = 100;

	/**
	 * The sanitized view state.
	 *
	 * @var array<string, mixed>
	 */
	private $args;

	/**
	 * Creates a query for a view.
	 *
	 * @param array<string, mixed> $args View state; sanitized here.
	 */
	public function __construct( array $args = array() ) {
		$this->args = self::sanitize( $args );
	}

	/**
	 * The view state of the current request, read key by key.
	 *
	 * @return array<string, mixed> Sanitized view state.
	 */
	public static function from_request() {
		// Read-only view state: filters, search, sort and page only choose which rows are shown and change nothing, so they carry no nonce; sanitize() allow-lists every value.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		$raw = array(
			'signal'      => isset( $_GET['signal'] ) ? sanitize_key( wp_unslash( $_GET['signal'] ) ) : '',
			'source'      => isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '',
			'scan_status' => isset( $_GET['scan_status'] ) ? sanitize_key( wp_unslash( $_GET['scan_status'] ) ) : '',
			'used'        => isset( $_GET['used'] ) ? sanitize_key( wp_unslash( $_GET['used'] ) ) : '',
			'suggestion'  => isset( $_GET['suggestion'] ) ? sanitize_key( wp_unslash( $_GET['suggestion'] ) ) : '',
			'decision'    => isset( $_GET['decision'] ) ? sanitize_key( wp_unslash( $_GET['decision'] ) ) : '',
			'workflow'    => isset( $_GET['workflow'] ) ? sanitize_key( wp_unslash( $_GET['workflow'] ) ) : '',
			'assignee'    => isset( $_GET['assignee'] ) ? sanitize_key( wp_unslash( $_GET['assignee'] ) ) : '',
			'differs'     => isset( $_GET['differs'] ) ? sanitize_key( wp_unslash( $_GET['differs'] ) ) : '',
			'cutoff'      => isset( $_GET['cutoff'] ) ? sanitize_key( wp_unslash( $_GET['cutoff'] ) ) : '',
			'posted_from' => isset( $_GET['posted_from'] ) ? sanitize_text_field( wp_unslash( $_GET['posted_from'] ) ) : '',
			'posted_to'   => isset( $_GET['posted_to'] ) ? sanitize_text_field( wp_unslash( $_GET['posted_to'] ) ) : '',
			's'           => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'orderby'     => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '',
			'order'       => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '',
			'paged'       => isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::sanitize( $raw );
	}

	/**
	 * Limits every view-state value to its allow-list; anything else becomes '' (no filter) or
	 * the default sort and page.
	 *
	 * @param array<string, mixed> $raw Values, possibly from a request.
	 * @return array{signal: string, source: string, scan_status: string, used: string, suggestion: string, decision: string, workflow: string, assignee: string, differs: string, cutoff: string, posted_from: string, posted_to: string, s: string, orderby: string, order: string, paged: int}
	 */
	public static function sanitize( array $raw ) {
		$text = static function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
		};
		$pick = static function ( $value, array $allowed ) {
			return in_array( $value, $allowed, true ) ? $value : '';
		};

		$orderby = sanitize_key( $text( 'orderby' ) );
		$orderby = in_array( $orderby, self::ORDERBY, true ) ? $orderby : self::DEFAULT_ORDERBY;
		$order   = strtoupper( sanitize_key( $text( 'order' ) ) );

		return array(
			'signal'      => $pick( sanitize_key( $text( 'signal' ) ), self::SIGNALS ),
			'source'      => $pick( sanitize_key( $text( 'source' ) ), Scan_Status::SOURCES ),
			'scan_status' => $pick( sanitize_key( $text( 'scan_status' ) ), self::SCAN_STATUSES ),
			'used'        => $pick( sanitize_key( $text( 'used' ) ), self::USED ),
			'suggestion'  => $pick( sanitize_key( $text( 'suggestion' ) ), self::SUGGESTIONS ),
			'decision'    => $pick( sanitize_key( $text( 'decision' ) ), Triage::DECISIONS ),
			'workflow'    => $pick( sanitize_key( $text( 'workflow' ) ), Triage::STATUSES ),
			'assignee'    => self::assignee_value( $text( 'assignee' ) ),
			'differs'     => $pick( sanitize_key( $text( 'differs' ) ), array( 'yes' ) ),
			'cutoff'      => $pick( sanitize_key( $text( 'cutoff' ) ), self::CUTOFF ),
			'posted_from' => self::date_value( $text( 'posted_from' ) ),
			'posted_to'   => self::date_value( $text( 'posted_to' ) ),
			's'           => mb_substr( sanitize_text_field( $text( 's' ) ), 0, self::SEARCH_LENGTH ),
			'orderby'     => $orderby,
			'order'       => in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC',
			'paged'       => max( 1, absint( $text( 'paged' ) ) ),
		);
	}

	/**
	 * The view-state values that differ from the default view, for URLs and hidden fields.
	 *
	 * @param array<string, mixed> $args Sanitized view state.
	 * @return array<string, string|int>
	 */
	public static function view_args( array $args ) {
		$args = self::sanitize( $args );
		$out  = array();
		foreach ( self::KEYS as $key ) {
			if ( 'orderby' === $key ) {
				if ( self::DEFAULT_ORDERBY !== $args['orderby'] ) {
					$out['orderby'] = $args['orderby'];
				}
				continue;
			}
			if ( 'order' === $key ) {
				if ( 'DESC' !== $args['order'] ) {
					$out['order'] = strtolower( $args['order'] );
				}
				continue;
			}
			if ( 'paged' === $key ) {
				if ( $args['paged'] > 1 ) {
					$out['paged'] = $args['paged'];
				}
				continue;
			}
			if ( '' !== $args[ $key ] ) {
				$out[ $key ] = $args[ $key ];
			}
		}
		return $out;
	}

	/**
	 * The sanitized view state.
	 *
	 * @return array<string, mixed>
	 */
	public function args() {
		return $this->args;
	}

	/**
	 * Whether any filter or search is set.
	 *
	 * @return bool
	 */
	public function is_filtered() {
		foreach ( self::FILTER_KEYS as $key ) {
			if ( '' !== $this->args[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IDs of every matching document, in list order.
	 *
	 * @return int[]
	 */
	public function ids() {
		global $wpdb;

		$args   = $this->args;
		$like   = '' === $args['s'] ? '' : '%' . $wpdb->esc_like( $args['s'] ) . '%';
		$sort   = $args['orderby'] . '_' . strtolower( $args['order'] );
		$from   = self::day_start_gmt( $args['posted_from'], 0 );
		$before = self::day_start_gmt( $args['posted_to'], 1 );
		$cut    = self::cutoff_gmt();
		$cutoff = '' === $cut ? '' : $args['cutoff'];
		$user   = ctype_digit( $args['assignee'] ) ? (int) $args['assignee'] : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT d.id FROM %i AS d'
				. " WHERE ( %s = '' OR d.source = %s )"
				. " AND ( %s = '' OR d.scan_status = %s )"
				. ' AND ( CASE %s'
				. " WHEN '' THEN 1"
				. " WHEN 'active' THEN d.usage_active > 0"
				. " WHEN 'inactive_only' THEN d.usage_active = 0 AND d.usage_total > 0"
				. " WHEN 'none' THEN d.usage_total = 0"
				. ' ELSE 0 END )'
				. ' AND ( CASE %s'
				. " WHEN '' THEN 1"
				. " WHEN 'untagged' THEN d.scan_status = 'analysed' AND d.is_tagged = 0"
				. " WHEN 'partly_tagged' THEN d.scan_status = 'analysed' AND d.is_tagged = 2"
				. " WHEN 'tagged' THEN d.scan_status = 'analysed' AND d.is_tagged = 1"
				. " WHEN 'no_title' THEN d.scan_status = 'analysed' AND d.title IS NULL"
				. " WHEN 'no_language' THEN d.scan_status = 'analysed' AND d.lang IS NULL"
				. " WHEN 'no_text' THEN d.scan_status = 'analysed' AND d.text_layer = 'none'"
				. " WHEN 'partial_text' THEN d.scan_status = 'analysed' AND d.text_layer = 'partial'"
				. " WHEN 'likely_scanned' THEN d.scan_status = 'analysed' AND d.likely_scanned = 1"
				. " WHEN 'forms' THEN d.scan_status = 'analysed' AND d.has_forms = 1"
				. " WHEN 'encrypted' THEN d.scan_status = 'encrypted'"
				. " WHEN 'not_read' THEN d.scan_status IN ( 'corrupt', 'failed', 'too_large', 'deferred_memory', 'not_pdf' )"
				. ' ELSE 0 END )'
				. ' AND ( CASE %s'
				. " WHEN '' THEN 1"
				. " WHEN 'none' THEN d.suggestion IS NULL"
				. ' ELSE d.suggestion = %s END )'
				. " AND ( %s = '' OR d.triage = %s )"
				. " AND ( %s = '' OR d.workflow_status = %s )"
				. ' AND ( CASE %s'
				. " WHEN '' THEN 1"
				. " WHEN 'none' THEN d.assignee IS NULL"
				. ' ELSE d.assignee = %d END )'
				// A decision differs when staff recorded one and the suggestion is missing, another value, or the same with another basis.
				// The basis test is MySQL's NOT ( a <=> b ) written as a CASE that gives 0 or 1, never NULL, because the SQLite database of WordPress Playground has no <=>: two NULLs are equal, one NULL differs.
				. " AND ( %s = '' OR ( d.triage <> 'undecided' AND ( d.suggestion IS NULL OR d.triage <> d.suggestion OR ( d.triage = 'probably_exempt' AND ( CASE WHEN d.triage_basis IS NULL AND d.suggestion_basis IS NULL THEN 0 WHEN d.triage_basis IS NULL OR d.suggestion_basis IS NULL THEN 1 WHEN d.triage_basis = d.suggestion_basis THEN 0 ELSE 1 END ) = 1 ) ) ) )"
				. ' AND ( CASE %s'
				. " WHEN '' THEN 1"
				. " WHEN 'before' THEN COALESCE( d.posted_override_gmt, d.uploaded_gmt, d.first_seen_gmt ) < %s"
				. " WHEN 'after' THEN COALESCE( d.posted_override_gmt, d.uploaded_gmt, d.first_seen_gmt ) >= %s"
				. ' ELSE 0 END )'
				. " AND ( %s = '' OR COALESCE( d.posted_override_gmt, d.uploaded_gmt, d.first_seen_gmt ) >= %s )"
				. " AND ( %s = '' OR COALESCE( d.posted_override_gmt, d.uploaded_gmt, d.first_seen_gmt ) < %s )"
				. " AND ( %s = '' OR d.file_rel_path LIKE %s OR d.url LIKE %s OR d.title LIKE %s )"
				// Rows without a value for the sort column come last in both directions.
				. ' ORDER BY CASE %s'
				. " WHEN 'priority_score' THEN d.priority_score IS NULL"
				. " WHEN 'file_size' THEN d.file_size IS NULL"
				. " WHEN 'page_count' THEN d.page_count IS NULL"
				. " WHEN 'updated_gmt' THEN d.updated_gmt IS NULL"
				. ' ELSE 0 END ASC,'
				// Numbers and dates are sorted in separate expressions, so each keeps its own type.
				. ' CASE %s'
				. " WHEN 'priority_score_asc' THEN d.priority_score"
				. " WHEN 'file_size_asc' THEN d.file_size"
				. " WHEN 'page_count_asc' THEN d.page_count"
				. " WHEN 'usage_active_asc' THEN d.usage_active"
				. ' END ASC,'
				. ' CASE %s'
				. " WHEN 'priority_score_desc' THEN d.priority_score"
				. " WHEN 'file_size_desc' THEN d.file_size"
				. " WHEN 'page_count_desc' THEN d.page_count"
				. " WHEN 'usage_active_desc' THEN d.usage_active"
				. ' END DESC,'
				. ' CASE %s'
				. " WHEN 'uploaded_gmt_asc' THEN COALESCE( d.posted_override_gmt, d.uploaded_gmt, d.first_seen_gmt )"
				. " WHEN 'updated_gmt_asc' THEN d.updated_gmt"
				. ' END ASC,'
				. ' CASE %s'
				. " WHEN 'uploaded_gmt_desc' THEN COALESCE( d.posted_override_gmt, d.uploaded_gmt, d.first_seen_gmt )"
				. " WHEN 'updated_gmt_desc' THEN d.updated_gmt"
				. ' END DESC,'
				. ' d.id ASC',
				Installer::table_name( 'documents' ),
				$args['source'],
				$args['source'],
				$args['scan_status'],
				$args['scan_status'],
				$args['used'],
				$args['signal'],
				$args['suggestion'],
				$args['suggestion'],
				$args['decision'],
				$args['decision'],
				$args['workflow'],
				$args['workflow'],
				$args['assignee'],
				$user,
				$args['differs'],
				$cutoff,
				$cut,
				$cut,
				$args['posted_from'],
				$from,
				$args['posted_to'],
				$before,
				$args['s'],
				$like,
				$like,
				$like,
				$args['orderby'],
				$sort,
				$sort,
				$sort,
				$sort
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * One page of the list.
	 *
	 * @param int $per_page Rows per page, 1 to MAX_PER_PAGE.
	 * @return array{total: int, pages: int, page: int, per_page: int, rows: array<int, array<string, string|null>>}
	 */
	public function page( $per_page ) {
		$per_page = min( self::MAX_PER_PAGE, max( 1, absint( $per_page ) ) );
		$ids      = $this->ids();
		$total    = count( $ids );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( $pages, (int) $this->args['paged'] );

		return array(
			'total'    => $total,
			'pages'    => $pages,
			'page'     => $page,
			'per_page' => $per_page,
			'rows'     => self::rows( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ) ),
		);
	}

	/**
	 * The list columns of the given documents, in the order of $ids.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, array<string, string|null>>
	 */
	public static function rows( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, attachment_id, url, source, file_rel_path, file_size, page_count, pdf_version, scan_status, scan_error, is_tagged, has_struct_tree, is_marked, title, lang, text_layer, likely_scanned, has_forms, uploaded_gmt, first_seen_gmt, posted_override_gmt, usage_active, usage_total, suggestion, suggestion_basis, priority_score, triage, triage_basis, workflow_status, assignee, updated_gmt FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( Installer::table_name( 'documents' ) ), $ids )
			),
			ARRAY_A
		);

		$by_id = array();
		foreach ( (array) $rows as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}
		$ordered = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$ordered[] = $by_id[ $id ];
			}
		}
		return $ordered;
	}

	/**
	 * The posted date of a row and where it comes from: the staff override, the upload date,
	 * or the date the plugin first saw the file (blueprint section 8.3, B2).
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return array{gmt: string, source: string} source 'override', 'upload' or 'first_seen'.
	 */
	public static function posted( array $row ) {
		if ( ! empty( $row['posted_override_gmt'] ) ) {
			return array(
				'gmt'    => (string) $row['posted_override_gmt'],
				'source' => 'override',
			);
		}
		if ( ! empty( $row['uploaded_gmt'] ) ) {
			return array(
				'gmt'    => (string) $row['uploaded_gmt'],
				'source' => 'upload',
			);
		}
		return array(
			'gmt'    => isset( $row['first_seen_gmt'] ) ? (string) $row['first_seen_gmt'] : '',
			'source' => 'first_seen',
		);
	}

	/**
	 * The cut-off moment of the profile in Settings, in UTC, or '' while none is set.
	 *
	 * @return string
	 */
	public static function cutoff_gmt() {
		$date = Rule_Profiles::cutoff_date( Settings::get( 'rule_profile' ), Settings::get( 'custom_cutoff' ) );
		$gmt  = null === $date ? null : Rule_Profiles::cutoff_gmt( $date, wp_timezone() );
		return null === $gmt ? '' : $gmt;
	}

	/**
	 * An assignee filter value: '' (anyone), `none` (nobody), or a user ID as digits.
	 *
	 * @param string $value Value entered.
	 * @return string
	 */
	private static function assignee_value( $value ) {
		$value = sanitize_key( $value );
		if ( 'none' === $value ) {
			return 'none';
		}
		return 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $value ) ? $value : '';
	}

	/**
	 * A valid Y-m-d date between 1990 and 2100, or ''.
	 *
	 * @param string $value Date entered.
	 * @return string
	 */
	private static function date_value( $value ) {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( $value ), $parts ) ) {
			return '';
		}
		$year = (int) $parts[1];
		if ( $year < 1990 || $year > 2100 || ! checkdate( (int) $parts[2], (int) $parts[3], $year ) ) {
			return '';
		}
		return $parts[0];
	}

	/**
	 * Midnight at the start of a date (plus whole days) in the site's time zone, in UTC.
	 *
	 * @param string $date Y-m-d, or ''.
	 * @param int    $days Days to add.
	 * @return string MySQL datetime in UTC, or ''.
	 */
	private static function day_start_gmt( $date, $days ) {
		if ( '' === $date ) {
			return '';
		}
		$local = date_create_immutable( $date . ' 00:00:00', wp_timezone() );
		if ( false === $local ) {
			return '';
		}
		if ( $days > 0 ) {
			$local = $local->modify( '+' . absint( $days ) . ' day' );
		}
		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
