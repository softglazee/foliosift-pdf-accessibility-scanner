<?php
/**
 * The multisite network report (S1, S15 and U5).
 *
 * The network has three sites. Sites 2 and 3 are created before the class's first transaction,
 * so their tables are real tables: inside a test, WP_UnitTestCase rewrites CREATE TABLE to
 * CREATE TEMPORARY TABLE, and MySQL's SHOW TABLES does not list temporary tables. Site 2 is
 * created while the plugin is network-activated (its three tables are installed), site 3 while it
 * is not (no tables: "Not set up yet"). Anything created inside a test is checked with DESCRIBE,
 * as core's own multisite tests check tables, never with the report's SHOW TABLES.
 *
 * @group multisite
 * @package SoftGlaze\PdfTriage
 */

require_once __DIR__ . '/helpers/class-wp-cli-stub.php';

use SoftGlaze\PdfTriage\Cli\Command;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Network\Network_Report;
use SoftGlaze\PdfTriage\Network\Network_Screen;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Rest\Network_Controller;
use SoftGlaze\PdfTriage\Scan_Status;

/**
 * Per-site tables, the report's rows and totals, the batches, the network actions and who may use them.
 */
class NetworkReportTest extends WP_UnitTestCase {

	/**
	 * Site with the plugin's tables, created before the class.
	 *
	 * @var int
	 */
	private static $site2 = 0;

	/**
	 * Site without the plugin's tables, created before the class.
	 *
	 * @var int
	 */
	private static $site3 = 0;

	/**
	 * REQUEST_METHOD before the test.
	 *
	 * @var string|null
	 */
	private $method_before = null;

	/**
	 * Creates sites 2 and 3 outside any test transaction.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		if ( ! is_multisite() ) {
			return;
		}
		$before = get_site_option( 'active_sitewide_plugins', array() );

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		self::$site2 = (int) $factory->blog->create(
			array(
				'path'  => '/example-parks/',
				'title' => 'Example Parks District',
			)
		);

		update_site_option( 'active_sitewide_plugins', array() );
		self::$site3 = (int) $factory->blog->create(
			array(
				'path'  => '/example-library/',
				'title' => 'Example Library',
			)
		);

		update_site_option( 'active_sitewide_plugins', is_array( $before ) ? $before : array() );
	}

	/**
	 * Deletes sites 2 and 3 (the wpmu_drop_tables filter drops site 2's three tables with them).
	 */
	public static function wpTearDownAfterClass() {
		if ( ! is_multisite() ) {
			return;
		}
		foreach ( array( self::$site2, self::$site3 ) as $site ) {
			if ( $site > 0 && get_site( $site ) ) {
				wp_delete_site( $site );
			}
		}
		delete_site_transient( 'softglaze_pdft_network_report' );
	}

