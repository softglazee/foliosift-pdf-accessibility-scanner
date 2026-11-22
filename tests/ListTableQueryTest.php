<?php
/**
 * The Documents list's view state and its SQL, S4,
 * the per-page Screen Option and the Re-analyse bulk handler.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Actions;
use SoftGlaze\PdfTriage\Admin\Documents_Screen;
use SoftGlaze\PdfTriage\Admin\Menu;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;

/**
 * Filters, search, sort and paging are allow-listed and reach the database only as bound
 * values of one fixed prepared statement.
 */
class ListTableQueryTest extends WP_UnitTestCase {

	/**
	 * Document IDs by short name.
	 *
	 * @var array<string, int>
	 */
	private $ids = array();

	/**
	 * Queries on the documents table seen through the `query` filter.
	 *
	 * @var string[]
	 */
	private $queries = array();

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $globals_before = array();

	/**
	 * A known set of rows, and the query recorder.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'     => $_GET,
			'post'    => $_POST,
			'request' => $_REQUEST,
			'method'  => isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null,
		);
		_set_cron_array( array() );
		delete_option( 'softglaze_pdft_scan_state' );
		delete_option( 'softglaze_pdft_lock' );
		delete_option( 'softglaze_pdft_settings' );

		$rows = array(
			'tagged'     => array( 'media', 'analysed', 'tagged.pdf', 1, 'Board Agenda', 'en-US', 'full', 0, 0, 3000, 3, '2019-03-01 10:00:00', 1, 1 ),
			'untagged'   => array( 'media', 'analysed', 'untagged.pdf', 0, null, null, 'full', 0, 0, 9000, 2, '2020-05-05 10:00:00', 2, 3 ),
			'partly'     => array( 'media', 'analysed', 'partly.pdf', 2, 'Partly', 'es', 'partial', 0, 0, 1000, 5, '2018-01-01 10:00:00', 0, 1 ),
			'scanned'    => array( 'linked_local', 'analysed', 'scanned.pdf', 0, null, null, 'none', 1, 0, 5000, 1, null, 0, 0 ),
			'form'       => array( 'media', 'analysed', 'form.pdf', 0, 'Permit form', 'en', 'full', 0, 1, 7000, 1, '2027-05-10 10:00:00', 1, 1 ),
			'secret'     => array( 'media', 'encrypted', 'secret.pdf', null, null, null, null, null, null, 2000, null, '2017-02-02 10:00:00', 0, 0 ),
			'broken'     => array( 'media', 'corrupt', 'broken.pdf', null, null, null, null, null, null, 100, null, '2016-01-01 10:00:00', 0, 0 ),
			'remote'     => array( 'external', 'external', 'remote.pdf', null, null, null, null, null, null, null, null, null, 1, 1 ),
			'percent'    => array( 'media', 'analysed', 'percent-100%.pdf', 1, '100% sure_thing', 'en', 'full', 0, 0, 4000, 4, '2021-01-01 10:00:00', 0, 0 ),
			'underscore' => array( 'media', 'analysed', 'under_score.pdf', 1, 'Plain', 'en', 'full', 0, 0, 6000, 6, '2022-01-01 10:00:00', 0, 0 ),
		);
		$repository = new Repository();
		foreach ( $rows as $name => $row ) {
			$url = 'external' === $row[0] ? 'https://example.org/docs/' . $row[2] : 'http://example.org/wp-content/uploads/2019/05/' . $row[2];
			$id  = $repository->upsert(
				array(
					'url_hash'       => sha1( 'list-test:' . $name ),
					'url'            => $url,
					'source'         => $row[0],
					'scan_status'    => $row[1],
					'file_rel_path'  => 'external' === $row[0] ? null : '2019/05/' . $row[2],
					'is_tagged'      => $row[3],
					'title'          => $row[4],
					'lang'           => $row[5],
					'text_layer'     => $row[6],
					'likely_scanned' => $row[7],
					'has_forms'      => $row[8],
					'file_size'      => $row[9],
					'page_count'     => $row[10],
					'uploaded_gmt'   => $row[11],
					'first_seen_gmt' => '2026-01-01 00:00:00',
					'usage_active'   => $row[12],
					'usage_total'    => $row[13],
				)
			);
			$this->assertIsInt( $id, $name );
			$this->ids[ $name ] = $id;
		}

		$this->queries = array();
		add_filter( 'query', array( $this, 'record_query' ), 999 );
	}

	/**
	 * Restores the request globals.
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'record_query' ), 999 );
		$_GET     = $this->globals_before['get'];
		$_POST    = $this->globals_before['post'];
		$_REQUEST = $this->globals_before['request'];
		if ( null === $this->globals_before['method'] ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->globals_before['method'];
		}
		unset( $GLOBALS['softglaze_pdft_last_die_status'] );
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
	 * The short names of IDs, in order.
	 *
	 * @param int[] $ids Document IDs.
	 * @return string[]
	 */
	private function names( array $ids ) {
		$by_id = array_flip( $this->ids );
		$names = array();
		foreach ( $ids as $id ) {
			$names[] = isset( $by_id[ $id ] ) ? $by_id[ $id ] : 'other:' . $id;
		}
		return $names;
	}

