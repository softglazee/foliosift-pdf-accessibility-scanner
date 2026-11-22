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
	 * Front-end requests get only hooks that print nothing (settings, install, REST, cron, upload,
	 * content saves, export). The network report is added in wp-admin when network-activated.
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
		Queue_Runner::register_hooks();
		Media_Discovery::register_hooks();
		Link_Discovery::register_hooks();
		Rest\Scan_Controller::register_hooks();
		Rest\Network_Controller::register_hooks();
		Network\Network_Report::register_hooks();
		Export\Csv_Exporter::register_hooks();
		self::register_cli();

		if ( is_admin() ) {
			Privacy::register_hooks();
			( new Admin\Menu() )->register();
			Admin\Actions::register_hooks();
			Admin\Media_Integration::register_hooks();
			( new Network\Network_Screen() )->register();
		}
	}

	/**
	 * Registers `wp softglaze-pdft` when WP-CLI runs, and only then.
	 *
	 * @return void
	 */
	public static function register_cli() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			Cli\Command::register();
		}
	}

	/**
	 * Activation callback: installs the current site's tables.
	 *
	 * Network activation installs nothing here, as a large network could not be set up in one
	 * request; each site installs on its first admin request.
	 *
	 * @param bool $network_wide Whether the plugin is being activated for the whole network.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			return;
		}

		Installer::install();
		// Deactivation removed the weekly event; a site that has the weekly scan on gets it back.
		Queue_Runner::sync_weekly( (bool) Settings::get( 'weekly_rescan' ) );
	}

	/**
	 * Deactivation callback. Data stays.
	 *
	 * Network deactivation handles every site of this network that has the plugin's tables.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( ! is_multisite() || ! $network_wide ) {
			self::deactivate_site();
			return;
		}

		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'     => 'ids',
					'number'     => 100,
					'offset'     => $offset,
					'network_id' => get_current_network_id(),
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					if ( false !== get_option( Installer::VERSION_OPTION ) ) {
						self::deactivate_site();
					}
				} finally {
					restore_current_blog();
				}
			}
			$offset   += 100;
			$page_full = 100 === count( $site_ids );
		} while ( $page_full );
	}

	/**
	 * Deactivation on the current site: pauses a running scan, clears the cron hooks, deletes the
	 * lock and the current-document marker.
	 *
	 * Uses wp_unschedule_hook(), which removes every event of a hook; wp_clear_scheduled_hook()
	 * would miss the per-document analyse_new events, whose arguments differ.
	 *
	 * @return void
	 */
	private static function deactivate_site() {
		( new Queue_Runner() )->pause();
		foreach ( Queue_Runner::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::CURRENT_DOC_OPTION );
	}
}
