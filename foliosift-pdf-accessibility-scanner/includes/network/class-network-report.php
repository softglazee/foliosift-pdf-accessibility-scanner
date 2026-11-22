<?php
/**
 * The multisite network report: each site's totals and the network's.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Network;

use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Scan_Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the report of blueprint section 13 ten sites at a time and keeps it in a site transient.
 *
 * Tables stay per site: for each site the report switches to it, checks that its three tables
 * exist, reads the numbers its own Overview shows (the same cached counts), and switches back.
 * Nothing is copied into network tables. The same batches set up sites that have no tables yet
 * and queue a scan on every site.
 */
final class Network_Report {

	/**
	 * Capability for the report and its actions (blueprint D12).
	 */
	const CAPABILITY = 'manage_network_options';

	/**
	 * Sites per batch.
	 */
	const BATCH = 10;

	/**
	 * Sites per page of the report.
	 */
	const PAGE = 100;

	/**
	 * Site transient holding the report (blueprint section 10.3).
	 */
	const CACHE = 'softglaze_pdft_network_report';

	/**
	 * What a batch can do: rebuild the report, set up sites without tables, queue a scan.
	 */
	const TASKS = array( 'refresh', 'setup', 'queue' );

	/**
	 * The numbers of one site, in the order of the report's columns.
	 */
	const COUNTS = array( 'found', 'analysed', 'untagged', 'likely_scanned', 'missing_title', 'missing_language', 'forms', 'fix', 'probably_exempt', 'archive_candidate', 'undecided' );

	/**
	 * Scan states a row can carry.
	 */
	const SCAN_STATES = array( 'idle', 'running', 'paused' );

	/**
	 * Hooks that keep the cached report in step with the network.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'wp_delete_site', array( __CLASS__, 'forget_site' ) );
	}

	/**
	 * Whether this is a multisite network with the plugin network-activated.
	 *
	 * @return bool
	 */
	public static function available() {
		return is_multisite() && Installer::is_network_active();
	}

