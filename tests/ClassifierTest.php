<?php
/**
 * The exception checklists, the primary suggestion, the hints and the priority score.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Classifier;
use SoftGlaze\PdfTriage\Installer;

/**
 * The 24 rows of the decision table, plus the rules around them.
 */
class ClassifierTest extends WP_UnitTestCase {

	/**
	 * Site time zone of the decision table.
	 */
	const ZONE = 'America/Chicago';

	/**
	 * A fixed clock (2026-11-15 12:00 UTC), so nothing depends on the day the suite runs.
	 */
	const NOW = 1794744000;

	/**
	 * UTC datetime of a site-time value; a date without a time means noon, away from any boundary.
	 *
	 * @param string $local Y-m-d or Y-m-d H:i in the site time zone.
	 * @param string $zone  Time zone name.
	 * @return string Y-m-d H:i:s in UTC.
	 */
	private static function gmt( $local, $zone = self::ZONE ) {
		$value = 10 === strlen( $local ) ? $local . ' 12:00' : $local;
		$date  = new DateTimeImmutable( $value, new DateTimeZone( $zone ) );
		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A classifier for the table's time zone and the fixed clock.
	 *
	 * @param string $zone Time zone name.
	 * @return Classifier
	 */
	private static function classifier( $zone = self::ZONE ) {
		return new Classifier(
			new DateTimeZone( $zone ),
			static function () {
				return ClassifierTest::NOW;
			}
		);
	}

	/**
	 * The 24 rows of the decision table.
	 *
	 * Keys: posted (site date or date and time; null for "unknown"), source, first_seen (when it is
	 * not the default), override, changed (content changed after the cut-off), modified (PDF ModDate),
	 * created (PDF CreationDate), q1, q2, q3, q5 (null = unanswered), archive_only, active, forms,
	 * profile; then the expected suggestion, basis and the hint codes.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: string|null, 3: string[]}>
	 */
	public function decision_table() {
		$rows = array(
			1  => array( array( 'q1' => 'no', 'active' => 3 ), 'probably_exempt', 'preexisting_document', array() ),
			2  => array( array( 'q1' => 'yes', 'active' => 3 ), 'fix', null, array() ),
			3  => array( array( 'active' => 3 ), 'needs_answers', null, array() ),
			4  => array( array( 'changed' => true, 'q1' => 'no', 'q2' => 'yes', 'q3' => 'yes', 'archive_only' => true, 'active' => 0 ), 'fix', null, array() ),
			5  => array( array( 'q1' => 'no', 'q2' => 'yes', 'q3' => 'yes', 'archive_only' => true, 'active' => 0 ), 'probably_exempt', 'preexisting_document', array( 'not_linked_active' ) ),
			6  => array( array( 'q1' => 'unsure', 'q2' => 'yes', 'q3' => 'yes', 'archive_only' => true, 'active' => 0 ), 'probably_exempt', 'archived_content', array( 'not_linked_active' ) ),
			7  => array( array( 'q1' => 'unsure', 'q2' => 'yes', 'q3' => 'yes', 'active' => 2 ), 'archive_candidate', null, array() ),
			8  => array( array( 'q1' => 'yes', 'q2' => 'yes', 'q3' => 'yes', 'archive_only' => true, 'active' => 0 ), 'fix', null, array() ),
			9  => array( array( 'posted' => '2027-05-10', 'created' => '2027-05-10', 'active' => 1 ), 'fix', null, array() ),
			10 => array( array( 'posted' => '2027-05-10', 'q2' => 'yes', 'q3' => 'yes', 'q5' => 'yes', 'archive_only' => true, 'active' => 0 ), 'probably_exempt', 'archived_content', array( 'not_linked_active' ) ),
			11 => array( array( 'posted' => '2027-05-10', 'q2' => 'yes', 'q3' => 'yes', 'q5' => 'yes', 'active' => 0 ), 'archive_candidate', null, array() ),
			12 => array( array( 'posted' => '2027-05-10', 'q2' => 'yes', 'q5' => 'yes', 'active' => 0 ), 'needs_answers', null, array() ),
			13 => array( array( 'posted' => '2027-05-10', 'q1' => 'no', 'q2' => 'yes', 'q3' => 'yes', 'q5' => 'no', 'archive_only' => true, 'active' => 0 ), 'fix', null, array() ),
			14 => array( array( 'posted' => '2027-04-26 00:00', 'q1' => 'no', 'active' => 1 ), 'fix', null, array() ),
			15 => array( array( 'posted' => '2027-04-25 23:59', 'q1' => 'no', 'active' => 1 ), 'probably_exempt', 'preexisting_document', array() ),
			16 => array( array( 'posted' => null, 'source' => 'linked_local', 'first_seen' => '2026-11-01', 'q1' => 'no', 'active' => 1 ), 'probably_exempt', 'preexisting_document', array( 'date_uncertain' ) ),
			17 => array( array( 'first_seen' => '2027-06-01', 'q1' => 'no', 'active' => 1 ), 'needs_answers', null, array() ),
			18 => array( array( 'q1' => 'no', 'active' => 0 ), 'probably_exempt', 'preexisting_document', array() ),
			19 => array( array( 'override' => '2028-01-01', 'q1' => 'no', 'active' => 1 ), 'fix', null, array() ),
			20 => array( array( 'q1' => 'no', 'active' => 1, 'profile' => '' ), 'needs_profile', null, array() ),
			21 => array( array( 'modified' => '2027-06-01', 'q1' => 'no', 'active' => 1 ), 'fix', null, array() ),
			22 => array( array( 'forms' => true, 'active' => 2 ), 'needs_answers', null, array( 'likely_in_use' ) ),
			23 => array( array( 'posted' => '2017-05-01', 'q1' => 'no', 'active' => 1, 'profile' => 'eu_wad' ), 'probably_exempt', 'preexisting_document', array() ),
			24 => array( array( 'posted' => '2018-10-01', 'q1' => 'no', 'q2' => 'yes', 'q3' => 'yes', 'active' => 0, 'profile' => 'eu_wad' ), 'probably_exempt', 'archived_content', array() ),
		);

		$named = array();
		foreach ( $rows as $number => $row ) {
			$row[0]['row'] = $number;
			$label         = sprintf( 'row %02d: %s', $number, $row[1] . ( null === $row[2] ? '' : ' (' . $row[2] . ')' ) );
			$named[ $label ] = $row;
		}
		return $named;
	}

	/**
	 * A document row and its usage rows for one table row.
	 *
	 * @param array<string, mixed> $spec Row specification.
	 * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>, 2: string}
	 */
	private static function build( array $spec ) {
		$spec = array_merge(
			array(
				'posted'       => '2019-03-01',
				'source'       => 'media',
				'first_seen'   => null,
				'override'     => null,
				'changed'      => false,
				'modified'     => null,
				'created'      => null,
				'q1'           => null,
				'q2'           => null,
				'q3'           => null,
				'q5'           => null,
				'archive_only' => false,
				'active'       => 0,
				'forms'        => false,
				'profile'      => 'us_title2_large',
			),
			$spec
		);

		$uploaded = null === $spec['posted'] ? null : self::gmt( $spec['posted'] );
		// Section 8.5: the plugin first saw the file on the later of 2026-11-01 and the posted date.
		$first_seen = null !== $spec['first_seen'] ? self::gmt( $spec['first_seen'] ) : max( self::gmt( '2026-11-01' ), (string) $uploaded );

		// Neutral signals of an analysed file, so the priority score shows only the parts a row sets.
		$document = array(
			'id'                    => 1,
			'source'                => $spec['source'],
			'scan_status'           => 'analysed',
			'is_tagged'             => '1',
			'text_layer'            => 'full',
			'title'                 => 'Agenda',
			'lang'                  => 'en-US',
			'uploaded_gmt'          => $uploaded,
			'first_seen_gmt'        => $first_seen,
			'posted_override_gmt'   => null === $spec['override'] ? null : self::gmt( $spec['override'] ),
			'content_changed_gmt'   => $spec['changed'] ? self::gmt( '2027-06-01' ) : null,
			'pdf_created_gmt'       => null === $spec['created'] ? null : self::gmt( $spec['created'] ),
			'pdf_modified_gmt'      => null === $spec['modified'] ? null : self::gmt( $spec['modified'] ),
			'has_forms'             => $spec['forms'] ? '1' : '0',
			'usage_active'          => (string) $spec['active'],
			'usage_total'           => '0',
			'answer_in_use'         => $spec['q1'],
			'answer_reference_only' => $spec['q2'],
			'answer_unaltered'      => $spec['q3'],
			'answer_paper_original' => $spec['q5'],
			'triage'                => 'undecided',
		);

		$usage = array();
		if ( $spec['archive_only'] ) {
			$usage[] = self::usage_row( 'Council minutes 2014', 'council-minutes-2014', 1 );
		}
		for ( $i = 1; $i <= $spec['active']; $i++ ) {
			$usage[] = self::usage_row( 'Library news ' . $i, 'library-news-' . $i, 0 );
		}
		$document['usage_total'] = (string) count( $usage );

		return array( $document, $usage, $spec['profile'] );
	}

	/**
	 * One published page that links the file.
	 *
	 * @param string $title   Page title.
	 * @param string $slug    Page slug.
	 * @param int    $archive 1 when the page is inside an archive-area prefix.
	 * @return array<string, mixed>
	 */
	private static function usage_row( $title, $slug, $archive ) {
		return array(
			'object_type'     => 'post',
			'context'         => 'content',
			'post_status'     => 'publish',
			'in_archive_area' => (string) $archive,
			'title'           => $title,
			'slug'            => $slug,
		);
	}

	/**
	 * Hint codes of a result.
	 *
	 * @param array<string, mixed> $result Classifier result.
	 * @return string[]
	 */
	private static function hint_codes( array $result ) {
		$codes = wp_list_pluck( $result['hints'], 'code' );
		sort( $codes );
		return $codes;
	}

	/**
	 * Each row of the table gives its expected suggestion, basis and hints.
	 *
	 * @dataProvider decision_table
	 *
	 * @param array<string, mixed> $spec       Row specification.
	 * @param string               $suggestion Expected suggestion.
	 * @param string|null          $basis      Expected basis.
	 * @param string[]             $hints      Expected hint codes.
	 */
	public function test_decision_table_row( array $spec, $suggestion, $basis, array $hints ) {
		if ( isset( $spec['profile'] ) && 'eu_wad' === $spec['profile'] ) {
			// The EU Web Accessibility Directive profile is not shipped in 1.0.0; rows 23 and 24 run once it exists.
			$this->markTestSkipped( 'Row ' . $spec['row'] . ' needs the eu_wad profile, which 1.0.0 does not ship.' );
		}

		list( $document, $usage, $profile ) = self::build( $spec );
		$result                             = self::classifier()->classify( $document, $usage, $profile, '' );

		$this->assertSame( $suggestion, $result['suggestion'], 'Row ' . $spec['row'] . ' reasons: ' . implode( ',', $result['reasons'] ) );
		$this->assertSame( $basis, $result['basis'], 'Row ' . $spec['row'] );
		sort( $hints );
		$this->assertSame( $hints, self::hint_codes( $result ), 'Row ' . $spec['row'] );
		$this->assertContains( $result['suggestion'], Classifier::SUGGESTIONS );
		$this->assertArrayNotHasKey( 'triage', $result, 'A suggestion never carries a decision (D14).' );
	}

	/**
	 * The condition statuses and sources that decide the notable rows of the decision table.
	 */
	public function test_conditions_behind_the_notes_of_the_table() {
		$table = array_values( $this->decision_table() );
		$run   = function ( $number ) use ( $table ) {
			list( $document, $usage, $profile ) = self::build( $table[ $number - 1 ][0] );
			return self::classifier()->classify( $document, $usage, $profile, '' );
		};

		// Row 1: every B condition met, each with its source named.
		$row = $run( 1 );
		$this->assertSame( array( 'met', 'met', 'met', 'met' ), array_values( wp_list_pluck( $row['checklists']['preexisting'], 'status' ) ) );
		$this->assertSame( array( 'file_type', 'upload_date', 'answer', 'change_detection' ), array_values( wp_list_pluck( $row['checklists']['preexisting'], 'source' ) ) );
		$this->assertSame( array( false, false, false, false ), array_values( wp_list_pluck( $row['checklists']['preexisting'], 'uncertain' ) ) );
		$this->assertSame( 'q1_us', $row['checklists']['preexisting']['B3']['question'] );
		$this->assertSame( array( 'B1:met', 'B2:met', 'B3:met', 'B4:met' ), $row['reasons'] );
		$this->assertSame( 'B1:met,B2:met,B3:met,B4:met', $row['reasons_code'] );

		// Row 4: B4 and A3 not met, from change detection.
		$row = $run( 4 );
		$this->assertSame( array( 'B4:not_met', 'A3:not_met' ), $row['reasons'] );
		$this->assertSame( 'change_detection', $row['checklists']['preexisting']['B4']['source'] );
		$this->assertSame( 'change_detection', $row['checklists']['archived']['A3']['source'] );

		// Row 8: Q1 yes forces A2 not met although Q2 is yes.
		$row = $run( 8 );
		$this->assertSame( 'not_met', $row['checklists']['archived']['A2']['status'] );
		$this->assertSame( 'q1_us', $row['checklists']['archived']['A2']['question'] );
		$this->assertSame( array( 'B3:not_met', 'A2:not_met' ), $row['reasons'] );

		// Row 9: created after the cut-off and no Q5: A1 not met.
		$row = $run( 9 );
		$this->assertSame( 'not_met', $row['checklists']['archived']['A1']['status'] );
		$this->assertSame( array( 'B2:not_met', 'A1:not_met' ), $row['reasons'] );

		// Row 10: A1 met from the Q5 answer.
		$row = $run( 10 );
		$this->assertSame( array( 'met', 'answer', 'q5' ), array( $row['checklists']['archived']['A1']['status'], $row['checklists']['archived']['A1']['source'], $row['checklists']['archived']['A1']['question'] ) );
		$this->assertSame( array( 'A1:met', 'A2:met', 'A3:met', 'A4:met' ), $row['reasons'] );

		// Row 11: A4 not met because nothing links the file from an archive area.
		$this->assertSame( array( 'A1:met', 'A2:met', 'A3:met', 'A4:not_met' ), $run( 11 )['reasons'] );

		// Row 12: A3 unknown is listed.
		$this->assertContains( 'A3:unknown', $run( 12 )['reasons'] );

		// Row 16: posted date from first seen, flagged uncertain.
		$row = $run( 16 );
		$this->assertSame( array( 'first_seen', true ), array( $row['checklists']['preexisting']['B2']['source'], $row['checklists']['preexisting']['B2']['uncertain'] ) );
		$this->assertSame( 'first_seen', $row['posted']['source'] );

		// Row 17: B4 unknown (first seen after the cut-off, no ModDate).
		$row = $run( 17 );
		$this->assertSame( 'unknown', $row['checklists']['preexisting']['B4']['status'] );
		$this->assertContains( 'B4:unknown', $row['reasons'] );

		// Row 19: the posted-date override wins over the upload date.
		$row = $run( 19 );
		$this->assertSame( array( 'not_met', 'answer', 'q4' ), array( $row['checklists']['preexisting']['B2']['status'], $row['checklists']['preexisting']['B2']['source'], $row['checklists']['preexisting']['B2']['question'] ) );

		// Row 20: no profile, no checklists.
		$row = $run( 20 );
		$this->assertSame( array(), $row['checklists'] );
		$this->assertSame( array( 'profile:not_set' ), $row['reasons'] );

		// Row 21: the PDF ModDate after the cut-off, from file metadata.
		$row = $run( 21 );
		$this->assertSame( array( 'not_met', 'file_metadata' ), array( $row['checklists']['preexisting']['B4']['status'], $row['checklists']['preexisting']['B4']['source'] ) );
		$this->assertSame( array( 'B4:not_met', 'A3:not_met' ), $row['reasons'] );
	}

	/**
	 * Hints never change the suggestion: for every active row, adding or removing every input that
	 * only a hint reads (form fields, service-like page titles and slugs) leaves the suggestion,
	 * basis and reasons as they were, and the suggestion is the one the checklists alone give.
	 */
	public function test_hints_never_change_the_suggestion() {
		$checked = 0;
		foreach ( $this->decision_table() as $label => $row ) {
			if ( isset( $row[0]['profile'] ) && 'eu_wad' === $row[0]['profile'] ) {
				continue;
			}
			list( $document, $usage, $profile ) = self::build( $row[0] );

			$quiet              = $document;
			$quiet['has_forms'] = '0';
			$quiet_usage        = array();
			foreach ( $usage as $one ) {
				$one['title']  = 'Notice';
				$one['slug']   = 'notice';
				$quiet_usage[] = $one;
			}

			$loud              = $document;
			$loud['has_forms'] = '1';
			$loud_usage        = array();
			foreach ( $usage as $one ) {
				$one['title'] = 'Apply for a building permit';
				$one['slug']  = 'apply-for-a-building-permit';
				$loud_usage[] = $one;
			}

			$a = self::classifier()->classify( $quiet, $quiet_usage, $profile, '' );
			$b = self::classifier()->classify( $loud, $loud_usage, $profile, '' );

			$this->assertSame( array( $a['suggestion'], $a['basis'], $a['reasons'] ), array( $b['suggestion'], $b['basis'], $b['reasons'] ), $label );
			$this->assertSame( $row[1], $b['suggestion'], $label );

			if ( array() !== $a['checklists'] ) {
				$from_checklists = Classifier::suggest( $b['checklists'] );
				$this->assertSame( array( $b['suggestion'], $b['basis'], $b['reasons'] ), array( $from_checklists['suggestion'], $from_checklists['basis'], $from_checklists['reasons'] ), $label );
			}

			if ( (int) $document['usage_active'] > 0 ) {
				$this->assertContains( 'service_page', self::hint_codes( $b ), $label );
				$this->assertNotContains( 'service_page', self::hint_codes( $a ), $label );
			}
			++$checked;
		}
		$this->assertSame( 22, $checked );
	}

	/**
	 * Each hint appears exactly when its condition holds.
	 */
	public function test_each_hint_appears_only_under_its_condition() {
		$table = array_values( $this->decision_table() );

		// Likely in use: forms, active use and Q1 unanswered; an answer of any kind removes it.
		list( $document, $usage, $profile ) = self::build( $table[21][0] );
		$this->assertContains( 'likely_in_use', self::hint_codes( self::classifier()->classify( $document, $usage, $profile, '' ) ) );
		foreach ( array( 'yes', 'no', 'unsure' ) as $answer ) {
			$answered                  = $document;
			$answered['answer_in_use'] = $answer;
			$this->assertNotContains( 'likely_in_use', self::hint_codes( self::classifier()->classify( $answered, $usage, $profile, '' ) ), $answer );
		}
		$unused                 = $document;
		$unused['usage_active'] = '0';
		$this->assertNotContains( 'likely_in_use', self::hint_codes( self::classifier()->classify( $unused, array(), $profile, '' ) ) );

		// Not linked from any active page: row 18 has it only when Q2 is yes.
		list( $document, $usage, $profile ) = self::build( $table[17][0] );
		$this->assertNotContains( 'not_linked_active', self::hint_codes( self::classifier()->classify( $document, $usage, $profile, '' ) ) );
		$document['answer_reference_only'] = 'yes';
		$with                              = self::classifier()->classify( $document, $usage, $profile, '' );
		$this->assertContains( 'not_linked_active', self::hint_codes( $with ) );
		$this->assertSame( array( 'probably_exempt', 'preexisting_document' ), array( $with['suggestion'], $with['basis'] ) );

		// Service-like page: the first matching title is named; words are matched at a word start.
		list( $document, $usage, $profile ) = self::build( $table[0][0] );
		$usage[1]['title'] = 'Public information';
		$usage[1]['slug']  = 'platform-reform';
		$this->assertNotContains( 'service_page', self::hint_codes( self::classifier()->classify( $document, $usage, $profile, '' ) ) );
		foreach ( array( 'Apply online', 'Business Licence renewals', 'Enrolment', 'Benefits', 'Forms and documents', 'Request a record', 'Register to vote', 'Permits', 'Application deadlines', 'Enroll now', 'Registration' ) as $title ) {
			$usage[2]['title'] = $title;
			$hints             = self::classifier()->classify( $document, $usage, $profile, '' )['hints'];
			$this->assertSame( array( 'code' => 'service_page', 'title' => $title ), $hints[0], $title );
		}
		$usage[2]['title'] = 'Notice';
		$usage[2]['slug']  = 'building-permit-application';
		$hints             = self::classifier()->classify( $document, $usage, $profile, '' )['hints'];
		$this->assertSame( array( 'code' => 'service_page', 'title' => 'Notice' ), $hints[0] );

		// A parent post (attached) is a relation, not a link: it gives no service hint.
		$attached = array(
			array(
				'object_type'     => 'post',
				'context'         => 'attached',
				'post_status'     => 'publish',
				'in_archive_area' => '0',
				'title'           => 'Apply here',
				'slug'            => 'apply-here',
			),
		);
		$this->assertNotContains( 'service_page', self::hint_codes( self::classifier()->classify( $document, $attached, $profile, '' ) ) );

		// Every hint has its sentence.
		foreach ( array( array( 'code' => 'likely_in_use' ), array( 'code' => 'service_page', 'title' => 'Apply online' ), array( 'code' => 'not_linked_active' ), array( 'code' => 'date_uncertain' ) ) as $hint ) {
			$this->assertNotSame( '', Classifier::hint_message( $hint ), $hint['code'] );
		}
		$this->assertSame( 'Linked from a page that looks like a service: Apply online.', Classifier::hint_message( array( 'code' => 'service_page', 'title' => 'Apply online' ) ) );
		$this->assertSame( 'Likely in use: it has fillable form fields and is linked from a published page.', Classifier::hint_message( array( 'code' => 'likely_in_use' ) ) );
		$this->assertSame( 'Not linked from any active page. You could also move it to your archive area or remove it from the site.', Classifier::hint_message( array( 'code' => 'not_linked_active' ) ) );
		$this->assertSame( 'Posted date is uncertain. Set it on this screen.', Classifier::hint_message( array( 'code' => 'date_uncertain' ) ) );
	}

	/**
	 * A4 needs at least one link, every link inside an archive-area prefix and no active use.
	 */
	public function test_archive_area_condition() {
		$table                              = array_values( $this->decision_table() );
		list( $document, $usage, $profile ) = self::build( $table[5][0] );
		$classifier                         = self::classifier();

		$this->assertSame( 'met', $classifier->classify( $document, $usage, $profile, '' )['checklists']['archived']['A4']['status'] );
		$this->assertSame( 'usage', $classifier->classify( $document, $usage, $profile, '' )['checklists']['archived']['A4']['source'] );

		// Linked from nowhere is not "in" an archive area.
		$this->assertSame( 'not_met', $classifier->classify( $document, array(), $profile, '' )['checklists']['archived']['A4']['status'] );

		// One link outside the archive area (a draft, a menu item) is enough to fail it.
		foreach ( array( 'draft', 'menu' ) as $kind ) {
			$more   = $usage;
			$more[] = array(
				'object_type'     => 'menu' === $kind ? 'menu_item' : 'post',
				'context'         => 'menu' === $kind ? 'menu' : 'content',
				'post_status'     => 'menu' === $kind ? 'publish' : 'draft',
				'in_archive_area' => '0',
				'title'           => 'Other',
				'slug'            => 'other',
			);
			$this->assertSame( 'not_met', $classifier->classify( $document, $more, $profile, '' )['checklists']['archived']['A4']['status'], $kind );
		}

		// The parent-post relation is not a link and does not count either way.
		$parent   = $usage;
		$parent[] = array(
			'object_type'     => 'post',
			'context'         => 'attached',
			'post_status'     => 'publish',
			'in_archive_area' => '0',
			'title'           => 'Parent',
			'slug'            => 'parent',
		);
		$this->assertSame( 'met', $classifier->classify( $document, $parent, $profile, '' )['checklists']['archived']['A4']['status'] );

		// Active use on the document row fails it even when every row is in the archive area.
		$active                 = $document;
		$active['usage_active'] = '1';
		$this->assertSame( 'not_met', $classifier->classify( $active, $usage, $profile, '' )['checklists']['archived']['A4']['status'] );
	}

	/**
	 * A custom profile uses the entered date; without a valid date it asks for a profile.
	 */
	public function test_custom_profile_uses_its_date() {
		$table                              = array_values( $this->decision_table() );
		list( $document, $usage, $profile ) = self::build( $table[0][0] );
		$classifier                         = self::classifier();

		$early = $classifier->classify( $document, $usage, 'custom', '2018-06-01' );
		$this->assertSame( '2018-06-01', $early['cutoff'] );
		$this->assertSame( 'fix', $early['suggestion'] );
		$this->assertSame( array( 'B2:not_met', 'A1:not_met' ), $early['reasons'] );

		$late = $classifier->classify( $document, $usage, 'custom', '2030-01-01' );
		$this->assertSame( array( 'probably_exempt', 'preexisting_document' ), array( $late['suggestion'], $late['basis'] ) );

		foreach ( array( '', '2017-12-31', '2036-01-01', '2027-02-30', 'soon' ) as $bad ) {
			$result = $classifier->classify( $document, $usage, 'custom', $bad );
			$this->assertSame( 'needs_profile', $result['suggestion'], $bad );
			$this->assertSame( array( 'profile:no_cutoff' ), $result['reasons'], $bad );
			$this->assertNull( $result['priority']['score'], $bad );
		}

		$small = $classifier->classify( $document, $usage, 'us_title2_small', '2018-06-01' );
		$this->assertSame( '2028-04-26', $small['cutoff'], 'The custom date applies to the custom profile only.' );

		foreach ( array( 'eu_wad', 'us_title3', 'US_TITLE2_LARGE', null, 7 ) as $unknown ) {
			$this->assertSame( 'needs_profile', $classifier->classify( $document, $usage, $unknown, '' )['suggestion'], var_export( $unknown, true ) );
		}
	}

	/**
	 * Priority: each part, the cap at 100, the band edges, and no score outside fix and needs_answers.
	 */
	public function test_priority_parts_cap_and_bands() {
		$all = array(
			'scan_status'  => 'analysed',
			'usage_active' => '7',
			'has_forms'    => '1',
			'text_layer'   => 'none',
			'is_tagged'    => '0',
			'title'        => null,
			'lang'         => null,
		);
		$p   = Classifier::priority( $all, true );
		$this->assertSame(
			array(
				'used_on_active_pages' => 30,
				'active_pages'         => 20,
				'form_fields'          => 20,
				'no_text_layer'        => 15,
				'untagged'             => 10,
				'no_title'             => 5,
				'no_language'          => 5,
				'posted_after_cutoff'  => 10,
			),
			wp_list_pluck( $p['parts'], 'points', 'code' )
		);
		$this->assertSame( 115, $p['raw'] );
		$this->assertSame( 100, $p['score'], 'Capped at 100.' );
		$this->assertSame( 'high', $p['band'] );
		$this->assertSame( $p['raw'], array_sum( wp_list_pluck( $p['parts'], 'points' ) ) );

		// 4 points per active page, at most 5 pages.
		foreach ( array( 1 => 34, 2 => 38, 5 => 50, 6 => 50, 40 => 50 ) as $pages => $score ) {
			$this->assertSame( $score, Classifier::priority( array( 'usage_active' => (string) $pages ), false )['score'], $pages . ' pages' );
		}

		// Nothing adds up: score 0, Low, no parts.
		$none = Classifier::priority(
			array(
				'scan_status'  => 'analysed',
				'usage_active' => '0',
				'has_forms'    => '0',
				'text_layer'   => 'full',
				'is_tagged'    => '1',
				'title'        => 'Agenda',
				'lang'         => 'en-US',
			),
			false
		);
		$this->assertSame( array( 0, 0, 'low', array() ), array( $none['raw'], $none['score'], $none['band'], $none['parts'] ) );

		// Partly tagged and a partial text layer add nothing; signals count only for analysed files.
		$partly = Classifier::priority(
			array(
				'scan_status' => 'analysed',
				'is_tagged'   => '2',
				'text_layer'  => 'partial',
				'title'       => 'x',
				'lang'        => 'en',
			),
			false
		);
		$this->assertSame( 0, $partly['score'] );
		$queued = Classifier::priority(
			array(
				'scan_status' => 'queued',
				'is_tagged'   => '0',
				'text_layer'  => 'none',
				'title'       => null,
				'lang'        => null,
				'has_forms'   => '1',
			),
			false
		);
		$this->assertSame( 0, $queued['score'] );

		// Band edges.
		$this->assertSame( array( 'low', 'medium', 'medium', 'high', 'high', null ), array( Classifier::band( 29 ), Classifier::band( 30 ), Classifier::band( 59 ), Classifier::band( 60 ), Classifier::band( 100 ), Classifier::band( null ) ) );
		$this->assertSame( 'low', Classifier::band( 0 ) );

		// Through classify(): row 22 (needs_answers, 2 active pages, forms): 30 + 8 + 20 = 58, Medium.
		$table                              = array_values( $this->decision_table() );
		list( $document, $usage, $profile ) = self::build( $table[21][0] );
		$result                             = self::classifier()->classify( $document, $usage, $profile, '' );
		$this->assertSame( 58, $result['priority']['score'] );
		$this->assertSame( 'medium', $result['priority']['band'] );
		$this->assertSame( array( 'used_on_active_pages', 'active_pages', 'form_fields' ), wp_list_pluck( $result['priority']['parts'], 'code' ) );

		// Row 9 (fix, posted after the cut-off, 1 active page): 30 + 4 + 10 = 44.
		list( $document, $usage, $profile ) = self::build( $table[8][0] );
		$this->assertSame( 44, self::classifier()->classify( $document, $usage, $profile, '' )['priority']['score'] );

		// Every other suggestion has no score.
		foreach ( array( 0, 5, 6, 10, 19 ) as $index ) {
			list( $document, $usage, $profile ) = self::build( $table[ $index ][0] );
			$result                             = self::classifier()->classify( $document, $usage, $profile, '' );
			$this->assertNotContains( $result['suggestion'], array( 'fix', 'needs_answers' ) );
			$this->assertSame( array( null, null, array() ), array( $result['priority']['score'], $result['priority']['band'], $result['priority']['parts'] ), 'row ' . ( $index + 1 ) );
		}

		// Every part has a label.
		foreach ( $p['parts'] as $part ) {
			$this->assertNotSame( '', Classifier::priority_part_label( $part['code'] ), $part['code'] );
		}
	}

	/**
	 * The classifier reads only its arguments and writes nothing: no query runs, the stored row
	 * keeps its decision, and the result is the same whatever the clock says.
	 */
	public function test_classify_is_pure_and_never_records_a_decision() {
		global $wpdb;

		$wpdb->insert(
			Installer::table_name( 'documents' ),
			array(
				'url_hash'       => sha1( 'classifier-purity' ),
				'url'            => 'https://example.org/wp-content/uploads/2019/03/agenda.pdf',
				'source'         => 'media',
				'first_seen_gmt' => '2026-11-01 17:00:00',
				'uploaded_gmt'   => '2019-03-01 18:00:00',
				'answer_in_use'  => 'no',
				'triage'         => 'fix',
			)
		);
		$id  = (int) $wpdb->insert_id;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Installer::table_name( 'documents' ), $id ), ARRAY_A );

