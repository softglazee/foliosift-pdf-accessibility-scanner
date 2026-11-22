<?php
/**
 * Where softglaze_pdft_capability is widened, a viewer may not read every post that links a file.
 * Values taken from such a post (its title in the "service page" hint, its address in the CSV)
 * follow the same read_post rule as the "Where it is used" table, and the CSV names the assignee
 * by display name, not login.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Usage_Repository;

/**
 * Post-derived values and a widened capability.
 */
class ViewerVisibilityTest extends WP_UnitTestCase {

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, array>
	 */
	private $globals_before = array();

	/**
	 * Clean state and the capability widened to upload_files (Authors).
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get' => $_GET,
		);
		delete_option( Settings::OPTION );
		delete_option( Queue_Runner::STATE_OPTION );
		add_filter( 'softglaze_pdft_capability', array( __CLASS__, 'upload_files' ) );
	}

	/**
	 * Restores the request and the capability.
	 */
	public function tear_down() {
		remove_filter( 'softglaze_pdft_capability', array( __CLASS__, 'upload_files' ) );
		$_GET = $this->globals_before['get'];
		parent::tear_down();
	}

	/**
	 * The widened capability.
	 *
	 * @return string
	 */
	public static function upload_files() {
		return 'upload_files';
	}

	/**
	 * A document row linked from the given posts.
	 *
	 * @param int[]                $posts Post IDs.
	 * @param array<string, mixed> $extra Extra columns.
	 * @return int Document ID.
	 */
	private static function document_linked_from( array $posts, array $extra = array() ) {
		$id = ( new Repository() )->upsert(
			array_merge(
				array(
					'url_hash'      => sha1( 'viewer:' . implode( ',', $posts ) ),
					'url'           => 'http://example.org/wp-content/uploads/2026/11/example-form.pdf',
					'source'        => 'media',
					'scan_status'   => 'analysed',
					'file_rel_path' => '2026/11/example-form.pdf',
					'usage_active'  => 1,
					'usage_total'   => count( $posts ),
				),
				$extra
			)
		);
		foreach ( $posts as $post ) {
			( new Usage_Repository() )->upsert(
				$id,
				'post',
				$post,
				'content',
				array(
					'post_type'       => 'post',
					'post_status'     => get_post_status( $post ),
					'in_archive_area' => 0,
				),
				current_time( 'mysql', true )
			);
		}
		return (int) $id;
	}

	/**
	 * The detail screen as the current user sees it.
	 *
	 * @param int $id Document ID.
	 * @return string
	 */
	private static function render( $id ) {
		$_GET = array(
			'page' => 'softglaze-pdft',
			'view' => 'document',
			'id'   => (string) $id,
		);
		set_current_screen( 'media_page_softglaze-pdft' );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		ob_start();
		( new Document_Screen() )->render( $id );
		$html = (string) ob_get_clean();
		unset( $GLOBALS['title'] );
		set_current_screen( 'front' );
		return $html;
	}

	/**
	 * The CSV cells of one document as the current user downloads it.
	 *
	 * @param int      $id      Document ID.
	 * @param string[] $columns Columns.
	 * @return array<string, string>
	 */
	private static function csv_cells( $id, array $columns ) {
		$out = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory stream.
		Csv_Exporter::stream( $out, array( $id ), $columns, false );
		rewind( $out );
		$header = fgetcsv( $out, 0, ',', '"', '' );
		$row    = fgetcsv( $out, 0, ',', '"', '' );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- memory stream.
		return array_combine( $header, $row );
	}

	/**
	 * The "service page" hint names the linking page only for a viewer who may read it.
	 */
	public function test_the_service_page_hint_names_only_pages_the_viewer_may_read() {
		$owner  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$draft  = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Example Unannounced Permit Application',
				'post_author' => $owner,
			)
		);
		$id     = self::document_linked_from( array( $draft ) );

		wp_set_current_user( $author );
		$html = self::render( $id );
		$this->assertStringNotContainsString( 'Example Unannounced Permit Application', $html );
		$this->assertStringNotContainsString( 'Linked from a page that looks like a service', $html, 'no hint built from a title the viewer may not read' );
		$this->assertStringContainsString( esc_html( '(title not shown: you cannot view this item)' ), $html );

		wp_set_current_user( $admin );
		$html = self::render( $id );
		$this->assertStringContainsString( esc_html( 'Linked from a page that looks like a service: Example Unannounced Permit Application.' ), $html );
	}

	/**
	 * The CSV lists the addresses (with their slugs) of linking posts the user may read only, and
	 * the assignee by display name.
	 */
	public function test_the_csv_lists_only_readable_pages_and_assignees_by_display_name() {
		$owner   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$clerk   = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'example-clerk-login',
				'display_name' => 'Example Clerk',
			)
		);
		$public  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Example Public Notice',
				'post_name'   => 'example-public-notice',
				'post_author' => $owner,
			)
		);
		$private = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_title'  => 'Example Internal Budget Memo',
				'post_name'   => 'example-internal-budget-memo',
				'post_author' => $owner,
			)
		);
		$id      = self::document_linked_from( array( $public, $private ), array( 'assignee' => $clerk ) );
		$columns = array( 'first_page_url', 'page_urls', 'assignee' );

		wp_set_current_user( $author );
		$cells = self::csv_cells( $id, $columns );
		$this->assertSame( $columns, array_keys( $cells ) );
		$this->assertSame( get_permalink( $public ), $cells['page_urls'] );
		$this->assertSame( get_permalink( $public ), $cells['first_page_url'] );
		$this->assertStringNotContainsString( 'example-internal-budget-memo', implode( ',', $cells ) );
		$this->assertSame( 'Example Clerk', $cells['assignee'] );
		$this->assertStringNotContainsString( 'example-clerk-login', implode( ',', $cells ) );

		wp_set_current_user( $admin );
		$cells = self::csv_cells( $id, $columns );
		$this->assertSame( get_permalink( $public ) . '|' . get_permalink( $private ), $cells['page_urls'] );
	}
}
