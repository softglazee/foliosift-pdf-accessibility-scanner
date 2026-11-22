<?php
/**
 * The wording policy in every string of the plugin and on every screen.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\About_Screen;
use SoftGlaze\PdfTriage\Admin\Bulk_Screen;
use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Admin\Documents_Screen;
use SoftGlaze\PdfTriage\Admin\Export_Screen;
use SoftGlaze\PdfTriage\Admin\Overview_Screen;
use SoftGlaze\PdfTriage\Admin\Settings_Screen;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Suggestions;
use SoftGlaze\PdfTriage\Workflow;

/**
 * Zero hard-fail claim words in PHP and JS strings, and the not-legal-advice label above every
 * block of quoted rule text and every exception checklist.
 */
class WordingTest extends WP_UnitTestCase {

	/**
	 * The hard-fail pattern of the release wording check, as PCRE.
	 */
	const HARD_FAIL = '/\b(compliant|compliance[- ]ready|ADA[- ]compliant|WCAG[- ]compliant|PDF\/UA[- ]compliant|certif(y|ied|ication)|guarantee[sd]?|lawsuit|avoid (fines|penalties|being sued)|100 ?%|fully accessible|meet(s|ing)? the deadline|before the deadline|deadline[- ]ready|beat the deadline|in time for the deadline)\b/i';

	/**
	 * The one permitted use of "compliant": the required negation, filtered out by the same check.
	 */
	const NEGATION = '/(does|do|will) not make (any |your )?(document|documents|website|site|pdf|pdfs)[^.]*compliant/i';

	/**
	 * Words the wording policy adds to the check: "passes", and "exempt" without "probably".
	 */
	const ALSO_NEVER = array(
		'/\bpasses\b/i',
		'/(?<!probably )\bexempt\b/i',
		// The section 6 pattern ends "100 ?%" with \b, which needs a letter after the sign; "100% accessible" slips through it.
		'/\b100 ?%/',
	);

	/**
	 * Document IDs by suggestion.
	 *
	 * @var array<string, int>
	 */
	private $ids = array();

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $globals_before = array();