	/**
	 * Matching names for a view, in list order.
	 *
	 * @param array<string, mixed> $args View arguments.
	 * @return string[]
	 */
	private function view( array $args ) {
		return $this->names( ( new Document_Query( $args ) )->ids() );
	}

	/**
	 * The statement with every quoted value and number replaced, to compare its shape.
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	private static function shape( $sql ) {
		$sql = preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", '?', $sql );
		return preg_replace( '/\b\d+\b/', 'N', $sql );
	}

	/**
	 * Every signal value selects exactly its rows; not-analysed rows never match a signal of
	 * the file's content.
	 */
	public function test_signal_filters() {
		$expected = array(
			'untagged'       => array( 'untagged', 'scanned', 'form' ),
			'partly_tagged'  => array( 'partly' ),
			'tagged'         => array( 'tagged', 'percent', 'underscore' ),
			'no_title'       => array( 'untagged', 'scanned' ),
			'no_language'    => array( 'untagged', 'scanned' ),
			'no_text'        => array( 'scanned' ),
			'partial_text'   => array( 'partly' ),
			'likely_scanned' => array( 'scanned' ),
			'forms'          => array( 'form' ),
			'encrypted'      => array( 'secret' ),
			'not_read'       => array( 'broken' ),
		);
		foreach ( $expected as $signal => $names ) {
			$got = $this->view( array( 'signal' => $signal ) );
			sort( $got );
			sort( $names );
			$this->assertSame( $names, $got, 'signal=' . $signal );
		}
	}

	/**
	 * Source, analysis status, use and posted date select their rows; filters combine with AND.
	 */
	public function test_other_filters_and_combinations() {
		$this->assertSame( array( 'scanned' ), $this->view( array( 'source' => 'linked_local' ) ) );
		$this->assertSame( array( 'remote' ), $this->view( array( 'source' => 'external' ) ) );
		$this->assertSame( array( 'secret' ), $this->view( array( 'scan_status' => 'encrypted' ) ) );

		$active = $this->view( array( 'used' => 'active' ) );
		sort( $active );
		$this->assertSame( array( 'form', 'remote', 'tagged', 'untagged' ), $active );
		$this->assertSame( array( 'partly' ), $this->view( array( 'used' => 'inactive_only' ) ) );
		$none = $this->view( array( 'used' => 'none' ) );
		sort( $none );
		$this->assertSame( array( 'broken', 'percent', 'scanned', 'secret', 'underscore' ), $none );

		// A typical view: untagged and used on published pages, largest first.
		$this->assertSame(
			array( 'untagged', 'form' ),
			$this->view(
				array(
					'signal'  => 'untagged',
					'used'    => 'active',
					'orderby' => 'file_size',
					'order'   => 'desc',
				)
			)
		);

		// Posted dates are dates in the site's time zone; the linked row uses its first-seen date.
		$range = $this->view(
			array(
				'posted_from' => '2019-01-01',
				'posted_to'   => '2020-12-31',
				'orderby'     => 'uploaded_gmt',
				'order'       => 'asc',
			)
		);
		$this->assertSame( array( 'tagged', 'untagged' ), $range );
		$this->assertSame(
			array( 'scanned', 'remote', 'form' ),
			$this->view(
				array(
					'posted_from' => '2026-01-01',
					'orderby'     => 'uploaded_gmt',
					'order'       => 'asc',
				)
			),
			'Rows without an upload date use the date they were first seen.'
		);
	}

