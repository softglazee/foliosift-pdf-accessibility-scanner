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
		$checks = array(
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

		/**
		 * Filters the requirement checks. Only `met` is read back, and only to turn a met
		 * requirement into a missing one: a filter can switch analysis off, never on.
		 *
		 * @param array $checks Checks with id, label, met and help.
		 */
		$filtered = apply_filters( 'softglaze_pdft_requirements', $checks );
		if ( ! is_array( $filtered ) ) {
			return $checks;
		}
		foreach ( $checks as $index => $check ) {
			foreach ( $filtered as $candidate ) {
				if ( is_array( $candidate ) && isset( $candidate['id'], $candidate['met'] ) && $candidate['id'] === $check['id'] ) {
					$checks[ $index ]['met'] = $check['met'] && true === $candidate['met'];
				}
			}
		}
		return $checks;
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

	/**
	 * What staff see while analysis is off: the blueprint section 5.5 sentence when an extension
	 * is missing, or the reinstall sentence when only the parser files are missing. Empty while
	 * analysis is available.
	 *
	 * @return string
	 */
	public static function analysis_message() {
		$missing = array();
		foreach ( self::checks() as $check ) {
			if ( ! $check['met'] ) {
				$missing[] = $check['id'];
			}
		}
		if ( empty( $missing ) ) {
			return '';
		}
		if ( array( 'parser' ) === $missing ) {
			return __( 'PDF analysis is off because the bundled parser files are missing. Install the plugin again. Inventory and triage still work.', 'foliosift-pdf-accessibility-scanner' );
		}
		return __( 'PDF analysis needs the PHP zlib and iconv extensions. Ask your host to enable them. Inventory and triage still work.', 'foliosift-pdf-accessibility-scanner' );
	}
}
