<?php
/**
 * The lock lives as long as PHP lets one parse run: an hour where PHP has no time limit (WP-CLI,
 * WP-Cron run through WP-CLI, a host with max_execution_time 0), five minutes or the time limit
 * plus a minute elsewhere. Chosen by the runtime on every path that takes the lock.
 *
 * PHPUnit runs without a time limit; each test sets the one it stands for.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Queue_Runner;

/**
 * Lock lifetime by runtime.
 */
class LockTtlTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Fake time, in seconds.
	 *
	 * @var float
	 */
	private $now = 1800000000.0;

	/**
	 * max_execution_time before the test.
	 *
	 * @var string
	 */
	private $limit = '0';

	/**
	 * Clean state.
	 */
	public function set_up() {
		parent::set_up();
		$this->limit = (string) ini_get( 'max_execution_time' );
		_set_cron_array( array() );
		delete_option( Queue_Runner::STATE_OPTION );
		delete_option( Document_Analysis::MARKER_OPTION );
		Queue_Runner::delete_lock();
	}

	/**
	 * Restores the time limit and removes the copied fixtures.
	 */
	public function tear_down() {
		self::time_limit( $this->limit );
		$this->remove_fixture_files();
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::STATE_OPTION );
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * Sets max_execution_time.
	 *
	 * @param int|string $seconds Seconds; 0 for none.
	 * @return void
	 */
	private static function time_limit( $seconds ) {
		ini_set( 'max_execution_time', (string) $seconds ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test harness only.
	}

	/**
	 * A runner on the fake clock.
	 *
	 * @return Queue_Runner
	 */
	private function runner() {
		$clock = function () {
			return $this->now;
		};
		return new Queue_Runner( new Media_Discovery(), $clock, new Document_Analysis( null, null, $clock ) );
	}

	/**
	 * The lock's expiry each time a file is claimed during $work.
	 *
	 * @param callable $work Work that reads files.
	 * @return int[]
	 */
	private static function expiry_while( callable $work ) {
		global $wpdb;
		$seen  = array();
		$watch = static function () use ( &$seen, $wpdb ) {
			$seen[] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Queue_Runner::LOCK_OPTION ) );
		};
		add_action( 'add_option_' . Document_Analysis::MARKER_OPTION, $watch );
		try {
			$work();
		} finally {
			remove_action( 'add_option_' . Document_Analysis::MARKER_OPTION, $watch );
		}
		return $seen;
	}

	/**
	 * The rule itself.
	 */
	public function test_the_lock_outlives_the_longest_parse_php_allows() {
		self::time_limit( 0 );
		$this->assertSame( Queue_Runner::CLI_LOCK_TTL, Queue_Runner::lock_ttl() );
		self::time_limit( 30 );
		$this->assertSame( Queue_Runner::LOCK_TTL, Queue_Runner::lock_ttl() );
		self::time_limit( 600 );
		$this->assertSame( 660, Queue_Runner::lock_ttl() );
		self::time_limit( 5000 );
		$this->assertSame( Queue_Runner::CLI_LOCK_TTL, Queue_Runner::lock_ttl() );
	}

	/**
	 * WP-Cron where PHP has no time limit (`wp cron event run` from the system cron) takes the
	 * hour-long lock, not the five-minute one.
	 */
	public function test_wp_cron_without_a_time_limit_takes_the_long_lock() {
		self::time_limit( 0 );
		$this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->runner()->start( 1, 'analyse_only' );
		$seen = self::expiry_while(
			function () {
				$this->runner()->tick( 'cron' );
			}
		);
		$this->assertSame( array( (int) $this->now + HOUR_IN_SECONDS ), $seen );
	}

	/**
	 * A new upload read by softglaze_pdft_analyse_new: the hour-long lock without a time limit,
	 * five minutes with a short one.
	 */
	public function test_a_new_upload_takes_the_lock_its_runtime_needs() {
		self::time_limit( 0 );
		$first = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$seen  = self::expiry_while(
			function () use ( $first ) {
				$this->assertSame( 'analysed', $this->runner()->analyse_single( $first['document'] ) );
			}
		);
		$this->assertSame( array( (int) $this->now + HOUR_IN_SECONDS ), $seen );

		self::time_limit( 30 );
		$second = $this->import_file( self::fixture( 'untagged-en.pdf' ) );
		$seen   = self::expiry_while(
			function () use ( $second ) {
				$this->runner()->analyse_single( $second['document'] );
			}
		);
		$this->assertSame( array( (int) $this->now + Queue_Runner::LOCK_TTL ), $seen );
	}

	/**
	 * The Overview screen's REST batch on a host that allows ten-minute requests keeps the lock
	 * eleven minutes.
	 */
	public function test_a_long_time_limit_lengthens_the_lock() {
		self::time_limit( 600 );
		$this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->runner()->start( 1, 'analyse_only' );
		$seen = self::expiry_while(
			function () {
				$this->runner()->tick( 'rest' );
			}
		);
		$this->assertSame( array( (int) $this->now + 660 ), $seen );
	}
}
