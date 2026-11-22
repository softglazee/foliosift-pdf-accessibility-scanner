<?php
/**
 * Measures the analyser path (Quick_Scan, the size cap, the memory headroom check, the parse
 * and the signals) on PDF files, one child PHP process per file and mode, so every peak is the
 * file's own and a file that kills its worker (F30) is reported instead of stopping the run.
 *
 * Dev tool, never shipped. It runs the plugin's real Pdf_Analyser and Signals classes with the
 * real WordPress 7.1.3 sanitizers (formatting.php, kses.php, utf8.php, plugin.php, load.php and,
 * for PHP 7.4, compat.php); the only stand-ins are the four option helpers below, because there
 * is no database here.
 *
 * Columns: parse_peak_mb is what the plugin stores (MB above the usage before the parse, rounded
 * up); peak_mb is the child's peak above its start, to one decimal; ratio is peak_mb per MB of
 * file, the number the memory factor has to cover.
 *
 * Usage, from the repository root, on PHP 8.3 or 7.4 (php-wasm: node dev/phpwasm/php.mjs):
 *   php -d memory_limit=128M tools/measure.php [--wp=/wpcore] [--modes=default,force] [--json] <file or folder>...
 *   php -d memory_limit=128M tools/measure.php --one --mode=default|force|parse [--wp=/wpcore] <file>
 * Modes: `default` uses the plugin defaults (20 MB cap, memory factor 8, the object and comment
 * terms, 32 MB overhead) against the child's memory_limit; `force` keeps the quick scan and the
 * comment-run guard but lifts the cap and the headroom check, to measure the parse itself;
 * `parse` calls Pdf_Analyser::parse() directly, skipping the quick scan, the limits and the
 * comment-run guard, so a file such as F30 still kills its worker (the crash-recovery tests use it
 * to prove the backstop). The child's memory_limit is the driver's own; with -1 (as under WP-CLI)
 * the analyser's ceiling applies.
 *
 * @package SoftGlaze\PdfTriage
 */

$softglaze_pdft_args = array_slice( $argv, 1 );
$softglaze_pdft_opts = array(
	'one'   => false,
	'mode'  => 'default',
	'modes' => 'default,force',
	'wp'    => is_dir( '/usr/src/wordpress/wp-includes' ) ? '/usr/src/wordpress' : '/wpcore',
	'json'  => false,
);
$softglaze_pdft_paths = array();
foreach ( $softglaze_pdft_args as $softglaze_pdft_arg ) {
	if ( '--one' === $softglaze_pdft_arg ) {
		$softglaze_pdft_opts['one'] = true;
	} elseif ( '--json' === $softglaze_pdft_arg ) {
		$softglaze_pdft_opts['json'] = true;
	} elseif ( preg_match( '/^--(mode|modes|wp)=(.*)$/', $softglaze_pdft_arg, $softglaze_pdft_m ) ) {
		$softglaze_pdft_opts[ $softglaze_pdft_m[1] ] = $softglaze_pdft_m[2];
	} else {
		$softglaze_pdft_paths[] = $softglaze_pdft_arg;
	}
}

if ( $softglaze_pdft_opts['one'] ) {
	softglaze_pdft_measure_one( $softglaze_pdft_opts, $softglaze_pdft_paths );
	exit( 0 );
}
exit( softglaze_pdft_measure_drive( $softglaze_pdft_opts, $softglaze_pdft_paths ) );

/**
 * Child: analyses one file and prints one JSON line.
 *
 * @param array    $opts  Options.
 * @param string[] $paths One file.
 * @return void
 */
