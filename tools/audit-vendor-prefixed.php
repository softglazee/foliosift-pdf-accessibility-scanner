<?php
/**
 * Audits the Strauss output in a plugin folder's vendor-prefixed/ directory.
 *
 * Checks:
 *   1. required files and licence texts are present; composer/platform_check.php is absent;
 *   2. every namespace declaration starts with the vendor prefix, composer/ included;
 *   3. no text references an unprefixed Composer\Autoload\ClassLoader or Composer\InstalledVersions;
 *   4. the global classes, functions and constants defined under vendor-prefixed/ are only the
 *      allowed ones (prefixed classes, ComposerAutoloaderInit plus 32 hex digits, and the
 *      polyfill's mb_* functions and MB_* constants behind function_exists() / defined());
 *   5. no path inside the plugin folder is named after Strauss or its author;
 *   6. every package file that differs from its vendor/ original carries the Strauss notice
 *      (skipped when vendor/ has already been removed).
 *
 * Dev tool, never shipped. Runs on PHP 7.4 and later.
 *
 * Usage: php tools/audit-vendor-prefixed.php <plugin-folder>
 * Exit code: 0 when every check passes, 1 when any fails, 2 on bad usage.
 */

const AUDIT_NS_PREFIX    = 'SoftGlaze\\PdfTriage\\Vendor\\';
const AUDIT_CLASS_PREFIX = 'SoftGlaze_PdfTriage_Vendor_';
const AUDIT_NOTICE       = 'using {@see https://github.com/BrianHenryIE/strauss}';

$plugin_dir = isset( $argv[1] ) ? realpath( $argv[1] ) : false;
if ( false === $plugin_dir || ! is_dir( $plugin_dir . '/vendor-prefixed' ) ) {
	fwrite( STDERR, "Usage: php tools/audit-vendor-prefixed.php <plugin-folder containing vendor-prefixed/>\n" );
	exit( 2 );
}

$target   = $plugin_dir . '/vendor-prefixed';
$failures = array();

/**
 * Lists every file below a directory, relative to it, sorted.
 *
 * @param string $dir Directory.
 * @return string[]
 */
function audit_list_files( $dir ) {
	$out = array();
	$it  = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
	);
	foreach ( $it as $file ) {
		if ( $file->isFile() ) {
			$out[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
		}
	}
	sort( $out );
	return $out;
}

/**
 * Token id or -1 when the running PHP has no such token.
 *
 * @param string $name Token constant name.
 * @return int
 */
function audit_tok( $name ) {
	return defined( $name ) ? constant( $name ) : -1;
}

/**
 * Index of the next token that is not whitespace or a comment.
 *
 * @param array $tokens Tokens.
 * @param int   $i      Start after this index.
 * @return int|null
 */
function audit_next( array $tokens, $i ) {
	$n = count( $tokens );
	for ( $j = $i + 1; $j < $n; $j++ ) {
		if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return $j;
	}
	return null;
}

/**
 * Index of the previous token that is not whitespace or a comment.
 *
 * @param array $tokens Tokens.
 * @param int   $i      Start before this index.
 * @return int|null
 */
function audit_prev( array $tokens, $i ) {
	for ( $j = $i - 1; $j >= 0; $j-- ) {
		if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return $j;
	}
	return null;
}

/**
 * Finds namespace declarations and symbol definitions in one PHP file.
 *
 * @param string $code PHP source.
 * @return array{namespaces: array, symbols: array}
 */
