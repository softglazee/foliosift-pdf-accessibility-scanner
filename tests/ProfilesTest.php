<?php
/**
 * The rule profiles, their cut-off dates, the quoted rule text and the staff questions.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Classifier;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Settings;

/**
 * Cut-offs per profile and time zone, custom-date validation, and the legal text against
 * tests/data/reference-text.md byte for byte.
 */
class ProfilesTest extends WP_UnitTestCase {

	/**
	 * The reference text, tests/data/reference-text.md.
	 *
	 * @return string
	 */
	private static function blueprint() {
		$path = dirname( __DIR__ ) . '/tests/data/reference-text.md';
		$text = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads a local file.
		if ( false === $text ) {
			throw new RuntimeException( 'Cannot read ' . $path );
		}
		return $text;
	}

	/**
	 * The blockquotes of reference sections 2.1 to 2.3, one array of paragraphs per block, with the
	 * Markdown emphasis removed.
	 *
	 * @return array<int, string[]>
	 */
	private static function blueprint_quote_blocks() {
		$text  = self::blueprint();
		$start = strpos( $text, '### §2.1 ' );
		$end   = strpos( $text, '### §2.4 ' );
		$part  = substr( $text, $start, $end - $start );

		$blocks  = array();
		$current = array();
		foreach ( explode( "\n", $part ) as $line ) {
			if ( 0 === strpos( $line, '>' ) ) {
				$body = ltrim( substr( $line, 1 ), ' ' );
				if ( '' !== $body ) {
					$current[] = str_replace( '*', '', $body );
				}
			} elseif ( array() !== $current ) {
				$blocks[] = $current;
				$current  = array();
			}
		}
		if ( array() !== $current ) {
			$blocks[] = $current;
		}
		return $blocks;
	}

	/**
	 * The first blockquote line after a bold lead-in in reference section 2.5.
	 *
	 * @param string $lead Bold lead-in text.
	 * @return string
	 */
	private static function blueprint_section_25_string( $lead ) {
		$text = self::blueprint();
		$pos  = strpos( $text, '**' . $lead . '**' );
		if ( false === $pos ) {
			throw new RuntimeException( 'Lead-in not found: ' . $lead );
		}
		preg_match( '/\n> ([^\n]+)/', $text, $m, 0, $pos );
		return $m[1];
	}

	/**
	 * Every PHP file of the plugin we wrote (not the bundled library).
	 *
	 * @return string[]
	 */
	private static function plugin_php_files() {
		$root  = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner';
		$files = array( $root . '/foliosift-pdf-accessibility-scanner.php', $root . '/uninstall.php' );
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		return array_filter( $files, 'is_file' );
	}

