<?php
/**
 * The extension hooks. Inert in 1.0 (the plugin adds no callback
 * to any of them); each fires with the arguments its docblock names.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Admin\Menu;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Link_Discovery;
use SoftGlaze\PdfTriage\Pdf_Analyser;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Workflow;

/**
 * Every section 18 hook.
 */
class HooksTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * The section 18 actions.
	 */
	const ACTIONS = array( 'softglaze_pdft_document_analysed', 'softglaze_pdft_decision_changed', 'softglaze_pdft_scan_finished' );

	/**
	 * The section 18 filters.
	 */
	const FILTERS = array(
		'softglaze_pdft_capability',
		'softglaze_pdft_max_parse_bytes',
		'softglaze_pdft_memory_factor',
		'softglaze_pdft_batch_time_budget',
		'softglaze_pdft_scan_post_types',
		'softglaze_pdft_export_columns',
		'softglaze_pdft_document_actions',
		'softglaze_pdft_admin_tabs',
	);

	/**
	 * GET before the test.
	 *
	 * @var array
	 */
	private $get_before = array();

	/**
	 * A clean state and an administrator.
	 */
	public function set_up() {
		parent::set_up();
		$this->get_before = $_GET;
		delete_option( Settings::OPTION );
		delete_option( Queue_Runner::STATE_OPTION );
		Queue_Runner::delete_lock();
		_set_cron_array( array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Restores GET, the files and the screen.
	 */
	public function tear_down() {
		$_GET = $this->get_before;
		$this->remove_fixture_files();
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::STATE_OPTION );
		_set_cron_array( array() );
		set_current_screen( 'front' );
		unset( $GLOBALS['title'] );
		parent::tear_down();
	}

	/**
	 * Inert: the plugin hooks nothing to its own extension points, and each one appears in the
	 * plugin's code with a docblock right above it.
	 */
	public function test_hooks_are_inert_and_documented() {
		$sources = '';
		$files   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SOFTGLAZE_PDFT_DIR . 'includes' ) );
		foreach ( $files as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$sources .= file_get_contents( $file->getPathname() ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own source.
			}
		}
		foreach ( array_merge( self::ACTIONS, self::FILTERS ) as $hook ) {
			$this->assertFalse( has_filter( $hook ), $hook . ' has no callback of the plugin' );
			$call = in_array( $hook, self::ACTIONS, true ) ? 'do_action' : 'apply_filters';
			$this->assertMatchesRegularExpression( '/\*\/\s*\n[^\n]*' . $call . "\( '" . preg_quote( $hook, '/' ) . "'/", $sources, $hook . ' is called right after a docblock' );
		}
	}

	/**
	 * softglaze_pdft_document_analysed( $document_id, $signals ).
	 */
	public function test_document_analysed() {
		$doc   = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$fired = array();
		add_action(
			'softglaze_pdft_document_analysed',
			static function ( $document_id, $signals ) use ( &$fired ) {
				$fired[] = array( $document_id, $signals );
			},
			10,
			2
		);
		( new Document_Analysis() )->analyse_document( $doc['document'] );
		$this->assertCount( 1, $fired );
		$this->assertSame( $doc['document'], $fired[0][0] );
		$this->assertSame( 'analysed', $fired[0][1]['scan_status'] );
		$this->assertArrayHasKey( 'is_tagged', $fired[0][1] );
	}

	/**
	 * softglaze_pdft_decision_changed( $document_id, $from, $to ).
	 */
	public function test_decision_changed() {
		$id    = ( new Repository() )->upsert(
			array(
				'url_hash'    => sha1( 'hooks-test' ),
				'url'         => 'https://example.org/wp-content/uploads/2026/10/hooks.pdf',
				'source'      => 'media',
				'scan_status' => 'analysed',
			)
		);
		$fired = array();
		add_action(
			'softglaze_pdft_decision_changed',
			static function ( $document_id, $from, $to ) use ( &$fired ) {
				$fired[] = array( $document_id, $from, $to );
			},
			10,
			3
		);
		( new Workflow() )->set_decision( $id, 'fix', '', '', get_current_user_id() );
		$this->assertSame( array( array( $id, 'undecided', 'fix' ) ), $fired );
	}

	/**
	 * softglaze_pdft_scan_finished( $run_id, $counts ).
	 */
	public function test_scan_finished() {
		$this->import_file( self::fixture( 'smoke.pdf' ) );
		$fired = array();
		add_action(
			'softglaze_pdft_scan_finished',
			static function ( $run_id, $counts ) use ( &$fired ) {
				$fired[] = array( $run_id, $counts );
			},
			10,
			2
		);
		$runner = new Queue_Runner();
		$runner->start( get_current_user_id(), 'analyse_only' );
		$run_id = Queue_Runner::get_state()['run_id'];
		for ( $i = 0; $i < 20 && 'idle' !== Queue_Runner::get_state()['phase']; $i++ ) {
			$runner->tick( 'cli' );
		}
		$this->assertCount( 1, $fired );
		$this->assertSame( $run_id, $fired[0][0] );
		$this->assertSame( 12, strlen( $fired[0][0] ) );
		$this->assertArrayHasKey( 'analysed', $fired[0][1] );
	}

	/**
	 * softglaze_pdft_capability( $capability ).
	 */
	public function test_capability() {
		$this->assertSame( 'manage_options', Plugin::capability() );
		add_filter(
			'softglaze_pdft_capability',
			static function ( $capability ) {
				return 'manage_options' === $capability ? 'edit_pages' : $capability;
			}
		);
		$this->assertSame( 'edit_pages', Plugin::capability() );
	}

	/**
	 * softglaze_pdft_max_parse_bytes( $bytes ) and softglaze_pdft_memory_factor( $factor, $file_size ).
	 */
	public function test_parse_limits() {
		$seen = array();
		add_filter(
			'softglaze_pdft_max_parse_bytes',
			static function ( $bytes ) use ( &$seen ) {
				$seen['bytes'] = $bytes;
				return 5 * MB_IN_BYTES;
			}
		);
		add_filter(
			'softglaze_pdft_memory_factor',
			static function ( $factor, $file_size ) use ( &$seen ) {
				$seen['factor'] = array( $factor, $file_size );
				return 2;
			},
			10,
			2
		);
		$analyser = Pdf_Analyser::from_settings();
		$this->assertSame( 20 * MB_IN_BYTES, $seen['bytes'] );
		$this->assertSame( 5 * MB_IN_BYTES, $analyser->max_bytes() );
		$this->assertSame( 1000 * 2 + Pdf_Analyser::MEMORY_OVERHEAD, $analyser->memory_needed( 1000 ) );
		$this->assertSame( array( 8.0, 1000 ), $seen['factor'] );
	}

	/**
	 * softglaze_pdft_batch_time_budget( $seconds, $driver ).
	 */
	public function test_batch_time_budget() {
		$seen = array();
		add_filter(
			'softglaze_pdft_batch_time_budget',
			static function ( $seconds, $driver ) use ( &$seen ) {
				$seen[] = array( $seconds, $driver );
				return 7;
			},
			10,
			2
		);
		$this->assertEquals( 7, ( new Queue_Runner() )->time_budget( 'rest' ) );
		$this->assertSame( 'rest', $seen[0][1] );
		$this->assertIsFloat( $seen[0][0] );
	}

	/**
	 * softglaze_pdft_scan_post_types( $types ): a registered type can be added, an unknown one and
	 * attachments are dropped, and the setting is not changed.
	 */
	public function test_scan_post_types() {
		register_post_type( 'example_notice', array( 'public' => false ) );
		$notice = self::factory()->post->create(
			array(
				'post_type'    => 'example_notice',
				'post_status'  => 'publish',
				'post_content' => '<a href="https://example.org/wp-content/uploads/2026/10/notice.pdf">Notice</a>',
			)
		);
		$seen = array();
		add_filter(
			'softglaze_pdft_scan_post_types',
			static function ( $types ) use ( &$seen ) {
				$seen[] = $types;
				return array_merge( $types, array( 'example_notice', 'no_such_type', 'attachment' ) );
			}
		);
		$method = new ReflectionMethod( Link_Discovery::class, 'content_types' );
		$method->setAccessible( true );
		$types = $method->invoke( null );
		$this->assertSame( (array) Settings::get( 'scan_post_types' ), $seen[0] );
		$this->assertContains( 'example_notice', $types );
		$this->assertNotContains( 'no_such_type', $types );
		$this->assertNotContains( 'attachment', $types );
		$this->assertNotContains( 'example_notice', (array) Settings::get( 'scan_post_types' ) );

		( new Link_Discovery() )->run();
		$found = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE object_id = %d', \SoftGlaze\PdfTriage\Installer::table_name( 'usage' ), $notice ) );
		$this->assertSame( '1', (string) $found, 'the added post type is searched' );
		unregister_post_type( 'example_notice' );
	}

	/**
	 * softglaze_pdft_export_columns( $columns ).
	 */
	public function test_export_columns() {
		add_filter(
			'softglaze_pdft_export_columns',
			static function ( $columns ) {
				return array( 'title', 'no_such_column', 'url' );
			}
		);
		$this->assertSame( array( 'title', 'url' ), Csv_Exporter::columns() );
	}

	/**
	 * softglaze_pdft_document_actions( $actions, $row ): links are printed escaped on the detail view.
	 */
	public function test_document_actions() {
		$id   = ( new Repository() )->upsert(
			array(
				'url_hash'    => sha1( 'hooks-actions' ),
				'url'         => 'https://example.org/wp-content/uploads/2026/10/actions.pdf',
				'source'      => 'media',
				'scan_status' => 'analysed',
			)
		);
		$seen = array();
		add_filter(
			'softglaze_pdft_document_actions',
			static function ( $actions, $row ) use ( &$seen ) {
				$seen[]   = $row['id'];
				$actions[] = array(
					'url'   => 'https://example.org/remediate?id=' . $row['id'],
					'label' => 'Send to <b>remediation</b>',
				);
				return $actions;
			},
			10,
			2
		);
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		set_current_screen( 'media_page_softglaze-pdft' );
		ob_start();
		( new Document_Screen() )->render( $id );
		$html = (string) ob_get_clean();
		$this->assertSame( array( (string) $id ), array_map( 'strval', $seen ) );
		$this->assertStringContainsString( 'https://example.org/remediate?id=' . $id, $html );
		$this->assertStringContainsString( 'Send to &lt;b&gt;remediation&lt;/b&gt;', $html );
	}

	/**
	 * softglaze_pdft_admin_tabs( $tabs ): an added tab gets a link, its URL and its content inside
	 * the screen; a built-in key, a missing label or a callback that cannot be called is ignored.
	 */
	public function test_admin_tabs() {
		add_filter(
			'softglaze_pdft_admin_tabs',
			static function ( $tabs ) {
				$tabs['Remediation Log'] = array(
					'label'    => 'Remediation <i>log</i>',
					'callback' => static function () {
						echo '<p id="example-extra-tab">Extra tab content.</p>';
					},
				);
				$tabs['settings']        = array(
					'label'    => 'Replaced settings',
					'callback' => '__return_null',
				);
				$tabs['nolabel']         = array( 'callback' => '__return_null' );
				$tabs['nocallback']      = array(
					'label'    => 'No callback',
					'callback' => 'no_such_function_anywhere',
				);
				return $tabs;
			}
		);
		$extra = Menu::extra_tabs();
		$this->assertSame( array( 'remediationlog' ), array_keys( $extra ) );
		$this->assertSame( admin_url( 'upload.php?page=softglaze-pdft&tab=remediationlog' ), Menu::tab_url( 'remediationlog' ) );

		$_GET = array(
			'page' => 'softglaze-pdft',
			'tab'  => 'remediationlog',
		);
		$this->assertSame( 'remediationlog', Menu::current_tab() );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		set_current_screen( 'media_page_softglaze-pdft' );
		ob_start();
		( new Menu() )->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<p id="example-extra-tab">Extra tab content.</p>', $html );
		$this->assertStringContainsString( 'Remediation &lt;i&gt;log&lt;/i&gt;', $html );
		$this->assertStringContainsString( 'aria-current="page"', $html );
		$this->assertSame( 1, substr_count( $html, '<h1' ) );
		$this->assertStringContainsString( 'softglaze-pdft-footer', $html );
		$this->assertStringNotContainsString( 'Replaced settings', $html );
		$this->assertStringContainsString( '>Settings</a>', $html, 'the built-in Settings tab is still there' );

		$_GET['tab'] = 'nocallback';
		$this->assertSame( 'overview', Menu::current_tab(), 'an ignored entry is not a tab' );

		// Without the plugin capability nothing of the tab is printed.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_GET['tab'] = 'remediationlog';
		ob_start();
		try {
			( new Menu() )->render_page();
			$this->fail( 'render_page() stops for a user without the capability' );
		} catch ( WPDieException $e ) {
			$this->assertStringNotContainsString( 'Extra tab content', (string) ob_get_contents() );
		} finally {
			ob_end_clean();
		}
	}
}
