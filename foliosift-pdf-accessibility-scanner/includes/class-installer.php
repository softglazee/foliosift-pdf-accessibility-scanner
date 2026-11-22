<?php
/**
 * Database schema and per-site install.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the three tables of blueprint section 10.2 through dbDelta.
 *
 * Network activation installs nothing by itself: each site installs on its first admin
 * request (admin_init), and sites created later install on wp_initialize_site.
 */
final class Installer {

	/**
	 * Option holding the schema version of the current site's tables.
	 */
	const VERSION_OPTION = 'softglaze_pdft_db_version';

	/**
	 * The table keys table_name() accepts.
	 */
	const TABLES = array( 'documents', 'usage', 'log' );

	/**
	 * Hooks the lazy install and the new-site install.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
		// After core's own wp_initialize_site work at priority 10, so the site's options table exists.
		add_action( 'wp_initialize_site', array( __CLASS__, 'initialize_site' ), 200 );
		add_filter( 'wpmu_drop_tables', array( __CLASS__, 'drop_tables' ), 10, 2 );
	}

	/**
	 * Adds a deleted site's three tables to the list core drops in wp_uninitialize_site(), so
	 * deleting a site leaves no table of the plugin behind (blueprint section 13). Core drops each
	 * name with DROP TABLE IF EXISTS, so a site that never had the tables is not a problem.
	 *
	 * @param string[] $tables  Tables core drops.
	 * @param int      $site_id ID of the site being deleted.
	 * @return string[]
	 */
	public static function drop_tables( $tables, $site_id = 0 ) {
		global $wpdb;

		$tables  = is_array( $tables ) ? $tables : array();
		$site_id = absint( $site_id );
		if ( 0 === $site_id ) {
			return $tables;
		}

		$prefix = $wpdb->get_blog_prefix( $site_id );
		foreach ( self::TABLES as $table ) {
			$tables[] = $prefix . 'softglaze_pdft_' . $table;
		}
		return array_values( array_unique( $tables ) );
	}

	/**
	 * Whether the current site keeps the plugin's tables, so a hook may write there.
	 *
	 * On a single site the running plugin is active there, so a missing or older schema is
	 * installed. On a multisite network, a site of a network-activated install may get a save or
	 * an upload before its first admin request, so its tables are installed then. Otherwise a site
	 * without them is left alone: while a network creates a site, its default content is saved
	 * inside another site's request, and a plugin active on that other site only must not install
	 * anything on the new one.
	 *
	 * @return bool
	 */
	public static function ready() {
		if ( SOFTGLAZE_PDFT_DB_VERSION === get_option( self::VERSION_OPTION ) ) {
			return true;
		}
		if ( is_multisite() && ! self::is_network_active() ) {
			return false;
		}
		self::maybe_install();
		return true;
	}

	/**
	 * Full name of one of the plugin's tables on the current site.
	 *
	 * Computed on every call: $wpdb->prefix changes after switch_to_blog().
	 *
	 * @param string $table One of TABLES.
	 * @return string
	 * @throws \InvalidArgumentException When $table is not one of the plugin's tables.
	 */
	public static function table_name( $table ) {
		global $wpdb;

		if ( ! in_array( $table, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown Foliosift table.' );
		}

		return $wpdb->prefix . 'softglaze_pdft_' . $table;
	}

	/**
	 * Installs or upgrades the current site's tables when the stored schema version differs.
	 *
	 * @return bool Whether the installer ran.
	 */
	public static function maybe_install() {
		if ( SOFTGLAZE_PDFT_DB_VERSION === get_option( self::VERSION_OPTION ) ) {
			return false;
		}

		self::install();
		return true;
	}

	/**
	 * Creates or upgrades the current site's tables and stores the schema version.
	 *
	 * @return string[] What dbDelta changed; empty when the schema was already current.
	 */
	public static function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$changes = dbDelta( self::schema() );

		update_option( self::VERSION_OPTION, SOFTGLAZE_PDFT_DB_VERSION, true );

		return is_array( $changes ) ? array_values( $changes ) : array();
	}

