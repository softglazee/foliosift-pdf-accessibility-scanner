<?php
/**
 * Signal badges and small display values shared by the Foliosift screens.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Scan_Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns stored values into escaped HTML. The Documents list, the detail screen and the Media
 * Library column and field all print through here, so a value read from a PDF is escaped the
 * same way everywhere.
 *
 * A badge always carries its meaning as text; the icon shape repeats it and the colour repeats
 * it again (blueprint section 11.10). Signals are named for what they are, never as a verdict
 * about the file.
 */
final class Signal_Badges {

	/**
	 * Icon of each badge state: a check, a warning sign, a cross, a dash, an "i".
	 */
	const ICONS = array(
		'yes'     => 'dashicons-yes',
		'partial' => 'dashicons-warning',
		'no'      => 'dashicons-no-alt',
		'unknown' => 'dashicons-minus',
		'info'    => 'dashicons-info-outline',
	);

	/**
	 * The markup these helpers produce, for wp_kses() where already escaped HTML is printed: a
	 * second check that nothing else can reach the page.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html() {
		return array(
			'a'      => array(
				'href'       => true,
				'class'      => true,
				'aria-label' => true,
			),
			'div'    => array( 'class' => true ),
			'li'     => array( 'class' => true ),
			'p'      => array( 'class' => true ),
			'span'   => array(
				'class'       => true,
				'aria-hidden' => true,
			),
			'strong' => array(),
			'ul'     => array( 'class' => true ),
		);
	}

	/**
	 * One badge.
	 *
	 * @param string $label Signal name, or '' for a badge that is its own label.
	 * @param string $value Value text.
	 * @param string $state A key of ICONS.
	 * @return string Escaped HTML.
	 */
	public static function badge( $label, $value, $state ) {
		$state = isset( self::ICONS[ $state ] ) ? $state : 'unknown';
		$html  = '<span class="softglaze-pdft-badge is-' . esc_attr( $state ) . '">';
		$html .= '<span class="dashicons ' . esc_attr( self::ICONS[ $state ] ) . '" aria-hidden="true"></span>';
		if ( '' !== $label ) {
			$html .= '<span class="softglaze-pdft-badge-label">' . esc_html( $label ) . '</span> ';
		}
		$html .= '<span class="softglaze-pdft-badge-value">' . esc_html( $value ) . '</span>';
		return $html . '</span>';
	}

	/**
	 * The four signal badges of a file that was read (Tags, Title, Language, Text), or one badge
	 * with the analysis status of a file that was not.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return string[] Escaped HTML, one item per badge.
	 */
	public static function for_row( array $row ) {
		if ( 'analysed' !== $row['scan_status'] ) {
			return array( self::status( $row ) );
		}

		$badges = array();
		foreach ( array( self::tags( $row ), self::title( $row ), self::language( $row ), self::text( $row ) ) as $signal ) {
			$badges[] = self::badge( $signal[0], $signal[1], $signal[2] );
		}
		return $badges;
	}

