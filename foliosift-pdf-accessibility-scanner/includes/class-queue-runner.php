<?php
/**
 * The scan runner: state machine, atomic lock and one tick (blueprint section 6).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a scan in small units behind one lock, so WP-Cron, the open Overview screen and WP-CLI
 * can drive the same scan but never work at the same time (blueprint D7, D23).
 *
 * Phases: idle, discover_media, discover_links, analyse, finishing, then idle again; a running
 * scan can be paused in any phase. One tick works the current phase until its time budget is
 * used, the phase is done or staff paused, saving the cursor after every unit.
 *
 * Two options rows are written with prepared SQL instead of the options API:
 * - softglaze_pdft_lock, because add_option() is not atomic: it checks a cached copy and then
 *   runs INSERT ... ON DUPLICATE KEY UPDATE, so two requests can both believe they hold it;
 * - softglaze_pdft_scan_state, by compare-and-swap, because update_option() is last-writer-wins:
 *   a batch saving its cursor could otherwise overwrite a Pause that arrived a moment earlier.
 * Both are read straight from the table for the same reason (a cached copy can be stale), and
 * neither is autoloaded.
 */
final class Queue_Runner {

	/**
	 * Scan state option (section 6.1), stored as JSON.
	 */
	const STATE_OPTION = 'softglaze_pdft_scan_state';

	/**
	 * Lock option; its value is the expiry as a Unix timestamp.
	 */
	const LOCK_OPTION = 'softglaze_pdft_lock';

	/**
	 * Marker of the document being read, for the shutdown handler (Phase 2).
	 */
	const CURRENT_DOC_OPTION = 'softglaze_pdft_current_doc';

	/**
	 * Cron hook of the batch chain.
	 */
	const BATCH_HOOK = 'softglaze_pdft_run_batch';

	/**
	 * Cron hook that analyses one new upload; scheduled with array( $document_id ).
	 */
	const ANALYSE_NEW_HOOK = 'softglaze_pdft_analyse_new';

	/**
	 * Cron hook of the optional weekly rescan.
	 */
	const WEEKLY_HOOK = 'softglaze_pdft_weekly_rescan';

	/**
	 * Every cron hook the plugin schedules, for deactivation and uninstall.
	 */
	const CRON_HOOKS = array( self::BATCH_HOOK, self::ANALYSE_NEW_HOOK, self::WEEKLY_HOOK );

	/**
	 * Seconds a lock lives without a refresh.
	 */
	const LOCK_TTL = 300;

	/**
	 * Seconds between the end of one cron batch and the next.
	 */
	const NEXT_TICK_DELAY = 15;

	/**
	 * Longest batch a REST request runs, so the browser gets its answer quickly.
	 */
	const REST_BUDGET = 10;

	/**
	 * Who calls tick(): WP-Cron, the Overview screen through REST, or WP-CLI.
	 */
	const DRIVERS = array( 'cron', 'rest', 'cli' );

	/**
	 * The state machine's phases, in order.
	 */
	const PHASES = array( 'idle', 'discover_media', 'discover_links', 'analyse', 'finishing' );

	/**
	 * Attempts at one compare-and-swap write before giving up.
	 */
	const STATE_WRITE_ATTEMPTS = 10;

	/**
	 * Media Library discovery.
	 *
	 * @var Media_Discovery
	 */
	private $discovery;

	/**
	 * Returns the current time in seconds; tests pass a fake clock.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Expiry this runner last wrote to the lock row; 0 when it holds no lock.
	 *
	 * @var int
	 */
	private $lock_expires = 0;

	/**
	 * Whether on_shutdown() is registered for this runner.
	 *
	 * @var bool
	 */
	private $shutdown_registered = false;

	/**
	 * Sets the discovery service and the clock.
	 *
	 * @param Media_Discovery|null $discovery Discovery to run; a new one when null.
	 * @param callable|null        $clock     Returns the time in seconds; microtime( true ) when null.
	 */
	public function __construct( $discovery = null, $clock = null ) {
		$this->discovery = $discovery instanceof Media_Discovery ? $discovery : new Media_Discovery();
		$this->clock     = is_callable( $clock ) ? $clock : static function () {
			return microtime( true );
		};
	}

