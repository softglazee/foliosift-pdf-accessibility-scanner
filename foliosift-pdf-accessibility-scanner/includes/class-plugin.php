<?php
/**
 * Plugin bootstrap.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the plugin's hooks once per request.
 */
final class Plugin {

	/**
	 * The single instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether init() has run, so a second call cannot add every hook twice.
	 *
	 * @var bool
	 */
	private $initialised = false;

	/**
	 * Returns the single instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * The capability needed for every Foliosift screen and action.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filters the capability needed to use Foliosift's screens and actions.
		 *
		 * @param string $capability Capability name. Default 'manage_options'.
		 */
		$capability = apply_filters( 'softglaze_pdft_capability', 'manage_options' );

		return is_string( $capability ) && '' !== $capability ? $capability : 'manage_options';
	}

	/**
	 * Registers the hooks for this request.
	 *
	 * Front-end pages get no output and no behaviour: only the setting's registration (so that
	 * update_option() is validated wherever it runs) and the new-site install hook.
	 *
	 * @return void
	 */
	public function init() {
		if ( $this->initialised ) {
			return;
		}
		$this->initialised = true;

		Settings::register_hooks();
		Installer::register_hooks();

		// TODO(Phase 1b): REST routes, cron callbacks and the upload hook.
		if ( is_admin() ) {
			( new Admin\Menu() )->register();
		}
	}

	/**
	 * Activation callback: installs the current site's tables.
	 *
	 * Network activation installs nothing here, because a large network could not be set up in
	 * one request: each site installs on its first admin request (Installer::maybe_install())
	 * and new sites on wp_initialize_site.
	 *
	 * @param bool $network_wide Whether the plugin is being activated for the whole network.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			return;
		}

		Installer::install();
	}

	/**
	 * Deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate() {
		// TODO(Phase 1b): clear the three cron hooks, release the lock and pause the scan.
	}
}
