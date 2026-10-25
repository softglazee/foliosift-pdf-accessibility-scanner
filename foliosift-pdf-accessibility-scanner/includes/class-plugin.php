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
	 * Registers the hooks for this request. Nothing is hooked on the front end.
	 *
	 * @return void
	 */
	public function init() {
		if ( $this->initialised ) {
			return;
		}
		$this->initialised = true;

		// TODO(Phase 1): settings, lazy table install, REST routes, cron callbacks and the upload hook.
		if ( is_admin() ) {
			( new Admin\Menu() )->register();
		}
	}

	/**
	 * Activation callback.
	 *
	 * @return void
	 */
	public static function activate() {
		// TODO(Phase 1): install the tables for the current site on single-site activation.
	}

	/**
	 * Deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate() {
		// TODO(Phase 1): clear the three cron hooks, release the lock and pause the scan.
	}
}
