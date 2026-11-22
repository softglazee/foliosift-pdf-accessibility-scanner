<?php
/**
 * Content_Scanner and the discovery sources: block, classic, shortcode, embed, menu, widget,
 * template part, a 1.5 MB post.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Content_Scanner;
use SoftGlaze\PdfTriage\Link_Discovery;
use SoftGlaze\PdfTriage\Usage_Repository;

/**
 * Finding PDF links in a string, and in menus, widgets and template parts.
 */
class ContentScannerTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Attachment and document of the PDF most cases link to.
	 *
	 * @var array{attachment: int, document: int, path: string, relative: string}
	 */
	private $pdf;

	/**
	 * Its URL.
	 *
	 * @var string
	 */
	private $url;

	/**
	 * One PDF attachment, no settings.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( 'softglaze_pdft_settings' );
		$this->pdf = $this->import_file( self::fixture( 'form-fields.pdf' ), 'softglaze-pdft-tests/2020/06/form-fields.pdf' );
		$this->url = wp_get_attachment_url( $this->pdf['attachment'] );
	}

	/**
	 * Removes the files the test wrote.
	 */
	public function tear_down() {
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * The documents a string links to, as document IDs.
	 *
	 * @param string $content Content.
	 * @return int[]
	 */
	private function documents_in( $content ) {
		$discovery = new Link_Discovery();
		$ids       = array();
		foreach ( ( new Content_Scanner() )->scan( $content ) as $entry ) {
			$ids[] = $discovery->document_for( $entry );
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * A core/file block, as the block editor saves it, names the URL four times (block
	 * attributes, object data, the link and the download button); that is one document.
	 */
	public function test_core_file_block() {
		$url     = $this->url;
		$content = '<!-- wp:file {"id":' . $this->pdf['attachment'] . ',"href":"' . $url . '","displayPreview":true} -->'
			. '<div class="wp-block-file"><object data="' . esc_url( $url ) . '" type="application/pdf" style="width:100%;height:600px" aria-label="Embed of form-fields."></object>'
			. '<a id="wp-block-file--media-1" href="' . esc_url( $url ) . '">form-fields</a>'
			. '<a href="' . esc_url( $url ) . '" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-1">Download</a></div>'
			. '<!-- /wp:file -->';

		$entries = ( new Content_Scanner() )->scan( $content );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'media', $entries[0]['kind'] );
		$this->assertSame( array( $this->pdf['document'] ), $this->documents_in( $content ) );
	}

	/**
	 * Classic editor HTML, with an entity in the attribute and single quotes.
	 */
	public function test_classic_link() {
		$content = "<p>Read the <a href='" . $this->url . "?ver=1&amp;x=2' title=\"form\">application form</a>.</p>";
		$this->assertSame( array( $this->pdf['document'] ), $this->documents_in( $content ) );
	}

	/**
	 * A shortcode attribute is found by the bounded pattern, not by the tag processor.
	 */
	public function test_shortcode_attribute() {
		$scanner = new Content_Scanner();
		$content = '[pdf-embedder url="' . $this->url . '" width="max"]' . "\n" . '[pdf url=' . $this->url . ']';
		$urls    = $scanner->urls( $content );
		$this->assertSame( array( 'text' ), array_values( array_unique( wp_list_pluck( $urls, 'source' ) ) ) );
		$this->assertSame( array( $this->pdf['document'] ), $this->documents_in( $content ) );
	}

	/**
	 * embed[src], object[data], iframe[src] and source[src] are read; each names a different file.
	 */
	public function test_embed_object_iframe_and_source() {
		$base    = wp_upload_dir()['baseurl'] . '/softglaze-pdft-tests/embeds/';
		$content = '<embed src="' . $base . 'one.pdf" type="application/pdf">'
			. '<object data="' . $base . 'two.pdf"></object>'
			. '<iframe src="' . $base . 'three.pdf#toolbar=0" title="Three"></iframe>'
			. '<video><source src="' . $base . 'four.pdf"></video>';
		$urls    = ( new Content_Scanner() )->urls( $content );
		$tags    = array();
		foreach ( $urls as $url ) {
			$tags[ $url['source'] ] = true;
		}
		foreach ( array( 'embed', 'object', 'iframe', 'source' ) as $tag ) {
			$this->assertArrayHasKey( $tag, $tags, $tag );
		}

		$entries = ( new Content_Scanner() )->scan( $content );
		$paths   = wp_list_pluck( $entries, 'file_rel_path' );
		sort( $paths );
		$this->assertSame( array( 'softglaze-pdft-tests/embeds/four.pdf', 'softglaze-pdft-tests/embeds/one.pdf', 'softglaze-pdft-tests/embeds/three.pdf', 'softglaze-pdft-tests/embeds/two.pdf' ), $paths );
	}

	/**
	 * A link to the attachment page of a PDF counts as a link to the PDF; an image attachment's
	 * page and an ordinary page do not.
	 */
	public function test_attachment_page_links_resolve_only_to_pdfs() {
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'softglaze-pdft-tests/photo.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$content = '<a href="' . home_url( '/?attachment_id=' . $this->pdf['attachment'] ) . '">PDF page</a>'
			. '<a href="' . home_url( '/?attachment_id=' . $image ) . '">photo page</a>'
			. '<a href="' . get_permalink( $page ) . '">a page</a>';

		$this->assertSame( array( $this->pdf['document'] ), $this->documents_in( $content ) );
	}

	/**
	 * Other schemes, words that only contain ".pdf", a path inside a longer word and a longer
	 * extension are not links to PDF files.
	 */
	public function test_false_positives_are_skipped() {
		$content = '<a href="mailto:clerk@example.net?subject=form.pdf">mail</a>'
			. '<a href="javascript:alert(1)//x.pdf">script</a>'
			. ' stored as 2019/05/form.pdf on disk, see example.net/guide.pdf '
			. '<a href="https://example.net/archive.pdf.zip">zip</a> https://www.pdfsite.example/a';
		$this->assertSame( array(), ( new Content_Scanner() )->scan( $content ) );
	}

	/**
	 * JSON with escaped slashes (page builders) and plain text URLs are found.
	 */
	public function test_escaped_json_and_plain_text() {
		$escaped = str_replace( '/', '\\/', $this->url );
		$this->assertSame( array( $this->pdf['document'] ), $this->documents_in( '{"url":"' . $escaped . '"}' ) );
		$this->assertSame( array( $this->pdf['document'] ), $this->documents_in( 'Download it from ' . $this->url . ' today.' ) );
	}

	/**
	 * A 1.5 MB post: the tag processor reads all of it, the pattern only its first 1 MB, and
	 * the scan stays fast even when the text is one long run without spaces.
	 */
	public function test_a_large_post_is_bounded() {
		$filler  = str_repeat( 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. ', 25000 );
		$blob    = str_repeat( 'QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo/+abcdefgh', 4000 );
		$base    = wp_upload_dir()['baseurl'] . '/softglaze-pdft-tests/big/';
		$content = '<p>' . $blob . '</p>' . $filler
			. '[pdf url="' . $base . 'after-the-first-megabyte.pdf"]'
			. '<a href="' . $base . 'linked-at-the-end.pdf">end</a>';
		$this->assertGreaterThan( 1572864, strlen( $content ) );
		$this->assertGreaterThan( 1048576, strpos( $content, 'after-the-first-megabyte' ) );

		$start   = microtime( true );
		$entries = ( new Content_Scanner() )->scan( $content );
		$seconds = microtime( true ) - $start;

		$paths = wp_list_pluck( $entries, 'file_rel_path' );
		$this->assertSame( array( 'softglaze-pdft-tests/big/linked-at-the-end.pdf' ), $paths, 'the tag processor reads the whole post; the pattern stops at 1 MB' );
		$this->assertLessThan( 5.0, $seconds, 'bounded work' );

		$early = '[pdf url="' . $base . 'early.pdf"]' . $filler;
		$this->assertSame( array( 'softglaze-pdft-tests/big/early.pdf' ), wp_list_pluck( ( new Content_Scanner() )->scan( $early ), 'file_rel_path' ) );
	}

	/**
	 * A navigation menu custom link is a usage row of its menu item.
	 */
	public function test_nav_menu_custom_link() {
		$menu = wp_create_nav_menu( 'Example Menu' );
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Application form',
				'menu-item-url'    => $this->url,
				'menu-item-status' => 'publish',
			)
		);

		$rows = ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] );
		$this->assertCount( 1, $rows, 'written on save by wp_update_nav_menu_item' );
		$this->assertSame( array( 'menu_item', (string) $item, 'menu', 'publish' ), array( $rows[0]['object_type'], $rows[0]['object_id'], $rows[0]['context'], $rows[0]['post_status'] ) );

		( new Usage_Repository() )->remove_object( 'menu_item', $item );
		$this->assertSame( array(), ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] ) );
		$page = ( new Link_Discovery() )->menus_page( 0, current_time( 'mysql', true ) );
		$this->assertTrue( $page['done'] );
		$this->assertCount( 1, ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] ), 'found again by the full pass' );
	}

	/**
	 * A block widget placed in a sidebar is an active usage row; in the inactive widgets it is
	 * listed but not active.
	 */
	public function test_widget_block() {
		update_option(
			'widget_block',
			array(
				7              => array( 'content' => '<!-- wp:paragraph --><p><a href="' . $this->url . '">Form</a></p><!-- /wp:paragraph -->' ),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'wp_inactive_widgets' => array(),
				'sidebar-1'           => array( 'block-7' ),
				'array_version'       => 3,
			)
		);

		$rows = ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'widget', '7', 'widget', 'publish' ), array( $rows[0]['object_type'], $rows[0]['object_id'], $rows[0]['context'], $rows[0]['post_status'] ) );
		$this->assertSame( '1', self::row( $this->pdf['document'] )['usage_active'] );

		update_option(
			'sidebars_widgets',
			array(
				'wp_inactive_widgets' => array( 'block-7' ),
				'array_version'       => 3,
			)
		);
		$this->assertSame( 'inactive', ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] )[0]['post_status'] );
		$this->assertSame( '0', self::row( $this->pdf['document'] )['usage_active'] );

		update_option( 'widget_block', array( '_multiwidget' => 1 ) );
		$this->assertSame( array(), ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] ), 'a removed widget leaves no row' );
	}

	/**
	 * A template part (block themes) is searched like a post.
	 */
	public function test_template_part() {
		$part = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template_part',
				'post_status'  => 'publish',
				'post_name'    => 'footer',
				'post_content' => '<!-- wp:paragraph --><p><a href="' . $this->url . '">Form</a></p><!-- /wp:paragraph -->',
			)
		);

		$rows = ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'post', (string) $part, 'content', 'wp_template_part', 'publish' ), array( $rows[0]['object_type'], $rows[0]['object_id'], $rows[0]['context'], $rows[0]['post_type'], $rows[0]['post_status'] ) );
	}

	/**
	 * Custom fields are searched only when scan_custom_fields is on.
	 */
	public function test_custom_fields_only_when_switched_on() {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		add_post_meta( $post, 'download_link', $this->url );
		add_post_meta( $post, '_wp_attached_file', 'softglaze-pdft-tests/2020/06/form-fields.pdf' );

		$discovery = new Link_Discovery();
		$page      = $discovery->meta_page( 0, current_time( 'mysql', true ) );
		$this->assertTrue( $page['done'] );
		$this->assertSame( array(), ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] ), 'off by default' );

		update_option( 'softglaze_pdft_settings', array( 'scan_custom_fields' => true ) );
		$page = ( new Link_Discovery() )->meta_page( 0, current_time( 'mysql', true ) );
		$this->assertTrue( $page['done'] );
		$rows = ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'post', (string) $post, 'meta' ), array( $rows[0]['object_type'], $rows[0]['object_id'], $rows[0]['context'] ) );
	}

	/**
	 * An attachment's parent is an "attached to" row, counted in usage_total but not active.
	 */
	public function test_attachment_parent() {
		$parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_update_post(
			array(
				'ID'          => $this->pdf['attachment'],
				'post_parent' => $parent,
			)
		);

		$rows = ( new Usage_Repository() )->rows_for_document( $this->pdf['document'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'post', (string) $parent, 'attached' ), array( $rows[0]['object_type'], $rows[0]['object_id'], $rows[0]['context'] ) );
		$row = self::row( $this->pdf['document'] );
		$this->assertSame( array( '1', '0' ), array( $row['usage_total'], $row['usage_active'] ) );
	}
}