	/**
	 * The triage filters: suggestion, decision, status, assignee, the cut-off and "decision differs
	 * from suggestion", whose basis comparison must treat NULL as a value of its own (a NULL basis
	 * equals a NULL basis and differs from any set one).
	 */
	public function test_triage_filters_and_decision_differs() {
		global $wpdb;

		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$set  = array(
			'tagged'     => array( 'fix', null, 'fix', null, 'in_progress', $user ),
			'untagged'   => array( 'fix', null, 'probably_exempt', 'preexisting_document', 'with_vendor', null ),
			'partly'     => array( 'probably_exempt', 'preexisting_document', 'probably_exempt', 'preexisting_document', 'not_started', null ),
			'scanned'    => array( 'probably_exempt', 'archived_content', 'probably_exempt', 'preexisting_document', 'not_started', null ),
			'form'       => array( null, null, 'archive_candidate', null, 'not_started', null ),
			'secret'     => array( 'needs_answers', null, 'undecided', null, 'not_started', null ),
			'broken'     => array( 'probably_exempt', null, 'probably_exempt', null, 'not_started', null ),
			'remote'     => array( 'probably_exempt', 'archived_content', 'probably_exempt', null, 'not_started', null ),
			'percent'    => array( 'probably_exempt', null, 'probably_exempt', 'other_exception', 'not_started', null ),
			'underscore' => array( null, null, 'undecided', null, 'not_started', null ),
		);
		foreach ( $set as $name => $values ) {
			$wpdb->update(
				( new Repository() )->table_name(),
				array(
					'suggestion'       => $values[0],
					'suggestion_basis' => $values[1],
					'triage'           => $values[2],
					'triage_basis'     => $values[3],
					'workflow_status'  => $values[4],
					'assignee'         => $values[5],
				),
				array( 'id' => $this->ids[ $name ] )
			);
		}
		$sorted = function ( array $args ) {
			$names = $this->view( $args );
			sort( $names );
			return $names;
		};

		// A decision differs when one is recorded and the suggestion is missing, another value, or the same with another basis (NULL included).
		$this->assertSame( array( 'form', 'percent', 'remote', 'scanned', 'untagged' ), $sorted( array( 'differs' => 'yes' ) ) );
		$this->assertSame( array( 'tagged', 'untagged' ), $sorted( array( 'suggestion' => 'fix' ) ) );
		$this->assertSame( array( 'form', 'underscore' ), $sorted( array( 'suggestion' => 'none' ) ) );
		$this->assertSame( array( 'secret' ), $sorted( array( 'suggestion' => 'needs_answers' ) ) );
		$this->assertSame( array( 'broken', 'partly', 'percent', 'remote', 'scanned', 'untagged' ), $sorted( array( 'decision' => 'probably_exempt' ) ) );
		$this->assertSame( array( 'secret', 'underscore' ), $sorted( array( 'decision' => 'undecided' ) ) );
		$this->assertSame( array( 'tagged' ), $sorted( array( 'workflow' => 'in_progress' ) ) );
		$this->assertSame( array( 'tagged' ), $sorted( array( 'assignee' => (string) $user ) ) );
		$this->assertCount( 9, $this->view( array( 'assignee' => 'none' ) ) );
		$this->assertSame( array( 'untagged' ), $sorted( array( 'differs' => 'yes', 'workflow' => 'with_vendor' ) ) );

		// The cut-off filter is ignored while no profile is set, then splits at 2027-04-26 00:00 site time.
		$this->assertCount( 10, $this->view( array( 'cutoff' => 'after' ) ) );
		update_option( 'softglaze_pdft_settings', array( 'rule_profile' => 'us_title2_large' ) );
		$this->assertSame( array( 'form' ), $sorted( array( 'cutoff' => 'after' ) ) );
		$this->assertCount( 9, $this->view( array( 'cutoff' => 'before' ) ) );
		$this->assertNotContains( 'form', $this->view( array( 'cutoff' => 'before' ) ) );
	}