	/**
	 * Installs the tables on a site created while the plugin is network-active.
	 *
	 * @param \WP_Site $site The new site.
	 * @return void
	 */
	public static function initialize_site( $site ) {
		if ( ! ( $site instanceof \WP_Site ) || ! self::is_network_active() ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		try {
			self::install();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Whether the plugin is active for the whole network.
	 *
	 * @return bool
	 */
	public static function is_network_active() {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active_for_network( plugin_basename( SOFTGLAZE_PDFT_FILE ) );
	}

	/**
	 * The CREATE TABLE statements in the format dbDelta parses: one column per line, two spaces
	 * after PRIMARY KEY, KEY rather than INDEX. Enum-like columns are varchar, validated in PHP.
	 *
	 * @return string[]
	 */
	private static function schema() {
		global $wpdb;

		$collate   = $wpdb->get_charset_collate();
		$documents = self::table_name( 'documents' );
		$usage     = self::table_name( 'usage' );
		$log       = self::table_name( 'log' );

		return array(
			"CREATE TABLE {$documents} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  attachment_id bigint(20) unsigned DEFAULT NULL,
  url_hash char(40) NOT NULL,
  url text NOT NULL,
  source varchar(20) NOT NULL DEFAULT 'media',
  file_rel_path varchar(512) DEFAULT NULL,
  file_size bigint(20) unsigned DEFAULT NULL,
  file_mtime bigint(20) DEFAULT NULL,
  file_sha1 char(40) DEFAULT NULL,
  uploaded_gmt datetime DEFAULT NULL,
  first_seen_gmt datetime NOT NULL,
  content_changed_gmt datetime DEFAULT NULL,
  posted_override_gmt datetime DEFAULT NULL,
  scan_status varchar(20) NOT NULL DEFAULT 'queued',
  scan_error varchar(255) DEFAULT NULL,
  scan_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  claimed_gmt datetime DEFAULT NULL,
  scanned_gmt datetime DEFAULT NULL,
  signals_version smallint(5) unsigned NOT NULL DEFAULT 0,
  pdf_version varchar(8) DEFAULT NULL,
  page_count int(10) unsigned DEFAULT NULL,
  is_tagged tinyint(1) DEFAULT NULL,
  has_struct_tree tinyint(1) DEFAULT NULL,
  is_marked tinyint(1) DEFAULT NULL,
  title varchar(255) DEFAULT NULL,
  title_source varchar(10) DEFAULT NULL,
  display_doc_title tinyint(1) DEFAULT NULL,
  lang varchar(35) DEFAULT NULL,
  text_layer varchar(10) DEFAULT NULL,
  text_sample_chars int(10) unsigned DEFAULT NULL,
  likely_scanned tinyint(1) DEFAULT NULL,
  has_forms tinyint(1) DEFAULT NULL,
  is_encrypted tinyint(1) DEFAULT NULL,
  pdfua_part varchar(8) DEFAULT NULL,
  pdf_created_gmt datetime DEFAULT NULL,
  pdf_modified_gmt datetime DEFAULT NULL,
  producer varchar(191) DEFAULT NULL,
  parse_ms int(10) unsigned DEFAULT NULL,
  parse_peak_mb smallint(5) unsigned DEFAULT NULL,
  usage_active int(10) unsigned NOT NULL DEFAULT 0,
  usage_total int(10) unsigned NOT NULL DEFAULT 0,
  answer_in_use varchar(8) DEFAULT NULL,
  answer_reference_only varchar(8) DEFAULT NULL,
  answer_unaltered varchar(8) DEFAULT NULL,
  answer_paper_original varchar(8) DEFAULT NULL,
  suggestion varchar(30) DEFAULT NULL,
  suggestion_basis varchar(30) DEFAULT NULL,
  suggestion_reasons varchar(255) DEFAULT NULL,
  priority_score tinyint(3) unsigned DEFAULT NULL,
  triage varchar(20) NOT NULL DEFAULT 'undecided',
  triage_basis varchar(30) DEFAULT NULL,
  workflow_status varchar(20) NOT NULL DEFAULT 'not_started',
  assignee bigint(20) unsigned DEFAULT NULL,
  updated_by bigint(20) unsigned DEFAULT NULL,
  updated_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  UNIQUE KEY attachment_id (attachment_id),
  KEY scan_status (scan_status),
  KEY suggestion (suggestion),
  KEY triage (triage),
  KEY workflow_status (workflow_status),
  KEY source (source),
  KEY uploaded_gmt (uploaded_gmt),
  KEY priority_score (priority_score)
) {$collate};",
			"CREATE TABLE {$usage} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  document_id bigint(20) unsigned NOT NULL,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  context varchar(20) NOT NULL,
  post_type varchar(20) DEFAULT NULL,
  post_status varchar(20) DEFAULT NULL,
  in_archive_area tinyint(1) NOT NULL DEFAULT 0,
  first_seen_gmt datetime NOT NULL,
  last_seen_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY doc_object (document_id,object_type,object_id,context),
  KEY object (object_type,object_id)
) {$collate};",
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  document_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  event varchar(20) NOT NULL,
  from_value varchar(40) DEFAULT NULL,
  to_value varchar(40) DEFAULT NULL,
  batch_id char(12) DEFAULT NULL,
  note text DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY document_id (document_id),
  KEY created_gmt (created_gmt)
) {$collate};",
		);
	}
}