	/**
	 * Network activation, a super admin, an empty report cache and no cron events.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->method_before = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		delete_site_transient( Network_Report::CACHE );
		foreach ( array( 1, self::$site2 ) as $site ) {
			switch_to_blog( $site );
			$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DELETE FROM %i', Installer::table_name( 'documents' ) ) );
			_set_cron_array( array() );
			delete_option( Queue_Runner::STATE_OPTION );
			Scan_Status::clear_totals();
			restore_current_blog();
		}
		wp_set_current_user( self::super_admin() );
		$GLOBALS['title'] = 'Foliosift network report'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
	}

	/**
	 * Request globals back as they were.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		unset( $_GET['page'], $_GET['paged'], $_GET['softglaze_pdft_notice'], $_GET['softglaze_pdft_task'], $_GET['softglaze_pdft_next'], $_GET['_wpnonce'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'], $_POST['softglaze_pdft_task'], $_POST['softglaze_pdft_offset'], $_REQUEST['softglaze_pdft_task'], $_REQUEST['softglaze_pdft_offset'] );
		if ( null === $this->method_before ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->method_before;
		}
		unset( $GLOBALS['softglaze_pdft_last_die_status'], $GLOBALS['title'] );
		parent::tear_down();
	}

	/**
	 * A super admin.
	 *
	 * @return int
	 */
	private static function super_admin() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user );
		return $user;
	}

	/**
	 * Whether a table exists, as core's multisite tests check it (DESCRIBE also sees the
	 * temporary tables a test creates).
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
	 * Adds documents to the current site's table.
	 *
	 * @param array<int, array<string, mixed>> $rows Column values per document.
	 * @return void
	 */
	private static function seed( array $rows ) {
		global $wpdb;
		static $n = 0;
		foreach ( $rows as $row ) {
			++$n;
			$url = 'https://example.org/wp-content/uploads/2026/10/example-' . $n . '.pdf';
			$wpdb->insert(
				Installer::table_name( 'documents' ),
				array_merge(
					array(
						'url_hash'       => sha1( $url ),
						'url'            => $url,
						'source'         => 'media',
						'first_seen_gmt' => '2026-10-01 10:00:00',
						'scan_status'    => 'analysed',
						'title'          => 'Example ' . $n,
						'lang'           => 'en-US',
						'is_tagged'      => 1,
						'likely_scanned' => 0,
						'has_forms'      => 0,
						'triage'         => 'undecided',
					),
					$row
				)
			);
		}
		Scan_Status::clear_totals();
	}

	/**
	 * Two sites with different documents.
	 *
	 * @return void
	 */
	private static function seed_two_sites() {
		self::seed(
			array(
				array( 'is_tagged' => 0, 'suggestion' => 'fix', 'title' => null ),
				array( 'is_tagged' => 0, 'likely_scanned' => 1, 'lang' => null, 'suggestion' => 'fix', 'triage' => 'fix' ),
				array( 'suggestion' => 'probably_exempt', 'triage' => 'probably_exempt', 'triage_basis' => 'preexisting_document' ),
				array( 'has_forms' => 1, 'suggestion' => 'needs_answers' ),
				array( 'scan_status' => 'corrupt', 'is_tagged' => null, 'title' => null, 'lang' => null ),
				array( 'scan_status' => 'missing', 'suggestion' => 'archive_candidate' ),
			)
		);
		switch_to_blog( self::$site2 );
		self::seed(
			array(
				array( 'is_tagged' => 0, 'suggestion' => 'fix' ),
				array( 'suggestion' => 'archive_candidate', 'triage' => 'archive_candidate' ),
				array( 'suggestion' => 'archive_candidate' ),
				array( 'source' => 'external', 'scan_status' => 'external', 'is_tagged' => null, 'title' => null, 'lang' => null ),
			)
		);
		restore_current_blog();
	}

	/**
	 * Runs one task to the end, batch after batch.
	 *
	 * @param string $task refresh, setup or queue.
	 * @return array<int, array<string, mixed>> The result of each batch.
	 */
	private static function run_all( $task ) {
		$results = array();
		$offset  = 0;
		do {
			$result    = Network_Report::run_batch( $task, $offset );
			$results[] = $result;
			$offset    = (int) $result['next_offset'];
		} while ( ! $result['done'] && count( $results ) < 50 );
		return $results;
	}

	/**
	 * The report screen's markup.
	 *
	 * @param array<string, string> $get Query arguments.
	 * @return string
	 */
	private static function render( array $get = array() ) {
		$_GET = array_merge( array( 'page' => Network_Screen::SLUG ), $get );
		ob_start();
		( new Network_Screen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * An XPath over some markup.
	 *
	 * @param string $html Markup.
	 * @return DOMXPath
	 */
	private static function xpath( $html ) {
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $dom );
	}

	/**
	 * Parses CSV text.
	 *
	 * @param string $csv CSV.
	 * @return array<int, array<int, string>>
	 */
	private static function parse_csv( $csv ) {
		if ( 0 === strpos( $csv, "\xEF\xBB\xBF" ) ) {
			$csv = substr( $csv, 3 );
		}
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test reads a memory stream.
		fwrite( $handle, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- test writes a memory stream.
		rewind( $handle );
		$rows = array();
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- reading a CSV.
			$rows[] = $line;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test reads a memory stream.
		return $rows;
	}

	/**
	 * The network has three sites; tables are per site and their names follow switch_to_blog().
	 */
	public function test_three_sites_with_per_site_tables_and_prefixes() {
		global $wpdb;

		$this->assertSame( array( 1, self::$site2, self::$site3 ), array_map( 'intval', Network_Report::site_ids( 0, 10 ) ) );
		$this->assertSame( 3, Network_Report::site_count() );
		$main_prefix = $wpdb->prefix;

		$this->assertTrue( Network_Report::site_has_tables(), 'Site 1 has its tables.' );

		switch_to_blog( self::$site2 );
		$this->assertSame( $wpdb->get_blog_prefix( self::$site2 ), $wpdb->prefix );
		$this->assertSame( $wpdb->get_blog_prefix( self::$site2 ) . 'softglaze_pdft_documents', Installer::table_name( 'documents' ) );
		$this->assertTrue( Network_Report::site_has_tables(), 'Site 2 has its tables.' );
		restore_current_blog();

		switch_to_blog( self::$site3 );
		$this->assertSame( $wpdb->get_blog_prefix( self::$site3 ) . 'softglaze_pdft_log', Installer::table_name( 'log' ) );
		$this->assertFalse( Network_Report::site_has_tables(), 'Site 3 has none.' );
		restore_current_blog();

		$this->assertSame( $main_prefix, $wpdb->prefix );
		$this->assertSame( 1, get_current_blog_id() );
	}

	/**
	 * Each row equals that site's Overview numbers, and the totals row
	 * is their sum. The batch leaves the current site and $wpdb->prefix as they were.
	 */
	public function test_rows_equal_each_sites_overview_and_totals_their_sum() {
		global $wpdb;
		self::seed_two_sites();
		$prefix = $wpdb->prefix;

		$results = self::run_all( 'refresh' );
		$this->assertCount( 1, $results );
		$this->assertTrue( $results[0]['done'] );
		$this->assertSame( 3, $results[0]['processed'] );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertSame( $prefix, $wpdb->prefix );

		$rows = Network_Report::rows();
		$this->assertSame( array( 1, self::$site2, self::$site3 ), array_keys( $rows ) );

		$sum = array_fill_keys( Network_Report::COUNTS, 0 );
		foreach ( array( 1, self::$site2 ) as $site ) {
			switch_to_blog( $site );
			$overview = Scan_Status::totals();
			$state    = Queue_Runner::get_state();
			restore_current_blog();

			$expected = array(
				'found'             => $overview['found'],
				'analysed'          => $overview['signals']['analysed'],
				'untagged'          => $overview['signals']['untagged'],
				'likely_scanned'    => $overview['signals']['likely_scanned'],
				'missing_title'     => $overview['signals']['missing_title'],
				'missing_language'  => $overview['signals']['missing_language'],
				'forms'             => $overview['signals']['forms'],
				'fix'               => $overview['suggestions']['fix'],
				'probably_exempt'   => $overview['suggestions']['probably_exempt'],
				'archive_candidate' => $overview['suggestions']['archive_candidate'],
				'undecided'         => $overview['decisions']['undecided'],
			);
			$row      = $rows[ $site ];
			$this->assertTrue( $row['set_up'], "site $site" );
			foreach ( $expected as $key => $value ) {
				$this->assertSame( $value, $row[ $key ], "site $site, $key" );
				$sum[ $key ] += $value;
			}
			$this->assertSame( array_sum( $overview['decisions'] ), $row['documents'], "site $site documents" );
			$this->assertSame( $state['last_full_scan_gmt'], $row['last_full_scan_gmt'] );
			$this->assertSame( 'idle', $row['scan_state'] );
			$this->assertSame( get_admin_url( $site, 'upload.php?page=softglaze-pdft' ), $row['admin_url'] );
		}

		// The seeded values, written out, so the comparison cannot pass on two empty sites.
		$this->assertSame( 5, $rows[1]['found'] );
		$this->assertSame( 3, $rows[ self::$site2 ]['archive_candidate'] + $rows[ self::$site2 ]['fix'] );
		$this->assertSame( 2, $rows[1]['decided'] );
		$this->assertSame( 33, $rows[1]['decided_percent'], '2 of 6 rows decided' );

		$this->assertFalse( $rows[ self::$site3 ]['set_up'] );
		$this->assertSame( 'Example Library', $rows[ self::$site3 ]['name'] );

		$totals = Network_Report::totals( $rows );
		$this->assertSame( 3, $totals['sites'] );
		$this->assertSame( 2, $totals['set_up'] );
		foreach ( $sum as $key => $value ) {
			$this->assertSame( $value, $totals[ $key ], "totals $key" );
		}
		$this->assertSame( 9, $totals['found'] );
		$this->assertSame( 30, $totals['decided_percent'], '3 of 10 rows decided' );

		// The cache is a 12-hour site transient.
		$cache = get_site_transient( 'softglaze_pdft_network_report' );
		$this->assertIsArray( $cache );
		$this->assertNotSame( '', $cache['finished_gmt'] );
	}

	/**
	 * The screen: one h1, the totals row in the table footer, site 3 "Not set up yet" with the
	 * batched "Set up on all sites" form, the three network forms with nonces, the footer.
	 */
	public function test_screen_shows_rows_totals_and_not_set_up_yet() {
		self::seed_two_sites();
		self::run_all( 'refresh' );

		$html  = self::render();
		$xpath = self::xpath( $html );

		$this->assertSame( 1, $xpath->query( '//h1' )->length );
		$this->assertSame( 'Foliosift network report', trim( $xpath->query( '//h1' )->item( 0 )->textContent ) );
		$this->assertSame( 1, $xpath->query( '//table/caption' )->length );
		$this->assertSame( 3, $xpath->query( '//table/tbody/tr' )->length );
		$this->assertSame( 1, $xpath->query( '//table/tfoot/tr' )->length );

		$site3 = $xpath->query( '//table/tbody/tr[3]' )->item( 0 )->textContent;
		$this->assertStringContainsString( 'Example Library', $site3 );
		$this->assertStringContainsString( 'Not set up yet', $site3 );

		$totals = $xpath->query( '//table/tfoot/tr' )->item( 0 );
		$cells  = array();
		foreach ( $xpath->query( './th|./td', $totals ) as $cell ) {
			$cells[] = trim( $cell->textContent );
		}
		$this->assertSame( '9', $cells[1], 'PDFs found, summed over the sites.' );

		$tasks = array();
		foreach ( $xpath->query( '//form[@method="post"]//input[@name="softglaze_pdft_task"]' ) as $input ) {
			$tasks[] = $input->getAttribute( 'value' );
		}
		sort( $tasks );
		$this->assertSame( array( 'queue', 'refresh', 'setup' ), $tasks );
		$this->assertSame( 3, $xpath->query( '//form[@method="post"]//input[@name="_wpnonce"]' )->length );
		$this->assertSame( 1, $xpath->query( '//a[contains(@href, "action=softglaze_pdft_network_csv") and contains(@href, "_wpnonce=")]' )->length );
		$this->assertSame( 1, $xpath->query( '//*[@role="progressbar"]' )->length );
		$this->assertSame( 1, $xpath->query( '//*[@aria-live="polite"]' )->length );
		$this->assertStringContainsString( 'It is not legal advice', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<style', $html );

		// The link of a site goes to that site's own Media > PDF Accessibility screen.
		$this->assertSame( 1, $xpath->query( '//a[@href="' . get_admin_url( self::$site2, 'upload.php?page=softglaze-pdft' ) . '"]' )->length );
	}

	/**
	 * "Set up on all sites" installs the three tables on site 3 only, ten sites per batch, and
	 * leaves the others as they were.
	 */
	public function test_set_up_on_all_sites_installs_where_tables_are_missing() {
		switch_to_blog( 1 );
		$version_before = get_option( 'softglaze_pdft_db_version' );
		restore_current_blog();

		$results = self::run_all( 'setup' );
		$this->assertCount( 1, $results );
		$this->assertSame( 1, $results[0]['counts']['set_up'], 'One site was set up.' );

		switch_to_blog( self::$site3 );
		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, get_option( 'softglaze_pdft_db_version' ) );
		foreach ( Installer::TABLES as $table ) {
			$this->assertTrue( self::table_is_readable( Installer::table_name( $table ) ), $table );
		}
		restore_current_blog();
		switch_to_blog( 1 );
		$this->assertSame( $version_before, get_option( 'softglaze_pdft_db_version' ) );
		restore_current_blog();
	}

	/**
	 * "Queue a scan on every site" sets each site's scan state and schedules that site's batch.
	 */
	public function test_queue_a_scan_on_every_site() {
		$results = self::run_all( 'queue' );
		$this->assertTrue( end( $results )['done'] );
		$this->assertSame( 3, end( $results )['counts']['started'] );

		foreach ( array( 1, self::$site2, self::$site3 ) as $site ) {
			switch_to_blog( $site );
			$this->assertSame( 'discover_media', Queue_Runner::get_state()['phase'], "site $site" );
			$this->assertNotFalse( wp_next_scheduled( 'softglaze_pdft_run_batch' ), "site $site" );
			restore_current_blog();
		}

		// A second run finds every scan in progress and starts none.
		$again = self::run_all( 'queue' );
		$this->assertSame( 0, end( $again )['counts']['started'] );
		$this->assertSame( 3, end( $again )['counts']['already_running'] );
	}

	/**
	 * Batches of ten sites: fifteen sites take two requests; each batch switches to ten sites at
	 * most and returns to the current site.
	 */
	public function test_refresh_walks_ten_sites_per_batch() {
		for ( $i = 1; $i <= 12; $i++ ) {
			self::factory()->blog->create( array( 'path' => '/example-batch-' . $i . '/' ) );
		}
		$this->assertSame( 15, Network_Report::site_count() );

		$switches = 0;
		add_action(
			'switch_blog',
			static function ( $new_blog, $old_blog, $context = 'switch' ) use ( &$switches ) {
				if ( 'switch' === $context ) {
					++$switches;
				}
			},
			10,
			3
		);

		$first = Network_Report::run_batch( 'refresh', 0 );
		$this->assertSame( 10, $first['processed'] );
		$this->assertSame( 10, $first['next_offset'] );
		$this->assertSame( 15, $first['total'] );
		$this->assertFalse( $first['done'] );
		$this->assertLessThanOrEqual( 10, $switches );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertCount( 10, Network_Report::rows() );
		$this->assertSame( 10, Network_Report::cached()['next_offset'], 'A stopped refresh can be continued.' );

		$second = Network_Report::run_batch( 'refresh', 10 );
		$this->assertSame( 5, $second['processed'] );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 15, Network_Report::rows() );
		$this->assertNull( Network_Report::cached()['next_offset'] );

		// A new refresh starts a new report.
		Network_Report::run_batch( 'refresh', 0 );
		$this->assertCount( 10, Network_Report::rows() );
	}

	/**
	 * U5: deleting site 3 drops its three tables with it.
	 */
	public function test_wp_delete_site_drops_the_sites_tables() {
		global $wpdb;

		switch_to_blog( self::$site3 );
		Installer::install();
		$names = array();
		foreach ( Installer::TABLES as $table ) {
			$names[] = Installer::table_name( $table );
			$this->assertTrue( self::table_is_readable( Installer::table_name( $table ) ) );
		}
		restore_current_blog();

		$filtered = apply_filters( 'wpmu_drop_tables', array(), self::$site3 );
		foreach ( $names as $name ) {
			$this->assertContains( $name, $filtered );
		}
		$this->assertSame( $wpdb->get_blog_prefix( self::$site3 ) . 'softglaze_pdft_documents', $names[0] );

		wp_delete_site( self::$site3 );

		foreach ( $names as $name ) {
			$this->assertFalse( self::table_is_readable( $name ), $name . ' is gone' );
		}
		$left = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->get_blog_prefix( self::$site3 ) . 'softglaze_pdft_' ) . '%' ) );
		$this->assertSame( array(), $left );

		// The other sites keep theirs.
		$this->assertTrue( self::table_is_readable( $wpdb->base_prefix . 'softglaze_pdft_documents' ) );
		$this->assertTrue( self::table_is_readable( $wpdb->get_blog_prefix( self::$site2 ) . 'softglaze_pdft_documents' ) );
	}

	/**
	 * A deleted site leaves the cached report.
	 */
	public function test_deleted_site_leaves_the_cached_report() {
		self::run_all( 'refresh' );
		$this->assertArrayHasKey( self::$site3, Network_Report::rows() );

		wp_delete_site( self::$site3 );

		$this->assertArrayNotHasKey( self::$site3, Network_Report::rows() );
		$this->assertCount( 2, Network_Report::rows() );
	}

	/**
	 * Paging at 100 sites; the totals row covers every site of the report.
	 */
	public function test_paging_at_one_hundred_sites_and_totals_over_all() {
		$rows = array();
		for ( $i = 1; $i <= 150; $i++ ) {
			$rows[ 1000 + $i ] = array(
				'site_id'            => 1000 + $i,
				'name'               => 'Example Site ' . $i,
				'url'                => 'https://example.org/site-' . $i . '/',
				'admin_url'          => 'https://example.org/site-' . $i . '/wp-admin/upload.php?page=softglaze-pdft',
				'set_up'             => true,
				'found'              => 2,
				'analysed'           => 1,
				'untagged'           => 1,
				'likely_scanned'     => 0,
				'missing_title'      => 0,
				'missing_language'   => 0,
				'forms'              => 0,
				'fix'                => 1,
				'probably_exempt'    => 0,
				'archive_candidate'  => 0,
				'undecided'          => 1,
				'decided'            => 1,
				'documents'          => 2,
				'decided_percent'    => 50,
				'last_full_scan_gmt' => '',
				'scan_state'         => 'idle',
				'checked_gmt'        => '2026-11-22 10:00:00',
			);
		}
		set_site_transient(
			Network_Report::CACHE,
			array(
				'rows'         => $rows,
				'started_gmt'  => '2026-11-22 10:00:00',
				'finished_gmt' => '2026-11-22 10:00:05',
				'next_offset'  => null,
				'total'        => 150,
			),
			12 * HOUR_IN_SECONDS
		);

		$page1 = self::xpath( self::render() );
		$this->assertSame( 100, $page1->query( '//table/tbody/tr' )->length );
		$this->assertStringContainsString( 'Example Site 1', $page1->query( '//table/tbody/tr[1]' )->item( 0 )->textContent );

		$page2 = self::xpath( self::render( array( 'paged' => '2' ) ) );
		$this->assertSame( 50, $page2->query( '//table/tbody/tr' )->length );
		$this->assertStringContainsString( 'Example Site 101', $page2->query( '//table/tbody/tr[1]' )->item( 0 )->textContent );

		foreach ( array( $page1, $page2 ) as $page ) {
			$cells = array();
			foreach ( $page->query( '//table/tfoot/tr/*' ) as $cell ) {
				$cells[] = trim( $cell->textContent );
			}
			$this->assertSame( '300', $cells[1], 'Totals cover all 150 sites on every page.' );
		}

		// An out-of-range or invalid page is read-only view state: it falls back to the nearest page.
		$this->assertSame( 50, self::xpath( self::render( array( 'paged' => '99' ) ) )->query( '//table/tbody/tr' )->length );
		$this->assertSame( 100, self::xpath( self::render( array( 'paged' => 'x' ) ) )->query( '//table/tbody/tr' )->length );
	}

	/**
	 * While a refresh is stopped, "Sites in the network" and the progress
	 * bar show the sites there are now; the sentence about the stopped refresh keeps its own count.
	 */
	public function test_stopped_refresh_keeps_the_live_site_count() {
		set_site_transient(
			Network_Report::CACHE,
			array(
				'rows'         => array(),
				'started_gmt'  => '2026-11-22 10:00:00',
				'finished_gmt' => '',
				'next_offset'  => 10,
				'total'        => 40,
			),
			12 * HOUR_IN_SECONDS
		);
		$live = Network_Report::site_count();
		$this->assertLessThan( 40, $live );

		$html  = self::render();
		$xpath = self::xpath( $html );
		$this->assertStringContainsString( 'The last refresh stopped after 10 of 40 sites.', $html );
		$sites = $xpath->query( '//dt[normalize-space(.)="Sites in the network"]/following-sibling::dd[1]' );
		$this->assertSame( 1, $sites->length );
		$this->assertSame( (string) $live, trim( $sites->item( 0 )->textContent ) );
		$this->assertSame( (string) $live, $xpath->query( '//*[@role="progressbar"]' )->item( 0 )->getAttribute( 'aria-valuemax' ) );
	}

	/**
	 * S5: a site name is printed as text on the screen and guarded in the CSV.
	 */
	public function test_site_names_are_escaped_and_guarded() {
		switch_to_blog( self::$site2 );
		update_option( 'blogname', '=HYPERLINK("http://example.invalid")<script>alert(1)</script>' );
		restore_current_blog();
		self::run_all( 'refresh' );

		$html = self::render();
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );

		$out = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test writes a memory stream.
		Network_Report::stream_csv( $out, false );
		rewind( $out );
		$rows = self::parse_csv( (string) stream_get_contents( $out ) );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test writes a memory stream.
		$this->assertSame( "'=HYPERLINK(\"http://example.invalid\")<script>alert(1)</script>", $rows[2][1] );
	}

	/**
	 * F9: the CSV matches the screen: one row per site in the same order, then the totals row.
	 */
	public function test_network_csv_matches_the_screen() {
		self::seed_two_sites();
		self::run_all( 'refresh' );
		$rows = Network_Report::rows();

		$out = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test writes a memory stream.
		$written = Network_Report::stream_csv( $out, true );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test writes a memory stream.

		$this->assertSame( "\xEF\xBB\xBF", substr( $csv, 0, 3 ) );
		$lines = self::parse_csv( $csv );
		$this->assertSame( 4, $written, 'Three sites and the totals row.' );
		$this->assertSame( array_keys( Network_Report::csv_columns() ), $lines[0] );
		$this->assertCount( 5, $lines );

		$header = array_flip( $lines[0] );
		$order  = array();
		foreach ( array_slice( $lines, 1, 3 ) as $line ) {
			$order[] = (int) $line[ $header['site_id'] ];
		}
		$this->assertSame( array( 1, self::$site2, self::$site3 ), $order );

		$this->assertSame( (string) $rows[1]['found'], $lines[1][ $header['pdfs_found'] ] );
		$this->assertSame( (string) $rows[ self::$site2 ]['archive_candidate'], $lines[2][ $header['archive_candidates'] ] );
		$this->assertSame( 'no', $lines[3][ $header['set_up'] ] );
		$this->assertSame( '', $lines[3][ $header['pdfs_found'] ], 'A site that is not set up has no numbers.' );

		$totals = Network_Report::totals( $rows );
		$this->assertSame( '', $lines[4][ $header['site_id'] ] );
		$this->assertSame( (string) $totals['found'], $lines[4][ $header['pdfs_found'] ] );
		$this->assertSame( (string) $totals['decided_percent'], $lines[4][ $header['decided_percent'] ] );

		// The screen's totals row shows the same number.
		$screen = self::xpath( self::render() );
		$this->assertSame( (string) $totals['found'], trim( $screen->query( '//table/tfoot/tr/*[2]' )->item( 0 )->textContent ) );
	}

	/**
	 * S1, S12, S15: the REST route exists only when network-activated, has a real permission
	 * callback, and only a user with manage_network_options gets through.
	 */
	public function test_rest_route_needs_network_activation_and_manage_network_options() {
		global $wp_rest_server;

		update_site_option( 'active_sitewide_plugins', array() );
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->assertArrayNotHasKey( '/softglaze-pdft/v1/network', $wp_rest_server->get_routes( 'softglaze-pdft/v1' ), 'Not network-activated: no route.' );

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$routes = $wp_rest_server->get_routes( 'softglaze-pdft/v1' );
		$this->assertArrayHasKey( '/softglaze-pdft/v1/network', $routes );
		foreach ( $routes['/softglaze-pdft/v1/network'] as $endpoint ) {
			$this->assertIsCallable( $endpoint['permission_callback'] );
			$this->assertNotSame( '__return_true', $endpoint['permission_callback'] );
		}

		$post = static function () {
			$request = new WP_REST_Request( 'POST', '/softglaze-pdft/v1/network' );
			$request->set_param( 'task', 'refresh' );
			$request->set_param( 'offset', 0 );
			return rest_do_request( $request );
		};

		wp_set_current_user( 0 );
		$this->assertSame( 401, $post()->get_status(), 'Anonymous.' );

		$site_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $site_admin );
		$this->assertFalse( is_super_admin( $site_admin ) );
		$this->assertSame( 403, $post()->get_status(), 'A site administrator is not a network administrator.' );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $post()->get_status(), 'Editor.' );
		$this->assertFalse( get_site_transient( Network_Report::CACHE ), 'Nothing was refreshed.' );

		// A site 2 administrator calling through site 2 is refused too (S15).
		$site2_admin = self::factory()->user->create();
		add_user_to_blog( self::$site2, $site2_admin, 'administrator' );
		switch_to_blog( self::$site2 );
		wp_set_current_user( $site2_admin );
		$this->assertSame( 403, $post()->get_status(), 'Site 2 administrator.' );
		restore_current_blog();

		wp_set_current_user( self::super_admin() );
		$response = $post();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['done'] );
		$this->assertSame( 3, $data['processed'] );
		$this->assertCount( 3, Network_Report::rows() );

		$bad = new WP_REST_Request( 'POST', '/softglaze-pdft/v1/network' );
		$bad->set_param( 'task', 'delete' );
		$this->assertSame( 400, rest_do_request( $bad )->get_status(), 'Unknown task.' );

		$get = rest_do_request( new WP_REST_Request( 'GET', '/softglaze-pdft/v1/network' ) );
		$this->assertSame( 200, $get->get_status() );
		$this->assertSame( 3, $get->get_data()['totals']['sites'] );
	}

	/**
	 * Records the HTTP status wp_die() was called with.
	 */
	private function track_die_status() {
		$GLOBALS['softglaze_pdft_last_die_status'] = null;
		add_filter(
			'wp_die_handler',
			static function ( $handler ) {
				return static function ( $message, $title, $args ) use ( $handler ) {
					$status = 500;
					if ( is_int( $args ) ) {
						$status = $args;
					} elseif ( is_array( $args ) && isset( $args['response'] ) ) {
						$status = (int) $args['response'];
					}
					$GLOBALS['softglaze_pdft_last_die_status'] = $status;
					call_user_func( $handler, $message, $title, $args );
				};
			},
			20
		);
	}

	/**
	 * Runs a handler; returns the wp_die() status, or its result.
	 *
	 * @param callable $handler Handler.
	 * @return array{died: int|null, result: mixed}
	 */
	private static function attempt( $handler ) {
		try {
			return array(
				'died'   => null,
				'result' => call_user_func( $handler ),
			);
		} catch ( WPDieException $e ) {
			return array(
				'died'   => (int) $GLOBALS['softglaze_pdft_last_die_status'],
				'result' => null,
			);
		}
	}

	/**
	 * Fills the request globals of the no-JavaScript batch form.
	 *
	 * @param string      $method GET or POST.
	 * @param string      $task   Task.
	 * @param string|null $nonce  Nonce or null.
	 * @return void
	 */
	private static function batch_form( $method, $task, $nonce ) {
		$_SERVER['REQUEST_METHOD']        = $method;
		$_POST['softglaze_pdft_task']     = $task;
		$_REQUEST['softglaze_pdft_task']  = $task;
		$_POST['softglaze_pdft_offset']   = '0';
		$_REQUEST['softglaze_pdft_offset'] = '0';
		unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		if ( null !== $nonce ) {
			$_POST['_wpnonce']    = $nonce;
			$_REQUEST['_wpnonce'] = $nonce;
		}
	}

	/**
	 * S1-S3: the network forms post to admin-post with POST, a nonce and manage_network_options;
	 * the CSV link needs its nonce and the same capability.
	 */
	public function test_admin_post_handlers_need_nonce_and_manage_network_options() {
		$this->track_die_status();
		$super = get_current_user_id();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		self::batch_form( 'GET', 'refresh', wp_create_nonce( Network_Screen::NONCE ) );
		$this->assertSame( 405, self::attempt( array( Network_Screen::class, 'process_batch_request' ) )['died'], 'GET is refused.' );

		self::batch_form( 'POST', 'refresh', null );
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_batch_request' ) )['died'], 'No nonce.' );

		self::batch_form( 'POST', 'refresh', wp_create_nonce( 'softglaze_pdft_scan' ) );
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_batch_request' ) )['died'], 'Another form\'s nonce.' );

		wp_set_current_user( $admin );
		self::batch_form( 'POST', 'refresh', wp_create_nonce( Network_Screen::NONCE ) );
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_batch_request' ) )['died'], 'A site administrator.' );
		$this->assertFalse( get_site_transient( Network_Report::CACHE ) );

		wp_set_current_user( $super );
		self::batch_form( 'POST', 'wipe', wp_create_nonce( Network_Screen::NONCE ) );
		$this->assertSame( 400, self::attempt( array( Network_Screen::class, 'process_batch_request' ) )['died'], 'Unknown task.' );

		self::batch_form( 'POST', 'refresh', wp_create_nonce( Network_Screen::NONCE ) );
		$done = self::attempt( array( Network_Screen::class, 'process_batch_request' ) );
		$this->assertNull( $done['died'] );
		$this->assertStringStartsWith( network_admin_url( 'sites.php?page=softglaze-pdft-network' ), $done['result'] );
		$this->assertStringContainsString( 'softglaze_pdft_notice=refresh_done', $done['result'] );
		$this->assertCount( 3, Network_Report::rows() );

		// The CSV: nonce first, then the capability.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_csv_request' ) )['died'], 'CSV without nonce.' );
		wp_set_current_user( $admin );
		$_GET['_wpnonce']     = wp_create_nonce( Network_Screen::CSV_NONCE );
		$_REQUEST['_wpnonce'] = $_GET['_wpnonce'];
		$this->assertSame( 403, self::attempt( array( Network_Screen::class, 'process_csv_request' ) )['died'], 'CSV for a site administrator.' );
		wp_set_current_user( $super );
		$_GET['_wpnonce']     = wp_create_nonce( Network_Screen::CSV_NONCE );
		$_REQUEST['_wpnonce'] = $_GET['_wpnonce'];
		$csv = self::attempt( array( Network_Screen::class, 'process_csv_request' ) );
		$this->assertNull( $csv['died'] );
		$this->assertMatchesRegularExpression( '/^softglaze-pdft-network-[a-z0-9.-]+-\d{4}-\d{2}-\d{2}\.csv$/', $csv['result']['filename'] );
	}

	/**
	 * The menu page and its assets: added under Sites with manage_network_options, and the stored
	 * hook suffix is what admin_enqueue_scripts is compared with.
	 */
	public function test_menu_and_assets_use_the_stored_hook_suffix() {
		global $wp_styles, $wp_scripts;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		// The network admin's menu gives sites.php the hook name "sites" (wp-admin/includes/menu.php).
		$GLOBALS['admin_page_hooks']['sites.php'] = 'sites'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for the network admin menu.
		$screen                                   = new Network_Screen();
		$screen->add_page();
		unset( $GLOBALS['admin_page_hooks']['sites.php'] );
		$this->assertSame( 'sites_page_softglaze-pdft-network', $screen->hook_suffix() );

		$wp_styles  = null;
		$wp_scripts = null;
		$screen->enqueue_assets( 'index.php' );
		$this->assertFalse( wp_style_is( 'softglaze-pdft-admin', 'enqueued' ) );
		$screen->enqueue_assets( 'media_page_softglaze-pdft' );
		$this->assertFalse( wp_style_is( 'softglaze-pdft-admin', 'enqueued' ), 'The per-site screen is not this one.' );

		$screen->enqueue_assets( 'sites_page_softglaze-pdft-network' );
		$this->assertTrue( wp_style_is( 'softglaze-pdft-admin', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'softglaze-pdft-admin', 'enqueued' ) );
		$inline = implode( '', (array) wp_scripts()->get_data( 'softglaze-pdft-admin', 'before' ) );
		$this->assertStringContainsString( 'window.softglazePdftNetwork', $inline );
		$this->assertStringContainsString( 'softglaze-pdft\/v1\/network', $inline );
		$wp_styles  = null;
		$wp_scripts = null;
	}

	/**
	 * F9: with the plugin active on one site only, there is no network screen, route or handler,
	 * and that site's own screen still works.
	 */
	public function test_without_network_activation_only_the_site_screens_exist() {
		update_site_option( 'active_sitewide_plugins', array() );
		$this->assertFalse( Network_Report::available() );
		$this->assertFalse( Network_Report::can_manage() );

		$before = has_action( 'network_admin_menu' );
		( new Network_Screen() )->register();
		$this->assertSame( $before, has_action( 'network_admin_menu' ) );
		$this->assertFalse( has_action( 'admin_post_' . Network_Screen::ACTION ) );
		$this->assertFalse( has_action( 'admin_post_' . Network_Screen::CSV_ACTION ) );

		$_GET = array( 'page' => 'softglaze-pdft' );
		ob_start();
		( new SoftGlaze\PdfTriage\Admin\Overview_Screen() )->render();
		$this->assertStringContainsString( 'softglaze-pdft-scan', (string) ob_get_clean() );

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		$this->assertTrue( Network_Report::available() );
		( new Network_Screen() )->register();
		$this->assertNotFalse( has_action( 'admin_post_' . Network_Screen::ACTION ) );
		$this->assertNotFalse( has_action( 'admin_post_' . Network_Screen::CSV_ACTION ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_' . Network_Screen::ACTION ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_' . Network_Screen::CSV_ACTION ) );
	}

	/**
	 * Section 14: `wp softglaze-pdft network-report` as a table and as CSV.
	 */
	public function test_cli_network_report() {
		self::seed_two_sites();
		WP_CLI::reset();

		( new Command() )->network_report( array(), array() );
		$tables = array_values(
			array_filter(
				WP_CLI::$log,
				static function ( $entry ) {
					return 'format_items' === $entry[0];
				}
			)
		);
		$this->assertCount( 1, $tables );
		$this->assertSame( 'table', $tables[0][1]['format'] );
		$items = $tables[0][1]['items'];
		$this->assertCount( 4, $items, 'Three sites and the totals row.' );
		$this->assertSame( array( '1', (string) self::$site2, (string) self::$site3, '' ), array_map( 'strval', array_column( $items, 'site_id' ) ) );
		$rows = Network_Report::rows();
		$this->assertSame( (string) $rows[1]['found'], (string) $items[0]['pdfs_found'] );
		$this->assertSame( (string) Network_Report::totals( $rows )['found'], (string) $items[3]['pdfs_found'] );

		WP_CLI::reset();
		ob_start();
		( new Command() )->network_report( array(), array( 'format' => 'csv' ) );
		$lines = self::parse_csv( (string) ob_get_clean() );
		$this->assertCount( 5, $lines );
		$this->assertSame( array_keys( Network_Report::csv_columns() ), $lines[0] );

		WP_CLI::reset();
		try {
			( new Command() )->network_report( array(), array( 'format' => 'yaml' ) );
			$this->fail( 'An unknown format is refused.' );
		} catch ( WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( '--format', $e->getMessage() );
		}

		update_site_option( 'active_sitewide_plugins', array() );
		try {
			( new Command() )->network_report( array(), array() );
			$this->fail( 'Without network activation the command stops.' );
		} catch ( WP_CLI\ExitException $e ) {
			$this->assertStringContainsString( 'network-activated', $e->getMessage() );
		}
	}
}