	/**
	 * Every sort in both directions; rows without a value come last either way; ties by ID.
	 */
	public function test_sorting() {
		$this->assertSame(
			array( 'untagged', 'form', 'underscore', 'scanned', 'percent', 'tagged', 'secret', 'partly', 'broken', 'remote' ),
			$this->view(
				array(
					'orderby' => 'file_size',
					'order'   => 'desc',
				)
			)
		);
		$this->assertSame(
			array( 'broken', 'partly', 'secret', 'tagged', 'percent', 'scanned', 'underscore', 'form', 'untagged', 'remote' ),
			$this->view(
				array(
					'orderby' => 'file_size',
					'order'   => 'asc',
				)
			)
		);
		$pages = $this->view(
			array(
				'orderby' => 'page_count',
				'order'   => 'desc',
			)
		);
		$this->assertSame( array( 'underscore', 'partly', 'percent', 'tagged', 'untagged', 'scanned', 'form' ), array_slice( $pages, 0, 7 ) );
		$this->assertSame( array( 'secret', 'broken', 'remote' ), array_slice( $pages, 7 ), 'No page count: last, in ID order.' );

		$used = $this->view(
			array(
				'orderby' => 'usage_active',
				'order'   => 'desc',
			)
		);
		$this->assertSame( 'untagged', $used[0] );

		// Without a valid sort: priority first (none yet), then the order the files were found.
		$this->assertSame( array_keys( $this->ids ), $this->view( array() ) );
		$this->assertSame( 'priority_score', ( new Document_Query( array() ) )->args()['orderby'] );
		$this->assertSame( 'DESC', ( new Document_Query( array() ) )->args()['order'] );

		foreach ( Document_Query::ORDERBY as $orderby ) {
			foreach ( array( 'asc', 'desc' ) as $order ) {
				$names = $this->view(
					array(
						'orderby' => $orderby,
						'order'   => $order,
					)
				);
				$this->assertCount( 10, $names, $orderby . ' ' . $order );
			}
		}
	}

	/**
	 * Orderby outside the allow-list and order outside ASC/DESC fall back to the default.
	 */
	public function test_sort_outside_the_allow_list_falls_back() {
		$default = $this->view( array() );
		foreach ( array( 'id', 'title', 'id;DROP TABLE wp_softglaze_pdft_documents', 'file_size DESC, (SELECT 1)', 'RAND()', array( 'file_size' ) ) as $orderby ) {
			$query = new Document_Query( array( 'orderby' => $orderby ) );
			$this->assertSame( 'priority_score', $query->args()['orderby'], wp_json_encode( $orderby ) );
			$this->assertSame( $default, $this->names( $query->ids() ) );
		}
		foreach ( array( 'DESC,(SELECT 1)', 'sideways', '', array( 'asc' ) ) as $order ) {
			$query = new Document_Query(
				array(
					'orderby' => 'file_size',
					'order'   => $order,
				)
			);
			$this->assertSame( 'DESC', $query->args()['order'], wp_json_encode( $order ) );
		}
		$query = new Document_Query(
			array(
				'orderby' => 'file_size',
				'order'   => 'ASC',
			)
		);
		$this->assertSame( 'ASC', $query->args()['order'] );
	}

	/**
	 * Search finds file names and titles and treats %, _ and \ as text (LIKE escaped).
	 */
	public function test_search_escapes_like_wildcards() {
		$this->assertSame( array( 'tagged' ), $this->view( array( 's' => 'Board' ) ), 'Title.' );
		$this->assertSame( array( 'scanned' ), $this->view( array( 's' => 'scanned.pdf' ) ), 'File name.' );
		$this->assertSame( array( 'remote' ), $this->view( array( 's' => 'example.org/docs' ) ), 'Address of a linked file.' );

		$this->queries = array();
		$this->assertSame( array( 'percent' ), $this->view( array( 's' => '%' ) ), 'A percent sign matches only itself.' );
		$this->assertStringContainsString( "LIKE '%\\\\%%'", implode( "\n", $this->queries ), 'The LIKE pattern is escaped.' );

		$this->assertSame( array( 'percent', 'underscore' ), $this->view( array( 's' => '_' ) ), 'An underscore matches only itself.' );
		$this->assertSame( array(), $this->view( array( 's' => '\\' ) ), 'A backslash matches only itself.' );

		global $wpdb;
		$this->assertSame( array(), $this->view( array( 's' => '%_\'"\\' ) ) );
		$this->assertSame( '', $wpdb->last_error );

		$long = ( new Document_Query( array( 's' => str_repeat( 'a', 300 ) ) ) )->args()['s'];
		$this->assertSame( Document_Query::SEARCH_LENGTH, mb_strlen( $long ) );
	}

