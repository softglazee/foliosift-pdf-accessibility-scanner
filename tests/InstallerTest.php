<?php
/**
 * The three tables, the schema version option and when
 * the installer runs.
 *
 * tests/bootstrap.php runs the activation callback once before any test transaction starts, so
 * the tables checked here are real tables. Inside a test, the WordPress test case rewrites
 * CREATE TABLE to CREATE TEMPORARY TABLE, which SHOW TABLES does not list; the new-site tests
 * therefore probe tables with DESCRIBE.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Plugin;

/**
 * Schema, idempotence and the install triggers.
 */
class InstallerTest extends WP_UnitTestCase {

	/**
	 * Columns of each table: name => array( type, nullable, default ).
	 *
	 * @return array<string, array<string, array{0: string, 1: string, 2: string|null}>>
	 */
	private static function expected_columns() {
		return array(
			'documents' => array(
				'id'                    => array( 'bigint(20) unsigned', 'NO', null ),
				'attachment_id'         => array( 'bigint(20) unsigned', 'YES', null ),
				'url_hash'              => array( 'char(40)', 'NO', null ),
				'url'                   => array( 'text', 'NO', null ),
				'source'                => array( 'varchar(20)', 'NO', 'media' ),
				'file_rel_path'         => array( 'varchar(512)', 'YES', null ),
				'file_size'             => array( 'bigint(20) unsigned', 'YES', null ),
				'file_mtime'            => array( 'bigint(20)', 'YES', null ),
				'file_sha1'             => array( 'char(40)', 'YES', null ),
				'uploaded_gmt'          => array( 'datetime', 'YES', null ),
				'first_seen_gmt'        => array( 'datetime', 'NO', null ),
				'content_changed_gmt'   => array( 'datetime', 'YES', null ),
				'posted_override_gmt'   => array( 'datetime', 'YES', null ),
				'scan_status'           => array( 'varchar(20)', 'NO', 'queued' ),
				'scan_error'            => array( 'varchar(255)', 'YES', null ),
				'scan_attempts'         => array( 'tinyint(3) unsigned', 'NO', '0' ),
				'claimed_gmt'           => array( 'datetime', 'YES', null ),
				'scanned_gmt'           => array( 'datetime', 'YES', null ),
				'signals_version'       => array( 'smallint(5) unsigned', 'NO', '0' ),
				'pdf_version'           => array( 'varchar(8)', 'YES', null ),
				'page_count'            => array( 'int(10) unsigned', 'YES', null ),
				'is_tagged'             => array( 'tinyint(1)', 'YES', null ),
				'has_struct_tree'       => array( 'tinyint(1)', 'YES', null ),
				'is_marked'             => array( 'tinyint(1)', 'YES', null ),
				'title'                 => array( 'varchar(255)', 'YES', null ),
				'title_source'          => array( 'varchar(10)', 'YES', null ),
				'display_doc_title'     => array( 'tinyint(1)', 'YES', null ),
				'lang'                  => array( 'varchar(35)', 'YES', null ),
				'text_layer'            => array( 'varchar(10)', 'YES', null ),
				'text_sample_chars'     => array( 'int(10) unsigned', 'YES', null ),
				'likely_scanned'        => array( 'tinyint(1)', 'YES', null ),
				'has_forms'             => array( 'tinyint(1)', 'YES', null ),
				'is_encrypted'          => array( 'tinyint(1)', 'YES', null ),
				'pdfua_part'            => array( 'varchar(8)', 'YES', null ),
				'pdf_created_gmt'       => array( 'datetime', 'YES', null ),
				'pdf_modified_gmt'      => array( 'datetime', 'YES', null ),
				'producer'              => array( 'varchar(191)', 'YES', null ),
				'parse_ms'              => array( 'int(10) unsigned', 'YES', null ),
				'parse_peak_mb'         => array( 'smallint(5) unsigned', 'YES', null ),
				'usage_active'          => array( 'int(10) unsigned', 'NO', '0' ),
				'usage_total'           => array( 'int(10) unsigned', 'NO', '0' ),
				'answer_in_use'         => array( 'varchar(8)', 'YES', null ),
				'answer_reference_only' => array( 'varchar(8)', 'YES', null ),
				'answer_unaltered'      => array( 'varchar(8)', 'YES', null ),
				'answer_paper_original' => array( 'varchar(8)', 'YES', null ),
				'suggestion'            => array( 'varchar(30)', 'YES', null ),
				'suggestion_basis'      => array( 'varchar(30)', 'YES', null ),
				'suggestion_reasons'    => array( 'varchar(255)', 'YES', null ),
				'priority_score'        => array( 'tinyint(3) unsigned', 'YES', null ),
				'triage'                => array( 'varchar(20)', 'NO', 'undecided' ),
				'triage_basis'          => array( 'varchar(30)', 'YES', null ),
				'workflow_status'       => array( 'varchar(20)', 'NO', 'not_started' ),
				'assignee'              => array( 'bigint(20) unsigned', 'YES', null ),
				'updated_by'            => array( 'bigint(20) unsigned', 'YES', null ),
				'updated_gmt'           => array( 'datetime', 'YES', null ),
			),
			'usage'     => array(
				'id'              => array( 'bigint(20) unsigned', 'NO', null ),
				'document_id'     => array( 'bigint(20) unsigned', 'NO', null ),
				'object_type'     => array( 'varchar(20)', 'NO', null ),
				'object_id'       => array( 'bigint(20) unsigned', 'NO', null ),
				'context'         => array( 'varchar(20)', 'NO', null ),
				'post_type'       => array( 'varchar(20)', 'YES', null ),
				'post_status'     => array( 'varchar(20)', 'YES', null ),
				'in_archive_area' => array( 'tinyint(1)', 'NO', '0' ),
				'first_seen_gmt'  => array( 'datetime', 'NO', null ),
				'last_seen_gmt'   => array( 'datetime', 'NO', null ),
			),
			'log'       => array(
				'id'          => array( 'bigint(20) unsigned', 'NO', null ),
				'document_id' => array( 'bigint(20) unsigned', 'NO', null ),
				'user_id'     => array( 'bigint(20) unsigned', 'NO', '0' ),
				'created_gmt' => array( 'datetime', 'NO', null ),
				'event'       => array( 'varchar(20)', 'NO', null ),
				'from_value'  => array( 'varchar(40)', 'YES', null ),
				'to_value'    => array( 'varchar(40)', 'YES', null ),
				'batch_id'    => array( 'char(12)', 'YES', null ),
				'note'        => array( 'text', 'YES', null ),
			),
		);
	}

