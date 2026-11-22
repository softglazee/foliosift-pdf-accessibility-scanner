<?php
/**
 * Usage rows and "active" use, the discovery phase of the runner, the example-site scenario,
 * and S13 for discovery and scanning.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Link_Discovery;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Url_Mapper;
use SoftGlaze\PdfTriage\Usage_Repository;

/**
 * Usage rows follow saves, status changes, trash and deletion; a full scan removes the rows
 * it did not see.
 */
class UsageTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * The fake time the runner reads, in seconds (later than any real write in the test).
	 *
	 * @var float
	 */
	private $now = 1800000000.0;

	/**
	 * URLs any code tried to fetch during the test.
	 *
	 * @var string[]
	 */
	private $http_calls = array();

	/**
	 * Clean state and the outbound recorder.
	 */
	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_lock' );
		delete_option( 'softglaze_pdft_settings' );
		$this->http_calls = array();
		add_filter( 'pre_http_request', array( $this, 'record_http' ), 1, 3 );
	}

	/**
	 * Removes the files and fails the test if anything was fetched.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'record_http' ), 1 );
		$this->remove_fixture_files();
		$this->assertSame( array(), $this->http_calls, 'Discovery and scanning must make no HTTP request.' );
		parent::tear_down();
	}

	/**
	 * Records and refuses an outbound request (S13).
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return WP_Error
	 */
	public function record_http( $pre, $args, $url ) {
		$this->http_calls[] = $url;
		return new WP_Error( 'softglaze_pdft_test_blocked', 'Outbound request blocked by the test.' );
	}

	/**
	 * A runner on the fake clock.
	 *
	 * @return Queue_Runner
	 */
	private function runner() {
		return new Queue_Runner(
			null,
			function () {
				return $this->now;
			}
		);
	}

	/**
	 * Runs a full scan to the end through WP-CLI ticks.
	 *
	 * @return array<string, mixed> Final state.
	 */
	private function full_scan() {
		$runner = $this->runner();
		$this->assertSame( 'started', $runner->start( 1 )['result'] );
		$ticks = 0;
		do {
			$outcome = $runner->tick( 'cli' );
			++$ticks;
			$this->assertLessThan( 30, $ticks, 'the scan ends' );
		} while ( 'idle' !== $outcome['state']['phase'] );
		return $outcome['state'];
	}

	/**
	 * A published page linking a URL.
	 *
	 * @param string $url    Link target.
	 * @param array  $extra  More post fields.
	 * @return int Page ID.
	 */
	private function page_linking( $url, array $extra = array() ) {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:paragraph --><p><a href="' . esc_url( $url ) . '">Read the file</a></p><!-- /wp:paragraph -->',
				),
				$extra
			)
		);
	}

	/**
	 * One document's usage counters.
	 *
	 * @param int $document Document ID.
	 * @return array{0: string, 1: string} usage_active, usage_total.
	 */
	private static function usage( $document ) {
		$row = self::row( $document );
		return array( $row['usage_active'], $row['usage_total'] );
	}

	/**
	 * Saving a page records its links at once; removing a link removes its row on save.
	 */
	public function test_save_records_and_removes_links() {
		$one  = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/usage/one.pdf' );
		$two  = $this->import_file( self::fixture( 'untagged-en.pdf' ), 'softglaze-pdft-tests/usage/two.pdf' );
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<a href="' . wp_get_attachment_url( $one['attachment'] ) . '">One</a> <a href="' . wp_get_attachment_url( $two['attachment'] ) . '">Two</a>',
			)
		);
		$this->assertSame( array( '1', '1' ), self::usage( $one['document'] ) );
		$this->assertSame( array( '1', '1' ), self::usage( $two['document'] ) );

		$rows = ( new Usage_Repository() )->rows_for_object( 'post', $page );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'content', 'page', 'publish', '0' ), array( $rows[0]['context'], $rows[0]['post_type'], $rows[0]['post_status'], $rows[0]['in_archive_area'] ) );
		$this->assertSame( $rows[0]['first_seen_gmt'], $rows[0]['last_seen_gmt'] );

		wp_update_post(
			array(
				'ID'           => $page,
				'post_content' => '<a href="' . wp_get_attachment_url( $one['attachment'] ) . '">One</a>',
			)
		);
		$this->assertSame( array( '1', '1' ), self::usage( $one['document'] ) );
		$this->assertSame( array( '0', '0' ), self::usage( $two['document'] ), 'the removed link is gone on save' );
		$this->assertCount( 1, ( new Usage_Repository() )->rows_for_object( 'post', $page ) );
	}

	/**
	 * Unpublishing a page lowers usage_active on save; usage_total stays. Publishing again
	 * raises it.
	 */
	public function test_unpublishing_lowers_usage_active() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/usage/permit.pdf' );
		$url  = wp_get_attachment_url( $file['attachment'] );
		$page = $this->page_linking( $url );
		$this->page_linking( $url );
		$this->assertSame( array( '2', '2' ), self::usage( $file['document'] ) );

		wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array( '1', '2' ), self::usage( $file['document'] ) );
		$this->assertSame( 'draft', ( new Usage_Repository() )->rows_for_object( 'post', $page )[0]['post_status'] );

		wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'private',
			)
		);
		$this->assertSame( array( '1', '2' ), self::usage( $file['document'] ), 'private is not published' );

		wp_publish_post( $page );
		$this->assertSame( array( '2', '2' ), self::usage( $file['document'] ) );
	}

	/**
	 * Trashing a page removes its rows; deleting another removes its rows too.
	 */
	public function test_trashing_and_deleting_remove_rows() {
		$file  = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/usage/notice.pdf' );
		$url   = wp_get_attachment_url( $file['attachment'] );
		$one   = $this->page_linking( $url );
		$two   = $this->page_linking( $url );
		$three = $this->page_linking( $url );
		$this->assertSame( array( '3', '3' ), self::usage( $file['document'] ) );

		wp_trash_post( $one );
		$this->assertSame( array(), ( new Usage_Repository() )->rows_for_object( 'post', $one ) );
		$this->assertSame( array( '2', '2' ), self::usage( $file['document'] ) );

		wp_delete_post( $two, true );
		$this->assertSame( array(), ( new Usage_Repository() )->rows_for_object( 'post', $two ) );
		$this->assertSame( array( '1', '1' ), self::usage( $file['document'] ) );

		wp_untrash_post( $one );
		$this->assertSame( array( '1', '2' ), self::usage( $file['document'] ), 'restored as a draft (WordPress 5.6+)' );
		$this->assertNotEmpty( ( new Usage_Repository() )->rows_for_object( 'post', $three ) );
	}

	/**
	 * Revisions and autosaves are never read.
	 */
	public function test_revisions_and_autosaves_are_skipped() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/usage/rev.pdf' );
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$revision = _wp_put_post_revision(
			array(
				'ID'           => $page,
				'post_title'   => 'Revision',
				'post_content' => '<a href="' . wp_get_attachment_url( $file['attachment'] ) . '">x</a>',
			)
		);
		$this->assertIsInt( $revision );
		$autosave = _wp_put_post_revision(
			array(
				'ID'           => $page,
				'post_title'   => 'Autosave',
				'post_content' => '<a href="' . wp_get_attachment_url( $file['attachment'] ) . '">x</a>',
			),
			true
		);
		$this->assertIsInt( $autosave );

		$this->assertSame( array( '0', '0' ), self::usage( $file['document'] ) );
		( new Link_Discovery() )->run( gmdate( 'Y-m-d H:i:s', (int) $this->now ) );
		$this->assertSame( array( '0', '0' ), self::usage( $file['document'] ), 'the full pass skips them too' );
	}

	/**
	 * A page under an archive-area prefix is in_archive_area and not active.
	 */
	public function test_archive_area_pages_are_not_active() {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'softglaze_pdft_settings', array( 'archive_prefixes' => array( '/archive/' ) ) );
		$file    = $this->import_file( self::fixture( 'untagged-en.pdf' ), 'softglaze-pdft-tests/usage/old-minutes.pdf' );
		$archive = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'archive',
			)
		);
		$page    = $this->page_linking(
			wp_get_attachment_url( $file['attachment'] ),
			array(
				'post_parent' => $archive,
				'post_name'   => 'example-archive',
			)
		);
		$this->assertStringContainsString( '/archive/example-archive/', get_permalink( $page ) );

		$rows = ( new Usage_Repository() )->rows_for_object( 'post', $page );
		$this->assertSame( '1', $rows[0]['in_archive_area'] );
		$this->assertSame( array( '0', '1' ), self::usage( $file['document'] ) );
		$this->assertTrue( Link_Discovery::in_archive_area( home_url( '/Archive/x/' ) ), 'compared without case' );
		$this->assertFalse( Link_Discovery::in_archive_area( home_url( '/archived/x/' ) ) );
	}

	/**
	 * At `finishing`, a full scan removes the usage rows it did not see in this run, and only
	 * those; the documents' counters follow.
	 */
	public function test_finishing_removes_stale_rows() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/usage/stale.pdf' );
		$url  = wp_get_attachment_url( $file['attachment'] );
		$keep = $this->page_linking( $url );
		$gone = $this->page_linking( $url );
		$this->assertSame( array( '2', '2' ), self::usage( $file['document'] ) );

		// The page disappears without any hook of ours running, as a direct database edit or another tool would do it.
		remove_action( 'deleted_post', array( Link_Discovery::class, 'on_deleted_post' ) );
		wp_delete_post( $gone, true );
		add_action( 'deleted_post', array( Link_Discovery::class, 'on_deleted_post' ), 10, 2 );
		$this->assertCount( 1, ( new Usage_Repository() )->rows_for_object( 'post', $gone ), 'stale row still there before the scan' );

		$state = $this->full_scan();
		$this->assertSame( array(), ( new Usage_Repository() )->rows_for_object( 'post', $gone ), 'removed at finishing' );
		$this->assertCount( 1, ( new Usage_Repository() )->rows_for_object( 'post', $keep ), 'the row seen in this run stays' );
		$this->assertSame( array( '1', '1' ), self::usage( $file['document'] ) );
		$this->assertSame( 1, $state['counts']['stale'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', (int) $this->now ), ( new Usage_Repository() )->rows_for_object( 'post', $keep )[0]['last_seen_gmt'] );
	}

	/**
	 * The discovery phase runs in units of 50 posts with the cursor saved after each unit, then
	 * moves on to analysis; linked files inside uploads are analysed in the same run.
	 */
	public function test_discovery_phase_in_units_with_a_saved_cursor() {
		$this->set_permalink_structure( '/%postname%/' );
		// With a prefix set, every page's permalink is read; the clock moves with each one, as real time would.
		update_option( 'softglaze_pdft_settings', array( 'archive_prefixes' => array( '/no-such-area/' ) ) );
		$files = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$files[] = $this->import_file( self::fixture( 'smoke.pdf' ), 'softglaze-pdft-tests/units/smoke-' . $i . '.pdf' );
		}
		$plain = wp_upload_dir()['basedir'] . '/softglaze-pdft-tests/units/ftp.pdf';
		$this->assertTrue( copy( self::fixture( 'untagged-en.pdf' ), $plain ) );
		$this->remember_file( $plain );

		self::remove_discovery_hooks();
		$pages = array();
		for ( $i = 1; $i <= 120; $i++ ) {
			$target  = 120 === $i ? wp_upload_dir()['baseurl'] . '/softglaze-pdft-tests/units/ftp.pdf' : wp_get_attachment_url( $files[ $i % 3 ]['attachment'] );
			$pages[] = $this->page_linking( $target );
		}
		self::add_discovery_hooks();
		$this->assertSame( array( '0', '0' ), self::usage( $files[0]['document'] ), 'nothing recorded before the scan' );

		$runner = $this->runner();
		$runner->start( 1 );
		$runner->tick( 'cli' );
		$this->assertSame( 'discover_links', Queue_Runner::get_state()['phase'] );

		add_filter(
			'softglaze_pdft_batch_time_budget',
			static function () {
				return 1.0;
			}
		);
		add_filter(
			'page_link',
			function ( $link ) {
				$this->now += 0.05;
				return $link;
			}
		);

		$runner->tick( 'rest' );
		$state  = Queue_Runner::get_state();
		$cursor = $state['cursor']['post'];
		$this->assertSame( array( 'discover_links', 'posts' ), array( $state['phase'], $state['step'] ) );
		$this->assertGreaterThan( $pages[0], $cursor );
		$this->assertLessThan( $pages[119], $cursor, 'the tick stopped after one unit of 50 posts' );
		$usage = new Usage_Repository();
		foreach ( $pages as $page ) {
			$this->assertCount( $page <= $cursor ? 1 : 0, $usage->rows_for_object( 'post', $page ), 'page ' . $page . ' against cursor ' . $cursor );
		}

		$ticks = 1;
		while ( 'discover_links' === $state['phase'] ) {
			$runner->tick( 'rest' );
			$state = Queue_Runner::get_state();
			++$ticks;
			$this->assertLessThan( 20, $ticks );
		}
		$this->assertSame( 'analyse', $state['phase'] );
		$this->assertGreaterThanOrEqual( 3, $ticks, '120 posts are three units of 50' );
		$this->assertGreaterThanOrEqual( 120, $state['counts']['items'] );
		$this->assertSame( 120, $state['counts']['links'] );
		$this->assertSame( array( '40', '40' ), self::usage( $files[1]['document'] ) );

		do {
			$outcome = $runner->tick( 'cli' );
		} while ( 'idle' !== $outcome['state']['phase'] );

		$linked = ( new Repository() )->get_by_url_hash( ( new Url_Mapper() )->map( wp_upload_dir()['baseurl'] . '/softglaze-pdft-tests/units/ftp.pdf' )['url_hash'] );
		$this->assertSame( array( 'linked_local', 'analysed', '1', '1' ), array( $linked['source'], $linked['scan_status'], $linked['usage_active'], $linked['usage_total'] ) );
	}

	/**
	 * Removes every incremental hook of Link_Discovery, so only a scan records usage.
	 *
	 * @return void
	 */
	private static function remove_discovery_hooks() {
		foreach ( Link_Discovery::HOOKS as $hook ) {
			remove_action( $hook[0], array( Link_Discovery::class, $hook[1] ), $hook[2] );
		}
	}

	/**
	 * Hooks them again, as Link_Discovery::register_hooks() does.
	 *
	 * @return void
	 */
	private static function add_discovery_hooks() {
		foreach ( Link_Discovery::HOOKS as $hook ) {
			add_action( $hook[0], array( Link_Discovery::class, $hook[1] ), $hook[2], $hook[3] );
		}
	}

	/**
	 * The example-site pages end to end, through a full scan: one document per file,
	 * one usage row per page for every URL variant, usage_active counting only the published
	 * page and the menu and widget links, the archive page's files in the archive area, and the
	 * external file listed and never requested.
	 */
	public function test_section_2_5_scenario() {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'softglaze_pdft_settings', array( 'archive_prefixes' => array( '/archive/' ) ) );
		$names = array(
			'F01' => 'tagged-en.pdf',
			'F02' => 'untagged-en.pdf',
			'F04' => 'scanned-image.pdf',
			'F05' => 'mixed-partial.pdf',
			'F12' => 'many-pages.pdf',
			'F13' => 'lang-es.pdf',
			'F16' => 'xmp-title-only.pdf',
			'F18' => 'form-fields.pdf',
			'F21' => 'pdf-2-0.pdf',
		);
		$files = array();
		foreach ( $names as $id => $name ) {
			$files[ $id ] = $this->import_file( self::fixture( $name ), 'softglaze-pdft-tests/2019/05/' . $name );
		}
		$url  = static function ( $id ) use ( $files ) {
			return wp_get_attachment_url( $files[ $id ]['attachment'] );
		};
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$path = (string) wp_parse_url( $url( 'F01' ), PHP_URL_PATH );

		self::remove_discovery_hooks();
		$permits = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Example Permits',
				'post_content' => implode(
					"\n",
					array(
						'<a href="https://' . $host . $path . '">https</a>',
						'<a href="http://' . $host . $path . '">http</a>',
						'<a href="http://www.' . $host . $path . '">www</a>',
						'<a href="//' . $host . $path . '">protocol-relative</a>',
						'<a href="' . $path . '">root-relative</a>',
						'<a href="' . substr( $path, 0, -4 ) . '.PDF">upper case</a>',
						'<a href="' . $path . '?v=2">query</a>',
						'<a href="' . $path . '#page=3">fragment</a>',
						'<!-- wp:file {"href":"' . $url( 'F18' ) . '"} --><div class="wp-block-file"><a href="' . $url( 'F18' ) . '">Form</a></div><!-- /wp:file -->',
						'[pdf url="' . $url( 'F13' ) . '"]',
						'<object data="' . $url( 'F05' ) . '" type="application/pdf"></object>',
						'<a href="https://example.net/policy.pdf">Policy</a>',
					)
				),
			)
		);
		$archive = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'archive',
				'post_title'  => 'Archive',
			)
		);
		$old     = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_parent'  => $archive,
				'post_name'    => 'example-archive',
				'post_title'   => 'Example Archive',
				'post_content' => '<a href="' . $url( 'F02' ) . '">F02</a> <a href="' . $url( 'F04' ) . '">F04</a>',
			)
		);
		$draft   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Example Draft',
				'post_content' => '<a href="' . $url( 'F12' ) . '">F12</a>',
			)
		);
		$menu    = wp_create_nav_menu( 'Example Menu' );
		$item    = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Example PDF 2.0',
				'menu-item-url'    => $url( 'F21' ),
				'menu-item-status' => 'publish',
			)
		);
		update_option(
			'widget_block',
			array(
				9              => array( 'content' => '<!-- wp:paragraph --><p><a href="' . $url( 'F16' ) . '">XMP</a></p><!-- /wp:paragraph -->' ),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'wp_inactive_widgets' => array(),
				'sidebar-1'           => array( 'block-9' ),
				'array_version'       => 3,
			)
		);
		self::add_discovery_hooks();
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i', ( new Usage_Repository() )->table_name() ) ), 'only the scan records usage here' );

		$documents_before = count( $files );
		$this->full_scan();

		global $wpdb;
		$by_source = $wpdb->get_results( $wpdb->prepare( 'SELECT source, COUNT(*) AS n FROM %i GROUP BY source ORDER BY source', ( new Repository() )->table_name() ), ARRAY_A );
		$this->assertSame(
			array(
				array(
					'source' => 'external',
					'n'      => '1',
				),
				array(
					'source' => 'media',
					'n'      => (string) $documents_before,
				),
			),
			$by_source,
			'one document per file: no second row for any variant'
		);

		$usage = new Usage_Repository();
		$this->assertCount( 1, $usage->rows_for_document( $files['F01']['document'] ), 'eight variants, one usage row for the page' );
		$expect = array(
			'F01' => array( '1', '1' ),
			'F18' => array( '1', '1' ),
			'F13' => array( '1', '1' ),
			'F05' => array( '1', '1' ),
			'F02' => array( '0', '1' ),
			'F04' => array( '0', '1' ),
			'F12' => array( '0', '1' ),
			'F21' => array( '1', '1' ),
			'F16' => array( '1', '1' ),
		);
		foreach ( $expect as $id => $counts ) {
			$this->assertSame( $counts, self::usage( $files[ $id ]['document'] ), $id );
		}
		foreach ( array( 'F02', 'F04' ) as $id ) {
			$rows = $usage->rows_for_document( $files[ $id ]['document'] );
			$this->assertSame( array( (string) $old, '1' ), array( $rows[0]['object_id'], $rows[0]['in_archive_area'] ), $id );
		}
		$this->assertSame( (string) $permits, $usage->rows_for_document( $files['F18']['document'] )[0]['object_id'] );
		$this->assertSame( array( (string) $draft, 'draft' ), array( $usage->rows_for_document( $files['F12']['document'] )[0]['object_id'], $usage->rows_for_document( $files['F12']['document'] )[0]['post_status'] ) );
		$this->assertSame( array( 'menu_item', (string) $item ), array( $usage->rows_for_document( $files['F21']['document'] )[0]['object_type'], $usage->rows_for_document( $files['F21']['document'] )[0]['object_id'] ) );
		$this->assertSame( array( 'widget', '9' ), array( $usage->rows_for_document( $files['F16']['document'] )[0]['object_type'], $usage->rows_for_document( $files['F16']['document'] )[0]['object_id'] ) );

		$external = ( new Repository() )->get_by_url_hash( sha1( '//example.net/policy.pdf' ) );
		$this->assertSame( array( 'external', 'external', '1', '1', 'https://example.net/policy.pdf' ), array( $external['source'], $external['scan_status'], $external['usage_active'], $external['usage_total'], $external['url'] ) );

		Scan_Status::clear_totals();
		$totals = Scan_Status::totals();
		$this->assertSame( 1, $totals['sources']['external'] );
		$this->assertSame( 7, $totals['usage']['active'], 'F01, F05, F13, F18, F21, F16 and the external file' );
		$this->assertSame( 3, $totals['usage']['inactive_only'], 'F02, F04 (archive) and F12 (draft)' );
	}

	/**
	 * S13 for the incremental path as well: saving, trashing and menu and widget changes make
	 * no request (the recorder in tear_down() fails the test otherwise).
	 */
	public function test_incremental_updates_make_no_request() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/usage/quiet.pdf' );
		$page = $this->page_linking( 'https://example.net/elsewhere.pdf' );
		$this->page_linking( wp_get_attachment_url( $file['attachment'] ) );
		wp_trash_post( $page );
		update_option(
			'widget_block',
			array(
				3              => array( 'content' => '<a href="https://example.com/far.pdf">far</a>' ),
				'_multiwidget' => 1,
			)
		);
		$this->assertSame( array( '1', '1' ), self::usage( $file['document'] ) );
	}
}
