<?php
/**
 * The WP-CLI command and the memory ceiling the analyser
 * uses when PHP runs without a memory limit, as it always does under WP-CLI.
 *
 * WP-CLI itself is not loaded in PHPUnit; tests/helpers/class-wp-cli-stub.php stands in for the
 * few WP-CLI functions the command calls, and records what it prints.
 *
 * @package SoftGlaze\PdfTriage
 */

require_once __DIR__ . '/helpers/class-wp-cli-stub.php';

use SoftGlaze\PdfTriage\Cli\Command;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Pdf_Analyser;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;

/**
 * Scan, status and export through the command, the lock, and the CLI memory ceiling with F30.
 */
class CliTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * memory_limit before the test.
	 *
	 * @var string
	 */
	private $memory_limit = '';

	/**
	 * Clean scan state, no cron events, an administrator, and an empty WP-CLI log.
	 */
	public function set_up() {
		parent::set_up();
		$this->memory_limit = (string) ini_get( 'memory_limit' );
		delete_option( Settings::OPTION );
		delete_option( Queue_Runner::STATE_OPTION );
		Queue_Runner::delete_lock();
		_set_cron_array( array() );
		update_option( 'timezone_string', 'America/Chicago' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		WP_CLI::reset();
	}

	/**
	 * Removes the files, the lock and the state, and puts memory_limit back.
	 */
	public function tear_down() {
		ini_set( 'memory_limit', $this->memory_limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test restores the limit it changed.
		$this->remove_fixture_files();
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::STATE_OPTION );
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * Runs a subcommand and returns what stopped it, if anything.
	 *
	 * @param string               $subcommand scan, status or export.
	 * @param array<string, mixed> $assoc_args Options.
	 * @return string|null The error message, or null when it ended normally.
	 */
	private static function run_command( $subcommand, array $assoc_args = array() ) {
		try {
			( new Command() )->$subcommand( array(), $assoc_args );
		} catch ( WP_CLI\ExitException $e ) {
			return $e->getMessage();
		}
		return null;
	}

	/**
	 * Runs `export` and returns the CSV it printed.
	 *
	 * @param array<string, mixed> $assoc_args Options.
	 * @return string
	 */
	private static function run_export( array $assoc_args ) {
		ob_start();
		$error = self::run_command( 'export', $assoc_args );
		$out   = (string) ob_get_clean();
		if ( null !== $error ) {
			throw new RuntimeException( 'export stopped: ' . $error );
		}
		return $out;
	}

	/**
	 * Data rows of a CSV text (header and BOM removed).
	 *
	 * @param string $csv CSV text.
	 * @return array<int, array<int, string>>
	 */
	private static function data_rows( $csv ) {
		if ( 0 === strpos( $csv, "\xEF\xBB\xBF" ) ) {
			$csv = substr( $csv, 3 );
		}
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test reads a memory stream.
		fwrite( $handle, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- test writes a memory stream.
		rewind( $handle );
		$rows = array();
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- reading a CSV.
			$rows[] = $line;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test reads a memory stream.
		array_shift( $rows );
		return $rows;
	}

	/**
	 * Every message text the command printed, one string.
	 *
	 * @return string
	 */
	private static function printed() {
		$text = array();
		foreach ( WP_CLI::$log as $entry ) {
			$text[] = is_string( $entry[1] ) ? $entry[1] : wp_json_encode( $entry[1] );
		}
		return implode( "\n", $text );
	}

	/**
	 * The command is registered only when WP-CLI runs, under the root `softglaze-pdft`, with the
	 * subcommands of section 14; `network_report` is named `network-report` through @subcommand.
	 */
	public function test_command_is_registered_only_under_wp_cli() {
		$this->assertFalse( defined( 'WP_CLI' ) && WP_CLI, 'PHPUnit is not WP-CLI' );
		WP_CLI::$commands = array();
		Plugin::register_cli();
		$this->assertSame( array(), WP_CLI::$commands, 'nothing registered without the WP_CLI constant' );

		Command::register();
		$this->assertSame( array( 'softglaze-pdft' => Command::class ), WP_CLI::$commands );

		$public = array();
		foreach ( ( new ReflectionClass( Command::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( ! $method->isStatic() && 0 !== strpos( $method->getName(), '__' ) ) {
				$public[] = $method->getName();
			}
		}
		sort( $public );
		$this->assertSame( array( 'export', 'network_report', 'scan', 'status' ), $public, 'every public method is a subcommand' );
		$doc = (string) ( new ReflectionMethod( Command::class, 'network_report' ) )->getDocComment();
		$this->assertMatchesRegularExpression( '/^\s*\*\s*@subcommand network-report$/m', $doc );
	}

	/**
	 * Section 14: `network-report` is for a multisite network; on a single site it stops with a
	 * clear message and prints nothing else.
	 */
	public function test_network_report_on_a_single_site_stops_with_a_message() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only (NetworkReportTest covers multisite).' );
		}
		$error = self::run_command( 'network_report' );
		$this->assertNotNull( $error );
		$this->assertStringContainsString( 'multisite network', $error );
		$this->assertSame( array(), WP_CLI::messages( 'success' ) );
		$this->assertFalse( get_site_transient( 'softglaze_pdft_network_report' ) );
	}

	/**
	 * `scan` runs the same runner to completion on fixtures, with no time budget, and leaves
	 * no batch event behind.
	 */
	public function test_scan_runs_to_completion_on_fixtures() {
		$files = array();
		foreach ( array( 'tagged-en.pdf', 'untagged-en.pdf', 'encrypted-user.pdf', 'truncated.pdf', 'form-fields.pdf', 'hostile-strings.pdf' ) as $file ) {
			$files[ $file ] = $this->import_file( self::fixture( $file ) );
		}

		$this->assertNull( self::run_command( 'scan' ) );

		$state = Queue_Runner::get_state();
		$this->assertSame( 'idle', $state['phase'] );
		$this->assertSame( 6, (int) $state['counts']['found'] );
		$this->assertNotSame( '', $state['last_full_scan_gmt'] );
		$this->assertFalse( wp_next_scheduled( Queue_Runner::BATCH_HOOK ) );
		$this->assertFalse( ( new Queue_Runner() )->holds_lock() );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, Queue_Runner::LOCK_OPTION ) ), 'the lock is released' );

		$manifest = array();
		foreach ( self::manifest() as $row ) {
			$manifest[ $row['file'] ] = $row;
		}
		foreach ( $files as $file => $imported ) {
			$this->assertSame( $manifest[ $file ]['expected_scan_status'], self::row( $imported['document'] )['scan_status'], $file );
		}

		$printed = self::printed();
		$this->assertStringContainsString( 'Scan finished', $printed );
		$this->assertNotSame( array(), WP_CLI::messages( 'success' ) );
		$this->assertSame( array(), WP_CLI::messages( 'error' ) );

		// A second run starts a new scan and changes nothing.
		WP_CLI::reset();
		$this->assertNull( self::run_command( 'scan', array( 'analyse-only' => true ) ) );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
		$this->assertSame( 'analysed', self::row( $files['tagged-en.pdf']['document'] )['scan_status'] );
	}

	/**
	 * S16: while a web batch holds the lock, `scan` stops with a clear message, takes
	 * nothing and reads nothing.
	 */
	public function test_scan_stops_with_a_clear_message_while_a_web_tick_holds_the_lock() {
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$web      = new Queue_Runner();
		$web->start( 0 );
		$this->assertTrue( $web->acquire_lock(), 'the web batch holds the lock' );

		$error = self::run_command( 'scan' );

		$this->assertIsString( $error );
		$this->assertStringContainsString( 'Another Foliosift batch is running on this site', $error );
		$this->assertStringContainsString( 'Run the command again', $error );
		$this->assertSame( 'queued', self::row( $imported['document'] )['scan_status'], 'no file was read' );
		$this->assertTrue( $web->refresh_lock() || $web->holds_lock(), 'the web batch still holds the lock' );
		$this->assertTrue( $web->release_lock(), 'the lock row is still the web batch\'s' );
		$this->assertNotSame( 'idle', Queue_Runner::get_state()['phase'], 'the run is left for the web batch' );
	}

	/**
	 * A paused scan is resumed by `scan` and finished.
	 */
	public function test_scan_resumes_a_paused_scan() {
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$runner   = new Queue_Runner();
		$runner->start( 0 );
		$runner->pause();

		$this->assertNull( self::run_command( 'scan' ) );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
		$this->assertSame( 'analysed', self::row( $imported['document'] )['scan_status'] );
		$this->assertStringContainsString( 'paused', self::printed() );
	}

	/**
	 * `export` prints the CSV of the same rows the Documents list shows for the same filter.
	 */
	public function test_export_row_count_equals_the_list_count() {
		$repository = new Repository();
		$plan       = array(
			array( 'fix', 'needs_answers', 'in_progress' ),
			array( 'fix', 'fix', 'not_started' ),
			array( 'undecided', 'needs_answers', 'not_started' ),
			array( 'probably_exempt', 'probably_exempt', 'checked' ),
			array( 'fix', 'needs_answers', 'in_progress' ),
			array( 'archive_candidate', 'archive_candidate', 'retired' ),
			array( 'undecided', null, 'not_started' ),
		);
		foreach ( $plan as $n => $values ) {
			$repository->upsert(
				array(
					'url_hash'        => sha1( 'cli-export:' . $n ),
					'url'             => 'http://example.org/wp-content/uploads/2020/01/cli-' . $n . '.pdf',
					'source'          => 'media',
					'scan_status'     => 'analysed',
					'triage'          => $values[0],
					'suggestion'      => $values[1],
					'workflow_status' => $values[2],
					'title'           => 'Procès-verbal ' . $n,
				)
			);
		}

		$cases = array(
			array( array(), array() ),
			array( array( 'decision' => 'fix' ), array( 'decision' => 'fix' ) ),
			array( array( 'suggestion' => 'needs_answers' ), array( 'suggestion' => 'needs_answers' ) ),
			array( array( 'status' => 'in_progress' ), array( 'workflow' => 'in_progress' ) ),
			array(
				array(
					'decision'   => 'fix',
					'suggestion' => 'needs_answers',
					'status'     => 'in_progress',
				),
				array(
					'decision'   => 'fix',
					'suggestion' => 'needs_answers',
					'workflow'   => 'in_progress',
				),
			),
			array( array( 'suggestion' => 'none' ), array( 'suggestion' => 'none' ) ),
			array( array( 'decision' => 'archive_candidate' ), array( 'decision' => 'archive_candidate' ) ),
		);
		foreach ( $cases as $case ) {
			list( $options, $view ) = $case;
			$csv   = self::run_export( $options );
			$rows  = self::data_rows( $csv );
			$list  = ( new Document_Query( $view ) )->page( 20 );
			$label = wp_json_encode( $options );
			$this->assertSame( $list['total'], count( $rows ), $label );
			$ids = array();
			foreach ( $rows as $row ) {
				$ids[] = (int) $row[0];
			}
			$expected = ( new Document_Query( $view ) )->ids();
			sort( $expected );
			$this->assertSame( $expected, $ids, $label );
		}

		// The byte order mark follows the setting unless --bom or --no-bom says otherwise.
		$this->assertSame( "\xEF\xBB\xBF", substr( self::run_export( array() ), 0, 3 ), 'the csv_bom setting is on by default' );
		$this->assertSame( 'document_id,', substr( self::run_export( array( 'bom' => false ) ), 0, 12 ) );
		update_option( Settings::OPTION, array( 'csv_bom' => false ) );
		$this->assertSame( 'document_id,', substr( self::run_export( array() ), 0, 12 ) );
		$this->assertSame( "\xEF\xBB\xBF", substr( self::run_export( array( 'bom' => true ) ), 0, 3 ) );
		$this->assertStringContainsString( 'Procès-verbal 1', self::run_export( array() ) );
	}

	/**
	 * Option values outside the allow-lists and ranges are refused with a message, never read as
	 * "no filter" or as a default.
	 */
	public function test_invalid_option_values_are_refused() {
		$cases = array(
			array( 'export', array( 'decision' => 'bogus' ), '--decision' ),
			array( 'export', array( 'suggestion' => "fix' OR 1=1" ), '--suggestion' ),
			array( 'export', array( 'status' => 'done' ), '--status' ),
			array( 'scan', array( 'max-mb' => '0' ), '--max-mb' ),
			array( 'scan', array( 'max-mb' => '257' ), '--max-mb' ),
			array( 'scan', array( 'max-mb' => '20MB' ), '--max-mb' ),
			array( 'scan', array( 'batch' => '0' ), '--batch' ),
			array( 'scan', array( 'batch' => '101' ), '--batch' ),
			array( 'scan', array( 'max-memory' => '63' ), '--max-memory' ),
			array( 'scan', array( 'max-memory' => '16385' ), '--max-memory' ),
			array( 'status', array( 'format' => 'yaml' ), '--format' ),
		);
		foreach ( $cases as $case ) {
			list( $subcommand, $options, $named ) = $case;
			ob_start();
			$error = self::run_command( $subcommand, $options );
			$out   = (string) ob_get_clean();
			$this->assertIsString( $error, wp_json_encode( $case ) );
			$this->assertStringContainsString( $named, $error, wp_json_encode( $case ) );
			$this->assertSame( '', $out, 'nothing printed before the check' );
		}
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'], 'no scan started' );
	}

	/**
	 * `status` prints the counts by analysis status, suggestion and decision, as a table or JSON.
	 */
	public function test_status_table_and_json() {
		$repository = new Repository();
		foreach ( array( array( 'analysed', 'fix', 'fix' ), array( 'analysed', 'needs_answers', 'undecided' ), array( 'corrupt', null, 'undecided' ) ) as $n => $values ) {
			$repository->upsert(
				array(
					'url_hash'    => sha1( 'cli-status:' . $n ),
					'url'         => 'http://example.org/wp-content/uploads/s-' . $n . '.pdf',
					'source'      => 'media',
					'scan_status' => $values[0],
					'suggestion'  => $values[1],
					'triage'      => $values[2],
				)
			);
		}

		$this->assertNull( self::run_command( 'status' ) );
		$tables = array();
		foreach ( WP_CLI::$log as $entry ) {
			if ( 'format_items' === $entry[0] ) {
				$tables[] = $entry[1];
			}
		}
		$this->assertCount( 1, $tables );
		$this->assertSame( 'table', $tables[0]['format'] );
		$this->assertSame( array( 'group', 'value', 'count' ), $tables[0]['fields'] );
		$counts = array();
		foreach ( $tables[0]['items'] as $item ) {
			$counts[ $item['group'] . ':' . $item['value'] ] = $item['count'];
		}
		$this->assertSame( 2, $counts['analysis:analysed'] );
		$this->assertSame( 1, $counts['analysis:corrupt'] );
		$this->assertSame( 1, $counts['suggestion:fix'] );
		$this->assertSame( 1, $counts['suggestion:none'] );
		$this->assertSame( 2, $counts['decision:undecided'] );
		$this->assertSame( 3, $counts['workflow:not_started'] );
		$this->assertStringContainsString( 'Scan: not running', self::printed() );

		WP_CLI::reset();
		$this->assertNull( self::run_command( 'status', array( 'format' => 'json' ) ) );
		$lines = WP_CLI::messages( 'line' );
		$this->assertCount( 1, $lines );
		$json = json_decode( $lines[0], true );
		$this->assertIsArray( $json );
		$this->assertSame( 3, $json['documents'] );
		$this->assertSame( 'idle', $json['scan']['phase'] );
		$this->assertSame( 2, $json['analysis']['analysed'] );
		$this->assertSame( 1, $json['suggestion']['none'] );
		$this->assertSame( 1, $json['decision']['fix'] );
		$this->assertSame( 3, $json['workflow']['not_started'] );
	}

	/**
	 * The ceiling when PHP has no memory limit: the limit WordPress allows for heavy admin work
	 * (WP_MAX_MEMORY_LIMIT through the softglaze_pdft_memory_limit filter), 256 MB when that is
	 * unlimited too; a finite memory_limit is used as it is.
	 */
	public function test_memory_ceiling_when_php_has_no_limit() {
		// The WordPress test suite defines WP_MAX_MEMORY_LIMIT as -1.
		$this->assertSame( '-1', (string) WP_MAX_MEMORY_LIMIT );
		$this->assertSame( 256 * MB_IN_BYTES, Pdf_Analyser::unlimited_ceiling() );
		$filter = static function () {
			return '512M';
		};
		add_filter( 'softglaze_pdft_memory_limit', $filter );
		$this->assertSame( 512 * MB_IN_BYTES, Pdf_Analyser::unlimited_ceiling() );
		remove_filter( 'softglaze_pdft_memory_limit', $filter );

		ini_set( 'memory_limit', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test stands in for WP-CLI, which sets this.
		$analyser = new Pdf_Analyser( 20 * MB_IN_BYTES );
		$this->assertLessThanOrEqual( 256 * MB_IN_BYTES, $analyser->memory_available(), 'unlimited is read as the 256 MB ceiling, not PHP_INT_MAX' );
		$this->assertGreaterThan( 0, $analyser->memory_available() );
		$given = new Pdf_Analyser( 20 * MB_IN_BYTES, 5, Pdf_Analyser::MEMORY_FACTOR, Pdf_Analyser::DECODE_LIMIT, 1024 * MB_IN_BYTES );
		$this->assertGreaterThan( 768 * MB_IN_BYTES, $given->memory_available(), 'a ceiling given for the run' );

		$finite = memory_get_usage() + 300 * MB_IN_BYTES;
		ini_set( 'memory_limit', (string) $finite ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- a finite limit above what the test uses.
		$this->assertGreaterThan( 280 * MB_IN_BYTES, $given->memory_available(), 'a finite limit in force is used, not the ceiling' );
		$this->assertLessThanOrEqual( 300 * MB_IN_BYTES, $given->memory_available() );
	}

	/**
	 * F30 under the ceiling: with no PHP limit, a ceiling the small file fits under and F30's
	 * estimate (4,000,907 bytes x 8 + 32 MB = 62.5 MB) does not, the small file reaches the parse
	 * and F30 is deferred before it. The parse itself is stopped by the callback, so F30 is never
	 * parsed in PHPUnit.
	 */
	public function test_ceiling_defers_f30_before_the_parse() {
		$f30   = self::fixture( 'comment-recursion.pdf' );
		$small = self::fixture( 'tagged-en.pdf' );
		$this->assertSame( 4000907, filesize( $f30 ) );

		ini_set( 'memory_limit', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test stands in for WP-CLI, which sets this.
		$analyser = new Pdf_Analyser( 20 * MB_IN_BYTES, 5, Pdf_Analyser::MEMORY_FACTOR, Pdf_Analyser::DECODE_LIMIT, memory_get_usage() + 45 * MB_IN_BYTES );
		$reached  = array();
		$stop     = static function ( $quick ) use ( &$reached ) {
			$reached[] = $quick['file_size'];
			return false;
		};

		$result = $analyser->analyse( $small, $stop );
		$this->assertSame( '', $result['status'], 'the small file passed the headroom check and reached the parse' );
		$this->assertSame( array( filesize( $small ) ), $reached );

		$result = $analyser->analyse( $f30, $stop );
		$this->assertSame( 'deferred_memory', $result['status'] );
		$this->assertSame( 'memory', $result['error'] );
		$this->assertCount( 1, $reached, 'F30 never reached the parse' );
	}

	/**
	 * F30 through `wp softglaze-pdft scan --max-memory=64` with no PHP limit: deferred, never
	 * claimed or parsed, and the command says which ceiling it used and how to read the file.
	 */
	public function test_cli_scan_with_max_memory_defers_f30() {
		$f30 = $this->import_file( self::fixture( 'comment-recursion.pdf' ) );
		ini_set( 'memory_limit', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test stands in for WP-CLI, which sets this.
		// Safety first: F30 must not be parsed with no limit in PHPUnit, so the ceiling is checked before the scan runs.
		$this->assertLessThan( Pdf_Analyser::MEMORY_FACTOR * 4000907 + Pdf_Analyser::MEMORY_OVERHEAD, Pdf_Analyser::from_settings( null, 64 )->memory_available() );

		$this->assertNull( self::run_command( 'scan', array( 'max-memory' => '64' ) ) );

		$row = self::row( $f30['document'] );
		$this->assertSame( 'deferred_memory', $row['scan_status'] );
		$this->assertSame( 'memory', $row['scan_error'] );
		$this->assertSame( '0', (string) $row['scan_attempts'], 'never claimed' );
		$this->assertNull( $row['parse_ms'], 'never parsed' );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );

		$printed = self::printed();
		$this->assertStringContainsString( 'no memory limit', $printed );
		$this->assertStringContainsString( '64 MB', $printed );
		$this->assertStringContainsString( '--max-memory', $printed );
		$this->assertNotSame( array(), WP_CLI::messages( 'warning' ), 'the deferred file is reported' );
	}

	/**
	 * F30 through `wp softglaze-pdft scan` with no PHP limit and the default ceiling,
	 * under which its size estimate passes. The comment-run guard ends it `corrupt` before any
	 * claim or parse, the scan finishes, and the next file is read.
	 */
	public function test_cli_scan_with_the_default_ceiling_ends_f30_corrupt() {
		$f30  = $this->import_file( self::fixture( 'comment-recursion.pdf' ) );
		$next = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		ini_set( 'memory_limit', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test stands in for WP-CLI, which sets this.
		$this->assertGreaterThan( Pdf_Analyser::MEMORY_FACTOR * 4000907 + Pdf_Analyser::MEMORY_OVERHEAD, Pdf_Analyser::from_settings()->memory_available(), 'the size estimate alone would let F30 through' );
		// Safety first: F30 must never reach the parser inside PHPUnit, so the guard is checked before the scan runs.
		$scan = ( new \SoftGlaze\PdfTriage\Comment_Scan() )->scan( $f30['path'], Pdf_Analyser::MAX_COMMENT_RUN );
		$this->assertTrue( $scan['stopped'] );

		$this->assertNull( self::run_command( 'scan', array() ) );

		$row = self::row( $f30['document'] );
		$this->assertSame( array( 'corrupt', 'comment_run', '0' ), array( $row['scan_status'], $row['scan_error'], (string) $row['scan_attempts'] ) );
		$this->assertNull( $row['parse_ms'], 'never parsed' );
		$this->assertSame( 'analysed', self::row( $next['document'] )['scan_status'] );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
	}

	/**
	 * --max-mb and --batch apply to this run only: the settings do not change, and a file over
	 * the run's cap is `too_large` without a parse.
	 */
	public function test_run_options_do_not_change_the_settings() {
		$small  = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$large  = $this->import_file( self::fixture( 'large/ladder-10mb-image.pdf' ) );
		$before = get_option( Settings::OPTION );

		$this->assertNull(
			self::run_command(
				'scan',
				array(
					'max-mb' => '1',
					'batch'  => '1',
				)
			)
		);

		$this->assertSame( 'analysed', self::row( $small['document'] )['scan_status'] );
		$this->assertSame( 'too_large', self::row( $large['document'] )['scan_status'], '10 MB is over the 1 MB cap of this run' );
		$this->assertNull( self::row( $large['document'] )['parse_ms'] );
		$this->assertSame( $before, get_option( Settings::OPTION ) );
		$this->assertSame( 20, (int) Settings::get( 'max_parse_mb' ) );
		$this->assertSame( 10, (int) Settings::get( 'batch_size' ) );
		$this->assertStringContainsString( '1 MB', self::printed() );
	}

	/**
	 * --batch sets how many files one unit reads: with 1, every analyse unit asks for one row.
	 */
	public function test_batch_option_sets_the_unit_size() {
		foreach ( array( 'tagged-en.pdf', 'untagged-en.pdf', 'form-fields.pdf' ) as $file ) {
			$this->import_file( self::fixture( $file ) );
		}
		$limits = array();
		$record = static function ( $query ) use ( &$limits ) {
			if ( false !== strpos( $query, 'softglaze_pdft_documents' ) && false !== strpos( $query, 'WHERE source IN' ) && false !== strpos( $query, 'scan_status IN' ) && preg_match( '/ORDER BY id ASC LIMIT (\d+)$/', $query, $m ) ) {
				$limits[] = (int) $m[1];
			}
			return $query;
		};
		add_filter( 'query', $record );
		$this->assertNull( self::run_command( 'scan', array( 'batch' => '1' ) ) );
		remove_filter( 'query', $record );

		$this->assertNotSame( array(), $limits );
		$this->assertSame( array( 1 ), array_values( array_unique( $limits ) ), 'every analyse unit asked for one row' );
		$this->assertGreaterThanOrEqual( 3, count( $limits ) );
	}
}
