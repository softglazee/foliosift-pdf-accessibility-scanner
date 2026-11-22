<?php
/**
 * Comment scan: runs of consecutive PDF comments and the number of objects, found before the
 * parser sees the file.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads a local file in bounded pieces and measures its runs of consecutive comments.
 *
 * The bundled parser (smalot/pdfparser 2.13.1, RawDataParser::getRawObject()) skips a comment by
 * calling itself once more, so every comment of a run adds a call to PHP's stack, about 450 bytes
 * each on PHP 7.4 and 8.3 (measured in Phase 7a). A file made of a long run of comments, such as
 * fixture F30 with two million of them, exhausts any memory limit whatever its size, and its
 * nesting limit does not count comments. This scan follows the parser's own rule: a comment runs
 * from `%` to the next carriage return or line feed, and PDF whitespace between two comments keeps
 * the run going. Comments inside an object stream never reach that code, so the raw bytes are all
 * that matter.
 *
 * The same pass counts the file's objects. The parser builds a PHP object for every PDF object,
 * about 2 to 3 KB each (measured in Phase 7b), so a file of many small objects needs far more
 * memory than its size suggests: 40,000 pages kept in compressed object streams fit in 0.4 MB and
 * take 110 MB to parse. Objects inside an object stream are compressed and cannot be seen in the
 * raw bytes, but the cross-reference `/Size` (trailer or cross-reference stream) counts them, so
 * the count is the larger of the object headers seen and the largest `/Size`.
 *
 * Callers pass a path they already resolved inside the uploads folder; nothing here takes a path
 * from a request. The file is never included or run.
 */
final class Comment_Scan {

	/**
	 * Bytes read at a time.
	 */
	const CHUNK_BYTES = 1048576;

	/**
	 * PDF whitespace (ISO 32000-1, 7.2.2), the characters the parser skips between tokens.
	 */
	const WHITESPACE = "\x00\x09\x0A\x0C\x0D\x20";

	/**
	 * An object header: a digit (the generation number), PDF whitespace, then the keyword `obj`
	 * not followed by a letter, digit or underscore. Bounded, so a match is shorter than CARRY.
	 */
	const OBJECT_HEADER = '/[0-9][\x00\x09\x0A\x0C\x0D\x20]{1,16}obj(?![A-Za-z0-9_])/';

	/**
	 * Bytes of the previous read kept in front of the next one, so a header or a `/Size` cut by a
	 * read is still found (both patterns are shorter than this).
	 */
	const CARRY = 48;

	/**
	 * Bytes per read.
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Sets the read size.
	 *
	 * @param int $chunk_bytes Bytes per read; tests use small values to cut runs across reads.
	 */
	public function __construct( $chunk_bytes = self::CHUNK_BYTES ) {
		$this->chunk_bytes = max( 1, (int) $chunk_bytes );
	}

	/**
	 * Scans one file.
	 *
	 * `longest_run` is the longest run of consecutive comments; `stacked` counts every comment of
	 * a run after its first, the calls that pile up on the parser's stack while a run is read;
	 * `comments` counts all comments; `objects` is the larger of the object headers in the raw
	 * bytes and the largest cross-reference `/Size`; `stopped` is true when a run passed
	 * `$max_run` and the scan ended there (the counts then cover the file up to that point).
	 *
	 * @param string $path    Absolute path, already contained inside the uploads folder.
	 * @param int    $max_run Longest run allowed; the scan stops at the first comment past it.
	 * @return array{longest_run: int, stacked: int, comments: int, objects: int, stopped: bool}|null Null when the file cannot be read.
	 */
	public function scan( $path, $max_run ) {
		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) || 1 === preg_match( '/^[A-Za-z][A-Za-z0-9+.\-]+:/', $path ) ) {
			return null;
		}
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$size = filesize( $path );
		if ( false === $size ) {
			return null;
		}

		$max_run    = max( 1, (int) $max_run );
		$result     = array(
			'longest_run' => 0,
			'stacked'     => 0,
			'comments'    => 0,
			'objects'     => 0,
			'stopped'     => false,
		);
		$run        = 0;
		$in_comment = false;
		$headers    = 0;
		$size_entry = 0;
		$carry      = '';

		for ( $offset = 0; $offset < $size; $offset += $this->chunk_bytes ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded read (offset and length) of a local file inside uploads; plain paths only, so no URL can reach it.
			$chunk = file_get_contents( $path, false, null, $offset, $this->chunk_bytes );
			if ( false === $chunk ) {
				return null;
			}
			// A header that ends inside the carried bytes was counted with the previous read.
			$text              = $carry . $chunk;
			$headers          += (int) preg_match_all( self::OBJECT_HEADER, $text ) - (int) preg_match_all( self::OBJECT_HEADER, $carry );
			$size_entry        = max( $size_entry, self::largest_size( $text ) );
			$carry             = substr( $text, -self::CARRY );
			$text              = '';
			$result['objects'] = max( $headers, $size_entry );

			$length = strlen( $chunk );
			$pos    = 0;

			while ( $pos < $length ) {
				if ( $in_comment ) {
					$pos += strcspn( $chunk, "\r\n", $pos );
					if ( $pos >= $length ) {
						break;
					}
					// The line end itself is whitespace and is skipped below; the run goes on.
					$in_comment = false;
					continue;
				}

				$pos += strspn( $chunk, self::WHITESPACE, $pos );
				if ( $pos >= $length ) {
					break;
				}

				if ( '%' === $chunk[ $pos ] ) {
					++$run;
					++$result['comments'];
					if ( $run > 1 ) {
						++$result['stacked'];
					}
					if ( $run > $result['longest_run'] ) {
						$result['longest_run'] = $run;
					}
					if ( $run > $max_run ) {
						$result['stopped'] = true;
						return $result;
					}
					$in_comment = true;
					++$pos;
					continue;
				}

				// Any other byte ends the run; the next comment can only start at the next `%`.
				$run  = 0;
				$next = strpos( $chunk, '%', $pos );
				if ( false === $next ) {
					break;
				}
				$pos = $next;
			}
		}

		return $result;
	}

	/**
	 * The largest whole number right after a `/Size` key in a piece of the file. A `/Size` array
	 * (as in a sampled function) has no number right after the key and is skipped; a digit
	 * touching the key would be part of another name (`/Size7`).
	 *
	 * @param string $text Bytes.
	 * @return int
	 */
	private static function largest_size( $text ) {
		$largest = 0;
		$offset  = strpos( $text, '/Size' );
		while ( false !== $offset ) {
			if ( 1 === preg_match( '/\G[\x00\x09\x0A\x0C\x0D\x20]{1,16}([0-9]{1,12})(?![0-9])/', $text, $match, 0, $offset + 5 ) ) {
				$largest = max( $largest, (int) $match[1] );
			}
			$offset = strpos( $text, '/Size', $offset + 5 );
		}
		return $largest;
	}
}
