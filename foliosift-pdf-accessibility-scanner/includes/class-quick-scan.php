<?php
/**
 * Quick scan: the facts a PDF's first and last bytes give away, without the parser.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the first 1,024 and the last 65,536 bytes of a local file (blueprint section 5.1) and
 * hashes it with hash_file(), which streams, unless it is over the hash limit. The file is never
 * loaded whole, included or run, so the scan costs the same small amount of memory for a 1 KB
 * file and a 1 GB one.
 *
 * Callers pass a path they already resolved with realpath() inside the uploads folder; nothing
 * here takes a path from a request.
 */
final class Quick_Scan {

	/**
	 * Bytes read from the start: the header must begin there, and ISO 32000-1 Annex F puts the
	 * linearization dictionary there too.
	 */
	const HEAD_BYTES = 1024;

	/**
	 * Bytes read from the end: the trailer, startxref and %%EOF of every revision that matters.
	 */
	const TAIL_BYTES = 65536;

	/**
	 * Scans one file.
	 *
	 * `status` is null when the bytes look like a PDF and the full parse may run, `not_pdf` when
	 * no `%PDF-` is in the first 1,024 bytes (an empty file included), `missing` when no regular
	 * file is at the path, and `unreadable` when the path cannot or may not be read. `unreadable`
	 * is not a stored scan status: Pdf_Analyser stores it as `corrupt` with the code `unreadable`.
	 *
	 * A file larger than `$hash_limit` is not hashed (`file_sha1` is null): Pdf_Analyser passes its
	 * size cap, because such a file is never parsed, and reading a very large file in full can
	 * outlast the worker before the row is claimed, where no stop would be recorded.
	 *
	 * @param string $path       Absolute path, already contained inside the uploads folder.
	 * @param int    $hash_limit Largest file hashed, in bytes; 0 hashes every file.
	 * @return array{status: string|null, file_size: int|null, file_sha1: string|null, pdf_version: string|null, has_eof: bool, eof_count: int, is_encrypted: bool, is_linearized: bool}
	 */
	public function scan( $path, $hash_limit = 0 ) {
		$facts = array(
			'status'        => null,
			'file_size'     => null,
			'file_sha1'     => null,
			'pdf_version'   => null,
			'has_eof'       => false,
			'eof_count'     => 0,
			'is_encrypted'  => false,
			'is_linearized' => false,
		);

		if ( ! self::is_plain_path( $path ) ) {
			$facts['status'] = 'unreadable';
			return $facts;
		}

		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			$facts['status'] = 'missing';
			return $facts;
		}
		if ( ! is_readable( $path ) ) {
			$facts['status'] = 'unreadable';
			return $facts;
		}

		$size = filesize( $path );
		if ( false === $size ) {
			$facts['status'] = 'unreadable';
			return $facts;
		}
		$hash_limit = max( 0, (int) $hash_limit );
		$sha1       = 0 === $hash_limit || $size <= $hash_limit ? hash_file( 'sha1', $path ) : null;
		$head       = $this->read( $path, 0, self::HEAD_BYTES );
		$tail       = $this->read( $path, max( 0, $size - self::TAIL_BYTES ), self::TAIL_BYTES );
		if ( false === $sha1 || null === $head || null === $tail ) {
			$facts['status'] = 'unreadable';
			return $facts;
		}

		$facts['file_size'] = $size;
		$facts['file_sha1'] = $sha1;

		$header = strpos( $head, '%PDF-' );
		if ( false === $header ) {
			$facts['status'] = 'not_pdf';
			return $facts;
		}
		if ( preg_match( '/\G%PDF-([0-9]\.[0-9])/', $head, $match, 0, $header ) ) {
			$facts['pdf_version'] = $match[1];
		}

		$facts['eof_count'] = substr_count( $tail, '%%EOF' );
		$facts['has_eof']   = $facts['eof_count'] > 0;

		// A reference or a dictionary must follow, so the word in ordinary text does not count. The head
		// is searched too because a linearized file keeps its full trailer near the start.
		$encrypt               = '/\/Encrypt(?:\s+[0-9]+\s+[0-9]+\s+R|\s*<<)/';
		$facts['is_encrypted'] = 1 === preg_match( $encrypt, $tail ) || 1 === preg_match( $encrypt, $head );

		// A digit can only follow the name after whitespace; without it the digit would be part of the name.
		$facts['is_linearized'] = 1 === preg_match( '/\/Linearized\s+[0-9]/', $head );

		return $facts;
	}

	/**
	 * Whether a path may be handed to the filesystem functions at all.
	 *
	 * Anything with a scheme (`phar://`, `http://`, `php://`, `data:`, `file://`, ...) is refused
	 * before is_file() sees it: is_file() on a phar:// path unserializes the archive's metadata on
	 * PHP 7.4, and a URL would be an outbound request. A one-letter prefix is a Windows drive.
	 *
	 * @param mixed $path Candidate path.
	 * @return bool
	 */
	private static function is_plain_path( $path ) {
		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		return 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9+.\-]+:/', $path );
	}

	/**
	 * One bounded read.
	 *
	 * @param string $path   Plain path to a readable regular file.
	 * @param int    $offset Where to start.
	 * @param int    $length Most bytes to return.
	 * @return string|null Null when the read failed.
	 */
	private function read( $path, $offset, $length ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded read (offset and length) of a local file inside uploads; plain paths only, so no URL can reach it.
		$bytes = file_get_contents( $path, false, null, $offset, $length );

		return false === $bytes ? null : $bytes;
	}
}
