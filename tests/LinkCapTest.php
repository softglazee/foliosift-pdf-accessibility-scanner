<?php
/**
 * Bounds on link discovery: at most Content_Scanner::MAX_LINKS_PER_FIELD documents from one
 * field (twice as many addresses looked up), and a discovery unit that stops between posts or
 * custom field rows once the batch's time is used.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Content_Scanner;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Link_Discovery;
use SoftGlaze\PdfTriage\Media_Discovery;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Url_Mapper;

/**
 * Link caps and the time budget inside a discovery unit.
 */
class LinkCapTest extends WP_UnitTestCase {

	/**
	 * Fake time, in seconds.
	 *
	 * @var float
	 */
	private $now = 1800000000.0;

	/**
	 * Clean state; saving posts records nothing until a test asks.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Queue_Runner::STATE_OPTION );
		Queue_Runner::delete_lock();
		_set_cron_array( array() );
	}

	/**
	 * Clean state.
	 */
	public function tear_down() {
		Queue_Runner::delete_lock();
		delete_option( Queue_Runner::STATE_OPTION );
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * Content with one link per address.
	 *
	 * @param string[] $urls Addresses.
	 * @return string
	 */
	private static function links( array $urls ) {
		$html = '';
		foreach ( $urls as $index => $url ) {
			$html .= '<p><a href="' . esc_url( $url ) . '">Example document ' . $index . '</a></p>';
		}
		return $html;
	}

	/**
	 * 600 different PDFs in one post's content: the first 500 are recorded.
	 */
	public function test_one_field_gives_at_most_500_documents() {
		$urls = array();
		for ( $i = 0; $i < 600; $i++ ) {
			$urls[] = 'https://example.com/files/document-' . $i . '.pdf';
		}
		$entries = ( new Content_Scanner( new Url_Mapper( array() ) ) )->scan( self::links( $urls ) );

		$this->assertSame( 500, Content_Scanner::MAX_LINKS_PER_FIELD );
		$this->assertCount( 500, $entries );
		$this->assertSame( 'https://example.com/files/document-0.pdf', $entries[0]['url'] );
		$this->assertSame( 'https://example.com/files/document-499.pdf', $entries[499]['url'] );
	}

	/**
	 * 1,500 spellings of one local file (query strings) are one document; only the first 1,000
	 * addresses are looked up, each lookup being an attachment query.
	 */
	public function test_spellings_of_one_file_are_looked_up_at_most_twice_the_cap() {
		$uploads = wp_upload_dir();
		$urls    = array();
		for ( $i = 0; $i < 1500; $i++ ) {
			$urls[] = $uploads['baseurl'] . '/softglaze-pdft-tests/same.pdf?v=' . $i;
		}
		$lookups = 0;
		$count   = static function ( $post_id ) use ( &$lookups ) {
			++$lookups;
			return $post_id;
		};
		add_filter( 'attachment_url_to_postid', $count );
		$entries = ( new Content_Scanner( new Url_Mapper( array() ) ) )->scan( self::links( $urls ) );
		remove_filter( 'attachment_url_to_postid', $count );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'linked_local', $entries[0]['kind'] );
		$this->assertSame( 2 * Content_Scanner::MAX_LINKS_PER_FIELD, $lookups );
	}

	/**
	 * A post's custom fields together give at most 500 documents.
	 */
	public function test_custom_fields_of_one_post_give_at_most_500_documents() {
		update_option( Settings::OPTION, array_merge( Settings::defaults(), array( 'scan_custom_fields' => true ) ) );
		$post = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		for ( $field = 0; $field < 3; $field++ ) {
			$urls = array();
			for ( $i = 0; $i < 300; $i++ ) {
				$urls[] = 'https://example.com/fields/field-' . $field . '-' . $i . '.pdf';
			}
			add_post_meta( $post, 'example_links_' . $field, self::links( $urls ) );
		}
		Link_Discovery::on_after_insert_post( $post, get_post( $post ) );

		global $wpdb;
		$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d AND context = %s', $wpdb->prefix . 'softglaze_pdft_usage', 'post', $post, 'meta' ) );
		$this->assertSame( 500, $rows );
		$documents = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE url LIKE %s', $wpdb->prefix . 'softglaze_pdft_documents', $wpdb->esc_like( 'https://example.com/fields/' ) . '%' ) );
		$this->assertSame( 500, $documents, 'no document row past the cap' );
	}

	/**
	 * One unit of the content pass, then of the custom-field pass, stops after the first post or
	 * row once the batch's time is used, and the next unit goes on from there.
	 */
	public function test_a_discovery_unit_stops_when_the_batch_time_is_used() {
		update_option( Settings::OPTION, array_merge( Settings::defaults(), array( 'scan_custom_fields' => true ) ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$post = self::factory()->post->create( array( 'post_content' => self::links( array( 'https://example.com/unit/post-' . $i . '.pdf' ) ) ) );
			add_post_meta( $post, 'example_link', 'https://example.com/unit/meta-' . $i . '.pdf' );
		}
		$discovery = new Link_Discovery();
		$now       = current_time( 'mysql', true );
		$used      = static function () {
			return true;
		};

		foreach ( array( 'posts_page', 'meta_page' ) as $pass ) {
			$first = $discovery->$pass( 0, $now, $used );
			$this->assertSame( 1, $first['items'], $pass );
			$this->assertFalse( $first['done'], $pass );
			$rest = $discovery->$pass( $first['cursor'], $now );
			$this->assertTrue( $rest['done'], $pass );
			$all = $discovery->$pass( 0, $now );
			$this->assertSame( $all['items'], $first['items'] + $rest['items'], $pass );
		}
	}

	/**
	 * The runner passes its deadline to the unit: with each linking post taking 30 s of a 20 s
	 * cron budget, one tick of the content pass ends after the first of them.
	 */
	public function test_the_runner_ends_a_discovery_unit_at_the_batch_deadline() {
		$uploads = wp_upload_dir();
		$posts   = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$posts[] = self::factory()->post->create( array( 'post_content' => self::links( array( $uploads['baseurl'] . '/softglaze-pdft-tests/deadline-' . $i . '.pdf' ) ) ) );
		}
		$clock  = function () {
			return $this->now;
		};
		$runner = static function () use ( $clock ) {
			return new Queue_Runner( new Media_Discovery(), $clock, new Document_Analysis( null, null, $clock ) );
		};
		$runner()->start( 1, 'full' );
		for ( $i = 0; $i < 10 && 'discover_links' !== Queue_Runner::get_state()['phase']; $i++ ) {
			$runner()->tick( 'cron' );
		}
		$this->assertSame( 'discover_links', Queue_Runner::get_state()['phase'] );

		// Each local link is one attachment lookup; here each takes 30 s.
		$slow = function ( $post_id ) {
			$this->now += 30;
			return $post_id;
		};
		add_filter( 'attachment_url_to_postid', $slow );
		$runner()->tick( 'cron' );
		remove_filter( 'attachment_url_to_postid', $slow );

		$state = Queue_Runner::get_state();
		$this->assertSame( 'discover_links', $state['phase'] );
		$this->assertSame( $posts[0], $state['cursor']['post'], 'the unit stopped after the first post that used the time' );
	}
}
