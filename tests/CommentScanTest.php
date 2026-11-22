<?php
/**
 * The pre-parse comment scan that keeps F30-like files away from the parser (S8).
 *
 * smalot 2.13.1 reads a run of consecutive comments with one recursive call per comment
 * (RawDataParser::getRawObject()), about 450 bytes of PHP's stack each, so a long run exhausts
 * any memory limit whatever the file size. Comment_Scan follows the parser's own rule: a comment
 * runs from `%` to the next CR or LF, and PDF whitespace between two comments keeps the run going.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Comment_Scan;
use SoftGlaze\PdfTriage\Pdf_Analyser;

/**
 * Comment runs, stacked comments, chunk boundaries, the stop at the limit, and the fixtures.
 */
class CommentScanTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Files written by the test.
	 *
	 * @var string[]
	 */
	private $written = array();

	/**
	 * Removes the files the test wrote.
	 */
	public function tear_down() {
		foreach ( $this->written as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * Writes bytes to a file in the test uploads folder.
	 *
	 * @param string $bytes Content.
	 * @return string Path.
	 */
	private function file_with( $bytes ) {
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/softglaze-pdft-tests';
		wp_mkdir_p( $dir );
		$path = $dir . '/comment-scan-' . count( $this->written ) . '-' . wp_generate_password( 6, false ) . '.pdf';
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->written[] = $path;
		return $path;
	}

	/**
	 * Scans bytes with the given chunk size.
	 *
	 * @param string $bytes   Content.
	 * @param int    $max_run Run limit.
	 * @param int    $chunk   Bytes per read.
	 * @return array|null
	 */
	private function scan( $bytes, $max_run = 10000, $chunk = Comment_Scan::CHUNK_BYTES ) {
		return ( new Comment_Scan( $chunk ) )->scan( $this->file_with( $bytes ), $max_run );
	}

	/**
	 * The header and the binary marker line are a run of two comments; a token ends a run.
	 */
	public function test_runs_and_stacked_comments() {
		$result = $this->scan( "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /A 1 >> %one\n%two\n\t%three\nendobj\n" );
		$this->assertSame( 3, $result['longest_run'] );
		$this->assertSame( 1 + 2, $result['stacked'], 'every comment of a run after its first' );
		$this->assertSame( 5, $result['comments'] );
		$this->assertFalse( $result['stopped'] );
	}

	/**
	 * Every PDF whitespace character keeps a run going, CR alone and CRLF end a comment, and a
	 * `%` inside a comment is part of it.
	 */
	public function test_whitespace_line_ends_and_percent_inside_a_comment() {
		$result = $this->scan( "%a\r\n \t\f\0%b\r%c%d%e\n\n\n%f" );
		$this->assertSame( 4, $result['longest_run'] );
		$this->assertSame( 4, $result['comments'] );
		$this->assertSame( 3, $result['stacked'] );

		$result = $this->scan( "1 0 obj %a\nx%b\ny%c\nz" );
		$this->assertSame( 1, $result['longest_run'], 'a token between comments ends each run' );
		$this->assertSame( 0, $result['stacked'] );
	}

	/**
	 * A file with no comment at all.
	 */
	public function test_no_comment() {
		$result = $this->scan( "1 0 obj\n<< /Type /Catalog >>\nendobj\n" );
		$this->assertSame( array( 0, 0, 0, false ), array( $result['longest_run'], $result['stacked'], $result['comments'], $result['stopped'] ) );
	}

	/**
	 * The scan stops as soon as a run passes the limit, without reading the rest of the file.
	 */
	public function test_stops_past_the_limit() {
		$result = $this->scan( str_repeat( "%\n", 50000 ) . "1 0 obj\n", 10 );
		$this->assertTrue( $result['stopped'] );
		$this->assertSame( 11, $result['longest_run'] );
	}

	/**
	 * The result does not depend on where the reads cut the file: a comment, a CRLF or a run of
	 * whitespace split across two reads counts the same.
	 */
	public function test_chunk_boundaries_do_not_change_the_result() {
		$bytes = "%PDF-1.7\r\n%\xB5\xB5\r\n1 0 obj %x\r\n  %y\r\n<< /K [ %z\n%w\n 1 ] >>\nstream\n%%binary%\x00%\nendstream\n%a\r%b\r\n\r\n%c\n7 %d\n%e%f\n%%EOF\n";
		$whole = $this->scan( $bytes, 10000, strlen( $bytes ) + 1 );
		$this->assertSame( 3, $whole['longest_run'] );
		foreach ( array( 1, 2, 3, 5, 7, 16, 64 ) as $chunk ) {
			$this->assertSame( $whole, $this->scan( $bytes, 10000, $chunk ), 'chunk of ' . $chunk . ' bytes' );
		}
	}

	/**
	 * The object count is the larger of the object headers in the raw bytes and the
	 * largest cross-reference `/Size`; an object header needs its number before `obj`, and
	 * `endobj` or a `/Size` array is not counted.
	 */
	public function test_objects_from_headers_and_cross_reference_size() {
		$body = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n2 0 obj<< /Size [ 4 4 ] >>endobj\n3 0\r\n\tobj\n(text obj objective 4 0 object)\nendobj\n";
		$this->assertSame( 3, $this->scan( $body )['objects'], 'three headers, no trailer' );
		$this->assertSame( 7, $this->scan( $body . "trailer\n<< /Size 7 /Root 1 0 R >>\n" )['objects'], 'the trailer says 7' );
		$this->assertSame( 3, $this->scan( $body . "trailer\n<< /Size 2 /Root 1 0 R >>\n" )['objects'], 'the larger of the two' );
		$this->assertSame( 0, $this->scan( "%PDF-1.4\n%nothing\n" )['objects'] );
	}

	/**
	 * Pages kept in compressed object streams are invisible in the raw bytes; the
	 * cross-reference stream's `/Size` counts them.
	 */
	public function test_objects_in_object_streams_come_from_the_cross_reference_stream() {
		$pdf    = self::object_stream_pdf( 3000 );
		$result = $this->scan( $pdf );
		$this->assertGreaterThanOrEqual( 3000, $result['objects'] );
		$this->assertLessThan( 3020, $result['objects'] );
		$this->assertLessThan( 20, preg_match_all( '/\d\s+obj\b/', $pdf ), 'only a few headers are in the raw bytes' );
	}

	/**
	 * The object count does not depend on where the reads cut the file either.
	 */
	public function test_object_count_across_chunk_boundaries() {
		$bytes = "%PDF-1.5\n1 0 obj<<>>endobj\n12 0     obj\n[ 1 2 ]\nendobj 13 0 obj 14 0 object 15 0 obj\n<< /Type /XRef /Size   987654 >>\nstartxref\n0\n%%EOF\n";
		$whole = $this->scan( $bytes, 10000, strlen( $bytes ) + 1 );
		$this->assertSame( 987654, $whole['objects'] );
		$headers = $this->scan( str_replace( '987654', '2', $bytes ), 10000, strlen( $bytes ) + 1 );
		$this->assertSame( 4, $headers['objects'], 'objects 1, 12, 13 and 15' );
		for ( $chunk = 1; $chunk <= 40; $chunk++ ) {
			$this->assertSame( $whole, $this->scan( $bytes, 10000, $chunk ), 'chunk of ' . $chunk . ' bytes' );
			$this->assertSame( $headers, $this->scan( str_replace( '987654', '2', $bytes ), 10000, $chunk ), 'headers, chunk of ' . $chunk . ' bytes' );
		}
	}

	/**
	 * A path that cannot be read gives null; a scheme is refused before any read.
	 */
	public function test_unreadable_paths() {
		$uploads = wp_upload_dir();
		$this->assertNull( ( new Comment_Scan() )->scan( $uploads['basedir'] . '/softglaze-pdft-tests/does-not-exist.pdf', 10 ) );
		$this->assertNull( ( new Comment_Scan() )->scan( 'php://memory', 10 ) );
		$this->assertNull( ( new Comment_Scan() )->scan( "a\0b.pdf", 10 ) );
	}

	/**
	 * F30 is found and the scan stops just past the limit.
	 */
	public function test_f30_is_found() {
		$result = ( new Comment_Scan() )->scan( self::fixture( 'comment-recursion.pdf' ), Pdf_Analyser::MAX_COMMENT_RUN );
		$this->assertTrue( $result['stopped'] );
		$this->assertSame( Pdf_Analyser::MAX_COMMENT_RUN + 1, $result['longest_run'] );
	}

	/**
	 * No false positive: every other fixture (F00-F29), the size ladder, F11 and a sample of 500
	 * bulk files stay far below the run limit, and their stacked comments add little memory.
	 */
	public function test_no_other_fixture_comes_near_the_limits() {
		$files = array_merge(
			glob( self::fixture( '*.pdf' ) ),
			glob( self::fixture( 'large/*.pdf' ) ),
			array_slice( (array) glob( self::fixture( 'bulk/*.pdf' ) ), 0, 500 )
		);
		$this->assertGreaterThan( 500 + 30, count( $files ) );
		$scanner = new Comment_Scan();
		$worst   = array(
			'longest_run' => 0,
			'stacked'     => 0,
			'objects'     => 0,
		);
		foreach ( $files as $file ) {
			if ( 'comment-recursion.pdf' === basename( $file ) ) {
				continue;
			}
			$result = $scanner->scan( $file, Pdf_Analyser::MAX_COMMENT_RUN );
			$this->assertIsArray( $result, $file );
			$this->assertFalse( $result['stopped'], $file );
			$this->assertLessThan( 100, $result['longest_run'], $file );
			$this->assertLessThan( 1 * MB_IN_BYTES, $result['stacked'] * Pdf_Analyser::COMMENT_FRAME_BYTES, $file );
			$worst['longest_run'] = max( $worst['longest_run'], $result['longest_run'] );
			$worst['stacked']     = max( $worst['stacked'], $result['stacked'] );
			$worst['objects']     = max( $worst['objects'], $result['objects'] );
		}
		fwrite( STDERR, "\nCommentScanTest worst over " . ( count( $files ) - 1 ) . ' fixtures: ' . wp_json_encode( $worst ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- test report line.
	}
}
