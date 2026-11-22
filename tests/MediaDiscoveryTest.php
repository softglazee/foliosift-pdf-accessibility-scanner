<?php
/**
 * The Media Library inventory and the document repository.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Repository;

/**
 * Discovery of PDF attachments, reruns, missing attachments and the repository it writes through.
 */
class MediaDiscoveryTest extends WP_UnitTestCase {

	/**
	 * Files this test wrote into the uploads folder, removed in tear_down().
	 *
	 * @var string[]
	 */
	private $written = array();

	/**
	 * Discovery is tested on its own: the upload hook (QueueRunnerTest) would record
	 * each attachment the factory creates before discovery runs. The test case restores hooks
	 * after each test.
	 */
	public function set_up() {
		parent::set_up();
		remove_action( 'add_attachment', array( Media_Discovery::class, 'on_add_attachment' ) );
	}

	/**
	 * Removes the files written by the test.
	 */
	public function tear_down() {
		foreach ( $this->written as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup of a file the test created.
			}
		}
		$this->written = array();
		parent::tear_down();
	}

	/**
	 * Creates PDF attachments with distinct upload paths and dates.
	 *
	 * @param int $count How many.
	 * @return int[] Attachment IDs in creation order.
	 */
	private function make_pdfs( $count ) {
		$ids = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = self::factory()->attachment->create_object(
				array(
					'file'           => sprintf( '2026/10/example-agenda-%03d.pdf', $i ),
					'post_mime_type' => 'application/pdf',
					'post_title'     => sprintf( 'Example County Board Agenda %d', $i ),
					'post_date'      => sprintf( '2026-%02d-%02d 09:30:00', 1 + ( $i % 9 ), 1 + ( $i % 27 ) ),
				)
			);
		}
		return $ids;
	}

	/**
	 * Creates attachments that are not PDFs.
	 *
	 * @param int $count How many.
	 * @return int[]
	 */
	private function make_others( $count ) {
		$ids   = array();
		$types = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'txt'  => 'text/plain',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'mp3'  => 'audio/mpeg',
		);
		$keys  = array_keys( $types );
		for ( $i = 0; $i < $count; $i++ ) {
			$ext   = $keys[ $i % count( $keys ) ];
			$ids[] = self::factory()->attachment->create_object(
				array(
					'file'           => sprintf( '2026/10/example-other-%02d.%s', $i, $ext ),
					'post_mime_type' => $types[ $ext ],
					'post_title'     => sprintf( 'Example other file %d', $i ),
				)
			);
		}
		return $ids;
	}

	/**
	 * Counts the INSERT and UPDATE statements sent to the documents table while a callback runs.
	 *
	 * @param callable $callback Code to run.
	 * @return int
	 */
	private static function writes_during( $callback ) {
		$table  = ( new Repository() )->table_name();
		$count  = 0;
		$filter = static function ( $query ) use ( &$count, $table ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|REPLACE|DELETE)\b/i', $query ) && false !== strpos( $query, $table ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$callback();
		remove_filter( 'query', $filter );
		return $count;
	}

	/**
	 * Number of rows in the documents table.
	 *
	 * @return int
	 */
	private static function row_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new Repository() )->table_name() ) );
	}

	/**
	 * F1: 50 PDFs and 10 other attachments give exactly 50 `media` rows.
	 */
	public function test_fifty_pdfs_and_ten_others_give_fifty_rows() {
		$pdfs   = $this->make_pdfs( 50 );
		$others = $this->make_others( 10 );
		$this->assertSame( 0, self::row_count() );

		$result = ( new Media_Discovery() )->run();

		$this->assertSame( 50, self::row_count() );
		$this->assertSame( 50, $result['found'] );
		$this->assertSame( 50, $result['inserted'] );
		$this->assertSame( 0, $result['missing'] );

		global $wpdb;
		$repository = new Repository();
		$stored     = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT attachment_id FROM %i ORDER BY attachment_id', $repository->table_name() ) ) );
		$this->assertSame( $pdfs, $stored );
		foreach ( $others as $other ) {
			$this->assertNull( $repository->get_by_attachment( $other ) );
		}
	}

	/**
	 * Each row carries the attachment's facts and the defaults of a new document.
	 */
	public function test_rows_carry_the_attachment_facts() {
		list( $id ) = $this->make_pdfs( 1 );
		$post       = get_post( $id );

		$before = gmdate( 'Y-m-d H:i:s', time() - 1 );
		( new Media_Discovery() )->run();
		$after = gmdate( 'Y-m-d H:i:s', time() + 1 );

		$row = ( new Repository() )->get_by_attachment( $id );
		$this->assertIsArray( $row );
		$this->assertSame( 'media', $row['source'] );
		$this->assertSame( 'queued', $row['scan_status'] );
		$this->assertSame( '2026/10/example-agenda-001.pdf', $row['file_rel_path'] );
		$this->assertSame( $post->post_date_gmt, $row['uploaded_gmt'] );
		$this->assertSame( wp_get_attachment_url( $id ), $row['url'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $row['url_hash'] );
		$this->assertGreaterThanOrEqual( $before, $row['first_seen_gmt'] );
		$this->assertLessThanOrEqual( $after, $row['first_seen_gmt'] );
		$this->assertNull( $row['file_size'], 'no file on disk and no size in the metadata' );
		$this->assertSame( 'undecided', $row['triage'] );
		$this->assertSame( 'not_started', $row['workflow_status'] );
	}

	/**
	 * The size comes from the attachment metadata, or else from the file inside uploads.
	 */
	public function test_file_size_from_metadata_or_from_the_file() {
		list( $from_meta, $from_disk, $outside ) = $this->make_pdfs( 3 );

		wp_update_attachment_metadata( $from_meta, array( 'filesize' => 123456 ) );

		$uploads = wp_upload_dir();
		$target  = $uploads['basedir'] . '/2026/10/example-agenda-002.pdf';
		wp_mkdir_p( dirname( $target ) );
		$this->assertTrue( copy( dirname( __DIR__ ) . '/dev/fixtures/pdf/smoke.pdf', $target ) );
		$this->written[] = $target;

		// A stored path that climbs out of uploads is never stat()ed.
		$escape = dirname( $uploads['basedir'] ) . '/escape-test.pdf';
		$this->assertTrue( copy( dirname( __DIR__ ) . '/dev/fixtures/pdf/smoke.pdf', $escape ) );
		$this->written[] = $escape;
		update_post_meta( $outside, '_wp_attached_file', '../escape-test.pdf' );

		( new Media_Discovery() )->run();
		$repository = new Repository();

		$this->assertSame( '123456', $repository->get_by_attachment( $from_meta )['file_size'] );
		$this->assertSame( (string) filesize( $target ), $repository->get_by_attachment( $from_disk )['file_size'] );
		$this->assertNull( $repository->get_by_attachment( $outside )['file_size'] );
	}

	/**
	 * A rerun finds the same 50 files, adds no row and writes nothing.
	 */
	public function test_rerun_adds_no_rows() {
		$this->make_pdfs( 50 );
		$this->make_others( 10 );
		$discovery = new Media_Discovery();
		$discovery->run();

		global $wpdb;
		$table      = ( new Repository() )->table_name();
		$first_seen = $wpdb->get_col( $wpdb->prepare( 'SELECT first_seen_gmt FROM %i ORDER BY id', $table ) );

		$result = null;
		$writes = self::writes_during(
			static function () use ( $discovery, &$result ) {
				$result = $discovery->run();
			}
		);

		$this->assertSame( 50, self::row_count() );
		$this->assertSame( 50, $result['found'] );
		$this->assertSame( 0, $result['inserted'] );
		$this->assertSame( 0, $writes, 'an unchanged library causes no write' );
		$this->assertSame( $first_seen, $wpdb->get_col( $wpdb->prepare( 'SELECT first_seen_gmt FROM %i ORDER BY id', $table ) ) );
	}

	/**
	 * A changed fact is written on the next run, and nothing else about the row changes.
	 */
	public function test_changed_attachment_is_updated_in_place() {
		list( $id ) = $this->make_pdfs( 1 );
		$discovery  = new Media_Discovery();
		$discovery->run();
		$repository = new Repository();
		$before     = $repository->get_by_attachment( $id );

		update_post_meta( $id, '_wp_attached_file', '2026/11/example-agenda-renamed.pdf' );
		$discovery->run();
		$after = $repository->get_by_attachment( $id );

		$this->assertSame( $before['id'], $after['id'] );
		$this->assertSame( '2026/11/example-agenda-renamed.pdf', $after['file_rel_path'] );
		$this->assertSame( $before['first_seen_gmt'], $after['first_seen_gmt'] );
		$this->assertSame( $before['scan_status'], $after['scan_status'] );
		$this->assertSame( 1, self::row_count() );
	}

	/**
	 * Pages hold at most 200 attachments and resume after the cursor (the last ID handled).
	 */
	public function test_pages_of_two_hundred_resume_after_the_cursor() {
		$ids       = $this->make_pdfs( 205 );
		$discovery = new Media_Discovery();

		$first = $discovery->discover_page( 0 );
		$this->assertSame( 200, $first['processed'] );
		$this->assertSame( $ids[199], $first['cursor'] );
		$this->assertFalse( $first['done'] );
		$this->assertSame( 200, self::row_count() );

		$second = $discovery->discover_page( $first['cursor'] );
		$this->assertSame( 5, $second['processed'] );
		$this->assertSame( $ids[204], $second['cursor'] );
		$this->assertTrue( $second['done'] );
		$this->assertSame( 205, self::row_count() );

		$third = $discovery->discover_page( $second['cursor'] );
		$this->assertSame( 0, $third['processed'] );
		$this->assertSame( $second['cursor'], $third['cursor'] );
		$this->assertTrue( $third['done'] );
	}

	/**
	 * Starting from a cursor in the middle handles only the attachments after it.
	 */
	public function test_cursor_in_the_middle_skips_earlier_attachments() {
		$ids = $this->make_pdfs( 50 );

		$page = ( new Media_Discovery() )->discover_page( $ids[24] );

		$this->assertSame( 25, $page['processed'] );
		$this->assertSame( 25, self::row_count() );
		$this->assertNull( ( new Repository() )->get_by_attachment( $ids[24] ) );
		$this->assertIsArray( ( new Repository() )->get_by_attachment( $ids[25] ) );
	}

	/**
	 * A deleted attachment's row is kept and becomes `missing`; the others are untouched.
	 */
	public function test_deleted_attachment_becomes_missing() {
		$ids       = $this->make_pdfs( 50 );
		$discovery = new Media_Discovery();
		$discovery->run();
		$repository = new Repository();
		$deleted    = $ids[10];
		$row_id     = $repository->get_by_attachment( $deleted )['id'];

		wp_delete_attachment( $deleted, true );
		$this->assertNull( get_post( $deleted ) );

		$result = $discovery->run();

		$this->assertSame( 50, self::row_count(), 'the row is kept' );
		$this->assertSame( 49, $result['found'] );
		$this->assertSame( 1, $result['missing'] );
		$row = $repository->get( (int) $row_id );
		$this->assertSame( 'missing', $row['scan_status'] );
		$this->assertSame( (string) $deleted, $row['attachment_id'] );
		$this->assertSame( 'queued', $repository->get_by_attachment( $ids[11] )['scan_status'] );

		$this->assertSame(
			array(
				'media' => array(
					'missing' => 1,
					'queued'  => 49,
				),
			),
			$repository->counts()
		);

		// Already missing: a further run changes nothing.
		$again  = null;
		$writes = self::writes_during(
			static function () use ( $discovery, &$again ) {
				$again = $discovery->run();
			}
		);
		$this->assertSame( 0, $again['missing'] );
		$this->assertSame( 0, $writes );
	}

	/**
	 * The missing check pages through rows by ID as well.
	 */
	public function test_missing_check_pages_by_row_id() {
		$ids       = $this->make_pdfs( 3 );
		$discovery = new Media_Discovery();
		$discovery->run();
		foreach ( $ids as $id ) {
			wp_delete_attachment( $id, true );
		}

		$page = $discovery->mark_missing_page( 0 );

		$this->assertSame( 3, $page['marked'] );
		$this->assertTrue( $page['done'] );
		$this->assertSame( array( 'media' => array( 'missing' => 3 ) ), ( new Repository() )->counts() );
	}

	/**
	 * Counts are grouped by source and scan status, with every value an integer.
	 */
	public function test_counts_group_by_source_and_status() {
		$repository = new Repository();
		$this->assertSame( array(), $repository->counts() );

		$this->make_pdfs( 3 );
		( new Media_Discovery() )->run();
		$repository->upsert(
			array(
				'url_hash' => sha1( 'https://example.org/policy.pdf' ),
				'url'      => 'https://example.org/policy.pdf',
				'source'   => 'external',
			)
		);

		$this->assertSame(
			array(
				'external' => array( 'queued' => 1 ),
				'media'    => array( 'queued' => 3 ),
			),
			$repository->counts()
		);
	}

	/**
	 * Upsert by url_hash inserts once and then updates the same row.
	 */
	public function test_upsert_by_url_hash() {
		$repository = new Repository();
		$hash       = sha1( 'https://example.org/wp-content/uploads/linked.pdf' );

		$id = $repository->upsert(
			array(
				'url_hash'      => $hash,
				'url'           => 'https://example.org/wp-content/uploads/linked.pdf',
				'source'        => 'linked_local',
				'file_rel_path' => 'linked.pdf',
			)
		);
		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );

		$again = $repository->upsert(
			array(
				'url_hash'  => $hash,
				'url'       => 'https://example.org/wp-content/uploads/linked.pdf',
				'source'    => 'linked_local',
				'file_size' => 4096,
			)
		);

		$this->assertSame( $id, $again );
		$this->assertSame( 1, self::row_count() );
		$row = $repository->get( $id );
		$this->assertSame( '4096', $row['file_size'] );
		$this->assertSame( 'linked.pdf', $row['file_rel_path'] );
		$this->assertNull( $row['attachment_id'] );
		$this->assertSame( $id, (int) $repository->get_by_url_hash( $hash )['id'] );
	}

	/**
	 * Upsert by attachment_id keeps first_seen_gmt and ignores columns that are not in the table.
	 */
	public function test_upsert_by_attachment_keeps_first_seen() {
		$repository = new Repository();

		$id = $repository->upsert(
			array(
				'attachment_id'  => 987654,
				'url_hash'       => sha1( 'attachment:987654' ),
				'url'            => 'https://example.org/wp-content/uploads/a.pdf',
				'first_seen_gmt' => '2026-01-02 03:04:05',
			)
		);
		$again = $repository->upsert(
			array(
				'attachment_id'  => 987654,
				'first_seen_gmt' => '2030-01-01 00:00:00',
				'file_size'      => 10,
				'not_a_column'   => 'ignored',
			)
		);

		$this->assertSame( $id, $again );
		$row = $repository->get( $id );
		$this->assertSame( '2026-01-02 03:04:05', $row['first_seen_gmt'] );
		$this->assertSame( '10', $row['file_size'] );
		$this->assertArrayNotHasKey( 'not_a_column', $row );
	}

	/**
	 * Without an attachment ID or a valid url_hash there is nothing to key the row on.
	 */
	public function test_upsert_needs_a_key() {
		$repository = new Repository();

		$this->assertFalse( $repository->upsert( array( 'url' => 'https://example.org/a.pdf' ) ) );
		$this->assertFalse(
			$repository->upsert(
				array(
					'url_hash' => 'not-a-sha1',
					'url'      => 'https://example.org/a.pdf',
				)
			)
		);
		$this->assertSame( 0, self::row_count() );
		$this->assertNull( $repository->get( 999999 ) );
	}

	/**
	 * Strings are stored as data, never as SQL.
	 */
	public function test_hostile_strings_are_stored_verbatim() {
		$repository = new Repository();
		$url        = "https://example.org/x'); DROP TABLE wp_posts; --.pdf";

		$id = $repository->upsert(
			array(
				'url_hash' => sha1( $url ),
				'url'      => $url,
				'source'   => 'external',
			)
		);

		$this->assertSame( $url, $repository->get( $id )['url'] );
	}

	/**
	 * Trashed attachments are not part of the inventory.
	 */
	public function test_trashed_attachments_are_skipped() {
		list( $kept, $trashed ) = $this->make_pdfs( 2 );
		wp_update_post(
			array(
				'ID'          => $trashed,
				'post_status' => 'trash',
			)
		);

		( new Media_Discovery() )->run();

		$this->assertIsArray( ( new Repository() )->get_by_attachment( $kept ) );
		$this->assertNull( ( new Repository() )->get_by_attachment( $trashed ) );
	}
}
