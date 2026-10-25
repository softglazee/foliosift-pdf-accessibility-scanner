<?php
/**
 * Rule profiles, their cut-off dates, the quoted rule text and the staff questions
 * (blueprint sections 2, 8.1 and 8.2).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rule profiles shipped in 1.0.0 and the legal text they quote.
 *
 * The rule text is quoted verbatim from the eCFR, with the regulation's own punctuation (the
 * 28 CFR 35.104 definition ends in an em dash, the sections are cited with section signs and the
 * definition of conventional electronic documents uses curly quotation marks), which is why this
 * is the one file the punctuation check skips. The quotes equal blueprint sections 2.1
 * to 2.3 byte for byte (ProfilesTest) and were re-checked against the eCFR in Phase 5a. They are
 * information, never advice: every place that shows them also shows not_legal_advice_label().
 *
 * There is no profile for the EU Web Accessibility Directive in 1.0.0 (blueprint O7).
 *
 * Nothing here reads WordPress state: the site's time zone and the custom date are passed in.
 */
final class Rule_Profiles {

	/**
	 * Profile keys in Settings order: "Not set" first, then the shipped profiles.
	 */
	const KEYS = array( '', 'us_title2_large', 'us_title2_small', 'custom' );

	/**
	 * Fixed cut-off dates (Y-m-d) from 28 CFR 35.200(b)(1) and (2).
	 */
	const CUTOFFS = array(
		'us_title2_large' => '2027-04-26',
		'us_title2_small' => '2028-04-26',
	);

	/**
	 * Earliest custom cut-off date; the same bound the Settings sanitizer applies.
	 */
	const CUSTOM_MIN = Settings::CUTOFF_MIN;

	/**
	 * Latest custom cut-off date.
	 */
	const CUSTOM_MAX = Settings::CUTOFF_MAX;

	/**
	 * Answers a staff question can have; unanswered is NULL.
	 */
	const ANSWERS = array( 'yes', 'no', 'unsure' );

	/**
	 * The eCFR pages of the quoted sections. Links only: the plugin never requests them.
	 */
	const ECFR_URLS = array(
		'35.104' => 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.104',
		'35.200' => 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.200',
		'35.201' => 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.201',
	);

	/**
	 * The Department of Justice fact sheet on the rule. A link only.
	 */
	const ADA_GOV_URL = 'https://www.ada.gov/resources/2024-03-08-web-rule/';

	/**
	 * Every profile key.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return self::KEYS;
	}

	/**
	 * Whether a value is a shipped profile key ('' included).
	 *
	 * @param mixed $key Candidate key.
	 * @return bool
	 */
	public static function exists( $key ) {
		return is_string( $key ) && in_array( $key, self::KEYS, true );
	}

	/**
	 * Every profile, keyed by its key.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all() {
		$profiles = array();
		foreach ( self::KEYS as $key ) {
			$profiles[ $key ] = self::build( $key );
		}
		return $profiles;
	}

	/**
	 * One profile.
	 *
	 * @param mixed $key Profile key.
	 * @return array<string, mixed>|null Null for a key that is not shipped.
	 */
	public static function get( $key ) {
		return self::exists( $key ) ? self::build( $key ) : null;
	}

	/**
	 * The label of a profile in Settings (blueprint section 8.1).
	 *
	 * The two Title II labels spell the law out, because the screens that show them may not
	 * mention it before.
	 *
	 * @param mixed $key Profile key.
	 * @return string '' for a key that is not shipped.
	 */
	public static function label( $key ) {
		if ( ! self::exists( $key ) ) {
			return '';
		}
		$labels = array(
			''                => __( 'Not set', 'foliosift-pdf-accessibility-scanner' ),
			'us_title2_large' => __( 'Title II of the Americans with Disabilities Act (ADA): public entity with a total population of 50,000 or more (rule date April 26, 2027)', 'foliosift-pdf-accessibility-scanner' ),
			'us_title2_small' => __( 'Title II of the Americans with Disabilities Act (ADA): total population under 50,000, or a special district government (rule date April 26, 2028)', 'foliosift-pdf-accessibility-scanner' ),
			'custom'          => __( 'Title II logic with a date you enter (for example if the rule\'s dates change again)', 'foliosift-pdf-accessibility-scanner' ),
		);
		return $labels[ $key ];
	}