function audit_scan_php( $code ) {
	$tokens     = token_get_all( $code );
	$name_parts = array( T_STRING, T_NS_SEPARATOR, audit_tok( 'T_NAME_QUALIFIED' ), audit_tok( 'T_NAME_FULLY_QUALIFIED' ) );
	$class_like = array( T_CLASS, T_INTERFACE, T_TRAIT, audit_tok( 'T_ENUM' ) );

	$namespaces   = array();
	$symbols      = array();
	$ns           = '';
	$ns_depth     = null;
	$depth        = 0;
	$class_stack  = array();
	$pending_body = false;
	$n            = count( $tokens );

	for ( $i = 0; $i < $n; $i++ ) {
		$t    = $tokens[ $i ];
		$id   = is_array( $t ) ? $t[0] : null;
		$text = is_array( $t ) ? $t[1] : $t;
		$line = is_array( $t ) ? $t[2] : 0;

		if ( '{' === $text || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
			++$depth;
			if ( $pending_body && '{' === $text ) {
				$class_stack[] = $depth;
				$pending_body  = false;
			}
			continue;
		}
		if ( '}' === $text ) {
			if ( ! empty( $class_stack ) && end( $class_stack ) === $depth ) {
				array_pop( $class_stack );
			}
			--$depth;
			if ( null !== $ns_depth && $depth < $ns_depth ) {
				$ns       = '';
				$ns_depth = null;
			}
			continue;
		}

		if ( T_NAMESPACE === $id ) {
			$j = audit_next( $tokens, $i );
			if ( null === $j ) {
				continue;
			}
			$next = $tokens[ $j ];
			if ( is_array( $next ) && T_NS_SEPARATOR === $next[0] ) {
				continue;
			}
			$name = '';
			while ( null !== $j && is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], $name_parts, true ) ) {
				$name .= $tokens[ $j ][1];
				$j     = audit_next( $tokens, $j );
			}
			$ns           = ltrim( $name, '\\' );
			$namespaces[] = array(
				'name' => '' === $ns ? '(global block)' : $ns,
				'line' => $line,
			);
			if ( null !== $j && '{' === ( is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ] ) ) {
				$ns_depth = $depth + 1;
			}
			continue;
		}

		$in_class = ! empty( $class_stack ) && $depth >= end( $class_stack );

		if ( in_array( $id, $class_like, true ) ) {
			$p = audit_prev( $tokens, $i );
			if ( null !== $p && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], array( T_DOUBLE_COLON, T_NEW ), true ) ) {
				continue;
			}
			$j = audit_next( $tokens, $i );
			if ( null !== $j && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
				$symbols[]    = array( 'kind' => 'class', 'ns' => $ns, 'name' => $tokens[ $j ][1], 'line' => $line );
				$pending_body = true;
			}
			continue;
		}

		if ( T_FUNCTION === $id && ! $in_class ) {
			$p = audit_prev( $tokens, $i );
			if ( null !== $p && is_array( $tokens[ $p ] ) && T_USE === $tokens[ $p ][0] ) {
				continue;
			}
			$j = audit_next( $tokens, $i );
			if ( null !== $j && '&' === ( is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ] ) ) {
				$j = audit_next( $tokens, $j );
			}
			if ( null !== $j && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
				$symbols[] = array( 'kind' => 'function', 'ns' => $ns, 'name' => $tokens[ $j ][1], 'line' => $line );
			}
			continue;
		}

		if ( T_CONST === $id && ! $in_class ) {
			$p = audit_prev( $tokens, $i );
			if ( null !== $p && is_array( $tokens[ $p ] ) && T_USE === $tokens[ $p ][0] ) {
				continue;
			}
			$j = audit_next( $tokens, $i );
			if ( null !== $j && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
				$symbols[] = array( 'kind' => 'constant', 'ns' => $ns, 'name' => $tokens[ $j ][1], 'line' => $line );
			}
			continue;
		}

		if ( is_array( $t ) && in_array( strtolower( ltrim( $text, '\\' ) ), array( 'define', 'class_alias' ), true )
			&& in_array( $id, array( T_STRING, audit_tok( 'T_NAME_FULLY_QUALIFIED' ) ), true ) ) {
			$p = audit_prev( $tokens, $i );
			if ( null !== $p && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) ) {
				continue;
			}
			$j = audit_next( $tokens, $i );
			if ( null === $j || '(' !== ( is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ] ) ) {
				continue;
			}
			$k     = audit_next( $tokens, $j );
			$first = ( null !== $k && is_array( $tokens[ $k ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $k ][0] )
				? stripslashes( substr( $tokens[ $k ][1], 1, -1 ) )
				: '(not a literal)';
			$kind      = 'define' === strtolower( ltrim( $text, '\\' ) ) ? 'define' : 'class_alias';
			$symbols[] = array( 'kind' => $kind, 'ns' => '', 'name' => $first, 'line' => $line );
		}
	}

	return array(
		'namespaces' => $namespaces,
		'symbols'    => $symbols,
	);
}

$all_files = audit_list_files( $target );
$php_files = array_values( array_filter( $all_files, function ( $f ) { return '.php' === substr( $f, -4 ); } ) );

echo "== vendor-prefixed: {$target}\n";
echo count( $all_files ) . ' files, ' . count( $php_files ) . " PHP files\n\n";

