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
 * used, the phase is done or staff paused, saving the cursor after every unit. A third mode,
 * `recompute`, runs only the archive and suggest steps of `finishing`: it works the suggestions
 * out again after a settings change without reading any file.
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
	 * Marker of the document being read, for the shutdown handler.
	 */
	const CURRENT_DOC_OPTION = Document_Analysis::MARKER_OPTION;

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
	 * Seconds a lock of WP-Cron or the Overview screen (REST) lives without a refresh.
	 */
	const LOCK_TTL = 300;

	/**
	 * Seconds a WP-CLI lock lives without a refresh. The lock is refreshed between files only, and
	 * WP-CLI has no time budget and may read files of up to 256 MB, so one parse can outlast
	 * LOCK_TTL. A web batch must neither take the scan over then nor end the claim of the file
	 * still being read (it recovers stale claims only once it holds the lock). The cost: a WP-CLI
	 * run stopped by a signal, which no shutdown handler sees, holds the scan for up to an hour.
	 */
	const CLI_LOCK_TTL = 3600;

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
	 * Steps inside a phase: discover_media (attachments, missing), discover_links (posts, parents,
	 * menus, widgets, meta), analyse (files), finishing (usage, then archive and suggest, then the
	 * retry pass at '', then a round over the files queued behind that pass at 'requeued').
	 */
	const STEPS = array( '', 'attachments', 'missing', 'posts', 'parents', 'menus', 'widgets', 'meta', 'files', 'usage', 'archive', 'suggest', 'requeued' );

	/**
	 * Steps of `finishing` that work the suggestions out again without reading any file: archive
	 * (in_archive_area of the usage rows, after the archive prefixes changed) and suggest.
	 */
	const RECOMPUTE_STEPS = array( 'archive', 'suggest' );

	/**
	 * Run modes: a full scan, the analysis of queued files only, or the suggestions only (after the
	 * rule profile, the custom cut-off or the archive prefixes changed; blueprint section 15).
	 */
	const MODES = array( 'full', 'analyse_only', 'recompute' );

	/**
	 * Attempts at one compare-and-swap write before giving up.
	 */
	const STATE_WRITE_ATTEMPTS = 10;

	/**
	 * Error types after which PHP stops; the shutdown handler then records the stop.
	 */
	const FATAL_ERRORS = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/**
	 * Memory held during a batch and freed first by the shutdown handler, so that after
	 * "Allowed memory size exhausted" it still has room for its few queries.
	 */
	const RESERVE_BYTES = 1048576;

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
	 * Seconds the lock this runner holds lives without a refresh.
	 *
	 * @var int
	 */
	private $lock_ttl = self::LOCK_TTL;

	/**
	 * Whether on_shutdown() is registered for this runner.
	 *
	 * @var bool
	 */
	private $shutdown_registered = false;

	/**
	 * Analysis of one document row.
	 *
	 * @var Document_Analysis
	 */
	private $analysis;

	/**
	 * Document repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * When the current tick's time budget ends (seconds on the clock); 0 for no budget.
	 *
	 * @var float
	 */
	private $deadline = 0.0;

	/**
	 * Memory reserved for the shutdown handler while a batch works.
	 *
	 * @var string|null
	 */
	private $reserve = null;

	/**
	 * Document analysed by analyse_single(), so a stop can schedule its retry.
	 *
	 * @var int
	 */
	private $single_document = 0;

	/**
	 * Discovery of linked PDFs and their usage.
	 *
	 * @var Link_Discovery
	 */
	private $links;

	/**
	 * Raises the memory limit at the start of a batch: wp_raise_memory_limit( 'softglaze_pdft' ).
	 * Tests pass a stand-in for a host that forbids raising it, because the WordPress test suite
	 * defines WP_MAX_MEMORY_LIMIT as -1 and the real call then always succeeds.
	 *
	 * @var callable
	 */
	private $raise_memory;

	/**
	 * Works the suggestions out again in the `suggest` step.
	 *
	 * @var Suggestions
	 */
	private $suggestions;

	/**
	 * Files one analyse unit reads in this run (WP-CLI --batch); 0 for the batch_size setting.
	 *
	 * @var int
	 */
	private $batch_size = 0;

	/**
	 * Sets the discovery services, the clock, the analysis, the memory raise and the suggestions.
	 *
	 * @param Media_Discovery|null   $discovery    Discovery to run; a new one when null.
	 * @param callable|null          $clock        Returns the time in seconds; microtime( true ) when null.
	 * @param Document_Analysis|null $analysis     Analysis of one row; a new one on the same clock when null.
	 * @param callable|null          $raise_memory Raises the memory limit; wp_raise_memory_limit( 'softglaze_pdft' ) when null.
	 * @param Link_Discovery|null    $links        Linked-PDF discovery; a new one when null.
	 * @param Suggestions|null       $suggestions  Suggestions; a new one when null.
	 */
	public function __construct( $discovery = null, $clock = null, $analysis = null, $raise_memory = null, $links = null, $suggestions = null ) {
		$this->discovery    = $discovery instanceof Media_Discovery ? $discovery : new Media_Discovery();
		$this->clock        = is_callable( $clock ) ? $clock : static function () {
			return microtime( true );
		};
		$this->analysis     = $analysis instanceof Document_Analysis ? $analysis : new Document_Analysis( null, null, $this->clock );
		$this->repository   = new Repository();
		$this->links        = $links instanceof Link_Discovery ? $links : new Link_Discovery();
		$this->raise_memory = is_callable( $raise_memory ) ? $raise_memory : static function () {
			return wp_raise_memory_limit( 'softglaze_pdft' );
		};
		$this->suggestions  = $suggestions instanceof Suggestions ? $suggestions : new Suggestions();
	}

	/**
	 * Hooks the cron callbacks. They run on every request type, because WP-Cron runs in its own.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_cron_batch' ) );
		add_action( self::ANALYSE_NEW_HOOK, array( __CLASS__, 'analyse_new' ) );
		add_action( self::WEEKLY_HOOK, array( __CLASS__, 'run_weekly' ) );
		add_action( 'admin_init', array( __CLASS__, 'restore_weekly' ) );
	}

	/**
	 * Callback of admin_init: schedules the weekly scan again when the setting is on and its event
	 * is gone. Network deactivation removes the event on every site, and network activation does
	 * no per-site work (Plugin::activate()); a database restored without its cron option loses it
	 * too. Two option reads on an admin request, never on the front end.
	 *
	 * @return void
	 */
	public static function restore_weekly() {
		if ( Settings::get( 'weekly_rescan' ) && false === wp_next_scheduled( self::WEEKLY_HOOK ) ) {
			self::sync_weekly( true );
		}
	}

	/**
	 * Callback of softglaze_pdft_weekly_rescan: a full scan, unless one is in progress or the
	 * setting was switched off since the event was scheduled.
	 *
	 * @return void
	 */
	public static function run_weekly() {
		if ( ! Settings::get( 'weekly_rescan' ) ) {
			wp_unschedule_hook( self::WEEKLY_HOOK );
			return;
		}
		( new self() )->start( 0, 'full' );
	}

	/**
	 * Schedules or clears the weekly full scan to match the weekly_rescan setting.
	 *
	 * @param bool $enabled Whether the weekly scan is on.
	 * @return void
	 */
	public static function sync_weekly( $enabled ) {
		if ( ! $enabled ) {
			wp_unschedule_hook( self::WEEKLY_HOOK );
			return;
		}
		if ( false === wp_next_scheduled( self::WEEKLY_HOOK ) ) {
			wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::WEEKLY_HOOK );
		}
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
		( new self() )->analyse_single( absint( $document_id ) );
	}

	/**
	 * Analyses one document behind the same lock as the scan, so it can never be read twice at
	 * once. While the lock is held elsewhere, the analysis is tried again in a minute.
	 *
	 * @param int $document_id Document ID.
	 * @return string The status stored, 'busy', or '' when nothing was done.
	 */
	public function analyse_single( $document_id ) {
		// An upload on a network-activated site can come before the site's first admin request.
		Installer::maybe_install();
		$document_id = absint( $document_id );
		if ( 0 === $document_id || ! Requirements::analysis_available() ) {
			return '';
		}

		if ( ! $this->acquire_lock() ) {
			self::schedule_single( $document_id );
			return 'busy';
		}

		$this->single_document = $document_id;
		$this->begin_batch();
		$this->analysis->recover_stale_claims();
		$status = $this->analysis->analyse_document( $document_id );

		$this->release_lock();
		$this->single_document = 0;
		$this->reserve         = null;
		Scan_Status::clear_totals();

		return $status;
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
			'queue_total'        => 0,
			'started_gmt'        => '',
			'last_tick_gmt'      => '',
			'finished_gmt'       => '',
			'last_full_scan_gmt' => '',
			'recompute'          => false,
			'rearchive'          => false,
			'suggest_total'      => 0,
			'suggest_done'       => 0,
			'archive_done'       => 0,
			'round_read'         => 0,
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
	 * Starts a scan when none is in progress. A run that only works out suggestions is taken over
	 * (it never blocks a scan): the new run keeps its request and recomputes before it ends.
	 *
	 * @param int    $user_id Who started it.
	 * @param string $mode    'full', or 'analyse_only' to skip discovery.
	 * @return array{result: string, state: array<string, mixed>} result 'started' or 'already_running'.
	 */
	public function start( $user_id = 0, $mode = 'full' ) {
		Installer::maybe_install();

		$mode    = 'analyse_only' === $mode ? 'analyse_only' : 'full';
		$total   = 'full' === $mode ? $this->discovery->count_pdf_attachments() : 0;
		$queued  = 'full' === $mode ? 0 : $this->repository->count_statuses( array( 'queued' ) );
		$now     = $this->gmt();
		$user_id = absint( $user_id );

		list( $started, $state ) = self::change_state(
			static function ( array $current ) use ( $mode, $total, $queued, $now, $user_id ) {
				$takeover = 'idle' !== $current['phase'] && 'recompute' === $current['mode'];
				if ( 'idle' !== $current['phase'] && ! $takeover ) {
					return null;
				}
				$next                       = self::default_state();
				$next['run_id']             = wp_generate_password( 12, false );
				$next['phase']              = 'full' === $mode ? 'discover_media' : 'analyse';
				$next['step']               = 'full' === $mode ? 'attachments' : 'files';
				$next['mode']               = $mode;
				$next['requested_by']       = $user_id;
				$next['total']              = $total;
				$next['queue_total']        = $queued;
				$next['started_gmt']        = $now;
				$next['last_full_scan_gmt'] = $current['last_full_scan_gmt'];
				$next['recompute']          = $current['recompute'] || $takeover;
				$next['rearchive']          = $current['rearchive'] || ( $takeover && 'archive' === $current['step'] );
				return $next;
			}
		);

		if ( $started ) {
			$this->ensure_next_tick();
		}

		return self::outcome( $started ? 'started' : 'already_running', $state );
	}

	/**
	 * Asks for the suggestions of every document to be worked out again in the background, after
	 * the rule profile, the custom cut-off or the archive prefixes changed. No file is read.
	 *
	 * With no run in progress a recompute-only run starts. Otherwise the request is kept in the
	 * state and the run in progress (paused or not) does the work before it ends; the decision is
	 * made on the freshly read state, so a request is never lost.
	 *
	 * @param bool $archive Whether the archive prefixes changed, so in_archive_area is recomputed first.
	 * @return array{result: string, state: array<string, mixed>} result 'started' or 'queued'.
	 */
	public function request_recompute( $archive = false ) {
		Installer::maybe_install();

		$archive = (bool) $archive;
		$user_id = get_current_user_id();
		$fresh   = false;

		list( $changed, $state ) = self::change_state(
			static function ( array $current ) use ( $archive, $user_id, &$fresh ) {
				$fresh = 'idle' === $current['phase'];
				if ( ! $fresh ) {
					$current['recompute'] = true;
					$current['rearchive'] = $current['rearchive'] || $archive;
					return $current;
				}
				$next                 = self::default_state();
				$next['run_id']       = wp_generate_password( 12, false );
				$next['phase']        = 'finishing';
				$next['step']         = $archive ? 'archive' : 'suggest';
				$next['mode']         = 'recompute';
				$next['requested_by'] = absint( $user_id );
				// The Overview keeps describing the last scan; this run only works out suggestions.
				foreach ( array( 'counts', 'total', 'queue_total', 'started_gmt', 'finished_gmt', 'last_full_scan_gmt' ) as $key ) {
					$next[ $key ] = $current[ $key ];
				}
				return $next;
			}
		);

		if ( $changed ) {
			$this->ensure_next_tick();
		}

		return self::outcome( $changed && $fresh ? 'started' : 'queued', $state );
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

		if ( ! $this->acquire_lock( 'cli' === $driver ? self::CLI_LOCK_TTL : self::LOCK_TTL ) ) {
			// The holder may be a web request that ends without seeing that cron consumed this event.
			if ( 'cron' === $driver ) {
				$this->ensure_next_tick();
			}
			return self::outcome( 'busy', $state );
		}

		$this->begin_batch();
		$budget         = $this->time_budget( $driver );
		$deadline       = $budget > 0 ? $this->now() + $budget : 0.0;
		$this->deadline = $deadline;

		// A claim older than ten minutes belongs to a worker that stopped: a working one refreshes the lock after every file, and while a WP-CLI parse runs its hour-long lock keeps this code from running at all.
		$this->analysis->recover_stale_claims();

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
			if ( 'finishing' === $phase && 'idle' === $state['phase'] && 'recompute' !== $state['mode'] ) {
				/**
				 * Fires once when a scan run reaches its end (not after a run that only worked out suggestions).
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
		$this->reserve = null;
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
	 * Sets the files one analyse unit reads for this runner only, without changing the setting.
	 *
	 * @param int $files 1 to 100; 0 goes back to the batch_size setting.
	 * @return void
	 */
	public function set_batch_size( $files ) {
		$files            = absint( $files );
		$this->batch_size = $files > 0 ? min( 100, $files ) : 0;
	}

	/**
	 * Files one analyse unit reads: the run's own size, else the batch_size setting.
	 *
	 * @return int
	 */
	private function batch_size() {
		return $this->batch_size > 0 ? $this->batch_size : max( 1, (int) Settings::get( 'batch_size' ) );
	}

	/**
	 * Takes the lock: a prepared INSERT IGNORE, or the takeover of an expired lock by a
	 * conditional UPDATE. Either one must change exactly one row.
	 *
	 * @param int $ttl Seconds the lock lives without a refresh: LOCK_TTL, or CLI_LOCK_TTL for WP-CLI.
	 * @return bool Whether this runner now holds the lock.
	 */
	public function acquire_lock( $ttl = self::LOCK_TTL ) {
		global $wpdb;

		$ttl     = max( 1, (int) $ttl );
		$now     = $this->now_int();
		$expires = $now + $ttl;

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
		$this->lock_ttl     = $ttl;
		return true;
	}

	/**
	 * Moves the lock's expiry forward by the time it was taken for. Called after every unit and
	 * every file, so a long WP-CLI run (which has no time budget) is never mistaken for a stopped
	 * one.
	 *
	 * @return bool False when this runner no longer holds the lock.
	 */
	public function refresh_lock() {
		global $wpdb;

		if ( ! $this->holds_lock() ) {
			return false;
		}
		$expires = $this->now_int() + $this->lock_ttl;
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
	 * Shutdown handler of a batch, registered once per runner at the batch's start. When PHP
	 * stops while this runner holds the lock: after a fatal error (memory exhaustion and timeouts
	 * included) the document being parsed is recorded as stopped (blueprint section 5.5), then the
	 * lock is released and the next batch scheduled, so the scan does not wait for the lock to
	 * expire.
	 *
	 * @param array|null $error The last error; error_get_last() when null (as PHP calls it).
	 * @return void
	 */
	public function on_shutdown( $error = null ) {
		// Freed first: after "Allowed memory size exhausted" this is the only free memory under the limit.
		$this->reserve = null;
		if ( ! $this->holds_lock() ) {
			return;
		}

		$error = null === $error ? error_get_last() : $error;
		if ( is_array( $error ) && isset( $error['type'] ) && in_array( (int) $error['type'], self::FATAL_ERRORS, true ) ) {
			$status = Document_Analysis::record_stop( 'fatal' );
			if ( 'queued' === $status && $this->single_document > 0 ) {
				self::schedule_single( $this->single_document );
			}
			Scan_Status::clear_totals();
		}

		$this->release_lock();
		$this->ensure_next_tick();
	}

	/**
	 * Prepares a batch: the shutdown handler (once per runner), the memory limit raised in the
	 * plugin's own context (the limit in force afterwards is what the headroom check reads), and
	 * the memory reserve.
	 *
	 * @return void
	 */
	private function begin_batch() {
		if ( ! $this->shutdown_registered ) {
			register_shutdown_function( array( $this, 'on_shutdown' ) );
			$this->shutdown_registered = true;
		}
		// The return value is not used: the headroom check reads the limit in force (Pdf_Analyser::memory_available(), with its ceiling while the limit is -1).
		call_user_func( $this->raise_memory );
		$this->reserve = str_repeat( ' ', self::RESERVE_BYTES );
	}

	/**
	 * Schedules softglaze_pdft_analyse_new for one document a minute from now, unless it is
	 * already scheduled.
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	private static function schedule_single( $document_id ) {
		$args = array( (int) $document_id );
		if ( false === wp_next_scheduled( self::ANALYSE_NEW_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 60, self::ANALYSE_NEW_HOOK, $args );
		}
	}

	/**
	 * Analyses up to $limit rows in the given statuses after a cursor, checking the time budget
	 * between files (at least one file per unit, so a scan always moves) and refreshing the lock
	 * after each file, because one file can take long.
	 *
	 * @param int      $after_id Cursor: the last document ID handled.
	 * @param int      $limit    Most files in this unit.
	 * @param string[] $statuses Statuses to read.
	 * @return array{cursor: int, add: array<string, int>, done: bool}
	 */
	private function analyse_rows( $after_id, $limit, array $statuses ) {
		$rows    = $this->repository->rows_after( $after_id, $limit, $statuses );
		$cursor  = absint( $after_id );
		$add     = array(
			'analysed' => 0,
			'failed'   => 0,
			'skipped'  => 0,
		);
		$stopped = false;
		$done    = 0;

		foreach ( $rows as $row ) {
			if ( $done > 0 && $this->deadline > 0 && $this->now() >= $this->deadline ) {
				$stopped = true;
				break;
			}
			$status = $this->analysis->analyse_row( $row );
			$cursor = (int) $row['id'];
			++$done;
			if ( '' !== $status ) {
				++$add[ self::count_key( $status ) ];
			}
			if ( ! $this->refresh_lock() ) {
				$stopped = true;
				break;
			}
		}

		return array(
			'cursor' => $cursor,
			'add'    => $add,
			'done'   => ! $stopped && count( $rows ) < $limit,
		);
	}

	/**
	 * Prepares the analyse phase: a full scan first requeues the rows read with an older signal
	 * set (blueprint section 5.7). Returns how many rows wait, for the progress bar.
	 *
	 * @param string $mode 'full' or 'analyse_only'.
	 * @return int
	 */
	private function begin_analysis( $mode ) {
		if ( 'full' === $mode ) {
			$this->repository->requeue_old_signals( SOFTGLAZE_PDFT_SIGNALS_VERSION );
		}
		return $this->repository->count_statuses( array( 'queued' ) );
	}

	/**
	 * Which run counter a stored status adds to.
	 *
	 * @param string $status Scan status.
	 * @return string
	 */
	private static function count_key( $status ) {
		if ( 'analysed' === $status ) {
			return 'analysed';
		}
		return in_array( $status, array( 'corrupt', 'encrypted', 'failed', 'not_pdf' ), true ) ? 'failed' : 'skipped';
	}

	/**
	 * Files the run has read so far, this unit included: analysed, failed and skipped.
	 *
	 * @param array<string, int> $counts The run's counters before this unit.
	 * @param array<string, int> $add    This unit's counters.
	 * @return int
	 */
	private static function files_read( array $counts, array $add ) {
		$read = 0;
		foreach ( array( 'analysed', 'failed', 'skipped' ) as $key ) {
			$read += absint( $counts[ $key ] ) + ( isset( $add[ $key ] ) ? absint( $add[ $key ] ) : 0 );
		}
		return $read;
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
				// Passes in order (section 7.1): content, attachment parents, menus, widgets, custom fields.
				$now = $this->gmt();
				switch ( $state['step'] ) {
					case 'parents':
						$page                       = $this->links->parents_page( $state['cursor']['parent'], $now );
						$change['cursor']['parent'] = $page['cursor'];
						$next                       = 'menus';
						break;
					case 'menus':
						$page                          = $this->links->menus_page( $state['cursor']['menu_item'], $now );
						$change['cursor']['menu_item'] = $page['cursor'];
						$next                          = 'widgets';
						break;
					case 'widgets':
						$page = $this->links->widgets_page( $now );
						$next = 'meta';
						break;
					case 'meta':
						$page                     = $this->links->meta_page( $state['cursor']['meta'], $now );
						$change['cursor']['meta'] = $page['cursor'];
						$next                     = '';
						break;
					default:
						$page                     = $this->links->posts_page( $state['cursor']['post'], $now );
						$change['cursor']['post'] = $page['cursor'];
						$change['step']           = 'posts';
						$next                     = 'parents';
				}
				$change['add']['items'] = $page['items'];
				$change['add']['links'] = $page['links'];
				if ( ! $page['done'] ) {
					break;
				}
				if ( '' !== $next ) {
					$change['step'] = $next;
					break;
				}
				$change['phase']              = 'analyse';
				$change['step']               = 'files';
				$change['set']['queue_total'] = $this->begin_analysis( $state['mode'] );
				break;

			case 'analyse':
				// Without zlib, iconv or the parser files the rows stay queued and the screen says why (section 5.6).
				if ( ! Requirements::analysis_available() ) {
					$change['phase'] = 'finishing';
					$change['step']  = self::finishing_step( $state['mode'] );
					break;
				}
				if ( 'files' !== $state['step'] ) {
					// A state saved before the step existed.
					$change['step']               = 'files';
					$change['set']['queue_total'] = $this->begin_analysis( $state['mode'] );
				}
				$work                         = $this->analyse_rows( $state['cursor']['document'], $this->batch_size(), array( 'queued' ) );
				$change['cursor']['document'] = $work['cursor'];
				$change['add']                = $work['add'];
				if ( $work['done'] ) {
					$change['phase'] = 'finishing';
					$change['step']  = self::finishing_step( $state['mode'] );
				}
				break;

			case 'finishing':
				// A full scan saw every place that links a PDF; rows it did not see in this run are gone from the site.
				if ( 'usage' === $state['step'] ) {
					$page                   = '' === $state['started_gmt'] ? array(
						'removed' => 0,
						'done'    => true,
					) : $this->links->remove_stale( $state['started_gmt'] );
					$change['add']['stale'] = $page['removed'];
					if ( $page['done'] ) {
						// Every full scan works the suggestions out, so rows found before they were stored get theirs.
						$change['step'] = 'suggest';
					}
					break;
				}
				// The archive area changed: the links of every post are placed in or out of it again, and the use counts follow.
				if ( 'archive' === $state['step'] ) {
					$page                          = $this->links->archive_page( $state['cursor']['archive'] );
					$change['cursor']['archive']   = $page['cursor'];
					$change['set']['archive_done'] = $state['archive_done'] + $page['items'];
					if ( $page['done'] ) {
						$change['step']              = 'suggest';
						$change['cursor']['suggest'] = 0;
					}
					break;
				}
				// No file is read here: the suggestions come from the stored facts, answers and usage.
				if ( 'suggest' === $state['step'] ) {
					$first = 0 === $state['cursor']['suggest'];
					if ( $first ) {
						$change['set']['suggest_total'] = Suggestions::count_documents();
					}
					$page                          = $this->suggestions->recompute_page( $state['cursor']['suggest'] );
					$change['cursor']['suggest']   = $page['cursor'];
					$change['set']['suggest_done'] = ( $first ? 0 : $state['suggest_done'] ) + $page['processed'];
					if ( $page['done'] ) {
						if ( 'recompute' === $state['mode'] ) {
							$change['phase'] = 'idle';
						} else {
							$change['step'] = '';
						}
					}
					break;
				}
				// One more pass before the run ends: files deferred for memory get their retry, and files queued behind the cursor (requeued after a stop, or uploaded during the run) are read.
				if ( 'recompute' !== $state['mode'] && Requirements::analysis_available() ) {
					$statuses                     = 'requeued' === $state['step'] ? array( 'queued' ) : array( 'queued', 'deferred_memory' );
					$work                         = $this->analyse_rows( $state['cursor']['deferred'], $this->batch_size(), $statuses );
					$change['cursor']['deferred'] = $work['cursor'];
					$change['add']                = $work['add'];
					if ( ! $work['done'] ) {
						break;
					}
					// Files queued behind the cursor while the pass ran (Re-analyse, a content save, a replaced file) are read before the run ends, as the Documents screen promises: a round over the queued files follows, and another only after a round that read a file, so a row no read moves out of `queued` cannot keep the run going.
					$read = self::files_read( $state['counts'], $work['add'] );
					if ( ( 'requeued' !== $state['step'] || $read > $state['round_read'] ) && $this->repository->count_statuses( array( 'queued' ) ) > 0 ) {
						$change['step']               = 'requeued';
						$change['cursor']['deferred'] = 0;
						$change['set']['round_read']  = $read;
						break;
					}
				}
				$change['phase'] = 'idle';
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

		$was_recomputing  = 'finishing' === $current['phase'] && in_array( $current['step'], self::RECOMPUTE_STEPS, true );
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

		// The request flags are read here, on the freshly read state, so one set during this unit is never lost.
		$entering = false;
		if ( 'idle' === $current['phase'] && $current['recompute'] ) {
			$current['phase'] = 'finishing';
			$current['step']  = $current['rearchive'] ? 'archive' : 'suggest';
			$entering         = true;
		} elseif ( 'finishing' === $current['phase'] && in_array( $current['step'], self::RECOMPUTE_STEPS, true ) && ! $was_recomputing ) {
			$entering = true;
			if ( $current['rearchive'] ) {
				$current['step'] = 'archive';
			}
		}
		if ( $entering ) {
			$current['recompute']         = false;
			$current['rearchive']         = false;
			$current['cursor']['archive'] = 0;
			$current['cursor']['suggest'] = 0;
			$current['archive_done']      = 0;
		}

		if ( 'idle' === $current['phase'] ) {
			$current['paused'] = false;
			// A recompute-only run keeps the time of the last scan, which the Overview describes.
			if ( 'recompute' !== $current['mode'] ) {
				$current['finished_gmt'] = $now;
			}
			if ( 'full' === $current['mode'] ) {
				$current['last_full_scan_gmt'] = $now;
			}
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

		$state['rev']           = absint( $state['rev'] );
		$state['run_id']        = is_string( $state['run_id'] ) && preg_match( '/^[A-Za-z0-9]{0,12}$/', $state['run_id'] ) ? $state['run_id'] : '';
		$state['phase']         = in_array( $state['phase'], self::PHASES, true ) ? $state['phase'] : 'idle';
		$state['step']          = in_array( $state['step'], self::STEPS, true ) ? $state['step'] : '';
		$state['mode']          = in_array( $state['mode'], self::MODES, true ) ? $state['mode'] : 'full';
		$state['paused']        = true === $state['paused'];
		$state['recompute']     = true === $state['recompute'];
		$state['rearchive']     = true === $state['rearchive'];
		$state['requested_by']  = absint( $state['requested_by'] );
		$state['total']         = absint( $state['total'] );
		$state['queue_total']   = absint( $state['queue_total'] );
		$state['suggest_total'] = absint( $state['suggest_total'] );
		$state['suggest_done']  = absint( $state['suggest_done'] );
		$state['archive_done']  = absint( $state['archive_done'] );
		$state['round_read']    = absint( $state['round_read'] );
		$state['cursor']        = self::int_fields( self::empty_cursor(), $state['cursor'] );
		$state['counts']        = self::int_fields( self::empty_counts(), $state['counts'] );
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
	 * Cursor fields: last attachment ID, last document ID of the missing pass, last post ID, last
	 * attachment ID of the parent pass, last menu item ID, last meta_id, last document ID
	 * analysed, last document ID of the finishing pass, last post ID of the archive step and last
	 * document ID of the suggest step.
	 *
	 * @return array<string, int>
	 */
	private static function empty_cursor() {
		return array(
			'attachment' => 0,
			'missing'    => 0,
			'post'       => 0,
			'parent'     => 0,
			'menu_item'  => 0,
			'meta'       => 0,
			'document'   => 0,
			'deferred'   => 0,
			'archive'    => 0,
			'suggest'    => 0,
		);
	}

	/**
	 * Counters of one run: PDF attachments found and marked missing; files analysed, failed and
	 * skipped; places searched for links, links to PDFs recorded, and stale usage rows removed.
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
			'items'    => 0,
			'links'    => 0,
			'stale'    => 0,
		);
	}

	/**
	 * The first step of `finishing`: a full scan removes the usage rows it did not see.
	 *
	 * @param string $mode 'full' or 'analyse_only'.
	 * @return string
	 */
	private static function finishing_step( $mode ) {
		return 'full' === $mode ? 'usage' : '';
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
