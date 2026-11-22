<?php
/**
 * What uninstall.php does when the plugin is deleted.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes the plugin's scheduled events everywhere and, only where a site asked for it, its data
 * (blueprint section 16).
 *
 * WordPress loads uninstall.php without the plugin, so this class uses nothing else of it: the
 * names below repeat those of Installer, Queue_Runner, Settings, Scan_Status, Documents_Screen and
 * Network_Report (UninstallTest checks that they match).
 *
 * On every site: the three cron hooks are cleared with wp_unschedule_hook(), whatever the setting,
 * so no event is left for a callback that no longer exists. Only on a site whose "Delete all
 * Foliosift data" setting is on: the three tables are dropped and every option and transient named
 * softglaze_pdft_ is deleted. The Screen Options a user saved on the Documents tab are stored once
 * per user for the whole installation, so they are deleted when no site keeps its data. On a
 * multisite network the network report's cache is always deleted. Attachments, files, post meta
 * and the data of other plugins are never touched.
 */
final class Uninstaller {

	/**
	 * Prefix of every option, transient, table and user meta key of the plugin.
	 */
	const PREFIX = 'softglaze_pdft_';

	/**
	 * Table names without the site prefix and PREFIX (Installer::TABLES).
	 */
	const TABLES = array( 'documents', 'usage', 'log' );

	/**
	 * Cron hooks (Queue_Runner::CRON_HOOKS).
	 */
	const CRON_HOOKS = array( 'softglaze_pdft_run_batch', 'softglaze_pdft_analyse_new', 'softglaze_pdft_weekly_rescan' );

	/**
	 * The settings option (Settings::OPTION).
	 */
	const SETTINGS_OPTION = 'softglaze_pdft_settings';

	/**
	 * The schema version option (Installer::VERSION_OPTION).
	 */
	const VERSION_OPTION = 'softglaze_pdft_db_version';

	/**
	 * The Overview's cached counts (Scan_Status::TOTALS_TRANSIENT).
	 */
	const COUNTS_TRANSIENT = 'softglaze_pdft_overview_counts';

	/**
	 * The network report's cache (Network_Report::CACHE).
	 */
	const NETWORK_TRANSIENT = 'softglaze_pdft_network_report';

	/**
	 * User meta written for the Documents tab: its rows per page (Documents_Screen::PER_PAGE_OPTION)
	 * and the columns a user hid, which core stores under the screen ID media_page_softglaze-pdft.
	 */
	const USER_META = array( 'softglaze_pdft_per_page', 'managemedia_page_softglaze-pdftcolumnshidden' );

	/**
	 * Sites handled per query on a network.
	 */
	const SITES_PER_PAGE = 100;

	/**
	 * Runs the uninstall for the whole installation.
	 *
	 * @return array{sites: int, wiped: int[], kept: int[], user_meta: bool}
	 */
	public static function run() {
		$report = array(
			'sites'     => 0,
			'wiped'     => array(),
			'kept'      => array(),
			'user_meta' => false,
		);

		if ( ! is_multisite() ) {
			$report['sites'] = 1;
			$had_data        = self::site_has_data();
			if ( self::uninstall_site() ) {
				$report['wiped'][] = get_current_blog_id();
			} elseif ( $had_data ) {
				$report['kept'][] = get_current_blog_id();
			}
		} else {
			$offset = 0;
			do {
				$site_ids = get_sites(
					array(
						'fields' => 'ids',
						'number' => self::SITES_PER_PAGE,
						'offset' => $offset,
					)
				);
				foreach ( $site_ids as $site_id ) {
					switch_to_blog( (int) $site_id );
					try {
						++$report['sites'];
						$had_data = self::site_has_data();
						if ( self::uninstall_site() ) {
							$report['wiped'][] = (int) $site_id;
						} elseif ( $had_data ) {
							$report['kept'][] = (int) $site_id;
						}
					} finally {
						restore_current_blog();
					}
				}
				$offset   += self::SITES_PER_PAGE;
				$page_full = self::SITES_PER_PAGE === count( $site_ids );
			} while ( $page_full );

			self::delete_network_transients();
		}

		if ( empty( $report['kept'] ) && ! empty( $report['wiped'] ) ) {
			self::delete_user_meta();
			$report['user_meta'] = true;
		}

		return $report;
	}

	/**
	 * Whether the current site holds any of the plugin's data.
	 *
	 * @return bool
	 */
	private static function site_has_data() {
		return false !== get_option( self::VERSION_OPTION ) || false !== get_option( self::SETTINGS_OPTION );
	}

	/**
	 * The current site: always clears the cron hooks; deletes the data only when the site's own
	 * setting asks for it.
	 *
	 * @return bool Whether the data was deleted.
	 */
	private static function uninstall_site() {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}

		$settings = get_option( self::SETTINGS_OPTION );
		if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
			return false;
		}

		self::drop_tables();
		self::delete_options();
		return true;
	}

	/**
	 * Drops the current site's three tables.
	 *
	 * @return void
	 */
	private static function drop_tables() {
		global $wpdb;

		foreach ( self::TABLES as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own tables, removed on uninstall because the site asked for it.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . self::PREFIX . $table ) );
		}
	}

	/**
	 * Deletes every option and transient of the current site whose name starts with the prefix.
	 *
	 * @return void
	 */
	private static function delete_options() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists the plugin's own option names once, on uninstall; each is then deleted through the options API.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( self::PREFIX ) . '%',
				$wpdb->esc_like( '_transient_' . self::PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::PREFIX ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
				continue;
			}
			if ( 0 === strpos( $name, '_transient_' ) ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
				continue;
			}
			delete_option( $name );
		}

		// With a persistent object cache a transient may live only there.
		delete_transient( self::COUNTS_TRANSIENT );
		delete_option( self::SETTINGS_OPTION );
		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Deletes the network report's cache on every network of the installation.
	 *
	 * @return void
	 */
	private static function delete_network_transients() {
		delete_site_transient( self::NETWORK_TRANSIENT );
		foreach ( get_networks( array( 'fields' => 'ids' ) ) as $network_id ) {
			delete_network_option( (int) $network_id, '_site_transient_' . self::NETWORK_TRANSIENT );
			delete_network_option( (int) $network_id, '_site_transient_timeout_' . self::NETWORK_TRANSIENT );
		}
	}

	/**
	 * Deletes the plugin's user meta of every user.
	 *
	 * @return void
	 */
	private static function delete_user_meta() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists the plugin's own user meta keys once, on uninstall; each is then deleted through the metadata API.
		$keys = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( self::PREFIX ) . '%' ) );

		foreach ( array_unique( array_merge( self::USER_META, array_map( 'strval', (array) $keys ) ) ) as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
	}
}
