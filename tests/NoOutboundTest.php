<?php
/**
 * S13, no outbound request. A pre_http_request filter records every request the WordPress
 * HTTP API is asked to make and refuses it, while the plugin scans (discovery and analysis, with
 * a link to a PDF on another host), saves its settings, renders its screens, exports, refreshes the
 * network report and uninstalls.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\About_Screen;
use SoftGlaze\PdfTriage\Admin\Overview_Screen;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Network\Network_Report;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Uninstaller;

/**
 * Zero requests through the WordPress HTTP API.
 */
class NoOutboundTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Requests the plugin asked for.
	 *
	 * @var string[]
	 */
	private $requests = array();

	/**
	 * The recorder, an administrator, a clean state.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'record' ), 1, 3 );
		delete_option( Settings::OPTION );
		delete_option( Queue_Runner::STATE_OPTION );
		Queue_Runner::delete_lock();
		_set_cron_array( array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Removes the recorder and the files.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'record' ), 1 );
		$this->remove_fixture_files();
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::STATE_OPTION );
		_set_cron_array( array() );
		set_current_screen( 'front' );
		unset( $GLOBALS['title'] );
		parent::tear_down();
	}

	/**
	 * Records a request and refuses it.
	 *
	 * @param mixed  $response Preempted response.
	 * @param array  $args     Request arguments.
	 * @param string $url      URL.
	 * @return WP_Error
	 */
	public function record( $response, $args, $url ) {
		unset( $response, $args );
		$this->requests[] = $url;
		return new WP_Error( 'softglaze_pdft_test', 'Outbound request refused by the test.' );
	}

	/**
	 * A full scan with an external link, the settings save, every tab of the screen, the export
	 * and the uninstall ask for no request.
	 */
	public function test_no_request_anywhere() {
		$this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->import_file( self::fixture( 'untagged-en.pdf' ) );
		self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<a href="https://example.net/files/agenda.pdf">Agenda on another site</a> <a href="/wp-content/uploads/softglaze-pdft-tests/tagged-en.pdf">Ours</a>',
			)
		);

		update_option(
			Settings::OPTION,
			array(
				'rule_profile'     => 'us_title2_large',
				'also_local_hosts' => "old.example.org\nexample.com",
				'archive_prefixes' => '/archive/',
			)
		);

		$runner = new Queue_Runner();
		$runner->start( get_current_user_id() );
		for ( $i = 0; $i < 50 && 'idle' !== Queue_Runner::get_state()['phase']; $i++ ) {
			$runner->tick( 'cli' );
		}
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
		$external = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT scan_status, file_size FROM %i WHERE source = %s', ( new Repository() )->table_name(), 'external' ), ARRAY_A );
		$this->assertSame( 'external', $external['scan_status'], 'the PDF on another host is listed' );
		$this->assertNull( $external['file_size'], 'and never fetched' );

		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		set_current_screen( 'media_page_softglaze-pdft' );
		ob_start();
		( new Overview_Screen() )->render();
		( new About_Screen() )->render();
		ob_end_clean();

		$out = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test writes the export to memory.
		Csv_Exporter::stream( $out, array_map( 'intval', (array) $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT id FROM %i', ( new Repository() )->table_name() ) ) ), Csv_Exporter::columns(), true );
		rewind( $out );
		$csv = stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test writes the export to memory.
		$this->assertStringContainsString( 'example.net/files/agenda.pdf', $csv );

		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
			( new Network_Report() )->run_batch( 'refresh', 0 );
		}

		add_filter( 'query', array( $this, 'skip_drops' ), 1 );
		update_option( Settings::OPTION, array( 'delete_data_on_uninstall' => true ) );
		Uninstaller::run();
		remove_filter( 'query', array( $this, 'skip_drops' ), 1 );

		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Keeps the main site's real tables during the uninstall step (see UninstallTest).
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function skip_drops( $query ) {
		return preg_match( '/^\s*DROP\s+TABLE/i', $query ) ? 'SELECT 1' : $query;
	}
}
