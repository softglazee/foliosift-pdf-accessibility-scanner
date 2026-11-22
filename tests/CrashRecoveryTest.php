<?php
/**
 * Two attempts per file, stale-claim recovery and the shutdown handler.
 *
 * A worker that dies cannot be simulated inside PHPUnit without killing PHPUnit, so the real
 * deaths happen in child PHP processes (tools/measure.php on F30, memory_limit 128M) while the
 * claims, the recovery and the runner run here, on the test database. The comment-run guard of the analyser
 * ends F30 `corrupt` before the parse, so the child calls the parse directly (--mode=parse): the
 * stale-claim recovery stays proven as the backstop for any worker death the guard cannot foresee.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Quick_Scan;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Scan_Status;

/**
 * Crash recovery.
 */
class CrashRecoveryTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Fake time, in seconds.
	 *
	 * @var int
	 */
	private $now = 1800000000;

	/**
	 * Every test starts without scan state, lock, marker or cron events.
	 */
	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_lock' );
		delete_option( 'softglaze_pdft_current_doc' );
		delete_option( 'softglaze_pdft_settings' );
	}

	/**
	 * Removes copied fixtures.
	 */
	public function tear_down() {
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * The fake clock.
	 *
	 * @return callable
	 */
	private function clock() {
		return function () {
			return $this->now;
		};
	}

	/**
	 * A runner and its analysis on the fake clock.
	 *
	 * @return Queue_Runner
	 */
	private function runner() {
		return new Queue_Runner( new Media_Discovery(), $this->clock(), new Document_Analysis( null, null, $this->clock() ) );
	}

	/**
	 * The claim the runner makes just before a parse, as a worker that then died left it.
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	private function claim_and_die( $document_id ) {
		$row     = self::row( $document_id );
		$uploads = wp_upload_dir();
		$quick   = ( new Quick_Scan() )->scan( $uploads['basedir'] . '/' . $row['file_rel_path'] );
		$this->assertTrue( ( new Document_Analysis( null, null, $this->clock() ) )->claim( $row, $quick ) );
	}

	/**
	 * The stored lock expiry, read from the database.
	 *
	 * @return int
	 */
	private static function lock_expiry() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'softglaze_pdft_lock' ) );
	}

	/**
	 * A claim older than 10 minutes is requeued once (the tick then reads the file), and a
	 * second stale claim of the same file ends `failed`; the tick goes on with the next file.
	 */
	public function test_stale_claim_is_retried_once_then_failed() {
		$retried = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$dead    = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$next    = $this->import_file( self::fixture( 'lang-es.pdf' ) );

		$this->runner()->start( 1, 'analyse_only' );
		$this->claim_and_die( $retried['document'] );
		$this->claim_and_die( $dead['document'] );
		self::set_columns( $dead['document'], array( 'scan_attempts' => 2 ) );
		$this->assertSame( '1', self::row( $retried['document'] )['scan_attempts'] );

		$this->now += 11 * MINUTE_IN_SECONDS;
		$outcome = $this->runner()->tick( 'cli' );

		$retried_row = self::row( $retried['document'] );
		$this->assertSame( 'analysed', $retried_row['scan_status'], 'requeued after its first stop and read' );
		$this->assertSame( '0', $retried_row['scan_attempts'], 'a completed read resets the attempts' );

		$dead_row = self::row( $dead['document'] );
		$this->assertSame( 'failed', $dead_row['scan_status'] );
		$this->assertSame( 'stopped', $dead_row['scan_error'] );
		$this->assertNull( $dead_row['claimed_gmt'] );
		$this->assertSame( '1.4', $dead_row['pdf_version'], 'quick-scan facts written at the claim stay' );
		$this->assertSame( 'Stopped twice while being read; likely too large or complex for this server.', Scan_Status::error_message( 'stopped' ) );

		$this->assertSame( 'analysed', self::row( $next['document'] )['scan_status'], 'the run continues with the next file' );
		$this->assertSame( 'finishing', $outcome['state']['phase'] );
	}

	/**
	 * A claim younger than 10 minutes belongs to a worker that may still be reading: left alone.
	 */
	public function test_recent_claim_is_left_alone() {
		$busy = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->runner()->start( 1, 'analyse_only' );
		$this->claim_and_die( $busy['document'] );

		$this->now += 9 * MINUTE_IN_SECONDS;
		$this->runner()->tick( 'cli' );
		$row = self::row( $busy['document'] );
		$this->assertSame( 'scanning', $row['scan_status'] );
		$this->assertSame( '1', $row['scan_attempts'] );
	}

	/**
	 * The shutdown handler's path: the marked row is requeued after its first fatal stop and
	 * fails after the second, with reason `fatal`; the marker is cleared each time.
	 */
	public function test_fatal_stop_requeues_once_then_fails() {
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );

		$this->claim_and_die( $imported['document'] );
		$this->assertSame( $imported['document'], (int) get_option( 'softglaze_pdft_current_doc' ) );
		$this->assertSame( 'queued', Document_Analysis::record_stop( 'fatal' ) );
		$row = self::row( $imported['document'] );
		$this->assertSame( array( 'queued', 'fatal', '1' ), array( $row['scan_status'], $row['scan_error'], $row['scan_attempts'] ) );
		$this->assertFalse( get_option( 'softglaze_pdft_current_doc' ) );

		$this->claim_and_die( $imported['document'] );
		$this->assertSame( 'failed', Document_Analysis::record_stop( 'fatal' ) );
		$row = self::row( $imported['document'] );
		$this->assertSame( array( 'failed', 'fatal', '2' ), array( $row['scan_status'], $row['scan_error'], $row['scan_attempts'] ) );
		$this->assertNull( Document_Analysis::record_stop( 'fatal' ), 'nothing marked, nothing changed' );
	}

	/**
	 * The tick's shutdown handler: a fatal error marks the current document and frees the lock; a
	 * warning does not touch the document.
	 */
	public function test_shutdown_handler_marks_the_current_document_on_a_fatal_error() {
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$runner   = $this->runner();
		$runner->start( 1, 'analyse_only' );
		$this->assertTrue( $runner->acquire_lock() );
		$this->claim_and_die( $imported['document'] );

		$runner->on_shutdown(
			array(
				'type'    => E_WARNING,
				'message' => 'a warning',
				'file'    => __FILE__,
				'line'    => 1,
			)
		);
		$this->assertSame( 'scanning', self::row( $imported['document'] )['scan_status'] );
		$this->assertFalse( $runner->holds_lock() );

		$this->assertTrue( $runner->acquire_lock() );
		$runner->on_shutdown(
			array(
				'type'    => E_ERROR,
				'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 2097152 bytes)',
				'file'    => __FILE__,
				'line'    => 1,
			)
		);
		$this->assertSame( 'queued', self::row( $imported['document'] )['scan_status'] );
		$this->assertSame( 'fatal', self::row( $imported['document'] )['scan_error'] );
		$this->assertFalse( $runner->holds_lock() );
		$this->assertNotFalse( wp_next_scheduled( Queue_Runner::BATCH_HOOK ), 'the scan goes on' );
	}

	/**
	 * F30's parse really kills a worker: in a child process at 128M the parse alone (without the
	 * comment-run guard) dies with "Allowed memory size" and never hangs, twice; stale-claim recovery
	 * then ends it `failed` and the tick reads the next file.
	 */
	public function test_f30_in_a_separate_process_ends_failed() {
		$f30  = $this->import_file( self::fixture( 'comment-recursion.pdf' ) );
		$next = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->runner()->start( 1, 'analyse_only' );

		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$this->claim_and_die( $f30['document'] );
			$child = self::measure_child( $f30['path'], '128M', 'parse' );
			$this->assertFalse( $child['timed_out'], 'attempt ' . $attempt . ': the worker never hangs' );
			$this->assertLessThan( 60, $child['seconds'] );
			$this->assertSame( 255, $child['code'], $child['stdout'] );
			$this->assertStringContainsString( 'Allowed memory size', $child['stderr'] . $child['stdout'] );
			$this->assertNull( $child['result'], 'the child never returned a result' );

			$this->now += 11 * MINUTE_IN_SECONDS;
			if ( 1 === $attempt ) {
				$recovered = ( new Document_Analysis( null, null, $this->clock() ) )->recover_stale_claims();
				$this->assertSame( array( 1, 0 ), array( $recovered['requeued'], $recovered['failed'] ) );
				$this->assertSame( 'queued', self::row( $f30['document'] )['scan_status'] );
			}
		}

		// The second stale claim is found by the next tick, which then goes on with the queue.
		$this->runner()->tick( 'cli' );
		$row = self::row( $f30['document'] );
		$this->assertSame( array( 'failed', 'stopped', '2' ), array( $row['scan_status'], $row['scan_error'], $row['scan_attempts'] ) );
		$this->assertSame( '1.4', $row['pdf_version'] );
		$this->assertSame( '0', $row['is_encrypted'] );
		$this->assertSame( sha1_file( $f30['path'] ), $row['file_sha1'] );
		$this->assertSame( 'analysed', self::row( $next['document'] )['scan_status'] );
	}

	/**
	 * A file queued again after the run's last pass went past it
	 * (Re-analyse here; a content save or a replaced file queue a row the same way) is read before
	 * the run ends, as the Documents screen promises. A row no read can move out of `queued` does
	 * not keep the run going.
	 */
	public function test_files_queued_behind_the_last_pass_are_read_before_the_run_ends() {
		$first  = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$second = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$third  = $this->import_file( self::fixture( 'lang-es.pdf' ) );
		// Waiting for memory, so only the run's last pass reads them, one file per unit.
		foreach ( array( $first, $second, $third ) as $imported ) {
			self::set_columns(
				$imported['document'],
				array(
					'scan_status' => 'deferred_memory',
					'scan_error'  => 'memory',
				)
			);
		}
		// A media row without its attachment: a read leaves it queued.
		$stuck = ( new Repository() )->upsert(
			array(
				'url_hash'    => sha1( 'crash-recovery:stuck' ),
				'url'         => 'http://example.org/wp-content/uploads/2026/11/stuck.pdf',
				'source'      => 'media',
				'scan_status' => 'queued',
			)
		);
		$this->assertIsInt( $stuck );

		$reads   = array();
		$requeue = function ( $document_id ) use ( &$reads, $first, $second ) {
			$reads[] = (int) $document_id;
			if ( $second['document'] === (int) $document_id && 1 === count( array_keys( $reads, $second['document'], true ) ) ) {
				// Staff select Re-analyse on the first file while the pass is already past it.
				$this->assertSame( 1, ( new Repository() )->requeue( array( $first['document'] ) ) );
				$this->assertSame( 'already_running', $this->runner()->start( 1, 'analyse_only' )['result'] );
			}
		};
		add_action( 'softglaze_pdft_document_analysed', $requeue );

		$runner = $this->runner();
		$runner->set_batch_size( 1 );
		$runner->start( 1, 'analyse_only' );
		for ( $tick = 0; $tick < 10 && 'idle' !== Queue_Runner::get_state()['phase']; $tick++ ) {
			$runner->tick( 'cli' );
		}
		remove_action( 'softglaze_pdft_document_analysed', $requeue );

		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'], 'The run ends.' );
		$this->assertSame( 'analysed', self::row( $first['document'] )['scan_status'], 'The file queued behind the pass was read.' );
		$this->assertSame( 2, count( array_keys( $reads, $first['document'], true ) ) );
		$this->assertSame( array( 1, 1 ), array( count( array_keys( $reads, $second['document'], true ) ), count( array_keys( $reads, $third['document'], true ) ) ) );
		$this->assertSame( 'queued', self::row( $stuck )['scan_status'] );
	}

	/**
	 * WP-CLI holds the lock for an hour, so while one of its parses runs for
	 * eleven minutes a WP-Cron batch neither takes the lock over nor ends the claim as stale, and
	 * the CLI stores its result. WP-Cron keeps the five-minute lock.
	 */
	public function test_a_long_cli_parse_keeps_its_lock_and_its_claim() {
		$long  = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$start = $this->now;
		$this->runner()->start( 1, 'analyse_only' );

		$during = array();
		$parse  = function () use ( &$during, $long ) {
			if ( ! empty( $during ) ) {
				return;
			}
			$during['lock'] = self::lock_expiry();
			// The CLI claimed the file; its parse now takes eleven minutes, and WP-Cron fires meanwhile.
			$this->now        += 11 * MINUTE_IN_SECONDS;
			$during['cron']    = $this->runner()->tick( 'cron' )['result'];
			$during['status']  = self::row( $long['document'] )['scan_status'];
			$during['claimed'] = self::row( $long['document'] )['claimed_gmt'];
		};
		add_action( 'add_option_softglaze_pdft_current_doc', $parse );
		$outcome = $this->runner()->tick( 'cli' );
		remove_action( 'add_option_softglaze_pdft_current_doc', $parse );

		$this->assertSame( $start + HOUR_IN_SECONDS, $during['lock'], 'WP-CLI takes the lock for an hour.' );
		$this->assertSame( 'busy', $during['cron'], 'WP-Cron does not take the lock over.' );
		$this->assertSame( 'scanning', $during['status'], 'The claim is not ended as stale.' );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $start ), $during['claimed'] );
		$this->assertSame( 'worked', $outcome['result'], 'The CLI kept its lock to the end of the tick.' );
		$row = self::row( $long['document'] );
		$this->assertSame( array( 'analysed', '0' ), array( $row['scan_status'], $row['scan_attempts'] ) );

		// A WP-Cron batch in a web request (PHPUnit has no time limit, so one is set) takes the lock for five minutes, as before.
		$next   = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$seen   = array();
		$watch  = static function () use ( &$seen ) {
			$seen[] = self::lock_expiry();
		};
		$before = $this->now;
		$limit  = (string) ini_get( 'max_execution_time' );
		ini_set( 'max_execution_time', '120' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test harness only.
		add_action( 'add_option_softglaze_pdft_current_doc', $watch );
		try {
			$this->runner()->tick( 'cron' );
		} finally {
			remove_action( 'add_option_softglaze_pdft_current_doc', $watch );
			ini_set( 'max_execution_time', $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test harness only.
		}
		$this->assertSame( array( $before + 300 ), $seen );
		$this->assertSame( 'analysed', self::row( $next['document'] )['scan_status'] );
	}
}
