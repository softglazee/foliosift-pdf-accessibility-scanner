<?php
/**
 * The Media Library "PDF triage" column and the read-only attachment field.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Media_Integration;
use SoftGlaze\PdfTriage\Repository;

/**
 * The column's values come from one IN() query per page of attachments, PDFs only.
 */
class MediaColumnTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Queries on the documents table seen through the `query` filter.
	 *
	 * @var string[]
	 */
	private $queries = array();

	/**
	 * The main query before the test.
	 *
	 * @var mixed
	 */
	private $the_query_before;

	/**
	 * PDF attachments with rows, a PDF without one, and two images.
	 *
	 * @var array<string, int>
	 */
	private $posts = array();

	/**
	 * Hooks, attachments and the recorder.
	 */
	public function set_up() {
		parent::set_up();
		$this->the_query_before = isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null;
		Media_Integration::reset();
		Media_Integration::register_hooks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$tagged = $this->attach( '2019/05/tagged-agenda.pdf' );
		self::set_columns(
			$tagged['document'],
			array(
				'scan_status'  => 'analysed',
				'is_tagged'    => 1,
				'title'        => 'Example County Board Agenda',
				'lang'         => 'en-US',
				'text_layer'   => 'full',
				'usage_active' => 2,
				'usage_total'  => 3,
			)
		);
		$scanned = $this->attach( '2019/05/scanned-minutes.pdf' );
		self::set_columns(
			$scanned['document'],
			array(
				'scan_status'    => 'analysed',
				'is_tagged'      => 0,
				'text_layer'     => 'none',
				'likely_scanned' => 1,
			)
		);
		$locked = $this->attach( '2019/05/locked.pdf' );
		self::set_columns( $locked['document'], array( 'scan_status' => 'encrypted' ) );

		remove_action( 'add_attachment', array( SoftGlaze\PdfTriage\Media_Discovery::class, 'on_add_attachment' ) );
		$unlisted = self::factory()->attachment->create_object(
			array(
				'file'           => '2019/05/unlisted.pdf',
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Unlisted PDF',
			)
		);
		$image    = self::factory()->attachment->create_object(
			array(
				'file'           => '2019/05/photo.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Photo',
			)
		);
		$image2   = self::factory()->attachment->create_object(
			array(
				'file'           => '2019/05/chart.png',
				'post_mime_type' => 'image/png',
				'post_title'     => 'Chart',
			)
		);

		$this->posts = array(
			'tagged'   => $tagged['attachment'],
			'scanned'  => $scanned['attachment'],
			'locked'   => $locked['attachment'],
			'unlisted' => (int) $unlisted,
			'image'    => (int) $image,
			'image2'   => (int) $image2,
		);

		$this->queries = array();
		add_filter( 'query', array( $this, 'record_query' ), 999 );
	}

	/**
	 * Restores the main query, the screen and the hooks.
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'record_query' ), 999 );
		$GLOBALS['wp_the_query'] = $this->the_query_before;
		Media_Integration::reset();
		set_current_screen( 'front' );
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * Records the statements that read the documents table.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function record_query( $query ) {
		if ( false !== strpos( $query, ( new Repository() )->table_name() ) ) {
			$this->queries[] = $query;
		}
		return $query;
	}

	/**
	 * Runs a query for the test's attachments as the Media Library list does.
	 *
	 * @param bool $main Whether it is the main query.
	 * @return WP_Post[]
	 */
	private function media_page( $main = true ) {
		$query = new WP_Query();
		if ( $main ) {
			$GLOBALS['wp_the_query'] = $query;
		}
		return $query->query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post__in'       => array_values( $this->posts ),
				'orderby'        => 'post__in',
				'posts_per_page' => -1,
			)
		);
	}

	/**
	 * What the column prints for one attachment.
	 *
	 * @param int $post_id Attachment ID.
	 * @return string
	 */
	private static function cell( $post_id ) {
		ob_start();
		Media_Integration::render_column( Media_Integration::COLUMN, $post_id );
		return (string) ob_get_clean();
	}

	/**
	 * One prefetch query for the page, none while the cells print.
	 */
	public function test_one_query_per_page() {
		set_current_screen( 'upload' );
		$posts = $this->media_page();
		$this->assertCount( 6, $posts );
		$this->assertCount( 1, $this->queries, 'One query on the documents table for the whole page.' );
		$this->assertStringContainsString( 'attachment_id IN (', $this->queries[0] );

		$this->queries = array();
		$cells         = array();
		foreach ( $this->posts as $name => $id ) {
			$cells[ $name ] = self::cell( $id );
		}
		$this->assertSame( array(), $this->queries, 'Printing the column reads nothing more.' );

		$this->assertStringContainsString( 'Tags:', $cells['tagged'] );
		$this->assertStringContainsString( 'en-US', $cells['tagged'] );
		$this->assertStringContainsString( 'view=document', $cells['tagged'] );
		$this->assertStringContainsString( 'likely scanned', $cells['scanned'] );
		$this->assertStringContainsString( 'Encrypted', $cells['locked'] );
		$this->assertStringContainsString( 'Not listed yet', $cells['unlisted'] );
	}

	/**
	 * Non-PDF rows are empty; a column other than ours prints nothing.
	 */
	public function test_non_pdf_rows_are_empty() {
		set_current_screen( 'upload' );
		$this->media_page();
		$this->assertSame( '', self::cell( $this->posts['image'] ) );
		$this->assertSame( '', self::cell( $this->posts['image2'] ) );

		ob_start();
		Media_Integration::render_column( 'parent', $this->posts['tagged'] );
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Other queries do not prefetch: a secondary query on the Media screen, and any query
	 * outside wp-admin.
	 */
	public function test_prefetch_only_for_the_media_list_query() {
		set_current_screen( 'upload' );
		$this->media_page( false );
		$this->assertSame( array(), $this->queries, 'A secondary query is not the list.' );

		set_current_screen( 'front' );
		$this->media_page();
		$this->assertSame( array(), $this->queries, 'Not in wp-admin.' );

		// The media modal asks for attachments through admin-ajax.php.
		add_filter( 'wp_doing_ajax', '__return_true' );
		set_current_screen( 'async-upload' );
		$this->media_page( false );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertCount( 1, $this->queries, 'The media modal query is prefetched too.' );
	}

	/**
	 * Only users with the plugin capability get the column and the field.
	 */
	public function test_column_needs_the_plugin_capability() {
		$columns = Media_Integration::add_column(
			array(
				'cb'     => '<input type="checkbox" />',
				'title'  => 'File',
				'author' => 'Author',
				'parent' => 'Uploaded to',
				'date'   => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', 'author', 'parent', Media_Integration::COLUMN, 'date' ), array_keys( $columns ) );
		$this->assertSame( 'PDF triage', $columns[ Media_Integration::COLUMN ] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( array( 'title' => 'File' ), Media_Integration::add_column( array( 'title' => 'File' ) ) );
		set_current_screen( 'upload' );
		$this->media_page();
		$this->assertSame( '', self::cell( $this->posts['tagged'] ) );
		$this->assertSame( array(), Media_Integration::add_field( array(), get_post( $this->posts['tagged'] ) ) );
	}

	/**
	 * The attachment details field: PDFs only, read-only, with a link to the detail view.
	 */
	public function test_attachment_field_is_read_only() {
		$fields = Media_Integration::add_field( array(), get_post( $this->posts['tagged'] ) );
		$this->assertArrayHasKey( Media_Integration::COLUMN, $fields );
		$field = $fields[ Media_Integration::COLUMN ];
		$this->assertSame( 'html', $field['input'] );
		$this->assertSame( 'PDF triage', $field['label'] );
		$this->assertStringContainsString( 'page=softglaze-pdft&#038;view=document&#038;id=', $field['html'] );
		$this->assertStringContainsString( 'Example County Board Agenda', $field['html'] );
		foreach ( array( '<input', '<select', '<textarea', '<button', 'name=' ) as $control ) {
			$this->assertStringNotContainsString( $control, $field['html'], $control );
		}

		$this->assertSame( array(), Media_Integration::add_field( array(), get_post( $this->posts['image'] ) ) );
		$this->assertStringContainsString( 'Not listed yet', Media_Integration::add_field( array(), get_post( $this->posts['unlisted'] ) )[ Media_Integration::COLUMN ]['html'] );

		// Through core's own filter, as the edit screen and the media modal call it.
		$filtered = apply_filters( 'attachment_fields_to_edit', array(), get_post( $this->posts['tagged'] ) );
		$this->assertArrayHasKey( Media_Integration::COLUMN, $filtered );
	}
}