	/**
	 * S4: injection strings change nothing; the SQL statement keeps the same shape whatever the
	 * filters are, because every value is a bound placeholder.
	 */
	public function test_injection_strings_change_nothing() {
		global $wpdb;
		$table  = ( new Repository() )->table_name();
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$all    = $this->view( array() );

		$hostile = array(
			'signal'      => "untagged' OR 1=1 -- ",
			'source'      => 'media) OR (1=1',
			'scan_status' => array( 'analysed' ),
			'used'        => '1;DELETE FROM wp_options',
			'posted_from' => "2019-01-01' OR '1'='1",
			'posted_to'   => '2019-02-30',
			'orderby'     => 'id;DROP TABLE ' . $table,
			'order'       => 'DESC,(SELECT 1)',
			'paged'       => '-3',
		);
		$this->queries = array();
		$query         = new Document_Query( $hostile );
		$this->assertSame( $all, $this->names( $query->ids() ) );
		foreach ( array( 'signal', 'source', 'scan_status', 'used', 'posted_from', 'posted_to', 's' ) as $key ) {
			$this->assertSame( '', $query->args()[ $key ], $key );
		}
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( $before, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ), 'Table intact.' );
		$sql = implode( "\n", $this->queries );
		foreach ( array( 'DROP', 'DELETE', 'SELECT 1', "OR 1=1", "'1'='1" ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $sql );
		}