	/**
	 * The cut-off date of a profile: the fixed date, the valid custom date, or none.
	 *
	 * @param mixed $key           Profile key.
	 * @param mixed $custom_cutoff The custom_cutoff setting (used by the custom profile only).
	 * @return string|null Y-m-d, or null when the profile has no cut-off.
	 */
	public static function cutoff_date( $key, $custom_cutoff = '' ) {
		if ( ! self::exists( $key ) ) {
			return null;
		}
		if ( isset( self::CUTOFFS[ $key ] ) ) {
			return self::CUTOFFS[ $key ];
		}
		if ( 'custom' === $key && self::is_valid_custom_cutoff( $custom_cutoff ) ) {
			return $custom_cutoff;
		}
		return null;
	}

	/**
	 * The archive cut-off: for every Title II profile the same date as the cut-off (section 8.1).
	 *
	 * @param mixed $key           Profile key.
	 * @param mixed $custom_cutoff The custom_cutoff setting.
	 * @return string|null Y-m-d, or null.
	 */
	public static function archive_cutoff_date( $key, $custom_cutoff = '' ) {
		return self::cutoff_date( $key, $custom_cutoff );
	}

	/**
	 * Whether a custom cut-off is a real Y-m-d date from CUSTOM_MIN to CUSTOM_MAX.
	 *
	 * @param mixed $value Candidate date.
	 * @return bool
	 */
	public static function is_valid_custom_cutoff( $value ) {
		return self::is_date( $value ) && $value >= self::CUSTOM_MIN && $value <= self::CUSTOM_MAX;
	}

