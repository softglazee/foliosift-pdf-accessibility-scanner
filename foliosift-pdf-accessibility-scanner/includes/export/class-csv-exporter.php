<?php
/**
 * The CSV export of the documents list.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Export;

use SoftGlaze\PdfTriage\Admin\Menu;
use SoftGlaze\PdfTriage\Admin\Signal_Badges;
use SoftGlaze\PdfTriage\Classifier;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams the documents of a list view as CSV (blueprint section 12): to the browser from the
 * Export tab, through admin-post.php, and to STDOUT from `wp softglaze-pdft export`.
 *
 * The rows go out in document ID order, 500 per query, each through fputcsv() with all five
 * arguments; every cell that a spreadsheet could read as a formula starts with an apostrophe.
 * Nothing is written to a file on the server.
 */
final class Csv_Exporter {

	/**
	 * The admin-post.php action of the export link.
	 */
	const ACTION = 'softglaze_pdft_export_csv';

	/**
	 * Nonce action of the export link.
	 */
	const NONCE = 'softglaze_pdft_export_csv';

	/**
	 * Documents read per query.
	 */
	const CHUNK = 500;

	/**
	 * Most page addresses in page_urls.
	 */
	const PAGE_URLS = 10;

	/**
	 * First characters that make a spreadsheet read a cell as a formula (or start one).
	 */
	const GUARDED = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * The value the Export form always sends with the column boxes, so a form whose boxes are all
	 * cleared is told apart from a link that names no column (every column).
	 */
	const NO_COLUMN = 'none';

	/**
	 * Every column, in file order (blueprint section 12; `producer` after `pdf_version`, as the
	 * test plan's F23 row expects it exported).
	 */
	const COLUMNS = array( 'document_id', 'file_name', 'url', 'source', 'attachment_id', 'file_size_bytes', 'page_count', 'pdf_version', 'producer', 'tagged', 'title', 'display_doc_title', 'language', 'text_layer', 'likely_scanned', 'has_form_fields', 'encrypted', 'pdfua_claimed', 'posted_date', 'posted_date_source', 'pdf_created', 'pdf_modified', 'changed_after_cutoff', 'used_on_published_pages', 'used_on_total', 'first_page_url', 'page_urls', 'in_archive_area_only', 'rule_profile', 'cutoff_date', 'suggestion', 'suggestion_basis', 'suggestion_reasons', 'priority_score', 'priority_band', 'decision', 'decision_basis', 'status', 'assignee_login', 'last_note', 'last_updated_gmt', 'scan_status', 'scan_error', 'scanned_gmt' );

