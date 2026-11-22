<?php
/**
 * The `wp softglaze-pdft` command.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Cli;

use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Network\Network_Report;
use SoftGlaze\PdfTriage\Pdf_Analyser;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Triage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scans the PDF files of this site, shows the counts, exports CSV and prints the network report.
 *
 * The network report is for a multisite network with the plugin network-activated.
 *
 * Everything runs on this server. The scan uses the same runner and lock as WP-Cron and the
 * Media > PDF Accessibility screen. Files on other sites are listed, never downloaded.
 */
final class Command {

	/**
	 * Root of the command.
	 */
	const NAME = 'softglaze-pdft';

	/**
	 * Smallest and largest --max-memory, in MB.
	 */
	const MEMORY_RANGE = array( 64, 16384 );

	/**
	 * A progress line after this many files read.
	 */
	const PROGRESS_EVERY = 25;

	/**
	 * Registers the command. Called only when WP-CLI runs (Plugin::register_cli()).
	 *
	 * @return void
	 */
	public static function register() {
		\WP_CLI::add_command( self::NAME, self::class );
	}

	/**
	 * Runs a scan of this site to the end.
	 *
	 * Media Library and content discovery, analysis of every waiting file, and the suggestions.
	 * The runner and its lock are the ones WP-Cron and the PDF Accessibility screen use; here a
	 * batch has no time limit, and its lock lasts an hour from one file to the next (in a web
	 * request, five minutes or the time limit plus a minute), so WP-Cron waits while one large
	 * file is read. A scan already in progress
	 * is continued, and a paused one is resumed. While another batch holds the lock, nothing is
	 * read and the command stops with exit code 1.
	 *
	 * WP-CLI runs PHP without a memory limit. A file is read only when the memory it may need
	 * fits under a ceiling: by default the limit WordPress allows for heavy admin work
	 * (WP_MAX_MEMORY_LIMIT, or 256 MB when that is unlimited too). --max-memory sets the ceiling
	 * for this run. Files that need more wait as "deferred for memory".
	 *
	 * ## OPTIONS
	 *
	 * [--analyse-only]
	 * : Skip discovery and read only the files that wait for analysis.
	 *
	 * [--max-mb=<n>]
	 * : Largest file read in this run, in MB, from 1 to 256. Default: the "Largest file to read" setting.
	 *
	 * [--batch=<n>]
	 * : Files read between two saves of the scan position, from 1 to 100. Default: the batch size setting.
	 *
	 * [--max-memory=<n>]
	 * : Memory in MB that one file may need, from 64 to 16384, while PHP has no memory limit.
	 *
	 * ## EXAMPLES
	 *
	 *     wp softglaze-pdft scan
	 *     wp softglaze-pdft scan --analyse-only --max-mb=100 --max-memory=1024
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 * @return void
	 */
	public function scan( $args, $assoc_args ) {
		$max_mb       = self::int_option( $assoc_args, 'max-mb', 1, 256 );
		$batch        = self::int_option( $assoc_args, 'batch', 1, 100 );
		$ceiling_mb   = self::int_option( $assoc_args, 'max-memory', self::MEMORY_RANGE[0], self::MEMORY_RANGE[1] );
		$analyse_only = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'analyse-only', false );

		Installer::maybe_install();

		$analyser = Pdf_Analyser::from_settings( $max_mb, $ceiling_mb );
		$runner   = new Queue_Runner( null, null, new Document_Analysis( $analyser ) );
		if ( null !== $batch ) {
			$runner->set_batch_size( $batch );
		}

		\WP_CLI::log(
			sprintf(
				/* translators: %s: size such as "20 MB". */
				__( 'Largest file read in this run: %s.', 'foliosift-pdf-accessibility-scanner' ),
				size_format( $analyser->max_bytes() )
			)
		);
		if ( Pdf_Analyser::limit_is_unlimited() ) {
			\WP_CLI::log(
				sprintf(
					/* translators: %s: memory size such as "256 MB". */
					__( 'PHP runs with no memory limit here, so a file is read only when the memory it may need fits under %s. Set another ceiling with --max-memory=<MB>.', 'foliosift-pdf-accessibility-scanner' ),
					size_format( $analyser->ceiling() )
				)
			);
		}

