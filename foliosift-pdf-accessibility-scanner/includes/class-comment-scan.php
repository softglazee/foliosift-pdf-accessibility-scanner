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
 * Measures runs of consecutive PDF comments and counts objects, reading the file in bounded pieces.
 *
 * The parser skips each comment of a run with one more recursive call and its nesting limit does
 * not count comments, so a long run exhausts memory whatever the file size. Each object also
 * costs a PHP object at parse time, so a file of many small objects needs far more memory than
 * its size suggests. Callers pass a path already resolved inside uploads.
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
	 * An object header: a digit, PDF whitespace, then `obj` not followed by a word character.
	 * Bounded, so a match is shorter than CARRY.
	 */
	const OBJECT_HEADER = '/[0-9][\x00\x09\x0A\x0C\x0D\x20]{1,16}obj(?![A-Za-z0-9_])/';

	/**
	 * Bytes of the previous read kept in front of the next one, so a match cut by a read is found.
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
	 * `stacked` counts every comment of a run after its first (the calls that pile up on the
	 * parser's stack); `objects` is the larger of the object headers seen and the largest `/Size`;
	 * `stopped` is true when a run passed `$max_run` and the scan ended there.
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded read of a local file inside uploads; plain paths only.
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
	 * The largest whole number right after a `/Size` key. A `/Size` array is skipped, and a digit
	 * touching the key would belong to another name (`/Size7`).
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
