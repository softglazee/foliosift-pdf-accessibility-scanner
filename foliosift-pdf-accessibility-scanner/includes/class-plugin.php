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
	 * Front-end pages get no output: only the setting's registration (so that update_option() is
	 * validated wherever it runs), the new-site install and site-deletion hooks, the REST routes,
	 * the cron callbacks, the upload hook, the content-save hooks of link discovery and the export
	 * link's admin_post_ hook (which only wp-admin/admin-post.php fires), none of which prints
	 * anything. The network report's screen and handlers are added in wp-admin, and only when the
	 * plugin is network-activated.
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
	 * Registers `wp softglaze-pdft` when WP-CLI runs, and only then (blueprint section 14).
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
		// Deactivation removed the weekly event; a site that has the weekly scan on gets it back.
		Queue_Runner::sync_weekly( (bool) Settings::get( 'weekly_rescan' ) );
	}

	/**
	 * Deactivation callback (blueprint section 16). Data stays.
	 *
	 * On network deactivation every site of this network that has the plugin's tables is
	 * handled, 100 sites per query.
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
	 * Deactivation on the current site: pauses a running scan, removes every event of the three
	 * cron hooks, deletes the lock and the current-document marker.
	 *
	 * The hooks are cleared with wp_unschedule_hook(), which removes every event of a hook. Core's
	 * function for clearing one hook removes only the events whose arguments match, so the
	 * per-document softglaze_pdft_analyse_new events (scheduled with array( $document_id )) would
	 * stay behind.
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
