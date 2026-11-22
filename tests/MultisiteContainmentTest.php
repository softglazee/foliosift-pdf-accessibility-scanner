<?php
/**
 * On a network's main site, uploads/sites/N/ holds the other sites' files. Upload_Path refuses
 * them on the real path, after realpath(), so no spelling of a link or a stored path reaches them.
 * Multisite only: run with --multisite.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Upload_Path;
use SoftGlaze\PdfTriage\Url_Mapper;

/**
 * Other sites' uploads seen from the main site.
 */
class MultisiteContainmentTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Skips outside multisite.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	/**
	 * Removes the files the test wrote.
	 */
	public function tear_down() {
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * Writes a small PDF.
	 *
	 * @param string $path Absolute path.
	 * @return void
	 */
	private function write( $path ) {
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, "%PDF-1.4\n%%EOF\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->remember_file( $path );
	}

	/**
	 * Every spelling of a path into sites/2/ is refused on the main site; the main site's own
	 * files and a link mapped through Url_Mapper behave as before.
	 */
	public function test_the_main_site_never_reads_another_sites_files() {
		$this->assertTrue( is_main_site() );
		$uploads = wp_upload_dir();
		$this->write( $uploads['basedir'] . '/sites/2/2026/01/other-site.pdf' );
		$this->write( $uploads['basedir'] . '/softglaze-pdft-tests/own.pdf' );

		foreach ( array( 'sites/2/2026/01/other-site.pdf', 'sites//2/2026/01/other-site.pdf', 'softglaze-pdft-tests/../sites/2/2026/01/other-site.pdf', 'sites/./2/2026/01/other-site.pdf' ) as $relative ) {
			$this->assertSame(
				array(
					'path'   => null,
					'reason' => 'outside_uploads',
				),
				Upload_Path::resolve( $relative ),
				$relative
			);
		}
		// A case-insensitive disk finds the file under another case; it is refused there, missing elsewhere.
		$upper = Upload_Path::resolve( 'Sites/2/2026/01/other-site.pdf' );
		$this->assertNull( $upper['path'] );
		$this->assertContains( $upper['reason'], array( 'outside_uploads', 'missing' ) );

		$own = Upload_Path::resolve( 'softglaze-pdft-tests/own.pdf' );
		$this->assertNull( $own['reason'] );
		$this->assertSame( wp_normalize_path( realpath( $uploads['basedir'] . '/softglaze-pdft-tests/own.pdf' ) ), $own['path'] );

		// A doubled slash passes the check on the link text, not this one.
		$entry = ( new Url_Mapper( array() ) )->map( $uploads['baseurl'] . '/sites//2/2026/01/other-site.pdf' );
		$this->assertSame( 'outside_uploads', $entry['kind'] );
		$this->assertNull( $entry['path'] );
	}

	/**
	 * Another site reads its own files under uploads/sites/N/ as before.
	 */
	public function test_another_site_reads_its_own_files() {
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		try {
			$uploads = wp_upload_dir();
			$this->assertStringContainsString( '/sites/' . $blog, wp_normalize_path( $uploads['basedir'] ) );
			$this->write( $uploads['basedir'] . '/2026/01/site-file.pdf' );
			$resolved = Upload_Path::resolve( '2026/01/site-file.pdf' );
			$this->assertNull( $resolved['reason'] );
			$this->assertNotNull( $resolved['path'] );
		} finally {
			restore_current_blog();
		}
	}
}
