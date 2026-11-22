<?php
/**
 * The parser's stream filters, bounded per file, with a linear LZW decoder.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\RawData\FilterHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The parser's FilterHelper for one parse, with two changes.
 *
 * Every decoded byte counts against one budget for the whole file: the parser's decode limit is
 * per stream, so many streams under it could still add up to any amount of memory. Once the
 * budget is spent, every later decode fails, which the parser treats as a stream it cannot decode.
 *
 * LZWDecode runs in time linear in its input. The parser's own decoder copies the rest of the
 * input for every code, so its time grows with the square of the stream; it also builds a wrong
 * table entry after a code that names the entry being defined, and when a stream does not start
 * with a clear-table code.
 */
final class Bounded_Filter_Helper extends FilterHelper {

	/**
	 * Message of the exception thrown once the budget is spent.
	 */
	const SPENT = 'Foliosift: decode budget spent';

	/**
	 * Most bytes the file's streams may decode to, together.
	 *
	 * @var int
	 */
	private $budget;

	/**
	 * Objects the file is already counted for (Comment_Scan `objects`).
	 *
	 * @var int
	 */
	private $object_allowance;

	/**
	 * Bytes decoded so far.
	 *
	 * @var int
	 */
	private $bytes = 0;

	/**
	 * Objects found in object streams so far.
	 *
	 * @var int
	 */
	private $objects = 0;

	/**
	 * Whether the budget was spent.
	 *
	 * @var bool
	 */
	private $spent = false;

	/**
	 * Sets the budget.
	 *
	 * @param int $budget           Most bytes the file's streams may decode to, together.
	 * @param int $object_allowance Objects the memory estimate already counted.
	 */
	public function __construct( $budget, $object_allowance = 0 ) {
		$this->budget           = max( 0, (int) $budget );
		$this->object_allowance = max( 0, (int) $object_allowance );
	}

	/**
	 * Whether the budget was spent during this parse.
	 *
	 * @return bool
	 */
	public function spent() {
		return $this->spent;
	}

	/**
	 * Bytes counted so far: the decoded bytes and Pdf_Analyser::OBJECT_BYTES for each object found
	 * in object streams beyond the allowance.
	 *
	 * @return int
	 */
	public function used() {
		$extra = max( 0, $this->objects - $this->object_allowance );
		return (int) min( PHP_INT_MAX, (float) $this->bytes + (float) $extra * Pdf_Analyser::OBJECT_BYTES );
	}

	/**
	 * Counts the objects of one object stream, which the parser turns into one PHP object each.
	 *
	 * @param int $count Objects in the stream.
	 * @return bool False when they do not fit in the budget; the stream must then be dropped.
	 */
	public function add_objects( $count ) {
		if ( $this->spent ) {
			return false;
		}
		$this->objects += max( 0, (int) $count );
		if ( $this->used() > $this->budget ) {
			$this->spent = true;
		}
		return ! $this->spent;
	}

	/**
	 * Decodes one filter of a stream within the per-stream limit and what is left of the budget.
	 *
	 * @param string $filter              Filter name.
	 * @param string $data                Data to decode.
	 * @param int    $decode_memory_limit Per-stream limit in bytes; 0 for none.
	 * @return string
	 * @throws \Exception When the data cannot be decoded or the budget is spent.
	 */
	public function decodeFilter( string $filter, string $data, int $decode_memory_limit = 0 ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- overrides the parser's method.
		if ( $this->spent ) {
			throw new \Exception( self::SPENT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed; the parser catches it.
		}
		$left = max( 0, $this->budget - $this->used() );

		// These two have no limit of their own; their output can be bounded from the input.
		$most = null;
		if ( 'ASCIIHexDecode' === $filter ) {
			$most = intdiv( strlen( $data ), 2 ) + 1;
		} elseif ( 'ASCII85Decode' === $filter ) {
			$most = 4 * substr_count( $data, 'z' ) + strlen( $data );
		}
		if ( null !== $most && $most > $left ) {
			$this->spent = true;
			throw new \Exception( self::SPENT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed; the parser catches it.
		}

		// One byte over what is left, so output that fills the rest is seen as spending it.
		$by_budget = $decode_memory_limit <= 0 || $decode_memory_limit > $left;
		$limit     = $by_budget ? (int) min( PHP_INT_MAX - 1, $left ) + 1 : $decode_memory_limit;
		try {
			$decoded = parent::decodeFilter( $filter, $data, $limit );
		} catch ( \Exception $e ) {
			if ( $by_budget && false !== strpos( $e->getMessage(), 'memory limit exceeded' ) ) {
				$this->spent = true;
			}
			throw $e;
		}

		$this->bytes += strlen( $decoded );
		if ( $this->used() > $this->budget ) {
			$this->spent = true;
			throw new \Exception( self::SPENT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed; the parser catches it.
		}
		return $decoded;
	}

	/**
	 * LZWDecode (ISO 32000-1, 7.4.4) with the early code-width change, in one pass over the input.
	 *
	 * Codes are read most significant bit first, 9 to 12 bits wide; bits left at the end that do
	 * not fill a code are read as one last, shorter code, as the parser's own decoder does. A code
	 * that is not defined yet means damaged data: decoding stops and what was decoded is kept.
	 *
	 * @param string $data                Data to decode.
	 * @param int    $decode_memory_limit Most bytes to decode; 0 for no limit.
	 * @return string
	 * @throws \Exception When the output passes the limit.
	 */
	protected function decodeFilterLZWDecode( string $data, int $decode_memory_limit = 0 ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- overrides the parser's method.
		$decoded  = '';
		$length   = strlen( $data );
		$position = 0;
		$buffer   = 0;
		$bits     = 0;
		$width    = 9;
		// Codes 0-255 are the bytes themselves, 256 clears the table and 257 ends the data.
		$table    = array();
		$next     = 258;
		$previous = null;

		while ( true ) {
			while ( $bits < $width && $position < $length ) {
				$buffer = ( $buffer << 8 ) | ord( $data[ $position ] );
				$bits  += 8;
				++$position;
			}
			if ( 0 === $bits ) {
				break;
			}
			if ( $bits < $width ) {
				$code = $buffer;
				$bits = 0;
			} else {
				$bits  -= $width;
				$code   = $buffer >> $bits;
				$buffer = $buffer & ( ( 1 << $bits ) - 1 );
			}

			if ( 257 === $code ) {
				break;
			}
			if ( 256 === $code ) {
				$table    = array();
				$next     = 258;
				$width    = 9;
				$previous = null;
				continue;
			}

			if ( $code < 256 ) {
				$entry = chr( $code );
			} elseif ( isset( $table[ $code ] ) ) {
				$entry = $table[ $code ];
			} elseif ( $code === $next && null !== $previous ) {
				$entry = $previous . $previous[0];
			} else {
				break;
			}

			if ( null !== $previous && $next < 4096 ) {
				$table[ $next ] = $previous . $entry[0];
				++$next;
				if ( 511 === $next ) {
					$width = 10;
				} elseif ( 1023 === $next ) {
					$width = 11;
				} elseif ( 2047 === $next ) {
					$width = 12;
				}
			}
			$decoded .= $entry;
			$previous = $entry;

			if ( $decode_memory_limit > 0 && strlen( $decoded ) > $decode_memory_limit ) {
				throw new \Exception( 'decodeFilterLZWDecode: decode memory limit exceeded' );
			}
		}

		return $decoded;
	}
}