		$queries = $wpdb->num_queries;
		$early   = new Classifier(
			new DateTimeZone( self::ZONE ),
			static function () {
				return 1700000000;
			}
		);
		$a       = $early->classify( $row, array(), 'us_title2_large', '' );
		$b       = self::classifier()->classify( $row, array(), 'us_title2_large', '' );
		$this->assertSame( $queries, $wpdb->num_queries, 'classify() runs no query.' );

		$this->assertSame( 'probably_exempt', $a['suggestion'] );
		$this->assertSame( array( $a['suggestion'], $a['basis'], $a['reasons'], $a['priority'] ), array( $b['suggestion'], $b['basis'], $b['reasons'], $b['priority'] ) );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $b['evaluated_gmt'] );

		$after = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Installer::table_name( 'documents' ), $id ), ARRAY_A );
		$this->assertSame( $row, $after, 'The stored row, its decision included, is unchanged.' );
		$this->assertSame( 'fix', $after['triage'] );
		$this->assertNull( $after['suggestion'] );
	}

	/**
	 * Reasons fit the suggestion_reasons column and read back; labels exist for every condition
	 * and source.
	 */
	public function test_reasons_encoding_and_labels() {
		$longest = array();
		foreach ( array( 'B1', 'B2', 'B3', 'B4', 'A1', 'A2', 'A3', 'A4' ) as $id ) {
			$longest[] = $id . ':not_met';
			$this->assertNotSame( '', Classifier::condition_label( $id ), $id );
		}
		$code = Classifier::encode_reasons( $longest );
		$this->assertLessThanOrEqual( 255, strlen( $code ) );
		$this->assertSame( $longest, Classifier::decode_reasons( $code ) );
		$this->assertSame( array(), Classifier::decode_reasons( '' ) );
		$this->assertSame( array( 'B4:not_met' ), Classifier::decode_reasons( 'B4:not_met,<script>,Z9:maybe' ), 'Unknown parts are dropped.' );

		foreach ( array( 'file_type', 'upload_date', 'answer', 'first_seen', 'file_metadata', 'change_detection', 'usage' ) as $source ) {
			$this->assertStringStartsWith( 'from ', Classifier::source_label( $source ), $source );
		}
		$this->assertSame( 'from the upload date', Classifier::source_label( 'upload_date' ) );
		$this->assertSame( 'from your answer', Classifier::source_label( 'answer' ) );
		$this->assertSame( 'from file metadata', Classifier::source_label( 'file_metadata' ) );
		$this->assertSame( 'from change detection', Classifier::source_label( 'change_detection' ) );

		$this->assertSame( 'It is a conventional electronic document (PDF)', Classifier::condition_label( 'B1' ) );
		$this->assertSame( 'Organised and stored in a dedicated area clearly identified as archived', Classifier::condition_label( 'A4' ) );
		foreach ( array( 'met', 'not_met', 'unknown' ) as $status ) {
			$this->assertNotSame( '', Classifier::status_label( $status ), $status );
		}
	}
}
