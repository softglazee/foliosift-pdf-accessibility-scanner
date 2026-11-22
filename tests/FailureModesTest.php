<?php
/**
 * Every failure mode of the analysis, the per-file limits, the requirements path, change
 * detection, and S6, S7, S8.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Overview_Screen;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Log_Repository;
use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Requirements;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Signals;

/**
 * Failure modes, limits and fallbacks.
 */
class FailureModesTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Fake time for the runner, in seconds.
	 *
	 * @var float
	 */
	private $now = 1800000000.0;

	/**
	 * memory_limit before the test, restored in tear_down().
	 *
	 * @var string
	 */
	private $memory_limit = '';

	/**
	 * Every test starts without scan state, lock, settings or cron events.
	 */
	public function set_up() {
		parent::set_up();
		$this->memory_limit = (string) ini_get( 'memory_limit' );
		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_lock' );
		delete_option( 'softglaze_pdft_current_doc' );
		delete_option( 'softglaze_pdft_settings' );
	}

	/**
	 * Removes copied fixtures and restores memory_limit.
	 */
	public function tear_down() {
		ini_set( 'memory_limit', $this->memory_limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * A runner on the fake clock.
	 *
	 * The WordPress test suite defines WP_MAX_MEMORY_LIMIT as -1, so the real
	 * wp_raise_memory_limit() would lift every limit a test sets; the memory tests pass a raise
	 * that stands for the host instead.
	 *
	 * @param callable|null $raise_memory Memory raise; the real one when null.
	 * @return Queue_Runner
	 */
	private function runner( $raise_memory = null ) {
		$clock = function () {
			return $this->now;
		};
		return new Queue_Runner( new Media_Discovery(), $clock, new Document_Analysis( null, null, $clock ), $raise_memory );
	}

	/**
	 * A host that forbids raising memory_limit: wp_raise_memory_limit() returns false there.
	 *
	 * @return callable
	 */
	private static function raise_forbidden() {
		return static function () {
			return false;
		};
	}

	/**
	 * Imports and analyses one fixture, returning its stored row.
	 *
	 * @param string $file Fixture file name.
	 * @return array<string, string|null>
	 */
	private function analysed( $file ) {
		$imported = $this->import_file( self::fixture( $file ) );
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		return self::row( $imported['document'] );
	}

	/**
	 * Runs a whole scan (or the rest of one) through CLI ticks.
	 *
	 * @param string        $mode         'full' or 'analyse_only'.
	 * @param callable|null $raise_memory Memory raise; the real one when null.
	 * @return array<string, mixed> Final state.
	 */
	private function run_scan( $mode = 'analyse_only', $raise_memory = null ) {
		$runner = $this->runner( $raise_memory );
		$runner->start( 1, $mode );
		for ( $i = 0; $i < 20; $i++ ) {
			$outcome = $this->runner( $raise_memory )->tick( 'cli' );
			if ( 'idle' === $outcome['state']['phase'] ) {
				return $outcome['state'];
			}
		}
		$this->fail( 'The scan did not reach idle in 20 ticks.' );
	}

	/**
	 * The signal columns, all of which must be NULL when nothing was read.
	 */
	const SIGNAL_COLUMNS = array( 'has_struct_tree', 'is_marked', 'is_tagged', 'title', 'title_source', 'display_doc_title', 'lang', 'text_layer', 'text_sample_chars', 'likely_scanned', 'page_count', 'has_forms', 'pdfua_part', 'pdf_created_gmt', 'pdf_modified_gmt', 'producer' );

	/**
	 * Asserts that no signal was stored.
	 *
	 * @param array<string, string|null> $row Row.
	 * @return void
	 */
	private function assertNoSignals( array $row ) {
		foreach ( self::SIGNAL_COLUMNS as $column ) {
			$this->assertNull( $row[ $column ], $column );
		}
	}

	/**
	 * F06, F07: encrypted, confirmed by the parser; the quick-scan facts stay.
	 */
	public function test_encrypted_files_are_reported() {
		foreach ( array( 'encrypted-user.pdf', 'encrypted-owner-only.pdf' ) as $file ) {
			$row = $this->analysed( $file );
			$this->assertSame( 'encrypted', $row['scan_status'], $file );
			$this->assertSame( 'encrypted', $row['scan_error'], $file );
			$this->assertSame( '1', $row['is_encrypted'], $file );
			$this->assertSame( '1.7', $row['pdf_version'], $file );
			$this->assertSame( sha1_file( self::fixture( $file ) ), $row['file_sha1'], $file );
			$this->assertNoSignals( $row );
			$this->assertStringStartsWith( 'Encrypted. The plugin cannot read its structure.', Scan_Status::error_message( $row['scan_error'] ) );
		}
	}

	/**
	 * F08 truncated and F10 random bytes after a header: corrupt; quick-scan facts kept.
	 */
	public function test_truncated_and_random_files_are_corrupt() {
		foreach ( array(
			'truncated.pdf' => '1.4',
			'garbage.pdf'   => '1.7',
		) as $file => $version ) {
			$row = $this->analysed( $file );
			$this->assertSame( 'corrupt', $row['scan_status'], $file );
			$this->assertSame( 'parse_error', $row['scan_error'], $file );
			$this->assertSame( $version, $row['pdf_version'], $file );
			$this->assertSame( '0', $row['is_encrypted'], $file );
			$this->assertNotNull( $row['file_sha1'], $file );
			$this->assertNoSignals( $row );
			$this->assertSame( 'The file could not be read. It may be damaged; re-export it from the source document.', Scan_Status::error_message( 'parse_error' ) );
		}
	}

	/**
	 * S7: F09, F27, F29 are not PDFs; nothing is included or run.
	 */
	public function test_disguised_files_are_not_pdf_and_never_run() {
		$this->expectOutputString( '' );
		foreach ( array( 'not-a-pdf.pdf', 'zero-bytes.pdf', 'php-in-pdf.pdf' ) as $file ) {
			$row = $this->analysed( $file );
			$this->assertSame( 'not_pdf', $row['scan_status'], $file );
			$this->assertSame( 'not_pdf', $row['scan_error'], $file );
			$this->assertNull( $row['pdf_version'], $file );
			$this->assertNull( $row['parse_ms'], $file );
		}
		$this->assertFalse( defined( 'SOFTGLAZE_PDFT_F29_RAN' ) );
		$this->assertSame( 'This file is not a PDF, although its name ends in .pdf.', Scan_Status::error_message( 'not_pdf' ) );
	}

	/**
	 * S8, F24: a stream cut at the 16 MB decode limit is reported as corrupt (decode_limit).
	 */
	public function test_inflate_bomb_is_corrupt_through_the_decode_limit() {
		$start = microtime( true );
		$row   = $this->analysed( 'inflate-bomb.pdf' );
		$this->assertLessThan( 30, microtime( true ) - $start );
		$this->assertSame( 'corrupt', $row['scan_status'] );
		$this->assertSame( 'decode_limit', $row['scan_error'] );
		$this->assertSame( '1.4', $row['pdf_version'] );
		$this->assertNoSignals( $row );
		$this->assertSame( 'The file could not be read: a compressed stream in it exceeds the safe size (16 MB).', Scan_Status::error_message( 'decode_limit' ) );
	}

	/**
	 * S8, F24 in its own process: peak memory stays under 64 MB above the baseline.
	 */
	public function test_inflate_bomb_peak_memory_is_bounded() {
		$child = self::measure_child( self::fixture( 'inflate-bomb.pdf' ), '256M' );
		$this->assertSame( 0, $child['code'], $child['stderr'] . $child['stdout'] );
		$this->assertIsArray( $child['result'] );
		$this->assertSame( 'corrupt', $child['result']['status'] );
		$this->assertSame( 'decode_limit', $child['result']['error'] );
		$this->assertLessThan( 64, $child['result']['peak_above_start_mb'], wp_json_encode( $child['result'] ) );
	}

	/**
	 * S8, F25: a container past the nesting limit is reported as corrupt (nesting_limit).
	 */
	public function test_deep_nesting_is_corrupt_through_the_nesting_limit() {
		$row = $this->analysed( 'deep-nesting.pdf' );
		$this->assertSame( 'corrupt', $row['scan_status'] );
		$this->assertSame( 'nesting_limit', $row['scan_error'] );
		$this->assertNoSignals( $row );
	}

	/**
	 * A one-page PDF whose object 4 is an array nested $levels deep, with a correct xref table.
	 *
	 * @param int $levels Arrays, the outermost included.
	 * @return string PDF bytes.
	 */
	private static function nested_pdf( $levels ) {
		$objects = array(
			1 => '<< /Type /Catalog /Pages 2 0 R /FoliosiftNested 4 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
			4 => str_repeat( '[', $levels ) . str_repeat( ']', $levels ),
		);
		$pdf     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $number => $body ) {
			$offsets[ $number ] = strlen( $pdf );
			$pdf               .= $number . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= "xref\n0 5\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offset );
		}
		return $pdf . "trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}

	/**
	 * The nesting rule's boundary: 1,000 levels are read, 1,001 are cut by the limit.
	 */
	public function test_nesting_boundary_is_exact() {
		$dir = get_temp_dir();
		foreach ( array(
			1000 => 'analysed',
			1001 => 'corrupt',
		) as $levels => $status ) {
			$source = $dir . 'softglaze-pdft-nested-' . $levels . '.pdf';
			file_put_contents( $source, self::nested_pdf( $levels ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test input file.
			$this->remember_file( $source );
			$imported = $this->import_file( $source );
			( new Document_Analysis() )->analyse_document( $imported['document'] );
			$row = self::row( $imported['document'] );
			$this->assertSame( $status, $row['scan_status'], $levels . ' levels' );
			$this->assertSame( 'corrupt' === $status ? 'nesting_limit' : null, $row['scan_error'], $levels . ' levels' );
		}
	}

	/**
	 * S8, F26: a page tree with a loop finishes in under 5 seconds, as corrupt or analysed.
	 */
	public function test_page_tree_cycle_finishes_quickly() {
		$imported = $this->import_file( self::fixture( 'page-tree-cycle.pdf' ) );
		$start    = microtime( true );
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		$this->assertLessThan( 5, microtime( true ) - $start );
		$this->assertContains( self::row( $imported['document'] )['scan_status'], array( 'analysed', 'corrupt' ) );
	}

	/**
	 * S8, F11: over the 20 MB cap, too_large, with the quick-scan facts and no parse.
	 */
	public function test_over_the_size_cap_is_too_large_with_quick_scan_facts() {
		$imported = $this->import_file( self::fixture( 'large/large-60mb.pdf' ) );
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		$row = self::row( $imported['document'] );
		$this->assertSame( 'too_large', $row['scan_status'] );
		$this->assertSame( 'too_large', $row['scan_error'] );
		$this->assertSame( '62295094', $row['file_size'] );
		$this->assertSame( '1.4', $row['pdf_version'] );
		$this->assertSame( '0', $row['is_encrypted'] );
		// Never hashed; its size and modification time stand in for change detection.
		$this->assertSame( 's62295094m' . filemtime( $imported['path'] ), $row['file_sha1'] );
		$this->assertNull( $row['parse_ms'] );
		$this->assertNoSignals( $row );
		$this->assertSame( 'Larger than the analysis limit (20 MB). Run the WP-CLI scan on the server or raise the limit in Settings.', Scan_Status::error_message( 'too_large' ) );
	}

	/**
	 * The cap follows max_parse_mb and the softglaze_pdft_max_parse_bytes filter.
	 */
	public function test_size_cap_follows_the_setting_and_the_filter() {
		add_filter(
			'softglaze_pdft_max_parse_bytes',
			static function () {
				return 4000;
			}
		);
		$this->assertSame( 'too_large', $this->analysed( 'tagged-en.pdf' )['scan_status'], '4,747 bytes over a 4,000-byte cap' );
		$this->assertSame( 'analysed', $this->analysed( 'smoke.pdf' )['scan_status'], '1,395 bytes under it' );
		remove_all_filters( 'softglaze_pdft_max_parse_bytes' );

		update_option( Settings::OPTION, array( 'max_parse_mb' => 1 ) );
		$this->assertSame( 'analysed', $this->analysed( 'many-pages.pdf' )['scan_status'], '1,014,007 bytes, under 1 MB (1,048,576 bytes)' );
		$this->assertSame( 'too_large', $this->analysed( 'large/ladder-5mb-image.pdf' )['scan_status'], '5,036,022 bytes, over 1 MB' );
	}

	/**
	 * A file over the cap is never hashed (hashing a very large file could
	 * outlast the worker before the row is claimed, and nothing would record the stop), and change
	 * detection still works for it, from its size and modification time.
	 */
	public function test_over_the_cap_change_detection_uses_size_and_mtime() {
		add_filter(
			'softglaze_pdft_max_parse_bytes',
			static function () {
				return 2000;
			}
		);
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->run_scan( 'full' );
		$first = self::row( $imported['document'] );
		$this->assertSame( 'too_large', $first['scan_status'] );
		$this->assertSame( 's4747m' . filemtime( $imported['path'] ), $first['file_sha1'] );
		$this->assertNull( $first['content_changed_gmt'] );

		// Unchanged: the next full scan leaves it alone.
		$this->now += 60;
		$this->run_scan( 'full' );
		$this->assertSame( $first['scanned_gmt'], self::row( $imported['document'] )['scanned_gmt'] );

		// Other bytes of another size, still over the cap: read again, and the change recorded and logged.
		$this->assertTrue( copy( self::fixture( 'untagged-en.pdf' ), $imported['path'] ) );
		clearstatcache();
		$this->now += 60;
		$this->run_scan( 'full' );
		$changed = self::row( $imported['document'] );
		$this->assertSame( array( 'too_large', '2831' ), array( $changed['scan_status'], $changed['file_size'] ) );
		$this->assertSame( 's2831m' . filemtime( $imported['path'] ), $changed['file_sha1'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', (int) $this->now ), $changed['content_changed_gmt'] );
		$log = ( new Log_Repository() )->for_document( $imported['document'] );
		$this->assertSame( array( 'scan', $first['file_sha1'], $changed['file_sha1'] ), array( $log[0]['event'], $log[0]['from_value'], $log[0]['to_value'] ) );
	}

	/**
	 * The Overview's System box shows the size cap in force, after the
	 * softglaze_pdft_max_parse_bytes filter, not the setting alone.
	 */
	public function test_overview_shows_the_size_cap_in_force() {
		add_filter(
			'softglaze_pdft_max_parse_bytes',
			static function () {
				return 5 * MB_IN_BYTES;
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['title'] = 'Foliosift';
		ob_start();
		( new Overview_Screen() )->render();
		$html = (string) ob_get_clean();
		unset( $GLOBALS['title'] );
		$this->assertStringContainsString( esc_html( size_format( 5 * MB_IN_BYTES ) ) . ' (Settings, Analysis limits)', $html );
		$this->assertStringNotContainsString( '20 MB (Settings, Analysis limits)', $html );
	}

	/**
	 * Insufficient memory through the factor filter: deferred_memory, retried once in finishing,
	 * analysed when the retry has room, reported when it still has none.
	 */
	public function test_insufficient_memory_is_deferred_retried_and_reported() {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		$first  = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$second = $this->import_file( self::fixture( 'untagged-en.pdf' ) );

		// Every check asks for far more than any server has, except the second check of the second file.
		$checks = array();
		add_filter(
			'softglaze_pdft_memory_factor',
			static function ( $factor, $file_size ) use ( &$checks ) {
				$checks[] = $file_size;
				return 2831 === $file_size && 2 === count( array_keys( $checks, 2831, true ) ) ? $factor : 1000000;
			},
			10,
			2
		);

		$state = $this->run_scan( 'analyse_only', self::raise_forbidden() );
		$this->assertSame( 'idle', $state['phase'] );
		$this->assertSame( array( 4747, 2831, 4747, 2831 ), $checks, 'each file checked in analyse and once more in finishing' );

		$row = self::row( $first['document'] );
		$this->assertSame( 'deferred_memory', $row['scan_status'] );
		$this->assertSame( 'memory', $row['scan_error'] );
		$this->assertSame( '4747', $row['file_size'] );
		$this->assertNoSignals( $row );
		$this->assertSame( 'Needs more memory than this server allows right now.', Scan_Status::error_message( 'memory' ) );
		$this->assertSame( 'Needs more memory', Scan_Status::status_label( 'deferred_memory' ) );

		$this->assertSame( 'analysed', self::row( $second['document'] )['scan_status'], 'the retry at the end of the run analysed it' );
	}

	/**
	 * A host where wp_raise_memory_limit() returns false: the headroom check uses the limit in
	 * force after the call, not the value the filter asked for nor what the call returned; and
	 * after a raise that worked, the raised limit.
	 */
	public function test_headroom_uses_the_limit_in_force() {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		$in_force = 256 * MB_IN_BYTES;
		$overhead = 32 * MB_IN_BYTES;
		$margin   = 16 * MB_IN_BYTES;
		$factor   = 0;
		add_filter(
			'softglaze_pdft_memory_factor',
			static function () use ( &$factor ) {
				return $factor;
			}
		);
		// What a site asked for; on this host the raise fails, so it must change nothing.
		add_filter(
			'softglaze_pdft_memory_limit',
			static function () {
				return '2G';
			}
		);

		// Fits under the 256 MB in force, needs more than 64 MB.
		$fits   = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$factor = (int) floor( ( $in_force - memory_get_usage() - $overhead - $margin ) / 4747 );
		$this->assertGreaterThan( 64 * MB_IN_BYTES, 4747 * $factor + $overhead );
		$this->run_scan( 'analyse_only', self::raise_forbidden() );
		$this->assertSame( 'analysed', self::row( $fits['document'] )['scan_status'] );
		$this->assertSame( $in_force, wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ), 'nothing raised it' );

		// Just over the 256 MB in force: deferred, although the filter asked for 2 GB and the call claims 8 GB.
		$over   = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$factor = (int) ceil( ( $in_force - memory_get_usage() - $overhead + $margin ) / 2831 );
		$this->run_scan(
			'analyse_only',
			static function () {
				return '8G';
			}
		);
		$this->assertSame( 'deferred_memory', self::row( $over['document'] )['scan_status'] );

		// A host where the raise works: the limit in force afterwards (1 GB) is what counts.
		self::set_columns( $over['document'], array( 'scan_status' => 'queued' ) );
		$this->run_scan(
			'analyse_only',
			static function () {
				ini_set( 'memory_limit', '1G' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness: the host's raise.
				return '1G';
			}
		);
		$this->assertSame( 'analysed', self::row( $over['document'] )['scan_status'] );
	}

	/**
	 * The batch asks WordPress to raise the limit in the plugin's own context.
	 */
	public function test_the_batch_raises_memory_through_wordpress() {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		$asked = array();
		add_filter(
			'softglaze_pdft_memory_limit',
			static function ( $limit ) use ( &$asked ) {
				// The analyser also reads this filter for its ceiling when the limit is -1; only the raise counts here.
				foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the test tells the callers apart.
					if ( isset( $frame['function'] ) && 'wp_raise_memory_limit' === $frame['function'] ) {
						$asked[] = $limit;
					}
				}
				return $limit;
			}
		);
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		Queue_Runner::analyse_new( $imported['document'] );
		$this->assertCount( 1, $asked, 'wp_raise_memory_limit( softglaze_pdft ) ran once for the batch' );
		$this->assertSame( 'analysed', self::row( $imported['document'] )['scan_status'] );
	}

	/**
	 * With memory_limit -1 (as under WP-CLI) the headroom check uses the ceiling instead of
	 * passing every file (without the ceiling -1 passed everything, and F30 used 7,251 MB under
	 * WP-CLI): 4.7 KB times a factor of one million is 4.7 GB, over the default 256 MB ceiling;
	 * with the ceiling raised to 8 GB through the filter the same file is read.
	 */
	public function test_unlimited_memory_uses_the_ceiling() {
		ini_set( 'memory_limit', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		add_filter(
			'softglaze_pdft_memory_factor',
			static function () {
				return 1000000;
			}
		);
		$this->assertSame( 'deferred_memory', $this->analysed( 'tagged-en.pdf' )['scan_status'] );

		add_filter(
			'softglaze_pdft_memory_limit',
			static function () {
				return '8G';
			}
		);
		$this->assertSame( 'analysed', $this->analysed( 'untagged-en.pdf' )['scan_status'] );
	}

	/**
	 * One tick over a mixed queue: each failure is stored and the batch goes on to the next file.
	 */
	public function test_the_batch_continues_after_each_failure() {
		$expected = array(
			'encrypted-user.pdf' => 'encrypted',
			'truncated.pdf'      => 'corrupt',
			'not-a-pdf.pdf'      => 'not_pdf',
			'inflate-bomb.pdf'   => 'corrupt',
			'deep-nesting.pdf'   => 'corrupt',
			'garbage.pdf'        => 'corrupt',
			'tagged-en.pdf'      => 'analysed',
		);
		$ids      = array();
		foreach ( array_keys( $expected ) as $file ) {
			$ids[ $file ] = $this->import_file( self::fixture( $file ) )['document'];
		}
		update_option( Settings::OPTION, array( 'batch_size' => 100 ) );

		$runner = $this->runner();
		$runner->start( 1, 'analyse_only' );
		$outcome = $this->runner()->tick( 'cli' );
		$this->assertSame( 'finishing', $outcome['state']['phase'], 'all seven files in one unit' );
		foreach ( $expected as $file => $status ) {
			$this->assertSame( $status, self::row( $ids[ $file ] )['scan_status'], $file );
		}
		$this->assertSame( 1, $outcome['state']['counts']['analysed'] );
		$this->assertSame( 0, (int) get_option( 'softglaze_pdft_current_doc', 0 ), 'no marker left' );
	}

	/**
	 * The time budget is checked between files: a REST tick (10 s) stops after the file that used
	 * it up, and the next tick goes on with the next file.
	 */
	public function test_time_budget_is_checked_between_files() {
		$ids = array();
		foreach ( array( 'tagged-en.pdf', 'untagged-en.pdf', 'lang-es.pdf' ) as $file ) {
			$ids[] = $this->import_file( self::fixture( $file ) )['document'];
		}
		add_action(
			'softglaze_pdft_document_analysed',
			function () {
				$this->now += 6;
			}
		);

		$this->runner()->start( 1, 'analyse_only' );
		$this->runner()->tick( 'rest' );
		$this->assertSame( array( 'analysed', 'analysed', 'queued' ), array_map( array( $this, 'status_of' ), $ids ) );
		$this->assertSame( $ids[1], Queue_Runner::get_state()['cursor']['document'] );

		$this->runner()->tick( 'rest' );
		$this->assertSame( array( 'analysed', 'analysed', 'analysed' ), array_map( array( $this, 'status_of' ), $ids ) );
	}

	/**
	 * Scan status of one document.
	 *
	 * @param int $id Document ID.
	 * @return string
	 */
	public function status_of( $id ) {
		return (string) self::row( $id )['scan_status'];
	}

	/**
	 * S6: a stored path that leaves uploads (traversal, absolute, symlink, stream wrapper) is
	 * never read; a file not named .pdf is not read; a missing file is reported.
	 */
	public function test_paths_outside_uploads_are_never_read() {
		$uploads = wp_upload_dir();
		$outside = dirname( $uploads['basedir'] ) . '/softglaze-pdft-outside.pdf';
		$this->assertTrue( copy( self::fixture( 'tagged-en.pdf' ), $outside ) );
		$this->remember_file( $outside );

		$link = $uploads['basedir'] . '/softglaze-pdft-tests/link-to-outside.pdf';
		wp_mkdir_p( dirname( $link ) );
		$link_works = $this->symbolic_link_works( $outside, $link );

		$text = $uploads['basedir'] . '/softglaze-pdft-tests/notes.txt';
		$this->assertTrue( copy( self::fixture( 'tagged-en.pdf' ), $text ) );
		$this->remember_file( $text );

		$cases = array(
			'../softglaze-pdft-outside.pdf'          => array( 'outside_uploads', 'outside_uploads' ),
			$outside                                 => array( 'outside_uploads', 'outside_uploads' ),
			'softglaze-pdft-tests/link-to-outside.pdf' => array( 'outside_uploads', 'outside_uploads' ),
			'phar://softglaze-pdft-tests/x.phar/a.pdf' => array( 'outside_uploads', 'outside_uploads' ),
			'softglaze-pdft-tests/notes.txt'         => array( 'not_pdf', 'not_pdf_extension' ),
			'softglaze-pdft-tests/not-there.pdf'     => array( 'missing', 'file_missing' ),
		);
		if ( ! $link_works ) {
			// Every other case still runs; the link case is reported as skipped below.
			unset( $cases['softglaze-pdft-tests/link-to-outside.pdf'] );
		}
		foreach ( $cases as $relative => $expected ) {
			$attached = $this->attach( $relative );
			( new Document_Analysis() )->analyse_document( $attached['document'] );
			$row = self::row( $attached['document'] );
			$this->assertSame( $expected, array( $row['scan_status'], $row['scan_error'] ), $relative );
			$this->assertNull( $row['file_sha1'], $relative . ': the file was never read' );
			$this->assertNull( $row['pdf_version'], $relative );
			$this->assertNoSignals( $row );
		}
		$this->assertSame( 'On this site but outside the uploads folder. Not analysed in this version.', Scan_Status::error_message( 'outside_uploads' ) );
		$this->assertSame( 'The file is missing from the uploads folder.', Scan_Status::error_message( 'file_missing' ) );
		if ( ! $link_works ) {
			$this->markTestSkipped( 'The other cases passed; the symbolic-link case needs a platform that can create a link that resolves (php-wasm on a Windows host folder cannot); it runs on Linux.' );
		}
	}

	/**
	 * Section 5.6: with a requirement missing, analysis is off and says so; rows stay queued;
	 * inventory (discovery, the upload hook) keeps working.
	 */
	public function test_requirements_missing_turn_analysis_off_and_keep_the_inventory() {
		add_filter(
			'softglaze_pdft_requirements',
			static function ( $checks ) {
				foreach ( $checks as $index => $check ) {
					if ( 'zlib' === $check['id'] ) {
						$checks[ $index ]['met'] = false;
					}
				}
				return $checks;
			}
		);
		$this->assertFalse( Requirements::analysis_available() );
		$this->assertSame( 'PDF analysis needs the PHP zlib and iconv extensions. Ask your host to enable them. Inventory and triage still work.', Requirements::analysis_message() );

		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$state    = $this->run_scan( 'full' );
		$this->assertSame( 'idle', $state['phase'] );
		$this->assertSame( 1, $state['counts']['found'], 'discovery still lists the file' );
		$this->assertSame( 'queued', self::row( $imported['document'] )['scan_status'] );

		Queue_Runner::analyse_new( $imported['document'] );
		$this->assertSame( 'queued', self::row( $imported['document'] )['scan_status'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// get_admin_page_title() reads this global, which wp-admin sets for a registered page.
		$GLOBALS['title'] = 'Foliosift';
		ob_start();
		( new Overview_Screen() )->render();
		$html = ob_get_clean();
		unset( $GLOBALS['title'] );
		$this->assertStringContainsString( esc_html( Requirements::analysis_message() ), $html );
	}

	/**
	 * Each page's text is read in its own try/catch: one failing page does not stop the others.
	 */
	public function test_a_failing_page_does_not_stop_the_text_sample() {
		$ok    = new class() {
			/**
			 * Text of a full page.
			 *
			 * @return string
			 */
			public function getText() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- the parser's method name.
				return str_repeat( 'Example County minutes. ', 10 );
			}
		};
		$fails = new class() {
			/**
			 * A page the parser cannot read.
			 *
			 * @return string
			 * @throws \RuntimeException Always.
			 */
			public function getText() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- the parser's method name.
				throw new \RuntimeException( 'unreadable page' );
			}
		};

		$sample = Signals::sample_pages( array( $ok, $fails, $ok, $ok ), 3 );
		$this->assertSame( array( 210, 0, 210 ), $sample['counts'], 'the first three pages only' );
		$this->assertTrue( $sample['error'] );
		$this->assertSame( 'partial', Signals::text_layer( $sample['counts'] ) );
	}

	/**
	 * Section 5.7: a changed file (SHA-1) sets content_changed_gmt; size or mtime changes requeue
	 * it on the next full scan; an unchanged file is not requeued.
	 */
	public function test_change_detection_requeues_and_records_the_change() {
		$imported = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$this->run_scan( 'full' );
		$first = self::row( $imported['document'] );
		$this->assertSame( 'analysed', $first['scan_status'] );
		$this->assertNull( $first['content_changed_gmt'] );

		// Unchanged: the next full scan leaves it alone.
		$this->now += 60;
		$this->run_scan( 'full' );
		$this->assertSame( $first['scanned_gmt'], self::row( $imported['document'] )['scanned_gmt'] );

		// Only the mtime changes: re-read, but the content is the same.
		touch( $imported['path'], filemtime( $imported['path'] ) + 3600 );
		clearstatcache();
		$this->now += 60;
		$this->run_scan( 'full' );
		$touched = self::row( $imported['document'] );
		$this->assertNotSame( $first['scanned_gmt'], $touched['scanned_gmt'] );
		$this->assertNull( $touched['content_changed_gmt'] );

		// Different bytes: re-read and the change recorded.
		$this->assertTrue( copy( self::fixture( 'marked-only.pdf' ), $imported['path'] ) );
		clearstatcache();
		$this->now += 60;
		$this->run_scan( 'full' );
		$changed = self::row( $imported['document'] );
		$this->assertSame( 'analysed', $changed['scan_status'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', (int) $this->now ), $changed['content_changed_gmt'] );
		$this->assertSame( sha1_file( self::fixture( 'marked-only.pdf' ) ), $changed['file_sha1'] );
		$this->assertSame( '2', $changed['is_tagged'], 'the new content is read' );
	}

	/**
	 * Section 5.7: rows read with an older signal set are requeued by the next full scan; a failed
	 * row is not retried automatically.
	 */
	public function test_old_signals_version_is_requeued_by_a_full_scan() {
		$old    = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$failed = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$this->run_scan( 'full' );
		self::set_columns( $old['document'], array( 'signals_version' => 0 ) );
		self::set_columns(
			$failed['document'],
			array(
				'signals_version' => 0,
				'scan_status'     => 'failed',
				'scan_error'      => 'stopped',
			)
		);

		$this->now += 60;
		$this->run_scan( 'analyse_only' );
		$this->assertSame( '0', self::row( $old['document'] )['signals_version'], 'an analyse-only run does not requeue' );

		$this->now += 60;
		$this->run_scan( 'full' );
		$this->assertSame( (string) SOFTGLAZE_PDFT_SIGNALS_VERSION, self::row( $old['document'] )['signals_version'] );
		$this->assertSame( 'analysed', self::row( $old['document'] )['scan_status'] );
		$this->assertSame( 'failed', self::row( $failed['document'] )['scan_status'] );
	}

	/**
	 * Section 5.7: a file replaced by another tool (wp_update_attachment_metadata) is requeued and
	 * its analysis scheduled.
	 */
	public function test_replaced_file_is_requeued_through_the_metadata_filter() {
		$imported = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		$this->assertSame( 'analysed', self::row( $imported['document'] )['scan_status'] );

		$this->assertTrue( copy( self::fixture( 'lang-es.pdf' ), $imported['path'] ) );
		clearstatcache();
		$meta = array( 'filesize' => filesize( $imported['path'] ) );
		wp_update_attachment_metadata( $imported['attachment'], $meta );
		$this->assertSame( $meta, wp_get_attachment_metadata( $imported['attachment'] ), 'the filter passes the metadata through unchanged' );

		$this->assertSame( 'queued', self::row( $imported['document'] )['scan_status'] );
		$this->assertNotFalse( wp_next_scheduled( Queue_Runner::ANALYSE_NEW_HOOK, array( $imported['document'] ) ) );
	}

	/**
	 * softglaze_pdft_analyse_new analyses one upload, and waits for a held lock.
	 */
	public function test_analyse_new_analyses_one_upload_and_respects_the_lock() {
		$first = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		Queue_Runner::analyse_new( $first['document'] );
		$this->assertSame( 'analysed', self::row( $first['document'] )['scan_status'] );

		$second = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$holder = $this->runner();
		$this->assertTrue( $holder->acquire_lock() );
		Queue_Runner::analyse_new( $second['document'] );
		$this->assertSame( 'queued', self::row( $second['document'] )['scan_status'] );
		$this->assertNotFalse( wp_next_scheduled( Queue_Runner::ANALYSE_NEW_HOOK, array( $second['document'] ) ), 'retried later' );
		$holder->release_lock();
	}
}
