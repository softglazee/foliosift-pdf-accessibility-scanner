<?php
/**
 * The full parse of one local PDF, inside the limits of blueprint sections 5.2 and 5.4.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Config;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Element\ElementArray;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Header;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Parser;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\PDFObject;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Analyses one file that Upload_Path already resolved inside uploads: quick scan, size cap,
 * memory headroom, then the parse and the signals. No database access, so the same code runs in
 * the scan runner, in tests and in tools/measure.php.
 *
 * Two of smalot 2.13.1's limits do not throw (checked in its source): a FlateDecode stream over
 * the decode limit comes back cut to exactly that many bytes, and a container past the nesting
 * limit comes back empty. Both are detected here after the parse, so such a file is reported as
 * `corrupt` instead of being read as if it were whole.
 *
 * One cost of the parser is not proportional to the file size: each comment of a run of
 * consecutive comments is one more recursive call (Comment_Scan). Before the parse, a run longer
 * than MAX_COMMENT_RUN ends the file as `corrupt` (comment_run), and the comments that can pile up
 * on the stack are added to the memory the headroom check asks for.
 */
final class Pdf_Analyser {

	/**
	 * Most bytes one stream may decode to (section 5.4); smalot's own default is unlimited.
	 */
	const DECODE_LIMIT = 16777216;

	/**
	 * Deepest array or dictionary nesting (section 5.4); smalot's own default is 5,000.
	 */
	const MAX_NESTING_DEPTH = 1000;

	/**
	 * Memory a parse may need per byte of file (section 5.4). Kept at 8 in Phase 7b: text whose
	 * content streams compress about 3:1 needs 3.8 to 4.7 times its size, but the parser keeps
	 * every decoded stream, so a file whose text compresses 27:1 needed 28 times its size; 8 plus
	 * the overhead covers content that compresses up to about 10:1 at 128 MB and 256 MB.
	 */
	const MEMORY_FACTOR = 8;

	/**
	 * Memory a parse needs on top of the factor: 32 MB.
	 */
	const MEMORY_OVERHEAD = 33554432;

	/**
	 * Longest run of consecutive comments the parser is given: about 5 MB of its stack. F30 has
	 * two million; no fixture or bulk file has more than a few (Phase 7a).
	 */
	const MAX_COMMENT_RUN = 10000;

	/**
	 * Memory counted for each comment that can pile up on the parser's stack: about twice the
	 * 450 bytes measured on PHP 7.4 and 8.3.
	 */
	const COMMENT_FRAME_BYTES = 1024;

	/**
	 * Memory counted for each object of the file (Comment_Scan `objects`). Measured in Phase 7b on
	 * files of many small objects: 2.0 KB per object with a classic cross-reference table and
	 * 2.7 KB in object streams (100,000 pages in 1 MB took 273 MB). That was 32-bit php-wasm,
	 * which needed about 13% less than 64-bit PHP for an object-heavy file (F12), so about 3.1 KB
	 * on a server; 5 KB is about one and a half times that.
	 */
	const OBJECT_BYTES = 5120;

	/**
	 * Ceiling of the headroom check when PHP has no memory limit and WordPress names none either:
	 * 256 MB, core's own default for WP_MAX_MEMORY_LIMIT.
	 */
	const DEFAULT_CEILING = 268435456;

	/**
	 * Largest file parsed, in bytes.
	 *
	 * @var int
	 */
	private $max_bytes;

	/**
	 * Pages read for the text layer.
	 *
	 * @var int
	 */
	private $sample_pages;

	/**
	 * Default memory factor, filtered per file.
	 *
	 * @var float
	 */
	private $memory_factor;

	/**
	 * Decode limit per stream, in bytes.
	 *
	 * @var int
	 */
	private $decode_limit;

	/**
	 * Ceiling of the headroom check while PHP has no memory limit, in bytes; 0 for unlimited_ceiling().
	 *
	 * @var int
	 */
	private $memory_ceiling;

