<?php
/**
 * The security cases (S1-S18) that no other suite covers in full.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Actions;
use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Comment_Scan;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Log_Repository;
use SoftGlaze\PdfTriage\Network\Network_Screen;
use SoftGlaze\PdfTriage\Pdf_Analyser;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Usage_Repository;

/**
 * S1-S5, S8, S10-S12, S14 and S15.
 */
class SecurityTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Request globals before the test.
	 *
	 * @var array
	 */
	private $globals_before = array();

	/**
	 * Clean state.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'     => $_GET,
			'post'    => $_POST,
			'request' => $_REQUEST,
			'server'  => $_SERVER,
		);
		delete_option( Settings::OPTION );
		delete_option( Queue_Runner::STATE_OPTION );
		Queue_Runner::delete_lock();
		_set_cron_array( array() );
	}

	/**
	 * Removes the copied fixtures and restores the request.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		$_GET           = $this->globals_before['get'];
		$_POST          = $this->globals_before['post'];
		$_REQUEST       = $this->globals_before['request'];
		$_SERVER        = $this->globals_before['server'];
		unset( $GLOBALS['softglaze_pdft_last_die_status'] );
		$this->remove_fixture_files();
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::STATE_OPTION );
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * Records the HTTP status wp_die() was called with, then lets the test handler throw.
	 *
	 * @return void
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
	 * Sets up a request.
	 *
	 * @param string $method HTTP method.
	 * @param array  $fields Fields (POST, or GET for a GET request).
	 * @return void
	 */
	private static function request( $method, array $fields ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		if ( 'GET' === $method ) {
			$_GET  = $fields;
			$_POST = array();
		} else {
			$_POST = $fields;
			$_GET  = array();
		}
		$_REQUEST = array_merge( $_GET, $_POST );
	}

	/**
	 * Runs a handler: the wp_die() status, or what it returned.
	 *
	 * @param callable $handler Handler.
	 * @return array{died: int|null, value: mixed}
	 */
	private static function attempt( $handler ) {
		$GLOBALS['softglaze_pdft_last_die_status'] = null;
		try {
			return array(
				'died'  => null,
				'value' => call_user_func( $handler ),
			);
		} catch ( WPDieException $e ) {
			return array(
				'died'  => isset( $GLOBALS['softglaze_pdft_last_die_status'] ) ? (int) $GLOBALS['softglaze_pdft_last_die_status'] : -1,
				'value' => null,
			);
		}
	}

	/**
	 * Every document row, the log size, the scan state, the settings and the cron events.
	 *
	 * @return array
	 */
	private static function snapshot() {
		global $wpdb;
		return array(
			'documents' => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', ( new Repository() )->table_name() ), ARRAY_A ),
			'log'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new Log_Repository() )->table_name() ) ),
			'state'     => get_option( Queue_Runner::STATE_OPTION ),
			'settings'  => get_option( Settings::OPTION ),
			'cron'      => _get_cron_array(),
		);
	}

	/**
	 * One analysed media document.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private static function document( $title = 'Board agenda' ) {
		return (int) ( new Repository() )->upsert(
			array(
				'url_hash'      => sha1( 'security-test:' . $title ),
				'url'           => 'http://example.org/wp-content/uploads/2019/03/' . sanitize_title( $title ) . '.pdf',
				'source'        => 'media',
				'scan_status'   => 'analysed',
				'file_rel_path' => '2019/03/' . sanitize_title( $title ) . '.pdf',
				'title'         => $title,
			)
		);
	}

	/**
	 * The state-changing and read-only endpoints of a site: method, handler, fields, nonce action.
	 *
	 * @param int $id Document ID.
	 * @return array<string, array{0: string, 1: callable, 2: array, 3: string}>
	 */
	private static function site_endpoints( $id ) {
		$ids = array( (string) $id );
		return array(
			'scan'              => array( 'POST', array( Actions::class, 'process_scan_request' ), array( Actions::SCAN_FIELD => 'start' ), Actions::SCAN_NONCE ),
			'bulk reanalyse'    => array( 'POST', array( Actions::class, 'process_bulk_request' ), array( 'softglaze_pdft_bulk_action' => 'reanalyse', 'softglaze_pdft_ids' => $ids ), Actions::BULK_NONCE ),
			'bulk set_status'   => array( 'POST', array( Actions::class, 'process_bulk_confirm_request' ), array( 'softglaze_pdft_bulk_kind' => 'set_status', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_status' => 'checked' ), Actions::bulk_confirm_nonce( 'set_status' ) ),
			'bulk set_decision' => array( 'POST', array( Actions::class, 'process_bulk_confirm_request' ), array( 'softglaze_pdft_bulk_kind' => 'set_decision', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_decision' => 'fix', 'softglaze_pdft_confirm' => 'yes' ), Actions::bulk_confirm_nonce( 'set_decision' ) ),
			'decision'          => array( 'POST', array( Actions::class, 'process_decision_request' ), array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_decision' => 'fix' ), Actions::document_nonce( 'decision', $id ) ),
			'answers'           => array( 'POST', array( Actions::class, 'process_answers_request' ), array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_q2' => 'yes' ), Actions::document_nonce( 'answers', $id ) ),
			'note'              => array( 'POST', array( Actions::class, 'process_note_request' ), array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_note' => 'A note.' ), Actions::document_nonce( 'note', $id ) ),
			'export'            => array( 'GET', array( Csv_Exporter::class, 'process_request' ), array(), Csv_Exporter::NONCE ),
		);
	}

	/**
	 * S1, S2, S3: subscriber, contributor, author and editor are refused on every admin-post
	 * handler and REST route even with a valid nonce of their own; a missing, wrong or foreign
	 * nonce is refused for the administrator too; state changes refuse GET; nothing changes on any
	 * refusal. The administrator succeeds. The Settings form (options.php) asks for the plugin
	 * capability.
	 */
	public function test_s1_s2_s3_roles_nonces_and_methods_on_every_endpoint() {
		$this->track_die_status();
		$id     = self::document();
		$users  = array();
		$option = 'option_page_capability_' . Settings::GROUP;
		foreach ( array( 'subscriber', 'contributor', 'author', 'editor', 'administrator' ) as $role ) {
			$users[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}
		$before = self::snapshot();

		foreach ( array( 'subscriber', 'contributor', 'author', 'editor' ) as $role ) {
			wp_set_current_user( $users[ $role ] );
			foreach ( self::site_endpoints( $id ) as $label => $endpoint ) {
				self::request( $endpoint[0], $endpoint[2] + array( '_wpnonce' => wp_create_nonce( $endpoint[3] ) ) );
				$this->assertSame( 403, self::attempt( $endpoint[1] )['died'], $role . ' on ' . $label );
			}
			foreach ( array( 'GET', 'POST' ) as $method ) {
				$request = new WP_REST_Request( $method, '/softglaze-pdft/v1/scan' );
				if ( 'POST' === $method ) {
					$request->set_param( 'action', 'start' );
				}
				$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status(), $role . ' on REST ' . $method );
			}
			$this->assertFalse( current_user_can( apply_filters( $option, 'manage_options' ) ), $role . ' cannot save the settings' );
			$this->assertSame( $before, self::snapshot(), $role . ': nothing changed' );
		}

		wp_set_current_user( $users['administrator'] );
		foreach ( self::site_endpoints( $id ) as $label => $endpoint ) {
			self::request( $endpoint[0], $endpoint[2] );
			$this->assertSame( 403, self::attempt( $endpoint[1] )['died'], 'no nonce on ' . $label );
			self::request( $endpoint[0], $endpoint[2] + array( '_wpnonce' => 'not-a-nonce' ) );
			$this->assertSame( 403, self::attempt( $endpoint[1] )['died'], 'wrong nonce on ' . $label );
			self::request( $endpoint[0], $endpoint[2] + array( '_wpnonce' => wp_create_nonce( 'softglaze_pdft_something_else' ) ) );
			$this->assertSame( 403, self::attempt( $endpoint[1] )['died'], 'another action\'s nonce on ' . $label );
			if ( 'POST' === $endpoint[0] ) {
				self::request( 'GET', $endpoint[2] + array( '_wpnonce' => wp_create_nonce( $endpoint[3] ) ) );
				$this->assertSame( 405, self::attempt( $endpoint[1] )['died'], 'GET on ' . $label );
			}
		}
		$this->assertSame( $before, self::snapshot(), 'administrator without a valid nonce or with GET: nothing changed' );

		$this->assertSame( Plugin::capability(), apply_filters( $option, 'manage_options' ) );
		$this->assertTrue( current_user_can( apply_filters( $option, 'manage_options' ) ) );
		foreach ( self::site_endpoints( $id ) as $label => $endpoint ) {
			self::request( $endpoint[0], $endpoint[2] + array( '_wpnonce' => wp_create_nonce( $endpoint[3] ) ) );
			$outcome = self::attempt( $endpoint[1] );
			$this->assertNull( $outcome['died'], 'administrator on ' . $label );
			$this->assertNotEmpty( $outcome['value'], $label );
		}
		$this->assertNotSame( $before, self::snapshot(), 'the administrator\'s requests changed the state' );
		$this->assertSame( 'fix', ( new Repository() )->get( $id )['triage'] );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/softglaze-pdft/v1/scan' ) )->get_status() );
		// The admin-post handlers are added in wp-admin only (admin-post.php is wp-admin); tests run as a front-end request.
		Actions::register_hooks();
		foreach ( array( Actions::SCAN_ACTION, Actions::BULK_ACTION, Actions::BULK_CONFIRM_ACTION, Actions::DECISION_ACTION, Actions::ANSWERS_ACTION, Actions::NOTE_ACTION, Csv_Exporter::ACTION ) as $action ) {
			$this->assertNotFalse( has_action( 'admin_post_' . $action ), $action );
			$this->assertFalse( has_action( 'admin_post_nopriv_' . $action ), $action . ' has no logged-out handler' );
		}
	}

	/**
	 * S4: hostile list values (orderby, order, filters outside their allow-lists, a search with
	 * LIKE wildcards and quotes) fall back to the defaults or stay bound values: no SQL error, the
	 * table intact, and the search matches its text literally.
	 */
	public function test_s4_hostile_list_values() {
		global $wpdb;
		$plain  = self::document();
		$quoted = self::document( 'Budget 100%_\'"\\ final' );
		$table  = ( new Repository() )->table_name();
		$count  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$_GET   = array(
			'orderby'     => 'id;DROP TABLE ' . $table,
			'order'       => 'DESC,(SELECT 1)',
			'signal'      => "untagged' OR 1=1 -- ",
			'source'      => 'media UNION SELECT user_pass FROM wp_users',
			'scan_status' => 'analysed) OR (1=1',
			'used'        => '1;--',
			'suggestion'  => '%',
			'decision'    => "fix'",
			'workflow'    => '<script>',
			'assignee'    => '1 OR 1=1',
			'posted_from' => "2019-01-01' OR '1'='1",
			'posted_to'   => '9999-99-99',
			'paged'       => '-5',
		);

		$wpdb->last_error = '';
		$view             = Document_Query::from_request();
		$ids              = ( new Document_Query( $view ) )->ids();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( array(), array_diff( $ids, array( $plain, $quoted ) ) );
		$this->assertSame( $count, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ), 'the table is intact' );
		// Each value is sanitized at the read and kept only when it is on its allow-list.
		$defaults = Document_Query::sanitize( array() );
		foreach ( array( 'orderby', 'order', 'signal', 'source', 'scan_status', 'used', 'suggestion', 'workflow' ) as $key ) {
			$this->assertSame( $defaults[ $key ], $view[ $key ], $key . ' falls back to its default' );
		}
		$this->assertDoesNotMatchRegularExpression( '/[\'"; ()<>]/', implode( '|', array_map( 'strval', $view ) ), 'no quote, semicolon, space, bracket or markup survives' );

		$_GET = array( 's' => '100%_\'"\\' );
		$ids  = ( new Document_Query( Document_Query::from_request() ) )->ids();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( array( $quoted ), $ids, 'the search is literal' );
		$_GET = array( 's' => '%' );
		$this->assertSame( array( $quoted ), ( new Document_Query( Document_Query::from_request() ) )->ids(), '% is not a wildcard' );
	}

	/**
	 * S5 (settings): an archive prefix with a scheme and a host name with markup are refused by
	 * the sanitizers; nothing of them is stored.
	 */
	public function test_s5_settings_refuse_hostile_values() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			Settings::OPTION,
			array(
				'archive_prefixes' => "javascript:alert(1)\n/archive/\n//evil.example/x",
				'also_local_hosts' => "\"><script>alert(1)</script>\nold.example.org",
			)
		);
		$this->assertSame( array( '/archive/' ), Settings::get( 'archive_prefixes' ) );
		$this->assertSame( array( 'old.example.org' ), Settings::get( 'also_local_hosts' ) );
		$stored = (string) wp_json_encode( get_option( Settings::OPTION ) );
		$this->assertStringNotContainsString( 'script', $stored );
		$this->assertStringNotContainsString( 'evil.example', $stored );
	}

	/**
	 * S10: tampered referer and redirect fields on the scan handler keep the redirect on our own
	 * admin screen (the detail, bulk and note handlers: WorkflowTest; the network handler:
	 * NetworkReportTest).
	 */
	public function test_s10_scan_handler_redirect_stays_on_our_screen() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::request(
			'POST',
			array(
				Actions::SCAN_FIELD => 'start',
				'_wpnonce'          => wp_create_nonce( Actions::SCAN_NONCE ),
				'_wp_http_referer'  => 'https://evil.example/steal',
				'redirect_to'       => '//evil.example/steal',
			)
		);
		$url = Actions::process_scan_request();
		$this->assertStringStartsWith( admin_url( 'upload.php?page=softglaze-pdft' ), $url );
		$this->assertStringNotContainsString( 'evil.example', $url );
		$this->assertSame( $url, wp_validate_redirect( $url, 'refused' ) );
	}

	/**
	 * S11: the capability can be widened only through code; the default stays manage_options.
	 */
	public function test_s11_capability_widening_needs_code() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'manage_options', Plugin::capability() );
		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/softglaze-pdft/v1/scan' ) )->get_status() );

		$widen = static function () {
			return 'edit_pages';
		};
		add_filter( 'softglaze_pdft_capability', $widen );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/softglaze-pdft/v1/scan' ) )->get_status() );
		remove_filter( 'softglaze_pdft_capability', $widen );

		add_filter( 'softglaze_pdft_capability', '__return_empty_string' );
		$this->assertSame( 'manage_options', Plugin::capability(), 'an empty value falls back to the default' );
		remove_filter( 'softglaze_pdft_capability', '__return_empty_string' );
		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/softglaze-pdft/v1/scan' ) )->get_status() );
	}

	/**
	 * With the capability widened to upload_files, an Author sees the title
	 * of a published post that links the file, but not the titles of another user's draft and
	 * private post, nor a link to them; those rows say only that the title is not shown.
	 */
	public function test_n4_titles_of_posts_the_viewer_cannot_read_are_not_shown() {
		$widen = static function () {
			return 'upload_files';
		};
		add_filter( 'softglaze_pdft_capability', $widen );
		$owner  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id     = ( new Repository() )->upsert(
			array(
				'url_hash'      => sha1( 'security:n4' ),
				'url'           => 'http://example.org/wp-content/uploads/2026/11/notice.pdf',
				'source'        => 'media',
				'scan_status'   => 'analysed',
				'file_rel_path' => '2026/11/notice.pdf',
				'usage_active'  => 1,
				'usage_total'   => 3,
			)
		);
		$titles = array(
			'publish' => 'Example Public Notice',
			'draft'   => 'Example Unannounced Closure',
			'private' => 'Example Internal Budget Memo',
		);
		$posts  = array();
		foreach ( $titles as $status => $title ) {
			$post             = self::factory()->post->create(
				array(
					'post_status' => $status,
					'post_title'  => $title,
					'post_author' => $owner,
				)
			);
			$posts[ $status ] = $post;
			( new Usage_Repository() )->upsert(
				$id,
				'post',
				$post,
				'content',
				array(
					'post_type'       => 'post',
					'post_status'     => $status,
					'in_archive_area' => 0,
				),
				current_time( 'mysql', true )
			);
		}
		$render = static function () use ( $id ) {
			$_GET = array(
				'page' => 'softglaze-pdft',
				'view' => 'document',
				'id'   => (string) $id,
			);
			set_current_screen( 'media_page_softglaze-pdft' );
			$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
			ob_start();
			( new Document_Screen() )->render( $id );
			$html = (string) ob_get_clean();
			unset( $GLOBALS['title'] );
			set_current_screen( 'front' );
			return $html;
		};

		wp_set_current_user( $author );
		$html = $render();
		$this->assertStringContainsString( 'Example Public Notice', $html );
		$this->assertStringNotContainsString( 'Example Unannounced Closure', $html );
		$this->assertStringNotContainsString( 'Example Internal Budget Memo', $html );
		$this->assertSame( 2, substr_count( $html, esc_html( '(title not shown: you cannot view this item)' ) ) );
		$this->assertStringNotContainsString( esc_url( get_permalink( $posts['private'] ) ), $html, 'No link to the private post.' );
		$this->assertStringContainsString( esc_url( get_permalink( $posts['publish'] ) ), $html );

		wp_set_current_user( $admin );
		$html = $render();
		foreach ( $titles as $title ) {
			$this->assertStringContainsString( $title, $html );
		}
		remove_filter( 'softglaze_pdft_capability', $widen );
	}

	/**
	 * S12: every route of the plugin's namespace has a real permission callback; anonymous
	 * requests get 401.
	 */
	public function test_s12_every_route_has_a_real_permission_callback() {
		wp_set_current_user( 0 );
		$checked = 0;
		foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
			if ( 0 !== strpos( $route, '/softglaze-pdft/v1/' ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				$this->assertArrayHasKey( 'permission_callback', $handler, $route );
				$this->assertTrue( is_callable( $handler['permission_callback'] ), $route );
				$this->assertNotSame( '__return_true', $handler['permission_callback'], $route );
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					$request = new WP_REST_Request( $method, $route );
					if ( 'GET' !== $method ) {
						// Valid parameters, so the request reaches the permission check rather than the parameter check.
						$request->set_body_params(
							array(
								'action' => 'tick',
								'task'   => 'refresh',
								'offset' => 0,
							)
						);
					}
					$this->assertSame( 401, rest_get_server()->dispatch( $request )->get_status(), $method . ' ' . $route );
					++$checked;
				}
			}
		}
		$this->assertGreaterThanOrEqual( 2, $checked );
	}

	/**
	 * S14: a full scan leaves every attachment, its metadata and its file as they were
	 * (uninstall with both toggles: UninstallTest).
	 */
	public function test_s14_scan_never_touches_attachments_or_files() {
		$files = array();
		foreach ( array( 'tagged-en.pdf', 'not-a-pdf.pdf', 'truncated.pdf', 'hostile-strings.pdf' ) as $name ) {
			$files[] = $this->import_file( self::fixture( $name ) );
		}
		$state  = static function () use ( $files ) {
			$out = array( 'attachments' => (int) wp_count_posts( 'attachment' )->inherit );
			foreach ( $files as $file ) {
				$out[ $file['path'] ] = array( sha1_file( $file['path'] ), filemtime( $file['path'] ), get_post( $file['attachment'] )->post_modified_gmt, get_post_meta( $file['attachment'] ) );
			}
			return $out;
		};
		$before = $state();
		$runner = new Queue_Runner();
		$runner->start( 1 );
		for ( $i = 0; $i < 50 && 'idle' !== Queue_Runner::get_state()['phase']; $i++ ) {
			$runner->tick( 'cli' );
		}
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
		$this->assertSame( $before, $state() );
	}

	/**
	 * S15 (multisite): an administrator of site 2 who is not a super admin cannot use site 3's
	 * routes or handlers, nor the network report's.
	 *
	 * @group multisite
	 */
	public function test_s15_site_admin_cannot_reach_another_site_or_the_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->track_die_status();
		$site2 = (int) self::factory()->blog->create( array( 'path' => '/security-two/' ) );
		$site3 = (int) self::factory()->blog->create( array( 'path' => '/security-three/' ) );
		$admin = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_user_to_blog( $site2, $admin, 'administrator' );
		wp_set_current_user( $admin );

		switch_to_blog( $site2 );
		$this->assertTrue( current_user_can( Plugin::capability() ), 'an administrator on site 2' );
		restore_current_blog();

		switch_to_blog( $site3 );
		Installer::install();
		$GLOBALS['wp_rest_server'] = null;
		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/softglaze-pdft/v1/scan' ) )->get_status() );
		self::request(
			'POST',
			array(
				Actions::SCAN_FIELD => 'start',
				'_wpnonce'          => wp_create_nonce( Actions::SCAN_NONCE ),
			)
		);
		$this->assertSame( 403, self::attempt( array( Actions::class, 'process_scan_request' ) )['died'] );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
		restore_current_blog();

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		switch_to_blog( $site2 );
		self::request(
			'POST',
			array(
				Network_Screen::TASK_FIELD => 'queue',
				'_wpnonce'                 => wp_create_nonce( Network_Screen::NONCE ),
			)
		);
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_batch_request' ) )['died'] );
		self::request( 'GET', array( '_wpnonce' => wp_create_nonce( Network_Screen::CSV_NONCE ) ) );
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_csv_request' ) )['died'] );
		restore_current_blog();
		update_site_option( 'active_sitewide_plugins', array() );
	}

	/**
	 * S8, F30 on the web path: in a worker with a 128 MB limit the analyser ends the file as
	 * `corrupt` (comment_run) before the parse; the worker lives and the parser's memory fatal
	 * never happens.
	 */
	public function test_s8_f30_ends_corrupt_in_a_128m_worker() {
		$child = self::measure_child( self::fixture( 'comment-recursion.pdf' ), '128M', 'default', 120 );
		$this->assertFalse( $child['timed_out'], 'the worker never hangs' );
		$this->assertSame( 0, $child['code'], 'the worker lives: ' . $child['stderr'] . $child['stdout'] );
		$this->assertStringNotContainsString( 'Allowed memory size', $child['stderr'] . $child['stdout'] );
		$this->assertSame( 'corrupt', $child['result']['status'] );
		$this->assertSame( 'comment_run', $child['result']['error'] );
		$this->assertNull( $child['result']['parse_ms'], 'never parsed' );
		$this->assertLessThan( 16, $child['result']['peak_above_start_mb'], 'the scan reads the file in bounded pieces' );
	}

	/**
	 * S8, F30 on the WP-CLI path: memory_limit -1 (WP-CLI's own setting) with the default
	 * ceiling of 256 MB, under which F30's size estimate (62.5 MB) passes. The guard still ends
	 * it `corrupt` before the parse.
	 */
	public function test_s8_f30_ends_corrupt_with_no_memory_limit() {
		$child = self::measure_child( self::fixture( 'comment-recursion.pdf' ), '-1', 'default', 120 );
		$this->assertFalse( $child['timed_out'], 'the worker never hangs' );
		$this->assertSame( 0, $child['code'], 'the worker lives: ' . $child['stderr'] . $child['stdout'] );
		$this->assertSame( 'corrupt', $child['result']['status'] );
		$this->assertSame( 'comment_run', $child['result']['error'] );
		$this->assertNull( $child['result']['parse_ms'], 'never parsed' );
		$this->assertLessThan( 16, $child['result']['peak_above_start_mb'] );
	}

	/**
	 * S8, F30 through the runner's own path (Document_Analysis, as WP-Cron, the admin screen and
	 * WP-CLI use it): stored `corrupt` with comment_run, never claimed, quick-scan facts kept, and
	 * the message staff see says why.
	 */
	public function test_s8_f30_through_the_runner_is_stored_corrupt() {
		$f30 = $this->import_file( self::fixture( 'comment-recursion.pdf' ) );
		// Safety first: F30 must never reach the parser inside PHPUnit, so the guard is checked before the analysis runs.
		$scan = ( new Comment_Scan() )->scan( $f30['path'], Pdf_Analyser::MAX_COMMENT_RUN );
		$this->assertTrue( $scan['stopped'], 'the guard finds F30 before anything parses it' );

		( new Document_Analysis() )->analyse_document( $f30['document'] );

		$row = self::row( $f30['document'] );
		$this->assertSame( array( 'corrupt', 'comment_run', '0' ), array( $row['scan_status'], $row['scan_error'], (string) $row['scan_attempts'] ) );
		$this->assertNull( $row['parse_ms'] );
		$this->assertNull( $row['claimed_gmt'] );
		$this->assertSame( '1.4', $row['pdf_version'] );
		$this->assertSame( sha1_file( $f30['path'] ), $row['file_sha1'] );
		$this->assertFalse( get_option( Document_Analysis::MARKER_OPTION ), 'no current-document marker was left' );
		$this->assertStringContainsString( '10,000', \SoftGlaze\PdfTriage\Scan_Status::error_message( 'comment_run', 'corrupt' ) );
	}

	/**
	 * S8, nested runs that each stay under the limit: every comment after the first of a run stays
	 * on the parser's stack while an inner container is read, so the memory they need is added to
	 * the headroom check and such a file is deferred instead of reaching the parser.
	 */
	public function test_s8_stacked_comments_count_against_the_headroom() {
		$levels = 200;
		$run    = 5000;
		$body   = '';
		for ( $i = 0; $i < $levels; $i++ ) {
			$body .= '[ ' . str_repeat( "%\n", $run );
		}
		$body .= '1' . str_repeat( ' ]', $levels );
		$pdf   = self::pdf_with_object( $body );
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/softglaze-pdft-tests' );
		$path = $uploads['basedir'] . '/softglaze-pdft-tests/nested-comment-runs.pdf';
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->remember_file( $path );

		$scan = ( new Comment_Scan() )->scan( $path, Pdf_Analyser::MAX_COMMENT_RUN );
		$this->assertFalse( $scan['stopped'], 'no single run passes the limit' );
		$this->assertSame( $levels * ( $run - 1 ), $scan['stacked'] );

		$analyser = new Pdf_Analyser( 20 * MB_IN_BYTES );
		$this->assertGreaterThan( $analyser->memory_needed( strlen( $pdf ) ), $analyser->memory_needed( strlen( $pdf ), $scan['stacked'] ) );
		$this->assertSame( (int) ( strlen( $pdf ) * Pdf_Analyser::MEMORY_FACTOR + Pdf_Analyser::MEMORY_OVERHEAD + $scan['stacked'] * Pdf_Analyser::COMMENT_FRAME_BYTES ), $analyser->memory_needed( strlen( $pdf ), $scan['stacked'] ) );

		// A ceiling the file's size estimate fits under but its stacked comments do not.
		$ceiling  = memory_get_usage() + $analyser->memory_needed( strlen( $pdf ) ) + 64 * MB_IN_BYTES;
		$limited  = new Pdf_Analyser( 20 * MB_IN_BYTES, 5, Pdf_Analyser::MEMORY_FACTOR, Pdf_Analyser::DECODE_LIMIT, $ceiling );
		$reached  = false;
		$previous = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test stands in for WP-CLI, which sets this.
		$result = $limited->analyse(
			$path,
			static function () use ( &$reached ) {
				$reached = true;
				return false;
			}
		);
		ini_set( 'memory_limit', $previous ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the test restores the limit it changed.
		$this->assertSame( array( 'deferred_memory', 'memory' ), array( $result['status'], $result['error'] ) );
		$this->assertFalse( $reached, 'never reached the parse' );
	}

	/**
	 * S8: a file whose pages sit in compressed object streams. 60,000 pages in 0.6 MB
	 * need about 165 MB of parser memory (2.7 KB per object, measured), far above the size
	 * estimate (size x 8 + 32 MB = 37 MB), so on its size alone a 128 MB worker passed the headroom
	 * check and died in the parse. The object count (cross-reference /Size) is now part of the
	 * estimate, and the file waits for memory instead.
	 */
	public function test_s8_object_dense_file_is_deferred_in_a_128m_worker() {
		$pdf     = self::object_stream_pdf( 60000 );
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/softglaze-pdft-tests' );
		$path = $uploads['basedir'] . '/softglaze-pdft-tests/object-dense.pdf';
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->remember_file( $path );
		$this->assertLessThan( 1 * MB_IN_BYTES, strlen( $pdf ) );

		$child = self::measure_child( $path, '128M', 'default', 300 );
		$this->assertFalse( $child['timed_out'], 'the worker never hangs' );
		$this->assertSame( 0, $child['code'], 'the worker lives: ' . $child['stderr'] . $child['stdout'] );
		$this->assertStringNotContainsString( 'Allowed memory size', $child['stderr'] . $child['stdout'] );
		$this->assertSame( array( 'deferred_memory', 'memory' ), array( $child['result']['status'], $child['result']['error'] ) );
		$this->assertNull( $child['result']['parse_ms'], 'never parsed' );

		$analyser = new Pdf_Analyser( 20 * MB_IN_BYTES );
		$objects  = ( new Comment_Scan() )->scan( $path, Pdf_Analyser::MAX_COMMENT_RUN )['objects'];
		$this->assertGreaterThanOrEqual( 60000, $objects );
		$this->assertSame( $objects * Pdf_Analyser::OBJECT_BYTES + Pdf_Analyser::MEMORY_OVERHEAD, $analyser->memory_needed( strlen( $pdf ), 0, $objects ), 'the object count, not the size, decides here' );
		$this->assertGreaterThan( 128 * MB_IN_BYTES, $analyser->memory_needed( strlen( $pdf ), 0, $objects ) );
		// A file whose memory follows its size keeps the size estimate: the larger of the two counts, not their sum.
		$this->assertSame( 10 * MB_IN_BYTES * Pdf_Analyser::MEMORY_FACTOR + Pdf_Analyser::MEMORY_OVERHEAD, $analyser->memory_needed( 10 * MB_IN_BYTES, 0, 5000 ) );
		$this->assertSame( 10 * MB_IN_BYTES * Pdf_Analyser::MEMORY_FACTOR + Pdf_Analyser::MEMORY_OVERHEAD + 3 * Pdf_Analyser::COMMENT_FRAME_BYTES, $analyser->memory_needed( 10 * MB_IN_BYTES, 3, 5000 ) );
	}

	/**
	 * S8: the same file with room for it is read to the end (a 512 MB worker).
	 */
	public function test_s8_object_dense_file_is_read_where_memory_allows() {
		$pdf     = self::object_stream_pdf( 10000 );
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/softglaze-pdft-tests' );
		$path = $uploads['basedir'] . '/softglaze-pdft-tests/object-dense-10000.pdf';
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->remember_file( $path );

		$child = self::measure_child( $path, '512M', 'default', 300 );
		$this->assertSame( 0, $child['code'], $child['stderr'] . $child['stdout'] );
		$this->assertSame( 'analysed', $child['result']['status'] );
		$this->assertSame( 10000, $child['result']['pages'] );
		$this->assertLessThan( 10000 * Pdf_Analyser::OBJECT_BYTES / MB_IN_BYTES + Pdf_Analyser::MEMORY_OVERHEAD / MB_IN_BYTES, $child['result']['peak_above_start_mb'], 'the estimate covers the measured peak' );
	}

	/**
	 * S8, a RunLength stream that would decode past the 16 MB limit: the bundled decoder stops at
	 * the limit and leaves the stream undecoded, so memory stays bounded, nothing stops the
	 * worker, and the batch goes on (such a file may end `analysed`).
	 */
	public function test_s8_runlength_bomb_stays_bounded() {
		// 2 bytes (length byte 129, value) expand to 128 bytes: 300,000 pairs decode to about 37 MB.
		$encoded = str_repeat( "\x81\x00", 300000 ) . "\x80";
		$stream  = "<< /Length " . strlen( $encoded ) . " /Filter /RunLengthDecode >>\nstream\n" . $encoded . "\nendstream";
		$pdf     = self::pdf_with_object( '<< /Title (RunLength bomb) >>', $stream );
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/softglaze-pdft-tests' );
		$path = $uploads['basedir'] . '/softglaze-pdft-tests/runlength-bomb.pdf';
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->remember_file( $path );

		$child = self::measure_child( $path, '128M', 'default', 120 );
		$this->assertFalse( $child['timed_out'] );
		$this->assertSame( 0, $child['code'], $child['stderr'] . $child['stdout'] );
		$this->assertContains( $child['result']['status'], array( 'analysed', 'corrupt' ) );
		$this->assertLessThan( 64, $child['result']['peak_above_start_mb'], 'bounded by the decode limit' );
	}

	/**
	 * A small one-page PDF whose object 6 is `$info` (the Info dictionary position of F30) and
	 * whose page content is `$content` when given.
	 *
	 * @param string      $info    Body of object 6.
	 * @param string|null $content Whole body of object 4 (dictionary and stream), or null.
	 * @return string
	 */
	private static function pdf_with_object( $info, $content = null ) {
		$objects = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
			4 => null === $content ? "<< /Length 44 >>\nstream\nBT /F1 12 Tf 72 720 Td (Comment run) Tj ET\nendstream" : $content,
			5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
			6 => $info,
		);
		$out     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $number => $body ) {
			$offsets[ $number ] = strlen( $out );
			$out               .= $number . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $out );
		$out .= "xref\n0 7\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$out .= sprintf( "%010d 00000 n \n", $offset );
		}
		return $out . "trailer\n<< /Size 7 /Root 1 0 R /Info 6 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}
}
