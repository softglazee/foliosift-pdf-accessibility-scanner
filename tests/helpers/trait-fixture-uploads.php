<?php
/**
 * Shared helpers for the analysis suites: fixtures copied into the test uploads folder as PDF
 * attachments, the manifest, and child PHP processes with a time limit.
 *
 * Never shipped. Loaded by tests/bootstrap.php.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Repository;

/**
 * Use in a WP_UnitTestCase; call remove_fixture_files() from tear_down().
 */
trait Softglaze_Pdft_Fixture_Uploads {

	/**
	 * Files and links this test wrote, removed in remove_fixture_files().
	 *
	 * @var string[]
	 */
	private $fixture_files = array();

	/**
	 * Repository root (/work in php-wasm).
	 *
	 * @return string
	 */
	protected static function workspace() {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Absolute path of a fixture, relative to dev/fixtures/pdf/.
	 *
	 * @param string $file File name, for example 'tagged-en.pdf' or 'large/large-60mb.pdf'.
	 * @return string
	 */
	protected static function fixture( $file ) {
		return self::workspace() . '/dev/fixtures/pdf/' . $file;
	}

	/**
	 * Manifest rows keyed by fixture ID.
	 *
	 * @return array<string, array<string, string>>
	 */
	protected static function manifest() {
		$rows   = array();
		$handle = fopen( self::workspace() . '/dev/fixtures/MANIFEST.csv', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test fixture file.
		$header = fgetcsv( $handle, 0, ',', '"', '' );
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- reading a CSV.
			$row               = array_combine( $header, $line );
			$rows[ $row['id'] ] = $row;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test fixture file.
		return $rows;
	}

	/**
	 * Copies a file into the uploads folder and creates its PDF attachment and document row,
	 * without the upload hook (so no analyse_new event is scheduled).
	 *
	 * @param string      $source   Absolute path of the file to copy.
	 * @param string|null $relative Path inside uploads; default softglaze-pdft-tests/<basename>.
	 * @return array{attachment: int, document: int, path: string, relative: string}
	 */
	protected function import_file( $source, $relative = null ) {
		$relative = null === $relative ? 'softglaze-pdft-tests/' . basename( $source ) : $relative;
		$uploads  = wp_upload_dir();
		$target   = $uploads['basedir'] . '/' . $relative;
		wp_mkdir_p( dirname( $target ) );
		if ( ! copy( $source, $target ) ) {
			throw new RuntimeException( 'Could not copy ' . $source );
		}
		touch( $target, filemtime( $source ) );
		$this->fixture_files[] = $target;

		return $this->attach( $relative ) + array( 'path' => $target );
	}

	/**
	 * Creates a PDF attachment for a stored relative path (the file may or may not exist) and
	 * records its document row.
	 *
	 * @param string $relative Value of _wp_attached_file.
	 * @return array{attachment: int, document: int, relative: string}
	 */
	protected function attach( $relative ) {
		remove_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
		$attachment = self::factory()->attachment->create_object(
			array(
				'file'           => $relative,
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Example fixture ' . basename( $relative ),
			)
		);
		add_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
		update_post_meta( $attachment, '_wp_attached_file', $relative );

		$document = ( new Media_Discovery() )->record_attachment( $attachment );
		if ( false === $document ) {
			throw new RuntimeException( 'No document row for ' . $relative );
		}

		return array(
			'attachment' => (int) $attachment,
			'document'   => (int) $document,
			'relative'   => $relative,
		);
	}

	/**
	 * Remembers a path to remove after the test.
	 *
	 * @param string $path File or link.
	 * @return void
	 */
	protected function remember_file( $path ) {
		$this->fixture_files[] = $path;
	}

	/**
	 * Creates a symbolic link and says whether it resolves to its target on this platform. The
	 * link is remembered for removal either way.
	 *
	 * php-wasm on a Windows host folder (tools/run-tests-wasm.sh) writes the
	 * target as a Windows path, so symlink() returns true but the link dangles; a test that needs
	 * a working link skips there and runs on Linux.
	 *
	 * @param string $target Existing file.
	 * @param string $link   Path of the link.
	 * @return bool
	 */
	protected function symbolic_link_works( $target, $link ) {
		$made = function_exists( 'symlink' ) && @symlink( $target, $link ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a platform without links answers false here.
		$this->remember_file( $link );
		clearstatcache();
		return $made && false !== realpath( $link ) && realpath( $link ) === realpath( $target );
	}

	/**
	 * Removes every file and link the test wrote.
	 *
	 * @return void
	 */
	protected function remove_fixture_files() {
		foreach ( array_reverse( $this->fixture_files ) as $file ) {
			if ( is_link( $file ) || is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup of a file the test created.
			}
		}
		$this->fixture_files = array();
	}

	/**
	 * One stored document row.
	 *
	 * @param int $document_id Document ID.
	 * @return array<string, string|null>
	 */
	protected static function row( $document_id ) {
		$row = ( new Repository() )->get( $document_id );
		if ( null === $row ) {
			throw new RuntimeException( 'No row ' . $document_id );
		}
		return $row;
	}

	/**
	 * Writes a column of a row directly, for the states a test sets up.
	 *
	 * @param int                  $document_id Document ID.
	 * @param array<string, mixed> $data        Column values.
	 * @return void
	 */
	protected static function set_columns( $document_id, array $data ) {
		global $wpdb;
		$wpdb->update( ( new Repository() )->table_name(), $data, array( 'id' => $document_id ) );
	}

	/**
	 * Runs a PHP child process and waits at most $timeout seconds; a child still running then is
	 * killed and reported as timed out.
	 *
	 * @param string[] $args    Arguments after the PHP binary.
	 * @param int      $timeout Seconds.
	 * @return array{code: int, stdout: string, stderr: string, seconds: float, timed_out: bool}
	 */
	protected static function run_php_child( array $args, $timeout = 60 ) {
		$command = escapeshellarg( PHP_BINARY );
		foreach ( $args as $arg ) {
			$command .= ' ' . escapeshellarg( $arg );
		}
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'proc_open failed' );
		}
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- child process pipe.
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$start     = microtime( true );
		$stdout    = '';
		$stderr    = '';
		$timed_out = false;
		$code      = -1;
		while ( true ) {
			$read   = array( $pipes[1], $pipes[2] );
			$write  = null;
			$except = null;
			stream_select( $read, $write, $except, 0, 200000 );
			$stdout .= (string) stream_get_contents( $pipes[1] );
			$stderr .= (string) stream_get_contents( $pipes[2] );
			$status  = proc_get_status( $process );
			if ( ! $status['running'] ) {
				$code = (int) $status['exitcode'];
				break;
			}
			if ( microtime( true ) - $start > $timeout ) {
				$timed_out = true;
				proc_terminate( $process, 9 );
				break;
			}
		}
		$stdout .= (string) stream_get_contents( $pipes[1] );
		$stderr .= (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- child process pipe.
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- child process pipe.
		proc_close( $process );

		return array(
			'code'      => $code,
			'stdout'    => $stdout,
			'stderr'    => $stderr,
			'seconds'   => microtime( true ) - $start,
			'timed_out' => $timed_out,
		);
	}

	/**
	 * A PDF 1.5 file of `$pages` pages whose dictionaries sit in compressed object streams and
	 * share one content stream, with a cross-reference stream (the layout of
	 * tools/fixtures/make-page-ladder.py `pages-objstm-<n>.pdf`): about 10 bytes of file per
	 * object, 2.7 KB of parser memory per object in php-wasm (measured).
	 *
	 * @param int $pages      Pages.
	 * @param int $per_stream Objects per object stream.
	 * @return string
	 */
	protected static function object_stream_pdf( $pages, $per_stream = 1000 ) {
		$first   = 5;
		$inside  = array(
			1 => '<</Type/Catalog/Pages 2 0 R>>',
			3 => '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
		);
		$kids    = array();
		for ( $i = 0; $i < $pages; $i++ ) {
			$kids[]                  = ( $first + $i ) . ' 0 R';
			$inside[ $first + $i ] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]/Resources<</Font<</F1 3 0 R>>>>/Contents 4 0 R>>';
		}
		$inside[2] = '<</Type/Pages/Count ' . $pages . '/Kids[' . implode( ' ', $kids ) . ']>>';
		ksort( $inside );
		$numbers = array_keys( $inside );

		$text    = 'BT /F1 12 Tf 72 720 Td (Example register page) Tj ET';
		$out     = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
		$entries = array( 0 => array( 0, 0, 65535 ) );
		$entries[4] = array( 1, strlen( $out ), 0 );
		$out       .= "4 0 obj\n<< /Length " . strlen( $text ) . " >>\nstream\n" . $text . "\nendstream\nendobj\n";
		$next       = $first + $pages;
		foreach ( array_chunk( $numbers, $per_stream ) as $chunk ) {
			$stream = $next++;
			$header = '';
			$body   = '';
			foreach ( $chunk as $index => $number ) {
				$header            .= $number . ' ' . strlen( $body ) . ' ';
				$body              .= $inside[ $number ] . ' ';
				$entries[ $number ] = array( 2, $stream, $index );
			}
			$data               = gzcompress( $header . $body, 9 );
			$entries[ $stream ] = array( 1, strlen( $out ), 0 );
			$out               .= $stream . " 0 obj\n<< /Type /ObjStm /N " . count( $chunk ) . ' /First ' . strlen( $header ) . ' /Filter /FlateDecode /Length ' . strlen( $data ) . " >>\nstream\n" . $data . "\nendstream\nendobj\n";
		}
		$xref_number             = $next;
		$size                    = $xref_number + 1;
		$entries[ $xref_number ] = array( 1, strlen( $out ), 0 );
		$rows                    = '';
		for ( $k = 0; $k < $size; $k++ ) {
			$entry = isset( $entries[ $k ] ) ? $entries[ $k ] : array( 0, 0, 0 );
			$rows .= chr( $entry[0] ) . pack( 'N', $entry[1] ) . pack( 'n', $entry[2] );
		}
		$data = gzcompress( $rows, 9 );
		$xref = strlen( $out );
		$out .= $xref_number . " 0 obj\n<< /Type /XRef /Size " . $size . ' /W [1 4 2] /Root 1 0 R /Filter /FlateDecode /Length ' . strlen( $data ) . " >>\nstream\n" . $data . "\nendstream\nendobj\n";
		return $out . "startxref\n" . $xref . "\n%%EOF\n";
	}

	/**
	 * Runs tools/measure.php on one file in a child process.
	 *
	 * @param string $file         Absolute path.
	 * @param string $memory_limit memory_limit of the child.
	 * @param string $mode         'default' or 'force'.
	 * @param int    $timeout      Seconds.
	 * @return array{code: int, stdout: string, stderr: string, seconds: float, timed_out: bool, result: array|null}
	 */
	protected static function measure_child( $file, $memory_limit = '128M', $mode = 'default', $timeout = 60 ) {
		$run = self::run_php_child(
			array( '-d', 'memory_limit=' . $memory_limit, '-d', 'display_errors=stderr', self::workspace() . '/tools/measure.php', '--one', '--mode=' . $mode, '--wp=' . untrailingslashit( ABSPATH ), $file ),
			$timeout
		);

		$result = null;
		$lines  = array_values( array_filter( explode( "\n", trim( $run['stdout'] ) ) ) );
		if ( ! empty( $lines ) ) {
			$decoded = json_decode( end( $lines ), true );
			$result  = is_array( $decoded ) ? $decoded : null;
		}
		$run['result'] = $result;
		return $run;
	}
}
