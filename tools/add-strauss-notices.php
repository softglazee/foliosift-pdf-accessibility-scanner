<?php
/**
 * Adds Strauss's "Modified by ... using Strauss" notice to every package file that prefixing changed.
 *
 * Why this exists: Strauss 0.31.1 runs its "Adding licenses..." step with an empty list of modified
 * files. Since the 0.30.0 Prefixer rewrite, Prefixer::replaceInFile() marks a changed dependency
 * file with setDidUpdate() but no longer adds it to the $changedFiles list that
 * Licenser::addInformationToUpdatedFiles() reads, so no file gets the notice (checked in the
 * 0.31.1 phar source on 2026-10-25). LGPL-3.0 section 4 refers to GPL-3.0 section 5(a): modified
 * files must carry prominent notices stating that they were changed, with a date.
 *
 * This step does what the Licenser was meant to do, with the Licenser's own code: it loads
 * BrianHenryIE\Strauss\Pipeline\Licenser from the pinned phar and calls its public
 * addChangeDeclarationToPhpString() on each package file whose content differs from the original
 * in vendor/. The author, date and flags come from composer.json exactly as Strauss reads them.
 * Running it twice changes nothing (the Licenser skips a file that already names Strauss).
 *
 * Dev tool, never shipped. Needs the PHP the Strauss phar runs on (the composer:2 image).
 *
 * Usage: php tools/add-strauss-notices.php <plugin-folder> [path/to/strauss.phar]
 * Exit code: 0 on success, 1 on any file that could not be matched or noted, 2 on bad usage.
 */

$plugin_dir = isset( $argv[1] ) ? realpath( $argv[1] ) : false;
$phar       = isset( $argv[2] ) ? realpath( $argv[2] ) : realpath( __DIR__ . '/bin/strauss.phar' );

if ( false === $plugin_dir || ! is_dir( $plugin_dir . '/vendor-prefixed' ) || ! is_dir( $plugin_dir . '/vendor' ) || false === $phar ) {
	fwrite( STDERR, "Usage: php tools/add-strauss-notices.php <plugin-folder with vendor/ and vendor-prefixed/> [strauss.phar]\n" );
	exit( 2 );
}

require 'phar://' . $phar . '/vendor/autoload.php';

$composer = json_decode( (string) file_get_contents( $plugin_dir . '/composer.json' ), true );
$strauss  = isset( $composer['extra']['strauss'] ) ? $composer['extra']['strauss'] : array();
$author   = isset( $composer['authors'][0]['name'] ) ? $composer['authors'][0]['name'] : explode( '/', $composer['name'], 2 )[0];
$target   = $plugin_dir . '/' . trim( isset( $strauss['target_directory'] ) ? $strauss['target_directory'] : 'vendor-prefixed', '/' );
$segment  = str_replace( '\\', '/', trim( $strauss['namespace_prefix'], '\\' ) ) . '/';

$licenser_class = 'BrianHenryIE\\Strauss\\Pipeline\\Licenser';
$reflection     = new ReflectionClass( $licenser_class );
$licenser       = $reflection->newInstanceWithoutConstructor();
$settings       = array(
	'author'              => $author,
	'includeModifiedDate' => isset( $strauss['include_modified_date'] ) ? (bool) $strauss['include_modified_date'] : true,
	'includeAuthor'       => isset( $strauss['include_author'] ) ? (bool) $strauss['include_author'] : true,
);
foreach ( $settings as $property => $value ) {
	$prop = $reflection->getProperty( $property );
	if ( PHP_VERSION_ID < 80100 ) {
		$prop->setAccessible( true );
	}
	$prop->setValue( $licenser, $value );
}

// The same date format Licenser::addInformationToUpdatedFiles() uses, e.g. "25-October-2026".
$date = gmdate( 'd-F-Y', time() );

$installed = json_decode( (string) file_get_contents( $plugin_dir . '/vendor/composer/installed.json' ), true );
$packages  = isset( $installed['packages'] ) ? $installed['packages'] : $installed;
$errors    = 0;

foreach ( $packages as $package ) {
	$name    = $package['name'];
	$license = isset( $package['license'] ) ? implode( ',', (array) $package['license'] ) : 'proprietary?';
	$pkg_dir = $target . '/' . $name;
	if ( ! is_dir( $pkg_dir ) ) {
		echo "{$name}: not in the target directory, skipped\n";
		continue;
	}

	$counts = array(
		'php'       => 0,
		'unchanged' => 0,
		'added'     => 0,
		'present'   => 0,
	);
	$it     = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $pkg_dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		if ( ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
			continue;
		}
		++$counts['php'];
		$rel      = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $pkg_dir ) + 1 ) );
		$orig_rel = preg_replace( '#(^|/)' . preg_quote( $segment, '#' ) . '#', '$1', $rel, 1 );
		$orig     = $plugin_dir . '/vendor/' . $name . '/' . $orig_rel;
		if ( ! is_file( $orig ) ) {
			echo "ERROR {$name}/{$rel}: no original at vendor/{$name}/{$orig_rel}\n";
			++$errors;
			continue;
		}

		$now = (string) file_get_contents( $file->getPathname() );
		if ( $now === (string) file_get_contents( $orig ) ) {
			++$counts['unchanged'];
			continue;
		}
		if ( false !== stripos( $now, 'using {@see https://github.com/BrianHenryIE/strauss}' ) ) {
			++$counts['present'];
			continue;
		}

		$updated = $licenser->addChangeDeclarationToPhpString( $now, $date, $name, $license );
		if ( $updated === $now || false === stripos( $updated, 'github.com/BrianHenryIE/strauss' ) ) {
			echo "ERROR {$name}/{$rel}: the Licenser did not add a notice\n";
			++$errors;
			continue;
		}
		file_put_contents( $file->getPathname(), $updated );
		++$counts['added'];
	}

	printf(
		"%s (%s): %d PHP files, %d unchanged, %d notices added, %d already noted\n",
		$name,
		$license,
		$counts['php'],
		$counts['unchanged'],
		$counts['added'],
		$counts['present']
	);
}

exit( $errors > 0 ? 1 : 0 );
