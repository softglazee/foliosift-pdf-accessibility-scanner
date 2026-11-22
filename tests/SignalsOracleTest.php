<?php
/**
 * Every row of dev/fixtures/MANIFEST.csv against what the analyser stores.
 *
 * Each fixture is copied into the test uploads folder as a PDF attachment, analysed through
 * Document_Analysis (the code path the runner uses) and the stored row is compared with every
 * non-empty manifest cell. `none` means the column must be NULL.
 *
 * F30 would exhaust any memory limit inside the parser. The comment-run
 * guard ends it `corrupt` before the parse; the test first checks that the guard finds it, so a
 * regression fails that assertion instead of parsing F30 in the PHPUnit process. The worker death
 * the guard now prevents is still proven in CrashRecoveryTest (tools/measure.php --mode=parse).
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Comment_Scan;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Pdf_Analyser;

/**
 * The signal oracle, 100 % of the manifest.
 */
class SignalsOracleTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Manifest columns and the document column each one is compared with.
	 */
	const COLUMNS = array(
		'expected_scan_status'       => 'scan_status',
		'expected_tagged'            => 'is_tagged',
		'expected_title'             => 'title',
		'expected_title_source'      => 'title_source',
		'expected_display_doc_title' => 'display_doc_title',
		'expected_lang'              => 'lang',
		'expected_text_layer'        => 'text_layer',
		'expected_likely_scanned'    => 'likely_scanned',
		'expected_pages'             => 'page_count',
		'expected_has_forms'         => 'has_forms',
		'expected_encrypted'         => 'is_encrypted',
		'expected_pdfua_part'        => 'pdfua_part',
		'expected_pdf_version'       => 'pdf_version',
	);

	/**
	 * Removes the copied fixtures.
	 */
	public function tear_down() {
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * One case per manifest row.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function manifest_rows() {
		$cases = array();
		foreach ( array_keys( self::manifest() ) as $id ) {
			$cases[ $id ] = array( $id );
		}
		return $cases;
	}

	/**
	 * The manifest value a stored column must have, as a string or null.
	 *
	 * @param string $column   Manifest column.
	 * @param string $expected Manifest cell.
	 * @return string|null
	 */
	private static function stored_form( $column, $expected ) {
		// The manifest keyword `none` means NULL in these columns only; `none` is a real text layer value.
		if ( 'none' === $expected && in_array( $column, array( 'expected_title', 'expected_title_source', 'expected_lang', 'expected_pdfua_part' ), true ) ) {
			return null;
		}
		switch ( $column ) {
			case 'expected_tagged':
				$map = array(
					'yes'     => '1',
					'partial' => '2',
					'no'      => '0',
				);
				return $map[ $expected ];
			case 'expected_display_doc_title':
			case 'expected_likely_scanned':
			case 'expected_has_forms':
			case 'expected_encrypted':
				return 'yes' === $expected ? '1' : '0';
			default:
				return $expected;
		}
	}

	/**
	 * F2: the stored row matches every non-empty cell of the fixture's manifest row.
	 *
	 * @dataProvider manifest_rows
	 *
	 * @param string $id Fixture ID.
	 */
	public function test_stored_signals_match_the_manifest( $id ) {
		$expected = self::manifest()[ $id ];
		$imported = $this->import_file( self::fixture( $expected['file'] ) );

		if ( 'F30' === $id ) {
			// Safety first: F30 must never reach the parser inside PHPUnit.
			$this->assertTrue( ( new Comment_Scan() )->scan( $imported['path'], Pdf_Analyser::MAX_COMMENT_RUN )['stopped'], 'the guard finds F30 before anything parses it' );
		}
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		$row = self::row( $imported['document'] );

		$compared = 0;
		$asserted = 0;
		foreach ( self::COLUMNS as $manifest_column => $column ) {
			if ( '' === $expected[ $manifest_column ] ) {
				continue;
			}
			++$asserted;
			$this->assertSame(
				self::stored_form( $manifest_column, $expected[ $manifest_column ] ),
				$row[ $column ],
				sprintf( '%s %s (%s): %s', $id, $expected['file'], $column, wp_json_encode( $row ) )
			);
			++$compared;
		}
		$this->assertGreaterThan( 0, $asserted, $id . ' asserts at least one cell' );
		$this->assertSame( $asserted, $compared );
	}

	/**
	 * The oracle covers F00 to F30 and nothing is skipped.
	 */
	public function test_the_manifest_has_every_fixture_once() {
		$ids = array_keys( self::manifest() );
		$this->assertCount( 31, $ids );
		for ( $i = 0; $i <= 30; $i++ ) {
			$this->assertSame( sprintf( 'F%02d', $i ), $ids[ $i ] );
		}
		$this->assertCount( 31, $this->manifest_rows() );
	}

	/**
	 * F14 and F15 assert a measured text layer, with the finding in the notes.
	 */
	public function test_f14_and_f15_text_layer_is_asserted() {
		$manifest = self::manifest();
		foreach ( array( 'F14', 'F15' ) as $id ) {
			$this->assertNotSame( '', $manifest[ $id ]['expected_text_layer'], $id );
			$this->assertNotSame( '', $manifest[ $id ]['expected_likely_scanned'], $id );
			$this->assertStringNotContainsString( 'measure in Phase 2b', $manifest[ $id ]['notes'], $id );
		}
	}

	/**
	 * F23: the rejected language keeps its reason as a note code; the title has no tags.
	 */
	public function test_hostile_strings_are_cleaned_and_the_reason_kept() {
		$imported = $this->import_file( self::fixture( 'hostile-strings.pdf' ) );
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		$row = self::row( $imported['document'] );

		$this->assertSame( 'analysed', $row['scan_status'] );
		$this->assertSame( 'Agenda', $row['title'] );
		$this->assertNull( $row['lang'] );
		$this->assertContains( 'lang_invalid', explode( ',', (string) $row['scan_error'] ) );
		$this->assertSame( '=HYPERLINK("http://example.invalid","x")', $row['producer'], 'stored as text; the CSV guard is Phase 6a' );
		$this->assertStringNotContainsString( '<', (string) $row['title'] );
	}

	/**
	 * Dates are stored in UTC, the text sample is counted, and the parse cost is recorded.
	 */
	public function test_dates_text_sample_and_parse_cost_are_stored() {
		$imported = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		( new Document_Analysis() )->analyse_document( $imported['document'] );
		$row = self::row( $imported['document'] );

		$this->assertSame( '2012-07-04 21:40:50', $row['pdf_created_gmt'] );
		$this->assertSame( '2012-07-04 21:40:50', $row['pdf_modified_gmt'] );
		$this->assertSame( 'Foliosift fixture generator', $row['producer'] );
		$this->assertGreaterThan( 150, (int) $row['text_sample_chars'] );
		$this->assertNotNull( $row['parse_ms'] );
		$this->assertNotNull( $row['parse_peak_mb'] );
		$this->assertSame( (string) SOFTGLAZE_PDFT_SIGNALS_VERSION, $row['signals_version'] );
		$this->assertSame( sha1_file( $imported['path'] ), $row['file_sha1'] );
		$this->assertSame( (string) filesize( $imported['path'] ), $row['file_size'] );
		$this->assertSame( (string) filemtime( $imported['path'] ), $row['file_mtime'] );
		$this->assertNotNull( $row['scanned_gmt'] );
		$this->assertNull( $row['claimed_gmt'] );
		$this->assertSame( '0', $row['scan_attempts'] );
		$this->assertNull( $row['scan_error'] );
	}
}
