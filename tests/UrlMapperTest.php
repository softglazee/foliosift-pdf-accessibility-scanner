<?php
/**
 * Url_Mapper (S6).
 *
 * The test site's home is http://example.org, so "another website" in these tests is
 * example.net or example.com. Nothing here is ever requested: a pre_http_request recorder
 * fails any test that tries.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Link_Discovery;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Url_Mapper;

/**
 * Normalisation, mapping to a document, and the containment of local files.
 */
class UrlMapperTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * URLs any code tried to fetch during the test.
	 *
	 * @var string[]
	 */
	private $http_calls = array();

	/**
	 * No settings, and a recorder that blocks every outbound request.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( 'softglaze_pdft_settings' );
		$this->http_calls = array();
		add_filter( 'pre_http_request', array( $this, 'record_http' ), 1, 3 );
	}

	/**
	 * Removes the files the test wrote and checks that nothing was fetched.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'record_http' ), 1 );
		$this->remove_fixture_files();
		$this->assertSame( array(), $this->http_calls, 'Url_Mapper must never request a URL.' );
		parent::tear_down();
	}

	/**
	 * Records and refuses an outbound request.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return WP_Error
	 */
	public function record_http( $pre, $args, $url ) {
		$this->http_calls[] = $url;
		return new WP_Error( 'softglaze_pdft_test_blocked', 'Outbound request blocked by the test.' );
	}

	/**
	 * Path of the uploads base URL, such as /wp-content/uploads or /wp-content/uploads/sites/2.
	 *
	 * @return string
	 */
	private static function base_path() {
		return (string) wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH );
	}

	/**
	 * Host of the site, such as example.org.
	 *
	 * @return string
	 */
	private static function host() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * The URL variants: absolute http and https, www, protocol-relative,
	 * root-relative, upper-case .PDF, a query, a fragment, percent-encoding, upper-case scheme
	 * and host, and surrounding white space all map to the attachment's own media row.
	 */
	public function test_every_variant_of_one_link_maps_to_one_media_row() {
		$file   = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/2019/05/agenda.pdf' );
		$host   = self::host();
		$path   = self::base_path() . '/softglaze-pdft-tests/2019/05/agenda.pdf';
		$mapper = new Url_Mapper();

		$variants = array(
			'https://' . $host . $path,
			'http://' . $host . $path,
			'http://www.' . $host . $path,
			'//' . $host . $path,
			$path,
			'http://' . $host . substr( $path, 0, -4 ) . '.PDF',
			'https://' . $host . $path . '?v=2',
			'https://' . $host . $path . '#page=3',
			'https://' . $host . $path . '?v=2#page=3',
			'HTTPS://' . strtoupper( $host ) . $path,
			'http://' . $host . str_replace( 'agenda', '%61genda', $path ),
			'http://' . $host . ':80' . $path,
			"  \thttps://" . $host . $path . "\n",
		);

		$keys = array();
		foreach ( $variants as $variant ) {
			$mapped = $mapper->map( $variant );
			$this->assertIsArray( $mapped, $variant );
			$this->assertSame( 'media', $mapped['kind'], $variant );
			$this->assertSame( $file['attachment'], $mapped['attachment_id'], $variant );
			$keys[] = $mapper->normalise( $variant )['key'];
		}
		$this->assertCount( 1, array_unique( $keys ), 'every variant normalises to one key' );

		$documents = array();
		$discovery = new Link_Discovery();
		foreach ( $variants as $variant ) {
			$documents[] = $discovery->document_for( $mapper->map( $variant ) );
		}
		$this->assertSame( array( $file['document'] ), array_values( array_unique( $documents ) ), 'the existing media row is reused' );
		$this->assertSame( 1, $this->count_rows(), 'no second document row' );
	}

	/**
	 * Section 7.3 in detail: lower-case scheme and host, the path's case kept apart from the
	 * extension, query and fragment stripped, percent-encoding decoded once, default ports
	 * dropped; the key carries no scheme and url_hash is its SHA-1.
	 */
	public function test_normalise_follows_section_7_3() {
		$mapper = new Url_Mapper();

		$one = $mapper->normalise( 'HTTPS://Example.NET:443/Docs/Annual%20Report.PDF?x=1#p=2' );
		$this->assertSame( '//example.net/Docs/Annual Report.pdf', $one['key'] );
		$this->assertSame( sha1( '//example.net/Docs/Annual Report.pdf' ), $one['hash'] );
		$this->assertSame( 'https://example.net/Docs/Annual%20Report.pdf', $one['url'] );
		$this->assertFalse( $one['local'] );

		$this->assertSame( $one['key'], $mapper->normalise( 'http://example.net/Docs/Annual%20Report.pdf' )['key'], 'http and https are the same' );
		$this->assertNotSame( $one['key'], $mapper->normalise( 'https://example.net/docs/annual%20report.pdf' )['key'], 'the path keeps its case' );
		$this->assertNotSame( $one['key'], $mapper->normalise( 'https://www.example.net/Docs/Annual%20Report.pdf' )['key'], 'www. is dropped only for this site' );
		$this->assertSame( '//example.net/a%20b.pdf', $mapper->normalise( 'https://example.net/a%2520b.pdf' )['key'], 'decoded once, not twice' );
		$this->assertSame( '//example.net:8080/a.pdf', $mapper->normalise( 'http://example.net:8080/a.pdf' )['key'], 'a port that is not the default stays' );

		$local = $mapper->normalise( '/wp-content/uploads/x.pdf' );
		$this->assertTrue( $local['local'] );
		$this->assertSame( '//' . self::host() . '/wp-content/uploads/x.pdf', $local['key'] );
		$this->assertSame( home_url( '/wp-content/uploads/x.pdf' ), $local['url'] );
	}

	/**
	 * Only http and https URLs are handled: other schemes, document-relative paths, empty and
	 * oversized values and non-strings give null.
	 */
	public function test_other_schemes_and_relative_paths_are_ignored() {
		$mapper = new Url_Mapper();
		$values = array(
			'mailto:clerk@example.net?subject=x.pdf',
			'javascript:alert(1)//x.pdf',
			'data:application/pdf;base64,JVBERi0=',
			'ftp://example.net/x.pdf',
			'file:///etc/passwd.pdf',
			'phar://x.phar/a.pdf',
			'files/agenda.pdf',
			'../agenda.pdf',
			'',
			"https://example.net/a\0.pdf",
			'https://example.net/' . str_repeat( 'a', 2100 ) . '.pdf',
			'https:///no-host.pdf',
			array( 'https://example.net/a.pdf' ),
			null,
		);
		foreach ( $values as $value ) {
			$this->assertNull( $mapper->map( $value ), wp_json_encode( $value ) );
		}
		$this->assertNull( $mapper->map( 'https://example.net/page.html' ), 'not a PDF' );
	}

	/**
	 * A PDF inside uploads that is not an attachment is linked_local; a link to a file that is
	 * not there is linked_local with reason missing.
	 */
	public function test_files_in_uploads_without_an_attachment_are_linked_local() {
		$uploads = wp_upload_dir();
		$target  = $uploads['basedir'] . '/softglaze-pdft-tests/ftp/notice.pdf';
		wp_mkdir_p( dirname( $target ) );
		$this->assertTrue( copy( self::fixture( 'untagged-en.pdf' ), $target ) );
		$this->remember_file( $target );

		$mapper = new Url_Mapper();
		$mapped = $mapper->map( self::base_path() . '/softglaze-pdft-tests/ftp/notice.pdf' );
		$this->assertSame( 'linked_local', $mapped['kind'] );
		$this->assertSame( 'softglaze-pdft-tests/ftp/notice.pdf', $mapped['file_rel_path'] );
		$this->assertNull( $mapped['reason'] );
		$this->assertSame( 0, $mapped['attachment_id'] );

		$missing = $mapper->map( self::base_path() . '/softglaze-pdft-tests/ftp/not-there.pdf' );
		$this->assertSame( 'linked_local', $missing['kind'] );
		$this->assertSame( 'missing', $missing['reason'] );

		$document = ( new Link_Discovery() )->document_for( $mapped );
		$row      = self::row( $document );
		$this->assertSame( 'linked_local', $row['source'] );
		$this->assertSame( 'queued', $row['scan_status'] );
		$this->assertSame( $mapped['url_hash'], $row['url_hash'] );
		$this->assertSame( (string) filesize( $target ), $row['file_size'] );

		$this->assertSame( 'analysed', ( new Document_Analysis() )->analyse_document( $document ), 'a linked_local file inside uploads is analysed' );
		$this->assertSame( '2', self::row( $document )['page_count'] );

		$gone = self::row( ( new Link_Discovery() )->document_for( $missing ) );
		$this->assertSame( array( 'linked_local', 'missing', 'file_missing' ), array( $gone['source'], $gone['scan_status'], $gone['scan_error'] ) );
	}

	/**
	 * Same host outside uploads is outside_uploads; another host is external, listed and
	 * never requested (the recorder in tear_down() proves it).
	 */
	public function test_outside_uploads_and_external() {
		$mapper  = new Url_Mapper();
		$outside = $mapper->map( 'https://' . self::host() . '/docs/policy.pdf' );
		$this->assertSame( 'outside_uploads', $outside['kind'] );

		$external = $mapper->map( 'https://example.net/policy.pdf' );
		$this->assertSame( 'external', $external['kind'] );
		$this->assertSame( $external['key'], $mapper->map( 'http://example.net/policy.pdf?download=1' )['key'] );

		$discovery = new Link_Discovery();
		$row       = self::row( $discovery->document_for( $external ) );
		$this->assertSame( array( 'external', 'external', 'external' ), array( $row['source'], $row['scan_status'], $row['scan_error'] ) );
		$this->assertSame( 'https://example.net/policy.pdf', $row['url'] );
		$this->assertNull( $row['file_rel_path'] );

		$row = self::row( $discovery->document_for( $outside ) );
		$this->assertSame( array( 'outside_uploads', 'outside_uploads', 'outside_uploads' ), array( $row['source'], $row['scan_status'], $row['scan_error'] ) );

		$this->assertSame( '', ( new Document_Analysis() )->analyse_row( $row ), 'outside_uploads rows are never analysed' );
		$this->assertSame( 2, $this->count_rows() );
	}

	/**
	 * Hosts listed in also_local_hosts count as this site.
	 */
	public function test_also_local_hosts_count_as_this_site() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/2019/05/minutes.pdf' );
		$url  = 'https://old.example.com' . self::base_path() . '/softglaze-pdft-tests/2019/05/minutes.pdf';

		$this->assertSame( 'external', ( new Url_Mapper() )->map( $url )['kind'] );

		update_option( 'softglaze_pdft_settings', array( 'also_local_hosts' => array( 'old.example.com' ) ) );
		$mapped = ( new Url_Mapper() )->map( $url );
		$this->assertSame( 'media', $mapped['kind'] );
		$this->assertSame( $file['attachment'], $mapped['attachment_id'] );
		$this->assertSame( 'media', ( new Url_Mapper() )->map( 'https://www.old.example.com' . self::base_path() . '/softglaze-pdft-tests/2019/05/minutes.pdf' )['kind'] );
	}

	/**
	 * A file outside uploads that the containment tests point at.
	 *
	 * @return string Absolute path.
	 */
	private function secret_outside_uploads() {
		$secret = dirname( wp_upload_dir()['basedir'] ) . '/softglaze-pdft-secret.pdf';
		$this->assertTrue( copy( self::fixture( 'tagged-en.pdf' ), $secret ) );
		$this->remember_file( $secret );
		return $secret;
	}

	/**
	 * Asserts that a URL maps to outside_uploads and that its row is never read.
	 *
	 * @param string $url URL to map.
	 * @return void
	 */
	private function assert_refused( $url ) {
		$mapped = ( new Url_Mapper() )->map( $url );
		$this->assertIsArray( $mapped, $url );
		$this->assertSame( 'outside_uploads', $mapped['kind'], $url );
		$this->assertNull( $mapped['file_rel_path'], $url );

		$document = ( new Link_Discovery() )->document_for( $mapped );
		$row      = self::row( $document );
		$this->assertSame( 'outside_uploads', $row['scan_status'], $url );
		$this->assertSame( '', ( new Document_Analysis() )->analyse_row( $row ), $url . ': never analysed' );
		$row = self::row( $document );
		$this->assertNull( $row['file_sha1'], $url . ': the file was never read' );
		$this->assertNull( $row['file_size'], $url );
		$this->assertNull( $row['page_count'], $url );
	}

	/**
	 * S6: ../ in a link into uploads is refused before any file is opened.
	 */
	public function test_dot_dot_traversal_is_refused() {
		$this->secret_outside_uploads();
		$this->assert_refused( self::base_path() . '/../softglaze-pdft-secret.pdf' );
		$this->assert_refused( 'https://' . self::host() . self::base_path() . '/softglaze-pdft-tests/../../softglaze-pdft-secret.pdf' );
	}

	/**
	 * S6: %2e%2e%2f, decoded once, is refused the same way.
	 */
	public function test_encoded_traversal_is_refused() {
		$this->secret_outside_uploads();
		$this->assert_refused( self::base_path() . '/%2e%2e%2fsoftglaze-pdft-secret.pdf' );
		$this->assert_refused( self::base_path() . '/%2E%2E/softglaze-pdft-secret.pdf' );
		$this->assert_refused( self::base_path() . '/softglaze-pdft-tests%2f..%2f..%2fsoftglaze-pdft-secret.pdf' );
	}

	/**
	 * S6: backslash variants (..\ and %5c) are refused.
	 */
	public function test_backslash_traversal_is_refused() {
		$this->secret_outside_uploads();
		$this->assert_refused( self::base_path() . '/..\\softglaze-pdft-secret.pdf' );
		$this->assert_refused( self::base_path() . '/..%5csoftglaze-pdft-secret.pdf' );
		$this->assert_refused( self::base_path() . '/softglaze-pdft-tests\\..\\..\\softglaze-pdft-secret.pdf' );
	}

	/**
	 * S6: a symbolic link inside uploads that points outside is refused.
	 */
	public function test_symlink_inside_uploads_pointing_outside_is_refused() {
		$secret = $this->secret_outside_uploads();
		$link   = wp_upload_dir()['basedir'] . '/softglaze-pdft-tests/link-to-secret.pdf';
		wp_mkdir_p( dirname( $link ) );
		if ( ! $this->symbolic_link_works( $secret, $link ) ) {
			$this->markTestSkipped( 'This platform cannot create a symbolic link that resolves (php-wasm on a Windows host folder); it runs on Linux.' );
		}

		$this->assert_refused( self::base_path() . '/softglaze-pdft-tests/link-to-secret.pdf' );
	}

	/**
	 * A stored file_rel_path that leaves uploads is refused again at analysis time.
	 */
	public function test_analysis_contains_a_tampered_linked_path() {
		$this->secret_outside_uploads();
		$mapped = ( new Url_Mapper() )->map( self::base_path() . '/softglaze-pdft-tests/plain.pdf' );
		$id     = ( new Link_Discovery() )->document_for( $mapped );
		self::set_columns(
			$id,
			array(
				'file_rel_path' => '../softglaze-pdft-secret.pdf',
				'scan_status'   => 'queued',
			)
		);

		( new Document_Analysis() )->analyse_document( $id );
		$row = self::row( $id );
		$this->assertSame( array( 'outside_uploads', 'outside_uploads' ), array( $row['scan_status'], $row['scan_error'] ) );
		$this->assertNull( $row['file_sha1'] );
	}

	/**
	 * Multisite: a site's uploads live under uploads/sites/N; a link to that path is the site's
	 * own file, and a link to the main site's uploads is outside this site's uploads.
	 *
	 * @group multisite
	 */
	public function test_multisite_uploads_sites_path() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$main_base = self::base_path();
		$blog_id   = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		try {
			// As on a network-activated install; the plugin is loaded for the main site only in this suite.
			Installer::install();
			$base = self::base_path();
			$this->assertSame( $main_base . '/sites/' . $blog_id, $base );

			$file   = $this->import_file( self::fixture( 'tagged-en.pdf' ), 'softglaze-pdft-tests/2019/05/site-agenda.pdf' );
			$mapper = new Url_Mapper();
			$mapped = $mapper->map( $base . '/softglaze-pdft-tests/2019/05/site-agenda.pdf' );
			$this->assertSame( 'media', $mapped['kind'] );
			$this->assertSame( $file['attachment'], $mapped['attachment_id'] );
			$this->assertSame( $file['document'], ( new Link_Discovery() )->document_for( $mapped ) );

			$plain = wp_upload_dir()['basedir'] . '/softglaze-pdft-tests/ftp/site-notice.pdf';
			wp_mkdir_p( dirname( $plain ) );
			$this->assertTrue( copy( self::fixture( 'untagged-en.pdf' ), $plain ) );
			$this->remember_file( $plain );
			$linked = $mapper->map( 'http://' . self::host() . $base . '/softglaze-pdft-tests/ftp/site-notice.pdf' );
			$this->assertSame( array( 'linked_local', 'softglaze-pdft-tests/ftp/site-notice.pdf' ), array( $linked['kind'], $linked['file_rel_path'] ) );

			$this->assertSame( 'outside_uploads', $mapper->map( $main_base . '/softglaze-pdft-tests/2019/05/site-agenda.pdf' )['kind'], 'the main site\'s uploads are not this site\'s' );
			$this->assertSame( 'outside_uploads', $mapper->map( $base . '/../2/x.pdf' )['kind'] );
		} finally {
			restore_current_blog();
		}

		$this->assertTrue( is_file( wp_upload_dir()['basedir'] . '/sites/' . $blog_id . '/softglaze-pdft-tests/ftp/site-notice.pdf' ), 'the other site\'s file sits inside the main site\'s uploads folder' );
		$this->assertSame( 'outside_uploads', ( new Url_Mapper() )->map( $main_base . '/sites/' . $blog_id . '/softglaze-pdft-tests/ftp/site-notice.pdf' )['kind'], 'seen from the main site, another site\'s uploads are not this site\'s' );
	}

	/**
	 * Rows in the documents table of the current site.
	 *
	 * @return int
	 */
	private function count_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new Repository() )->table_name() ) );
	}
}
