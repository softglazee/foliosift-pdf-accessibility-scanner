<?php
/**
 * The settings option, its defaults and its sanitize callback.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Settings_Screen;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Settings;

/**
 * Every key exists with its default, and every key is validated against its type and range.
 */
class SettingsTest extends WP_UnitTestCase {

	/**
	 * Clears the settings errors collected by earlier calls.
	 */
	public function set_up() {
		parent::set_up();
		// add_settings_error() and the screen functions live in wp-admin, which the test bootstrap does not load.
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$GLOBALS['wp_settings_errors'] = array();
		delete_option( Settings::OPTION );
	}

	/**
	 * The settings error codes added so far.
	 *
	 * @return string[]
	 */
	private static function error_codes() {
		return wp_list_pluck( get_settings_errors( Settings::OPTION ), 'code' );
	}

	/**
	 * The post types the default scan list holds on this site.
	 *
	 * @return string[]
	 */
	private static function default_post_types() {
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		foreach ( array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' ) as $type ) {
			if ( post_type_exists( $type ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return $types;
	}

	/**
	 * The setting is registered in group softglaze_pdft with a sanitize callback.
	 */
	public function test_setting_is_registered_with_a_sanitize_callback() {
		$registered = get_registered_settings();

		$this->assertArrayHasKey( 'softglaze_pdft_settings', $registered );
		$this->assertSame( 'softglaze_pdft', $registered['softglaze_pdft_settings']['group'] );
		$this->assertSame( 'array', $registered['softglaze_pdft_settings']['type'] );
		$this->assertSame( array( Settings::class, 'sanitize' ), $registered['softglaze_pdft_settings']['sanitize_callback'] );
		$this->assertFalse( $registered['softglaze_pdft_settings']['show_in_rest'] );
	}

	/**
	 * options.php checks the plugin capability for this option group.
	 */
	public function test_options_page_uses_the_plugin_capability() {
		$this->assertSame( Plugin::capability(), apply_filters( 'option_page_capability_softglaze_pdft', 'manage_options' ) );

		$filter = static function () {
			return 'edit_others_posts';
		};
		add_filter( 'softglaze_pdft_capability', $filter );
		$this->assertSame( 'edit_others_posts', apply_filters( 'option_page_capability_softglaze_pdft', 'manage_options' ) );
		remove_filter( 'softglaze_pdft_capability', $filter );
	}

	/**
	 * With nothing stored, every key of section 15 exists with its default, and reading writes nothing.
	 */
	public function test_every_key_has_its_default() {
		$expected = array(
			'rule_profile'             => '',
			'custom_cutoff'            => '',
			'archive_prefixes'         => array(),
			'also_local_hosts'         => array(),
			'scan_post_types'          => self::default_post_types(),
			'scan_menus_widgets'       => true,
			'scan_custom_fields'       => false,
			'auto_analyse_uploads'     => true,
			'weekly_rescan'            => false,
			'max_parse_mb'             => 20,
			'sample_pages'             => 5,
			'batch_size'               => 10,
			'time_budget_seconds'      => 20,
			'csv_bom'                  => true,
			'delete_data_on_uninstall' => false,
		);

		$this->assertSame( $expected, Settings::defaults() );
		$this->assertSame( $expected, Settings::all() );
		$this->assertContains( 'post', $expected['scan_post_types'] );
		$this->assertContains( 'page', $expected['scan_post_types'] );
		$this->assertContains( 'wp_navigation', $expected['scan_post_types'] );
		$this->assertFalse( get_option( Settings::OPTION ), 'reading the defaults stores nothing' );
		$this->assertSame( 20, Settings::get( 'max_parse_mb' ) );
	}

	/**
	 * A stored array from an older version keeps its values and gains the new keys with their defaults.
	 */
	public function test_stored_values_win_and_missing_keys_get_defaults() {
		update_option(
			Settings::OPTION,
			array(
				'max_parse_mb' => 64,
				'batch_size'   => 3,
			)
		);

		$all = Settings::all();
		$this->assertSame( 64, $all['max_parse_mb'] );
		$this->assertSame( 3, $all['batch_size'] );
		$this->assertSame( 5, $all['sample_pages'] );
		$this->assertTrue( $all['csv_bom'] );
		$this->assertCount( 15, $all );
	}

	/**
	 * Valid values for every key are accepted and typed.
	 */
	public function test_valid_values_are_accepted() {
		$clean = Settings::sanitize(
			array(
				'rule_profile'             => 'us_title2_small',
				'custom_cutoff'            => '2030-06-01',
				'archive_prefixes'         => "/archive/\n/minutes/2019/",
				'also_local_hosts'         => array( 'Old-Example.ORG', 'cdn.example.org' ),
				'scan_post_types'          => array( 'post', 'page' ),
				'scan_menus_widgets'       => '0',
				'scan_custom_fields'       => '1',
				'auto_analyse_uploads'     => '0',
				'weekly_rescan'            => '1',
				'max_parse_mb'             => '256',
				'sample_pages'             => '1',
				'batch_size'               => '100',
				'time_budget_seconds'      => '5',
				'csv_bom'                  => '0',
				'delete_data_on_uninstall' => '1',
			)
		);

		$this->assertSame(
			array(
				'rule_profile'             => 'us_title2_small',
				'custom_cutoff'            => '2030-06-01',
				'archive_prefixes'         => array( '/archive/', '/minutes/2019/' ),
				'also_local_hosts'         => array( 'old-example.org', 'cdn.example.org' ),
				'scan_post_types'          => array( 'post', 'page' ),
				'scan_menus_widgets'       => false,
				'scan_custom_fields'       => true,
				'auto_analyse_uploads'     => false,
				'weekly_rescan'            => true,
				'max_parse_mb'             => 256,
				'sample_pages'             => 1,
				'batch_size'               => 100,
				'time_budget_seconds'      => 5,
				'csv_bom'                  => false,
				'delete_data_on_uninstall' => true,
			),
			$clean
		);
		$this->assertSame( array(), self::error_codes() );
	}

	/**
	 * The rule profile allow-list is the three shipped profiles and "Not set" (no EU profile in 1.0.0).
	 */
	public function test_rule_profile_allow_list() {
		$this->assertSame( array( '', 'us_title2_large', 'us_title2_small', 'custom' ), Settings::RULE_PROFILES );

		foreach ( array( '', 'us_title2_large', 'us_title2_small', 'custom' ) as $profile ) {
			$this->assertSame( $profile, Settings::sanitize( array( 'rule_profile' => $profile ) )['rule_profile'] );
		}

		update_option( Settings::OPTION, array( 'rule_profile' => 'custom' ) );
		$GLOBALS['wp_settings_errors'] = array();
		foreach ( array( 'eu_wad', 'US_TITLE2_LARGE', '<script>', array( 'custom' ) ) as $bad ) {
			$this->assertSame( 'custom', Settings::sanitize( array( 'rule_profile' => $bad ) )['rule_profile'], 'previous value kept' );
		}
		$this->assertContains( 'softglaze_pdft_rule_profile', self::error_codes() );
	}

	/**
	 * Numbers outside their range, or not whole numbers, keep the previous value.
	 */
	public function test_numbers_are_range_checked() {
		$ranges = array(
			'max_parse_mb'        => array( 1, 256, 20 ),
			'sample_pages'        => array( 1, 20, 5 ),
			'batch_size'          => array( 1, 100, 10 ),
			'time_budget_seconds' => array( 5, 60, 20 ),
		);

		foreach ( $ranges as $key => $range ) {
			list( $min, $max, $default ) = $range;
			$this->assertSame( $min, Settings::sanitize( array( $key => (string) $min ) )[ $key ] );
			$this->assertSame( $max, Settings::sanitize( array( $key => $max ) )[ $key ] );
			foreach ( array( $min - 1, $max + 1, '12abc', '3.5', '', '-5', array( 7 ) ) as $bad ) {
				$GLOBALS['wp_settings_errors'] = array();
				$this->assertSame( $default, Settings::sanitize( array( $key => $bad ) )[ $key ], $key . ' rejects ' . wp_json_encode( $bad ) );
				$this->assertSame( array( 'softglaze_pdft_' . $key ), self::error_codes() );
			}
		}
	}

	/**
	 * The custom cut-off is empty or a real date from 2018-01-01 to 2035-12-31.
	 */
	public function test_custom_cutoff_is_a_valid_date_in_range() {
		foreach ( array( '', '2018-01-01', '2035-12-31', '2027-04-26' ) as $good ) {
			$this->assertSame( $good, Settings::sanitize( array( 'custom_cutoff' => $good ) )['custom_cutoff'] );
		}
		foreach ( array( '2017-12-31', '2036-01-01', '2027-02-30', '2027-4-26', '26/04/2027', 'tomorrow', '2027-04-26 00:00:00' ) as $bad ) {
			$this->assertSame( '', Settings::sanitize( array( 'custom_cutoff' => $bad ) )['custom_cutoff'], $bad );
		}
		$this->assertContains( 'softglaze_pdft_custom_cutoff', self::error_codes() );
	}

	/**
	 * Archive prefixes are URL paths: start with a slash, no query or fragment, at most 20, no duplicates.
	 */
	public function test_archive_prefixes() {
		$clean = Settings::sanitize(
			array(
				'archive_prefixes' => array( '/archive/', 'archive/', 'https://example.org/archive/', '/old?x=1', '/older#top', '/archive/', ' /board minutes/ ', '' ),
			)
		);
		$this->assertSame( array( '/archive/', '/board%20minutes/' ), $clean['archive_prefixes'] );
		$this->assertContains( 'softglaze_pdft_archive_prefixes', self::error_codes() );

		$many = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$many[] = '/archive-' . $i . '/';
		}
		$this->assertCount( 20, Settings::sanitize( array( 'archive_prefixes' => $many ) )['archive_prefixes'] );
	}

	/**
	 * Extra host names are lower-case [a-z0-9.-] host names, at most 20, no duplicates.
	 */
	public function test_also_local_hosts() {
		$clean = Settings::sanitize(
			array(
				'also_local_hosts' => "Example.org\nexample.org\nhttps://old.example.org/\nbad host\nsub.example.org.\n-lead.example.org\nxn--bcher-kva.example\n",
			)
		);
		$this->assertSame( array( 'example.org', 'xn--bcher-kva.example' ), $clean['also_local_hosts'] );
		$this->assertContains( 'softglaze_pdft_also_local_hosts', self::error_codes() );

		$many = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$many[] = 'host' . $i . '.example.org';
		}
		$this->assertCount( 20, Settings::sanitize( array( 'also_local_hosts' => $many ) )['also_local_hosts'] );
	}

	/**
	 * Post types must exist; an empty list is allowed.
	 */
	public function test_scan_post_types_must_exist() {
		$clean = Settings::sanitize( array( 'scan_post_types' => array( 'page', 'no_such_type', 'post', 'page', '<b>post</b>' ) ) );
		$this->assertSame( array( 'page', 'post' ), $clean['scan_post_types'] );

		// The form sends one empty marker so that unticking every box is saved as an empty list.
		$this->assertSame( array(), Settings::sanitize( array( 'scan_post_types' => array( '' ) ) )['scan_post_types'] );
	}

	/**
	 * Booleans accept the values a checkbox and its hidden twin send, and nothing else counts as on.
	 */
	public function test_booleans() {
		foreach ( array( '1', 1, true, 'on', 'yes', 'true' ) as $on ) {
			$this->assertTrue( Settings::sanitize( array( 'scan_custom_fields' => $on ) )['scan_custom_fields'], wp_json_encode( $on ) );
		}
		foreach ( array( '0', 0, false, '', 'off', 'no', 'false', '2', array( '1' ) ) as $off ) {
			$this->assertFalse( Settings::sanitize( array( 'scan_custom_fields' => $off ) )['scan_custom_fields'], wp_json_encode( $off ) );
		}
	}

	/**
	 * A form that sends only some keys leaves the other stored values alone, and unknown keys are dropped.
	 */
	public function test_partial_input_keeps_the_other_values() {
		update_option(
			Settings::OPTION,
			array(
				'rule_profile'     => 'us_title2_large',
				'archive_prefixes' => array( '/archive/' ),
				'max_parse_mb'     => 50,
			)
		);

		$clean = Settings::sanitize(
			array(
				'max_parse_mb' => '30',
				'custom_css'   => 'body { display: none }',
				'evil'         => '<?php echo 1; ?>',
			)
		);

		$this->assertSame( 30, $clean['max_parse_mb'] );
		$this->assertSame( 'us_title2_large', $clean['rule_profile'] );
		$this->assertSame( array( '/archive/' ), $clean['archive_prefixes'] );
		$this->assertArrayNotHasKey( 'custom_css', $clean );
		$this->assertArrayNotHasKey( 'evil', $clean );
		$this->assertSame( array_keys( Settings::defaults() ), array_keys( $clean ) );
	}

	/**
	 * Input that is not an array keeps every stored value.
	 */
	public function test_non_array_input_keeps_everything() {
		update_option( Settings::OPTION, array( 'batch_size' => 7 ) );

		$this->assertSame( Settings::all(), Settings::sanitize( 'batch_size=99' ) );
		$this->assertSame( 7, Settings::sanitize( null )['batch_size'] );
	}

	/**
	 * update_option() goes through the callback, so a bad value never reaches the database, and
	 * the callback is idempotent (add_option() runs it a second time on the first save).
	 */
	public function test_update_option_runs_the_callback() {
		update_option(
			Settings::OPTION,
			array(
				'max_parse_mb'     => '9999',
				'sample_pages'     => '7',
				'also_local_hosts' => 'OLD.example.org',
			)
		);

		$stored = get_option( Settings::OPTION );
		$this->assertSame( 20, $stored['max_parse_mb'] );
		$this->assertSame( 7, $stored['sample_pages'] );
		$this->assertSame( array( 'old.example.org' ), $stored['also_local_hosts'] );
		$this->assertSame( $stored, Settings::sanitize( $stored ), 'sanitizing clean values changes nothing' );
	}

	/**
	 * The Settings tab shows every section in a form posting to
	 * options.php: Rule profile first, then Archive area, Discovery, Analysis limits,
	 * Background analysis, Export and Data on uninstall.
	 */
	public function test_settings_tab_shows_every_section() {
		update_option( Settings::OPTION, array( 'archive_prefixes' => array( '/archive/', '/minutes/old/' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), array( 'max_parse_mb' => 33 ) ) );

		// get_admin_page_title() returns the admin page's $title global; wp-admin sets it before rendering.
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.

		$screen = new Settings_Screen();
		$screen->register_fields();
		ob_start();
		$screen->render();
		$html = ob_get_clean();
		unset( $GLOBALS['title'] );

		$this->assertStringContainsString( '<h1>Foliosift – PDF Accessibility Scanner</h1>', $html );

		$this->assertStringContainsString( 'action="options.php"', $html );
		$this->assertStringContainsString( "name='option_page' value='softglaze_pdft'", $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'Foliosift Settings', $html );
		foreach ( array_keys( Settings::defaults() ) as $key ) {
			$this->assertStringContainsString( 'name="softglaze_pdft_settings[' . $key . ']', $html, $key );
		}
		$this->assertStringContainsString( 'value="33"', $html );
		$this->assertStringContainsString( ">/archive/\n/minutes/old/</textarea>", $html );
		$order = array( '>Rule profile</h2>', '>Archive area</h2>', '>Discovery</h2>', '>Analysis limits</h2>', '>Background analysis</h2>', '>Export</h2>', '>Data on uninstall</h2>' );
		$last  = -1;
		foreach ( $order as $heading ) {
			$this->assertGreaterThan( $last, strpos( $html, $heading ), $heading );
			$last = strpos( $html, $heading );
		}
		$this->assertStringContainsString( esc_html( \SoftGlaze\PdfTriage\Rule_Profiles::settings_help() ), $html, 'The section 2.5 help text.' );
		$this->assertStringContainsString( 'Quoted for information. Not legal advice.', $html );
		$this->assertStringContainsString( 'type="date" id="softglaze-pdft-custom-cutoff" name="softglaze_pdft_settings[custom_cutoff]" value="" min="2018-01-01" max="2035-12-31"', $html );
		$this->assertStringContainsString( 'helps you find, prioritise and document', $html );
		$this->assertDoesNotMatchRegularExpression( '/<textarea[^>]+name="softglaze_pdft_settings\[(?!archive_prefixes|also_local_hosts)/', $html, 'No free-form field but the two lists of paths and host names.' );
	}
}
