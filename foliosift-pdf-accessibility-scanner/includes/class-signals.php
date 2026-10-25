<?php
/**
 * The accessibility signals of blueprint section 5.3, read from a parsed document.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Element\ElementArray;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Element\ElementBoolean;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Element\ElementMissing;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Element\ElementNull;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Header;
use SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\PDFObject;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a parsed document into column values, and holds the rules that decide them.
 *
 * Everything read from a PDF is untrusted: strings are stripped of invalid UTF-8, run through
 * sanitize_text_field(), cut with mb_substr() to their column and escaped later, at output.
 * Nothing read here is ever used as a path, an SQL identifier or a URL.
 */
final class Signals {

	/**
	 * Non-space characters a sampled page needs to count as a page with text.
	 */
	const TEXT_PAGE_CHARACTERS = 50;

	/**
	 * Share of sampled pages with text above which the text layer is `full`.
	 */
	const FULL_SHARE = 0.8;

	/**
	 * A BCP 47-like language tag (section 5.3).
	 */
	const LANG_PATTERN = '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/';

	/**
	 * Longest language tag kept (the column holds 35 characters).
	 */
	const LANG_MAX = 35;

	/**
	 * Longest title kept.
	 */
	const TITLE_MAX = 255;

	/**
	 * Longest producer kept.
	 */
	const PRODUCER_MAX = 191;

	/**
	 * Earliest and latest year a PDF date may have; anything else is treated as invalid.
	 */
	const YEAR_MIN = 1900;

	/**
	 * Latest year a PDF date may have.
	 */
	const YEAR_MAX = 2199;

	/**
	 * The signal columns this class fills, all NULL when nothing could be read.
	 */
	const COLUMNS = array(
		'has_struct_tree',
		'is_marked',
		'is_tagged',
		'title',
		'title_source',
		'display_doc_title',
		'lang',
		'text_layer',
		'text_sample_chars',
		'likely_scanned',
		'page_count',
		'has_forms',
		'pdfua_part',
		'pdf_created_gmt',
		'pdf_modified_gmt',
		'producer',
	);

	/**
	 * Every signal column set to NULL.
	 *
	 * @return array<string, null>
	 */
	public static function empty_columns() {
		return array_fill_keys( self::COLUMNS, null );
	}