	/**
	 * Hooks the cron callbacks. They run on every request type, because WP-Cron runs in its own.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_cron_batch' ) );
		add_action( self::ANALYSE_NEW_HOOK, array( __CLASS__, 'analyse_new' ) );
	}

	/**
	 * Callback of softglaze_pdft_run_batch.
	 *
	 * @return void
	 */
	public static function run_cron_batch() {
		( new self() )->tick( 'cron' );
	}

	/**
	 * Callback of softglaze_pdft_analyse_new: analyses one new upload.
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	public static function analyse_new( $document_id ) {
		// TODO(Phase 2b): analyse this one document (quick scan, then the full parse within the limits); until then the row stays queued.
		unset( $document_id );
	}

	/**
	 * The state of a site that has never scanned.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_state() {
		return array(
			'rev'                => 0,
			'run_id'             => '',
			'phase'              => 'idle',
			'step'               => '',
			'mode'               => 'full',
			'paused'             => false,
			'requested_by'       => 0,
			'cursor'             => self::empty_cursor(),
			'counts'             => self::empty_counts(),
			'total'              => 0,
			'started_gmt'        => '',
			'last_tick_gmt'      => '',
			'finished_gmt'       => '',
			'last_full_scan_gmt' => '',
		);
	}

	/**
	 * The scan state, read from the table (never from the object cache).
	 *
	 * @return array<string, mixed>
	 */
	public static function get_state() {
		return self::parse_state( self::read_raw_state() );
	}

	/**
	 * Starts a scan when none is in progress.
	 *
	 * @param int    $user_id Who started it.
	 * @param string $mode    'full', or 'analyse_only' to skip discovery.
	 * @return array{result: string, state: array<string, mixed>} result 'started' or 'already_running'.
	 */
	public function start( $user_id = 0, $mode = 'full' ) {
		Installer::maybe_install();

		$mode    = 'analyse_only' === $mode ? 'analyse_only' : 'full';
		$total   = 'full' === $mode ? $this->discovery->count_pdf_attachments() : 0;
		$now     = $this->gmt();
		$user_id = absint( $user_id );

		list( $started, $state ) = self::change_state(
			static function ( array $current ) use ( $mode, $total, $now, $user_id ) {
				if ( 'idle' !== $current['phase'] ) {
					return null;
				}
				$next                       = self::default_state();
				$next['run_id']             = wp_generate_password( 12, false );
				$next['phase']              = 'full' === $mode ? 'discover_media' : 'analyse';
				$next['step']               = 'full' === $mode ? 'attachments' : '';
				$next['mode']               = $mode;
				$next['requested_by']       = $user_id;
				$next['total']              = $total;
				$next['started_gmt']        = $now;
				$next['last_full_scan_gmt'] = $current['last_full_scan_gmt'];
				return $next;
			}
		);

		if ( $started ) {
			$this->ensure_next_tick();
		}

		return self::outcome( $started ? 'started' : 'already_running', $state );
	}

	/**
	 * Pauses a running scan and removes its pending batch. A tick at work stops after its unit.
	 *
	 * @return array{result: string, state: array<string, mixed>} result 'paused', 'already_paused' or 'not_running'.
	 */
	public function pause() {
		list( $changed, $state ) = self::change_state(
			static function ( array $current ) {
				if ( 'idle' === $current['phase'] || $current['paused'] ) {
					return null;
				}
				$current['paused'] = true;
				return $current;
			}
		);

		if ( $changed ) {
			wp_unschedule_hook( self::BATCH_HOOK );
			return self::outcome( 'paused', $state );
		}

		return self::outcome( 'idle' === $state['phase'] ? 'not_running' : 'already_paused', $state );
	}

	/**
	 * Resumes a paused scan from its saved cursor.
	 *
	 * @return array{result: string, state: array<string, mixed>} result 'resumed', 'not_paused' or 'not_running'.
	 */
	public function resume() {
		list( $changed, $state ) = self::change_state(
			static function ( array $current ) {
				if ( 'idle' === $current['phase'] || ! $current['paused'] ) {
					return null;
				}
				$current['paused'] = false;
				return $current;
			}
		);

		if ( $changed ) {
			$this->ensure_next_tick();
			return self::outcome( 'resumed', $state );
		}

		return self::outcome( 'idle' === $state['phase'] ? 'not_running' : 'not_paused', $state );
	}

