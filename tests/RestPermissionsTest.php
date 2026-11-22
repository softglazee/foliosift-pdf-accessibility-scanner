<?php
/**
 * Who may read and change the scan (S1, S2, S3, S12 and S17).
 *
 * The REST route is checked through rest_do_request(); cookie authentication, which is where a
 * missing or wrong X-WP-Nonce is caught, is run through core's rest_cookie_check_errors() the
 * way WP_REST_Server::serve_request() runs it. The admin-post handler is called through
 * Actions::process_scan_request(), the part of handle_scan() before its redirect and exit.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Actions;
use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Queue_Runner;

/**
 * Capability, nonce and method checks on every scan entry point.
 */
class RestPermissionsTest extends WP_UnitTestCase {

	/**
	 * Route under test.
	 */
	const ROUTE = '/softglaze-pdft/v1/scan';

	/**
	 * REQUEST_METHOD before the test, restored afterwards.
	 *
	 * @var string|null
	 */
	private $method_before = null;

	/**
	 * Sets up a REST server that does not send real headers, and a clean scan state.
	 */
	public function set_up() {
		parent::set_up();
		$this->method_before = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_lock' );
	}

	/**
	 * Removes the REST server and the request globals a test set.
	 */
	public function tear_down() {
		global $wp_rest_server, $wp_rest_auth_cookie;
		$wp_rest_server      = null;
		$wp_rest_auth_cookie = null;
		unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'], $_POST['_wpnonce'], $_POST['softglaze_pdft_scan_action'], $_REQUEST['softglaze_pdft_scan_action'] );
		if ( null === $this->method_before ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->method_before;
		}
		unset( $GLOBALS['softglaze_pdft_last_die_status'] );
		parent::tear_down();
	}

