<?php
/**
 * Limits of one parse as a whole: the decode budget per file (many streams under the per-stream
 * limit, objects packed into object streams, image streams left undecoded) and the linear
 * LZWDecode that replaces the parser's quadratic one.
 *
 * PDFs are built in memory and written to the test uploads folder; nothing large is committed.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Bounded_Filter_Helper;
use SoftGlaze\PdfTriage\Comment_Scan;
use SoftGlaze\PdfTriage\Pdf_Analyser;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\RawData\FilterHelper;

/**
 * The parser's own LZW decoder, reachable from the test.
 */
final class Softglaze_Pdft_Parser_Lzw extends FilterHelper {

	/**
	 * Decodes with the bundled library's LZWDecode.
	 *
	 * @param string $data Data.
	 * @return string
	 */
	public function lzw( $data ) {
		return $this->decodeFilterLZWDecode( $data, 0 );
	}
}

/**
 * Decode budget and LZWDecode.
 */
class ParserLimitsTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Removes the files the test wrote.
	 */
	public function tear_down() {
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * Writes a PDF to the test uploads folder.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Content.
	 * @return string Path.
	 */
	private function write_pdf( $name, $bytes ) {
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/softglaze-pdft-tests';
		wp_mkdir_p( $dir );
		$path = $dir . '/' . $name;
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->remember_file( $path );
		return $path;
	}

	/**
	 * A PDF with one page of text (objects 1-5) and the given extra objects after it.
	 *
	 * @param string[] $extra Bodies of objects 6, 7, ...
	 * @param int|null $size  Trailer /Size; the real one when null.
	 * @param bool     $page  Whether the page tree has the page; without it the file has no page.
	 * @return string
	 */
	private static function pdf( array $extra, $size = null, $page = true ) {
		$text   = 'BT /F1 12 Tf 72 720 Td (Example page text for the parser limits) Tj ET';
		$bodies = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => $page ? '<< /Type /Pages /Kids [3 0 R] /Count 1 >>' : '<< /Type /Pages /Kids [] /Count 0 >>',
			3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
			5 => self::stream( '', $text ),
		);
		foreach ( array_values( $extra ) as $index => $body ) {
			$bodies[ 6 + $index ] = $body;
		}

		$out     = "%PDF-1.7\n";
		$offsets = array();
		foreach ( $bodies as $number => $body ) {
			$offsets[ $number ] = strlen( $out );
			$out               .= $number . " 0 obj\n" . $body . "\nendobj\n";
		}
		$count = count( $bodies ) + 1;
		$xref  = strlen( $out );
		$out  .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$out .= sprintf( "%010d 00000 n \n", $offset );
		}
		return $out . "trailer\n<< /Size " . ( null === $size ? $count : (int) $size ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}

	/**
	 * A stream object body.
	 *
	 * @param string $entries Dictionary entries before /Length.
	 * @param string $data    Stream data.
	 * @return string
	 */
	private static function stream( $entries, $data ) {
		return '<< ' . $entries . ' /Length ' . strlen( $data ) . " >>\nstream\n" . $data . "\nendstream";
	}

	/**
	 * A stream of $mb megabytes of zero bytes, compressed twice (about 200 bytes in the file).
	 *
	 * @param int    $mb      Decoded size in MB.
	 * @param string $entries Extra dictionary entries.
	 * @return string
	 */
	private static function double_flate( $mb, $entries = '' ) {
		return self::stream( trim( $entries . ' /Filter [/FlateDecode /FlateDecode]' ), gzcompress( gzcompress( str_repeat( "\0", $mb * MB_IN_BYTES ), 9 ), 9 ) );
	}

	/**
	 * Six streams of 5 MB each in a 2 KB file: each is under the per-stream limit, together they
	 * pass a 12 MB budget, so the parse stops and the file waits for more memory.
	 *
	 * The sizes stay small on purpose: PHP 7.4 cannot reset its peak memory, and later tests
	 * (QuickScanTest) read that peak.
	 */
	public function test_streams_that_together_pass_the_budget_wait_for_more_memory() {
		$path   = $this->write_pdf( 'many-streams.pdf', self::pdf( array_fill( 0, 6, self::double_flate( 5 ) ) ) );
		$result = ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $path, 12 * MB_IN_BYTES );

		$this->assertLessThan( 4096, filesize( $path ) );
		$this->assertSame( array( 'deferred_memory', 'decode_budget' ), array( $result['status'], $result['error'] ) );
		$this->assertArrayNotHasKey( 'page_count', $result['columns'], 'no signal is read from a file the parse did not finish' );
		$this->assertArrayNotHasKey( 'is_encrypted', $result['columns'], 'the quick scan keeps its answer' );
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			// PHP 8.2+ measures this parse's own peak.
			$this->assertLessThan( 24, $result['columns']['parse_peak_mb'], 'the parse stops near the budget, not after 30 MB' );
		}

		// One such stream fits: the file reads as before.
		$one = $this->write_pdf( 'one-stream.pdf', self::pdf( array( self::double_flate( 5 ) ) ) );
		$this->assertSame( 'analysed', ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $one, 12 * MB_IN_BYTES )['status'] );
	}

	/**
	 * The budget follows the memory left: half of what remains after 32 MB, the comment frames and
	 * two copies of the file, and never less than twice the per-stream limit.
	 */
	public function test_the_budget_is_half_the_memory_left_after_the_fixed_parts() {
		$analyser = new Pdf_Analyser( 20 * MB_IN_BYTES );
		$size     = 3 * MB_IN_BYTES;
		$expected = ( $analyser->memory_available() - Pdf_Analyser::MEMORY_OVERHEAD - 2000 * Pdf_Analyser::COMMENT_FRAME_BYTES - 2 * $size ) / 2;
		$budget   = $analyser->decode_budget( $size, 2000 );
		$this->assertEqualsWithDelta( max( 2 * Pdf_Analyser::DECODE_LIMIT, $expected ), $budget, MB_IN_BYTES );
		if ( $expected > 2 * Pdf_Analyser::DECODE_LIMIT + 4 * MB_IN_BYTES ) {
			$this->assertGreaterThan( $analyser->decode_budget( $size, 4000 ), $analyser->decode_budget( $size, 0 ) );
		}

		// A host with little memory left still gets twice the per-stream limit.
		$limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', (string) ( memory_get_usage() + 40 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		try {
			$this->assertSame( 2 * Pdf_Analyser::DECODE_LIMIT, $analyser->decode_budget( $size ) );
		} finally {
			ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		}
	}

	/**
	 * A file of many streams (1.6 KB here, 300 MB decoded), read the way WP-CLI reads it:
	 * PHP without a memory limit, so only the budget stops it. Its own process shows the peak.
	 */
	public function test_a_small_file_that_expands_without_bound_stays_near_the_budget_without_a_memory_limit() {
		$path  = $this->write_pdf( 'expanding.pdf', self::pdf( array_fill( 0, 20, self::double_flate( 15 ) ), null, false ) );
		$child = self::measure_child( $path, '-1', 'default', 180 );

		$this->assertFalse( $child['timed_out'] );
		$this->assertIsArray( $child['result'], $child['stderr'] . $child['stdout'] );
		$this->assertSame( array( 'deferred_memory', 'decode_budget' ), array( $child['result']['status'], $child['result']['error'] ), wp_json_encode( $child['result'] ) );
		// measure.php sets WP_MAX_MEMORY_LIMIT to 256M, the ceiling while PHP has no limit: the budget is about 110 MB.
		$this->assertLessThan( 160, $child['result']['peak_above_start_mb'], wp_json_encode( $child['result'] ) );
	}

	/**
	 * Image streams are dropped by the parser right after decoding, so they are not decoded at all
	 * and do not count: eight images of 5 MB leave a 12 MB budget untouched.
	 */
	public function test_image_streams_are_neither_decoded_nor_counted() {
		$images = array_fill( 0, 8, self::double_flate( 5, '/Type /XObject /Subtype /Image /Width 2048 /Height 2560 /ColorSpace /DeviceGray /BitsPerComponent 8' ) );
		$path   = $this->write_pdf( 'images.pdf', self::pdf( $images ) );
		$result = ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $path, 12 * MB_IN_BYTES );

		$this->assertSame( 'analysed', $result['status'] );
		$this->assertSame( 1, $result['columns']['page_count'] );
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			$this->assertLessThan( 5, $result['columns']['parse_peak_mb'], 'no image was decoded' );
		}

		// Without /Type /XObject the parser keeps the content, so it is decoded and counted.
		$untyped = $this->write_pdf( 'untyped-images.pdf', self::pdf( array_fill( 0, 3, self::double_flate( 5, '/Subtype /Image' ) ) ) );
		$this->assertSame( 'decode_budget', ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $untyped, 12 * MB_IN_BYTES )['error'] );
	}

	/**
	 * Each object packed into an object stream becomes a PHP object, many times larger than its
	 * text. Objects beyond the count the memory estimate saw (the larger of the object headers and
	 * /Size) take Pdf_Analyser::OBJECT_BYTES of the budget each.
	 */
	public function test_objects_of_object_streams_beyond_the_estimate_count_against_the_budget() {
		// 10,000 objects in one object stream behind a /Size of 7: 50 MB of objects past a 16 MB budget.
		$header = '';
		$body   = '';
		for ( $i = 0; $i < 10000; $i++ ) {
			$header .= ( 100 + $i ) . ' ' . strlen( $body ) . ' ';
			$body   .= '[] ';
		}
		$packed = gzcompress( $header . $body, 9 );
		$path   = $this->write_pdf( 'packed.pdf', self::pdf( array( self::stream( '/Type /ObjStm /N 10000 /First ' . strlen( $header ) . ' /Filter /FlateDecode', $packed ) ), 7 ) );
		$scan   = ( new Comment_Scan() )->scan( $path, Pdf_Analyser::MAX_COMMENT_RUN );
		$this->assertLessThan( 100, $scan['objects'] );
		$result = ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $path, 16 * MB_IN_BYTES, $scan['objects'] );
		$this->assertSame( array( 'deferred_memory', 'decode_budget' ), array( $result['status'], $result['error'] ) );

		// An honest file of 2,000 pages in object streams: its /Size already counts them.
		$honest = $this->write_pdf( 'honest-objstm.pdf', self::object_stream_pdf( 2000 ) );
		$scan   = ( new Comment_Scan() )->scan( $honest, Pdf_Analyser::MAX_COMMENT_RUN );
		$this->assertGreaterThan( 2000, $scan['objects'] );
		$this->assertSame( 'analysed', ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $honest, 6 * MB_IN_BYTES, $scan['objects'] )['status'] );
		// Counted from zero, the same objects (10 MB at 5 KB each) pass the 6 MB budget.
		$this->assertSame( 'decode_budget', ( new Pdf_Analyser( 20 * MB_IN_BYTES ) )->parse( $honest, 6 * MB_IN_BYTES, 0 )['error'] );
	}

	/**
	 * analyse() works the budget out from the memory left and passes it to the parse; the outcome
	 * is a file that waits for more memory, with its own explanation on the screens. With 64 MB
	 * left and a per-stream limit of 4 MB the budget is about 16 MB, so eight streams of 3 MB pass it.
	 */
	public function test_analyse_reports_the_budget_and_the_screens_explain_it() {
		$path  = $this->write_pdf( 'expanding-analyse.pdf', self::pdf( array_fill( 0, 8, self::double_flate( 3 ) ) ) );
		$limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', (string) ( memory_get_usage() + 64 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		try {
			$result = ( new Pdf_Analyser( 20 * MB_IN_BYTES, 5, Pdf_Analyser::MEMORY_FACTOR, 4 * MB_IN_BYTES ) )->analyse( $path );
		} finally {
			ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test harness only.
		}
		$this->assertTrue( $result['parsed'] );
		$this->assertSame( array( 'deferred_memory', 'decode_budget' ), array( $result['status'], $result['error'] ) );

		$text = Scan_Status::error_message( 'decode_budget', 'deferred_memory' );
		$this->assertStringContainsString( 'compressed streams', $text );
		$this->assertStringContainsString( '--max-memory', $text );
		$this->assertSame( 'Needs more memory', Scan_Status::status_label( 'deferred_memory' ) );
	}

	/**
	 * LZWDecode output counts too, and its per-call limit comes from what is left of the budget.
	 */
	public function test_lzw_output_counts_against_the_budget() {
		$filters = new Bounded_Filter_Helper( 512 * KB_IN_BYTES );
		$data    = self::lzw_encode( str_repeat( 'Example text that repeats. ', 30000 ) )['data'];
		try {
			$filters->decodeFilter( 'LZWDecode', $data, 16 * MB_IN_BYTES );
			$this->fail( 'An output of 810,000 bytes does not fit a 512 KB budget.' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( 'limit exceeded', $e->getMessage(), 'stopped by the limit taken from the budget' );
		}
		$this->assertTrue( $filters->spent() );
		$this->assertSame( 0, $filters->used(), 'the output that did not fit was never kept' );
		try {
			$filters->decodeFilter( 'ASCIIHexDecode', '4142>' );
			$this->fail( 'Every decode after the budget is spent fails.' );
		} catch ( \Exception $e ) {
			$this->assertSame( Bounded_Filter_Helper::SPENT, $e->getMessage() );
		}

		$filters = new Bounded_Filter_Helper( 4 * MB_IN_BYTES );
		$this->assertSame( 810000, strlen( $filters->decodeFilter( 'LZWDecode', $data, 16 * MB_IN_BYTES ) ) );
		$this->assertSame( 810000, $filters->used() );
		$this->assertFalse( $filters->spent() );
	}

	/**
	 * The proof that the linear LZWDecode keeps the parser's results: on a corpus of text, random
	 * bytes over several alphabets, runs, all-literal sequences and clear-code streams, encoded with
	 * and without a clear-table code first, with and without EOD, with clear codes every 700 codes
	 * and cut short at three points, it returns exactly what the parser's own decoder returns
	 * wherever that decoder is right, and the encoded input wherever there is an EOD.
	 *
	 * The parser's decoder is wrong on two kinds of valid stream (see the next test); the corpus
	 * records them and the assertions check that each wrong case is one of those two.
	 */
	public function test_lzw_matches_the_parsers_decoder_wherever_that_one_is_right() {
		$ours     = new Bounded_Filter_Helper( PHP_INT_MAX );
		$theirs   = new Softglaze_Pdft_Parser_Lzw();
		$covered  = array();
		$compared = 0;
		$wrong    = 0;

		foreach ( self::lzw_corpus() as $name => $input ) {
			foreach ( array( 'plain' => array(), 'clears' => array( 'clear_every' => 700 ), 'no_clear_first' => array( 'clear_first' => false ) ) as $variant => $options ) {
				$encoded = self::lzw_encode( $input, $options );
				$label   = $name . ' ' . $variant;
				$mine    = $ours->decodeFilter( 'LZWDecode', $encoded['data'] );
				$this->assertSame( $input, $mine, $label . ': the encoded input comes back' );

				list( $parser, $warned ) = self::quietly( array( $theirs, 'lzw' ), $encoded['data'] );
				if ( $parser !== $input ) {
					++$wrong;
					$this->assertTrue( $encoded['kwkwk'] > 0 || ! $encoded['clear_first'], $label . ': the parser is wrong only after a KwKwK code or without a first clear-table code' );
					continue;
				}
				$this->assertFalse( $warned, $label );
				$this->assertSame( $parser, $mine, $label );
				++$compared;
				$covered['width_10'] = ! empty( $covered['width_10'] ) || $encoded['widest'] >= 10;
				$covered['width_12'] = ! empty( $covered['width_12'] ) || $encoded['widest'] >= 12;
				$covered['table_codes'] = ! empty( $covered['table_codes'] ) || $encoded['table_codes'] > 0;
				$covered['clear_codes'] = ! empty( $covered['clear_codes'] ) || $encoded['clears'] > 0;

				// No EOD: both read the padding bits as one last, shorter code.
				$no_eod = self::lzw_encode( $input, $options + array( 'eod' => false ) );
				list( $parser, $warned ) = self::quietly( array( $theirs, 'lzw' ), $no_eod['data'] );
				$this->assertFalse( $warned, $label . ' no EOD' );
				$this->assertSame( $parser, $ours->decodeFilter( 'LZWDecode', $no_eod['data'] ), $label . ' no EOD' );
				$covered['no_eod'] = true;

				// Cut short: the bits of the code that was cut are read as a shorter code by both.
				$length = strlen( $encoded['data'] );
				foreach ( array_unique( array( intdiv( $length, 3 ), intdiv( $length, 2 ), $length - 2 ) ) as $cut ) {
					if ( $cut < 2 ) {
						continue;
					}
					$short                   = substr( $encoded['data'], 0, $cut );
					list( $parser, $warned ) = self::quietly( array( $theirs, 'lzw' ), $short );
					$this->assertFalse( $warned, $label . ' cut at ' . $cut );
					$this->assertSame( $parser, $ours->decodeFilter( 'LZWDecode', $short ), $label . ' cut at ' . $cut );
					$covered['truncated'] = true;
				}
			}
		}

		$this->assertSame( array( 'width_10', 'width_12', 'table_codes', 'clear_codes', 'no_eod', 'truncated' ), array_keys( array_filter( $covered ) ), 'every kind of stream was compared' );
		$this->assertGreaterThan( 20, $compared );
		$this->assertGreaterThan( 0, $wrong, 'the corpus also holds streams the parser decodes wrongly' );
	}

	/**
	 * Two kinds of valid stream the parser's decoder gets wrong, and this one gets right: a code
	 * that names the entry being defined (KwKwK, as in any run of one byte), and a stream that does
	 * not start with a clear-table code.
	 */
	public function test_lzw_decodes_what_the_parsers_decoder_gets_wrong() {
		$ours   = new Bounded_Filter_Helper( PHP_INT_MAX );
		$theirs = new Softglaze_Pdft_Parser_Lzw();

		$run = self::lzw_encode( 'aaaaaa' );
		$this->assertSame( 2, $run['kwkwk'] );
		$this->assertSame( 'aaaaaa', $ours->decodeFilter( 'LZWDecode', $run['data'] ) );
		$this->assertSame( 'aaaaa', $theirs->lzw( $run['data'] ), 'the parser loses a byte here' );

		$bare = self::lzw_encode( 'TOBEORNOTTOBEORTOBEORNOT', array( 'clear_first' => false ) );
		$this->assertSame( 0, $bare['kwkwk'] );
		$this->assertSame( 'TOBEORNOTTOBEORTOBEORNOT', $ours->decodeFilter( 'LZWDecode', $bare['data'] ) );
		list( $parser ) = self::quietly( array( $theirs, 'lzw' ), $bare['data'] );
		$this->assertNotSame( 'TOBEORNOTTOBEORTOBEORNOT', $parser );
	}

	/**
	 * A code that is not defined yet means damaged data: decoding stops, keeps what it decoded,
	 * and raises no PHP warning (PHPUnit turns warnings into errors here).
	 */
	public function test_lzw_stops_at_an_undefined_code_without_warnings() {
		$ours = new Bounded_Filter_Helper( PHP_INT_MAX );
		// Clear, "A", "B", then 300 while the next free code is 259, then "C" and EOD.
		$this->assertSame( 'AB', $ours->decodeFilter( 'LZWDecode', self::lzw_codes( array( 256, 65, 66, 300, 67, 257 ) ) ) );
		// A table code right after a clear-table code.
		$this->assertSame( '', $ours->decodeFilter( 'LZWDecode', self::lzw_codes( array( 256, 258, 65, 257 ) ) ) );
		// Clear-table codes only, then a short code of the bits left over, as in the slow stream.
		foreach ( array( 4096, 4097, 4103 ) as $bytes ) {
			$this->assertSame( ( new Softglaze_Pdft_Parser_Lzw() )->lzw( self::clear_code_stream( $bytes ) ), $ours->decodeFilter( 'LZWDecode', self::clear_code_stream( $bytes ) ) );
		}
	}

	/**
	 * 512 KB of LZW data decodes in well under a second: a stream of clear-table codes
	 * (261 s with the parser's decoder) and 512 KB of real data.
	 */
	public function test_a_512_kb_lzw_stream_decodes_in_well_under_a_second() {
		$ours  = new Bounded_Filter_Helper( PHP_INT_MAX );
		$clear = self::clear_code_stream( 512 * KB_IN_BYTES );
		$start = microtime( true );
		$this->assertSame( '@', $ours->decodeFilter( 'LZWDecode', $clear, Pdf_Analyser::DECODE_LIMIT ), 'nothing but the seven bits left over' );
		$this->assertLessThan( 1.0, microtime( true ) - $start );

		// Random bytes hardly compress, so 400 KB encode to more than 512 KB.
		mt_srand( 512 );
		$input = '';
		for ( $i = 0; $i < 400 * KB_IN_BYTES; $i++ ) {
			$input .= chr( mt_rand( 0, 255 ) );
		}
		$data = self::lzw_encode( $input )['data'];
		$this->assertGreaterThan( 512 * KB_IN_BYTES, strlen( $data ) );
		$data  = substr( $data, 0, 512 * KB_IN_BYTES );
		$start = microtime( true );
		$out   = $ours->decodeFilter( 'LZWDecode', $data, Pdf_Analyser::DECODE_LIMIT );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
		$this->assertSame( substr( $input, 0, strlen( $out ) - 64 ), substr( $out, 0, -64 ), 'all but the code cut at 512 KB' );
	}

	/**
	 * A PDF with that 512 KB LZW stream is analysed in its own process within a second
	 * (the parser's decoder needed 261 s; the child is stopped after 60).
	 */
	public function test_a_pdf_with_a_512_kb_lzw_stream_is_analysed_in_under_a_second() {
		$path  = $this->write_pdf( 'lzw-512k.pdf', self::pdf( array( self::stream( '/Filter /LZWDecode', self::clear_code_stream( 512 * KB_IN_BYTES ) ) ) ) );
		$child = self::measure_child( $path, '256M', 'default', 60 );

		$this->assertFalse( $child['timed_out'], 'the parse ended' );
		$this->assertIsArray( $child['result'], $child['stderr'] . $child['stdout'] );
		$this->assertSame( 'analysed', $child['result']['status'], wp_json_encode( $child['result'] ) );
		$this->assertLessThan( 1.0, $child['result']['seconds'], wp_json_encode( $child['result'] ) );
	}

	/**
	 * Calls a decoder with PHP warnings caught, since the parser's decoder warns on some streams.
	 *
	 * @param callable $decoder Decoder.
	 * @param string   $data    Data.
	 * @return array{0: string, 1: bool} Output and whether it warned.
	 */
	private static function quietly( $decoder, $data ) {
		$warned = false;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the parser's decoder warns on undefined codes; the test records it.
		set_error_handler(
			static function () use ( &$warned ) {
				$warned = true;
				return true;
			}
		);
		try {
			$out = call_user_func( $decoder, $data );
		} finally {
			restore_error_handler();
		}
		return array( $out, $warned );
	}

	/**
	 * The comparison corpus: text, random bytes over 2, 16, 64 and 256 values, runs, all-literal
	 * sequences that still widen the codes to 12 bits, sizes from 1 byte to 20 KB.
	 *
	 * @return array<string, string>
	 */
	private static function lzw_corpus() {
		mt_srand( 20261122 );
		$words = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$word = '';
			for ( $j = mt_rand( 2, 9 ); $j > 0; $j-- ) {
				$word .= chr( mt_rand( 97, 122 ) );
			}
			$words[] = $word;
		}

		$corpus = array(
			'one byte'  => 'x',
			'two bytes' => 'xy',
			'run'       => str_repeat( 'a', 3000 ),
			'pairs'     => str_repeat( 'ab', 2000 ),
		);
		// Every byte pair at most once, so every code is a byte and the table still fills to 12-bit codes.
		$literal = '';
		for ( $a = 1; $a < 64 && strlen( $literal ) < 3500; $a++ ) {
			for ( $b = $a + 1; $b < 128 && strlen( $literal ) < 3500; $b++ ) {
				$literal .= chr( $a ) . chr( $b );
			}
		}
		$corpus['literal'] = $literal;
		foreach ( array( 300, 3000, 12000, 20000 ) as $length ) {
			for ( $k = 0; $k < 4; $k++ ) {
				$text = '';
				while ( strlen( $text ) < $length ) {
					$text .= $words[ mt_rand( 0, 299 ) ] . ( mt_rand( 0, 9 ) > 0 ? ' ' : "\n" );
				}
				$corpus[ 'text ' . $length . ' #' . $k ] = $text;
			}
			foreach ( array( 2, 16, 64, 256 ) as $alphabet ) {
				$bytes = '';
				for ( $i = 0; $i < $length; $i++ ) {
					$bytes .= chr( mt_rand( 0, $alphabet - 1 ) );
				}
				$corpus[ 'bytes of ' . $alphabet . ' values, ' . $length ] = $bytes;
			}
		}
		return $corpus;
	}

	/**
	 * LZW-encodes bytes as PDF writers do: codes of 9 to 12 bits written most significant bit
	 * first, the width growing one code early (EarlyChange 1), a clear-table code when the table is
	 * full. An independent encoder, so the decoders are checked against the original bytes.
	 *
	 * @param string $input   Bytes.
	 * @param array  $options clear_first (true), eod (true), clear_every (0 for only when full).
	 * @return array{data: string, kwkwk: int, table_codes: int, clears: int, widest: int, clear_first: bool}
	 */
	private static function lzw_encode( $input, array $options = array() ) {
		$options = array_merge(
			array(
				'clear_first' => true,
				'eod'         => true,
				'clear_every' => 0,
			),
			$options
		);
		$base    = array();
		for ( $i = 0; $i < 256; $i++ ) {
			$base[ chr( $i ) ] = $i;
		}
		$table  = $base;
		$next   = 258;
		$width  = 9;
		$writer = self::bit_writer();
		$facts  = array(
			'kwkwk'       => 0,
			'table_codes' => 0,
			'clears'      => 0,
			'widest'      => 9,
			'clear_first' => (bool) $options['clear_first'],
		);
		$added  = -1;
		$since  = 0;
		$emit   = static function ( $code ) use ( $writer, &$width, &$facts, &$added ) {
			if ( $code === $added ) {
				// The code of the entry added one step before: the decoder has not defined it yet.
				++$facts['kwkwk'];
			}
			if ( $code >= 258 ) {
				++$facts['table_codes'];
			}
			$writer( $code, $width );
			$facts['widest'] = max( $facts['widest'], $width );
		};
		if ( $options['clear_first'] ) {
			$writer( 256, 9 );
		}

		$current = '';
		$length  = strlen( $input );
		for ( $i = 0; $i < $length; $i++ ) {
			$byte = $input[ $i ];
			if ( '' === $current || isset( $table[ $current . $byte ] ) ) {
				$current .= $byte;
				continue;
			}
			$emit( $table[ $current ] );
			$table[ $current . $byte ] = $next;
			$added                     = $next;
			++$next;
			++$since;
			if ( $next >= ( 1 << $width ) && $width < 12 ) {
				++$width;
			}
			if ( $next >= 4094 || ( $options['clear_every'] > 0 && $since >= $options['clear_every'] ) ) {
				$writer( 256, $width );
				++$facts['clears'];
				$table = $base;
				$next  = 258;
				$width = 9;
				$added = -1;
				$since = 0;
			}
			$current = $byte;
		}
		if ( '' !== $current ) {
			$emit( $table[ $current ] );
			// The decoder adds an entry for this code too, so EOD may already need the next width.
			++$next;
			if ( $next >= ( 1 << $width ) && $width < 12 ) {
				++$width;
			}
		}
		if ( $options['eod'] ) {
			$writer( 257, $width );
		}

		return array( 'data' => $writer() ) + $facts;
	}

	/**
	 * Codes of 9 bits each (no table entries reach 511 in these streams), packed.
	 *
	 * @param int[] $codes Codes.
	 * @return string
	 */
	private static function lzw_codes( array $codes ) {
		return self::pack_codes(
			array_map(
				static function ( $code ) {
					return array( $code, 9 );
				},
				$codes
			)
		);
	}

	/**
	 * Packs codes most significant bit first, padding the last byte with zero bits.
	 *
	 * @param array<int, array{0: int, 1: int}> $codes Code and width pairs.
	 * @return string
	 */
	private static function pack_codes( array $codes ) {
		$writer = self::bit_writer();
		foreach ( $codes as $code ) {
			$writer( $code[0], $code[1] );
		}
		return $writer();
	}

	/**
	 * A writer of codes, most significant bit first, straight into bytes (an array of codes would
	 * hold hundreds of MB for the large streams). Called with a code and a width, it adds the code;
	 * called with nothing, it returns the bytes, the last one padded with zero bits.
	 *
	 * @return callable
	 */
	private static function bit_writer() {
		$out    = '';
		$buffer = 0;
		$bits   = 0;
		return static function ( $code = null, $width = 0 ) use ( &$out, &$buffer, &$bits ) {
			if ( null === $code ) {
				return 0 === $bits ? $out : $out . chr( ( $buffer << ( 8 - $bits ) ) & 0xFF );
			}
			$buffer = ( $buffer << $width ) | $code;
			$bits  += $width;
			while ( $bits >= 8 ) {
				$bits -= 8;
				$out  .= chr( ( $buffer >> $bits ) & 0xFF );
			}
			$buffer &= ( 1 << $bits ) - 1;
			return null;
		};
	}

	/**
	 * The slow stream: $bytes bytes of clear-table codes, which output nothing.
	 *
	 * @param int $bytes Length.
	 * @return string
	 */
	private static function clear_code_stream( $bytes ) {
		$writer = self::bit_writer();
		for ( $i = (int) ceil( $bytes * 8 / 9 ); $i > 0; $i-- ) {
			$writer( 256, 9 );
		}
		return substr( $writer(), 0, $bytes );
	}
}
