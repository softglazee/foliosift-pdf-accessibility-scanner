<?php
/**
 * The data printed inside the inline script elements (Overview and the network report) writes
 * <, >, &, ' and " as \u escapes, so a file name, site name or translation cannot close the
 * element or start a comment in it.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Menu;
use SoftGlaze\PdfTriage\Network\Network_Screen;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Scan_Status;

/**
 * JSON inside script elements.
 */
class InlineScriptDataTest extends WP_UnitTestCase {

	/**
	 * Text with every character the flags escape.
	 */
	const MARKUP = "x<!--<script>&amp;'\"";

	/**
	 * Request globals before the test.
	 *
	 * @var array
	 */
	private $get_before = array();

	/**
	 * An administrator, and a translation that carries markup characters.
	 */
	public function set_up() {
		parent::set_up();
		$this->get_before = $_GET;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		add_filter( 'gettext_foliosift-pdf-accessibility-scanner', array( __CLASS__, 'translate' ), 10, 2 );
		Scan_Status::clear_totals();
	}

	/**
	 * Restores the request, the scripts and the translations.
	 */
	public function tear_down() {
		global $wp_scripts, $wp_styles;
		remove_filter( 'gettext_foliosift-pdf-accessibility-scanner', array( __CLASS__, 'translate' ), 10 );
		$_GET       = $this->get_before;
		$wp_scripts = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test resets the script registry.
		$wp_styles  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test resets the style registry.
		Scan_Status::clear_totals();
		parent::tear_down();
	}

	/**
	 * A translation of the "no answer" sentence both screens send to the script.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Original.
	 * @return string
	 */
	public static function translate( $translation, $text ) {
		return 'The server did not answer this request. This window tries again shortly.' === $text ? self::MARKUP : $translation;
	}

	/**
	 * The JSON after "window.<name> = " in the inline script before admin.js.
	 *
	 * @param string $name Global name.
	 * @return string
	 */
	private static function inline_json( $name ) {
		$inline = implode( '', (array) wp_scripts()->get_data( 'softglaze-pdft-admin', 'before' ) );
		$start  = strpos( $inline, 'window.' . $name . ' = ' );
		self::assertNotFalse( $start, $inline );
		$json = substr( $inline, $start + strlen( 'window.' . $name . ' = ' ) );
		return rtrim( trim( $json ), ';' );
	}

	/**
	 * Asserts that the JSON holds none of the five characters and decodes to the original text.
	 *
	 * @param string $json JSON.
	 * @return array
	 */
	private function assertEscaped( $json ) {
		foreach ( array( '<', '>', '&', "'" ) as $character ) {
			$this->assertStringNotContainsString( $character, $json );
		}
		$this->assertStringNotContainsString( '\\"', $json, 'a double quote inside a string is written as \\u0022' );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		$this->assertSame( self::MARKUP, $data['i18n']['failed'] );
		return $data;
	}

	/**
	 * The Overview: translations and the names of files that could not be read.
	 */
	public function test_overview_data_escapes_markup_characters() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		( new Repository() )->upsert(
			array(
				'url_hash'      => sha1( 'inline-script' ),
				'url'           => 'http://example.org/wp-content/uploads/2026/11/name.pdf',
				'source'        => 'linked_local',
				'scan_status'   => 'corrupt',
				'scan_error'    => 'parse_error',
				'file_rel_path' => '2026/11/' . self::MARKUP . '.pdf',
			)
		);

		$GLOBALS['admin_page_hooks']['upload.php'] = 'media'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for the admin menu.
		$menu                                      = new Menu();
		$menu->add_page();
		$hook = get_plugin_page_hookname( 'softglaze-pdft', 'upload.php' );
		unset( $GLOBALS['admin_page_hooks']['upload.php'] );
		$this->assertSame( 'media_page_softglaze-pdft', $hook );
		$_GET = array( 'page' => 'softglaze-pdft' );
		$menu->enqueue_assets( $hook );

		$data = $this->assertEscaped( self::inline_json( 'softglazePdftScan' ) );
		$this->assertSame( self::MARKUP . '.pdf', $data['totals']['unreadable'][0]['name'] );
	}

	/**
	 * The network report's data. Multisite only.
	 */
	public function test_network_data_escapes_markup_characters() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$GLOBALS['admin_page_hooks']['sites.php'] = 'sites'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for the network admin menu.
		$screen                                   = new Network_Screen();
		$screen->add_page();
		unset( $GLOBALS['admin_page_hooks']['sites.php'] );
		$screen->enqueue_assets( $screen->hook_suffix() );

		$this->assertEscaped( self::inline_json( 'softglazePdftNetwork' ) );
	}
}