		$state = Queue_Runner::get_state();
		if ( 'idle' === $state['phase'] || 'recompute' === $state['mode'] ) {
			$runner->start( get_current_user_id(), $analyse_only ? 'analyse_only' : 'full' );
			\WP_CLI::log( $analyse_only ? __( 'Reading the files that wait for analysis.', 'foliosift-pdf-accessibility-scanner' ) : __( 'Scan started.', 'foliosift-pdf-accessibility-scanner' ) );
		} elseif ( $state['paused'] ) {
			$runner->resume();
			\WP_CLI::log( __( 'The paused scan is resumed from where it stopped.', 'foliosift-pdf-accessibility-scanner' ) );
		} else {
			\WP_CLI::log( __( 'A scan is already in progress; this command continues it.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		// One tick of WP-CLI works a whole phase, so the files read are counted as they are stored.
		$read     = 0;
		$listener = static function () use ( &$read ) {
			++$read;
			if ( 0 === $read % self::PROGRESS_EVERY ) {
				/* translators: %s: number of files. */
				\WP_CLI::log( sprintf( __( 'Files read so far: %s.', 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( $read ) ) );
			}
		};
		add_action( 'softglaze_pdft_document_analysed', $listener );
		$state = $this->run( $runner );
		remove_action( 'softglaze_pdft_document_analysed', $listener );

		$this->report( $state, $analyser );
	}

	/**
	 * Shows the scan state and the number of files by status, suggestion and decision.
	 *
	 * The groups are the analysis status, the suggestion, the staff decision and the staff status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp softglaze-pdft status
	 *     wp softglaze-pdft status --format=json
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$format = isset( $assoc_args['format'] ) && is_scalar( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( __( '--format must be table or json.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		Installer::maybe_install();
		$state  = Queue_Runner::get_state();
		$counts = ( new Repository() )->group_counts();
		$total  = array_sum( $counts['analysis'] );

		if ( 'json' === $format ) {
			$filled = array(
				'analysis'   => array_fill_keys( Document_Query::SCAN_STATUSES, 0 ),
				'suggestion' => array_fill_keys( Document_Query::SUGGESTIONS, 0 ),
				'decision'   => array_fill_keys( Triage::DECISIONS, 0 ),
				'workflow'   => array_fill_keys( Triage::STATUSES, 0 ),
			);
			foreach ( $filled as $group => $values ) {
				$filled[ $group ] = array_merge( $values, $counts[ $group ] );
			}
			\WP_CLI::line(
				(string) wp_json_encode(
					array(
						'documents'  => $total,
						'scan'       => array(
							'phase'              => $state['phase'],
							'step'               => $state['step'],
							'mode'               => $state['mode'],
							'paused'             => (bool) $state['paused'],
							'run_id'             => $state['run_id'],
							'started_gmt'        => $state['started_gmt'],
							'last_tick_gmt'      => $state['last_tick_gmt'],
							'finished_gmt'       => $state['finished_gmt'],
							'last_full_scan_gmt' => $state['last_full_scan_gmt'],
							'counts'             => $state['counts'],
						),
						'analysis'   => $filled['analysis'],
						'suggestion' => $filled['suggestion'],
						'decision'   => $filled['decision'],
						'workflow'   => $filled['workflow'],
					)
				)
			);
			return;
		}

		if ( 'idle' === $state['phase'] ) {
			$running = __( 'not running', 'foliosift-pdf-accessibility-scanner' );
		} elseif ( $state['paused'] ) {
			$running = __( 'paused', 'foliosift-pdf-accessibility-scanner' );
		} else {
			$running = __( 'running', 'foliosift-pdf-accessibility-scanner' );
		}
		\WP_CLI::log(
			sprintf(
				/* translators: 1: "running", "paused" or "not running". 2: date and time in UTC, or "never". 3: number of files. */
				__( 'Scan: %1$s. Last full scan: %2$s. PDF files in the list: %3$s.', 'foliosift-pdf-accessibility-scanner' ),
				$running,
				'' === $state['last_full_scan_gmt'] ? __( 'never', 'foliosift-pdf-accessibility-scanner' ) : $state['last_full_scan_gmt'] . ' UTC',
				number_format_i18n( $total )
			)
		);

		$items = array();
		foreach ( $counts as $group => $values ) {
			foreach ( $values as $value => $count ) {
				$items[] = array(
					'group' => $group,
					'value' => $value,
					'count' => $count,
				);
			}
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'group', 'value', 'count' ) );
	}

	/**
	 * Prints the documents list as CSV to STDOUT.
	 *
	 * No file is written on the server. The columns and values are those of the Export tab, and
	 * the rows are in document ID order.
	 *
	 * ## OPTIONS
	 *
	 * [--decision=<decision>]
	 * : Only files with this decision: undecided, fix, probably_exempt or archive_candidate.
	 *
	 * [--suggestion=<suggestion>]
	 * : Only files with this suggestion: needs_profile, probably_exempt, archive_candidate, fix, needs_answers, or none for files without one yet.
	 *
	 * [--status=<status>]
	 * : Only files with this status: not_started, in_progress, with_vendor, remediated, checked, retired or no_action.
	 *
	 * [--[no-]bom]
	 * : Start the output with a UTF-8 byte order mark. Default: the "Byte order mark" setting.
	 *
	 * ## EXAMPLES
	 *
	 *     wp softglaze-pdft export > pdf-files.csv
	 *     wp softglaze-pdft export --suggestion=fix --no-bom > fix.csv
	 *     wp --url=https://example.org/site2/ softglaze-pdft export > site2.csv
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 * @return void
	 */
	public function export( $args, $assoc_args ) {
		$filters = array(
			'decision'   => array( 'decision', Triage::DECISIONS ),
			'suggestion' => array( 'suggestion', Document_Query::SUGGESTIONS ),
			'status'     => array( 'workflow', Triage::STATUSES ),
		);
		$view    = array();
		foreach ( $filters as $option => $filter ) {
			if ( ! isset( $assoc_args[ $option ] ) ) {
				continue;
			}
			$value = is_scalar( $assoc_args[ $option ] ) ? (string) $assoc_args[ $option ] : '';
			if ( ! in_array( $value, $filter[1], true ) ) {
				\WP_CLI::error(
					sprintf(
						/* translators: 1: option name such as "--decision". 2: the allowed values, separated by commas. */
						__( 'Unknown value for %1$s. Use one of: %2$s.', 'foliosift-pdf-accessibility-scanner' ),
						'--' . $option,
						implode( ', ', $filter[1] )
					)
				);
			}
			$view[ $filter[0] ] = $value;
		}
		$bom = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'bom', (bool) Settings::get( 'csv_bom' ) );

		Installer::maybe_install();
		$ids = ( new Document_Query( $view ) )->ids();

		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- output stream, not a file.
		if ( false === $out ) {
			\WP_CLI::error( __( 'The output could not be opened.', 'foliosift-pdf-accessibility-scanner' ) );
		}
		Csv_Exporter::stream( $out, $ids, Csv_Exporter::columns(), $bom );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- output stream, not a file.
	}

	/**
	 * Prints the network report: the totals of each site and of the network.
	 *
	 * Multisite only, with the plugin network-activated. Every site is read again, ten at a time,
	 * on this server; the result is also the report that Network Admin > Sites > PDF Accessibility
	 * report shows. A site without the plugin's tables is listed as not set up. Nothing is sent
	 * anywhere.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp softglaze-pdft network-report
	 *     wp softglaze-pdft network-report --format=csv > network-report.csv
	 *
	 * @subcommand network-report
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 * @return void
	 */
	public function network_report( $args, $assoc_args ) {
		if ( ! is_multisite() ) {
			\WP_CLI::error( __( 'The network report needs a multisite network. On a single site, use: wp softglaze-pdft status', 'foliosift-pdf-accessibility-scanner' ) );
		}
		if ( ! Network_Report::available() ) {
			\WP_CLI::error( __( 'The network report needs Foliosift to be network-activated: wp plugin activate foliosift-pdf-accessibility-scanner --network', 'foliosift-pdf-accessibility-scanner' ) );
		}
		$format = isset( $assoc_args['format'] ) && is_scalar( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( ! in_array( $format, array( 'table', 'csv' ), true ) ) {
			\WP_CLI::error(
				sprintf(
					/* translators: 1: option name such as "--format". 2: the allowed values, separated by commas. */
					__( 'Unknown value for %1$s. Use one of: %2$s.', 'foliosift-pdf-accessibility-scanner' ),
					'--format',
					'table, csv'
				)
			);
		}

		$offset = 0;
		do {
			$result = Network_Report::run_batch( 'refresh', $offset );
			$offset = (int) $result['next_offset'];
		} while ( ! $result['done'] );

		if ( 'csv' === $format ) {
			$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- output stream, not a file.
			if ( false === $out ) {
				\WP_CLI::error( __( 'The output could not be opened.', 'foliosift-pdf-accessibility-scanner' ) );
			}
			Network_Report::stream_csv( $out, (bool) Settings::get( 'csv_bom' ) );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- output stream, not a file.
			return;
		}

		$rows  = Network_Report::rows();
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = Network_Report::site_cells( $row );
		}
		$items[] = Network_Report::total_cells( Network_Report::totals( $rows ) );
		\WP_CLI\Utils\format_items( 'table', $items, array_keys( Network_Report::csv_columns() ) );
	}

	/**
	 * Ticks the runner until the scan is idle. Stops with an error when another batch holds the
	 * lock, staff pause the scan, or the runner can no longer save its position.
	 *
	 * @param Queue_Runner $runner Runner.
	 * @return array<string, mixed> The state at the end.
	 */
	private function run( Queue_Runner $runner ) {
		$last = '';
		while ( true ) {
			$outcome = $runner->tick( 'cli' );
			$state   = $outcome['state'];

			if ( 'busy' === $outcome['result'] ) {
				\WP_CLI::error( __( 'Another Foliosift batch is running on this site, started by WP-Cron, the PDF Accessibility screen or another WP-CLI run, so this command read nothing. Run the command again when that batch has finished, or pause the scan on the Overview tab first. A WP-CLI run stopped before it finished holds the scan for up to an hour.', 'foliosift-pdf-accessibility-scanner' ) );
			}
			if ( in_array( $outcome['result'], array( 'lost_lock', 'not_saved' ), true ) ) {
				\WP_CLI::error( __( 'Another process took over the scan, so this command stopped. The scan goes on there.', 'foliosift-pdf-accessibility-scanner' ) );
			}
			if ( 'paused' === $outcome['result'] || ( 'idle' !== $state['phase'] && $state['paused'] ) ) {
				\WP_CLI::error( __( 'The scan was paused on the PDF Accessibility screen. Run this command again to resume it.', 'foliosift-pdf-accessibility-scanner' ) );
			}

			$line = self::progress( $state );
			if ( '' !== $line && $line !== $last ) {
				\WP_CLI::log( $line );
				$last = $line;
			}
			if ( 'idle' === $state['phase'] ) {
				return $state;
			}
		}
	}

	/**
	 * One line about the phase the scan has reached.
	 *
	 * @param array<string, mixed> $state Runner state.
	 * @return string
	 */
	private static function progress( array $state ) {
		$counts = $state['counts'];
		switch ( $state['phase'] ) {
			case 'discover_media':
				/* translators: %s: number of files. */
				return sprintf( _n( 'Media Library: %s PDF file found so far.', 'Media Library: %s PDF files found so far.', (int) $counts['found'], 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( (int) $counts['found'] ) );
			case 'discover_links':
				/* translators: %s: number of files. */
				return sprintf( _n( 'Media Library: %s PDF file found. Looking for links to PDF files in content, menus and widgets.', 'Media Library: %s PDF files found. Looking for links to PDF files in content, menus and widgets.', (int) $counts['found'], 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( (int) $counts['found'] ) );
			case 'analyse':
				/* translators: %s: number of files. */
				return sprintf( __( 'Reading the files that wait for analysis: %s.', 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( (int) $state['queue_total'] ) );
			case 'finishing':
				return __( 'Finishing: removing links that are gone and working out the suggestions.', 'foliosift-pdf-accessibility-scanner' );
		}
		return '';
	}

	/**
	 * The result of the run, and what waits because of a limit.
	 *
	 * @param array<string, mixed> $state    State at the end.
	 * @param Pdf_Analyser         $analyser The run's analyser.
	 * @return void
	 */
	private function report( array $state, Pdf_Analyser $analyser ) {
		// The run's "skipped" counter counts a deferred file once per pass, so waiting files are counted from the table.
		$counts = $state['counts'];
		\WP_CLI::success(
			sprintf(
				/* translators: 1: files found in the Media Library. 2: files read. 3: files that could not be read. */
				__( 'Scan finished. Media Library files found: %1$s. Read: %2$s. Could not be read: %3$s.', 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( (int) $counts['found'] ),
				number_format_i18n( (int) $counts['analysed'] ),
				number_format_i18n( (int) $counts['failed'] )
			)
		);

		$repository = new Repository();
		$deferred   = $repository->count_statuses( array( 'deferred_memory' ) );
		if ( $deferred > 0 ) {
			if ( Pdf_Analyser::limit_is_unlimited() ) {
				$message = sprintf(
					/* translators: 1: number of files. 2: memory size such as "256 MB". */
					_n( '%1$s file needs more memory than the ceiling of %2$s and was not read. Run the scan again with a higher --max-memory=<MB> to read it.', '%1$s files need more memory than the ceiling of %2$s and were not read. Run the scan again with a higher --max-memory=<MB> to read them.', $deferred, 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( $deferred ),
					size_format( $analyser->ceiling() )
				);
			} else {
				$message = sprintf(
					/* translators: %s: number of files. */
					_n( '%s file needs more memory than the PHP memory limit leaves free and was not read.', '%s files need more memory than the PHP memory limit leaves free and were not read.', $deferred, 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( $deferred )
				);
			}
			\WP_CLI::warning( $message );
		}

		$too_large = $repository->count_statuses( array( 'too_large' ) );
		if ( $too_large > 0 ) {
			\WP_CLI::warning(
				sprintf(
					/* translators: 1: number of files. 2: size such as "20 MB". */
					_n( '%1$s file is larger than %2$s and was not read. Use --max-mb to read larger files in one run.', '%1$s files are larger than %2$s and were not read. Use --max-mb to read larger files in one run.', $too_large, 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( $too_large ),
					size_format( $analyser->max_bytes() )
				)
			);
		}
	}

	/**
	 * A whole-number option within a range, or null when it is not given. Anything else stops
	 * the command before it does any work.
	 *
	 * @param array<string, mixed> $assoc_args Options.
	 * @param string               $name       Option name without the dashes.
	 * @param int                  $min        Smallest value.
	 * @param int                  $max        Largest value.
	 * @return int|null
	 */
	private static function int_option( array $assoc_args, $name, $min, $max ) {
		if ( ! isset( $assoc_args[ $name ] ) ) {
			return null;
		}
		$value = is_scalar( $assoc_args[ $name ] ) ? trim( (string) $assoc_args[ $name ] ) : '';
		if ( 1 !== preg_match( '/^\d{1,6}$/', $value ) || (int) $value < $min || (int) $value > $max ) {
			\WP_CLI::error(
				sprintf(
					/* translators: 1: option name such as "--max-mb". 2: smallest value. 3: largest value. */
					__( '%1$s must be a whole number from %2$s to %3$s.', 'foliosift-pdf-accessibility-scanner' ),
					'--' . $name,
					number_format_i18n( $min ),
					number_format_i18n( $max )
				)
			);
		}
		return (int) $value;
	}
}
