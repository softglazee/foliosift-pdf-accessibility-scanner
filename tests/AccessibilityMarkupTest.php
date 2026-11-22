<?php
/**
 * Markup and style rules found in the accessibility audit of our own admin screens.
 *
 * - The detail view's tables (the two exception checklists and "Where it is used") sit in a
 *   focusable region named by the table caption, so a 320 px screen scrolls the table inside the
 *   region instead of the page (WCAG 1.4.10).
 * - A page title in "Where it is used" breaks between words only (it broke inside words at 375 px:
 *   `overflow-wrap: anywhere` let the column shrink to one letter).
 * - The Edit, View and Preview links there are at least 24 by 24 px (WCAG 2.2, 2.5.8).
 * - Grid columns with a minimum wider than a 320 px screen can shrink to the screen.
 * - The empty Documents list's link to the Overview is underlined, not marked by colour alone.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Suggestions;
use SoftGlaze\PdfTriage\Usage_Repository;

/**
 * Detail-view tables in labelled scroll regions; the CSS rules behind the reflow fixes.
 */
class AccessibilityMarkupTest extends WP_UnitTestCase {

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $globals_before = array();

	/**
	 * Keeps the request globals.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'    => $_GET,
			'server' => $_SERVER,
		);
	}

	/**
	 * Restores the request globals.
	 */
	public function tear_down() {
		$_GET    = $this->globals_before['get'];
		$_SERVER = $this->globals_before['server'];
		parent::tear_down();
	}

	/**
	 * The detail view of one analysed file, used on a published page with a long title, under the
	 * "50,000 or more" profile so both checklists are printed.
	 *
	 * @return string HTML.
	 */
	private function detail_view() {
		update_option( Settings::OPTION, array( 'rule_profile' => 'us_title2_large' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Example Permits and Licensing Requirements for Neighbourhood Events',
			)
		);
		$id   = ( new Repository() )->upsert(
			array(
				'url_hash'      => sha1( 'a11y-markup' ),
				'url'           => 'http://example.org/wp-content/uploads/2019/03/permits.pdf',
				'source'        => 'media',
				'scan_status'   => 'analysed',
				'file_rel_path' => '2019/03/permits.pdf',
				'uploaded_gmt'  => '2019-03-01 15:00:00',
				'usage_active'  => 1,
				'usage_total'   => 1,
				'is_tagged'     => 0,
				'text_layer'    => 'full',
			)
		);
		( new Usage_Repository() )->upsert(
			$id,
			'post',
			$page,
			'content',
			array(
				'post_type'       => 'page',
				'post_status'     => 'publish',
				'in_archive_area' => 0,
			),
			current_time( 'mysql', true )
		);
		( new Suggestions() )->recompute( array( $id ) );

		$_GET                   = array(
			'page' => 'softglaze-pdft',
			'view' => 'document',
			'id'   => (string) $id,
		);
		$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php?page=softglaze-pdft';
		$_SERVER['HTTP_HOST']   = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'example.org';
		set_current_screen( 'media_page_softglaze-pdft' );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		ob_start();
		( new Document_Screen() )->render( $id );
		return (string) ob_get_clean();
	}

	/**
	 * Every table of the detail view is the only child of a focusable region whose name is the
	 * table's own caption.
	 */
	public function test_detail_tables_sit_in_regions_named_by_their_caption() {
		$html = $this->detail_view();
		$dom  = new DOMDocument();
		// The flags, not libxml_clear_errors(): php-wasm's PHP 7.4 build stops in that function.
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath  = new DOMXPath( $dom );
		$tables = $xpath->query( '//table' );
		$this->assertSame( 3, $tables->length, 'two checklists and the usage table' );
		$classes = array();
		$names   = array();
		foreach ( $tables as $table ) {
			$classes[] = $table->getAttribute( 'class' );
			$region    = $table->parentNode;
			$names[]   = $region->getAttribute( 'aria-labelledby' );
			$this->assertSame( 'div', $region->nodeName, $table->getAttribute( 'class' ) );
			$this->assertStringContainsString( 'softglaze-pdft-table-scroll', $region->getAttribute( 'class' ) );
			$this->assertSame( 'region', $region->getAttribute( 'role' ) );
			$this->assertSame( '0', $region->getAttribute( 'tabindex' ) );
			$caption = $xpath->query( './caption', $table )->item( 0 );
			$this->assertNotNull( $caption, 'every table has a caption' );
			$this->assertNotSame( '', $caption->getAttribute( 'id' ) );
			$this->assertSame( $caption->getAttribute( 'id' ), $region->getAttribute( 'aria-labelledby' ) );
			$this->assertNotSame( '', trim( $caption->textContent ) );
			foreach ( $xpath->query( './/thead/tr/th', $table ) as $th ) {
				$this->assertSame( 'col', $th->getAttribute( 'scope' ) );
			}
		}
		$this->assertCount( 2, preg_grep( '/softglaze-pdft-checklist-table/', $classes ) );
		$this->assertCount( 1, preg_grep( '/softglaze-pdft-usage-table/', $classes ) );
		$this->assertCount( 3, array_unique( $names ), 'each region has its own name' );
		$this->assertStringContainsString( 'Example Permits and Licensing Requirements for Neighbourhood Events', $html );
	}

	/**
	 * The style rules behind the 375 px and 320 px fixes.
	 */
	public function test_css_rules_for_reflow_and_target_size() {
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner/assets/css/admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		$this->assertMatchesRegularExpression( '/\.softglaze-pdft-usage-place\s*\{[^}]*overflow-wrap:\s*break-word;/', $css );
		$this->assertDoesNotMatchRegularExpression( '/\.softglaze-pdft-usage-place\s*\{[^}]*overflow-wrap:\s*anywhere/', $css, 'titles must not break inside words' );
		$this->assertMatchesRegularExpression( '/\.softglaze-pdft-usage-links a\s*\{[^}]*min-width:\s*24px;[^}]*min-height:\s*24px;/', $css );
		$this->assertSame( 0, preg_match_all( '/minmax\(\s*(2[0-9]{2}|[3-9][0-9]{2})px/', $css ), 'no grid column minimum above 199 px without min(..., 100%)' );
		// The empty list's "Overview" link sits in a sentence; colour alone does not mark it (WCAG 1.4.1).
		$this->assertMatchesRegularExpression( '/\.softglaze-pdft-wrap \.no-items a\s*\{[^}]*text-decoration:\s*underline;/', $css );
		// The kept assignee's long choice once made the detail view 415 px wide at 375 px.
		$this->assertMatchesRegularExpression( '/\.softglaze-pdft-field select\s*\{[^}]*max-width:\s*100%;/', $css );
	}
}
