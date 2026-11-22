<?php
/**
 * The parser's raw data reader with the per-file budget.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Config;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\RawData\RawDataParser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The parser's RawDataParser with a Bounded_Filter_Helper.
 *
 * Image streams are not decoded while image content is not kept: the parser drops it right
 * after decoding, so decoding it would only cost time and count against the budget. The objects
 * of an object stream are counted against the budget before the parser builds them, since each
 * one becomes a PHP object of its own, many times larger than its text.
 */
final class Bounded_Raw_Data_Parser extends RawDataParser {

	/**
	 * Pattern of one entry of an object stream's index (the parser's own, without groups).
	 */
	const INDEX_ENTRY = '/\G[\s\0]*\d+[\s\0]+\d+[\s\0]*/';

	/**
	 * The bounded filters, shared with the parser for this parse.
	 *
	 * @var Bounded_Filter_Helper
	 */
	private $bounded;

	/**
	 * Whether image streams are left undecoded.
	 *
	 * @var bool
	 */
	private $skip_images;

	/**
	 * Sets the bounded filters.
	 *
	 * @param Bounded_Filter_Helper $filters Filters with this parse's budget.
	 * @param array                 $cfg     Parser options.
	 * @param Config|null           $config  Parser configuration.
	 */
	public function __construct( Bounded_Filter_Helper $filters, $cfg = array(), ?Config $config = null ) {
		parent::__construct( $cfg, $config );
		$this->filterHelper = $filters; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the parser's own property.
		$this->bounded      = $filters;
		$this->skip_images  = null === $config || ! $config->getRetainImageContent();
	}

	/**
	 * Decodes one stream, unless it is an image whose content is not kept, and counts the objects
	 * of an object stream.
	 *
	 * @param string $pdf_data PDF data.
	 * @param array  $xref     Cross-reference data.
	 * @param array  $sdic     Raw stream dictionary.
	 * @param string $stream   Raw stream.
	 * @return array{0: string, 1: array} Decoded data and the filters left.
	 * @throws \Exception When the parser's options ask for decoding errors to be thrown.
	 */
	protected function decodeStream( string $pdf_data, array $xref, array $sdic, string $stream ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- overrides the parser's method.
		$type = self::name_entry( $sdic, 'Type' );
		if ( $this->skip_images && 'XObject' === $type && 'Image' === self::name_entry( $sdic, 'Subtype' ) ) {
			return array( '', array() );
		}

		$decoded = parent::decodeStream( $pdf_data, $xref, $sdic, $stream );
		if ( 'ObjStm' === $type && is_string( $decoded[0] ) && ! $this->bounded->add_objects( (int) preg_match_all( self::INDEX_ENTRY, $decoded[0] ) ) ) {
			return array( '', array() );
		}
		return $decoded;
	}

	/**
	 * A dictionary entry whose value is a direct name, read the way the parser builds the
	 * dictionary (key, value pairs; a later key wins). An indirect value gives ''.
	 *
	 * @param array  $sdic Raw dictionary.
	 * @param string $key  Key without the slash.
	 * @return string
	 */
	private static function name_entry( array $sdic, $key ) {
		$value = '';
		$count = count( $sdic );
		for ( $i = 0; $i + 1 < $count; $i += 2 ) {
			if ( isset( $sdic[ $i ][1], $sdic[ $i + 1 ][0] ) && $key === $sdic[ $i ][1] ) {
				$value = '/' === $sdic[ $i + 1 ][0] && is_string( $sdic[ $i + 1 ][1] ) ? $sdic[ $i + 1 ][1] : '';
			}
		}
		return $value;
	}
}
