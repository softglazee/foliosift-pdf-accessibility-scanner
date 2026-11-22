<?php
/**
 * Runs when the plugin is deleted from the Plugins screen (or with `wp plugin uninstall`).
 *
 * Every site loses the plugin's scheduled events. A site keeps its Foliosift data unless its own
 * "Delete all Foliosift data" setting is on. PDF files and Media Library attachments are never
 * touched.
 *
 * @package SoftGlaze\PdfTriage
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-uninstaller.php';

\SoftGlaze\PdfTriage\Uninstaller::run();