	/**
	 * Sets the limits.
	 *
	 * @param int   $max_bytes      Largest file parsed, in bytes.
	 * @param int   $sample_pages   Pages read for the text layer (1-20).
	 * @param float $memory_factor  Memory per byte of file.
	 * @param int   $decode_limit   Most bytes one stream may decode to.
	 * @param int   $memory_ceiling Memory the headroom check allows when PHP has no memory limit, in
	 *                              bytes; 0 for unlimited_ceiling() (WP-CLI --max-memory sets it).
	 */
	public function __construct( $max_bytes, $sample_pages = 5, $memory_factor = self::MEMORY_FACTOR, $decode_limit = self::DECODE_LIMIT, $memory_ceiling = 0 ) {
		$this->max_bytes      = max( 1, (int) $max_bytes );
		$this->sample_pages   = min( 20, max( 1, (int) $sample_pages ) );
		$this->memory_factor  = max( 0.0, (float) $memory_factor );
		$this->decode_limit   = max( 1048576, (int) $decode_limit );
		$this->memory_ceiling = max( 0, (int) $memory_ceiling );
	}

	/**
	 * An analyser with the site's settings and filters.
	 *
	 * @param int|null $max_mb     Size cap for this run in MB instead of the max_parse_mb setting (WP-CLI --max-mb).
	 * @param int|null $ceiling_mb Memory ceiling for this run in MB while PHP has no memory limit (WP-CLI --max-memory).
	 * @return self
	 */
	public static function from_settings( $max_mb = null, $ceiling_mb = null ) {
		$max_mb = null === $max_mb ? (int) Settings::get( 'max_parse_mb' ) : absint( $max_mb );

		/**
		 * Filters the largest file, in bytes, that is read in full. Larger files are `too_large`.
		 *
		 * @param int $bytes Size cap. Default the max_parse_mb setting times MB_IN_BYTES.
		 */
		$max_bytes = (int) apply_filters( 'softglaze_pdft_max_parse_bytes', max( 1, $max_mb ) * MB_IN_BYTES );

		/**
		 * Filters the most bytes one compressed stream in a PDF may decode to. A file with a
		 * stream over it is reported as `corrupt` (decode_limit). At least 1 MB.
		 *
		 * @param int $bytes Decode limit. Default 16 MB.
		 */
		$decode_limit = (int) apply_filters( 'softglaze_pdft_decode_limit', self::DECODE_LIMIT );

		$ceiling = null === $ceiling_mb ? 0 : absint( $ceiling_mb ) * MB_IN_BYTES;

		return new self( $max_bytes, (int) Settings::get( 'sample_pages' ), self::MEMORY_FACTOR, $decode_limit, $ceiling );
	}

	/**
	 * Largest file parsed, in bytes.
	 *
	 * @return int
	 */
	public function max_bytes() {
		return $this->max_bytes;
	}

	/**
	 * Memory a file needs: the larger of its size times the memory factor and OBJECT_BYTES for
	 * each of its objects, plus 32 MB, plus COMMENT_FRAME_BYTES for each comment that can pile up
	 * on the parser's stack.
	 *
	 * The larger of the two, not their sum: the factor already covers the objects of a file whose
	 * memory follows its size (the text and image ladders), and the object count covers a file of
	 * many small objects whose size says little; the sum would refuse page-dense files that fit.
	 * The larger of the two stayed above every peak measured in Phase 7b except one: text whose
	 * content compresses far more than 10:1 (see MEMORY_FACTOR), which the backstop of a stopped
	 * worker still ends as `failed`.
	 *
	 * The stacked comments are summed over every run, although the parser's stack holds only one
	 * run at a time and unwinds when it ends. That is a deliberate upper bound, on the safe side: a
	 * file of many short runs can be deferred for memory it would not need, never read with too
	 * little.
	 *
	 * @param int $file_size        Bytes.
	 * @param int $stacked_comments Comments after the first of each run (Comment_Scan `stacked`).
	 * @param int $objects          Objects of the file (Comment_Scan `objects`).
	 * @return int
	 */
	public function memory_needed( $file_size, $stacked_comments = 0, $objects = 0 ) {
		return self::estimate( $this->size_memory( $file_size ), $stacked_comments, $objects );
	}

