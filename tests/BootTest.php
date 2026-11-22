<?php
/**
 * The plugin boots, its constants exist, both autoloaders work and the requirements are met.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Requirements;

/**
 * Boot checks against the plugin loaded from the source folder.
 */
class BootTest extends WP_UnitTestCase {

	/**
	 * Every plugin constant is defined, with sane values.
	 */
	public function test_constants_are_defined() {
		$names = array(
			'SOFTGLAZE_PDFT_VERSION',
			'SOFTGLAZE_PDFT_FILE',
			'SOFTGLAZE_PDFT_DIR',
			'SOFTGLAZE_PDFT_URL',
			'SOFTGLAZE_PDFT_DB_VERSION',
			'SOFTGLAZE_PDFT_SIGNALS_VERSION',
		);
		foreach ( $names as $name ) {
			$this->assertTrue( defined( $name ), $name . ' is defined' );
		}

		$this->assertMatchesRegularExpression( '/^\d+(\.\d+)*$/', SOFTGLAZE_PDFT_VERSION );
		$this->assertSame( 'foliosift-pdf-accessibility-scanner.php', basename( SOFTGLAZE_PDFT_FILE ) );
		$this->assertFileExists( SOFTGLAZE_PDFT_FILE );
		$this->assertSame( trailingslashit( dirname( SOFTGLAZE_PDFT_FILE ) ), SOFTGLAZE_PDFT_DIR );
		$this->assertStringEndsWith( '/', SOFTGLAZE_PDFT_URL );
	}

	/**
	 * The header WordPress reads agrees with the constant and the text domain.
	 */
	public function test_header_matches_constants() {
		$data = get_file_data(
			SOFTGLAZE_PDFT_FILE,
			array(
				'Version'    => 'Version',
				'TextDomain' => 'Text Domain',
			)
		);

		$this->assertSame( SOFTGLAZE_PDFT_VERSION, $data['Version'] );
		$this->assertSame( 'foliosift-pdf-accessibility-scanner', $data['TextDomain'] );
	}

	/**
	 * The main file ran Plugin::instance()->init() on plugins_loaded.
	 */
	public function test_plugin_is_loaded() {
		$this->assertTrue( class_exists( Plugin::class, false ), 'Plugin was loaded during boot' );
		$this->assertInstanceOf( Plugin::class, Plugin::instance() );
		$this->assertSame( Plugin::instance(), Plugin::instance() );
		$this->assertSame( 'manage_options', Plugin::capability() );
	}

	/**
	 * Our autoloader maps a sub-namespace class to includes/<folder>/class-<name>.php and leaves
	 * the Vendor sub-namespace to the prefixed library's loader.
	 */
	public function test_our_autoloader_loads_a_class() {
		$this->assertTrue( class_exists( 'SoftGlaze\PdfTriage\Admin\Menu' ) );
		$this->assertTrue( class_exists( 'SoftGlaze\PdfTriage\Requirements' ) );

		$menu = new ReflectionClass( 'SoftGlaze\PdfTriage\Admin\Menu' );
		$this->assertSame( SOFTGLAZE_PDFT_DIR . 'includes/admin/class-menu.php', $menu->getFileName() );

		$this->assertFalse( class_exists( 'SoftGlaze\PdfTriage\Vendor\No_Such_Class' ) );
		$this->assertFalse( class_exists( 'SoftGlaze\PdfTriage\No_Such_Class' ) );
	}

	/**
	 * The parser is present only under the Strauss prefix.
	 */
	public function test_prefixed_parser_class_exists() {
		$this->assertTrue( class_exists( '\SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Parser' ) );
		$this->assertTrue( class_exists( '\SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Config' ) );
		$this->assertTrue( class_exists( '\SoftGlaze\PdfTriage\Vendor\Composer\Autoload\ClassLoader', false ) );
		$this->assertFalse( class_exists( '\Smalot\PdfParser\Parser' ) );
	}

	/**
	 * Every requirement is met on the test runner, so analysis is available.
	 */
	public function test_requirements_report_true() {
		$checks = Requirements::checks();

		$this->assertSame( array( 'zlib', 'iconv', 'parser' ), wp_list_pluck( $checks, 'id' ) );
		foreach ( $checks as $check ) {
			$this->assertTrue( $check['met'], $check['id'] . ' is met' );
		}
		$this->assertTrue( Requirements::analysis_available() );
	}
}
