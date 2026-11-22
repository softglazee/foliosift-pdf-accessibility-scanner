<?php
/**
 * The content key in file_sha1 is a SHA-1 under the size cap and a size and time stamp over it.
 * A changed cap turns one into the other for the same bytes; only keys of the same kind are
 * compared, so that is never recorded as an edit.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Pdf_Analyser;

/**
 * Change detection across size caps.
 */
class ContentKeyTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Removes the copied fixtures.
	 */
	public function tear_down() {
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * Queues a document again (as Re-analyse does) and reads it under a size cap.
	 *
	 * @param int $document Document ID.
	 * @param int $cap      Size cap in bytes.
	 * @return string Status stored.
	 */
	private static function read( $document, $cap ) {
		self::set_columns( $document, array( 'scan_status' => 'queued' ) );
		return ( new Document_Analysis( new Pdf_Analyser( $cap ) ) )->analyse_document( $document );
	}

	/**
	 * History rows saying the bytes changed.
	 *
	 * @param int $document Document ID.
	 * @return int
	 */
	private static function change_rows( $document ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE document_id = %d AND event = %s', Installer::table_name( 'log' ), $document, 'scan' ) );
	}

	/**
	 * Raising the cap over a file read as too large, then lowering it again, stores the new kind
	 * of key each time and records no change: no content_changed_gmt, no history row.
	 */
	public function test_a_changed_size_cap_is_not_a_changed_file() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$size = (int) filesize( $file['path'] );

		$this->assertSame( 'too_large', self::read( $file['document'], $size - 1 ) );
		$row = self::row( $file['document'] );
		$this->assertMatchesRegularExpression( '/^s\d+m\d+$/', $row['file_sha1'] );

		$this->assertSame( 'analysed', self::read( $file['document'], 20 * MB_IN_BYTES ) );
		$row = self::row( $file['document'] );
		$this->assertSame( sha1_file( $file['path'] ), $row['file_sha1'], 'the new kind of key is stored' );
		$this->assertNull( $row['content_changed_gmt'], 'a SHA-1 in place of a stamp is no evidence of an edit' );
		$this->assertSame( 0, self::change_rows( $file['document'] ) );

		$this->assertSame( 'too_large', self::read( $file['document'], $size - 1 ) );
		$row = self::row( $file['document'] );
		$this->assertMatchesRegularExpression( '/^s\d+m\d+$/', $row['file_sha1'] );
		$this->assertNull( $row['content_changed_gmt'] );
		$this->assertSame( 0, self::change_rows( $file['document'] ) );
	}

	/**
	 * Keys of the same kind still compare: an edited file under the cap, and an edited file over
	 * it, are each recorded once.
	 */
	public function test_an_edit_is_recorded_with_either_kind_of_key() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		$this->assertSame( 'analysed', self::read( $file['document'], 20 * MB_IN_BYTES ) );
		$this->assertNull( self::row( $file['document'] )['content_changed_gmt'] );

		// A comment line after %%EOF changes the bytes, not the document.
		file_put_contents( $file['path'], "%edited\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		touch( $file['path'], time() + 60 );
		$this->assertSame( 'analysed', self::read( $file['document'], 20 * MB_IN_BYTES ) );
		$row = self::row( $file['document'] );
		$this->assertSame( sha1_file( $file['path'] ), $row['file_sha1'] );
		$this->assertNotNull( $row['content_changed_gmt'] );
		$this->assertSame( 1, self::change_rows( $file['document'] ) );

		// Over the cap now (no change recorded for the new kind), then edited again.
		$size = (int) filesize( $file['path'] );
		$this->assertSame( 'too_large', self::read( $file['document'], $size - 1 ) );
		$this->assertSame( 1, self::change_rows( $file['document'] ) );
		file_put_contents( $file['path'], "%edited again\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		touch( $file['path'], time() + 120 );
		$this->assertSame( 'too_large', self::read( $file['document'], $size - 1 ) );
		$this->assertSame( 2, self::change_rows( $file['document'] ), 'a new size and time is an edit' );
	}
}
