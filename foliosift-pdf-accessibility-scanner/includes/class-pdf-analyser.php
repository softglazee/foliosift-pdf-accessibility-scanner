<?php
/**
 * Full parse of one local PDF, within fixed limits.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Config;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Element\ElementArray;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Header;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\PDFObject;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Analyses one file already resolved inside uploads: quick scan, size cap, memory headroom,
 * comment scan, then the parse and the signals. No database access.
 *
 * Two parser limits do not throw: a FlateDecode stream over the decode limit is cut to that
 * length, and a container past the nesting limit comes back empty. Both are detected after the
 * parse and reported as `corrupt`, so a truncated file is never read as if it were whole.
 *
 * The decode limit is per stream, so the parse also has a budget for the whole file
 * (decode_budget()); a file that spends it waits as `deferred_memory` (`decode_budget`).
 */
final class Pdf_Analyser {

	/**
	 * Most bytes one stream may decode to; the parser's own default is unlimited.
	 */
	const DECODE_LIMIT = 16777216;

	/**
	 * Deepest array or dictionary nesting; the parser's own default is 5,000.
	 */
	const MAX_NESTING_DEPTH = 1000;

	/**
	 * Memory a parse may need per byte of file. The parser keeps every decoded stream, so this
	 * covers content that compresses up to about 10:1; text that compresses more can exceed it.
	 */
	const MEMORY_FACTOR = 8;

	/**
	 * Memory a parse needs on top of the factor: 32 MB.
	 */
	const MEMORY_OVERHEAD = 33554432;

	/**
	 * Longest run of consecutive comments the parser is given (about 5 MB of its stack): each
	 * comment of a run is one more recursive call in the parser.
	 */
	const MAX_COMMENT_RUN = 10000;

	/**
	 * Memory counted for each comment that can pile up on the parser's stack: about twice the
	 * measured cost of one stack frame.
	 */
	const COMMENT_FRAME_BYTES = 1024;

	/**
	 * Memory counted for each object of the file (Comment_Scan `objects`): about one and a half
	 * times the measured cost, for files of many small objects whose size says little.
	 */
	const OBJECT_BYTES = 5120;

	/**
	 * Ceiling of the headroom check when neither PHP nor WordPress sets a memory limit (core's
	 * default WP_MAX_MEMORY_LIMIT).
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
	 * Ceiling of the headroom check while PHP has no memory limit, in bytes; 0 for the default.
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
	 * @param int   $memory_ceiling Ceiling in bytes while PHP has no memory limit; 0 for the default.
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
	 * @param int|null $max_mb     Size cap in MB for this run instead of the setting (WP-CLI --max-mb).
	 * @param int|null $ceiling_mb Memory ceiling in MB while PHP has no limit (WP-CLI --max-memory).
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
		 * Filters the most bytes one compressed stream may decode to. A stream over it makes the file
		 * `corrupt` (decode_limit). At least 1 MB.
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
	 * Memory a file needs: the larger of size times the memory factor and OBJECT_BYTES per object,
	 * plus 32 MB, plus COMMENT_FRAME_BYTES per comment that can pile up on the parser's stack.
	 *
	 * The larger, not the sum: the factor covers files whose memory follows their size, the object
	 * count covers files of many small objects. Stacked comments are summed over every run, an
	 * upper bound: a file may be deferred for memory it does not need, never parsed with too little.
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
	 * Most bytes the streams of one file may decode to, together: half of the memory free now once
	 * the fixed overhead, the comment frames and two copies of the file (as read, and as the parser
	 * may normalise it) are set aside. The other half is for what the parser builds from the
	 * decoded data: its objects and the text of the sampled pages.
	 *
	 * Never less than twice the per-stream decode limit, so a file with one stream at that limit is
	 * still reported as `decode_limit`, as it was before the budget existed.
	 *
	 * @param int $file_size        Bytes.
	 * @param int $stacked_comments Comments after the first of each run (Comment_Scan `stacked`).
	 * @return int Bytes.
	 */
	public function decode_budget( $file_size, $stacked_comments = 0 ) {
		$free = (float) $this->memory_available() - self::MEMORY_OVERHEAD - (float) max( 0, (int) $stacked_comments ) * self::COMMENT_FRAME_BYTES - 2.0 * max( 0, (int) $file_size );

		return (int) max( 2.0 * $this->decode_limit, min( (float) PHP_INT_MAX, floor( $free / 2 ) ) );
	}

