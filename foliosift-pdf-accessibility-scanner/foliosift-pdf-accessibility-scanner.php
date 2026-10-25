<?php
/**
 * Plugin Name:       Foliosift – PDF Accessibility Scanner
 * Description:       Lists the PDFs in the Media Library and in content, reads accessibility signals locally and helps staff triage files for remediation.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            SoftGlaze
 * Author URI:        https://softglaze.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       foliosift-pdf-accessibility-scanner
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SOFTGLAZE_PDFT_VERSION', '0.1.0' );
define( 'SOFTGLAZE_PDFT_FILE', __FILE__ );
define( 'SOFTGLAZE_PDFT_DIR', plugin_dir_path( __FILE__ ) );
define( 'SOFTGLAZE_PDFT_URL', plugin_dir_url( __FILE__ ) );
define( 'SOFTGLAZE_PDFT_DB_VERSION', '1' );
define( 'SOFTGLAZE_PDFT_SIGNALS_VERSION', 1 );

/*
 * Our files follow the WordPress naming (includes/admin/class-foo-bar.php for
 * SoftGlaze\PdfTriage\Admin\Foo_Bar), which Composer's PSR-4 loader cannot map.
 * SoftGlaze\PdfTriage\Vendor\ belongs to the loader in vendor-prefixed/.
 */
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		if ( 0 === strpos( $relative, 'Vendor\\' ) || ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
			return;
		}

		$parts  = explode( '\\', $relative );
		$class  = array_pop( $parts );
		$folder = '';
		foreach ( $parts as $part ) {
			$folder .= strtolower( str_replace( '_', '-', $part ) ) . '/';
		}

		$file = SOFTGLAZE_PDFT_DIR . 'includes/' . $folder . 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// A missing vendor-prefixed/ folder means a broken install: analysis stays off and the screen says so.
if ( is_readable( SOFTGLAZE_PDFT_DIR . 'vendor-prefixed/autoload.php' ) ) {
	require_once SOFTGLAZE_PDFT_DIR . 'vendor-prefixed/autoload.php';
}

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		Plugin::instance()->init();
	}
);