	/**
	 * Whether the current user may see the report and run its actions.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return self::available() && current_user_can( self::CAPABILITY );
	}

	/**
	 * IDs of the current network's sites, in ID order.
	 *
	 * @param int $offset Sites to skip.
	 * @param int $number Sites to return.
	 * @return int[]
	 */
	public static function site_ids( $offset, $number ) {
		$ids = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => max( 1, absint( $number ) ),
				'offset'     => absint( $offset ),
				'network_id' => get_current_network_id(),
				'orderby'    => 'id',
				'order'      => 'ASC',
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Number of sites in the current network.
	 *
	 * @return int
	 */
	public static function site_count() {
		return (int) get_sites(
			array(
				'count'      => true,
				'network_id' => get_current_network_id(),
			)
		);
	}

	/**
	 * Whether the current site has the plugin's three tables.
	 *
	 * @return bool
	 */
	public static function site_has_tables() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the report asks the database itself whether the tables exist.
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'softglaze_pdft_' ) . '%' ) );
		$found = is_array( $found ) ? $found : array();
		foreach ( Installer::TABLES as $table ) {
			if ( ! in_array( Installer::table_name( $table ), $found, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One site's row: its name and addresses, whether it is set up, and the numbers its Overview
	 * shows.
	 *
	 * @param int $site_id Site ID.
	 * @return array<string, mixed>
	 */
	public static function site_row( $site_id ) {
		$site_id = absint( $site_id );
		switch_to_blog( $site_id );
		try {
			return self::current_site_row();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The row of the current site (called while switched to it).
	 *
	 * @return array<string, mixed>
	 */
	private static function current_site_row() {
		$site_id = get_current_blog_id();
		$row     = array(
			'site_id'            => $site_id,
			// blogname is stored HTML-escaped (sanitize_option()); the report keeps the text and escapes it at output.
			'name'               => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
			'url'                => home_url( '/' ),
			// admin_url() of the current site: get_admin_url( $site_id ) would switch to the site a second time.
			'admin_url'          => admin_url( 'upload.php?page=softglaze-pdft' ),
			'set_up'             => self::site_has_tables(),
			'decided'            => 0,
			'documents'          => 0,
			'decided_percent'    => 0,
			'last_full_scan_gmt' => '',
			'scan_state'         => '',
			'checked_gmt'        => current_time( 'mysql', true ),
		);
		foreach ( self::COUNTS as $key ) {
			$row[ $key ] = 0;
		}
		if ( ! $row['set_up'] ) {
			return $row;
		}

		$counts    = Scan_Status::counts();
		$signals   = $counts['signals'];
		$decisions = array_map( 'intval', $counts['decisions'] );
		$numbers   = array(
			'found'             => $counts['found'],
			'analysed'          => $signals['analysed'],
			'untagged'          => $signals['untagged'],
			'likely_scanned'    => $signals['likely_scanned'],
			'missing_title'     => $signals['missing_title'],
			'missing_language'  => $signals['missing_language'],
			'forms'             => $signals['forms'],
			'fix'               => $counts['suggestions']['fix'],
			'probably_exempt'   => $counts['suggestions']['probably_exempt'],
			'archive_candidate' => $counts['suggestions']['archive_candidate'],
			'undecided'         => isset( $decisions['undecided'] ) ? $decisions['undecided'] : 0,
		);
		foreach ( $numbers as $key => $value ) {
			$row[ $key ] = (int) $value;
		}
		$row['documents']       = array_sum( $decisions );
		$row['decided']         = $row['documents'] - $row['undecided'];
		$row['decided_percent'] = self::decided_percent( $row['decided'], $row['documents'] );

		$state                     = Queue_Runner::get_state();
		$row['last_full_scan_gmt'] = (string) $state['last_full_scan_gmt'];
		if ( 'idle' === $state['phase'] ) {
			$row['scan_state'] = 'idle';
		} else {
			$row['scan_state'] = $state['paused'] ? 'paused' : 'running';
		}
		return $row;
	}

	/**
	 * Share of documents with a staff decision, rounded to a whole percent.
	 *
	 * @param int $decided   Documents decided.
	 * @param int $documents All documents.
	 * @return int
	 */
	public static function decided_percent( $decided, $documents ) {
		$documents = absint( $documents );
		if ( 0 === $documents ) {
			return 0;
		}
		return (int) round( absint( $decided ) * 100 / $documents );
	}

	/**
	 * Runs one batch of a task on the next ten sites and stores their rows in the report.
	 *
	 * @param string $task   One of TASKS.
	 * @param int    $offset Sites already done.
	 * @return array{task: string, offset: int, processed: int, next_offset: int, total: int, done: bool, counts: array<string, int>}
	 * @throws \InvalidArgumentException When the task is not one of TASKS.
	 */
	public static function run_batch( $task, $offset ) {
		if ( ! in_array( $task, self::TASKS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown network task.' );
		}
		$offset = absint( $offset );
		$total  = self::site_count();
		$ids    = self::site_ids( $offset, self::BATCH );
		$counts = array(
			'set_up'          => 0,
			'started'         => 0,
			'already_running' => 0,
		);

		$report = self::cached();
		if ( 'refresh' === $task && ( null === $report || 0 === $offset ) ) {
			$report = self::empty_report( $total );
		} elseif ( null === $report ) {
			// Set up or queue before any refresh: the rows of the sites they touch, and no refresh in progress.
			$report                = self::empty_report( $total );
			$report['next_offset'] = null;
		}

		foreach ( $ids as $site_id ) {
			switch_to_blog( $site_id );
			try {
				if ( 'setup' === $task && ! self::site_has_tables() ) {
					Installer::install();
					++$counts['set_up'];
				} elseif ( 'queue' === $task ) {
					// start() installs the tables first on a site that has none yet (the plugin is network-active).
					$outcome = ( new Queue_Runner() )->start( get_current_user_id() );
					++$counts[ 'started' === $outcome['result'] ? 'started' : 'already_running' ];
				}
				$report['rows'][ $site_id ] = self::current_site_row();
			} finally {
				restore_current_blog();
			}
		}

		$next = $offset + count( $ids );
		$done = count( $ids ) < self::BATCH || $next >= $total;
		if ( 'refresh' === $task ) {
			$report['total']       = $total;
			$report['next_offset'] = $done ? null : $next;
			if ( $done ) {
				$report['finished_gmt'] = current_time( 'mysql', true );
			}
		}
		ksort( $report['rows'] );
		set_site_transient( self::CACHE, $report, 12 * HOUR_IN_SECONDS );

		return array(
			'task'        => $task,
			'offset'      => $offset,
			'processed'   => count( $ids ),
			'next_offset' => $next,
			'total'       => $total,
			'done'        => $done,
			'counts'      => $counts,
		);
	}

	/**
	 * A report with no rows yet.
	 *
	 * @param int $total Sites in the network when the refresh began.
	 * @return array<string, mixed>
	 */
	private static function empty_report( $total ) {
		return array(
			'rows'         => array(),
			'started_gmt'  => current_time( 'mysql', true ),
			'finished_gmt' => '',
			'next_offset'  => 0,
			'total'        => absint( $total ),
		);
	}

	/**
	 * The cached report, or null when there is none.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, started_gmt: string, finished_gmt: string, next_offset: int|null, total: int}|null
	 */
	public static function cached() {
		$report = get_site_transient( self::CACHE );
		if ( ! is_array( $report ) || ! isset( $report['rows'] ) || ! is_array( $report['rows'] ) ) {
			return null;
		}

		$rows = array();
		foreach ( $report['rows'] as $site_id => $row ) {
			if ( is_array( $row ) && isset( $row['site_id'] ) ) {
				$rows[ absint( $site_id ) ] = $row;
			}
		}
		ksort( $rows );

		return array(
			'rows'         => $rows,
			'started_gmt'  => isset( $report['started_gmt'] ) ? (string) $report['started_gmt'] : '',
			'finished_gmt' => isset( $report['finished_gmt'] ) ? (string) $report['finished_gmt'] : '',
			'next_offset'  => isset( $report['next_offset'] ) && null !== $report['next_offset'] ? absint( $report['next_offset'] ) : null,
			'total'        => isset( $report['total'] ) ? absint( $report['total'] ) : 0,
		);
	}

	/**
	 * Rows of the cached report by site ID, in site ID order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows() {
		$report = self::cached();
		return null === $report ? array() : $report['rows'];
	}

	/**
	 * The totals row: sums over the sites that are set up, decided % from the sums.
	 *
	 * @param array<int, array<string, mixed>> $rows Site rows.
	 * @return array<string, int>
	 */
	public static function totals( array $rows ) {
		$totals = array_fill_keys( self::COUNTS, 0 );
		$totals = array_merge(
			array(
				'sites'  => 0,
				'set_up' => 0,
			),
			$totals,
			array(
				'decided'   => 0,
				'documents' => 0,
			)
		);
		foreach ( $rows as $row ) {
			++$totals['sites'];
			if ( empty( $row['set_up'] ) ) {
				continue;
			}
			++$totals['set_up'];
			foreach ( array_merge( self::COUNTS, array( 'decided', 'documents' ) ) as $key ) {
				$totals[ $key ] += isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
			}
		}
		$totals['decided_percent'] = self::decided_percent( $totals['decided'], $totals['documents'] );
		return $totals;
	}

	/**
	 * The CSV columns (also the WP-CLI table fields) and their labels.
	 *
	 * @return array<string, string>
	 */
	public static function csv_columns() {
		return array(
			'site_id'            => __( 'Site ID', 'foliosift-pdf-accessibility-scanner' ),
			'site_name'          => __( 'Site', 'foliosift-pdf-accessibility-scanner' ),
			'site_url'           => __( 'Site address', 'foliosift-pdf-accessibility-scanner' ),
			'set_up'             => __( 'Set up', 'foliosift-pdf-accessibility-scanner' ),
			'pdfs_found'         => __( 'PDFs found', 'foliosift-pdf-accessibility-scanner' ),
			'analysed'           => __( 'Analysed', 'foliosift-pdf-accessibility-scanner' ),
			'untagged'           => __( 'Untagged', 'foliosift-pdf-accessibility-scanner' ),
			'likely_scanned'     => __( 'Likely scanned', 'foliosift-pdf-accessibility-scanner' ),
			'missing_title'      => __( 'Missing title', 'foliosift-pdf-accessibility-scanner' ),
			'missing_language'   => __( 'Missing language', 'foliosift-pdf-accessibility-scanner' ),
			'with_forms'         => __( 'With form fields', 'foliosift-pdf-accessibility-scanner' ),
			'suggested_fix'      => __( 'Suggested: fix', 'foliosift-pdf-accessibility-scanner' ),
			'probably_exempt'    => __( 'Suggested: probably exempt', 'foliosift-pdf-accessibility-scanner' ),
			'archive_candidates' => __( 'Suggested: archive candidate', 'foliosift-pdf-accessibility-scanner' ),
			'undecided'          => __( 'Undecided', 'foliosift-pdf-accessibility-scanner' ),
			'decided_percent'    => __( 'Decided (%)', 'foliosift-pdf-accessibility-scanner' ),
			'last_full_scan_gmt' => __( 'Last full scan (UTC)', 'foliosift-pdf-accessibility-scanner' ),
			'scan_state'         => __( 'Scan', 'foliosift-pdf-accessibility-scanner' ),
		);
	}

	/**
	 * Which row number each CSV column takes, for the columns that carry one of the counts.
	 *
	 * @return array<string, string> CSV column => row key.
	 */
	private static function count_columns() {
		return array(
			'pdfs_found'         => 'found',
			'analysed'           => 'analysed',
			'untagged'           => 'untagged',
			'likely_scanned'     => 'likely_scanned',
			'missing_title'      => 'missing_title',
			'missing_language'   => 'missing_language',
			'with_forms'         => 'forms',
			'suggested_fix'      => 'fix',
			'probably_exempt'    => 'probably_exempt',
			'archive_candidates' => 'archive_candidate',
			'undecided'          => 'undecided',
			'decided_percent'    => 'decided_percent',
		);
	}

	/**
	 * The CSV cells of one site row (machine values: numbers, yes/no, keys, UTC dates).
	 *
	 * @param array<string, mixed> $row Site row.
	 * @return array<string, string>
	 */
	public static function site_cells( array $row ) {
		$set_up = ! empty( $row['set_up'] );
		$cells  = array(
			'site_id'            => (string) absint( $row['site_id'] ),
			'site_name'          => (string) $row['name'],
			'site_url'           => (string) $row['url'],
			'set_up'             => $set_up ? 'yes' : 'no',
			'last_full_scan_gmt' => $set_up ? (string) $row['last_full_scan_gmt'] : '',
			'scan_state'         => $set_up && in_array( $row['scan_state'], self::SCAN_STATES, true ) ? (string) $row['scan_state'] : '',
		);
		foreach ( self::count_columns() as $column => $key ) {
			$cells[ $column ] = $set_up ? (string) (int) $row[ $key ] : '';
		}
		return self::ordered( $cells );
	}

	/**
	 * The CSV cells of the totals row.
	 *
	 * @param array<string, int> $totals From totals().
	 * @return array<string, string>
	 */
	public static function total_cells( array $totals ) {
		$cells = array(
			'site_id'            => '',
			'site_name'          => sprintf(
				/* translators: %s: number of sites. */
				_n( 'All sites (%s site)', 'All sites (%s sites)', $totals['sites'], 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $totals['sites'] )
			),
			'site_url'           => '',
			'set_up'             => (string) $totals['set_up'],
			'last_full_scan_gmt' => '',
			'scan_state'         => '',
		);
		foreach ( self::count_columns() as $column => $key ) {
			$cells[ $column ] = (string) (int) $totals[ $key ];
		}
		return self::ordered( $cells );
	}

	/**
	 * Cells in the order of csv_columns().
	 *
	 * @param array<string, string> $cells Cells by column.
	 * @return array<string, string>
	 */
	private static function ordered( array $cells ) {
		$ordered = array();
		foreach ( array_keys( self::csv_columns() ) as $column ) {
			$ordered[ $column ] = isset( $cells[ $column ] ) ? $cells[ $column ] : '';
		}
		return $ordered;
	}

	/**
	 * Writes the cached report as CSV: the header row, one row per site in ID order, then the
	 * totals row, so the file matches the screen. Every cell goes through the export's formula
	 * guard and through the export's CSV writer, which passes all five arguments.
	 *
	 * @param resource $out Writable stream.
	 * @param bool     $bom Whether to start with a UTF-8 byte order mark.
	 * @return int Rows written, the header not counted.
	 */
	public static function stream_csv( $out, $bom ) {
		if ( $bom ) {
			fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- output stream, not a file.
		}
		Csv_Exporter::write_row( $out, array_keys( self::csv_columns() ) );

		$rows    = self::rows();
		$written = 0;
		foreach ( $rows as $row ) {
			Csv_Exporter::write_row( $out, array_values( self::site_cells( $row ) ) );
			++$written;
		}
		Csv_Exporter::write_row( $out, array_values( self::total_cells( self::totals( $rows ) ) ) );
		return $written + 1;
	}

	/**
	 * Name of the network CSV: softglaze-pdft-network-{host}-{date}.csv.
	 *
	 * @return string
	 */
	public static function filename() {
		$host = wp_parse_url( network_home_url(), PHP_URL_HOST );
		$host = is_string( $host ) && '' !== $host ? $host : 'network';
		return sanitize_file_name( 'softglaze-pdft-network-' . $host . '-' . wp_date( 'Y-m-d' ) . '.csv' );
	}

	/**
	 * Callback of wp_delete_site: removes the deleted site's row from the cached report.
	 *
	 * @param \WP_Site $site The deleted site.
	 * @return void
	 */
	public static function forget_site( $site ) {
		if ( ! ( $site instanceof \WP_Site ) ) {
			return;
		}
		$report = get_site_transient( self::CACHE );
		if ( ! is_array( $report ) || ! isset( $report['rows'] ) || ! is_array( $report['rows'] ) || ! isset( $report['rows'][ (int) $site->blog_id ] ) ) {
			return;
		}
		unset( $report['rows'][ (int) $site->blog_id ] );
		set_site_transient( self::CACHE, $report, 12 * HOUR_IN_SECONDS );
	}
}