	/**
	 * The badges as a list.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return string Escaped HTML.
	 */
	public static function badge_list( array $row ) {
		$html = '<ul class="softglaze-pdft-badges">';
		foreach ( self::for_row( $row ) as $badge ) {
			$html .= '<li>' . $badge . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Structure tags summary.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return array{0: string, 1: string, 2: string} Label, value, state.
	 */
	public static function tags( array $row ) {
		$label = __( 'Tags:', 'foliosift-pdf-accessibility-scanner' );
		switch ( (string) $row['is_tagged'] ) {
			case '1':
				return array( $label, __( 'Yes', 'foliosift-pdf-accessibility-scanner' ), 'yes' );
			case '2':
				return array( $label, __( 'Partly', 'foliosift-pdf-accessibility-scanner' ), 'partial' );
			case '0':
				return array( $label, __( 'No', 'foliosift-pdf-accessibility-scanner' ), 'no' );
			default:
				return array( $label, __( 'Unknown', 'foliosift-pdf-accessibility-scanner' ), 'unknown' );
		}
	}

	/**
	 * Title set or missing.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function title( array $row ) {
		$label = __( 'Title:', 'foliosift-pdf-accessibility-scanner' );
		if ( null !== $row['title'] && '' !== (string) $row['title'] ) {
			return array( $label, __( 'Set', 'foliosift-pdf-accessibility-scanner' ), 'yes' );
		}
		return array( $label, __( 'Missing', 'foliosift-pdf-accessibility-scanner' ), 'no' );
	}

	/**
	 * Language tag or missing.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function language( array $row ) {
		$label = __( 'Language:', 'foliosift-pdf-accessibility-scanner' );
		if ( null !== $row['lang'] && '' !== (string) $row['lang'] ) {
			return array( $label, (string) $row['lang'], 'yes' );
		}
		return array( $label, __( 'Missing', 'foliosift-pdf-accessibility-scanner' ), 'no' );
	}

	/**
	 * Text layer on the sampled pages.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function text( array $row ) {
		$label = __( 'Text:', 'foliosift-pdf-accessibility-scanner' );
		switch ( (string) $row['text_layer'] ) {
			case 'full':
				return array( $label, __( 'Found', 'foliosift-pdf-accessibility-scanner' ), 'yes' );
			case 'partial':
				return array( $label, __( 'Partly', 'foliosift-pdf-accessibility-scanner' ), 'partial' );
			case 'none':
				if ( '1' === (string) $row['likely_scanned'] ) {
					return array( $label, __( 'None, likely scanned', 'foliosift-pdf-accessibility-scanner' ), 'no' );
				}
				return array( $label, __( 'None', 'foliosift-pdf-accessibility-scanner' ), 'no' );
			default:
				return array( $label, __( 'Unknown', 'foliosift-pdf-accessibility-scanner' ), 'unknown' );
		}
	}

	/**
	 * The analysis status as a badge, for a file whose signals were not read.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return string Escaped HTML.
	 */
	public static function status( array $row ) {
		$states = array(
			'queued'          => 'info',
			'scanning'        => 'info',
			'external'        => 'info',
			'outside_uploads' => 'info',
			'encrypted'       => 'partial',
			'too_large'       => 'partial',
			'deferred_memory' => 'partial',
		);
		$status = (string) $row['scan_status'];
		return self::badge( '', Scan_Status::status_label( $status ), isset( $states[ $status ] ) ? $states[ $status ] : 'no' );
	}

	/**
	 * Where the file is, as a short label.
	 *
	 * @param string $source Source key.
	 * @return string Escaped HTML.
	 */
	public static function source( $source ) {
		$labels = array(
			'media'           => __( 'Media Library', 'foliosift-pdf-accessibility-scanner' ),
			'linked_local'    => __( 'Linked, not in the Media Library', 'foliosift-pdf-accessibility-scanner' ),
			'outside_uploads' => __( 'Outside the uploads folder', 'foliosift-pdf-accessibility-scanner' ),
			'external'        => __( 'On another website', 'foliosift-pdf-accessibility-scanner' ),
		);
		$label  = isset( $labels[ $source ] ) ? $labels[ $source ] : (string) $source;
		return '<span class="softglaze-pdft-source">' . esc_html( $label ) . '</span>';
	}

	/**
	 * The name a file is shown under: its file name, else the last part of its address.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return string Plain text (not escaped).
	 */
	public static function file_name( array $row ) {
		if ( ! empty( $row['file_rel_path'] ) ) {
			return wp_basename( (string) $row['file_rel_path'] );
		}
		$path = wp_parse_url( (string) $row['url'], PHP_URL_PATH );
		$name = is_string( $path ) ? wp_basename( rawurldecode( $path ) ) : '';
		if ( '' !== $name ) {
			return $name;
		}
		return '' !== (string) $row['url'] ? (string) $row['url'] : __( '(no file name)', 'foliosift-pdf-accessibility-scanner' );
	}

	/**
	 * A placeholder for a value that is not set, read as words by screen readers.
	 *
	 * @param string $spoken What a screen reader says instead of the dash.
	 * @return string Escaped HTML.
	 */
	public static function none( $spoken ) {
		return '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html( $spoken ) . '</span>';
	}

	/**
	 * A stored UTC time as a date (and time) in the site's format and time zone.
	 *
	 * @param string|null $gmt       MySQL datetime in UTC.
	 * @param bool        $with_time Whether to add the time of day.
	 * @return string Plain text, '' when empty.
	 */
	public static function date_text( $gmt, $with_time = false ) {
		if ( null === $gmt || '' === (string) $gmt ) {
			return '';
		}
		$timestamp = strtotime( $gmt . ' UTC' );
		if ( false === $timestamp ) {
			return '';
		}
		$format = (string) get_option( 'date_format' );
		if ( $with_time ) {
			$format .= ' ' . (string) get_option( 'time_format' );
		}
		return wp_date( $format, $timestamp );
	}
}