	/**
	 * Rows with each suggestion under the "50,000 or more" profile.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'    => $_GET,
			'server' => $_SERVER,
		);
		_set_cron_array( array() );
		update_option( 'timezone_string', 'America/Chicago' );
		delete_option( 'softglaze_pdft_settings' );
		update_option( Settings::OPTION, array( 'rule_profile' => 'us_title2_large' ) );
		delete_option( 'softglaze_pdft_scan_state' );
		_set_cron_array( array() );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$rows       = array(
			'fix'               => array( 'answer_in_use' => 'yes' ),
			'probably_exempt'   => array( 'answer_in_use' => 'no' ),
			'archive_candidate' => array(
				'answer_in_use'         => 'unsure',
				'answer_reference_only' => 'yes',
				'answer_unaltered'      => 'yes',
			),
			'needs_answers'     => array(),
		);
		$repository = new Repository();
		foreach ( $rows as $name => $answers ) {
			$this->ids[ $name ] = $repository->upsert(
				array(
					'url_hash'       => sha1( 'wording-test:' . $name ),
					'url'            => 'http://example.org/wp-content/uploads/2019/03/' . $name . '.pdf',
					'source'         => 'media',
					'scan_status'    => 'analysed',
					'file_rel_path'  => '2019/03/' . $name . '.pdf',
					'uploaded_gmt'   => '2019-03-01 15:00:00',
					'first_seen_gmt' => '2026-11-01 05:00:00',
					'usage_active'   => 1,
					'usage_total'    => 1,
					'is_tagged'      => 0,
					'text_layer'     => 'full',
				) + $answers
			);
		}
		( new Suggestions() )->recompute( array_values( $this->ids ) );
		foreach ( $this->ids as $expected => $id ) {
			$this->assertSame( $expected, $repository->get( $id )['suggestion'] );
		}
		( new Workflow() )->add_note( $this->ids['fix'], 'Sent to the vendor.', $admin );

		$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php?page=softglaze-pdft';
		$_SERVER['HTTP_HOST']   = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'example.org';
		set_current_screen( 'media_page_softglaze-pdft' );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
	}

	/**
	 * Restores the request globals and the screen.
	 */
	public function tear_down() {
		$_GET    = $this->globals_before['get'];
		$_SERVER = $this->globals_before['server'];
		unset( $GLOBALS['title'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * The plugin's own PHP files (not the bundled library).
	 *
	 * @return string[]
	 */
	private static function php_files() {
		$root  = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner';
		$files = array( $root . '/foliosift-pdf-accessibility-scanner.php', $root . '/uninstall.php' );
		$tree  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $tree as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		return $files;
	}

	/**
	 * The strings of a PHP file: quoted literals, the text parts of interpolated strings and inline HTML.
	 *
	 * @param string $file Path.
	 * @return array<int, array{0: int, 1: string}> Line and text.
	 */
	private static function php_strings( $file ) {
		$strings = array();
		foreach ( token_get_all( (string) file_get_contents( $file ) ) as $token ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads the plugin source.
			if ( is_array( $token ) && in_array( $token[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ), true ) ) {
				$strings[] = array( $token[2], $token[1] );
			}
		}
		return $strings;
	}

	/**
	 * The string literals of a JS file, comments removed first.
	 *
	 * @param string $file Path.
	 * @return string[]
	 */
	private static function js_strings( $file ) {
		$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads the plugin source.
		$code = preg_replace( '#/\*.*?\*/#s', '', $code );
		$code = preg_replace( '#(^|[^:"\'\\\\])//[^\n]*#', '$1', $code );
		preg_match_all( '/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`/s', $code, $m );
		return $m[0];
	}

	/**
	 * Words of the policy found in one string, after the required negation is taken out.
	 *
	 * @param string $text String.
	 * @return string[]
	 */
	private static function violations( $text ) {
		$text = preg_replace( self::NEGATION, ' ', $text );
		$hits = array();
		if ( preg_match( self::HARD_FAIL, $text, $m ) ) {
			$hits[] = $m[0];
		}
		foreach ( self::ALSO_NEVER as $pattern ) {
			if ( preg_match( $pattern, $text, $m ) ) {
				$hits[] = $m[0];
			}
		}
		return $hits;
	}

	/**
	 * The pattern works: it catches the words, and the negation filter keeps only the footer's.
	 */
	public function test_the_patterns_catch_what_they_should() {
		foreach ( array( 'Makes your PDFs ADA compliant', 'WCAG-compliant files', 'Certified accessible', 'Guaranteed', '100% accessible', 'Fully accessible PDFs', 'Meet the deadline', 'before the deadline', 'Avoid fines', 'This file is exempt.', 'It passes every check.' ) as $bad ) {
			$this->assertNotSame( array(), self::violations( $bad ), $bad );
		}
		foreach ( array( 'It is not legal advice, and it does not make any document or website compliant with any law or standard.', 'Probably exempt (preexisting conventional electronic document)', 'probably_exempt', 'may qualify for the exception', 'compliance date' ) as $good ) {
			$this->assertSame( array(), self::violations( $good ), $good );
		}
	}

	/**
	 * Zero hard-fail words in any PHP or JS string of the plugin (vendor-prefixed excluded).
	 */
	public function test_no_claim_words_in_php_or_js_strings() {
		$hits    = array();
		$checked = 0;
		foreach ( self::php_files() as $file ) {
			foreach ( self::php_strings( $file ) as $string ) {
				++$checked;
				foreach ( self::violations( $string[1] ) as $word ) {
					$hits[] = basename( $file ) . ':' . $string[0] . ' "' . $word . '"';
				}
			}
		}
		$js = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner/assets/js/admin.js';
		foreach ( self::js_strings( $js ) as $string ) {
			++$checked;
			foreach ( self::violations( $string ) as $word ) {
				$hits[] = 'admin.js "' . $word . '"';
			}
		}
		$this->assertGreaterThan( 1000, $checked, 'The scan read the strings.' );
		$this->assertSame( array(), $hits );
	}

	/**
	 * Every screen, as printed for the current request.
	 *
	 * @return array<string, string> Name => markup.
	 */
	private function screens() {
		$screens = array();

		$_GET = array( 'page' => 'softglaze-pdft' );
		ob_start();
		( new Overview_Screen() )->render();
		$screens['overview'] = (string) ob_get_clean();

		$_GET      = array(
			'page' => 'softglaze-pdft',
			'tab'  => 'documents',
		);
		$documents = new Documents_Screen();
		$documents->load();
		ob_start();
		$documents->render();
		$screens['documents'] = (string) ob_get_clean();

		$_GET     = array(
			'page' => 'softglaze-pdft',
			'tab'  => 'settings',
		);
		$settings = new Settings_Screen();
		$settings->register_fields();
		ob_start();
		$settings->render();
		$screens['settings'] = (string) ob_get_clean();

		$_GET = array(
			'page'     => 'softglaze-pdft',
			'tab'      => 'export',
			'decision' => 'fix',
		);
		ob_start();
		( new Export_Screen() )->render();
		$screens['export'] = (string) ob_get_clean();

		$_GET = array(
			'page' => 'softglaze-pdft',
			'tab'  => 'about',
		);
		ob_start();
		( new About_Screen() )->render();
		$screens['about'] = (string) ob_get_clean();

		foreach ( $this->ids as $name => $id ) {
			foreach ( array( '', 'suggestion' ) as $prefill ) {
				$_GET = array(
					'page'    => 'softglaze-pdft',
					'view'    => 'document',
					'id'      => (string) $id,
					'prefill' => $prefill,
				);
				ob_start();
				( new Document_Screen() )->render( $id );
				$screens[ 'detail ' . $name . ( '' === $prefill ? '' : ' prefilled' ) ] = (string) ob_get_clean();
			}
		}

		foreach ( array( 'set_decision', 'set_status', 'set_answers', 'assign' ) as $kind ) {
			$_GET = array(
				'page'      => 'softglaze-pdft',
				'tab'       => 'documents',
				'view'      => 'bulk',
				'bulk'      => $kind,
				'documents' => implode( ',', $this->ids ),
			);
			ob_start();
			( new Bulk_Screen() )->render();
			$screens[ 'bulk ' . $kind ] = (string) ob_get_clean();
		}

		return $screens;
	}

	/**
	 * A DOM of a screen's markup.
	 *
	 * @param string $html Markup.
	 * @return DOMXPath
	 */
	private static function xpath( $html ) {
		$dom = new DOMDocument();
		// libxml 2.9 does not know HTML5 elements; its notices are not collected at all, because php-wasm 7.4 crashes when it frees a collected error list.
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $dom );
	}

	/**
	 * XPath test for an element with one class.
	 *
	 * @param string $class Class name.
	 * @return string
	 */
	private static function has_class( $class ) {
		return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
	}

	/**
	 * Every screen that prints quoted rule text prints the label, and the label is the first thing
	 * in every block of quoted text and in every checklist.
	 */
	public function test_every_screen_with_quoted_rule_text_prints_the_label() {
		$label  = Rule_Profiles::not_legal_advice_label();
		$quoted = array();
		foreach ( Rule_Profiles::quotes() as $quote ) {
			foreach ( $quote['paragraphs'] as $paragraph ) {
				$quoted[] = esc_html( mb_substr( $paragraph, 0, 40 ) );
			}
		}

		$with_quotes = array();
		foreach ( $this->screens() as $name => $html ) {
			$prints_quote = false;
			foreach ( $quoted as $start ) {
				if ( false !== strpos( $html, $start ) ) {
					$prints_quote = true;
				}
			}
			$xpath  = self::xpath( $html );
			$blocks = $xpath->query( '//blockquote' );
			$tables = $xpath->query( '//table[' . self::has_class( 'softglaze-pdft-checklist-table' ) . ']' );
			if ( ! $prints_quote && 0 === $blocks->length && 0 === $tables->length ) {
				continue;
			}
			$with_quotes[] = $name;
			$this->assertStringContainsString( esc_html( $label ), $html, $name );

			foreach ( $blocks as $block ) {
				$holder = $xpath->query( 'ancestor::*[' . self::has_class( 'softglaze-pdft-quoted' ) . ' or ' . self::has_class( 'softglaze-pdft-exception-checklist' ) . '][1]', $block )->item( 0 );
				$this->assertNotNull( $holder, $name . ': a quote outside a labelled block' );
				$first = $xpath->query( '*[1]', $holder )->item( 0 );
				$this->assertSame( $label, trim( $first->textContent ), $name . ': the label comes first' );
				$this->assertStringContainsString( 'softglaze-pdft-legal-label', $first->getAttribute( 'class' ), $name );
			}
			foreach ( $tables as $table ) {
				$holder = $xpath->query( 'ancestor::*[' . self::has_class( 'softglaze-pdft-exception-checklist' ) . '][1]', $table )->item( 0 );
				$this->assertNotNull( $holder, $name . ': a checklist outside its labelled block' );
				$this->assertSame( $label, trim( $xpath->query( '*[1]', $holder )->item( 0 )->textContent ), $name . ': checklist label' );
			}
		}

		$this->assertContains( 'settings', $with_quotes, 'Settings quotes the dates and the exceptions.' );
		foreach ( array_keys( $this->ids ) as $name ) {
			$this->assertContains( 'detail ' . $name, $with_quotes, 'The detail screen shows both checklists.' );
		}
	}

	/**
	 * The quoted text on the detail and Settings screens equals reference sections 2.1 to 2.3 byte
	 * for byte, and every screen spells out the law before it writes "ADA".
	 */
	public function test_quoted_text_on_screen_equals_the_blueprint() {
		$text  = (string) file_get_contents( dirname( __DIR__ ) . '/tests/data/reference-text.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads a local file.
		$start = strpos( $text, '### §2.1 ' );
		$part  = substr( $text, $start, strpos( $text, '### §2.4 ' ) - $start );
		$want  = array();
		$block = array();
		foreach ( explode( "\n", $part ) as $line ) {
			if ( 0 === strpos( $line, '>' ) ) {
				$body = ltrim( substr( $line, 1 ), ' ' );
				if ( '' !== $body ) {
					$block[] = str_replace( '*', '', $body );
				}
			} elseif ( array() !== $block ) {
				$want[] = $block;
				$block  = array();
			}
		}
		$by_id = array_combine( array_keys( Rule_Profiles::quotes() ), $want );

		$screens = $this->screens();
		foreach ( array( 'detail fix', 'detail probably_exempt', 'settings' ) as $name ) {
			$xpath = self::xpath( $screens[ $name ] );
			$seen  = array();
			foreach ( $xpath->query( '//blockquote' ) as $quote ) {
				$id         = $quote->getAttribute( 'data-softglaze-pdft-quote' );
				$paragraphs = array();
				foreach ( $xpath->query( './/p', $quote ) as $p ) {
					$paragraphs[] = $p->textContent;
				}
				$this->assertArrayHasKey( $id, $by_id, $name );
				$this->assertSame( $by_id[ $id ], $paragraphs, $name . ' ' . $id );
				foreach ( $paragraphs as $i => $paragraph ) {
					$this->assertSame( bin2hex( $by_id[ $id ][ $i ] ), bin2hex( $paragraph ), $name . ' ' . $id . ' paragraph ' . ( $i + 1 ) );
				}
				$seen[] = $id;
			}
			$expected = 'settings' === $name ? array_keys( Rule_Profiles::quotes() ) : array( '35.201(b)', '35.104-conventional', '35.201(a)', '35.104-archived' );
			$this->assertSame( $expected, $seen, $name );
		}

		foreach ( $screens as $name => $html ) {
			$plain = html_entity_decode( wp_strip_all_tags( $html ) );
			preg_match_all( '/\bADA\b(?!\.gov)/', $plain, $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[0] as $match ) {
				$lead = 'Americans with Disabilities Act (';
				$this->assertSame( $lead, substr( $plain, max( 0, $match[1] - strlen( $lead ) ), strlen( $lead ) ), $name . ': "ADA" without the name of the law before it' );
			}
		}
	}
}