	/**
	 * Reads every signal of a parsed document.
	 *
	 * @param \SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Document $document     Parsed document.
	 * @param int                                                   $sample_pages Pages read for the text layer.
	 * @return array{columns: array<string, mixed>, notes: string[]}
	 */
	public static function from_document( $document, $sample_pages ) {
		$columns = self::empty_columns();
		$notes   = array();

		$catalogs = $document->getObjectsByType( 'Catalog' );
		$catalog  = empty( $catalogs ) ? null : reset( $catalogs );

		$has_struct = null !== $catalog && self::present( $catalog->get( 'StructTreeRoot' ) );
		$is_marked  = null !== $catalog && self::flag( $catalog->get( 'MarkInfo' ), 'Marked' );

		$columns['has_struct_tree']   = $has_struct ? 1 : 0;
		$columns['is_marked']         = $is_marked ? 1 : 0;
		$columns['is_tagged']         = self::tagged_summary( $has_struct, $is_marked );
		$columns['display_doc_title'] = null !== $catalog && self::flag( $catalog->get( 'ViewerPreferences' ), 'DisplayDocTitle' ) ? 1 : 0;
		$columns['has_forms']         = null !== $catalog && self::has_fields( $catalog->get( 'AcroForm' ) ) ? 1 : 0;

		if ( null !== $catalog && self::present( $catalog->get( 'Lang' ) ) ) {
			list( $lang, $note ) = self::language( $catalog->get( 'Lang' )->getContent() );
			$columns['lang']     = $lang;
			if ( null !== $note ) {
				$notes[] = $note;
			}
		}

		$details = $document->getDetails();
		$details = is_array( $details ) ? $details : array();

		$title = self::clean_string( self::detail( $details, 'Title' ), self::TITLE_MAX );
		if ( null !== $title ) {
			$columns['title']        = $title;
			$columns['title_source'] = 'info';
		} else {
			$title = self::clean_string( self::detail( $details, 'dc:title' ), self::TITLE_MAX );
			if ( null !== $title ) {
				$columns['title']        = $title;
				$columns['title_source'] = 'xmp';
			}
		}

		$columns['producer']   = self::clean_string( self::detail( $details, 'Producer' ), self::PRODUCER_MAX );
		$columns['pdfua_part'] = self::pdfua_part( self::detail( $details, 'pdfuaid:part' ) );

		$created  = self::date_gmt( self::detail( $details, 'CreationDate' ) );
		$modified = self::date_gmt( self::detail( $details, 'ModDate' ) );

		$columns['pdf_created_gmt']  = null !== $created ? $created : self::date_gmt( self::detail( $details, 'xmp:createdate' ) );
		$columns['pdf_modified_gmt'] = null !== $modified ? $modified : self::date_gmt( self::detail( $details, 'xmp:modifydate' ) );

		// getPages() follows /Kids with cycle detection (smalot 2.13.1); a damaged page tree throws.
		try {
			$pages = $document->getPages();
		} catch ( \Throwable $e ) {
			$pages = null;
		}
		if ( is_array( $pages ) ) {
			$columns['page_count'] = count( $pages );
		} else {
			$declared              = isset( $details['Pages'] ) && is_numeric( $details['Pages'] ) ? (int) $details['Pages'] : 0;
			$columns['page_count'] = $declared > 0 ? $declared : null;
			$pages                 = array();
		}

		$sample = self::sample_pages( $pages, $sample_pages );
		if ( $sample['error'] ) {
			$notes[] = 'page_text_error';
		}
		$columns['text_layer']        = self::text_layer( $sample['counts'] );
		$columns['text_sample_chars'] = empty( $sample['counts'] ) ? null : $sample['chars'];
		if ( null !== $columns['text_layer'] ) {
			$columns['likely_scanned'] = self::likely_scanned( $columns['text_layer'], self::has_images( $document, array_slice( $pages, 0, max( 1, (int) $sample_pages ) ) ) );
		}

		return array(
			'columns' => $columns,
			'notes'   => array_values( array_unique( $notes ) ),
		);
	}

	/**
	 * Non-space characters on each of the first $sample pages. Each page is read in its own
	 * try/catch, so one page the parser cannot read does not stop the others.
	 *
	 * @param array $pages  Page objects (anything with getText()).
	 * @param int   $sample How many pages to read.
	 * @return array{counts: int[], chars: int, error: bool}
	 */
	public static function sample_pages( array $pages, $sample ) {
		$counts = array();
		$error  = false;
		foreach ( array_slice( array_values( $pages ), 0, max( 1, (int) $sample ) ) as $page ) {
			$count = 0;
			if ( is_object( $page ) && method_exists( $page, 'getText' ) ) {
				try {
					$count = self::count_characters( $page->getText() );
				} catch ( \Throwable $e ) {
					$error = true;
					// Page::getText() empties this stack only when it returns; a stale stack would make later pages skip objects.
					PDFObject::$recursionStack = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the bundled parser's own public static property.
				}
			}
			$counts[] = $count;
		}

		return array(
			'counts' => $counts,
			'chars'  => array_sum( $counts ),
			'error'  => $error,
		);
	}

	/**
	 * Text layer from the per-page counts: `full` when at least 80 % of the sampled pages have 50
	 * or more characters, `none` when no sampled page has any character, `partial` otherwise.
	 *
	 * @param int[] $counts Characters per sampled page.
	 * @return string|null Null when no page was sampled.
	 */
	public static function text_layer( array $counts ) {
		if ( empty( $counts ) ) {
			return null;
		}
		$with_text = 0;
		foreach ( $counts as $count ) {
			if ( $count >= self::TEXT_PAGE_CHARACTERS ) {
				++$with_text;
			}
		}
		if ( $with_text >= self::FULL_SHARE * count( $counts ) ) {
			return 'full';
		}
		return 0 === array_sum( $counts ) ? 'none' : 'partial';
	}

	/**
	 * Tagged summary: 1 with both the structure tree and the Marked flag, 2 (partly) with one of
	 * them, 0 with neither.
	 *
	 * @param bool $has_struct_tree Catalog has /StructTreeRoot.
	 * @param bool $is_marked       /MarkInfo /Marked is true.
	 * @return int
	 */
	public static function tagged_summary( $has_struct_tree, $is_marked ) {
		if ( $has_struct_tree && $is_marked ) {
			return 1;
		}
		return $has_struct_tree || $is_marked ? 2 : 0;
	}