	/**
	 * The file size times the memory factor.
	 *
	 * @param int $file_size Bytes.
	 * @return float Bytes.
	 */
	private function size_memory( $file_size ) {
		/**
		 * Filters the memory a parse may need per byte of file.
		 *
		 * @param float $factor    Default 8.
		 * @param int   $file_size Size of the file being checked, in bytes.
		 */
		$factor = max( 0.0, (float) apply_filters( 'softglaze_pdft_memory_factor', $this->memory_factor, (int) $file_size ) );

		return max( 0, (int) $file_size ) * $factor;
	}

	/**
	 * The estimate from its parts.
	 *
	 * @param float $size_memory      File size times the memory factor, in bytes.
	 * @param int   $stacked_comments Comments after the first of each run.
	 * @param int   $objects          Objects of the file.
	 * @return int Bytes.
	 */
	private static function estimate( $size_memory, $stacked_comments = 0, $objects = 0 ) {
		$parse = max( (float) $size_memory, (float) max( 0, (int) $objects ) * self::OBJECT_BYTES );

		return (int) min( PHP_INT_MAX, $parse + self::MEMORY_OVERHEAD + (float) max( 0, (int) $stacked_comments ) * self::COMMENT_FRAME_BYTES );
	}

	/**
	 * Memory still free under the limit in force now, after any wp_raise_memory_limit() call
	 * the batch made; that call returns false on hosts that forbid changing the limit, so its
	 * hoped-for value is never used.
	 *
	 * When PHP has no memory limit (-1), the check uses the ceiling instead. WP-CLI sets -1 for
	 * every command after WordPress loads, and plugin code may not set a limit back, so without
	 * a ceiling a WP-CLI scan would read any file whatever memory it takes (F30 used 7,251 MB).
	 *
	 * @return int Bytes; negative when the process already uses more than the limit or ceiling.
	 */
	public function memory_available() {
		$limit = self::limit_in_force();
		if ( $limit < 0 ) {
			$limit = $this->ceiling();
		}
		return $limit - memory_get_usage();
	}

	/**
	 * The ceiling this analyser applies while PHP has no memory limit, in bytes.
	 *
	 * @return int
	 */
	public function ceiling() {
		return $this->memory_ceiling > 0 ? $this->memory_ceiling : self::unlimited_ceiling();
	}

	/**
	 * Whether PHP runs without a memory limit right now (memory_limit -1, as under WP-CLI).
	 *
	 * @return bool
	 */
	public static function limit_is_unlimited() {
		return self::limit_in_force() < 0;
	}

	/**
	 * The default ceiling while PHP has no memory limit: the limit a web batch raises to,
	 * WP_MAX_MEMORY_LIMIT through the filter wp_raise_memory_limit( 'softglaze_pdft' ) applies,
	 * so a WP-CLI scan reads the files a web batch would; DEFAULT_CEILING when that is unlimited
	 * too.
	 *
	 * @return int Bytes.
	 */
	public static function unlimited_ceiling() {
		/** This filter is documented in wp-includes/functions.php */
		$limit = apply_filters( 'softglaze_pdft_memory_limit', WP_MAX_MEMORY_LIMIT );
		$bytes = wp_convert_hr_to_bytes( is_scalar( $limit ) ? (string) $limit : '' );

		return $bytes > 0 ? $bytes : self::DEFAULT_CEILING;
	}

