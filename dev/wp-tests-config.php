<?php
/**
 * WordPress test-suite configuration for the Foliosift PHPUnit runs. Never shipped.
 *
 * tools/run-tests-wasm.sh runs the suite on SQLite (DB_PATH below). A runner that uses MySQL
 * sets SOFTGLAZE_PDFT_TESTS_DB_HOST, SOFTGLAZE_PDFT_TESTS_DB_USER and
 * SOFTGLAZE_PDFT_TESTS_DB_PASSWORD.
 *
 * THE WORDPRESS TEST SUITE DROPS EVERY TABLE IN DB_NAME. The name is fixed here on purpose and
 * is never read from the environment or a parameter: softglaze_pdft_tests must be a database
 * that exists only for these runs.
 *
 * @package SoftGlaze\PdfTriage
 */

// The runner mounts the WordPress core here (in php-wasm, dev/phpwasm/wp/<version>/wordpress).
define( 'ABSPATH', '/usr/src/wordpress/' );

// The test data themes are not in the sparse wordpress-develop checkout; use the core default
// (twentytwentyfour on the WordPress 6.5 floor, which has no twentytwentyfive).
define( 'WP_DEFAULT_THEME', getenv( 'SOFTGLAZE_PDFT_TESTS_THEME' ) ? (string) getenv( 'SOFTGLAZE_PDFT_TESTS_THEME' ) : 'twentytwentyfive' );

/*
 * php-wasm runs (tools/run-tests-wasm.sh): the SQLite drop-in in the core copy under
 * dev/phpwasm/wp/<version> reads DB_PATH, a file in dev/phpwasm/data shared by the installer
 * process and the PHPUnit process. MySQL-specific behaviour needs a run on MySQL.
 */
if ( '1' === getenv( 'SOFTGLAZE_PDFT_TESTS_SQLITE' ) ) {
	define( 'DB_PATH', '/dbdata/softglaze_pdft_tests.sqlite' );
}

define( 'WP_DEBUG', true );

define( 'DB_NAME', 'softglaze_pdft_tests' );
define( 'DB_USER', getenv( 'SOFTGLAZE_PDFT_TESTS_DB_USER' ) ? (string) getenv( 'SOFTGLAZE_PDFT_TESTS_DB_USER' ) : 'root' );
define( 'DB_PASSWORD', (string) getenv( 'SOFTGLAZE_PDFT_TESTS_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'SOFTGLAZE_PDFT_TESTS_DB_HOST' ) ? (string) getenv( 'SOFTGLAZE_PDFT_TESTS_DB_HOST' ) : 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

// Fixed values: these keys protect nothing outside a throwaway test database.
define( 'AUTH_KEY', 'softglaze-pdft-tests-auth-key' );
define( 'SECURE_AUTH_KEY', 'softglaze-pdft-tests-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'softglaze-pdft-tests-logged-in-key' );
define( 'NONCE_KEY', 'softglaze-pdft-tests-nonce-key' );
define( 'AUTH_SALT', 'softglaze-pdft-tests-auth-salt' );
define( 'SECURE_AUTH_SALT', 'softglaze-pdft-tests-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'softglaze-pdft-tests-logged-in-salt' );
define( 'NONCE_SALT', 'softglaze-pdft-tests-nonce-salt' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test suite reads this global.

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );

define( 'WP_PHP_BINARY', 'php' );

define( 'WPLANG', '' );

// -Multisite in the runners sets WP_TESTS_MULTISITE=1; install.php inherits the environment.
if ( '1' === getenv( 'WP_TESTS_MULTISITE' ) ) {
	define( 'WP_TESTS_MULTISITE', true );
}