	/**
	 * Indexes of each table: key name => array( unique, columns ).
	 *
	 * @return array<string, array<string, array{0: bool, 1: string[]}>>
	 */
	private static function expected_indexes() {
		return array(
			'documents' => array(
				'PRIMARY'         => array( true, array( 'id' ) ),
				'url_hash'        => array( true, array( 'url_hash' ) ),
				'attachment_id'   => array( true, array( 'attachment_id' ) ),
				'scan_status'     => array( false, array( 'scan_status' ) ),
				'suggestion'      => array( false, array( 'suggestion' ) ),
				'triage'          => array( false, array( 'triage' ) ),
				'workflow_status' => array( false, array( 'workflow_status' ) ),
				'source'          => array( false, array( 'source' ) ),
				'uploaded_gmt'    => array( false, array( 'uploaded_gmt' ) ),
				'priority_score'  => array( false, array( 'priority_score' ) ),
			),
			'usage'     => array(
				'PRIMARY'    => array( true, array( 'id' ) ),
				'doc_object' => array( true, array( 'document_id', 'object_type', 'object_id', 'context' ) ),
				'object'     => array( false, array( 'object_type', 'object_id' ) ),
			),
			'log'       => array(
				'PRIMARY'     => array( true, array( 'id' ) ),
				'document_id' => array( false, array( 'document_id' ) ),
				'created_gmt' => array( false, array( 'created_gmt' ) ),
			),
		);
	}

