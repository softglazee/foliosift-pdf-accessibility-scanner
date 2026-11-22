<?php
/**
 * PHPUnit bootstrap: the WordPress 7.1.3 test library, then Foliosift from the source folder.
 *
 * The test runner (tools/run-tests-wasm.sh) mounts the repository at /work. The WordPress test
 * suite drops every table in softglaze_pdft_tests (dev/wp-tests-config.php).
 *
 * @package SoftGlaze\PdfTriage
 */

$softglaze_pdft_workspace = dirname( __DIR__ );
$softglaze_pdft_tests_lib = $softglaze_pdft_workspace . '/dev/wpdev-src/tests/phpunit/includes';

define( 'WP_TESTS_CONFIG_FILE_PATH', $softglaze_pdft_workspace . '/dev/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $softglaze_pdft_workspace . '/tools/vendor/yoast/phpunit-polyfills' );

if ( ! is_readable( $softglaze_pdft_tests_lib . '/functions.php' ) ) {
	echo 'Error: no WordPress test library at ' . $softglaze_pdft_tests_lib . PHP_EOL;
	exit( 1 );
}

require_once $softglaze_pdft_tests_lib . '/functions.php';

/**
 * Loads the plugin from the source folder before plugins_loaded, as an active plugin would be.
 */
function softglaze_pdft_tests_load_plugin() {
	require dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner/foliosift-pdf-accessibility-scanner.php';
}
tests_add_filter( 'muplugins_loaded', 'softglaze_pdft_tests_load_plugin' );

require $softglaze_pdft_tests_lib . '/bootstrap.php';

require_once __DIR__ . '/helpers/trait-fixture-uploads.php';

/*
 * Loaded as a must-use file, the plugin never sees its activation hook. Run the activation
 * callback once here, before any test opens its transaction, so the plugin's tables are real
 * tables: inside a test, WP_UnitTestCase rewrites CREATE TABLE to CREATE TEMPORARY TABLE.
 * install.php dropped every table in the test database before this point, so each run starts
 * from an empty schema.
 */
\SoftGlaze\PdfTriage\Plugin::activate( false );