// 1. Required files.
echo "== 1. Required files\n";
$required = array(
	'autoload.php',
	'composer/autoload_real.php',
	'composer/autoload_static.php',
	'composer/ClassLoader.php',
	'composer/InstalledVersions.php',
	'composer/LICENSE',
	'smalot/pdfparser/LICENSE.txt',
	'symfony/polyfill-mbstring/LICENSE',
);
foreach ( $required as $rel ) {
	$ok = is_file( $target . '/' . $rel );
	echo ( $ok ? 'ok      ' : 'MISSING ' ) . $rel . "\n";
	if ( ! $ok ) {
		$failures[] = "missing {$rel}";
	}
}
$platform_check = is_file( $target . '/composer/platform_check.php' );
echo ( $platform_check ? 'PRESENT ' : 'absent  ' ) . "composer/platform_check.php\n\n";
if ( $platform_check ) {
	$failures[] = 'composer/platform_check.php exists';
}

// 2 and 4. Namespaces and symbols.
$ns_seen = array();
$globals = array();
$bad_ns  = array();
foreach ( $php_files as $rel ) {
	$code = file_get_contents( $target . '/' . $rel );
	$scan = audit_scan_php( $code );
	foreach ( $scan['namespaces'] as $decl ) {
		$ns_seen[ $decl['name'] ] = isset( $ns_seen[ $decl['name'] ] ) ? $ns_seen[ $decl['name'] ] + 1 : 1;
		$prefixed                 = 0 === strpos( $decl['name'] . '\\', AUDIT_NS_PREFIX );
		if ( ! $prefixed ) {
			$bad_ns[] = "{$rel}:{$decl['line']} namespace {$decl['name']}";
		}
	}
	foreach ( $scan['symbols'] as $sym ) {
		$is_global = ( '' === $sym['ns'] && in_array( $sym['kind'], array( 'class', 'function', 'constant' ), true ) )
			|| ( 'define' === $sym['kind'] && false === strpos( $sym['name'], '\\' ) )
			|| 'class_alias' === $sym['kind'];
		if ( $is_global ) {
			$sym['file'] = $rel;
			$sym['code'] = $code;
			$globals[]   = $sym;
		}
	}
}

echo "== 2. Namespace declarations (" . array_sum( $ns_seen ) . ' in ' . count( $ns_seen ) . " namespaces)\n";
ksort( $ns_seen );
foreach ( $ns_seen as $name => $count ) {
	echo str_pad( (string) $count, 4, ' ', STR_PAD_LEFT ) . '  ' . $name . "\n";
}
if ( empty( $bad_ns ) ) {
	echo 'Every namespace declaration starts with ' . AUDIT_NS_PREFIX . "\n\n";
} else {
	foreach ( $bad_ns as $b ) {
		echo "UNPREFIXED {$b}\n";
		$failures[] = "unprefixed {$b}";
	}
	echo "\n";
}

// 3. Unprefixed Composer runtime references in any text file.
echo "== 3. References to Composer\\Autoload\\ClassLoader and Composer\\InstalledVersions\n";
$prefixed_refs   = 0;
$unprefixed_refs = array();
foreach ( $all_files as $rel ) {
	if ( ! preg_match( '/\.(php|json)$/', $rel ) ) {
		continue;
	}
	$text = file_get_contents( $target . '/' . $rel );
	if ( preg_match_all( '/Composer(?:\\\\{1,2})(?:Autoload(?:\\\\{1,2})ClassLoader|InstalledVersions)/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $m[0] as $hit ) {
			$before = substr( $text, max( 0, $hit[1] - 40 ), min( 40, $hit[1] ) );
			if ( preg_match( '/SoftGlaze(?:\\\\{1,2})PdfTriage(?:\\\\{1,2})Vendor(?:\\\\{1,2})$/', $before ) ) {
				++$prefixed_refs;
			} else {
				$line              = substr_count( substr( $text, 0, $hit[1] ), "\n" ) + 1;
				$unprefixed_refs[] = "{$rel}:{$line} {$hit[0]}";
			}
		}
	}
}
echo "{$prefixed_refs} prefixed references, " . count( $unprefixed_refs ) . " unprefixed\n";
foreach ( $unprefixed_refs as $u ) {
	echo "UNPREFIXED {$u}\n";
	$failures[] = "unprefixed reference {$u}";
}
echo "\n";