	/**
	 * The memory limit in force, in bytes; -1 when unlimited.
	 *
	 * @return int
	 */
	private static function limit_in_force() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit < 0 ? -1 : $limit;
	}

	/**
	 * Analyses one file: quick scan, size cap, memory headroom, comment scan, then the parse.
	 *
	 * `$before_parse` runs just before the parse with the quick-scan facts; when it returns false
	 * the parse is skipped and `status` is '' (the runner lost its claim on the row).
	 *
	 * @param string        $path         Absolute path, already contained inside uploads.
	 * @param callable|null $before_parse Called with the quick-scan facts; return false to stop.
	 * @return array{status: string, error: string|null, quick: array, columns: array<string, mixed>, parsed: bool}
	 */
	public function analyse( $path, $before_parse = null ) {
		// A file over the cap is never parsed, so it is not hashed either: its size alone decides, before any full read.
		$quick  = ( new Quick_Scan() )->scan( $path, $this->max_bytes );
		$result = array(
			'status'  => '',
			'error'   => null,
			'quick'   => $quick,
			'columns' => array_merge(
				Signals::empty_columns(),
				array(
					'pdf_version'   => $quick['pdf_version'],
					'is_encrypted'  => null === $quick['status'] ? (int) $quick['is_encrypted'] : null,
					'parse_ms'      => null,
					'parse_peak_mb' => null,
				)
			),
			'parsed'  => false,
		);

		switch ( $quick['status'] ) {
			case 'not_pdf':
				return self::outcome( $result, 'not_pdf', 'not_pdf' );
			case 'missing':
				return self::outcome( $result, 'missing', 'file_missing' );
			case 'unreadable':
				return self::outcome( $result, 'corrupt', 'unreadable' );
		}

		if ( (int) $quick['file_size'] > $this->max_bytes ) {
			return self::outcome( $result, 'too_large', 'too_large' );
		}
		$size_memory = $this->size_memory( (int) $quick['file_size'] );
		$needed      = self::estimate( $size_memory );
		if ( $needed > $this->memory_available() ) {
			return self::outcome( $result, 'deferred_memory', 'memory' );
		}
		// The size estimate cannot see a run of comments (F30) or a file of many small objects, under WP-CLI's ceiling either; the scan reads the file in bounded pieces first.
		$comments = ( new Comment_Scan() )->scan( $path, self::MAX_COMMENT_RUN );
		if ( null === $comments ) {
			return self::outcome( $result, 'corrupt', 'unreadable' );
		}
		if ( $comments['stopped'] ) {
			return self::outcome( $result, 'corrupt', 'comment_run' );
		}
		$full = self::estimate( $size_memory, $comments['stacked'], $comments['objects'] );
		if ( $full > $needed && $full > $this->memory_available() ) {
			return self::outcome( $result, 'deferred_memory', 'memory' );
		}
		if ( is_callable( $before_parse ) && false === call_user_func( $before_parse, $quick ) ) {
			return $result;
		}

		$parsed            = $this->parse( $path );
		$result['parsed']  = true;
		$result['status']  = $parsed['status'];
		$result['error']   = $parsed['error'];
		$result['columns'] = array_merge( $result['columns'], $parsed['columns'] );
		return $result;
	}

	/**
	 * Parses the file with the section 5.2 limits and reads the signals.
	 *
	 * @param string $path Absolute path, already contained inside uploads.
	 * @return array{status: string, error: string|null, columns: array<string, mixed>}
	 */
	public function parse( $path ) {
		$usage_before = memory_get_usage();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			// PHP 8.2+: the peak below is this parse's own; on older PHP it can include an earlier file.
			memory_reset_peak_usage();
		}
		$start = microtime( true );

		$status  = 'corrupt';
		$error   = 'parse_error';
		$columns = array();
		$notes   = array();
		try {
			$config = new Config();
			$config->setRetainImageContent( false );
			$config->setDecodeMemoryLimit( $this->decode_limit );
			$config->setMaxNestingDepth( self::MAX_NESTING_DEPTH );

			$parser   = new Parser( array(), $config );
			$document = $parser->parseFile( $path );

			$limit = $this->limit_reached( $document );
			if ( null !== $limit ) {
				$error = $limit;
			} else {
				$read    = Signals::from_document( $document, $this->sample_pages );
				$columns = $read['columns'];
				$notes   = $read['notes'];
				if ( empty( $columns['page_count'] ) ) {
					$columns = array();
					$error   = 'no_pages';
				} else {
					$status = 'analysed';
					$error  = null;
				}
			}
		} catch ( \Throwable $e ) {
			// The parser's only signal for an encrypted file is this exception message (Parser::parseContent()).
			if ( false !== stripos( $e->getMessage(), 'Secured pdf' ) ) {
				$status = 'encrypted';
				$error  = 'encrypted';
			}
		}
		unset( $document, $parser, $config );
		// The parsed objects refer to each other; collect them now so the next file's headroom check sees the memory free.
		gc_collect_cycles();

		if ( 'analysed' === $status && ! empty( $notes ) ) {
			$error = implode( ',', $notes );
		}
		// The parser confirms or refutes the quick scan's /Encrypt; a damaged file keeps the quick scan's answer.
		if ( 'corrupt' !== $status ) {
			$columns['is_encrypted'] = 'encrypted' === $status ? 1 : 0;
		}
		$columns['parse_ms']      = (int) round( ( microtime( true ) - $start ) * 1000 );
		$columns['parse_peak_mb'] = (int) min( 65535, ceil( max( 0, memory_get_peak_usage() - $usage_before ) / MB_IN_BYTES ) );

		return array(
			'status'  => $status,
			'error'   => $error,
			'columns' => $columns,
		);
	}

	/**
	 * Which of the two silent limits the parse reached, if any.
	 *
	 * @param \SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Document $document Parsed document.
	 * @return string|null `decode_limit`, `nesting_limit` or null.
	 */
	private function limit_reached( $document ) {
		$objects = $document->getObjects();

		// A FlateDecode stream over the limit is cut to exactly the limit (FilterHelper::decodeFilterFlateDecode()).
		foreach ( $objects as $object ) {
			if ( $object instanceof PDFObject ) {
				$content = $object->getContent();
				if ( is_string( $content ) && strlen( $content ) >= $this->decode_limit ) {
					return 'decode_limit';
				}
			}
		}

		// A container at the nesting limit comes back empty (RawDataParser::getRawObject()).
		foreach ( $objects as $object ) {
			if ( $object instanceof PDFObject && self::depth( $object->getHeader() ) >= self::MAX_NESTING_DEPTH ) {
				return 'nesting_limit';
			}
		}

		return null;
	}

	/**
	 * Deepest array or dictionary nesting under one object's header (the header is depth 0),
	 * walked with a list instead of recursion and without following references to other objects.
	 *
	 * @param mixed $header Object header.
	 * @return int
	 */
	private static function depth( $header ) {
		if ( ! $header instanceof Header ) {
			return 0;
		}
		$deepest = 0;
		$stack   = array( array( $header, 0 ) );
		while ( ! empty( $stack ) ) {
			list( $node, $level ) = array_pop( $stack );
			$deepest              = max( $deepest, $level );
			if ( $deepest >= self::MAX_NESTING_DEPTH ) {
				return $deepest;
			}
			$children = $node instanceof Header ? $node->getElements() : $node->getRawContent();
			foreach ( $children as $child ) {
				if ( $child instanceof Header || $child instanceof ElementArray ) {
					$stack[] = array( $child, $level + 1 );
				}
			}
		}
		return $deepest;
	}

	/**
	 * Sets the status and code of a result that ends before the parse.
	 *
	 * @param array  $result Result so far.
	 * @param string $status Scan status.
	 * @param string $error  Code.
	 * @return array
	 */
	private static function outcome( array $result, $status, $error ) {
		$result['status'] = $status;
		$result['error']  = $error;
		return $result;
	}
}
