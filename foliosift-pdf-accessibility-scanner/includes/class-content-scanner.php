<?php
/**
 * Finds links to PDF files in a string.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the URLs of a field (post content, block widget, menu link, custom field) and maps each
 * to a document through Url_Mapper. Nothing is fetched.
 *
 * Three passes: the tag processor over the tags that carry an address; a bounded pattern on the
 * first 1 MB for shortcodes, block attributes and plain text; links to attachment pages of PDFs.
 */
final class Content_Scanner {

	/**
	 * Tags read by the tag processor and the attribute that holds the address.
	 */
	const TAGS = array(
		'A'      => 'href',
		'EMBED'  => 'src',
		'OBJECT' => 'data',
		'IFRAME' => 'src',
		'SOURCE' => 'src',
	);

	/**
	 * The link pattern: an absolute, protocol-relative or root-relative URL ending in .pdf, with an
	 * optional query or fragment.
	 */
	const PATTERN = '~(?:https?:)?//[^\s"\'<>\]]+?\.pdf(?:[?#][^\s"\'<>\]]*)?|/[^\s"\'<>\]]+?\.pdf(?:[?#][^\s"\'<>\]]*)?~i';

	/**
	 * Bytes of a field the pattern reads at most.
	 */
	const MAX_PATTERN_BYTES = 1048576;

	/**
	 * Characters a match of the pattern can never contain, so they bound the text it runs on.
	 */
	const SEPARATORS = " \t\n\r\f\v\"'<>]";

	/**
	 * Bytes read on each side of ".pdf" when the text around it has no separator.
	 */
	const MAX_TOKEN_BYTES = 4096;

	/**
	 * Attachment-page lookups per field; each one runs url_to_postid().
	 */
	const MAX_PAGE_LOOKUPS = 100;

	/**
	 * Most mapped URLs remembered by one scanner.
	 */
	const MAX_REMEMBERED = 2000;

	/**
	 * Most PDF links read from one field (a post's content, one custom field, one widget). Each
	 * link costs a file lookup and several queries, and drafts are read too, so without a cap one
	 * saved post could hold a batch past its time budget and fill the inventory; 500 is far above
	 * what one real page links. Twice as many addresses ending in .pdf are looked up at most, since
	 * a link is often found in two spellings (its tag and the text pattern).
	 */
	const MAX_LINKS_PER_FIELD = 500;

	/**
	 * URL mapper.
	 *
	 * @var Url_Mapper
	 */
	private $mapper;

	/**
	 * Mapped entries by URL as found, so a URL repeated on many pages is mapped once.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private $mapped = array();

	/**
	 * Sets the mapper.
	 *
	 * @param Url_Mapper|null $mapper Mapper; a new one when null.
	 */
	public function __construct( $mapper = null ) {
		$this->mapper = $mapper instanceof Url_Mapper ? $mapper : new Url_Mapper();
	}

	/**
	 * The mapper this scanner uses.
	 *
	 * @return Url_Mapper
	 */
	public function mapper() {
		return $this->mapper;
	}

	/**
	 * Every candidate URL in a field, in the order found, with where it was found: the tag name
	 * in lower case, or `text` for the pattern.
	 *
	 * @param mixed $content Field value.
	 * @return array<int, array{url: string, source: string}>
	 */
	public function urls( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return array();
		}

