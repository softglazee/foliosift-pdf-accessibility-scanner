<?php
/**
 * The scan runner, the upload hook and deactivation.
 *
 * The runner takes a clock so a test can move time forward without waiting: the lock expiry
 * and the time budget both read it. Units are made visible through pre_get_posts, which fires
 * once in every page of Media Library discovery that holds attachments.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;

/**
 * Lock, budget, cursor, pause, scheduling, the upload hook and deactivation.
 */
class QueueRunnerTest extends WP_UnitTestCase {

	/**
	 * The fake time every runner in a test reads, in seconds.
	 *
	 * @var float
	 */
	private $now = 1800000000.0;

	/**
	 * Hooks used by the plugin's cron events.
	 */
	const HOOKS = array( 'softglaze_pdft_run_batch', 'softglaze_pdft_analyse_new', 'softglaze_pdft_weekly_rescan' );

	/**
	 * Starts every test from an empty cron list and no scan state or lock.
	 */
	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_lock' );
		delete_option( 'softglaze_pdft_settings' );
	}

	/**
	 * A runner reading the fake clock.
	 *
	 * @param int $page_size Attachments per discovery unit.
	 * @return Queue_Runner
	 */
	private function runner( $page_size = Media_Discovery::PAGE_SIZE ) {
		return new Queue_Runner(
			new Media_Discovery( null, $page_size ),
			function () {
				return $this->now;
			}
		);
	}

	/**
	 * Creates PDF attachments without the upload hook, so only discovery writes rows.
	 *
	 * @param int $count How many.
	 * @return int[] Attachment IDs in ID order.
	 */
	private function make_pdfs( $count ) {
		remove_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
		$ids = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = self::factory()->attachment->create_object(
				array(
					'file'           => sprintf( '2026/10/example-minutes-%03d.pdf', $i ),
					'post_mime_type' => 'application/pdf',
					'post_title'     => sprintf( 'Example Parks Committee Minutes %d', $i ),
				)
			);
		}
		add_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
		return $ids;
	}

	/**
	 * Records the attachment IDs of each discovery unit, optionally running a callback per unit.
	 *
	 * @param array         $pages    Collects one array of IDs per unit.
	 * @param callable|null $per_unit Called with the unit number (1-based) before the unit's work.
	 * @return void
	 */
	private function watch_units( array &$pages, $per_unit = null ) {
		add_action(
			'pre_get_posts',
			static function ( $query ) use ( &$pages, $per_unit ) {
				if ( 'attachment' !== $query->get( 'post_type' ) || empty( $query->get( 'post__in' ) ) ) {
					return;
				}
				$pages[] = array_map( 'intval', $query->get( 'post__in' ) );
				if ( null !== $per_unit ) {
					$per_unit( count( $pages ) );
				}
			}
		);
	}

	/**
	 * Rows in the options table named softglaze_pdft_lock.
	 *
	 * @return int
	 */
	private static function lock_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, 'softglaze_pdft_lock' ) );
	}

	/**
	 * The stored lock expiry, read from the database.
	 *
	 * @return string|null
	 */
	private static function lock_value() {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'softglaze_pdft_lock' ) );
	}

	/**
	 * Rows in the documents table.
	 *
	 * @return int
	 */
	private static function row_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new Repository() )->table_name() ) );
	}

	/**
	 * Every scheduled event of the plugin's three hooks: hook => list of argument arrays.
	 *
	 * @return array<string, array<int, array>>
	 */
	private static function our_events() {
		$found = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( (array) $events as $hook => $instances ) {
				if ( in_array( $hook, self::HOOKS, true ) ) {
					foreach ( $instances as $instance ) {
						$found[ $hook ][] = $instance['args'];
					}
				}
			}
		}
		return $found;
	}

	/**
	 * Section 6.2 step 1: a held lock makes another tick return busy and change nothing.
	 */
	public function test_held_lock_makes_a_tick_return_busy() {
		$this->make_pdfs( 3 );
		$runner = $this->runner();
		$runner->start( 1 );

		$holder = $this->runner();
		$this->assertTrue( $holder->acquire_lock() );

		$outcome = $runner->tick( 'rest' );

		$this->assertSame( 'busy', $outcome['result'] );
		$state = Queue_Runner::get_state();
		$this->assertSame( 'discover_media', $state['phase'] );
		$this->assertSame( 0, $state['cursor']['attachment'] );
		$this->assertSame( 0, $state['counts']['found'] );
		$this->assertSame( 0, self::row_count() );
		$this->assertSame( 1, self::lock_rows() );
		$this->assertSame( (string) ( 1800000000 + 300 ), self::lock_value(), 'The busy tick leaves the holder\'s lock alone.' );
	}

	/**
	 * Two lock attempts in a row give exactly one winner, through INSERT IGNORE.
	 */
	public function test_two_lock_attempts_give_exactly_one_winner() {
		$first  = $this->runner();
		$second = $this->runner();

		$this->assertSame( array( true, false ), array( $first->acquire_lock(), $second->acquire_lock() ) );
		$this->assertSame( 1, self::lock_rows() );
		$this->assertSame( '1800000300', self::lock_value() );
		$this->assertTrue( $first->holds_lock() );
		$this->assertFalse( $second->holds_lock() );
	}

	/**
	 * The lock is never read or written through the options API.
	 */
	public function test_lock_bypasses_add_option_and_get_option() {
		$seen = array();
		add_filter(
			'pre_option_softglaze_pdft_lock',
			static function ( $value ) use ( &$seen ) {
				$seen[] = 'get_option';
				return $value;
			}
		);
		add_action(
			'add_option',
			static function ( $option ) use ( &$seen ) {
				if ( 'softglaze_pdft_lock' === $option ) {
					$seen[] = 'add_option';
				}
			}
		);

		$runner = $this->runner();
		$this->assertTrue( $runner->acquire_lock() );
		$this->assertTrue( $runner->release_lock() );

		$this->assertSame( array(), $seen );
		$this->assertSame( 0, self::lock_rows() );
	}

	/**
	 * An expired lock is taken over once: by the first request whose conditional UPDATE changes the row.
	 */
	public function test_expired_lock_is_taken_over_once() {
		$old = $this->runner();
		$this->assertTrue( $old->acquire_lock() );

		$this->now += 301;
		$taker = $this->runner();
		$late  = $this->runner();

		$this->assertTrue( $taker->acquire_lock() );
		$this->assertFalse( $late->acquire_lock() );
		$this->assertSame( 1, self::lock_rows() );
		$this->assertSame( '1800000601', self::lock_value() );

		$this->assertFalse( $old->refresh_lock(), 'The old holder learns that it lost the lock.' );
		$this->assertFalse( $old->release_lock(), 'The old holder cannot delete the new holder\'s lock.' );
		$this->assertSame( 1, self::lock_rows() );
	}

	/**
	 * A lock that has not expired is never taken over.
	 */
	public function test_live_lock_is_not_taken_over() {
		$holder = $this->runner();
		$this->assertTrue( $holder->acquire_lock() );

		$this->now += 299;
		$this->assertFalse( $this->runner()->acquire_lock() );
		$this->assertSame( '1800000300', self::lock_value() );
	}

	/**
	 * The holder's refresh moves the expiry forward, so a rival cannot take a lock that is still in use.
	 */
	public function test_refresh_moves_the_expiry_forward() {
		$cli = $this->runner();
		$this->assertTrue( $cli->acquire_lock() );

		$this->now += 250;
		$this->assertTrue( $cli->refresh_lock() );
		$this->assertSame( '1800000550', self::lock_value() );

		$this->now += 100;
		$this->assertFalse( $this->runner()->acquire_lock(), 'Past the first expiry, but the refreshed lock still holds.' );
		$this->assertTrue( $cli->holds_lock() );
	}

	/**
	 * A long CLI-style tick (no time budget, 200 s per unit) is never taken over, because the
	 * holder refreshes the expiry after every unit.
	 */
	public function test_holder_refresh_keeps_a_long_cli_run_from_takeover() {
		$this->make_pdfs( 9 );
		$cli = $this->runner( 2 );
		$cli->start( 1 );

		$rival = $this->runner( 2 );
		$wins  = array();
		$pages = array();
		$this->watch_units(
			$pages,
			function () use ( $rival, &$wins ) {
				$this->now += 200;
				$wins[]     = $rival->acquire_lock();
			}
		);

		$outcome = $cli->tick( 'cli' );

		$this->assertSame( 'worked', $outcome['result'] );
		$this->assertCount( 5, $pages, 'Nine attachments in pages of two are five units.' );
		$this->assertSame( array( false, false, false, false, false ), $wins );
		$this->assertSame( 9, self::row_count() );
		$this->assertSame( 'discover_links', $outcome['state']['phase'], 'The tick stops when its phase is done.' );
		$this->assertSame( 0, self::lock_rows(), 'The lock is released at the end of the tick.' );
	}

	/**
	 * F3 (runner part): a tick stopped by its time budget after three units resumes at unit four.
	 */
	public function test_tick_stopped_after_three_units_resumes_at_unit_four() {
		$ids    = $this->make_pdfs( 9 );
		$runner = $this->runner( 2 );
		$runner->start( 1 );

		$pages = array();
		$this->watch_units(
			$pages,
			function () {
				$this->now += 4;
			}
		);

		// REST budget is 10 s: the units end at +4, +8 and +12 s, so the third one is the last.
		$first = $runner->tick( 'rest' );

		$this->assertSame( 'worked', $first['result'] );
		$this->assertSame( array( array( $ids[0], $ids[1] ), array( $ids[2], $ids[3] ), array( $ids[4], $ids[5] ) ), $pages );
		$state = Queue_Runner::get_state();
		$this->assertSame( 'discover_media', $state['phase'] );
		$this->assertSame( $ids[5], $state['cursor']['attachment'], 'The cursor was saved after unit three.' );
		$this->assertSame( 6, $state['counts']['found'] );
		$this->assertSame( 6, self::row_count() );
		$this->assertNotFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ), 'Work remains, so the next tick is scheduled.' );

		$pages  = array();
		$second = $this->runner( 2 )->tick( 'rest' );

		$this->assertSame( array( $ids[6], $ids[7] ), $pages[0], 'Unit four starts right after the cursor.' );
		$this->assertSame( array( array( $ids[6], $ids[7] ), array( $ids[8] ) ), $pages );
		$this->assertSame( 9, self::row_count() );
		$this->assertSame( 9, $second['state']['counts']['found'] );
		$this->assertSame( 'discover_links', $second['state']['phase'] );
	}

	/**
	 * Pause stops scheduling: no next tick while paused; Resume schedules one again.
	 */
	public function test_pause_stops_scheduling() {
		$this->make_pdfs( 3 );
		$runner = $this->runner();

		$started = $runner->start( 1 );
		$this->assertSame( 'started', $started['result'] );
		$this->assertNotFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ) );

		$paused = $runner->pause();
		$this->assertSame( 'paused', $paused['result'] );
		$this->assertTrue( $paused['state']['paused'] );
		$this->assertFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ) );

		$tick = $this->runner()->tick( 'cron' );
		$this->assertSame( 'paused', $tick['result'] );
		$this->assertFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ), 'A paused tick schedules nothing.' );
		$this->assertSame( 0, self::row_count() );
		$this->assertSame( 0, Queue_Runner::get_state()['cursor']['attachment'] );

		$this->assertSame( 'already_paused', $runner->pause()['result'] );

		$resumed = $runner->resume();
		$this->assertSame( 'resumed', $resumed['result'] );
		$this->assertFalse( $resumed['state']['paused'] );
		$this->assertNotFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ) );
		$this->assertSame( 'not_paused', $runner->resume()['result'] );
	}

	/**
	 * A Pause that arrives while a tick is working is kept: the tick saves its cursor, keeps the
	 * pause and stops at the end of that unit.
	 */
	public function test_pause_during_a_tick_is_never_overwritten() {
		$ids = $this->make_pdfs( 9 );
		$cli = $this->runner( 2 );
		$cli->start( 1 );

		$pages  = array();
		$paused = false;
		$this->watch_units(
			$pages,
			static function ( $unit ) use ( &$paused ) {
				if ( 2 === $unit && ! $paused ) {
					$paused = true;
					( new Queue_Runner() )->pause();
				}
			}
		);

		$outcome = $cli->tick( 'cli' );

		$this->assertCount( 2, $pages, 'The tick stops after the unit in which Pause arrived.' );
		$state = Queue_Runner::get_state();
		$this->assertTrue( $state['paused'] );
		$this->assertSame( $ids[3], $state['cursor']['attachment'] );
		$this->assertSame( 4, $state['counts']['found'] );
		$this->assertTrue( $outcome['state']['paused'] );
		$this->assertFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ) );

		$cli->resume();
		$pages = array();
		$this->runner( 2 )->tick( 'cli' );
		$this->assertSame( array( $ids[4], $ids[5] ), $pages[0] );
		$this->assertSame( 9, self::row_count() );
	}

	/**
	 * A whole run: each tick works one phase, the analyse phase reads every row (these factory
	 * attachments have no file, so each one ends `missing` with the reason `file_missing`), the
	 * run ends idle with the last full scan time, scan_finished fires once and no lock or event is
	 * left.
	 */
	public function test_a_full_run_ends_idle_with_every_row_read() {
		$this->make_pdfs( 3 );
		self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-photo.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$finished = array();
		add_action(
			'softglaze_pdft_scan_finished',
			static function ( $run_id, $counts ) use ( &$finished ) {
				$finished[] = array( $run_id, $counts );
			},
			10,
			2
		);

		$runner  = $this->runner();
		$started = $runner->start( 7 );
		$run_id  = $started['state']['run_id'];
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{12}$/', $run_id );
		$this->assertSame( 3, $started['state']['total'] );
		$this->assertSame( 7, $started['state']['requested_by'] );
		$this->assertSame( 'already_running', $runner->start( 7 )['result'] );

		$phases = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$outcome  = $this->runner()->tick( 'rest' );
			$phases[] = $outcome['state']['phase'];
			if ( 'idle' === $outcome['state']['phase'] ) {
				break;
			}
		}

		$this->assertSame( array( 'discover_links', 'analyse', 'finishing', 'idle' ), $phases );
		$state = Queue_Runner::get_state();
		$this->assertSame( 3, $state['counts']['found'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', 1800000000 ), $state['last_full_scan_gmt'] );
		$this->assertSame( $run_id, $state['run_id'] );
		$this->assertFalse( $state['paused'] );
		$this->assertSame( array( array( $run_id, $state['counts'] ) ), $finished );
		$this->assertSame( 3, self::row_count() );
		$this->assertSame( array( 'media' => array( 'missing' => 3 ) ), ( new Repository() )->counts() );
		global $wpdb;
		$this->assertSame( array( 'file_missing' ), $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT scan_error FROM %i', ( new Repository() )->table_name() ) ) );
		$this->assertSame( 0, self::lock_rows() );
		$this->assertSame( array(), self::our_events() );

		$this->assertSame( 'idle', $this->runner()->tick( 'cron' )['result'] );
	}

	/**
	 * The status line and the progress bar values follow the state: idle, running, paused, finished.
	 */
	public function test_summary_follows_the_state() {
		$this->make_pdfs( 3 );
		$runner = $this->runner();

		$idle = Scan_Status::summary( Queue_Runner::get_state() );
		$this->assertTrue( $idle['idle'] );
		$this->assertSame( 'Not running', $idle['state_label'] );
		$this->assertSame( array( 0, 1 ), array( $idle['progress']['value'], $idle['progress']['max'] ) );
		$this->assertStringStartsWith( 'No scan has run yet.', $idle['message'] );

		$runner->start( 1 );
		$running = Scan_Status::summary( Queue_Runner::get_state() );
		$this->assertTrue( $running['running'] );
		$this->assertSame( 'Running', $running['state_label'] );
		$this->assertSame( array( 0, 3 ), array( $running['progress']['value'], $running['progress']['max'] ) );
		$this->assertSame( 'Listing the PDF files in the Media Library: 0 of 3 found.', $running['message'] );

		$runner->tick( 'rest' );
		$runner->pause();
		$paused = Scan_Status::summary( Queue_Runner::get_state() );
		$this->assertTrue( $paused['paused'] );
		$this->assertFalse( $paused['running'] );
		$this->assertSame( 'Paused', $paused['state_label'] );
		$this->assertSame( 'Scan paused: 3 PDF files found in the Media Library. Resume continues from the same place.', $paused['message'] );
		$this->assertSame( '3 of 3 PDF files found', $paused['progress']['text'] );

		$runner->resume();
		for ( $i = 0; $i < 4; $i++ ) {
			$runner->tick( 'rest' );
		}
		$done = Scan_Status::summary( Queue_Runner::get_state() );
		$this->assertTrue( $done['idle'] );
		$this->assertSame( array( 3, 3 ), array( $done['progress']['value'], $done['progress']['max'] ) );
		$this->assertStringStartsWith( 'The last scan finished on ', $done['message'] );
		$this->assertStringEndsWith( 'It found 3 PDF files in the Media Library.', $done['message'] );
	}

	/**
	 * The state option is not autoloaded and holds every field of the scan state.
	 */
	public function test_state_option_is_not_autoloaded() {
		$this->runner()->start( 1 );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, 'softglaze_pdft_scan_state' ) );
		$this->assertContains( $autoload, array( 'off', 'no' ) );

		$state = Queue_Runner::get_state();
		foreach ( array( 'run_id', 'phase', 'cursor', 'counts', 'started_gmt', 'last_tick_gmt', 'paused', 'requested_by', 'mode' ) as $field ) {
			$this->assertArrayHasKey( $field, $state, $field );
		}
		foreach ( array( 'found', 'analysed', 'failed', 'skipped' ) as $count ) {
			$this->assertArrayHasKey( $count, $state['counts'], $count );
		}
		$this->assertSame( 'full', $state['mode'] );
	}

	/**
	 * The next tick is scheduled only when wp_next_scheduled() finds none.
	 */
	public function test_next_tick_is_scheduled_only_when_none_exists() {
		$this->make_pdfs( 5 );
		$runner = $this->runner( 2 );
		$runner->start( 1 );
		_set_cron_array( array() );
		$later = time() + 500;
		wp_schedule_single_event( $later, 'softglaze_pdft_run_batch' );

		$pages = array();
		$this->watch_units(
			$pages,
			function () {
				$this->now += 11;
			}
		);
		$runner->tick( 'rest' );

		$this->assertSame( array( 'softglaze_pdft_run_batch' => array( array() ) ), self::our_events() );
		$this->assertSame( $later, wp_next_scheduled( 'softglaze_pdft_run_batch' ) );
	}

	/**
	 * Section 6.2 step 2: the tick asks WordPress to raise the memory limit in its own context.
	 */
	public function test_tick_raises_the_memory_limit_in_its_own_context() {
		// The test (not the plugin) sets a limit below WP_MAX_MEMORY_LIMIT, so wp_raise_memory_limit() reaches its filter; with -1 it would return first.
		$limit_before = ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		$calls = 0;
		add_filter(
			'softglaze_pdft_memory_limit',
			static function ( $limit ) use ( &$calls ) {
				++$calls;
				return $limit;
			}
		);

		$runner = $this->runner();
		$runner->start( 1 );
		$this->assertSame( 0, $calls, 'Starting a scan does not raise memory.' );
		$runner->tick( 'cron' );
		ini_set( 'memory_limit', $limit_before ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		$this->assertSame( 1, $calls );
	}

	/**
	 * Time budget: cron uses the setting (20 s), REST 10 s at most, CLI none; filterable.
	 */
	public function test_time_budget_by_driver() {
		$runner = $this->runner();
		$this->assertSame( 20.0, $runner->time_budget( 'cron' ) );
		$this->assertSame( 10.0, $runner->time_budget( 'rest' ) );
		$this->assertSame( 0.0, $runner->time_budget( 'cli' ) );

		update_option( Settings::OPTION, array( 'time_budget_seconds' => 8 ) );
		$this->assertSame( 8.0, $runner->time_budget( 'cron' ) );
		$this->assertSame( 8.0, $runner->time_budget( 'rest' ) );

		add_filter(
			'softglaze_pdft_batch_time_budget',
			static function ( $seconds, $driver ) {
				return 'cron' === $driver ? 7 : $seconds;
			},
			10,
			2
		);
		$this->assertSame( 7.0, $runner->time_budget( 'cron' ) );
		$this->assertSame( 8.0, $runner->time_budget( 'rest' ) );
	}

	/**
	 * Section 5.7: a new PDF upload gets a queued `media` row at once and an analyse_new event in 60 s.
	 */
	public function test_new_pdf_upload_is_queued_and_scheduled() {
		$before = time();
		$id     = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-new-agenda.pdf',
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Example Board Agenda',
			)
		);

		$row = ( new Repository() )->get_by_attachment( $id );
		$this->assertNotNull( $row );
		$this->assertSame( 'media', $row['source'] );
		$this->assertSame( 'queued', $row['scan_status'] );
		$this->assertSame( Repository::attachment_key( $id ), $row['url_hash'] );
		$this->assertSame( '2026/10/example-new-agenda.pdf', $row['file_rel_path'] );

		$args = array( (int) $row['id'] );
		$when = wp_next_scheduled( 'softglaze_pdft_analyse_new', $args );
		$this->assertNotFalse( $when );
		$this->assertGreaterThanOrEqual( $before + 60, $when );
		$this->assertLessThanOrEqual( time() + 60, $when );

		self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-photo.png',
				'post_mime_type' => 'image/png',
			)
		);
		$this->assertSame( 1, self::row_count(), 'Other uploads get no row.' );
		$this->assertCount( 1, self::our_events()['softglaze_pdft_analyse_new'] );
	}

	/**
	 * The upload hook follows the rule of the content-save hooks.
	 * On a site without the plugin's tables a PDF upload installs nothing unless the plugin is
	 * network-activated; when it is, the tables are installed and the file is listed.
	 *
	 * @group multisite
	 */
	public function test_upload_on_a_site_without_tables_follows_network_activation() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		update_site_option( 'active_sitewide_plugins', array() );
		$site = self::factory()->blog->create( array( 'path' => '/example-upload/' ) );

		switch_to_blog( $site );
		$this->assertFalse( get_option( 'softglaze_pdft_db_version' ), 'The new site has no tables.' );
		self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-not-ours.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$version = get_option( 'softglaze_pdft_db_version' );
		$events  = self::our_events();
		restore_current_blog();

		$this->assertFalse( $version, 'An upload on a site where the plugin is not active installs nothing.' );
		$this->assertSame( array(), $events );

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		$other = self::factory()->blog->create( array( 'path' => '/example-upload-network/' ) );
		switch_to_blog( $other );
		// wp_initialize_site installed the new site already; take it back to "never had an admin request".
		delete_option( 'softglaze_pdft_db_version' );
		$id      = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-network-agenda.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$version = get_option( 'softglaze_pdft_db_version' );
		$row     = ( new Repository() )->get_by_attachment( $id );
		restore_current_blog();

		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, $version, 'Network-activated: the upload installs the tables.' );
		$this->assertNotNull( $row );
		$this->assertSame( 'queued', $row['scan_status'] );
	}

	/**
	 * With auto_analyse_uploads off, the upload is still listed but nothing is scheduled.
	 */
	public function test_upload_is_listed_without_analysis_when_auto_analyse_is_off() {
		update_option( Settings::OPTION, array( 'auto_analyse_uploads' => false ) );

		$id = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-report.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);

		$this->assertSame( 'queued', ( new Repository() )->get_by_attachment( $id )['scan_status'] );
		$this->assertSame( array(), self::our_events() );
	}

	/**
	 * Section 16: deactivation leaves zero events for all three hooks, including two per-document
	 * analyse_new events, deletes the lock and the current-document marker, and pauses the scan.
	 */
	public function test_deactivation_leaves_no_events_and_pauses_the_scan() {
		$this->make_pdfs( 2 );
		$runner = $this->runner();
		$runner->start( 1 );
		wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'softglaze_pdft_weekly_rescan' );
		wp_schedule_single_event( time() + 60, 'softglaze_pdft_analyse_new', array( 11 ) );
		wp_schedule_single_event( time() + 60, 'softglaze_pdft_analyse_new', array( 12 ) );
		$this->assertTrue( $runner->acquire_lock() );
		update_option( 'softglaze_pdft_current_doc', 11, false );

		$events = self::our_events();
		$this->assertSame( array( array( 11 ), array( 12 ) ), $events['softglaze_pdft_analyse_new'] );
		$this->assertCount( 1, $events['softglaze_pdft_run_batch'] );
		$this->assertCount( 1, $events['softglaze_pdft_weekly_rescan'] );

		Plugin::deactivate( false );

		$this->assertSame( array(), self::our_events() );
		$this->assertSame( 0, self::lock_rows() );
		$this->assertFalse( get_option( 'softglaze_pdft_current_doc' ) );
		$state = Queue_Runner::get_state();
		$this->assertTrue( $state['paused'] );
		$this->assertSame( 'discover_media', $state['phase'] );
	}

	/**
	 * Section 16: network deactivation does the same on every site that has the plugin's tables.
	 *
	 * @group multisite
	 */
	public function test_network_deactivation_clears_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		update_option( 'softglaze_pdft_db_version', SOFTGLAZE_PDFT_DB_VERSION );
		_set_cron_array( array() );
		wp_schedule_single_event( time() + 15, 'softglaze_pdft_run_batch' );
		wp_schedule_single_event( time() + 60, 'softglaze_pdft_analyse_new', array( 4 ) );
		wp_schedule_single_event( time() + 60, 'softglaze_pdft_analyse_new', array( 5 ) );
		$this->assertCount( 2, self::our_events() );
		restore_current_blog();

		wp_schedule_single_event( time() + 60, 'softglaze_pdft_analyse_new', array( 9 ) );

		Plugin::deactivate( true );

		$this->assertSame( array(), self::our_events() );
		switch_to_blog( $site );
		$this->assertSame( array(), self::our_events() );
		restore_current_blog();
	}

	/**
	 * A site whose weekly event is gone while "Weekly full scan" is on (a
	 * network deactivation and reactivation, which does not reach activate()'s per-site work, or
	 * a database restored without its cron option) gets it back on its next admin request, once.
	 * With the setting off, nothing is scheduled.
	 */
	public function test_weekly_event_comes_back_on_the_next_admin_request() {
		$weekly = static function () {
			$events = self::our_events();
			return isset( $events['softglaze_pdft_weekly_rescan'] ) ? count( $events['softglaze_pdft_weekly_rescan'] ) : 0;
		};
		// Only the plugin's own admin_init callbacks run here: core's expect a real wp-admin request (headers, privacy text).
		$ours = array();
		foreach ( $GLOBALS['wp_filter']['admin_init']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && is_string( $callback['function'][0] ) && 0 === strpos( $callback['function'][0], 'SoftGlaze\\PdfTriage\\' ) ) {
					$ours[] = array( $callback['function'], $priority );
				}
			}
		}
		remove_all_actions( 'admin_init' );
		foreach ( $ours as $hooked ) {
			add_action( 'admin_init', $hooked[0], $hooked[1] );
		}
		update_option( Settings::OPTION, array( 'weekly_rescan' => true ) );
		$this->assertSame( 1, $weekly() );

		if ( is_multisite() ) {
			Plugin::deactivate( true );
			Plugin::activate( true );
		} else {
			wp_unschedule_hook( 'softglaze_pdft_weekly_rescan' );
		}
		$this->assertSame( 0, $weekly(), 'The event is gone.' );
		$this->assertTrue( (bool) Settings::get( 'weekly_rescan' ), 'The setting is still on.' );

		do_action( 'admin_init' );
		$this->assertSame( 1, $weekly(), 'The next admin request schedules it again.' );
		do_action( 'admin_init' );
		$this->assertSame( 1, $weekly(), 'Once.' );

		update_option( Settings::OPTION, array( 'weekly_rescan' => false ) );
		do_action( 'admin_init' );
		$this->assertSame( 0, $weekly(), 'Off: nothing is scheduled.' );
	}
}