	/**
	 * Likely scanned: no text layer at all, and image objects present.
	 *
	 * @param string $text_layer `full`, `partial` or `none`.
	 * @param bool   $has_images Whether the document has image objects.
	 * @return int
	 */
	public static function likely_scanned( $text_layer, $has_images ) {
		return 'none' === $text_layer && $has_images ? 1 : 0;
	}

	/**
	 * A string from a PDF, made safe to store: invalid UTF-8 removed, sanitize_text_field(),
	 * cut to $max characters. Empty becomes NULL.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Longest kept, in characters.
	 * @return string|null
	 */
	public static function clean_string( $value, $max ) {
		$value = self::first_string( $value );
		if ( null === $value ) {
			return null;
		}
		$value = self::utf16_to_utf8( $value );
		$value = sanitize_text_field( wp_check_invalid_utf8( $value, true ) );
		$value = trim( mb_substr( $value, 0, (int) $max, 'UTF-8' ) );

		return '' === $value ? null : $value;
	}

	/**
	 * Document language: trimmed, at most 35 characters, a BCP 47-like tag. A rejected value is
	 * stored as NULL and its reason is returned as a note code.
	 *
	 * @param mixed $value Raw /Lang value.
	 * @return array{0: string|null, 1: string|null} The tag and the note code.
	 */
	public static function language( $value ) {
		$value = self::first_string( $value );
		if ( null === $value ) {
			return array( null, null );
		}
		$value = trim( self::utf16_to_utf8( $value ), " \t\n\r\0\x0B" );
		if ( '' === $value ) {
			return array( null, null );
		}
		if ( strlen( $value ) > self::LANG_MAX ) {
			return array( null, 'lang_too_long' );
		}
		if ( 1 !== preg_match( self::LANG_PATTERN, $value ) ) {
			return array( null, 'lang_invalid' );
		}
		return array( $value, null );
	}

	/**
	 * A PDF date (`D:YYYYMMDDHHmmSSOHH'mm'`) or an ISO 8601 date (as smalot formats Info dates
	 * and as XMP stores them) in UTC, MySQL format. Invalid dates, and years outside 1900-2199,
	 * become NULL.
	 *
	 * @param mixed $value Raw date.
	 * @return string|null
	 */
	public static function date_gmt( $value ) {
		$value = self::first_string( $value );
		if ( null === $value ) {
			return null;
		}
		$value = trim( $value );

		$pdf = '/^D:(\d{4})(\d{2})?(\d{2})?(\d{2})?(\d{2})?(\d{2})?(?:(Z)|([+\-])(\d{2})\'?(?:(\d{2})\'?)?)?$/';
		$iso = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?)?(?:(Z)|([+\-])(\d{2}):?(\d{2})?)?$/';
		if ( 1 !== preg_match( $pdf, $value, $m ) && 1 !== preg_match( $iso, $value, $m ) ) {
			return null;
		}

		$year   = (int) $m[1];
		$month  = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 1;
		$day    = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : 1;
		$hour   = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0;
		$minute = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : 0;
		$second = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
		if ( $year < self::YEAR_MIN || $year > self::YEAR_MAX || ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return null;
		}

		$offset = 0;
		if ( isset( $m[8] ) && '' !== $m[8] ) {
			$offset_hours   = (int) $m[9];
			$offset_minutes = isset( $m[10] ) && '' !== $m[10] ? (int) $m[10] : 0;
			if ( $offset_hours > 23 || $offset_minutes > 59 ) {
				return null;
			}
			$offset = ( '-' === $m[8] ? -1 : 1 ) * ( $offset_hours * HOUR_IN_SECONDS + $offset_minutes * MINUTE_IN_SECONDS );
		}