		$found = array();
		if ( false !== strpos( $content, '<' ) ) {
			$tags = new \WP_HTML_Tag_Processor( $content );
			while ( $tags->next_tag() ) {
				$name = $tags->get_tag();
				if ( ! is_string( $name ) || ! isset( self::TAGS[ $name ] ) ) {
					continue;
				}
				$value = $tags->get_attribute( self::TAGS[ $name ] );
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$found[] = array(
						'url'    => $value,
						'source' => strtolower( $name ),
					);
				}
			}
		}

		// JSON written by page builders escapes slashes; block attributes do not, so this changes nothing there.
		$text = str_replace( '\\/', '/', substr( $content, 0, self::MAX_PATTERN_BYTES ) );
		foreach ( self::pattern_matches( $text ) as $match ) {
			$found[] = array(
				'url'    => $match,
				'source' => 'text',
			);
		}

		return $found;
	}

	/**
	 * The documents a field links to, as Url_Mapper entries, each document once, at most
	 * MAX_LINKS_PER_FIELD of them.
	 *
	 * @param mixed $content Field value.
	 * @return array<int, array<string, mixed>>
	 */
	public function scan( $content ) {
		$entries = array();
		$seen    = array();
		$lookups = 0;
		$mapped  = array();

		foreach ( $this->urls( $content ) as $found ) {
			if ( count( $entries ) >= self::MAX_LINKS_PER_FIELD ) {
				break;
			}
			// Many spellings of one file (query strings, case) each cost a lookup, so they count too.
			if ( false !== stripos( $found['url'], '.pdf' ) && ! isset( $mapped[ $found['url'] ] ) ) {
				if ( count( $mapped ) >= 2 * self::MAX_LINKS_PER_FIELD ) {
					break;
				}
				$mapped[ $found['url'] ] = true;
			}
			$entry = $this->map( $found['url'] );
			if ( null === $entry && 'a' === $found['source'] && $lookups < self::MAX_PAGE_LOOKUPS ) {
				++$lookups;
				$attachment_id = $this->mapper->attachment_page_id( $found['url'] );
				if ( $attachment_id > 0 ) {
					$entry = $this->mapper->map_attachment( $attachment_id );
				}
			}
			if ( null === $entry ) {
				continue;
			}

			$identity = 'media' === $entry['kind'] ? 'attachment:' . $entry['attachment_id'] : $entry['url_hash'];
			if ( isset( $seen[ $identity ] ) ) {
				continue;
			}
			$seen[ $identity ] = true;
			$entries[]         = $entry;
		}

		return $entries;
	}

	/**
	 * The documents one URL points at (a menu link), through the same rules as a field.
	 *
	 * @param mixed $url URL.
	 * @return array<int, array<string, mixed>>
	 */
	public function scan_url( $url ) {
		$entry = $this->map( $url );
		if ( null === $entry ) {
			$attachment_id = $this->mapper->attachment_page_id( $url );
			$entry         = $attachment_id > 0 ? $this->mapper->map_attachment( $attachment_id ) : null;
		}
		return null === $entry ? array() : array( $entry );
	}

	/**
	 * Url_Mapper::map(), remembered per URL.
	 *
	 * @param string $url URL as found.
	 * @return array<string, mixed>|null
	 */
	private function map( $url ) {
		if ( ! is_string( $url ) ) {
			return null;
		}
		if ( array_key_exists( $url, $this->mapped ) ) {
			return $this->mapped[ $url ];
		}
		if ( count( $this->mapped ) >= self::MAX_REMEMBERED ) {
			$this->mapped = array();
		}
		$this->mapped[ $url ] = $this->mapper->map( $url );
		return $this->mapped[ $url ];
	}

	/**
	 * Matches of the link pattern.
	 *
	 * The pattern runs only on separator-bounded pieces that contain ".pdf", so a long run without
	 * it (inline image data) costs one stripos(). A match that starts inside a word
	 * (`example.org/guide.pdf`) or runs on into one (`archive.pdf.zip`) is skipped.
	 *
	 * @param string $text Text, at most MAX_PATTERN_BYTES long.
	 * @return string[]
	 */
	private static function pattern_matches( $text ) {
		$matches = array();
		$length  = strlen( $text );
		$offset  = 0;

		while ( $offset < $length ) {
			$at = stripos( $text, '.pdf', $offset );
			if ( false === $at ) {
				break;
			}

			$window = max( 0, $at - self::MAX_TOKEN_BYTES );
			$start  = $at - strcspn( strrev( substr( $text, $window, $at - $window ) ), self::SEPARATORS );
			$tail   = $at + 4 < $length ? strcspn( $text, self::SEPARATORS, $at + 4, self::MAX_TOKEN_BYTES ) : 0;
			$end    = $at + 4 + $tail;
			$token  = substr( $text, $start, $end - $start );

			if ( preg_match_all( self::PATTERN, $token, $found, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $found[0] as $match ) {
					$position = (int) $match[1];
					$after    = $position + strlen( $match[0] );
					if ( $position > 0 && self::continues_word( $token[ $position - 1 ] ) ) {
						continue;
					}
					if ( self::runs_on( $token, $after ) ) {
						continue;
					}
					$matches[] = $match[0];
				}
			}

			$offset = $end;
		}

		return $matches;
	}

	/**
	 * Whether the text goes on after a match as part of the same address (`archive.pdf.zip`,
	 * `form.pdf/page`, `form.pdf-old`); a full stop or comma that ends a sentence does not.
	 *
	 * @param string $token Text around the match.
	 * @param int    $after Offset just after the match.
	 * @return bool
	 */
	private static function runs_on( $token, $after ) {
		if ( $after >= strlen( $token ) ) {
			return false;
		}
		$next = $token[ $after ];
		if ( '.' === $next ) {
			return $after + 1 < strlen( $token ) && 1 === preg_match( '/[A-Za-z0-9]/', $token[ $after + 1 ] );
		}
		return '/' === $next || 1 === preg_match( '/[A-Za-z0-9_~%-]/', $next );
	}

	/**
	 * Whether a character belongs to a word or a path segment, so a match right after it is part
	 * of something longer.
	 *
	 * @param string $character One byte.
	 * @return bool
	 */
	private static function continues_word( $character ) {
		return 1 === preg_match( '/[A-Za-z0-9._~%-]/', $character );
	}
}