		// The same statement, whatever the view.
		$this->queries = array();
		( new Document_Query( array() ) )->ids();
		$plain = self::shape( $this->queries[0] );
		$this->queries = array();
		( new Document_Query(
			array(
				'signal'      => 'untagged',
				'source'      => 'media',
				'scan_status' => 'analysed',
				'used'        => 'active',
				'posted_from' => '2019-01-01',
				'posted_to'   => '2020-01-01',
				's'           => 'x',
				'orderby'     => 'file_size',
				'order'       => 'asc',
			)
		) )->ids();
		$this->assertSame( $plain, self::shape( $this->queries[0] ) );
		$this->assertStringContainsString( "CASE 'untagged' WHEN '' THEN 1", $this->queries[0], 'The value is bound.' );
		$this->assertStringContainsString( "WHEN 'untagged' THEN d.scan_status = 'analysed' AND d.is_tagged = 0", $this->queries[0], 'The condition is fixed text.' );
	}

	/**
	 * The request is read key by key; paging is clamped to the last page.
	 */
	public function test_request_reading_and_paging() {
		$_GET = array(
			'page'    => 'softglaze-pdft',
			'tab'     => 'documents',
			'signal'  => 'UNTAGGED',
			'orderby' => 'file_size',
			'order'   => 'asc',
			'paged'   => '2',
			's'       => "  form\n ",
		);
		$args = Document_Query::from_request();
		$this->assertSame( 'untagged', $args['signal'] );
		$this->assertSame( 'file_size', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
		$this->assertSame( 2, $args['paged'] );
		$this->assertSame( 'form', $args['s'] );

		$query = new Document_Query(
			array(
				'orderby' => 'file_size',
				'order'   => 'desc',
				'paged'   => 2,
			)
		);
		$page  = $query->page( 3 );
		$this->assertSame( 10, $page['total'] );
		$this->assertSame( 4, $page['pages'] );
		$this->assertSame( 2, $page['page'] );
		$this->assertSame( array( 'scanned', 'percent', 'tagged' ), $this->names( array_map( 'intval', wp_list_pluck( $page['rows'], 'id' ) ) ) );

		$last = ( new Document_Query( array( 'paged' => 99 ) ) )->page( 3 );
		$this->assertSame( 4, $last['page'] );
		$this->assertCount( 1, $last['rows'] );

		$this->assertSame(
			array(
				'signal'  => 'untagged',
				'orderby' => 'file_size',
			),
			Document_Query::view_args(
				Document_Query::sanitize(
					array(
						'signal'  => 'untagged',
						'orderby' => 'file_size',
						'order'   => 'desc',
						'paged'   => 1,
					)
				)
			),
			'Only values that differ from the default go into a URL.'
		);
	}

	/**
	 * The per-page Screen Option is saved through its own filter, within 1-200.
	 */
	public function test_per_page_screen_option() {
		( new Menu() )->register();
		$this->assertNotFalse( has_filter( 'set_screen_option_softglaze_pdft_per_page' ) );
		$this->assertSame( 50, Documents_Screen::save_per_page( false, 'softglaze_pdft_per_page', '50' ) );
		$this->assertFalse( Documents_Screen::save_per_page( false, 'softglaze_pdft_per_page', '0' ) );
		$this->assertFalse( Documents_Screen::save_per_page( false, 'softglaze_pdft_per_page', '201' ) );
		$this->assertFalse( Documents_Screen::save_per_page( false, 'softglaze_pdft_per_page', 'many' ) );
		$this->assertSame( 'kept', Documents_Screen::save_per_page( 'kept', 'some_other_page', '50' ), 'Other options pass through.' );
	}

	/**
	 * Prepares an admin-post request to the bulk handler.
	 *
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $fields POST fields.
	 * @param string|null          $nonce  Nonce, or null for none.
	 * @return void
	 */
	private static function bulk_post( $method, array $fields, $nonce ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_POST                     = $fields;
		if ( null !== $nonce ) {
			$_POST['_wpnonce'] = $nonce;
		}
		$_REQUEST = $_POST;
	}

	/**
	 * Runs the bulk handler: the wp_die() status, or the redirect URL.
	 *
	 * @return array{died: int|null, url: string|null}
	 */
	private static function run_bulk() {
		try {
			return array(
				'died' => null,
				'url'  => Actions::process_bulk_request(),
			);
		} catch ( WPDieException $e ) {
			return array(
				'died' => (int) $GLOBALS['softglaze_pdft_last_die_status'],
				'url'  => null,
			);
		}
	}

	/**
	 * Records the HTTP status wp_die() was called with, then lets the test handler throw.
	 */
	private function track_die_status() {
		$GLOBALS['softglaze_pdft_last_die_status'] = null;
		add_filter(
			'wp_die_handler',
			static function ( $handler ) {
				return static function ( $message, $title, $args ) use ( $handler ) {
					if ( is_int( $args ) ) {
						$status = $args;
					} elseif ( is_array( $args ) && isset( $args['response'] ) ) {
						$status = (int) $args['response'];
					} else {
						$status = 500;
					}
					$GLOBALS['softglaze_pdft_last_die_status'] = $status;
					call_user_func( $handler, $message, $title, $args );
				};
			},
			20
		);
	}

	/**
	 * Scan status and attempts of every row.
	 *
	 * @return array<string, string>
	 */
	private function statuses() {
		$repository = new Repository();
		$out        = array();
		foreach ( $this->ids as $name => $id ) {
			$row          = $repository->get( $id );
			$out[ $name ] = $row['scan_status'] . '/' . $row['scan_attempts'];
		}
		return $out;
	}

	/**
	 * S1-S3 for the bulk form: POST only, a valid nonce, the plugin capability, a known action.
	 */
	public function test_bulk_handler_needs_post_nonce_and_capability() {
		$this->track_die_status();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$before = $this->statuses();
		$fields = array(
			'softglaze_pdft_bulk_action' => 'reanalyse',
			'softglaze_pdft_ids'         => array( (string) $this->ids['tagged'] ),
		);

		wp_set_current_user( $admin );
		self::bulk_post( 'GET', $fields, wp_create_nonce( Actions::BULK_NONCE ) );
		$this->assertSame( 405, self::run_bulk()['died'], 'GET is refused.' );

		self::bulk_post( 'POST', $fields, null );
		$this->assertSame( 403, self::run_bulk()['died'], 'A missing nonce is refused.' );

		self::bulk_post( 'POST', $fields, 'not-a-nonce' );
		$this->assertSame( 403, self::run_bulk()['died'], 'A wrong nonce is refused.' );

		wp_set_current_user( $editor );
		self::bulk_post( 'POST', $fields, wp_create_nonce( Actions::BULK_NONCE ) );
		$this->assertSame( 403, self::run_bulk()['died'], 'An editor is refused even with a nonce of their own.' );

		wp_set_current_user( $admin );
		self::bulk_post( 'POST', array( 'softglaze_pdft_bulk_action' => 'apply_suggestions' ) + $fields, wp_create_nonce( Actions::BULK_NONCE ) );
		$this->assertSame( 400, self::run_bulk()['died'], 'An unknown action is refused.' );

		$this->assertSame( $before, $this->statuses(), 'Nothing changed.' );
		$this->assertSame( 'idle', Queue_Runner::get_state()['phase'] );
	}

	/**
	 * Re-analyse queues the selected files that are read on this server, starts an
	 * analysis-only run, and returns to the same view on our own admin URL.
	 */
	public function test_bulk_reanalyse_queues_and_returns_to_the_view() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$before = $this->statuses();

		self::bulk_post(
			'POST',
			array(
				'softglaze_pdft_bulk_action'  => '-1',
				'softglaze_pdft_bulk_action2' => 'reanalyse',
				'softglaze_pdft_bulk_apply'   => 'bottom',
				'softglaze_pdft_ids'          => array( (string) $this->ids['tagged'], (string) $this->ids['broken'], (string) $this->ids['remote'], '0', 'abc', '-' . $this->ids['secret'], (string) $this->ids['tagged'] ),
				'signal'                      => 'untagged',
				'orderby'                     => 'file_size',
				'order'                       => 'asc',
				'paged'                       => '2',
				's'                           => 'agenda',
				'_wp_http_referer'            => 'https://evil.example/steal',
			),
			wp_create_nonce( Actions::BULK_NONCE )
		);
		$url = Actions::process_bulk_request();

		$this->assertSame( wp_parse_url( admin_url(), PHP_URL_HOST ), wp_parse_url( $url, PHP_URL_HOST ), 'Stays on this site.' );
		$this->assertStringStartsWith( admin_url( 'upload.php' ), $url );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'softglaze-pdft', $query['page'] );
		$this->assertSame( 'documents', $query['tab'] );
		$this->assertSame( 'untagged', $query['signal'] );
		$this->assertSame( 'file_size', $query['orderby'] );
		$this->assertSame( 'asc', $query['order'] );
		$this->assertSame( '2', $query['paged'] );
		$this->assertSame( 'agenda', $query['s'] );
		$this->assertSame( 'reanalyse_started', $query['softglaze_pdft_notice'] );
		$this->assertSame( '3', $query['softglaze_pdft_count'], 'tagged, broken and secret (the negative ID read as absint).' );
		$this->assertSame( '1', $query['softglaze_pdft_skipped'], 'The external file is not read on this server.' );

		$after = $this->statuses();
		$this->assertSame( 'queued/0', $after['tagged'] );
		$this->assertSame( 'queued/0', $after['broken'] );
		$this->assertSame( 'queued/0', $after['secret'] );
		$this->assertSame( $before['remote'], $after['remote'] );
		$this->assertSame( $before['untagged'], $after['untagged'], 'Not selected.' );

		$state = Queue_Runner::get_state();
		$this->assertSame( 'analyse', $state['phase'] );
		$this->assertSame( 'analyse_only', $state['mode'] );
		$this->assertNotFalse( wp_next_scheduled( Queue_Runner::BATCH_HOOK ) );
	}

	/**
	 * No action chosen, nothing selected, or a scan in progress: an inline message and no change
	 * beyond the queued rows.
	 */
	public function test_bulk_messages() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$before = $this->statuses();

		self::bulk_post(
			'POST',
			array(
				'softglaze_pdft_bulk_action' => '-1',
				'softglaze_pdft_ids'         => array( (string) $this->ids['tagged'] ),
			),
			wp_create_nonce( Actions::BULK_NONCE )
		);
		$this->assertStringContainsString( 'softglaze_pdft_notice=bulk_choose', Actions::process_bulk_request() );

		self::bulk_post( 'POST', array( 'softglaze_pdft_bulk_action' => 'reanalyse' ), wp_create_nonce( Actions::BULK_NONCE ) );
		$this->assertStringContainsString( 'softglaze_pdft_notice=bulk_no_items', Actions::process_bulk_request() );
		$this->assertSame( $before, $this->statuses() );

		( new Queue_Runner() )->start( $admin );
		self::bulk_post(
			'POST',
			array(
				'softglaze_pdft_bulk_action' => 'reanalyse',
				'softglaze_pdft_ids'         => array( (string) $this->ids['untagged'] ),
			),
			wp_create_nonce( Actions::BULK_NONCE )
		);
		$url = Actions::process_bulk_request();
		$this->assertStringContainsString( 'softglaze_pdft_notice=reanalyse_running', $url );
		$this->assertSame( 'discover_media', Queue_Runner::get_state()['phase'], 'The scan in progress is left alone.' );
		$this->assertSame( 'queued/0', $this->statuses()['untagged'] );
	}
}
