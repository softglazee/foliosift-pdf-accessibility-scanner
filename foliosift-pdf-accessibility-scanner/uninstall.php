<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * @package SoftGlaze\PdfTriage
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// TODO(Phase 7): remove this site's Foliosift data only when its "Delete all Foliosift data" setting is on; never touch attachments or files.
// TODO(Phase 7): on multisite, also delete the network report's site transient softglaze_pdft_network_report (blueprint section 16).