function softglaze_pdft_measure_one( array $opts, array $paths ) {
	if ( 1 !== count( $paths ) || ! is_file( $paths[0] ) ) {
		fwrite( STDERR, "measure: --one needs exactly one file\n" );
		exit( 3 );
	}
	softglaze_pdft_measure_bootstrap( $opts['wp'] );

	$file  = $paths[0];
	$force = 'force' === $opts['mode'];
	// The plugin's defaults (20 MB cap, the factor, the object and comment terms); force lifts the cap and the headroom check but keeps the comment-run guard.
	$analyser = $force
		? new \SoftGlaze\PdfTriage\Pdf_Analyser( PHP_INT_MAX, 5, 0 )
		: new \SoftGlaze\PdfTriage\Pdf_Analyser( 20 * MB_IN_BYTES, 5, \SoftGlaze\PdfTriage\Pdf_Analyser::MEMORY_FACTOR );

	if ( function_exists( 'memory_reset_peak_usage' ) ) {
		memory_reset_peak_usage();
	}
	$start_usage = memory_get_usage();
	$start       = microtime( true );
	if ( 'parse' === $opts['mode'] ) {
		$result = softglaze_pdft_measure_parse_only( $analyser, $file );
	} elseif ( $force ) {
		$result = softglaze_pdft_measure_force( $analyser, $file );
	} else {
		$result = $analyser->analyse( $file );
	}
	$seconds = microtime( true ) - $start;
	$peak_mb = round( ( memory_get_peak_usage() - $start_usage ) / MB_IN_BYTES, 1 );
	$scan    = ( new \SoftGlaze\PdfTriage\Comment_Scan() )->scan( $file, \SoftGlaze\PdfTriage\Pdf_Analyser::MAX_COMMENT_RUN );

	echo json_encode(
		array(
			'file'                => $file,
			'size'                => filesize( $file ),
			'mode'                => $opts['mode'],
			'php'                 => PHP_VERSION,
			'memory_limit'        => ini_get( 'memory_limit' ),
			'status'              => $result['status'],
			'error'               => $result['error'],
			'pages'               => $result['columns']['page_count'],
			'text_layer'          => $result['columns']['text_layer'],
			'parse_ms'            => $result['columns']['parse_ms'],
			'parse_peak_mb'       => $result['columns']['parse_peak_mb'],
			'peak_above_start_mb' => $peak_mb,
			'seconds'             => round( $seconds, 3 ),
			'objects'             => null === $scan ? null : $scan['objects'],
		),
		JSON_UNESCAPED_SLASHES
	) . "\n";
}

/**
 * The parse alone, shaped like an analyse() result.
 *
 * @param \SoftGlaze\PdfTriage\Pdf_Analyser $analyser Analyser.
 * @param string                             $file     File.
 * @return array
 */
function softglaze_pdft_measure_parse_only( $analyser, $file ) {
	$parsed = $analyser->parse( $file );
	return array(
		'status'  => $parsed['status'],
		'error'   => $parsed['error'],
		'columns' => array_merge( \SoftGlaze\PdfTriage\Signals::empty_columns(), $parsed['columns'] ),
	);
}

/**
 * Force: the quick scan and the comment-run guard as analyse() runs them, then the parse with no
 * size cap and no headroom check, to measure the parse itself.
 *
 * @param \SoftGlaze\PdfTriage\Pdf_Analyser $analyser Analyser.
 * @param string                             $file     File.
 * @return array
 */
function softglaze_pdft_measure_force( $analyser, $file ) {
	$quick = ( new \SoftGlaze\PdfTriage\Quick_Scan() )->scan( $file );
	$none  = array(
		'status'  => '',
		'error'   => null,
		'columns' => \SoftGlaze\PdfTriage\Signals::empty_columns(),
	);
	if ( null !== $quick['status'] ) {
		return array_merge( $none, array( 'status' => $quick['status'] ) );
	}
	$scan = ( new \SoftGlaze\PdfTriage\Comment_Scan() )->scan( $file, \SoftGlaze\PdfTriage\Pdf_Analyser::MAX_COMMENT_RUN );
	if ( null === $scan || $scan['stopped'] ) {
		return array_merge(
			$none,
			array(
				'status' => 'corrupt',
				'error'  => null === $scan ? 'unreadable' : 'comment_run',
			)
		);
	}
	return softglaze_pdft_measure_parse_only( $analyser, $file );
}

/**
 * Driver: one child per file and mode; prints a table (or JSON lines).
 *
 * @param array    $opts  Options.
 * @param string[] $paths Files and folders.
 * @return int Exit code.
 */