	/**
	 * Hooks the export link for logged-in users only (no admin_post_nopriv_ hook).
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_request' ) );
	}

	/**
	 * The columns an export has unless a narrower choice is made.
	 *
	 * @return string[]
	 */
	public static function columns() {
		/**
		 * Filters the columns of the CSV export: remove or reorder them. A key that is not one of
		 * the export's columns is dropped; an empty list gives every column.
		 *
		 * @param string[] $columns Column keys, in file order.
		 */
		$filtered = apply_filters( 'softglaze_pdft_export_columns', self::COLUMNS );

		$columns = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $column ) {
			if ( is_string( $column ) && in_array( $column, self::COLUMNS, true ) && ! in_array( $column, $columns, true ) ) {
				$columns[] = $column;
			}
		}
		return empty( $columns ) ? self::COLUMNS : $columns;
	}

	/**
	 * Translated name of a column, for the column picker.
	 *
	 * @param string $column Column key.
	 * @return string
	 */
	public static function column_label( $column ) {
		$labels = array(
			'document_id'             => __( 'Document ID', 'foliosift-pdf-accessibility-scanner' ),
			'file_name'               => __( 'File name', 'foliosift-pdf-accessibility-scanner' ),
			'url'                     => __( 'File address', 'foliosift-pdf-accessibility-scanner' ),
			'source'                  => __( 'Where the file is', 'foliosift-pdf-accessibility-scanner' ),
			'attachment_id'           => __( 'Media Library ID', 'foliosift-pdf-accessibility-scanner' ),
			'file_size_bytes'         => __( 'File size in bytes', 'foliosift-pdf-accessibility-scanner' ),
			'page_count'              => __( 'Pages', 'foliosift-pdf-accessibility-scanner' ),
			'pdf_version'             => __( 'PDF version', 'foliosift-pdf-accessibility-scanner' ),
			'producer'                => __( 'Software that produced the file', 'foliosift-pdf-accessibility-scanner' ),
			'tagged'                  => __( 'Structure tags', 'foliosift-pdf-accessibility-scanner' ),
			'title'                   => __( 'Title', 'foliosift-pdf-accessibility-scanner' ),
			'display_doc_title'       => __( 'Title shown in the window bar', 'foliosift-pdf-accessibility-scanner' ),
			'language'                => __( 'Language', 'foliosift-pdf-accessibility-scanner' ),
			'text_layer'              => __( 'Text layer', 'foliosift-pdf-accessibility-scanner' ),
			'likely_scanned'          => __( 'Likely scanned', 'foliosift-pdf-accessibility-scanner' ),
			'has_form_fields'         => __( 'Form fields', 'foliosift-pdf-accessibility-scanner' ),
			'encrypted'               => __( 'Encrypted', 'foliosift-pdf-accessibility-scanner' ),
			'pdfua_claimed'           => __( 'PDF/UA identifier in the file', 'foliosift-pdf-accessibility-scanner' ),
			'posted_date'             => __( 'Posted date', 'foliosift-pdf-accessibility-scanner' ),
			'posted_date_source'      => __( 'Where the posted date comes from', 'foliosift-pdf-accessibility-scanner' ),
			'pdf_created'             => __( 'Created (file metadata)', 'foliosift-pdf-accessibility-scanner' ),
			'pdf_modified'            => __( 'Modified (file metadata)', 'foliosift-pdf-accessibility-scanner' ),
			'changed_after_cutoff'    => __( 'Changed on or after the cut-off', 'foliosift-pdf-accessibility-scanner' ),
			'used_on_published_pages' => __( 'Published places that link it', 'foliosift-pdf-accessibility-scanner' ),
			'used_on_total'           => __( 'All places that link it', 'foliosift-pdf-accessibility-scanner' ),
			'first_page_url'          => __( 'First page that links it', 'foliosift-pdf-accessibility-scanner' ),
			'page_urls'               => __( 'Pages that link it (up to 10)', 'foliosift-pdf-accessibility-scanner' ),
			'in_archive_area_only'    => __( 'Linked only from the archive area', 'foliosift-pdf-accessibility-scanner' ),
			'rule_profile'            => __( 'Rule profile', 'foliosift-pdf-accessibility-scanner' ),
			'cutoff_date'             => __( 'Cut-off date', 'foliosift-pdf-accessibility-scanner' ),
			'suggestion'              => __( 'Suggestion', 'foliosift-pdf-accessibility-scanner' ),
			'suggestion_basis'        => __( 'Suggestion basis', 'foliosift-pdf-accessibility-scanner' ),
			'suggestion_reasons'      => __( 'Conditions behind the suggestion', 'foliosift-pdf-accessibility-scanner' ),
			'priority_score'          => __( 'Priority score', 'foliosift-pdf-accessibility-scanner' ),
			'priority_band'           => __( 'Priority', 'foliosift-pdf-accessibility-scanner' ),
			'decision'                => __( 'Decision', 'foliosift-pdf-accessibility-scanner' ),
			'decision_basis'          => __( 'Decision basis', 'foliosift-pdf-accessibility-scanner' ),
			'status'                  => __( 'Status', 'foliosift-pdf-accessibility-scanner' ),
			'assignee_login'          => __( 'Assigned to (user name)', 'foliosift-pdf-accessibility-scanner' ),
			'last_note'               => __( 'Last note', 'foliosift-pdf-accessibility-scanner' ),
			'last_updated_gmt'        => __( 'Last changed by staff (UTC)', 'foliosift-pdf-accessibility-scanner' ),
			'scan_status'             => __( 'Analysis status', 'foliosift-pdf-accessibility-scanner' ),
			'scan_error'              => __( 'Analysis note code', 'foliosift-pdf-accessibility-scanner' ),
			'scanned_gmt'             => __( 'Analysed (UTC)', 'foliosift-pdf-accessibility-scanner' ),
		);
		return isset( $labels[ $column ] ) ? $labels[ $column ] : (string) $column;
	}

	/**
	 * The filter values of a list view that an export carries: the view state without the sort
	 * and the page, which do not change which files are exported.
	 *
	 * @param array<string, mixed> $view View state.
	 * @return array<string, string|int>
	 */
	public static function filter_args( array $view ) {
		return array_intersect_key( Document_Query::view_args( $view ), array_flip( Document_Query::FILTER_KEYS ) );
	}

	/**
	 * Handles the export link: checks it, then sends the CSV and ends the request.
	 *
	 * @return void
	 */
	public static function handle_request() {
		$export = self::process_request();
		if ( is_string( $export ) ) {
			wp_safe_redirect( $export );
			exit;
		}

		self::send_headers( $export['filename'] );
		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- output stream, not a file.
		if ( false !== $out ) {
			self::stream( $out, $export['ids'], $export['columns'], $export['bom'] );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- output stream, not a file.
		}
		exit;
	}

	/**
	 * Checks the request and works out the export: a valid nonce, the plugin capability, then
	 * the list filters, the columns and the byte order mark, each read by key and allow-listed.
	 * A failed check stops in wp_die() and sends nothing. Read only: nothing is changed.
	 *
	 * @return array{ids: int[], columns: string[], bom: bool, filename: string}|string The
	 *         export, or the Export tab's address when every column box was cleared.
	 */
	public static function process_request() {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export this list.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 403 ) );
		}

		$view   = Document_Query::from_request();
		$picked = isset( $_GET['columns'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_GET['columns'] ) ) : null;
		$bom    = isset( $_GET['bom'] ) ? sanitize_key( wp_unslash( $_GET['bom'] ) ) : '';

		$columns = self::columns();
		if ( null !== $picked ) {
			$columns = array_values( array_intersect( $columns, $picked ) );
			if ( empty( $columns ) ) {
				return add_query_arg( 'softglaze_pdft_notice', 'export_no_columns', Menu::tab_url( 'export', self::filter_args( $view ) ) );
			}
		}

		$ids = ( new Document_Query( $view ) )->ids();
		sort( $ids );

		return array(
			'ids'      => $ids,
			'columns'  => $columns,
			'bom'      => in_array( $bom, array( 'on', 'off' ), true ) ? 'on' === $bom : (bool) Settings::get( 'csv_bom' ),
			'filename' => self::filename(),
		);
	}

	/**
	 * Name of the downloaded file: softglaze-pdft-{host}-{date}.csv.
	 *
	 * @return string
	 */
	public static function filename() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) && '' !== $host ? $host : 'site';
		return sanitize_file_name( 'softglaze-pdft-' . $host . '-' . wp_date( 'Y-m-d' ) . '.csv' );
	}

	/**
	 * Writes the CSV of the given documents to a stream: the byte order mark if asked for, the
	 * header row, then one row per document in ID order.
	 *
	 * @param resource $out     Writable stream (php://output for a download, STDOUT for WP-CLI).
	 * @param int[]    $ids     Document IDs.
	 * @param string[] $columns Column keys, in file order.
	 * @param bool     $bom     Whether to start with a UTF-8 byte order mark.
	 * @return int Rows written, the header not counted.
	 */
	public static function stream( $out, array $ids, array $columns, $bom ) {
		$keep = array();
		foreach ( $columns as $column ) {
			if ( in_array( $column, self::COLUMNS, true ) && ! in_array( $column, $keep, true ) ) {
				$keep[] = $column;
			}
		}
		$columns = empty( $keep ) ? self::COLUMNS : $keep;

		if ( $bom ) {
			fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- output stream, not a file.
		}
		self::write_row( $out, $columns );

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		sort( $ids );
		$context = self::context();
		$written = 0;
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$rows  = self::rows( $chunk );
			$usage = self::usage( $chunk );
			$notes = self::notes( $chunk );
			self::prime_users( $rows );
			foreach ( $rows as $row ) {
				$id    = (int) $row['id'];
				$cells = self::cells( $row, isset( $usage[ $id ] ) ? $usage[ $id ] : array(), isset( $notes[ $id ] ) ? $notes[ $id ] : '', $context );
				$line  = array();
				foreach ( $columns as $column ) {
					$line[] = $cells[ $column ];
				}
				self::write_row( $out, $line );
				++$written;
			}
		}

		return $written;
	}

	/**
	 * A cell as written: text, with an apostrophe in front when it starts with a character a
	 * spreadsheet reads as a formula (=, +, -, @) or that can start one (tab, carriage return).
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function guard( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], self::GUARDED, true ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Sends the download headers (also for the network CSV).
	 *
	 * @param string $filename File name, already through sanitize_file_name().
	 * @return void
	 */
	public static function send_headers( $filename ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * Writes one CSV row, every cell through the formula guard. All five arguments are passed:
	 * PHP 8.4 deprecates leaving out the escape character, and an empty one (PHP 7.4 and later)
	 * gives RFC 4180 quoting. The network report's CSV writes its rows through here too.
	 *
	 * @param resource $out   Stream.
	 * @param array    $cells Cell values.
	 * @return void
	 */
	public static function write_row( $out, array $cells ) {
		$cells = array_map( array( __CLASS__, 'guard' ), $cells );
		fputcsv( $out, $cells, ',', '"', '' );
	}

	/**
	 * What every row of one export shares: the rule profile, its cut-off and the classifier.
	 *
	 * @return array{profile: string, custom: mixed, cutoff: string, classifier: Classifier}
	 */
	private static function context() {
		$profile = Settings::get( 'rule_profile' );
		$profile = is_string( $profile ) && Rule_Profiles::exists( $profile ) ? $profile : '';
		$custom  = Settings::get( 'custom_cutoff' );
		$cutoff  = Rule_Profiles::cutoff_date( $profile, $custom );

		return array(
			'profile'    => $profile,
			'custom'     => $custom,
			'cutoff'     => null === $cutoff ? '' : (string) $cutoff,
			'classifier' => new Classifier( wp_timezone() ),
		);
	}

	/**
	 * The documents rows of one chunk, in ID order.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, array<string, string|null>>
	 */
	private static function rows( array $ids ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one query per 500 rows of an export.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id ASC',
				array_merge( array( Installer::table_name( 'documents' ) ), $ids )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The usage rows of one chunk, by document ID.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, array<int, array<string, string|null>>>
	 */
	private static function usage( array $ids ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one query per 500 rows of an export.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT document_id, object_type, object_id, context, post_status, in_archive_area FROM %i WHERE document_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY document_id ASC, id ASC',
				array_merge( array( Installer::table_name( 'usage' ) ), $ids )
			),
			ARRAY_A
		);

		$by_document = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_document[ (int) $row['document_id'] ][] = $row;
		}
		return $by_document;
	}

	/**
	 * The latest note of each document of one chunk (F7: "the export shows the last note").
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, string>
	 */
	private static function notes( array $ids ) {
		global $wpdb;

		$log = Installer::table_name( 'log' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one query per 500 rows of an export.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT document_id, note FROM %i WHERE id IN ( SELECT MAX(id) FROM %i WHERE event = %s AND document_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY document_id )',
				array_merge( array( $log, $log, 'note' ), $ids )
			),
			ARRAY_A
		);

		$notes = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$notes[ (int) $row['document_id'] ] = (string) $row['note'];
		}
		return $notes;
	}

	/**
	 * Loads the assigned users of one chunk in one query.
	 *
	 * @param array<int, array<string, string|null>> $rows Documents rows.
	 * @return void
	 */
	private static function prime_users( array $rows ) {
		$users = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['assignee'] ) ) {
				$users[] = (int) $row['assignee'];
			}
		}
		if ( ! empty( $users ) ) {
			cache_users( array_values( array_unique( $users ) ) );
		}
	}

	/**
	 * Every cell of one document.
	 *
	 * @param array<string, string|null>             $row     Documents row.
	 * @param array<int, array<string, string|null>> $usage   Its usage rows.
	 * @param string                                 $note    Its latest note.
	 * @param array<string, mixed>                   $context From context().
	 * @return array<string, string>
	 */
	private static function cells( array $row, array $usage, $note, array $context ) {
		$posted = Document_Query::posted( $row );

		// Being the attachment's parent is a relation, not a link (as for usage_active and A4).
		$links        = array();
		$archive_only = false;
		foreach ( $usage as $use ) {
			if ( 'attached' !== $use['context'] ) {
				$links[] = $use;
			}
		}
		if ( ! empty( $links ) ) {
			$archive_only = true;
			foreach ( $links as $link ) {
				if ( 1 !== (int) $link['in_archive_area'] ) {
					$archive_only = false;
				}
			}
		}
		$pages = self::page_urls( $links );

		// B4 of the classifier: changed on or after the cut-off (not met), not changed (met), or not known.
		$changed = '';
		if ( '' !== $context['cutoff'] ) {
			$result  = $context['classifier']->classify( $row, $usage, $context['profile'], $context['custom'] );
			$b4      = isset( $result['checklists']['preexisting']['B4']['status'] ) ? $result['checklists']['preexisting']['B4']['status'] : '';
			$changed = Classifier::NOT_MET === $b4 ? 'yes' : ( Classifier::MET === $b4 ? 'no' : '' );
		}

		$assignee = '';
		if ( ! empty( $row['assignee'] ) ) {
			$user     = get_userdata( (int) $row['assignee'] );
			$assignee = $user instanceof \WP_User ? (string) $user->user_login : '';
		}

		$score = isset( $row['priority_score'] ) && '' !== (string) $row['priority_score'] ? (int) $row['priority_score'] : null;

		return array(
			'document_id'             => self::text( $row, 'id' ),
			'file_name'               => Signal_Badges::file_name( $row ),
			'url'                     => self::text( $row, 'url' ),
			'source'                  => self::text( $row, 'source' ),
			'attachment_id'           => self::text( $row, 'attachment_id' ),
			'file_size_bytes'         => self::text( $row, 'file_size' ),
			'page_count'              => self::text( $row, 'page_count' ),
			'pdf_version'             => self::text( $row, 'pdf_version' ),
			'producer'                => self::text( $row, 'producer' ),
			'tagged'                  => self::tagged( self::text( $row, 'is_tagged' ) ),
			'title'                   => self::text( $row, 'title' ),
			'display_doc_title'       => self::yes_no( self::text( $row, 'display_doc_title' ) ),
			'language'                => self::text( $row, 'lang' ),
			'text_layer'              => self::text( $row, 'text_layer' ),
			'likely_scanned'          => self::yes_no( self::text( $row, 'likely_scanned' ) ),
			'has_form_fields'         => self::yes_no( self::text( $row, 'has_forms' ) ),
			'encrypted'               => self::yes_no( self::text( $row, 'is_encrypted' ) ),
			'pdfua_claimed'           => self::text( $row, 'pdfua_part' ),
			'posted_date'             => self::local( $posted['gmt'], 'Y-m-d' ),
			'posted_date_source'      => '' === self::local( $posted['gmt'], 'Y-m-d' ) ? '' : $posted['source'],
			'pdf_created'             => self::local( self::text( $row, 'pdf_created_gmt' ), 'Y-m-d H:i:s' ),
			'pdf_modified'            => self::local( self::text( $row, 'pdf_modified_gmt' ), 'Y-m-d H:i:s' ),
			'changed_after_cutoff'    => $changed,
			'used_on_published_pages' => self::text( $row, 'usage_active' ),
			'used_on_total'           => self::text( $row, 'usage_total' ),
			'first_page_url'          => isset( $pages[0] ) ? $pages[0] : '',
			'page_urls'               => implode( '|', $pages ),
			'in_archive_area_only'    => $archive_only ? 'yes' : 'no',
			'rule_profile'            => $context['profile'],
			'cutoff_date'             => $context['cutoff'],
			'suggestion'              => self::text( $row, 'suggestion' ),
			'suggestion_basis'        => self::text( $row, 'suggestion_basis' ),
			'suggestion_reasons'      => implode( '|', Classifier::decode_reasons( isset( $row['suggestion_reasons'] ) ? $row['suggestion_reasons'] : null ) ),
			'priority_score'          => null === $score ? '' : (string) $score,
			'priority_band'           => null === $score ? '' : (string) Classifier::band( $score ),
			'decision'                => self::text( $row, 'triage' ),
			'decision_basis'          => self::text( $row, 'triage_basis' ),
			'status'                  => self::text( $row, 'workflow_status' ),
			'assignee_login'          => $assignee,
			'last_note'               => (string) $note,
			'last_updated_gmt'        => self::text( $row, 'updated_gmt' ),
			'scan_status'             => self::text( $row, 'scan_status' ),
			'scan_error'              => self::text( $row, 'scan_error' ),
			'scanned_gmt'             => self::text( $row, 'scanned_gmt' ),
		);
	}

	/**
	 * Addresses of the posts that link a document: published ones outside the archive area first,
	 * each post once, at most PAGE_URLS. Menu items and widgets have no page of their own.
	 *
	 * @param array<int, array<string, string|null>> $links Usage rows that are links.
	 * @return string[]
	 */
	private static function page_urls( array $links ) {
		$active = array();
		$others = array();
		foreach ( $links as $link ) {
			if ( 'post' !== $link['object_type'] ) {
				continue;
			}
			$id = (int) $link['object_id'];
			if ( isset( $active[ $id ] ) || isset( $others[ $id ] ) ) {
				continue;
			}
			if ( 'publish' === $link['post_status'] && 1 !== (int) $link['in_archive_area'] ) {
				$active[ $id ] = true;
			} else {
				$others[ $id ] = true;
			}
		}

		$urls = array();
		foreach ( array_keys( $active + $others ) as $id ) {
			if ( count( $urls ) >= self::PAGE_URLS ) {
				break;
			}
			$url = get_permalink( $id );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * A column as text ('' for NULL).
	 *
	 * @param array<string, string|null> $row Row.
	 * @param string                     $key Column.
	 * @return string
	 */
	private static function text( array $row, $key ) {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : '';
	}

	/**
	 * A stored 0/1 flag as yes or no ('' when not known).
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	private static function yes_no( $value ) {
		if ( '' === $value ) {
			return '';
		}
		return '0' === $value ? 'no' : 'yes';
	}

	/**
	 * The structure-tag state: yes (tagged), partly, no, or '' when not read.
	 *
	 * @param string $value Stored is_tagged.
	 * @return string
	 */
	private static function tagged( $value ) {
		$states = array(
			'1' => 'yes',
			'2' => 'partly',
			'0' => 'no',
		);
		return isset( $states[ $value ] ) ? $states[ $value ] : '';
	}

	/**
	 * A stored UTC time in the site's time zone.
	 *
	 * @param string $gmt    MySQL datetime in UTC, or ''.
	 * @param string $format Date format.
	 * @return string '' when there is no valid time.
	 */
	private static function local( $gmt, $format ) {
		if ( ! Rule_Profiles::is_datetime( $gmt ) ) {
			return '';
		}
		return get_date_from_gmt( $gmt, $format );
	}
}