		return gmdate( 'Y-m-d H:i:s', gmmktime( $hour, $minute, $second, $month, $day, $year ) - $offset );
	}

	/**
	 * The PDF/UA part claimed in XMP (`pdfuaid:part`), when it is a plain number from 1 to 99.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	public static function pdfua_part( $value ) {
		$value = self::first_string( $value );
		if ( null === $value ) {
			return null;
		}
		$value = trim( $value );
		return 1 === preg_match( '/^[1-9][0-9]?$/', $value ) ? $value : null;
	}

	/**
	 * Non-space characters in a text, after invalid UTF-8 is removed. Control and format
	 * characters do not count.
	 *
	 * @param mixed $text Text from the parser.
	 * @return int
	 */
	public static function count_characters( $text ) {
		$text = wp_check_invalid_utf8( (string) $text, true );
		if ( '' === $text ) {
			return 0;
		}
		$count = preg_match_all( '/[^\s\p{Z}\p{Cc}\p{Cf}]/u', $text );
		return false === $count ? 0 : (int) $count;
	}

	/**
	 * Whether a catalog entry exists and is not null.
	 *
	 * @param mixed $element Value from PDFObject::get().
	 * @return bool
	 */
	private static function present( $element ) {
		return is_object( $element ) && ! ( $element instanceof ElementMissing ) && ! ( $element instanceof ElementNull );
	}

	/**
	 * Whether a dictionary (inline or indirect) has a boolean entry set to true.
	 *
	 * @param mixed  $dictionary Value from PDFObject::get().
	 * @param string $key        Entry name.
	 * @return bool
	 */
	private static function flag( $dictionary, $key ) {
		if ( ! self::present( $dictionary ) || ! ( $dictionary instanceof Header || $dictionary instanceof PDFObject ) ) {
			return false;
		}
		$value = $dictionary->get( $key );
		return $value instanceof ElementBoolean && true === $value->getContent();
	}

	/**
	 * Whether /AcroForm has a non-empty /Fields array (inline or indirect).
	 *
	 * @param mixed $acroform Value of the catalog's /AcroForm.
	 * @return bool
	 */
	private static function has_fields( $acroform ) {
		if ( ! self::present( $acroform ) || ! ( $acroform instanceof Header || $acroform instanceof PDFObject ) ) {
			return false;
		}
		$fields = $acroform->get( 'Fields' );
		if ( $fields instanceof ElementArray ) {
			return count( $fields->getRawContent() ) > 0;
		}
		if ( $fields instanceof PDFObject ) {
			return count( $fields->getHeader()->getElements() ) > 0;
		}
		if ( $fields instanceof Header ) {
			return count( $fields->getElements() ) > 0;
		}
		return false;
	}

	/**
	 * Whether the document has image objects: by type, or among the sampled pages' XObjects
	 * (/Type is optional on an image XObject).
	 *
	 * @param \SoftGlaze\PdfTriage\Vendor\Smalot\PdfParser\Document $document Parsed document.
	 * @param array                                                 $pages    Sampled pages.
	 * @return bool
	 */
	private static function has_images( $document, array $pages ) {
		if ( ! empty( $document->getObjectsByType( 'XObject', 'Image' ) ) ) {
			return true;
		}
		foreach ( $pages as $page ) {
			if ( ! is_object( $page ) || ! method_exists( $page, 'getXObjects' ) ) {
				continue;
			}
			try {
				foreach ( $page->getXObjects() as $xobject ) {
					if ( $xobject instanceof PDFObject && 'Image' === (string) $xobject->get( 'Subtype' ) ) {
						return true;
					}
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return false;
	}

	/**
	 * One key of the details array.
	 *
	 * @param array<string, mixed> $details From Document::getDetails().
	 * @param string               $key     Key.
	 * @return mixed
	 */
	private static function detail( array $details, $key ) {
		return array_key_exists( $key, $details ) ? $details[ $key ] : null;
	}

	/**
	 * A scalar as a string, or the first string inside an array (XMP lists, indirect objects).
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function first_string( $value ) {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$found = self::first_string( is_array( $item ) ? null : $item );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * A PDF text string written as UTF-16BE with its byte order mark, as UTF-8.
	 *
	 * @param string $value Raw string.
	 * @return string
	 */
	private static function utf16_to_utf8( $value ) {
		if ( 0 === strncmp( $value, "\xFE\xFF", 2 ) ) {
			$converted = mb_convert_encoding( substr( $value, 2 ), 'UTF-8', 'UTF-16BE' );
			return is_string( $converted ) ? $converted : '';
		}
		return $value;
	}
}