	/**
	 * A user with a role.
	 *
	 * @param string $role Role name.
	 * @return int
	 */
	private static function user( $role ) {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Sends a request to the scan route.
	 *
	 * @param string      $method GET or POST.
	 * @param string|null $action The action parameter, or null for none.
	 * @return WP_REST_Response
	 */
	private static function request( $method, $action = null ) {
		$request = new WP_REST_Request( $method, self::ROUTE );
		if ( null !== $action ) {
			$request->set_param( 'action', $action );
		}
		return rest_do_request( $request );
	}

	/**
	 * What a scan request may change: the stored state and the scheduled batches.
	 *
	 * @return array
	 */
	private static function snapshot() {
		return array(
			'state'  => Queue_Runner::get_state(),
			'next'   => wp_next_scheduled( 'softglaze_pdft_run_batch' ),
			'locked' => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, 'softglaze_pdft_lock' ) ),
		);
	}

	/**
	 * Creates a PDF attachment without the upload hook.
	 *
	 * @return int
	 */
	private function make_pdf() {
		remove_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
		$id = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/10/example-budget.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		add_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
		return $id;
	}

	/**
	 * S12: every route in the namespace has a real permission callback.
	 */
	public function test_every_route_has_a_real_permission_callback() {
		$routes = rest_get_server()->get_routes( 'softglaze-pdft/v1' );

		$this->assertArrayHasKey( self::ROUTE, $routes );
		$methods = array();
		foreach ( $routes as $route => $endpoints ) {
			if ( '/softglaze-pdft/v1' === $route ) {
				continue; // The namespace index that core adds.
			}
			foreach ( $endpoints as $endpoint ) {
				$this->assertArrayHasKey( 'permission_callback', $endpoint, $route );
				$this->assertIsCallable( $endpoint['permission_callback'], $route );
				$this->assertNotSame( '__return_true', $endpoint['permission_callback'], $route );
				$methods = array_merge( $methods, array_keys( $endpoint['methods'] ) );
			}
		}
		sort( $methods );
		$this->assertSame( array( 'GET', 'POST' ), $methods );
	}

	/**
	 * S12: anonymous requests get 401 and change nothing.
	 */
	public function test_anonymous_requests_get_401() {
		wp_set_current_user( 0 );
		$before = self::snapshot();

		$this->assertSame( 401, self::request( 'GET' )->get_status() );
		$this->assertSame( 401, self::request( 'POST', 'start' )->get_status() );

		$this->assertSame( $before, self::snapshot() );
	}

	/**
	 * S1: subscriber, contributor, author and editor get 403 on every method and change nothing.
	 */
	public function test_roles_without_the_capability_get_403() {
		foreach ( array( 'subscriber', 'contributor', 'author', 'editor' ) as $role ) {
			wp_set_current_user( self::user( $role ) );
			$before = self::snapshot();

			$this->assertSame( 403, self::request( 'GET' )->get_status(), $role . ' GET' );
			foreach ( array( 'start', 'pause', 'resume', 'tick' ) as $action ) {
				$response = self::request( 'POST', $action );
				$this->assertSame( 403, $response->get_status(), $role . ' ' . $action );
				$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code(), $role . ' ' . $action );
			}

			$this->assertSame( $before, self::snapshot(), $role );
		}
	}

	/**
	 * S1: an administrator gets 200 and can drive a scan.
	 */
	public function test_administrator_gets_200() {
		$this->make_pdf();
		wp_set_current_user( self::user( 'administrator' ) );

		$get = self::request( 'GET' );
		$this->assertSame( 200, $get->get_status() );
		$this->assertSame( 'state', $get->get_data()['result'] );
		$this->assertSame( 'idle', $get->get_data()['scan']['phase'] );

		$start = self::request( 'POST', 'start' );
		$this->assertSame( 200, $start->get_status() );
		$this->assertSame( 'started', $start->get_data()['result'] );
		$this->assertTrue( $start->get_data()['scan']['running'] );

		$tick = self::request( 'POST', 'tick' );
		$this->assertSame( 200, $tick->get_status() );
		$this->assertSame( 'worked', $tick->get_data()['result'] );
		$this->assertSame( 1, $tick->get_data()['scan']['found'] );
		$this->assertSame( 1, $tick->get_data()['totals']['found'] );

		$this->assertSame( 'paused', self::request( 'POST', 'pause' )->get_data()['result'] );
		$this->assertSame( 'resumed', self::request( 'POST', 'resume' )->get_data()['result'] );
	}

	/**
	 * S11 (default): the capability can be widened only through the documented filter.
	 */
	public function test_capability_filter_is_respected() {
		wp_set_current_user( self::user( 'editor' ) );
		$this->assertSame( 403, self::request( 'GET' )->get_status() );

		add_filter(
			'softglaze_pdft_capability',
			static function () {
				return 'edit_pages';
			}
		);
		$this->assertSame( 200, self::request( 'GET' )->get_status() );
	}

	/**
	 * S2: a logged-in administrator using cookie authentication without X-WP-Nonce is treated
	 * as logged out, so the request is rejected and nothing changes.
	 */
	public function test_missing_nonce_is_rejected() {
		wp_set_current_user( self::user( 'administrator' ) );
		$before = self::snapshot();

		$GLOBALS['wp_rest_auth_cookie'] = true;
		$this->assertTrue( rest_cookie_check_errors( null ) );
		$this->assertSame( 0, get_current_user_id() );

		$response = self::request( 'POST', 'start' );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( $before, self::snapshot() );
	}

	/**
	 * S2: a wrong nonce stops the request before it reaches the route; a valid one lets it through.
	 */
	public function test_invalid_nonce_is_rejected_and_a_valid_one_accepted() {
		$admin = self::user( 'administrator' );
		wp_set_current_user( $admin );
		$GLOBALS['wp_rest_auth_cookie'] = true;

		$_SERVER['HTTP_X_WP_NONCE'] = 'not-a-nonce';
		$error                      = rest_cookie_check_errors( null );
		$this->assertWPError( $error );
		$this->assertSame( 'rest_cookie_invalid_nonce', $error->get_error_code() );
		$this->assertSame( 403, $error->get_error_data()['status'] );

		$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
		$this->assertTrue( rest_cookie_check_errors( null ) );
		$this->assertSame( $admin, get_current_user_id() );
		$this->assertSame( 200, self::request( 'GET' )->get_status() );
	}

	/**
	 * The action parameter is required and allow-listed.
	 */
	public function test_action_is_required_and_allow_listed() {
		wp_set_current_user( self::user( 'administrator' ) );
		$before = self::snapshot();

		$this->assertSame( 400, self::request( 'POST' )->get_status() );
		foreach ( array( 'drop', 'START;', 'reset', '' ) as $action ) {
			$this->assertSame( 400, self::request( 'POST', $action )->get_status(), $action );
		}

		$this->assertSame( $before, self::snapshot() );
	}

	/**
	 * S3: GET never changes the scan, whatever it carries.
	 */
	public function test_get_never_changes_the_scan() {
		$this->make_pdf();
		wp_set_current_user( self::user( 'administrator' ) );
		$before = self::snapshot();

		foreach ( array( 'start', 'tick', 'resume' ) as $action ) {
			$response = self::request( 'GET', $action );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'state', $response->get_data()['result'] );
		}

		$this->assertSame( $before, self::snapshot() );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
	}

	/**
	 * Prepares an admin-post request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $choice start, pause or resume.
	 * @param string|null $nonce  Nonce value, or null for none.
	 * @return void
	 */
	private static function admin_post( $method, $choice, $nonce ) {
		$_SERVER['REQUEST_METHOD']                = $method;
		$_POST['softglaze_pdft_scan_action']    = $choice;
		$_REQUEST['softglaze_pdft_scan_action'] = $choice;
		if ( null === $nonce ) {
			unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		} else {
			$_POST['_wpnonce']    = $nonce;
			$_REQUEST['_wpnonce'] = $nonce;
		}
	}

	/**
	 * Runs the admin-post handler and returns the wp_die() status, or the redirect URL.
	 *
	 * @return array{died: int|null, url: string|null}
	 */
	private static function run_admin_post() {
		try {
			return array(
				'died' => null,
				'url'  => Actions::process_scan_request(),
			);
		} catch ( WPDieException $e ) {
			return array(
				'died' => (int) $GLOBALS['softglaze_pdft_last_die_status'],
				'url'  => null,
			);
		}
	}

	/**
	 * Records the HTTP status wp_die() was called with, then lets the test handler throw.
	 */
	private function track_die_status() {
		$GLOBALS['softglaze_pdft_last_die_status'] = null;
		add_filter(
			'wp_die_handler',
			static function ( $handler ) {
				return static function ( $message, $title, $args ) use ( $handler ) {
					if ( is_int( $args ) ) {
						$status = $args;
					} elseif ( is_array( $args ) && isset( $args['response'] ) ) {
						$status = (int) $args['response'];
					} else {
						$status = 500;
					}
					$GLOBALS['softglaze_pdft_last_die_status'] = $status;
					call_user_func( $handler, $message, $title, $args );
				};
			},
			20
		);
	}

	/**
	 * S1, S2, S3 for the admin-post form: POST only, valid nonce, plugin capability.
	 */
	public function test_admin_post_needs_post_nonce_and_capability() {
		$this->track_die_status();
		$admin  = self::user( 'administrator' );
		$editor = self::user( 'editor' );
		$before = self::snapshot();

		wp_set_current_user( $admin );
		self::admin_post( 'GET', 'start', wp_create_nonce( 'softglaze_pdft_scan' ) );
		$this->assertSame( 405, self::run_admin_post()['died'], 'GET is refused.' );

		self::admin_post( 'POST', 'start', null );
		$this->assertSame( 403, self::run_admin_post()['died'], 'A missing nonce is refused.' );

		self::admin_post( 'POST', 'start', 'not-a-nonce' );
		$this->assertSame( 403, self::run_admin_post()['died'], 'A wrong nonce is refused.' );

		wp_set_current_user( $editor );
		self::admin_post( 'POST', 'start', wp_create_nonce( 'softglaze_pdft_scan' ) );
		$this->assertSame( 403, self::run_admin_post()['died'], 'An editor is refused even with a nonce of their own.' );

		wp_set_current_user( $admin );
		self::admin_post( 'POST', 'reset', wp_create_nonce( 'softglaze_pdft_scan' ) );
		$this->assertSame( 400, self::run_admin_post()['died'], 'An unknown choice is refused.' );

		$this->assertSame( $before, self::snapshot(), 'Nothing changed.' );

		self::admin_post( 'POST', 'start', wp_create_nonce( 'softglaze_pdft_scan' ) );
		$done = self::run_admin_post();
		$this->assertNull( $done['died'] );
		$this->assertSame( admin_url( 'upload.php?page=softglaze-pdft&softglaze_pdft_notice=started' ), $done['url'] );
		$this->assertSame( 'discover_media', Queue_Runner::get_state()['phase'] );

		self::admin_post( 'POST', 'pause', wp_create_nonce( 'softglaze_pdft_scan' ) );
		$this->assertStringEndsWith( 'softglaze_pdft_notice=paused', self::run_admin_post()['url'] );
		$this->assertTrue( Queue_Runner::get_state()['paused'] );
	}

	/**
	 * S17: no plugin file reads a whole request superglobal; every read names one key.
	 */
	public function test_no_whole_superglobal_reads() {
		$root  = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner';
		$files = array( $root . '/foliosift-pdf-accessibility-scanner.php', $root . '/uninstall.php' );
		$tree  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $tree as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		$this->assertGreaterThan( 10, count( $files ) );

		$whole = array(
			'/\$_(POST|GET|REQUEST)\s*[),;]/',
			'/foreach\s*\(\s*\$_(POST|GET|REQUEST)\b/',
			'/wp_unslash\(\s*\$_(POST|GET|REQUEST)\s*\)/',
			'/filter_input_array/',
			'/=\s*\$_(POST|GET|REQUEST)\s*;/',
		);
		$hits  = array();
		$reads = 0;
		foreach ( $files as $file ) {
			$lines = file( $file );
			foreach ( $lines as $number => $line ) {
				foreach ( $whole as $pattern ) {
					if ( preg_match( $pattern, $line ) ) {
						$hits[] = basename( $file ) . ':' . ( $number + 1 );
					}
				}
				if ( preg_match_all( '/\$_(POST|GET|REQUEST)\[/', $line, $matches ) ) {
					$reads += count( $matches[0] );
					// A list of IDs is read through array_map( 'absint', ... ); the export's column list as keys, array_map( 'sanitize_key', ... ); a note through sanitize_textarea_field().
					$this->assertMatchesRegularExpression( '/(sanitize_key|sanitize_text_field|sanitize_textarea_field|absint)\(\s*wp_unslash\(\s*\$_(POST|GET|REQUEST)\[|array_map\(\s*\'(absint|sanitize_key)\',\s*\(array\)\s*wp_unslash\(\s*\$_(POST|GET|REQUEST)\[/', $line, basename( $file ) . ':' . ( $number + 1 ) . ' is sanitized on the line that reads it' );
				}
			}
		}
		$this->assertSame( array(), $hits );
		$this->assertGreaterThan( 0, $reads );
	}
}
