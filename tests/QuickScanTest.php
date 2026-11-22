<?php
/**
 * The quick scan reads only the first 1,024 and the last 65,536 bytes of a file, hashes
 * it by streaming, and reports the header, %%EOF, /Encrypt and /Linearized facts of every fixture.
 *
 * Fixtures come from tools/fixtures/make-fixtures.py (dev/fixtures, at /work/dev/fixtures
 * in php-wasm). Temporary files go to get_temp_dir().
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Quick_Scan;

/**
 * Quick-scan facts per fixture, bounded reads and refused paths.
 */
class QuickScanTest extends WP_UnitTestCase {

	const HEAD = 1024;
	const TAIL = 65536;

	/**
	 * The manifest columns, in order.
	 */
	const MANIFEST_COLUMNS = array(
		'id',
		'file',
		'expected_scan_status',
		'expected_tagged',
		'expected_title',
		'expected_title_source',
		'expected_display_doc_title',
		'expected_lang',
		'expected_text_layer',
		'expected_likely_scanned',
		'expected_pages',
		'expected_has_forms',
		'expected_encrypted',
		'expected_pdfua_part',
		'expected_pdf_version',
		'notes',
	);

	/**
	 * Temporary files written by a test, removed in tear_down().
	 *
	 * @var string[]
	 */
	private $temp_files = array();

