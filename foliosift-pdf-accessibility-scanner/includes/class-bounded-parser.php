<?php
/**
 * The parser with the per-file budget.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Config;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Parser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The parser, reading through a Bounded_Raw_Data_Parser. The bundled library itself is not
 * changed: its properties are protected, so the bounded parts are put in place here.
 */
final class Bounded_Parser extends Parser {

	/**
	 * Builds the parser for one parse.
	 *
	 * @param Bounded_Filter_Helper $filters Filters with this parse's budget.
	 * @param array                 $cfg     Parser options.
	 * @param Config|null           $config  Parser configuration.
	 */
	public function __construct( Bounded_Filter_Helper $filters, $cfg = array(), ?Config $config = null ) {
		parent::__construct( $cfg, $config );
		$this->rawDataParser = new Bounded_Raw_Data_Parser( $filters, $cfg, $this->getConfig() ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the parser's own property.
	}
}