	/**
	 * Midnight of a date in a zone, as the UTC value the classifier compares with.
	 *
	 * @param string $local Y-m-d H:i:s in the zone.
	 * @param string $zone  Time zone name.
	 * @return string
	 */
	private static function utc( $local, $zone ) {
		return ( new DateTimeImmutable( $local, new DateTimeZone( $zone ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The shipped profiles are exactly the four of 1.0.0, and the settings allow-list agrees.
	 */
	public function test_profiles_shipped_in_1_0_0() {
		$this->assertSame( array( '', 'us_title2_large', 'us_title2_small', 'custom' ), Rule_Profiles::keys() );
		$this->assertSame( array_keys( Rule_Profiles::all() ), Rule_Profiles::keys() );
		$this->assertSame( Settings::RULE_PROFILES, Rule_Profiles::keys(), 'The Settings allow-list and the profiles agree.' );
		$this->assertFalse( Rule_Profiles::exists( 'eu_wad' ) );
		$this->assertNull( Rule_Profiles::get( 'eu_wad' ) );
		$this->assertArrayNotHasKey( 'eu_wad', Rule_Profiles::all() );
		$this->assertTrue( Rule_Profiles::exists( '' ) );
		$this->assertFalse( Rule_Profiles::exists( null ) );
		$this->assertFalse( Rule_Profiles::exists( 'US_TITLE2_LARGE' ) );
	}

	/**
	 * No EU profile and no EU question anywhere in the plugin.
	 */
	public function test_no_eu_profile_or_question_anywhere() {
		foreach ( self::plugin_php_files() as $file ) {
			$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads plugin source.
			$this->assertDoesNotMatchRegularExpression( '/eu_wad|q1_eu|Q1-EU|active administrative processes|2016\/2102|eur-lex/i', $source, basename( $file ) );
		}
		$this->assertArrayNotHasKey( 'q1_eu', Rule_Profiles::questions() );

		update_option( Settings::OPTION, array( 'rule_profile' => 'us_title2_small' ) );
		$clean = Settings::sanitize( array( 'rule_profile' => 'eu_wad' ) );
		$this->assertSame( 'us_title2_small', $clean['rule_profile'], 'eu_wad is refused and the previous profile kept.' );
		delete_option( Settings::OPTION );
	}

	/**
	 * Cut-off dates per profile: the archive cut-off is the same date, the archive
	 * area is required, the in-use question is Q1-US.
	 */
	public function test_cutoff_dates_per_profile() {
		$this->assertSame( '2027-04-26', Rule_Profiles::cutoff_date( 'us_title2_large' ) );
		$this->assertSame( '2028-04-26', Rule_Profiles::cutoff_date( 'us_title2_small' ) );
		$this->assertSame( '2027-04-26', Rule_Profiles::cutoff_date( 'us_title2_large', '2030-01-01' ), 'The custom date is for the custom profile only.' );
		$this->assertSame( '2031-07-01', Rule_Profiles::cutoff_date( 'custom', '2031-07-01' ) );
		$this->assertNull( Rule_Profiles::cutoff_date( 'custom', '' ) );
		$this->assertNull( Rule_Profiles::cutoff_date( 'custom', '2036-01-01' ) );
		$this->assertNull( Rule_Profiles::cutoff_date( '' ) );
		$this->assertNull( Rule_Profiles::cutoff_date( 'eu_wad' ) );

		foreach ( array( 'us_title2_large', 'us_title2_small', 'custom' ) as $key ) {
			$profile = Rule_Profiles::get( $key );
			$this->assertSame( Rule_Profiles::cutoff_date( $key, '2031-07-01' ), Rule_Profiles::archive_cutoff_date( $key, '2031-07-01' ), $key );
			$this->assertTrue( $profile['archive_area_required'], $key );
			$this->assertSame( 'q1_us', $profile['in_use_question'], $key );
			$this->assertSame( array( '35.201(b)', '35.104-conventional' ), $profile['checklists']['preexisting'], $key );
			$this->assertSame( array( '35.201(a)', '35.104-archived' ), $profile['checklists']['archived'], $key );
			$this->assertSame( '35.200(b)', $profile['dates_quote'], $key );
		}
		$this->assertSame( '2027-04-26', Rule_Profiles::get( 'us_title2_large' )['cutoff'] );
		$this->assertSame( '2028-04-26', Rule_Profiles::get( 'us_title2_small' )['cutoff'] );
		$this->assertNull( Rule_Profiles::get( 'custom' )['cutoff'], 'Entered in Settings.' );

		$not_set = Rule_Profiles::get( '' );
		$this->assertSame( 'Not set', $not_set['label'] );
		$this->assertNull( $not_set['cutoff'] );
		$this->assertNull( Rule_Profiles::archive_cutoff_date( '' ) );
		$this->assertSame( array(), $not_set['checklists'] );
	}

	/**
	 * Labels: the law spelled out instead of "U.S. ADA".
	 */
	public function test_profile_labels() {
		$this->assertSame( 'Title II of the Americans with Disabilities Act (ADA): public entity with a total population of 50,000 or more (rule date April 26, 2027)', Rule_Profiles::label( 'us_title2_large' ) );
		$this->assertSame( 'Title II of the Americans with Disabilities Act (ADA): total population under 50,000, or a special district government (rule date April 26, 2028)', Rule_Profiles::label( 'us_title2_small' ) );
		$this->assertSame( 'Title II logic with a date you enter (for example if the rule\'s dates change again)', Rule_Profiles::label( 'custom' ) );
		$this->assertSame( 'Not set', Rule_Profiles::label( '' ) );
		$this->assertSame( '', Rule_Profiles::label( 'eu_wad' ) );

		// "ADA" only as "the Americans with Disabilities Act (ADA)" or in the site name ADA.gov.
		foreach ( self::plugin_php_files() as $file ) {
			$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads plugin source.
			$source = str_replace( array( 'the Americans with Disabilities Act (ADA)', 'ADA.gov' ), '', $source );
			$this->assertDoesNotMatchRegularExpression( '/\bADA\b/', $source, basename( $file ) );
		}
	}

	/**
	 * Rows 14 and 15 of the decision table in America/Chicago: midnight in site time is the boundary, so in
	 * UTC the cut-off falls at 05:00 (daylight time) and 23:59 on the day before is still before it.
	 */
	public function test_boundary_rows_14_and_15_in_chicago() {
		$zone   = new DateTimeZone( 'America/Chicago' );
		$cutoff = Rule_Profiles::cutoff_gmt( '2027-04-26', $zone );
		$this->assertSame( '2027-04-26 05:00:00', $cutoff );

		$row14 = self::utc( '2027-04-26 00:00:00', 'America/Chicago' );
		$row15 = self::utc( '2027-04-25 23:59:00', 'America/Chicago' );
		$this->assertSame( '2027-04-26 05:00:00', $row14 );
		$this->assertSame( '2027-04-26 04:59:00', $row15 );
		$this->assertFalse( Rule_Profiles::is_before( $row14, $cutoff ), 'Row 14: on the cut-off is not before it.' );
		$this->assertTrue( Rule_Profiles::is_before( $row15, $cutoff ), 'Row 15: one minute before midnight in site time.' );
		$this->assertTrue( Rule_Profiles::is_before( '2027-04-26 04:59:59', $cutoff ) );
		$this->assertFalse( Rule_Profiles::is_before( '2027-04-26 05:00:01', $cutoff ) );

		$this->assertSame( array( 'fix', 'probably_exempt' ), $this->boundary_suggestions( 'America/Chicago' ) );

		// Winter: the same zone is six hours behind UTC, so the offset follows the date.
		$this->assertSame( '2027-01-15 06:00:00', Rule_Profiles::cutoff_gmt( '2027-01-15', $zone ) );
		$this->assertSame( '2028-04-26 05:00:00', Rule_Profiles::cutoff_gmt( Rule_Profiles::cutoff_date( 'us_title2_small' ), $zone ) );
	}

	/**
	 * The same boundary east of UTC (Asia/Karachi, UTC+5): the cut-off falls at 19:00 UTC on the
	 * day before, where a comparison of UTC dates would be a day late.
	 */
	public function test_boundary_east_of_utc() {
		$zone   = new DateTimeZone( 'Asia/Karachi' );
		$cutoff = Rule_Profiles::cutoff_gmt( '2027-04-26', $zone );
		$this->assertSame( '2027-04-25 19:00:00', $cutoff );

		$on     = self::utc( '2027-04-26 00:00:00', 'Asia/Karachi' );
		$before = self::utc( '2027-04-25 23:59:00', 'Asia/Karachi' );
		$this->assertSame( '2027-04-25 19:00:00', $on );
		$this->assertSame( '2027-04-25 18:59:00', $before );
		$this->assertFalse( Rule_Profiles::is_before( $on, $cutoff ) );
		$this->assertTrue( Rule_Profiles::is_before( $before, $cutoff ) );
		$this->assertFalse( Rule_Profiles::is_before( '2027-04-25 20:00:00', $cutoff ), 'Still 25 April in UTC, but 26 April in Karachi.' );

		$this->assertSame( array( 'fix', 'probably_exempt' ), $this->boundary_suggestions( 'Asia/Karachi' ) );

		$this->assertSame( '2027-04-26 00:00:00', Rule_Profiles::cutoff_gmt( '2027-04-26', new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Suggestions for rows 14 and 15 classified in one time zone.
	 *
	 * @param string $zone_name Time zone name.
	 * @return string[]
	 */
	private function boundary_suggestions( $zone_name ) {
		$classifier = new Classifier( new DateTimeZone( $zone_name ) );
		$out        = array();
		foreach ( array( '2027-04-26 00:00:00', '2027-04-25 23:59:00' ) as $local ) {
			$posted = self::utc( $local, $zone_name );
			$row    = array(
				'source'         => 'media',
				'uploaded_gmt'   => $posted,
				'first_seen_gmt' => $posted,
				'answer_in_use'  => 'no',
				'usage_active'   => '1',
			);
			$usage  = array(
				array(
					'object_type'     => 'post',
					'context'         => 'content',
					'post_status'     => 'publish',
					'in_archive_area' => '0',
					'title'           => 'News',
					'slug'            => 'news',
				),
			);
			$out[]  = $classifier->classify( $row, $usage, 'us_title2_large', '' )['suggestion'];
		}
		return $out;
	}

	/**
	 * Custom cut-off: a real Y-m-d date from 2018-01-01 to 2035-12-31, the same rule as Settings.
	 */
	public function test_custom_cutoff_validation() {
		$valid   = array( '2018-01-01', '2035-12-31', '2027-04-26', '2028-02-29' );
		$invalid = array( '2017-12-31', '2036-01-01', '2027-02-30', '2027-02-29', '2027-4-26', '27-04-26', '2027/04/26', ' 2027-04-26', '2027-04-26 00:00', '', 'tomorrow', null, 20270426, array( '2027-04-26' ) );

		foreach ( $valid as $date ) {
			$this->assertTrue( Rule_Profiles::is_valid_custom_cutoff( $date ), $date );
			$this->assertSame( $date, Rule_Profiles::cutoff_date( 'custom', $date ), $date );
		}
		foreach ( $invalid as $date ) {
			$this->assertFalse( Rule_Profiles::is_valid_custom_cutoff( $date ), var_export( $date, true ) );
			$this->assertNull( Rule_Profiles::cutoff_date( 'custom', $date ), var_export( $date, true ) );
		}
		$this->assertSame( array( Settings::CUTOFF_MIN, Settings::CUTOFF_MAX ), array( Rule_Profiles::CUSTOM_MIN, Rule_Profiles::CUSTOM_MAX ) );

		// The Settings sanitizer accepts and refuses the same edges.
		update_option( Settings::OPTION, array( 'custom_cutoff' => '2030-06-01' ) );
		foreach ( array( '2018-01-01', '2035-12-31' ) as $date ) {
			$this->assertSame( $date, Settings::sanitize( array( 'custom_cutoff' => $date ) )['custom_cutoff'], $date );
		}
		foreach ( array( '2017-12-31', '2036-01-01', '2027-02-30' ) as $date ) {
			$this->assertSame( '2030-06-01', Settings::sanitize( array( 'custom_cutoff' => $date ) )['custom_cutoff'], $date );
		}
		delete_option( Settings::OPTION );

		// A bad date or zone input never produces a cut-off moment.
		$this->assertNull( Rule_Profiles::cutoff_gmt( '2027-02-30', new DateTimeZone( 'UTC' ) ) );
		$this->assertNull( Rule_Profiles::cutoff_gmt( '', new DateTimeZone( 'UTC' ) ) );
		$this->assertFalse( Rule_Profiles::is_before( '', '2027-04-26 05:00:00' ) );
		$this->assertFalse( Rule_Profiles::is_before( 'yesterday', '2027-04-26 05:00:00' ) );
		$this->assertFalse( Rule_Profiles::is_before( '0000-00-00 00:00:00', '2027-04-26 05:00:00' ) );
		$this->assertFalse( Rule_Profiles::is_before( '2019-03-01 12:00:00', null ) );
	}

	/**
	 * The quoted rule text equals reference sections 2.1 to 2.3 byte for byte, block by block.
	 */
	public function test_quoted_text_equals_the_blueprint_byte_for_byte() {
		$blocks = self::blueprint_quote_blocks();
		$quotes = array_values( Rule_Profiles::quotes() );
		$this->assertCount( 5, $blocks, 'Reference sections 2.1 to 2.3 hold five blockquotes.' );
		$this->assertCount( 5, $quotes );
		$this->assertSame( array( '35.200(b)', '35.201(a)', '35.104-archived', '35.201(b)', '35.104-conventional' ), array_keys( Rule_Profiles::quotes() ) );

		foreach ( $quotes as $i => $quote ) {
			$plugin = $quote['paragraphs'];
			if ( '' !== $quote['section_label'] ) {
				$plugin[0] = $quote['section_label'] . ' ' . $plugin[0];
			}
			$this->assertSame( $blocks[ $i ], $plugin, 'Block ' . ( $i + 1 ) . ' (' . $quote['citation'] . ')' );
			foreach ( $plugin as $j => $paragraph ) {
				$this->assertSame( bin2hex( $blocks[ $i ][ $j ] ), bin2hex( $paragraph ), 'Bytes of block ' . ( $i + 1 ) . ' paragraph ' . ( $j + 1 ) );
			}
		}

		// The regulation's own punctuation is kept: the em dash, the section signs, the eCFR's quotation marks.
		$all = implode( "\n", array_merge( ...array_column( $quotes, 'paragraphs' ) ) );
		$this->assertStringContainsString( "web content that\u{2014}", $all );
		$this->assertStringContainsString( "\u{00A7} 35.104.", $all );
		$this->assertStringContainsString( "(\u{201C}PDF\u{201D})", $all );
		$this->assertStringNotContainsString( '("PDF")', $all );
	}

	/**
	 * Each block names its citation and its eCFR page (links only, never requested), and each quoted
	 * paragraph is a translatable string with the translators comment.
	 */
	public function test_citations_and_translators_comments() {
		$expected = array(
			'35.200(b)'           => array( '28 CFR 35.200(b)', 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.200' ),
			'35.201(a)'           => array( '28 CFR 35.201(a)', 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.201' ),
			'35.104-archived'     => array( '28 CFR 35.104', 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.104' ),
			'35.201(b)'           => array( '28 CFR 35.201(b)', 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.201' ),
			'35.104-conventional' => array( '28 CFR 35.104', 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.104' ),
		);
		foreach ( Rule_Profiles::quotes() as $id => $quote ) {
			$this->assertSame( $expected[ $id ], array( $quote['citation'], $quote['url'] ), $id );
		}
		$this->assertSame( 'AG Order No. 6742-2026, 91 FR 20912, Apr. 20, 2026', Rule_Profiles::quote( '35.200(b)' )['amended_by'] );
		$this->assertNull( Rule_Profiles::quote( 'eu-1-4' ) );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner/includes/class-rule-profiles.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads plugin source.
		preg_match_all( "~/\\* translators: quoted regulation text; translate faithfully \\*/\\s*__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'foliosift-pdf-accessibility-scanner'\\s*\\)~", $source, $m );
		$commented = array_map(
			static function ( $literal ) {
				return str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $literal );
			},
			$m[1]
		);
		$paragraphs = array_merge( ...array_column( array_values( Rule_Profiles::quotes() ), 'paragraphs' ) );
		$this->assertCount( 11, $paragraphs );
		$this->assertSame( $paragraphs, $commented, 'Every quoted paragraph, in order, carries the translators comment.' );
	}

	/**
	 * Section 2.5: the label, the Settings help text, and the label on every profile.
	 */
	public function test_section_2_5_strings_and_the_label_on_every_profile() {
		$label = self::blueprint_section_25_string( 'Label above every block of quoted rule text and every exception checklist:' );
		$help  = self::blueprint_section_25_string( 'On the Settings rule-profile field:' );
		$this->assertSame( 'Quoted for information. Not legal advice.', $label );
		$this->assertSame( $label, Rule_Profiles::not_legal_advice_label() );
		$this->assertSame( $help, Rule_Profiles::settings_help() );

		foreach ( Rule_Profiles::all() as $key => $profile ) {
			$this->assertSame( $label, $profile['notice'], 'Profile "' . $key . '" carries the label.' );
		}
	}

	/**
	 * The ADA.gov sentence is guidance, labelled as such, and never part of a quote block.
	 */
	public function test_ada_gov_guidance_is_not_presented_as_regulation_text() {
		$guidance = Rule_Profiles::ada_guidance();
		$this->assertSame( 'Guidance from ADA.gov, not regulation text', $guidance['label'] );
		$this->assertSame( 'https://www.ada.gov/resources/2024-03-08-web-rule/', $guidance['url'] );
		$this->assertStringContainsString( '"would not qualify for the exception anymore"', $guidance['text'] );

		foreach ( Rule_Profiles::quotes() as $id => $quote ) {
			foreach ( $quote['paragraphs'] as $paragraph ) {
				$this->assertStringNotContainsString( 'anymore', $paragraph, $id );
				$this->assertStringNotContainsString( 'ADA.gov', $paragraph, $id );
			}
		}
	}

	/**
	 * The staff questions equal the reference text (Q1-US, Q2, Q3, Q4, Q5; no Q1-EU).
	 */
	public function test_staff_questions_equal_the_blueprint() {
		preg_match_all( '/^- \*\*(Q1-US|Q1-EU|Q2|Q3|Q4|Q5) \([^)]*\):\*\* "([^"]*)"/m', self::blueprint(), $m, PREG_SET_ORDER );
		$blueprint = array();
		foreach ( $m as $match ) {
			$blueprint[ $match[1] ] = $match[2];
		}
		$this->assertCount( 6, $blueprint );

		$questions = Rule_Profiles::questions();
		$this->assertSame( array( 'q1_us', 'q2', 'q3', 'q4', 'q5' ), array_keys( $questions ) );
		$this->assertSame( $blueprint['Q1-US'], $questions['q1_us'] );
		$this->assertSame( $blueprint['Q2'], $questions['q2'] );
		$this->assertSame( $blueprint['Q3'], $questions['q3'] );
		$this->assertSame( $blueprint['Q4'], $questions['q4'] );
		$this->assertSame( str_replace( '{cut-off date}', '%s', $blueprint['Q5'] ), $questions['q5'] );
		$this->assertSame( str_replace( '{cut-off date}', 'April 26, 2027', $blueprint['Q5'] ), Rule_Profiles::question( 'q5', 'April 26, 2027' ) );
		$this->assertSame( $blueprint['Q2'], Rule_Profiles::question( 'q2' ) );
		$this->assertSame( '', Rule_Profiles::question( 'q1_eu' ) );
		$this->assertSame( array( 'yes', 'no', 'unsure' ), Rule_Profiles::ANSWERS );
	}

	/**
	 * Q5 is asked only when the posted date is on or after the cut-off.
	 */
	public function test_q5_is_asked_only_from_the_cutoff_on() {
		$zone = new DateTimeZone( 'America/Chicago' );
		$this->assertFalse( Rule_Profiles::asks_paper_original( '2027-04-26 04:59:00', 'us_title2_large', '', $zone ) );
		$this->assertTrue( Rule_Profiles::asks_paper_original( '2027-04-26 05:00:00', 'us_title2_large', '', $zone ) );
		$this->assertTrue( Rule_Profiles::asks_paper_original( '2028-01-01 00:00:00', 'us_title2_large', '', $zone ) );
		$this->assertFalse( Rule_Profiles::asks_paper_original( '2028-01-01 00:00:00', '', '', $zone ), 'No profile, no question.' );
		$this->assertFalse( Rule_Profiles::asks_paper_original( '', 'us_title2_large', '', $zone ) );
	}
}