function softglaze_pdft_measure_drive( array $opts, array $paths ) {
	$files = array();
	foreach ( $paths as $path ) {
		if ( is_dir( $path ) ) {
			$found = glob( rtrim( $path, '/' ) . '/*.pdf' );
			sort( $found );
			$files = array_merge( $files, $found );
		} elseif ( is_file( $path ) ) {
			$files[] = $path;
		}
	}
	if ( empty( $files ) ) {
		fwrite( STDERR, "measure: no files\n" );
		return 3;
	}

	$limit = (string) ini_get( 'memory_limit' );
	$modes = array_values( array_intersect( explode( ',', $opts['modes'] ), array( 'default', 'force' ) ) );
	fwrite( STDOUT, sprintf( "PHP %s, memory_limit %s, modes %s, %d files\n", PHP_VERSION, $limit, implode( ',', $modes ), count( $files ) ) );
	if ( ! $opts['json'] ) {
		fwrite( STDOUT, sprintf( "%-40s %11s %6s %-8s %-28s %9s %13s %8s %7s\n", 'file', 'bytes', 'pages', 'mode', 'outcome', 'parse_ms', 'parse_peak_mb', 'peak_mb', 'ratio' ) );
	}

	foreach ( $files as $file ) {
		foreach ( $modes as $mode ) {
			$command = escapeshellarg( PHP_BINARY ) . ' -d memory_limit=' . escapeshellarg( $limit ) . ' -d display_errors=stderr -d log_errors=0 ' . escapeshellarg( __FILE__ ) . ' --one --mode=' . $mode . ' --wp=' . escapeshellarg( $opts['wp'] ) . ' ' . escapeshellarg( $file );
			$started = microtime( true );
			// proc_open(), not exec(): in php-wasm exec() returns neither the output nor the exit code.
			list( $output, $code ) = softglaze_pdft_measure_run( $command );
			$elapsed               = microtime( true ) - $started;

			$row = null;
			foreach ( array_reverse( $output ) as $line ) {
				$decoded = json_decode( $line, true );
				if ( is_array( $decoded ) && isset( $decoded['status'] ) ) {
					$row = $decoded;
					break;
				}
			}
			if ( null === $row ) {
				$message = '';
				foreach ( $output as $line ) {
					if ( false !== stripos( $line, 'fatal' ) ) {
						$message = trim( preg_replace( '/ in \/.*$/', '', $line ) );
						break;
					}
				}
				$row = array(
					'file'    => $file,
					'size'    => filesize( $file ),
					'mode'    => $mode,
					'status'  => 'worker died (exit ' . $code . ')',
					'error'   => $message,
					'seconds' => round( $elapsed, 3 ),
				);
			}
			$row['memory_limit'] = $limit;
			$row['php']          = PHP_VERSION;

			if ( $opts['json'] ) {
				fwrite( STDOUT, json_encode( $row, JSON_UNESCAPED_SLASHES ) . "\n" );
				continue;
			}
			$outcome = $row['status'] . ( empty( $row['error'] ) ? '' : '/' . $row['error'] );
			$parsed  = isset( $row['parse_ms'] ) && null !== $row['parse_ms'];
			$ratio   = $parsed && $row['size'] > 0 ? round( $row['peak_above_start_mb'] * 1048576 / $row['size'], 2 ) : '';
			fwrite(
				STDOUT,
				sprintf(
					"%-40s %11s %6s %-8s %-28s %9s %13s %8s %7s\n",
					substr( basename( dirname( $file ) ) . '/' . basename( $file ), -40 ),
					number_format( (int) $row['size'] ),
					isset( $row['pages'] ) && null !== $row['pages'] ? $row['pages'] : '-',
					$mode,
					substr( $outcome, 0, 28 ),
					isset( $row['parse_ms'] ) && null !== $row['parse_ms'] ? $row['parse_ms'] : '-',
					isset( $row['parse_peak_mb'] ) && null !== $row['parse_peak_mb'] ? $row['parse_peak_mb'] : '-',
					$parsed ? $row['peak_above_start_mb'] : '-',
					$ratio
				)
			);
			if ( 0 !== strpos( $row['status'], 'worker died' ) || '' === $row['error'] ) {
				continue;
			}
			fwrite( STDOUT, '    ' . $row['error'] . "\n" );
		}
	}
	return 0;
}