	/**
	 * Removes the temporary files.
	 */
	public function tear_down() {
		foreach ( $this->temp_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->temp_files = array();
		parent::tear_down();
	}

	/**
	 * Absolute path of a file under dev/fixtures/pdf.
	 *
	 * @param string $file Path relative to dev/fixtures/pdf.
	 * @return string
	 */
	private static function fixture( $file ) {
		return dirname( __DIR__ ) . '/dev/fixtures/pdf/' . $file;
	}

	/**
	 * Quick-scan facts by fixture, designed with the fixtures and confirmed by
	 * tools/fixtures/verify-fixtures.py: file, status, version, has_eof, eof_count, encrypted, linearized.
	 *
	 * @return array<string, array>
	 */
	private static function expectations() {
		$pdf = static function ( $file, $version, $eof = 1, $encrypted = false, $linearized = false ) {
			return array( $file, null, $version, $eof > 0, $eof, $encrypted, $linearized );
		};
		$not = static function ( $file ) {
			return array( $file, 'not_pdf', null, false, 0, false, false );
		};

		return array(
			'F00' => $pdf( 'smoke.pdf', '1.3' ),
			'F01' => $pdf( 'tagged-en.pdf', '1.7' ),
			'F02' => $pdf( 'untagged-en.pdf', '1.4' ),
			'F03' => $pdf( 'marked-only.pdf', '1.4' ),
			'F04' => $pdf( 'scanned-image.pdf', '1.4' ),
			'F05' => $pdf( 'mixed-partial.pdf', '1.4' ),
			'F06' => $pdf( 'encrypted-user.pdf', '1.7', 1, true ),
			'F07' => $pdf( 'encrypted-owner-only.pdf', '1.7', 1, true ),
			'F08' => $pdf( 'truncated.pdf', '1.4', 0 ),
			'F09' => $not( 'not-a-pdf.pdf' ),
			'F10' => $pdf( 'garbage.pdf', '1.7', 0 ),
			'F11' => $pdf( 'large/large-60mb.pdf', '1.4' ),
			'F12' => $pdf( 'many-pages.pdf', '1.4' ),
			'F13' => $pdf( 'lang-es.pdf', '1.6' ),
			'F14' => $pdf( 'lang-zh.pdf', '1.4' ),
			'F15' => $pdf( 'lang-ar.pdf', '1.4' ),
			'F16' => $pdf( 'xmp-title-only.pdf', '1.4' ),
			'F17' => $pdf( 'pdfua-claim.pdf', '1.7' ),
			'F18' => $pdf( 'form-fields.pdf', '1.4' ),
			'F19' => $pdf( 'object-streams.pdf', '1.5' ),
			'F20' => $pdf( 'incremental-update.pdf', '1.4', 2 ),
			'F21' => $pdf( 'pdf-2-0.pdf', '2.0' ),
			// qpdf ends a linearized file's first-page section with its own %%EOF, so the file has two.
			'F22' => $pdf( 'linearized.pdf', '1.7', 2, false, true ),
			'F23' => $pdf( 'hostile-strings.pdf', '1.4' ),
			'F24' => $pdf( 'inflate-bomb.pdf', '1.4' ),
			'F25' => $pdf( 'deep-nesting.pdf', '1.4' ),
			'F26' => $pdf( 'page-tree-cycle.pdf', '1.4' ),
			'F27' => $not( 'zero-bytes.pdf' ),
			'F28' => $pdf( 'no-display-title.pdf', '1.7' ),
			'F29' => $not( 'php-in-pdf.pdf' ),
			'F30' => $pdf( 'comment-recursion.pdf', '1.4' ),
		);
	}

	/**
	 * Data provider: one case per fixture.
	 *
	 * @return array<string, array>
	 */
	public function fixture_cases() {
		$cases = array();
		foreach ( self::expectations() as $id => $expected ) {
			$cases[ $id ] = array_merge( array( $id ), $expected );
		}
		return $cases;
	}

	/**
	 * Writes bytes to a temporary file.
	 *
	 * @param string $bytes Content.
	 * @return string Path.
	 */
	private function temp_file( $bytes ) {
		$path = tempnam( get_temp_dir(), 'sgpdft' );
		$this->assertNotFalse( $path );
		$this->temp_files[] = $path;
		$this->assertSame( strlen( $bytes ), file_put_contents( $path, $bytes ) );
		return $path;
	}

	/**
	 * Bytes of a given length made of zeros (never part of a marker), with strings placed at offsets.
	 *
	 * @param int                $length  Total length.
	 * @param array<int, string> $markers Offset => string.
	 * @return string
	 */
	private static function layout( $length, array $markers ) {
		$bytes = str_repeat( '0', $length );
		foreach ( $markers as $offset => $marker ) {
			$bytes = substr_replace( $bytes, $marker, $offset, strlen( $marker ) );
		}
		return substr( $bytes, 0, $length );
	}

	/**
	 * Every fixture's quick-scan facts: status, version, %%EOF, /Encrypt, /Linearized, size and SHA-1.
	 *
	 * @dataProvider fixture_cases
	 *
	 * @param string      $id         Fixture ID.
	 * @param string      $file       File under dev/fixtures/pdf.
	 * @param string|null $status     Expected status.
	 * @param string|null $version    Expected PDF version.
	 * @param bool        $has_eof    Whether %%EOF is in the tail window.
	 * @param int         $eof_count  How many %%EOF markers are in the tail window.
	 * @param bool        $encrypted  Whether /Encrypt is in the trailer area.
	 * @param bool        $linearized Whether the linearization dictionary is in the first 1 KB.
	 */
	public function test_fixture_facts( $id, $file, $status, $version, $has_eof, $eof_count, $encrypted, $linearized ) {
		$path = self::fixture( $file );
		$this->assertFileExists( $path, $id . ': run tools/fixtures/make-fixtures.py' );

		$facts = ( new Quick_Scan() )->scan( $path );

		$this->assertSame(
			array( 'status', 'file_size', 'file_sha1', 'pdf_version', 'has_eof', 'eof_count', 'is_encrypted', 'is_linearized' ),
			array_keys( $facts ),
			$id
		);
		$this->assertSame( $status, $facts['status'], $id . ' status' );
		$this->assertSame( $version, $facts['pdf_version'], $id . ' version' );
		$this->assertSame( $has_eof, $facts['has_eof'], $id . ' %%EOF present' );
		$this->assertSame( $eof_count, $facts['eof_count'], $id . ' %%EOF count' );
		$this->assertSame( $encrypted, $facts['is_encrypted'], $id . ' encrypted' );
		$this->assertSame( $linearized, $facts['is_linearized'], $id . ' linearized' );
		$this->assertSame( filesize( $path ), $facts['file_size'], $id . ' size' );
		$this->assertSame( sha1_file( $path ), $facts['file_sha1'], $id . ' SHA-1' );
	}

	/**
	 * The manifest has exactly these columns and the rows F00-F30, every file exists, and
	 * where it asserts a version, encryption or not_pdf, the quick-scan table above agrees.
	 */
	public function test_manifest_agrees_with_the_quick_scan_table() {
		$manifest = dirname( __DIR__ ) . '/dev/fixtures/MANIFEST.csv';
		$this->assertFileExists( $manifest );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test reads the local manifest.
		$handle = fopen( $manifest, 'rb' );
		$header = fgetcsv( $handle, 0, ',', '"', '' );
		$this->assertSame( self::MANIFEST_COLUMNS, $header );

		$rows = array();
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$rows[] = array_combine( $header, $line );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$expected = self::expectations();
		$this->assertSame( array_keys( $expected ), array_column( $rows, 'id' ) );

		foreach ( $rows as $row ) {
			$table = $expected[ $row['id'] ];
			$this->assertSame( $table[0], $row['file'], $row['id'] . ' file' );
			$this->assertFileExists( self::fixture( $row['file'] ), $row['id'] );
			if ( '' !== $row['expected_pdf_version'] ) {
				$this->assertSame( $row['expected_pdf_version'], $table[2], $row['id'] . ' version' );
			}
			if ( '' !== $row['expected_encrypted'] ) {
				$this->assertSame( 'yes' === $row['expected_encrypted'], $table[5], $row['id'] . ' encrypted' );
			}
			$this->assertSame( 'not_pdf' === $row['expected_scan_status'], 'not_pdf' === $table[1], $row['id'] . ' not_pdf' );
		}
	}

	/**
	 * Markers placed between the two windows are never seen; the same markers inside the windows are.
	 */
	public function test_markers_outside_the_windows_are_never_read() {
		$size    = 1048576;
		$middle  = array(
			0      => "%PDF-1.4\n",
			2048   => '<< /Linearized 1 /L 1048576 >>',
			4096   => '%PDF-9.9',
			500000 => "trailer\n<< /Size 3 /Root 1 0 R /Encrypt 2 0 R >>\nstartxref\n0\n%%EOF\n",
		);
		$outside = ( new Quick_Scan() )->scan( $this->temp_file( self::layout( $size, $middle ) ) );

		$this->assertNull( $outside['status'] );
		$this->assertSame( '1.4', $outside['pdf_version'] );
		$this->assertFalse( $outside['has_eof'] );
		$this->assertSame( 0, $outside['eof_count'] );
		$this->assertFalse( $outside['is_encrypted'] );
		$this->assertFalse( $outside['is_linearized'] );
		$this->assertSame( $size, $outside['file_size'] );

		$inside = ( new Quick_Scan() )->scan(
			$this->temp_file(
				self::layout(
					$size,
					array(
						0             => "%PDF-1.5\n",
						100           => '<< /Linearized 1 /L 1048576 >>',
						$size - 40000 => "trailer\n<< /Size 3 /Root 1 0 R /Encrypt 2 0 R >>\nstartxref\n0\n%%EOF\n",
					)
				)
			)
		);
		$this->assertSame( '1.5', $inside['pdf_version'] );
		$this->assertTrue( $inside['has_eof'] );
		$this->assertSame( 1, $inside['eof_count'] );
		$this->assertTrue( $inside['is_encrypted'] );
		$this->assertTrue( $inside['is_linearized'] );
	}

	/**
	 * The head window is exactly 1,024 bytes: a header that ends at byte 1,024 is found, one that
	 * crosses it is not; the version digits after byte 1,024 are not read.
	 */
	public function test_head_window_is_exactly_1024_bytes() {
		$scanner = new Quick_Scan();

		$ends_inside = $scanner->scan( $this->temp_file( self::layout( 200000, array( self::HEAD - 5 => '%PDF-1.4' ) ) ) );
		$this->assertNull( $ends_inside['status'] );
		$this->assertNull( $ends_inside['pdf_version'] );

		$version_inside = $scanner->scan( $this->temp_file( self::layout( 200000, array( self::HEAD - 8 => '%PDF-1.4' ) ) ) );
		$this->assertNull( $version_inside['status'] );
		$this->assertSame( '1.4', $version_inside['pdf_version'] );

		$crosses = $scanner->scan( $this->temp_file( self::layout( 200000, array( self::HEAD - 4 => '%PDF-1.4' ) ) ) );
		$this->assertSame( 'not_pdf', $crosses['status'] );
		$this->assertNull( $crosses['pdf_version'] );

		$linearized_inside = $scanner->scan( $this->temp_file( self::layout( 200000, array( 0 => '%PDF-1.4', self::HEAD - 13 => '/Linearized 1' ) ) ) );
		$this->assertTrue( $linearized_inside['is_linearized'] );

		$linearized_crosses = $scanner->scan( $this->temp_file( self::layout( 200000, array( 0 => '%PDF-1.4', self::HEAD - 12 => '/Linearized 1' ) ) ) );
		$this->assertFalse( $linearized_crosses['is_linearized'] );
	}

	/**
	 * The tail window is exactly 65,536 bytes: %%EOF starting at its first byte is counted, one
	 * starting a byte earlier is not.
	 */
	public function test_tail_window_is_exactly_65536_bytes() {
		$scanner = new Quick_Scan();
		$size    = 200000;

		$at_edge = $scanner->scan( $this->temp_file( self::layout( $size, array( 0 => '%PDF-1.4', $size - self::TAIL => '%%EOF' ) ) ) );
		$this->assertTrue( $at_edge['has_eof'] );
		$this->assertSame( 1, $at_edge['eof_count'] );

		$before_edge = $scanner->scan( $this->temp_file( self::layout( $size, array( 0 => '%PDF-1.4', $size - self::TAIL - 1 => '%%EOF' ) ) ) );
		$this->assertFalse( $before_edge['has_eof'] );
		$this->assertSame( 0, $before_edge['eof_count'] );

		$encrypt_at_edge = $scanner->scan( $this->temp_file( self::layout( $size, array( 0 => '%PDF-1.4', $size - self::TAIL => '/Encrypt 5 0 R' ) ) ) );
		$this->assertTrue( $encrypt_at_edge['is_encrypted'] );

		$encrypt_before_edge = $scanner->scan( $this->temp_file( self::layout( $size, array( 0 => '%PDF-1.4', $size - self::TAIL - 1 => '/Encrypt 5 0 R' ) ) ) );
		$this->assertFalse( $encrypt_before_edge['is_encrypted'] );
	}

	/**
	 * A file smaller than either window is read without warnings, and in a file of exactly
	 * 1,024 + 65,536 bytes the two windows meet: a marker at byte 1,024 belongs to the tail.
	 */
	public function test_small_and_boundary_sized_files() {
		$scanner = new Quick_Scan();

		$tiny = $scanner->scan( $this->temp_file( "%PDF-1.0\ntrailer << >>\n%%EOF" ) );
		$this->assertSame( '1.0', $tiny['pdf_version'] );
		$this->assertSame( 1, $tiny['eof_count'] );

		$exact = $scanner->scan( $this->temp_file( self::layout( self::HEAD + self::TAIL, array( 0 => '%PDF-1.6', self::HEAD => '%%EOF' ) ) ) );
		$this->assertSame( '1.6', $exact['pdf_version'] );
		$this->assertSame( 1, $exact['eof_count'] );
	}

	/**
	 * Scanning the 60 MB fixture never holds the file in memory: hash_file() streams it and only the
	 * two windows are read into strings.
	 */
	public function test_a_large_file_is_never_loaded_whole() {
		$path = self::fixture( 'large/large-60mb.pdf' );
		$this->assertFileExists( $path, 'run tools/fixtures/make-fixtures.py' );
		$size = filesize( $path );
		$this->assertGreaterThan( 50 * MB_IN_BYTES, $size );

		$scanner = new Quick_Scan();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$before      = memory_get_usage();
		$peak_before = memory_get_peak_usage();
		$facts       = $scanner->scan( $path );
		$peak_after  = memory_get_peak_usage();

		$this->assertSame( '1.4', $facts['pdf_version'] );
		$this->assertSame( $size, $facts['file_size'] );
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			$this->assertLessThan( 2 * MB_IN_BYTES, $peak_after - $before );
			return;
		}
		// PHP 7.4 cannot reset the peak, so first prove that a full load would have raised it.
		$this->assertLessThan( $before + $size - 2 * MB_IN_BYTES, $peak_before, 'the earlier peak leaves room to see a full load' );
		$this->assertLessThan( 2 * MB_IN_BYTES, max( 0, $peak_after - max( $peak_before, $before ) ) );
	}

