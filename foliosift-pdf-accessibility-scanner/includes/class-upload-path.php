<?php
/**
 * Turns a path stored for an attachment into a file the plugin may read.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place where a stored relative path becomes a file path (blueprint D9, section 7.4).
 *
 * A file is readable only when realpath() puts it inside the resolved uploads folder, its real
 * name ends in .pdf and it is a regular file. realpath() resolves symbolic links and `..`, so a
 * link or a stored path that leads out of uploads is refused before anything opens it. Paths
 * come only from attachment metadata, never from a request.
 */
final class Upload_Path {

	/**
	 * The resolved uploads folder of the current site, without a trailing slash, or '' when it
	 * cannot be resolved. Computed on every call: switch_to_blog() changes it.
	 *
	 * @return string
	 */
	public static function base() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		$base = realpath( $uploads['basedir'] );

		return false === $base ? '' : untrailingslashit( wp_normalize_path( $base ) );
	}

	/**
	 * Resolves a path relative to the uploads folder.
	 *
	 * `reason` is null when `path` may be read, otherwise `missing` (no file there),
	 * `outside_uploads` (the path leads out of uploads, has a scheme or the uploads folder is
	 * unavailable) or `not_pdf_extension` (the real file name does not end in .pdf).
	 *
	 * @param mixed $relative Value of _wp_attached_file.
	 * @return array{path: string|null, reason: string|null}
	 */
	public static function resolve( $relative ) {
		if ( ! is_string( $relative ) || '' === $relative || false !== strpos( $relative, "\0" ) ) {
			return self::result( null, 'missing' );
		}
		// phar://, php://, http:// and every other wrapper are refused before any filesystem call.
		if ( 1 === preg_match( '/^[A-Za-z][A-Za-z0-9+.\-]+:/', $relative ) ) {
			return self::result( null, 'outside_uploads' );
		}

		$base = self::base();
		if ( '' === $base ) {
			return self::result( null, 'outside_uploads' );
		}

		$real = realpath( path_join( $base, $relative ) );
		if ( false === $real ) {
			return self::result( null, 'missing' );
		}
		$real = wp_normalize_path( $real );
		if ( 0 !== strpos( $real, $base . '/' ) ) {
			return self::result( null, 'outside_uploads' );
		}
		if ( 'pdf' !== strtolower( pathinfo( $real, PATHINFO_EXTENSION ) ) ) {
			return self::result( null, 'not_pdf_extension' );
		}
		if ( ! is_file( $real ) ) {
			return self::result( null, 'missing' );
		}

		return self::result( $real, null );
	}

	/**
	 * Result shape of resolve().
	 *
	 * @param string|null $path   Readable path.
	 * @param string|null $reason Why there is none.
	 * @return array{path: string|null, reason: string|null}
	 */
	private static function result( $path, $reason ) {
		return array(
			'path'   => $path,
			'reason' => $reason,
		);
	}
}
