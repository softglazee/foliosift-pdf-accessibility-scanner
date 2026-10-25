<?php
/**
 * Server requirements for PDF analysis.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks what the bundled parser needs. A missing requirement turns analysis
 * off and is explained on our own screen, never in a site-wide notice.
 */
final class Requirements {

	/**
	 * Each requirement with its result and a plain explanation.
	 *
	 * @return array<int, array{id: string, label: string, met: bool, help: string}>
	 */
	public static function checks() {
		return array(
			array(
				'id'    => 'zlib',
				'label' => __( 'PHP zlib extension', 'foliosift-pdf-accessibility-scanner' ),
				'met'   => extension_loaded( 'zlib' ),
				'help'  => __( 'Needed to decompress the content of most PDF files.', 'foliosift-pdf-accessibility-scanner' ),
			),
			array(
				'id'    => 'iconv',
				'label' => __( 'PHP iconv functions', 'foliosift-pdf-accessibility-scanner' ),
				'met'   => function_exists( 'iconv' ),
				'help'  => __( 'Needed to convert the text encodings used inside PDF files.', 'foliosift-pdf-accessibility-scanner' ),
			),
			array(
				'id'    => 'parser',
				'label' => __( 'Bundled PDF parser files', 'foliosift-pdf-accessibility-scanner' ),
				'met'   => is_readable( SOFTGLAZE_PDFT_DIR . 'vendor-prefixed/autoload.php' ),
				'help'  => __( 'If these files are missing, the plugin was not installed completely. Install it again.', 'foliosift-pdf-accessibility-scanner' ),
			),
		);
	}

	/**
	 * Whether every requirement for reading PDF files is met.
	 *
	 * @return bool
	 */
	public static function analysis_available() {
		foreach ( self::checks() as $check ) {
			if ( ! $check['met'] ) {
				return false;
			}
		}
		return true;
	}
}