	/**
	 * Works the current phase until the time budget is used, the phase is done or staff paused
	 * (blueprint section 6.2).
	 *
	 * @param string $driver 'cron', 'rest' or 'cli'.
	 * @return array{result: string, state: array<string, mixed>} result 'worked', 'busy', 'idle', 'paused', 'lost_lock' or 'not_saved'.
	 */
	public function tick( $driver = 'cron' ) {
		$driver = in_array( $driver, self::DRIVERS, true ) ? $driver : 'cron';
		Installer::maybe_install();

		$state = self::get_state();
		if ( 'idle' === $state['phase'] ) {
			return self::outcome( 'idle', $state );
		}
		if ( $state['paused'] ) {
			return self::outcome( 'paused', $state );
		}

		if ( ! $this->acquire_lock() ) {
			// The holder may be a web request that ends without seeing that cron consumed this event.
			if ( 'cron' === $driver ) {
				$this->ensure_next_tick();
			}
			return self::outcome( 'busy', $state );
		}

		if ( ! $this->shutdown_registered ) {
			register_shutdown_function( array( $this, 'on_shutdown' ) );
			$this->shutdown_registered = true;
		}
		wp_raise_memory_limit( 'softglaze_pdft' );
		$budget   = $this->time_budget( $driver );
		$deadline = $budget > 0 ? $this->now() + $budget : 0.0;

		// TODO(Phase 2b): requeue `scanning` claims older than 10 minutes, then fail a file on its second stop (blueprint section 5.5).

		$result = 'worked';
		$state  = self::get_state();
		while ( 'idle' !== $state['phase'] && ! $state['paused'] ) {
			$phase  = $state['phase'];
			$change = $this->run_unit( $state );
			$run_id = $state['run_id'];
			$now    = $this->gmt();

			list( $saved, $state ) = self::change_state(
				static function ( array $current ) use ( $run_id, $change, $now ) {
					return self::apply_unit( $current, $run_id, $change, $now );
				}
			);
			if ( ! $saved ) {
				$result = 'not_saved';
				break;
			}
			if ( ! $this->refresh_lock() ) {
				$result = 'lost_lock';
				break;
			}
			if ( 'finishing' === $phase && 'idle' === $state['phase'] ) {
				/**
				 * Fires once when a scan run reaches its end.
				 *
				 * @param string $run_id Run identifier (12 characters).
				 * @param array  $counts found, missing, analysed, failed and skipped for this run.
				 */
				do_action( 'softglaze_pdft_scan_finished', $state['run_id'], $state['counts'] );
			}
			if ( $state['phase'] !== $phase ) {
				break;
			}
			if ( $deadline > 0 && $this->now() >= $deadline ) {
				break;
			}
		}

		$this->release_lock();
		Scan_Status::clear_totals();

		if ( 'idle' === self::get_state()['phase'] ) {
			wp_unschedule_hook( self::BATCH_HOOK );
		} else {
			$this->ensure_next_tick();
		}

		return self::outcome( $result, $state );
	}

	/**
	 * Seconds one tick may work: cron uses the time_budget_seconds setting, REST at most 10,
	 * both at most half of max_execution_time when that is set; WP-CLI has no budget (0).
	 *
	 * @param string $driver 'cron', 'rest' or 'cli'.
	 * @return float
	 */
	public function time_budget( $driver ) {
		if ( 'cli' === $driver ) {
			return 0.0;
		}

		$seconds = (float) Settings::get( 'time_budget_seconds' );
		if ( 'rest' === $driver ) {
			$seconds = min( (float) self::REST_BUDGET, $seconds );
		}
		$max_execution = (int) ini_get( 'max_execution_time' );
		if ( $max_execution > 0 ) {
			$seconds = min( $seconds, $max_execution / 2 );
		}

		/**
		 * Filters the seconds one batch may work before it stops and schedules the next.
		 *
		 * @param float  $seconds Budget in seconds.
		 * @param string $driver  'cron' or 'rest'.
		 */
		$seconds = (float) apply_filters( 'softglaze_pdft_batch_time_budget', $seconds, $driver );

		return min( 60.0, max( 1.0, $seconds ) );
	}