	/**
	 * The moment a cut-off date begins: 00:00 on that date in the site's time zone, in UTC.
	 *
	 * "Before the cut-off" means strictly before this moment (section 8.1). Stored dates are UTC,
	 * so the comparison is made in UTC; in a time zone east of UTC the moment falls on the day
	 * before. On a date whose midnight a daylight-saving change skips, the day begins at the first
	 * time that exists.
	 *
	 * @param mixed         $date     Y-m-d.
	 * @param \DateTimeZone $timezone The site's time zone.
	 * @return string|null Y-m-d H:i:s in UTC, or null for an invalid date.
	 */
	public static function cutoff_gmt( $date, \DateTimeZone $timezone ) {
		if ( ! self::is_date( $date ) ) {
			return null;
		}
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
		if ( false === $start ) {
			return null;
		}
		return $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether a stored UTC datetime is strictly before a cut-off moment from cutoff_gmt().
	 *
	 * @param mixed $gmt        Y-m-d H:i:s in UTC.
	 * @param mixed $cutoff_gmt Y-m-d H:i:s in UTC.
	 * @return bool False when either value is not a valid datetime.
	 */
	public static function is_before( $gmt, $cutoff_gmt ) {
		return self::is_datetime( $gmt ) && self::is_datetime( $cutoff_gmt ) && $gmt < $cutoff_gmt;
	}

	/**
	 * Whether Q5 (paper original) is asked: only when the posted date is on or after the cut-off.
	 *
	 * @param mixed         $posted_gmt    Posted date, Y-m-d H:i:s in UTC.
	 * @param mixed         $key           Profile key.
	 * @param mixed         $custom_cutoff The custom_cutoff setting.
	 * @param \DateTimeZone $timezone      The site's time zone.
	 * @return bool
	 */
	public static function asks_paper_original( $posted_gmt, $key, $custom_cutoff, \DateTimeZone $timezone ) {
		$date = self::cutoff_date( $key, $custom_cutoff );
		if ( null === $date || ! self::is_datetime( $posted_gmt ) ) {
			return false;
		}
		return ! self::is_before( $posted_gmt, self::cutoff_gmt( $date, $timezone ) );
	}

	/**
	 * Whether a value is a real calendar date written Y-m-d.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_date( $value ) {
		return is_string( $value )
			&& 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Whether a value is a real datetime written Y-m-d H:i:s, as the tables store it.
	 *
	 * @param mixed $value Candidate.
	 * @return bool False for NULL, '' and MySQL's zero date.
	 */
	public static function is_datetime( $value ) {
		return is_string( $value )
			&& 1 === preg_match( '/^(\d{4}-\d{2}-\d{2}) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $value, $parts )
			&& self::is_date( $parts[1] );
	}

	/**
	 * The quoted rule text, in the order of blueprint sections 2.1 to 2.3.
	 *
	 * Each block: its citation, its eCFR page, the section label shown before the first paragraph
	 * ('' when there is none) and its paragraphs. The ellipses in the 35.200(b) block mark the
	 * parts of the sentences that are not quoted.
	 *
	 * @return array<string, array{citation: string, url: string, section_label: string, paragraphs: string[], amended_by?: string}>
	 */
	public static function quotes() {
		return array(
			'35.200(b)'           => array(
				'citation'      => '28 CFR 35.200(b)',
				'url'           => self::ECFR_URLS['35.200'],
				'section_label' => '',
				'amended_by'    => 'AG Order No. 6742-2026, 91 FR 20912, Apr. 20, 2026',
				'paragraphs'    => array(
					/* translators: quoted regulation text; translate faithfully */
					__( '(1) Beginning April 26, 2027, a public entity, other than a special district government, with a total population of 50,000 or more shall ensure that the web content and mobile apps that the public entity provides or makes available, directly or through contractual, licensing, or other arrangements, comply with Level A and Level AA success criteria and conformance requirements specified in WCAG 2.1, unless …', 'foliosift-pdf-accessibility-scanner' ),
					/* translators: quoted regulation text; translate faithfully */
					__( '(2) Beginning April 26, 2028, a public entity with a total population of less than 50,000 or any public entity that is a special district government shall ensure that …', 'foliosift-pdf-accessibility-scanner' ),
				),
			),
			'35.201(a)'           => array(
				'citation'      => '28 CFR 35.201(a)',
				'url'           => self::ECFR_URLS['35.201'],
				'section_label' => '§ 35.201',
				'paragraphs'    => array(
					/* translators: quoted regulation text; translate faithfully */
					__( 'The requirements of § 35.200 do not apply to the following:', 'foliosift-pdf-accessibility-scanner' ),
					/* translators: quoted regulation text; translate faithfully */
					__( '(a) Archived web content. Archived web content as defined in § 35.104.', 'foliosift-pdf-accessibility-scanner' ),
				),
			),
			'35.104-archived'     => array(
				'citation'      => '28 CFR 35.104',
				'url'           => self::ECFR_URLS['35.104'],
				'section_label' => '§ 35.104',
				'paragraphs'    => array(
					/* translators: quoted regulation text; translate faithfully */
					__( 'Archived web content means web content that—', 'foliosift-pdf-accessibility-scanner' ),
					/* translators: quoted regulation text; translate faithfully */
					__( '(1) Was created before the date the public entity is required to comply with subpart H of this part, reproduces paper documents created before the date the public entity is required to comply with subpart H, or reproduces the contents of other physical media created before the date the public entity is required to comply with subpart H;', 'foliosift-pdf-accessibility-scanner' ),
					/* translators: quoted regulation text; translate faithfully */
					__( '(2) Is retained exclusively for reference, research, or recordkeeping;', 'foliosift-pdf-accessibility-scanner' ),
					/* translators: quoted regulation text; translate faithfully */
					__( '(3) Is not altered or updated after the date of archiving; and', 'foliosift-pdf-accessibility-scanner' ),
					/* translators: quoted regulation text; translate faithfully */
					__( '(4) Is organized and stored in a dedicated area or areas clearly identified as being archived.', 'foliosift-pdf-accessibility-scanner' ),
				),
			),
			'35.201(b)'           => array(
				'citation'      => '28 CFR 35.201(b)',
				'url'           => self::ECFR_URLS['35.201'],
				'section_label' => '',
				'paragraphs'    => array(
					/* translators: quoted regulation text; translate faithfully */
					__( '(b) Preexisting conventional electronic documents. Conventional electronic documents that are available as part of a public entity\'s web content or mobile apps before the date the public entity is required to comply with this subpart, unless such documents are currently used to apply for, gain access to, or participate in the public entity\'s services, programs, or activities.', 'foliosift-pdf-accessibility-scanner' ),
				),
			),
			'35.104-conventional' => array(
				'citation'      => '28 CFR 35.104',
				'url'           => self::ECFR_URLS['35.104'],
				'section_label' => '§ 35.104',
				'paragraphs'    => array(
					/* translators: quoted regulation text; translate faithfully */
					__( 'Conventional electronic documents means web content or content in mobile apps that is in the following electronic file formats: portable document formats (“PDF”), word processor file formats, presentation file formats, and spreadsheet file formats.', 'foliosift-pdf-accessibility-scanner' ),
				),
			),
		);
	}

	/**
	 * One quote block.
	 *
	 * @param string $id Block ID, for example '35.201(b)'.
	 * @return array<string, mixed>|null
	 */
	public static function quote( $id ) {
		$quotes = self::quotes();
		return is_string( $id ) && isset( $quotes[ $id ] ) ? $quotes[ $id ] : null;
	}

	/**
	 * The label above every block of quoted rule text and every exception checklist (section 2.5).
	 *
	 * @return string
	 */
	public static function not_legal_advice_label() {
		return __( 'Quoted for information. Not legal advice.', 'foliosift-pdf-accessibility-scanner' );
	}

	/**
	 * The help text of the Settings rule-profile field (section 2.5).
	 *
	 * @return string
	 */
	public static function settings_help() {
		return __( 'The dates and exceptions below are quoted from the Electronic Code of Federal Regulations (eCFR) as retrieved on 25 October 2026. Rules can change. Choose the profile that your organisation has decided applies to it.', 'foliosift-pdf-accessibility-scanner' );
	}

	/**
	 * The ADA.gov guidance on edited documents (section 2.3), presented as guidance from that site,
	 * never as regulation text and never inside a quote block.
	 *
	 * @return array{label: string, text: string, url: string}
	 */
	public static function ada_guidance() {
		return array(
			'label' => __( 'Guidance from ADA.gov, not regulation text', 'foliosift-pdf-accessibility-scanner' ),
			'text'  => __( 'The fact sheet on ADA.gov says that a preexisting document that is updated after the date the rule applies "would not qualify for the exception anymore", and that content changed after it was archived would probably not fall under the archived web content exception.', 'foliosift-pdf-accessibility-scanner' ),
			'url'   => self::ADA_GOV_URL,
		);
	}

	/**
	 * The staff questions, verbatim from section 8.2. Q5 holds a %s for the cut-off date.
	 *
	 * @return array<string, string> Keyed q1_us, q2, q3, q4, q5.
	 */
	public static function questions() {
		return array(
			'q1_us' => __( 'Is this document currently used to apply for, gain access to, or participate in any of your services, programs, or activities? For example: an application form, a permit request, a registration form, or instructions someone needs in order to use a service.', 'foliosift-pdf-accessibility-scanner' ),
			'q2'    => __( 'Is this document kept only for reference, research, or recordkeeping?', 'foliosift-pdf-accessibility-scanner' ),
			'q3'    => __( 'Has this document stayed unchanged since it was archived (or since it was first posted, if it has not been archived yet)?', 'foliosift-pdf-accessibility-scanner' ),
			'q4'    => __( 'When was this document first posted on your website?', 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: the cut-off date of the chosen rule profile, for example April 26, 2027. */
			'q5'    => __( 'Is this a copy of a paper document, or of other physical media, created before %s?', 'foliosift-pdf-accessibility-scanner' ),
		);
	}

	/**
	 * One question, with Q5's cut-off date filled in.
	 *
	 * @param string $id          Question ID.
	 * @param string $cutoff_text The cut-off date as the screen shows it (Q5 only).
	 * @return string '' for an unknown ID.
	 */
	public static function question( $id, $cutoff_text = '' ) {
		$questions = self::questions();
		if ( ! is_string( $id ) || ! isset( $questions[ $id ] ) ) {
			return '';
		}
		return 'q5' === $id ? sprintf( $questions['q5'], $cutoff_text ) : $questions[ $id ];
	}

	/**
	 * Builds one profile.
	 *
	 * @param string $key Shipped profile key.
	 * @return array<string, mixed>
	 */
	private static function build( $key ) {
		$title2 = '' !== $key;

		return array(
			'key'                   => $key,
			'label'                 => self::label( $key ),
			'cutoff'                => isset( self::CUTOFFS[ $key ] ) ? self::CUTOFFS[ $key ] : null,
			'archive_area_required' => $title2,
			'in_use_question'       => $title2 ? 'q1_us' : '',
			'dates_quote'           => $title2 ? '35.200(b)' : '',
			'checklists'            => $title2 ? array(
				'preexisting' => array( '35.201(b)', '35.104-conventional' ),
				'archived'    => array( '35.201(a)', '35.104-archived' ),
			) : array(),
			'notice'                => self::not_legal_advice_label(),
		);
	}
}
