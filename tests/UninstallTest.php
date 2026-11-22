<?php
/**
 * uninstall.php and Uninstaller (S14, U1-U3).
 *
 * The main site's tables are real tables (tests/bootstrap.php), and a DDL statement inside a test
 * would end the test's transaction on MySQL, so the DROP statements for the main site are recorded
 * and replaced by a no-op here; their effect is proven on sites created inside a test (whose tables
 * are temporary, so the drop really removes them).
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Documents_Screen;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Network\Network_Report;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Uninstaller;

/**
 * Both directions of the toggle, single site and multisite.
 */
class UninstallTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * DROP statements the uninstall issued for the main site's tables.
	 *
	 * @var string[]
	 */
	private $main_drops = array();

	/**
	 * A user with the plugin's Screen Options saved.
	 *
	 * @var int
	 */
	private $user = 0;

	/**
	 * Records the main site's DROP statements and replaces them with a no-op.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'query', array( $this, 'hold_main_site_drops' ), 1 );
		_set_cron_array( array() );
		delete_option( Queue_Runner::STATE_OPTION );
		$this->user = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Removes the filter and the files.
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'hold_main_site_drops' ), 1 );
		$this->remove_fixture_files();
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * Query filter: a DROP of one of the main site's plugin tables is recorded and not run.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function hold_main_site_drops( $query ) {
		global $wpdb;
		if ( preg_match( '/^\s*DROP\s+TABLE\s+IF\s+EXISTS\s+`?' . preg_quote( $wpdb->base_prefix . 'softglaze_pdft_', '/' ) . '(documents|usage|log)`?\s*$/i', $query ) ) {
			$this->main_drops[] = $query;
			return 'SELECT 1';
		}
		return $query;
	}

	/**
	 * Whether a table can be read (DESCRIBE also sees temporary tables).
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_is_readable( $table ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$columns  = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $suppress );
		return ! empty( $columns );
	}

	/**
	 * Names of the current site's options and transients that start with the prefix.
	 *
	 * @return string[]
	 */
	private static function our_options() {
		global $wpdb;
		$names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ORDER BY option_name',
				$wpdb->options,
				$wpdb->esc_like( 'softglaze_pdft_' ) . '%',
				$wpdb->esc_like( '_transient_softglaze_pdft_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_softglaze_pdft_' ) . '%'
			)
		);
		return array_map( 'strval', (array) $names );
	}

	/**
	 * Events of the three hooks on the current site.
	 *
	 * @return int
	 */
	private static function our_events() {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( Queue_Runner::CRON_HOOKS as $hook ) {
				if ( isset( $hooks[ $hook ] ) ) {
					$count += count( $hooks[ $hook ] );
				}
			}
		}
		return $count;
	}

	/**
	 * Data of every kind on the current site: settings with the toggle, schema version, scan
	 * state, the Overview cache, two documents with a log row, the three hooks with two
	 * per-document events, an option and an event of another plugin.
	 *
	 * @param bool $delete The delete_data_on_uninstall setting.
	 * @return void
	 */
	private static function seed_site( $delete ) {
		Installer::maybe_install();
		update_option( Settings::OPTION, array( 'delete_data_on_uninstall' => $delete ) );
		update_option( Queue_Runner::STATE_OPTION, array( 'phase' => 'analyse' ), false );
		set_transient( Scan_Status::TOTALS_TRANSIENT, array( 'documents' => 2 ), 600 );
		$repository = new Repository();
		foreach ( array( 'a', 'b' ) as $name ) {
			$repository->upsert(
				array(
					'url_hash'    => sha1( 'uninstall-test:' . get_current_blog_id() . ':' . $name ),
					'url'         => 'https://example.org/wp-content/uploads/2026/10/' . $name . '.pdf',
					'source'      => 'media',
					'scan_status' => 'analysed',
				)
			);
		}
		$GLOBALS['wpdb']->insert(
			Installer::table_name( 'log' ),
			array(
				'document_id' => 1,
				'user_id'     => 1,
				'event'       => 'note',
				'note'        => 'Uninstall test note.',
				'created_gmt' => '2026-11-22 00:00:00',
			)
		);
		wp_schedule_single_event( time() + 60, Queue_Runner::BATCH_HOOK );
		wp_schedule_single_event( time() + 60, Queue_Runner::ANALYSE_NEW_HOOK, array( 11 ) );
		wp_schedule_single_event( time() + 90, Queue_Runner::ANALYSE_NEW_HOOK, array( 12 ) );
		wp_schedule_event( time() + 3600, 'weekly', Queue_Runner::WEEKLY_HOOK );
		wp_schedule_single_event( time() + 60, 'other_plugin_hook' );
		update_option( 'sgwa_example_option', 'kept' );
	}

	/**
	 * The plugin's Screen Options and another plugin's user meta for the test user.
	 *
	 * @return void
	 */
	private function seed_user_meta() {
		update_user_meta( $this->user, Documents_Screen::PER_PAGE_OPTION, 50 );
		update_user_meta( $this->user, 'managemedia_page_softglaze-pdftcolumnshidden', array( 'size' ) );
		update_user_meta( $this->user, 'softglaze_pdft_any_other', 'x' );
		update_user_meta( $this->user, 'other_plugin_meta', 'kept' );
	}

	/**
	 * Counts that must never change: attachments and their files.
	 *
	 * @param array $files Imported fixture files.
	 * @return array
	 */
	private static function media_state( array $files ) {
		$out = array( 'attachments' => (int) wp_count_posts( 'attachment' )->inherit );
		foreach ( $files as $file ) {
			$out[ $file['path'] ] = array( is_file( $file['path'] ), sha1_file( $file['path'] ), get_post_type( $file['attachment'] ) );
		}
		return $out;
	}

	/**
	 * The names repeated in Uninstaller (the plugin is not loaded at uninstall time) equal the
	 * plugin's own.
	 */
	public function test_names_match_the_plugin() {
		$this->assertSame( Installer::TABLES, Uninstaller::TABLES );
		$this->assertSame( Queue_Runner::CRON_HOOKS, Uninstaller::CRON_HOOKS );
		$this->assertSame( Settings::OPTION, Uninstaller::SETTINGS_OPTION );
		$this->assertSame( Installer::VERSION_OPTION, Uninstaller::VERSION_OPTION );
		$this->assertSame( Scan_Status::TOTALS_TRANSIENT, Uninstaller::COUNTS_TRANSIENT );
		$this->assertSame( Network_Report::CACHE, Uninstaller::NETWORK_TRANSIENT );
		$this->assertContains( Documents_Screen::PER_PAGE_OPTION, Uninstaller::USER_META );
		// Core keeps hidden list columns under "manage{$screen_id}columnshidden"; the screen ID is the hook suffix of the Media submenu page.
		$this->assertContains( 'managemedia_page_' . \SoftGlaze\PdfTriage\Admin\Menu::SLUG . 'columnshidden', Uninstaller::USER_META );
		$this->assertArrayHasKey( 'delete_data_on_uninstall', Settings::defaults() );
		$this->assertFalse( Settings::defaults()['delete_data_on_uninstall'], 'keeping the data is the default' );
	}

	/**
	 * U1: the toggle off (the default) keeps every table row, option, transient and user meta;
	 * only the plugin's scheduled events go, all of them, the per-document ones included.
	 */
	public function test_toggle_off_keeps_the_data_and_clears_the_events() {
		$files = array( $this->import_file( self::fixture( 'tagged-en.pdf' ) ) );
		self::seed_site( false );
		$this->seed_user_meta();
		$this->assertSame( 4, self::our_events(), 'one batch, two per-document events, the weekly event' );
		$options = self::our_options();
		$media   = self::media_state( $files );
		$rows    = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i', Installer::table_name( 'documents' ) ) );
		$this->assertSame( 3, $rows, 'two seeded documents and the imported file' );

		$report = Uninstaller::run();

		$this->assertSame( array( 1, array(), array( 1 ), false ), array( $report['sites'], $report['wiped'], $report['kept'], $report['user_meta'] ) );
		$this->assertSame( 0, self::our_events(), 'every event of the three hooks is gone' );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_hook' ), 'another plugin\'s event stays' );
		$this->assertSame( array(), $this->main_drops, 'no table is dropped' );
		$this->assertSame( $options, self::our_options() );
		$this->assertSame( $rows, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i', Installer::table_name( 'documents' ) ) ) );
		$this->assertSame( '50', get_user_meta( $this->user, Documents_Screen::PER_PAGE_OPTION, true ) );
		$this->assertSame( array( 'size' ), get_user_meta( $this->user, 'managemedia_page_softglaze-pdftcolumnshidden', true ) );
		$this->assertSame( $media, self::media_state( $files ) );
	}

	/**
	 * U2 through uninstall.php itself: the toggle on removes the three tables, every option and
	 * transient named softglaze_pdft_, the Screen Options user meta and the events; attachments,
	 * files and other plugins' options, events and user meta stay.
	 */
	public function test_toggle_on_deletes_the_data_through_uninstall_php() {
		global $wpdb;
		$files = array( $this->import_file( self::fixture( 'tagged-en.pdf' ) ), $this->import_file( self::fixture( 'smoke.pdf' ) ) );
		self::seed_site( true );
		$this->seed_user_meta();
		$this->assertContains( Settings::OPTION, self::our_options() );
		$this->assertContains( '_transient_' . Scan_Status::TOTALS_TRANSIENT, self::our_options() );
		$media = self::media_state( $files );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SOFTGLAZE_PDFT_FILE ) );
		}
		include SOFTGLAZE_PDFT_DIR . 'uninstall.php';

		$expected = array();
		foreach ( Installer::TABLES as $table ) {
			$expected[] = 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'softglaze_pdft_' . $table . '`';
		}
		$this->assertSame( $expected, array_map( 'trim', $this->main_drops ), 'the three tables, with IF EXISTS' );
		$this->assertSame( array(), self::our_options(), 'no softglaze_pdft_ option or transient is left' );
		$this->assertFalse( get_transient( Scan_Status::TOTALS_TRANSIENT ) );
		$this->assertSame( 0, self::our_events() );
		$this->assertSame( array(), get_user_meta( $this->user, Documents_Screen::PER_PAGE_OPTION ) );
		$this->assertSame( array(), get_user_meta( $this->user, 'managemedia_page_softglaze-pdftcolumnshidden' ) );
		$this->assertSame( array(), get_user_meta( $this->user, 'softglaze_pdft_any_other' ) );
		$this->assertSame( 'kept', get_user_meta( $this->user, 'other_plugin_meta', true ) );
		$this->assertSame( 'kept', get_option( 'sgwa_example_option' ) );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_hook' ) );
		$this->assertSame( $media, self::media_state( $files ), 'attachments and files are untouched' );
	}

	/**
	 * The Settings tab's "Data on uninstall" section: what is kept and what is removed, the box
	 * unticked by default and ticked once saved.
	 */
	public function test_settings_section_data_on_uninstall() {
		wp_set_current_user( $this->user );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		$render           = static function () {
			$screen = new \SoftGlaze\PdfTriage\Admin\Settings_Screen();
			$screen->register_fields();
			ob_start();
			$screen->render();
			return (string) ob_get_clean();
		};
		delete_option( Settings::OPTION );
		$html    = $render();
		$section = substr( $html, (int) strpos( $html, '>Data on uninstall</h2>' ) );
		$this->assertStringContainsString( 'Deactivating the plugin never deletes data.', $section );
		$this->assertStringContainsString( 'unless the box below is ticked, so a reinstall shows everything again', $section );
		$this->assertStringContainsString( 'Deleting the plugin always removes its scheduled background tasks.', $section );
		$this->assertSame( is_multisite(), false !== strpos( $section, 'each site follows its own setting' ) );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="softglaze-pdft-delete-data-on-uninstall" name="softglaze_pdft_settings\[delete_data_on_uninstall\]" value="1"\s*\/>/', $section, 'unticked by default' );
		$this->assertStringContainsString( 'Your PDF files and the Media Library are never touched.', $section );

		update_option( Settings::OPTION, array( 'delete_data_on_uninstall' => '1' ) );
		$this->assertTrue( Settings::get( 'delete_data_on_uninstall' ) );
		$this->assertStringContainsString( "value=\"1\"  checked='checked'", $render() );
		unset( $GLOBALS['title'] );
	}

	/**
	 * uninstall.php does nothing unless WordPress is uninstalling the plugin: run on its own, it
	 * stops before loading anything.
	 */
	public function test_uninstall_php_stops_without_the_constant() {
		$run = self::run_php_child( array( '-d', 'display_errors=stderr', SOFTGLAZE_PDFT_DIR . 'uninstall.php' ), 30 );
		$this->assertSame( 0, $run['code'] );
		$this->assertSame( '', $run['stdout'] . $run['stderr'] );
		$source = (string) file_get_contents( SOFTGLAZE_PDFT_DIR . 'uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own file.
		$this->assertLessThan( strpos( $source, 'require_once' ), strpos( $source, "defined( 'WP_UNINSTALL_PLUGIN' )" ), 'the check comes first' );
	}

	/**
	 * U3 (multisite): each site follows its own toggle. Site B (on) loses its tables and options;
	 * the main site and site A (off) keep theirs; every site loses the events; the network
	 * report's cache goes; the user meta stays because a site kept its data.
	 *
	 * @group multisite
	 */
	public function test_multisite_each_site_follows_its_own_toggle() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		self::seed_site( false );
		$site_a = (int) self::factory()->blog->create( array( 'path' => '/uninstall-a/' ) );
		$site_b = (int) self::factory()->blog->create( array( 'path' => '/uninstall-b/' ) );
		foreach ( array( $site_a => false, $site_b => true ) as $site => $delete ) {
			switch_to_blog( $site );
			self::seed_site( $delete );
			restore_current_blog();
		}
		$this->seed_user_meta();
		set_site_transient( Network_Report::CACHE, array( 'rows' => array() ), 3600 );
		$b_tables = array();
		foreach ( Installer::TABLES as $table ) {
			$b_tables[] = $GLOBALS['wpdb']->get_blog_prefix( $site_b ) . 'softglaze_pdft_' . $table;
		}
		foreach ( $b_tables as $table ) {
			$this->assertTrue( self::table_is_readable( $table ), $table );
		}

		$report = Uninstaller::run();

		sort( $report['kept'] );
		$this->assertSame( array( $site_b ), $report['wiped'] );
		$this->assertSame( array( 1, $site_a ), $report['kept'] );
		$this->assertFalse( $report['user_meta'] );
		foreach ( $b_tables as $table ) {
			$this->assertFalse( self::table_is_readable( $table ), $table . ' is gone' );
		}
		$this->assertSame( array(), $this->main_drops, 'the main site keeps its tables' );
		foreach ( array( 1, $site_a, $site_b ) as $site ) {
			switch_to_blog( $site );
			$this->assertSame( 0, self::our_events(), 'site ' . $site . ' has no event left' );
			if ( $site_b === $site ) {
				$this->assertSame( array(), self::our_options(), 'site B has no option left' );
			} else {
				$this->assertContains( Settings::OPTION, self::our_options(), 'site ' . $site . ' keeps its settings' );
				$this->assertTrue( self::table_is_readable( Installer::table_name( 'documents' ) ) );
				$this->assertSame( 2, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i', Installer::table_name( 'documents' ) ) ) );
			}
			restore_current_blog();
		}
		$this->assertFalse( get_site_transient( Network_Report::CACHE ) );
		$this->assertSame( '50', get_user_meta( $this->user, Documents_Screen::PER_PAGE_OPTION, true ), 'shared user meta stays while a site keeps its data' );
	}

	/**
	 * Multisite with the toggle on everywhere: every site is wiped and the shared user meta goes.
	 *
	 * @group multisite
	 */
	public function test_multisite_all_toggles_on_removes_the_user_meta() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		self::seed_site( true );
		$site = (int) self::factory()->blog->create( array( 'path' => '/uninstall-c/' ) );
		switch_to_blog( $site );
		self::seed_site( true );
		restore_current_blog();
		$never = (int) self::factory()->blog->create( array( 'path' => '/uninstall-never-set-up/' ) );
		$this->seed_user_meta();

		$report = Uninstaller::run();

		sort( $report['wiped'] );
		$this->assertSame( array( 1, $site ), $report['wiped'] );
		$this->assertSame( array(), $report['kept'], 'a site that never had data is neither' );
		$this->assertTrue( $report['user_meta'] );
		$this->assertCount( 3, $this->main_drops );
		$this->assertSame( array(), get_user_meta( $this->user, Documents_Screen::PER_PAGE_OPTION ) );
		$this->assertSame( 'kept', get_user_meta( $this->user, 'other_plugin_meta', true ) );
		switch_to_blog( $never );
		$this->assertSame( array(), self::our_options() );
		restore_current_blog();
	}
}