	/**
	 * Memory still free under the limit in force now. wp_raise_memory_limit() returns false where
	 * the host forbids a change, so the limit actually in force is read, never the hoped-for one.
	 *
	 * With no PHP memory limit (-1, as WP-CLI sets for every command) the ceiling applies instead;
	 * otherwise WP-CLI would parse any file, whatever memory it takes.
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
	 * Default ceiling while PHP has no memory limit: WP_MAX_MEMORY_LIMIT through the filter that
	 * wp_raise_memory_limit( 'softglaze_pdft' ) applies, so WP-CLI reads the files a web batch
	 * would; DEFAULT_CEILING when that is unlimited too.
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
	 * When `$before_parse` returns false, the parse is skipped and `status` is ''.
	 *
	 * @param string        $path         Absolute path, already contained inside uploads.
	 * @param callable|null $before_parse Called with the quick-scan facts; return false to stop.
	 * @return array{status: string, error: string|null, quick: array, columns: array<string, mixed>, parsed: bool}
	 */
	public function analyse( $path, $before_parse = null ) {
		// A file over the cap is not hashed either: its size alone decides, before any full read.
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
		// The size estimate cannot see a run of comments or many small objects, so the file is read in bounded pieces first.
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

		$budget            = $this->decode_budget( (int) $quick['file_size'], $comments['stacked'] );
		$parsed            = $this->parse( $path, $budget, $comments['objects'] );
		$result['parsed']  = true;
		$result['status']  = $parsed['status'];
		$result['error']   = $parsed['error'];
		$result['columns'] = array_merge( $result['columns'], $parsed['columns'] );
		return $result;
	}

	/**
	 * Parses the file with the parser limits set and reads the signals.
	 *
	 * @param string   $path          Absolute path, already contained inside uploads.
	 * @param int|null $decode_budget Most bytes all streams may decode to; decode_budget() when null.
	 * @param int      $objects       Objects the memory estimate counted (Comment_Scan `objects`).
	 * @return array{status: string, error: string|null, columns: array<string, mixed>}
	 */
	public function parse( $path, $decode_budget = null, $objects = 0 ) {
		if ( null === $decode_budget ) {
			clearstatcache( true, $path );
			$size          = filesize( $path );
			$decode_budget = $this->decode_budget( false === $size ? 0 : (int) $size );
		}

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
		$filters = new Bounded_Filter_Helper( (int) $decode_budget, (int) $objects );
		try {
			$config = new Config();
			$config->setRetainImageContent( false );
			$config->setDecodeMemoryLimit( $this->decode_limit );
			$config->setMaxNestingDepth( self::MAX_NESTING_DEPTH );

			$parser   = new Bounded_Parser( $filters, array(), $config );
			$document = $parser->parseFile( $path );

			// Streams left undecoded once the budget is spent would read as a damaged file, so the budget is checked first.
			$limit = $filters->spent() ? 'decode_budget' : $this->limit_reached( $document );
			if ( 'decode_budget' === $limit ) {
				$status = 'deferred_memory';
				$error  = $limit;
			} elseif ( null !== $limit ) {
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
			} elseif ( $filters->spent() ) {
				$status = 'deferred_memory';
				$error  = 'decode_budget';
			}
		}
		unset( $document, $parser, $config, $filters );
		// The parsed objects refer to each other; collect them so the next headroom check sees the memory free.
		gc_collect_cycles();

		if ( 'analysed' === $status && ! empty( $notes ) ) {
			$error = implode( ',', $notes );
		}
		// The parser confirms or refutes the quick scan's /Encrypt; a file it did not finish keeps the quick scan's answer.
		if ( in_array( $status, array( 'analysed', 'encrypted' ), true ) ) {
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
	 * Deepest array or dictionary nesting under one object's header (depth 0), walked without
	 * recursion and without following references.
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