// 4. Global symbols.
echo '== 4. Global symbols defined under vendor-prefixed/ (' . count( $globals ) . ")\n";
$allowed_count = 0;
foreach ( $globals as $g ) {
	$name    = $g['name'];
	$allowed = false;
	$guard   = '';
	if ( 'class' === $g['kind'] ) {
		$allowed = 0 === strpos( $name, AUDIT_CLASS_PREFIX ) || 1 === preg_match( '/^ComposerAutoloaderInit[0-9a-f]{32}$/', $name );
	} elseif ( 'function' === $g['kind'] ) {
		$guarded = false !== strpos( $g['code'], "function_exists('{$name}')" ) || false !== strpos( $g['code'], "function_exists( '{$name}' )" );
		$guard   = $guarded ? 'guarded by function_exists()' : 'NOT GUARDED';
		$allowed = 0 === strpos( $name, 'mb_' ) && $guarded;
	} elseif ( 'constant' === $g['kind'] || 'define' === $g['kind'] ) {
		$guarded = false !== strpos( $g['code'], "defined('{$name}')" ) || false !== strpos( $g['code'], "defined( '{$name}' )" );
		$guard   = $guarded ? 'guarded by defined()' : 'NOT GUARDED';
		$allowed = 0 === strpos( $name, 'MB_' ) && $guarded;
	}
	if ( $allowed ) {
		++$allowed_count;
	} else {
		$failures[] = "global {$g['kind']} {$name} in {$g['file']}:{$g['line']}";
	}
	printf( "%-9s %-11s %-48s %s:%d %s\n", $allowed ? 'allowed' : 'NOT ALLOWED', $g['kind'], $name, $g['file'], $g['line'], $guard );
}
echo "{$allowed_count} of " . count( $globals ) . " global symbols are on the allowed list\n\n";

// 5. Strauss names inside the plugin folder.
echo "== 5. Paths named strauss or brianhenryie inside the plugin folder (.git skipped)\n";
$named = array();
$it    = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $plugin_dir, FilesystemIterator::SKIP_DOTS ),
		function ( $current ) {
			return '.git' !== $current->getFilename();
		}
	),
	RecursiveIteratorIterator::SELF_FIRST
);
foreach ( $it as $item ) {
	$rel = str_replace( '\\', '/', substr( $item->getPathname(), strlen( $plugin_dir ) + 1 ) );
	if ( preg_match( '/strauss|brianhenryie/i', $rel ) ) {
		$named[] = $rel;
	}
}
echo count( $named ) . " found\n";
foreach ( $named as $p ) {
	echo "FOUND {$p}\n";
	$failures[] = "Strauss-named path {$p}";
}
echo "\n";

// 6. Modification notices.
echo "== 6. Strauss modification notice in package files changed by prefixing\n";
$vendor = $plugin_dir . '/vendor';
if ( ! is_dir( $vendor ) ) {
	echo "skipped: vendor/ is not present, so there are no originals to compare with\n\n";
} else {
	$segment = str_replace( '\\', '/', rtrim( AUDIT_NS_PREFIX, '\\' ) ) . '/';
	foreach ( array( 'smalot/pdfparser', 'symfony/polyfill-mbstring' ) as $package ) {
		$pkg_dir  = $target . '/' . $package;
		$total    = 0;
		$modified = 0;
		$noticed  = 0;
		foreach ( audit_list_files( $pkg_dir ) as $rel ) {
			if ( '.php' !== substr( $rel, -4 ) ) {
				continue;
			}
			++$total;
			$orig_rel = preg_replace( '#(^|/)' . preg_quote( $segment, '#' ) . '#', '$1', $rel, 1 );
			$orig     = $vendor . '/' . $package . '/' . $orig_rel;
			if ( ! is_file( $orig ) ) {
				$failures[] = "no original for {$package}/{$rel}";
				echo "NO ORIGINAL {$package}/{$rel}\n";
				continue;
			}
			$now = file_get_contents( $pkg_dir . '/' . $rel );
			$was = file_get_contents( $orig );
			if ( $now === $was ) {
				continue;
			}
			++$modified;
			if ( false !== strpos( $now, AUDIT_NOTICE ) ) {
				++$noticed;
			} else {
				$failures[] = "no Strauss notice in {$package}/{$rel}";
				echo "NO NOTICE {$package}/{$rel}\n";
			}
		}
		echo "{$package}: {$total} PHP files, {$modified} changed by prefixing, {$noticed} with the notice\n";
	}
	echo "\n";
}

if ( empty( $failures ) ) {
	echo "AUDIT PASSED\n";
	exit( 0 );
}
echo 'AUDIT FAILED (' . count( $failures ) . ")\n";
foreach ( $failures as $f ) {
	echo " - {$f}\n";
}
exit( 1 );