	/**
	 * F29 is a PHP file with a .pdf name: scanning it prints nothing and runs nothing.
	 */
	public function test_php_file_named_pdf_is_never_run() {
		$this->expectOutputString( '' );

		$facts = ( new Quick_Scan() )->scan( self::fixture( 'php-in-pdf.pdf' ) );

		$this->assertSame( 'not_pdf', $facts['status'] );
		$this->assertFalse( defined( 'SOFTGLAZE_PDFT_F29_RAN' ) );
	}

	/**
	 * No file at the path: `missing`, without a warning (PHPUnit turns warnings into errors).
	 */
	public function test_missing_paths() {
		$scanner = new Quick_Scan();

		foreach ( array( self::fixture( 'no-such-file.pdf' ), dirname( self::fixture( 'smoke.pdf' ) ) ) as $path ) {
			$facts = $scanner->scan( $path );
			$this->assertSame( 'missing', $facts['status'], $path );
			$this->assertNull( $facts['file_size'] );
			$this->assertNull( $facts['file_sha1'] );
			$this->assertNull( $facts['pdf_version'] );
		}
	}

	/**
	 * Stream-wrapper paths, NUL bytes and non-strings are refused before any filesystem call: a
	 * registered test wrapper is never touched, and no warning is raised.
	 */
	public function test_stream_and_invalid_paths_are_refused_untouched() {
		$this->assertTrue( stream_wrapper_register( 'sgpdftprobe', 'Softglaze_Pdft_Probe_Stream' ) );
		Softglaze_Pdft_Probe_Stream::$touched = false;

		try {
			$scanner = new Quick_Scan();
			$paths   = array(
				'sgpdftprobe://fixture.pdf',
				'phar:///tmp/softglaze-pdft.phar/file.pdf',
				'http://example.invalid/file.pdf',
				'php://memory',
				'file://' . self::fixture( 'smoke.pdf' ),
				self::fixture( 'smoke.pdf' ) . "\0.txt",
				'',
				null,
				array( self::fixture( 'smoke.pdf' ) ),
			);
			foreach ( $paths as $path ) {
				$facts = $scanner->scan( $path );
				$this->assertSame( 'unreadable', $facts['status'], var_export( $path, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				$this->assertNull( $facts['file_sha1'] );
			}
			$this->assertFalse( Softglaze_Pdft_Probe_Stream::$touched, 'the stream wrapper was never opened or stat()ed' );
		} finally {
			stream_wrapper_unregister( 'sgpdftprobe' );
		}
	}

	/**
	 * With a hash limit, a file over it is not hashed, and everything else
	 * is read as before; a file at the limit is hashed.
	 */
	public function test_hash_limit_skips_the_hash_of_a_larger_file() {
		$path = self::fixture( 'tagged-en.pdf' );
		$size = filesize( $path );

		$over = ( new Quick_Scan() )->scan( $path, $size - 1 );
		$this->assertNull( $over['file_sha1'], 'over the limit: not hashed' );
		$this->assertSame( $size, $over['file_size'] );

		$at = ( new Quick_Scan() )->scan( $path, $size );
		$this->assertSame( sha1_file( $path ), $at['file_sha1'], 'at the limit: hashed' );
		$this->assertSame( $at, ( new Quick_Scan() )->scan( $path ), 'no limit: hashed' );

		unset( $over['file_sha1'], $at['file_sha1'] );
		$this->assertSame( $at, $over, 'every other fact is the same' );
	}

	/**
	 * The class reads files only through bounded file_get_contents() calls and hash_file():
	 * no include, require or eval, and no other way to read or run a file.
	 */
	public function test_source_has_only_bounded_reads() {
		$source = SOFTGLAZE_PDFT_DIR . 'includes/class-quick-scan.php';
		$this->assertFileExists( $source );

		$tokens = token_get_all( (string) file_get_contents( $source ) );
		$denied = array( 'fopen', 'file', 'readfile', 'fread', 'fpassthru', 'stream_get_contents', 'unserialize', 'parse_ini_file', 'highlight_file', 'show_source', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen' );
		$calls  = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) ) {
				continue;
			}
			$this->assertNotContains( $tokens[ $i ][0], array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL ), 'no include, require or eval' );
			$is_name = T_STRING === $tokens[ $i ][0] || ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $tokens[ $i ][0] );
			if ( ! $is_name ) {
				continue;
			}
			$next = $i + 1;
			while ( $next < $count && is_array( $tokens[ $next ] ) && T_WHITESPACE === $tokens[ $next ][0] ) {
				++$next;
			}
			if ( $next < $count && '(' === $tokens[ $next ] ) {
				$name = ltrim( strtolower( $tokens[ $i ][1] ), '\\' );
				$this->assertNotContains( $name, $denied, $name . '() is not used' );
				if ( 'file_get_contents' === $name ) {
					$calls[] = self::argument_count( $tokens, $next );
				}
			}
		}
		$this->assertNotEmpty( $calls, 'the file is read with file_get_contents()' );
		$this->assertSame( array_fill( 0, count( $calls ), 5 ), $calls, 'every file_get_contents() call passes an offset and a length' );
	}

	/**
	 * Counts the arguments of the call whose opening parenthesis is at $open.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of "(".
	 * @return int
	 */
	private static function argument_count( array $tokens, $open ) {
		$depth = 0;
		$args  = 1;
		$count = count( $tokens );
		for ( $i = $open; $i < $count; $i++ ) {
			$token = is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
			if ( '(' === $token || '[' === $token ) {
				++$depth;
			} elseif ( ')' === $token || ']' === $token ) {
				--$depth;
				if ( 0 === $depth ) {
					return $args;
				}
			} elseif ( ',' === $token && 1 === $depth ) {
				++$args;
			}
		}
		return $args;
	}
}

/**
 * A stream wrapper that only records whether PHP ever opened or stat()ed a path through it.
 */
class Softglaze_Pdft_Probe_Stream {

	/**
	 * Set when any method runs.
	 *
	 * @var bool
	 */
	public static $touched = false;

	/**
	 * Stream context, set by PHP.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * Records the open and refuses it.
	 *
	 * @return bool
	 */
	public function stream_open() {
		self::$touched = true;
		return false;
	}

	/**
	 * Records the stat and reports nothing.
	 *
	 * @return false
	 */
	public function url_stat() {
		self::$touched = true;
		return false;
	}
}