	/**
	 * Collects the schema-changing statements sent while a callback runs.
	 *
	 * @param callable $callback Code to run.
	 * @return string[] CREATE and ALTER statements.
	 */
	private static function schema_statements_during( $callback ) {
		$seen   = array();
		$filter = static function ( $query ) use ( &$seen ) {
			if ( preg_match( '/^\s*(CREATE|ALTER)\s/i', $query ) ) {
				$seen[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$callback();
		remove_filter( 'query', $filter );
		return $seen;
	}

	/**
	 * Counts DESCRIBE statements (dbDelta reads each table with one) while a callback runs.
	 *
	 * @param callable $callback Code to run.
	 * @return int
	 */
	private static function describe_count_during( $callback ) {
		$count  = 0;
		$filter = static function ( $query ) use ( &$count ) {
			if ( preg_match( '/^\s*DESCRIBE\s/i', $query ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$callback();
		remove_filter( 'query', $filter );
		return $count;
	}

	/**
	 * Whether a table can be read on the current connection (temporary tables included).
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private static function table_is_readable( $table ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$columns  = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $suppress );
		return ! empty( $columns );
	}

	/**
	 * Table names come from table_name() and carry the current site's prefix.
	 */
	public function test_table_names_use_the_current_prefix() {
		global $wpdb;

		$this->assertSame( $wpdb->prefix . 'softglaze_pdft_documents', Installer::table_name( 'documents' ) );
		$this->assertSame( $wpdb->prefix . 'softglaze_pdft_usage', Installer::table_name( 'usage' ) );
		$this->assertSame( $wpdb->prefix . 'softglaze_pdft_log', Installer::table_name( 'log' ) );
	}

	/**
	 * A name outside the three tables is a programming error, not a query.
	 */
	public function test_unknown_table_name_is_refused() {
		$this->expectException( InvalidArgumentException::class );
		Installer::table_name( 'documents; DROP TABLE wp_users' );
	}

	/**
	 * All three tables exist after activation.
	 */
	public function test_three_tables_exist() {
		global $wpdb;

		foreach ( array( 'documents', 'usage', 'log' ) as $table ) {
			$name  = Installer::table_name( $table );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
			$this->assertSame( $name, $found, $table . ' table exists' );
		}
	}

	/**
	 * Every column of the schema exists, in order, with its type, nullability and default.
	 */
	public function test_columns_match_the_blueprint() {
		global $wpdb;

		foreach ( self::expected_columns() as $table => $expected ) {
			$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Installer::table_name( $table ) ) );
			$actual = array();
			foreach ( $rows as $row ) {
				$actual[ $row->Field ] = array( strtolower( $row->Type ), $row->Null, $row->Default ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column names.
			}
			$this->assertSame( $expected, $actual, $table . ' columns' );
		}
	}

	/**
	 * Every key of the schema exists with its columns in order.
	 */
	public function test_indexes_match_the_blueprint() {
		global $wpdb;

		foreach ( self::expected_indexes() as $table => $expected ) {
			$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', Installer::table_name( $table ) ) );
			$actual = array();
			foreach ( $rows as $row ) {
				// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column names.
				if ( ! isset( $actual[ $row->Key_name ] ) ) {
					$actual[ $row->Key_name ] = array( '0' === (string) $row->Non_unique, array() );
				}
				$actual[ $row->Key_name ][1][ (int) $row->Seq_in_index - 1 ] = $row->Column_name;
				// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			ksort( $expected );
			ksort( $actual );
			$this->assertSame( $expected, $actual, $table . ' indexes' );
		}
	}

	/**
	 * The tables use the site's charset and collation.
	 */
	public function test_tables_use_the_site_collation() {
		global $wpdb;

		foreach ( array( 'documents', 'usage', 'log' ) as $table ) {
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( Installer::table_name( $table ) ) ) );
			$this->assertNotNull( $status, $table );
			$this->assertSame( $wpdb->collate, $status->Collation, $table . ' collation' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
		}
	}

	/**
	 * Activation stored the schema version.
	 */
	public function test_schema_version_is_stored() {
		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, get_option( 'softglaze_pdft_db_version' ) );
	}

	/**
	 * A second install on an up-to-date schema reports no change and sends no CREATE or ALTER.
	 */
	public function test_second_install_is_a_no_op() {
		$changes    = null;
		$statements = self::schema_statements_during(
			static function () use ( &$changes ) {
				$changes = Installer::install();
			}
		);

		$this->assertSame( array(), $changes, 'dbDelta reported changes on a second run' );
		$this->assertSame( array(), $statements );
		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, get_option( 'softglaze_pdft_db_version' ) );
	}

	/**
	 * The admin_init check installs only when the stored version differs.
	 */
	public function test_lazy_install_runs_only_when_the_version_differs() {
		$this->assertSame( 10, has_action( 'admin_init', array( Installer::class, 'maybe_install' ) ) );

		update_option( 'softglaze_pdft_db_version', '0' );
		$ran      = null;
		$describe = self::describe_count_during(
			static function () use ( &$ran ) {
				$ran = Installer::maybe_install();
			}
		);
		$this->assertTrue( $ran );
		$this->assertSame( 3, $describe, 'dbDelta read the three tables' );
		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, get_option( 'softglaze_pdft_db_version' ) );

		$describe = self::describe_count_during(
			static function () use ( &$ran ) {
				$ran = Installer::maybe_install();
			}
		);
		$this->assertFalse( $ran );
		$this->assertSame( 0, $describe, 'nothing ran while the version matches' );
	}

	/**
	 * A missing version option (an upgrade from a build without tables) also installs.
	 */
	public function test_lazy_install_runs_when_the_version_is_missing() {
		delete_option( 'softglaze_pdft_db_version' );

		$this->assertTrue( Installer::maybe_install() );
		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, get_option( 'softglaze_pdft_db_version' ) );
	}

	/**
	 * Single-site activation installs for the current site.
	 */
	public function test_single_site_activation_installs() {
		delete_option( 'softglaze_pdft_db_version' );

		Plugin::activate( false );

		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, get_option( 'softglaze_pdft_db_version' ) );
	}