/**
 * Runs a command and returns its output lines (stdout, then stderr) and its exit code.
 *
 * @param string $command Command line.
 * @return array{0: string[], 1: int}
 */
function softglaze_pdft_measure_run( $command ) {
	$pipes   = array();
	$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $process ) ) {
		return array( array(), 255 );
	}
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code   = proc_close( $process );
	$output = preg_split( '/\r?\n/', trim( (string) $stdout . "\n" . (string) $stderr ) );
	return array( false === $output ? array() : $output, (int) $code );
}

/**
 * Loads the WordPress files the analyser path needs, four option stand-ins, the plugin's own
 * autoloader and the prefixed parser.
 *
 * @param string $wp WordPress root.
 * @return void
 */
function softglaze_pdft_measure_bootstrap( $wp ) {
	$wp = rtrim( $wp, '/' );
	if ( ! is_file( $wp . '/wp-includes/formatting.php' ) ) {
		fwrite( STDERR, "measure: no WordPress at {$wp}\n" );
		exit( 3 );
	}
	define( 'ABSPATH', $wp . '/' );
	define( 'WPINC', 'wp-includes' );
	define( 'KB_IN_BYTES', 1024 );
	define( 'MB_IN_BYTES', 1024 * KB_IN_BYTES );
	define( 'GB_IN_BYTES', 1024 * MB_IN_BYTES );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS );
	define( 'DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS );
	// Core's default; the analyser's ceiling reads it while memory_limit is -1.
	define( 'WP_MAX_MEMORY_LIMIT', '256M' );

	/**
	 * Stand-in: the analyser path reads only blog_charset (through the sanitizers).
	 *
	 * @param string $name    Option.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_option( $name, $default = false ) {
		return 'blog_charset' === $name ? 'UTF-8' : $default;
	}

	/**
	 * Stand-in for functions.php.
	 *
	 * @param string|null $charset Charset.
	 * @return bool
	 */
	function is_utf8_charset( $charset = null ) {
		return null === $charset || in_array( strtolower( str_replace( '-', '', (string) $charset ) ), array( 'utf8' ), true );
	}

	/**
	 * Stand-in for functions.php.
	 *
	 * @param string $charset Charset.
	 * @return string
	 */
	function _canonical_charset( $charset ) {
		return is_utf8_charset( $charset ) ? 'UTF-8' : $charset;
	}

	/**
	 * Stand-in for functions.php (used by older cores' wp_check_invalid_utf8()).
	 *
	 * @param bool $reset Whether to reset.
	 * @return void
	 */
	function mbstring_binary_safe_encoding( $reset = false ) {
		unset( $reset );
	}

	foreach ( array( 'compat.php', 'plugin.php', 'load.php', 'compat-utf8.php', 'utf8.php', 'kses.php', 'formatting.php' ) as $core_file ) {
		if ( is_file( ABSPATH . WPINC . '/' . $core_file ) ) {
			require_once ABSPATH . WPINC . '/' . $core_file;
		}
	}

	$plugin = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner';
	define( 'SOFTGLAZE_PDFT_DIR', $plugin . '/' );
	define( 'SOFTGLAZE_PDFT_SIGNALS_VERSION', 1 );
	spl_autoload_register(
		static function ( $class_name ) use ( $plugin ) {
			$prefix = 'SoftGlaze\\PdfTriage\\';
			if ( 0 !== strpos( $class_name, $prefix ) || 0 === strpos( $class_name, $prefix . 'Vendor\\' ) ) {
				return;
			}
			$file = $plugin . '/includes/class-' . strtolower( str_replace( '_', '-', substr( $class_name, strlen( $prefix ) ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);
	require_once $plugin . '/vendor-prefixed/autoload.php';
}