	/**
	 * Takes the lock: a prepared INSERT IGNORE, or the takeover of an expired lock by a
	 * conditional UPDATE. Either one must change exactly one row.
	 *
	 * @return bool Whether this runner now holds the lock.
	 */
	public function acquire_lock() {
		global $wpdb;

		$now     = $this->now_int();
		$expires = $now + self::LOCK_TTL;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock; core add_option() is not atomic.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::LOCK_OPTION, (string) $expires, 'off' ) );
		if ( 1 !== (int) $wpdb->rows_affected ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock; only one request can change the expired row.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, (string) $expires, self::LOCK_OPTION, $now ) );
			if ( 1 !== (int) $wpdb->rows_affected ) {
				return false;
			}
		}

		wp_cache_delete( self::LOCK_OPTION, 'options' );
		$this->lock_expires = $expires;
		return true;
	}

	/**
	 * Moves the lock's expiry forward. Called after every unit, so a long WP-CLI run (which has
	 * no time budget) is never mistaken for a stopped one.
	 *
	 * @return bool False when this runner no longer holds the lock.
	 */
	public function refresh_lock() {
		global $wpdb;

		if ( ! $this->holds_lock() ) {
			return false;
		}
		$expires = $this->now_int() + self::LOCK_TTL;
		if ( $expires <= $this->lock_expires ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock; the row changes only while it still carries this runner's expiry.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, (string) $expires, self::LOCK_OPTION, (string) $this->lock_expires ) );
		if ( 1 !== (int) $wpdb->rows_affected ) {
			$this->lock_expires = 0;
			return false;
		}

		$this->lock_expires = $expires;
		return true;
	}

	/**
	 * Releases the lock, but only while it still carries this runner's expiry.
	 *
	 * @return bool Whether a lock row was deleted.
	 */
	public function release_lock() {
		global $wpdb;

		if ( ! $this->holds_lock() ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock; never deletes a lock another request took over.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_OPTION, (string) $this->lock_expires ) );
		$deleted = 1 === (int) $wpdb->rows_affected;

		wp_cache_delete( self::LOCK_OPTION, 'options' );
		$this->lock_expires = 0;
		return $deleted;
	}

	/**
	 * Whether this runner holds the lock, as far as it knows (refresh_lock() confirms it).
	 *
	 * @return bool
	 */
	public function holds_lock() {
		return $this->lock_expires > 0;
	}

	/**
	 * Deletes the lock whoever holds it. For deactivation only.
	 *
	 * @return void
	 */
	public static function delete_lock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row is written with prepared SQL (see acquire_lock()), so it is removed the same way.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) );
		wp_cache_delete( self::LOCK_OPTION, 'options' );
	}

	/**
	 * Shutdown handler of a tick: when PHP stops while this runner holds the lock (a fatal
	 * error), the lock is released and the next batch scheduled, so the scan does not wait five
	 * minutes for the lock to expire.
	 *
	 * @return void
	 */
	public function on_shutdown() {
		// TODO(Phase 2b): when error_get_last() is fatal and softglaze_pdft_current_doc is set, mark that document failed with reason `fatal` and clear the marker.
		if ( ! $this->holds_lock() ) {
			return;
		}
		$this->release_lock();
		$this->ensure_next_tick();
	}

	/**
	 * Does one unit of the current phase. Writes documents, but not the state.
	 *
	 * @param array<string, mixed> $state Current state.
	 * @return array{phase: string, step: string, cursor: array<string, int>, add: array<string, int>, set: array<string, string>}
	 */
	private function run_unit( array $state ) {
		$change = array(
			'phase'  => $state['phase'],
			'step'   => $state['step'],
			'cursor' => array(),
			'add'    => array(),
			'set'    => array(),
		);

		switch ( $state['phase'] ) {
			case 'discover_media':
				if ( 'missing' !== $state['step'] ) {
					$page                           = $this->discovery->discover_page( $state['cursor']['attachment'] );
					$change['cursor']['attachment'] = $page['cursor'];
					$change['add']['found']         = $page['processed'];
					if ( $page['done'] ) {
						$change['step'] = 'missing';
					}
				} else {
					$page                        = $this->discovery->mark_missing_page( $state['cursor']['missing'] );
					$change['cursor']['missing'] = $page['cursor'];
					$change['add']['missing']    = $page['marked'];
					if ( $page['done'] ) {
						$change['phase'] = 'discover_links';
						$change['step']  = '';
					}
				}
				break;

			case 'discover_links':
				// TODO(Phase 3): one unit of linked-PDF discovery (50 posts per query, then menus and widgets) with the post and menu-item cursors.
				$change['phase'] = 'analyse';
				break;

			case 'analyse':
				// TODO(Phase 2b): analyse up to batch_size queued files per unit; until then every row stays `queued`.
				$change['phase'] = 'finishing';
				break;

			case 'finishing':
				// TODO(Phase 2b): retry the deferred_memory files once before the run ends.
				$change['phase']               = 'idle';
				$change['set']['finished_gmt'] = $this->gmt();
				if ( 'full' === $state['mode'] ) {
					$change['set']['last_full_scan_gmt'] = $change['set']['finished_gmt'];
				}
				break;
		}

		return $change;
	}

	/**
	 * Applies one unit's progress to the freshly read state. The pause flag is never taken from
	 * the runner's copy: it belongs to whoever set it last.
	 *
	 * @param array<string, mixed> $current Freshly read state.
	 * @param string               $run_id  Run the unit belongs to.
	 * @param array<string, mixed> $change  From run_unit().
	 * @param string               $now     Current time, MySQL format, UTC.
	 * @return array<string, mixed>|null Null when the run is no longer current.
	 */
	private static function apply_unit( array $current, $run_id, array $change, $now ) {
		if ( $current['run_id'] !== $run_id || 'idle' === $current['phase'] ) {
			return null;
		}

		$current['phase'] = $change['phase'];
		$current['step']  = $change['step'];
		foreach ( $change['cursor'] as $key => $value ) {
			$current['cursor'][ $key ] = absint( $value );
		}
		foreach ( $change['add'] as $key => $value ) {
			$current['counts'][ $key ] += absint( $value );
		}
		foreach ( $change['set'] as $key => $value ) {
			$current[ $key ] = $value;
		}
		$current['last_tick_gmt'] = $now;
		if ( 'idle' === $current['phase'] ) {
			$current['paused'] = false;
		}

		return $current;
	}

	/**
	 * Writes the state by compare-and-swap: the UPDATE matches only the exact value that was
	 * read, so a concurrent writer makes it change no row and the change is applied again to the
	 * new value. Every write increments `rev`, so a successful write always changes the row.
	 *
	 * @param callable $change Receives the current state; returns the new state, or null for no change.
	 * @return array{0: bool, 1: array<string, mixed>} Whether a write happened, and the state after it.
	 */
	private static function change_state( callable $change ) {
		global $wpdb;

		for ( $attempt = 0; $attempt < self::STATE_WRITE_ATTEMPTS; $attempt++ ) {
			$raw     = self::read_raw_state();
			$current = self::parse_state( $raw );
			$next    = $change( $current );
			if ( ! is_array( $next ) ) {
				return array( false, $current );
			}
			$next['rev'] = $current['rev'] + 1;
			$json        = wp_json_encode( $next );
			if ( ! is_string( $json ) ) {
				return array( false, $current );
			}

			if ( null === $raw ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap scan state: the first write must not overwrite a concurrent one, which add_option() would.
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::STATE_OPTION, $json, 'off' ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap scan state: changes the row only if nobody wrote it since it was read.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $json, self::STATE_OPTION, $raw ) );
			}
			$written = 1 === (int) $wpdb->rows_affected;
			wp_cache_delete( self::STATE_OPTION, 'options' );

			if ( $written ) {
				return array( true, self::parse_state( $json ) );
			}
		}

		return array( false, self::get_state() );
	}

	/**
	 * The stored state exactly as it is in the table.
	 *
	 * @return string|null Null when the row does not exist.
	 */
	private static function read_raw_state() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap scan state needs the stored value, not a cached copy.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::STATE_OPTION ) );

		return is_string( $raw ) ? $raw : null;
	}

	/**
	 * The stored JSON as a complete state: unknown keys dropped, missing keys defaulted, types fixed.
	 *
	 * @param string|null $raw Stored value.
	 * @return array<string, mixed>
	 */
	private static function parse_state( $raw ) {
		$defaults = self::default_state();
		$stored   = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		$state = array_merge( $defaults, array_intersect_key( $stored, $defaults ) );

		$state['rev']          = absint( $state['rev'] );
		$state['run_id']       = is_string( $state['run_id'] ) && preg_match( '/^[A-Za-z0-9]{0,12}$/', $state['run_id'] ) ? $state['run_id'] : '';
		$state['phase']        = in_array( $state['phase'], self::PHASES, true ) ? $state['phase'] : 'idle';
		$state['step']         = in_array( $state['step'], array( '', 'attachments', 'missing' ), true ) ? $state['step'] : '';
		$state['mode']         = 'analyse_only' === $state['mode'] ? 'analyse_only' : 'full';
		$state['paused']       = true === $state['paused'];
		$state['requested_by'] = absint( $state['requested_by'] );
		$state['total']        = absint( $state['total'] );
		$state['cursor']       = self::int_fields( self::empty_cursor(), $state['cursor'] );
		$state['counts']       = self::int_fields( self::empty_counts(), $state['counts'] );
		foreach ( array( 'started_gmt', 'last_tick_gmt', 'finished_gmt', 'last_full_scan_gmt' ) as $key ) {
			$state[ $key ] = is_string( $state[ $key ] ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $state[ $key ] ) ? $state[ $key ] : '';
		}

		return $state;
	}

	/**
	 * Known integer fields of a stored sub-array, defaulted.
	 *
	 * @param array<string, int> $defaults Field defaults.
	 * @param mixed              $stored   Stored value.
	 * @return array<string, int>
	 */
	private static function int_fields( array $defaults, $stored ) {
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( array_keys( $defaults ) as $key ) {
			if ( isset( $stored[ $key ] ) ) {
				$defaults[ $key ] = absint( $stored[ $key ] );
			}
		}
		return $defaults;
	}

	/**
	 * Cursor fields: last attachment ID, last document ID of the missing pass, last post ID and
	 * last menu item ID.
	 *
	 * @return array<string, int>
	 */
	private static function empty_cursor() {
		return array(
			'attachment' => 0,
			'missing'    => 0,
			'post'       => 0,
			'menu_item'  => 0,
		);
	}

	/**
	 * Counters of one run.
	 *
	 * @return array<string, int>
	 */
	private static function empty_counts() {
		return array(
			'found'    => 0,
			'missing'  => 0,
			'analysed' => 0,
			'failed'   => 0,
			'skipped'  => 0,
		);
	}

	/**
	 * Schedules the next batch when a scan is running and none is scheduled yet.
	 *
	 * @return bool Whether a batch is scheduled now.
	 */
	private function ensure_next_tick() {
		$state = self::get_state();
		if ( 'idle' === $state['phase'] || $state['paused'] ) {
			return false;
		}
		if ( false !== wp_next_scheduled( self::BATCH_HOOK ) ) {
			return true;
		}

		return true === wp_schedule_single_event( time() + self::NEXT_TICK_DELAY, self::BATCH_HOOK );
	}

	/**
	 * A result with the state it left.
	 *
	 * @param string               $result Result key.
	 * @param array<string, mixed> $state  State.
	 * @return array{result: string, state: array<string, mixed>}
	 */
	private static function outcome( $result, array $state ) {
		return array(
			'result' => $result,
			'state'  => $state,
		);
	}

	/**
	 * Current time in seconds.
	 *
	 * @return float
	 */
	private function now() {
		return (float) call_user_func( $this->clock );
	}

	/**
	 * Current time in whole seconds.
	 *
	 * @return int
	 */
	private function now_int() {
		return (int) floor( $this->now() );
	}

	/**
	 * Current time as a MySQL datetime in UTC.
	 *
	 * @return string
	 */
	private function gmt() {
		return gmdate( 'Y-m-d H:i:s', $this->now_int() );
	}
}