	/**
	 * Network activation installs nothing itself; each site installs lazily.
	 *
	 * @group multisite
	 */
	public function test_network_activation_defers_to_the_lazy_install() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		delete_option( 'softglaze_pdft_db_version' );
		$describe = self::describe_count_during(
			static function () {
				Plugin::activate( true );
			}
		);

		$this->assertSame( 0, $describe );
		$this->assertFalse( get_option( 'softglaze_pdft_db_version' ) );
	}

	/**
	 * After switch_to_blog() the names carry that site's prefix.
	 *
	 * @group multisite
	 */
	public function test_table_name_follows_switch_to_blog() {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$main    = Installer::table_name( 'documents' );
		$blog_id = self::factory()->blog->create();

		switch_to_blog( $blog_id );
		$switched = Installer::table_name( 'documents' );
		$prefix   = $wpdb->prefix;
		restore_current_blog();

		$this->assertSame( $prefix . 'softglaze_pdft_documents', $switched );
		$this->assertSame( $wpdb->get_blog_prefix( $blog_id ) . 'softglaze_pdft_documents', $switched );
		$this->assertNotSame( $main, $switched );
		$this->assertSame( $main, Installer::table_name( 'documents' ) );
	}

	/**
	 * A new site gets the tables at wp_initialize_site priority 200 when the plugin is network-active.
	 *
	 * @group multisite
	 */
	public function test_new_site_is_installed_when_network_active() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$this->assertSame( 200, has_action( 'wp_initialize_site', array( Installer::class, 'initialize_site' ) ) );

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SOFTGLAZE_PDFT_FILE ) => time() ) );
		$blog_id = self::factory()->blog->create();

		switch_to_blog( $blog_id );
		$readable = array();
		foreach ( array( 'documents', 'usage', 'log' ) as $table ) {
			$readable[ $table ] = self::table_is_readable( Installer::table_name( $table ) );
		}
		$version = get_option( 'softglaze_pdft_db_version' );
		restore_current_blog();

		$this->assertSame(
			array(
				'documents' => true,
				'usage'     => true,
				'log'       => true,
			),
			$readable
		);
		$this->assertSame( SOFTGLAZE_PDFT_DB_VERSION, $version );
	}

	/**
	 * Without network activation a new site gets nothing from the plugin.
	 *
	 * @group multisite
	 */
	public function test_new_site_is_left_alone_when_not_network_active() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		update_site_option( 'active_sitewide_plugins', array() );
		$blog_id = self::factory()->blog->create();

		switch_to_blog( $blog_id );
		$readable = self::table_is_readable( Installer::table_name( 'documents' ) );
		$version  = get_option( 'softglaze_pdft_db_version' );
		restore_current_blog();

		$this->assertFalse( $readable );
		$this->assertFalse( $version );
	}
}
