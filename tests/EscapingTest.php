<?php
/**
 * Text read from a PDF, and other stored strings, are escaped at output on every
 * screen that shows them (S5): the Documents list, the
 * detail screen, the Media Library column and the attachment field.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Admin\Documents_Screen;
use SoftGlaze\PdfTriage\Admin\Media_Integration;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Usage_Repository;

/**
 * F23's strings as stored by the analyser, and a row written straight to the table with the
 * raw hostile strings (as if a sanitizer had been bypassed), render as text.
 */
class EscapingTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Title of the hostile row.
	 */
	const TITLE = '<script>alert(1)</script>';

	/**
	 * Language of the hostile row.
	 */
	const LANG = '"><img src=x onerror=alert(1)>';

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $globals_before = array();

	/**
	 * The hostile row: attachment and document IDs.
	 *
	 * @var array<string, int>
	 */
	private $hostile = array();

	/**
	 * The F23 fixture: attachment and document IDs.
	 *
	 * @var array<string, int>
	 */
	private $f23 = array();

	/**
	 * Both rows, a page that links the hostile row, an administrator and the admin screen.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'    => $_GET,
			'server' => $_SERVER,
		);
		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_settings' );
		Media_Integration::reset();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$f23 = $this->import_file( self::fixture( 'hostile-strings.pdf' ) );
		( new Document_Analysis() )->analyse_document( $f23['document'] );
		$this->f23 = $f23;

		$hostile       = $this->attach( '2022/11/hostile-row.pdf' );
		$this->hostile = $hostile;
		self::set_columns(
			$hostile['document'],
			array(
				'scan_status'   => 'analysed',
				'title'         => self::TITLE,
				'title_source'  => 'info',
				'lang'          => self::LANG,
				'producer'      => '<img src=x onerror=alert(3)>',
				'file_rel_path' => '2022/11/"><svg onload=alert(4)>.pdf',
				'url'           => 'http://example.org/wp-content/uploads/2022/11/"><svg onload=alert(4)>.pdf',
				'is_tagged'     => 0,
				'text_layer'    => 'full',
				'page_count'    => 2,
				'file_size'     => 1234,
				'pdf_version'   => '1.7',
				'usage_active'  => 1,
				'usage_total'   => 1,
			)
		);

		global $wpdb;
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Permits',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_title' => '<img src=x onerror=alert(2)>Permits' ), array( 'ID' => $page ) );
		clean_post_cache( $page );
		( new Usage_Repository() )->upsert(
			$hostile['document'],
			'post',
			$page,
			'content',
			array(
				'post_type'       => 'page',
				'post_status'     => 'publish',
				'in_archive_area' => 0,
			),
			'2026-10-25 00:00:00'
		);

		$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php?page=softglaze-pdft&tab=documents';
		$_SERVER['HTTP_HOST']   = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'example.org';
		set_current_screen( 'media_page_softglaze-pdft' );
		// get_admin_page_title() returns the admin page's $title global; wp-admin sets it before rendering.
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
	}

	/**
	 * Restores the request globals and the screen.
	 */
	public function tear_down() {
		$_GET    = $this->globals_before['get'];
		$_SERVER = $this->globals_before['server'];
		Media_Integration::reset();
		unset( $GLOBALS['title'] );
		set_current_screen( 'front' );
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * Fails on any script, img, svg or iframe element and on any on* attribute in the markup.
	 *
	 * @param string $html  Markup.
	 * @param string $where Name of the screen, for the message.
	 * @return void
	 */
	private function assert_no_active_content( $html, $where ) {
		$this->assertNotSame( '', $html, $where . ' printed nothing.' );
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$name = $tags->get_tag();
			$this->assertNotContains( $name, array( 'SCRIPT', 'IMG', 'SVG', 'IFRAME', 'OBJECT', 'EMBED' ), $where . ': element ' . $name );
			$handlers = $tags->get_attribute_names_with_prefix( 'on' );
			$this->assertSame( array(), (array) $handlers, $where . ': event handler attribute on ' . $name );
		}
		$this->assertStringNotContainsString( '<script', $html, $where );
		$this->assertStringNotContainsString( '<img', $html, $where );
		$this->assertStringNotContainsString( '<svg', $html, $where );
	}

	/**
	 * The Documents tab as printed for the current request.
	 *
	 * @return string
	 */
	private static function documents_tab() {
		$screen = new Documents_Screen();
		$screen->load();
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
	}

	/**
	 * The Documents list: title, language, file name and search value are text.
	 */
	public function test_list_escapes_stored_strings() {
		$_GET = array(
			'page' => 'softglaze-pdft',
			'tab'  => 'documents',
		);
		$html = self::documents_tab();
		$this->assert_no_active_content( $html, 'list' );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html, 'The title is shown as text.' );
		$this->assertStringContainsString( '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $html, 'The language is shown as text.' );
		$this->assertStringContainsString( '&lt;svg onload=alert(4)&gt;.pdf', $html, 'The file name is shown as text.' );
		$this->assertStringContainsString( 'Agenda', $html, 'F23 is listed with its cleaned title.' );

		$_GET = array(
			'page'    => 'softglaze-pdft',
			'tab'     => 'documents',
			's'       => '"><img src=x onerror=alert(7)>',
			'orderby' => '"><svg onload=alert(8)>',
			'signal'  => '"><script>alert(9)</script>',
		);
		$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php?page=softglaze-pdft&tab=documents&s=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(7)%3E';
		$this->assert_no_active_content( self::documents_tab(), 'list with a hostile search' );
	}

	/**
	 * The detail screen of the hostile row and of F23.
	 */
	public function test_detail_escapes_stored_strings() {
		ob_start();
		( new Document_Screen() )->render( $this->hostile['document'] );
		$html = (string) ob_get_clean();
		$this->assert_no_active_content( $html, 'detail' );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(3)&gt;', $html, 'The producer is shown as text.' );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(2)&gt;Permits', $html, 'The linking page title is shown as text.' );

		ob_start();
		( new Document_Screen() )->render( $this->f23['document'] );
		$html = (string) ob_get_clean();
		$this->assert_no_active_content( $html, 'F23 detail' );
		$this->assertStringContainsString( 'Agenda', $html );
		$this->assertStringContainsString( '=HYPERLINK(&quot;http://example.invalid&quot;,&quot;x&quot;)', $html, 'F23 producer as text.' );
		$this->assertStringContainsString( 'not a valid language tag', $html, 'The rejected language is explained.' );
	}

	/**
	 * The Media Library column and the attachment field.
	 */
	public function test_media_screens_escape_stored_strings() {
		set_current_screen( 'upload' );
		Media_Integration::prefetch( array( get_post( $this->hostile['attachment'] ), get_post( $this->f23['attachment'] ) ) );
		foreach ( array( $this->hostile['attachment'], $this->f23['attachment'] ) as $attachment ) {
			ob_start();
			Media_Integration::render_column( Media_Integration::COLUMN, $attachment );
			$cell = (string) ob_get_clean();
			$this->assert_no_active_content( $cell, 'media column ' . $attachment );

			$fields = Media_Integration::add_field( array(), get_post( $attachment ) );
			$this->assert_no_active_content( $fields[ Media_Integration::COLUMN ]['html'], 'attachment field ' . $attachment );
			$this->assert_no_active_content( $fields[ Media_Integration::COLUMN ]['label'], 'attachment field label' );
		}

		ob_start();
		Media_Integration::render_column( Media_Integration::COLUMN, $this->hostile['attachment'] );
		$this->assertStringContainsString( '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', (string) ob_get_clean() );
		$field = Media_Integration::add_field( array(), get_post( $this->hostile['attachment'] ) )[ Media_Integration::COLUMN ]['html'];
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $field );
	}
}
