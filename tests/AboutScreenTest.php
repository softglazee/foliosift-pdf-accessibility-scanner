<?php
/**
 * The About tab: what the plugin does and does not do, the
 * bundled libraries read from licenses/third-party-notices.txt, and the rule sources as links only.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\About_Screen;
use SoftGlaze\PdfTriage\Admin\Menu;
use SoftGlaze\PdfTriage\Admin\Overview_Screen;

/**
 * The tab's markup, its escaping and its links.
 */
class AboutScreenTest extends WP_UnitTestCase {

	/**
	 * An administrator, and the About tab requested.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		$_GET             = array(
			'page' => 'softglaze-pdft',
			'tab'  => 'about',
		);
	}

	/**
	 * Request globals back.
	 */
	public function tear_down() {
		$_GET = array();
		unset( $GLOBALS['title'] );
		parent::tear_down();
	}

	/**
	 * The tab's markup.
	 *
	 * @return string
	 */
	private static function render() {
		ob_start();
		( new About_Screen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * An XPath over some markup.
	 *
	 * @param string $html Markup.
	 * @return DOMXPath
	 */
	private static function xpath( $html ) {
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $dom );
	}

	/**
	 * About is the last tab, and the URL value `about` selects it.
	 */
	public function test_about_is_a_tab() {
		$this->assertSame( array( 'overview', 'documents', 'settings', 'export', 'about' ), array_keys( Menu::TABS ) );
		$this->assertSame( 'about', Menu::current_tab() );

		ob_start();
		Menu::render_tabs( 'about' );
		$xpath = self::xpath( (string) ob_get_clean() );
		$this->assertSame( 5, $xpath->query( '//nav/a' )->length );
		$current = $xpath->query( '//nav/a[@aria-current="page"]' );
		$this->assertSame( 1, $current->length );
		$this->assertSame( 'About', trim( $current->item( 0 )->textContent ) );
	}

	/**
	 * One h1, the tab's sections, the libraries and licences from the notices file,
	 * the not-legal-advice footer, no script or style printed.
	 */
	public function test_about_tab_markup() {
		$html  = self::render();
		$xpath = self::xpath( $html );

		$this->assertSame( 1, $xpath->query( '//h1' )->length );
		$this->assertSame( 1, $xpath->query( '//nav//a[@aria-current="page" and normalize-space(.)="About"]' )->length );
		$headings = array();
		foreach ( $xpath->query( '//h2' ) as $h2 ) {
			$headings[] = trim( $h2->textContent );
		}
		$this->assertSame( array( 'What Foliosift does', 'What Foliosift does not do', 'Bundled libraries', 'Where the rule text comes from' ), $headings );

		$text = $xpath->query( '//div' )->item( 0 )->textContent;
		// The versions shown must be the ones composer.lock installs, so a library update that
		// forgets the notices file fails here.
		$lock     = json_decode( (string) file_get_contents( SOFTGLAZE_PDFT_DIR . 'composer.lock' ), true );
		$versions = array();
		foreach ( $lock['packages'] as $package ) {
			$versions[ $package['name'] ] = ltrim( $package['version'], 'v' );
		}
		$this->assertSame( '2.13.1', $versions['smalot/pdfparser'] );
		$this->assertStringContainsString( 'smalot/pdfparser ' . $versions['smalot/pdfparser'], $text );
		$this->assertStringContainsString( 'LGPL-3.0', $text );
		$this->assertStringContainsString( 'symfony/polyfill-mbstring ' . $versions['symfony/polyfill-mbstring'], $text );
		$this->assertStringContainsString( 'MIT', $text );
		$this->assertStringContainsString( 'Composer autoloader files', $text );
		$this->assertStringContainsString( 'It is not legal advice', $text );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<style', $html );
		$this->assertStringNotContainsString( ' style=', $html );
	}

	/**
	 * The notices are read from the shipped file, parsed into blocks, and printed as text.
	 */
	public function test_notices_text_is_escaped() {
		$blocks = About_Screen::parse_notices( "Title line\n\nlib/<script>alert(1)</script> 1.0\nLicence: <b>MIT</b> & more\n\nOne line block" );
		$this->assertSame(
			array(
				array( 'lib/<script>alert(1)</script> 1.0', 'Licence: <b>MIT</b> & more' ),
				array( 'One line block' ),
			),
			$blocks
		);

		ob_start();
		About_Screen::render_notices( $blocks );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'lib/&lt;script&gt;alert(1)&lt;/script&gt; 1.0', $html );
		$this->assertStringContainsString( 'Licence: &lt;b&gt;MIT&lt;/b&gt; &amp; more', $html );

		$shipped = About_Screen::notice_blocks();
		$this->assertGreaterThanOrEqual( 3, count( $shipped ) );
		$this->assertSame( 'smalot/pdfparser 2.13.1', $shipped[1][0] );
	}

	/**
	 * The rule sources are plain links to the official pages; rendering requests nothing, and the
	 * markup loads nothing from another host.
	 */
	public function test_rule_sources_are_links_only() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return $pre;
			}
		);

		$html  = self::render();
		$xpath = self::xpath( $html );
		$this->assertSame( 0, $requests, 'No HTTP request while the tab is built.' );

		$hosts = array();
		foreach ( $xpath->query( '//a[starts-with(@href, "http")]' ) as $link ) {
			$host = wp_parse_url( $link->getAttribute( 'href' ), PHP_URL_HOST );
			if ( wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) {
				$hosts[] = $host;
				$this->assertStringStartsWith( 'https://', $link->getAttribute( 'href' ) );
			}
		}
		$hosts = array_values( array_unique( $hosts ) );
		sort( $hosts );
		$this->assertSame( array( 'www.ada.gov', 'www.ecfr.gov', 'www.w3.org' ), $hosts );

		foreach ( array( 'section-35.104', 'section-35.200', 'section-35.201', 'subpart-H' ) as $part ) {
			$this->assertGreaterThan( 0, $xpath->query( '//a[contains(@href, "https://www.ecfr.gov/current/title-28/chapter-I/part-35/' . $part . '")]' )->length, $part );
		}
		$this->assertSame( 0, $xpath->query( '//*[@src]' )->length, 'Nothing is embedded.' );
		$this->assertSame( 0, $xpath->query( '//link|//iframe|//img' )->length );
	}

	/**
	 * The bundled-library credits moved from Overview to About.
	 */
	public function test_overview_no_longer_prints_the_credits() {
		$_GET = array( 'page' => 'softglaze-pdft' );
		ob_start();
		( new Overview_Screen() )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Bundled libraries', $html );
		$this->assertStringNotContainsString( 'smalot/pdfparser', $html );
	}

	/**
	 * Without the plugin capability the tab is not shown.
	 */
	public function test_capability_is_required() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( WPDieException::class );
		( new About_Screen() )->render();
	}
}
