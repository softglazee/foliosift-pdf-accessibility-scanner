<?php
/**
 * Staff decisions, answers, notes, the audit log, the bulk actions and the background
 * recompute of the suggestions (S1, S2, S3, S5, S10 and S18).
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Actions;
use SoftGlaze\PdfTriage\Admin\Bulk_Screen;
use SoftGlaze\PdfTriage\Admin\Document_Screen;
use SoftGlaze\PdfTriage\Admin\Documents_List_Table;
use SoftGlaze\PdfTriage\Document_Analysis;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Log_Repository;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Suggestions;
use SoftGlaze\PdfTriage\Triage;
use SoftGlaze\PdfTriage\Workflow;

/**
 * Every staff change is logged with its user and time, notes are append-only, bulk "Set decision"
 * needs its confirmation, and nothing copies a suggestion into a decision.
 */
class WorkflowTest extends WP_UnitTestCase {

	use Softglaze_Pdft_Fixture_Uploads;

	/**
	 * Document IDs by short name.
	 *
	 * @var array<string, int>
	 */
	private $ids = array();

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private $admin = 0;

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $globals_before = array();

	/**
	 * Statements on the documents table seen through the `query` filter while recording.
	 *
	 * @var string[]|null
	 */
	private $queries = null;

	/**
	 * Fake clock of the runner.
	 *
	 * @var float
	 */
	private $now = 1800000000.0;

	/**
	 * Seconds the fake clock moves on every read.
	 *
	 * @var float
	 */
	private $step = 0.0;

	/**
	 * Four rows under the "50,000 or more" profile in America/Chicago, their suggestions worked out.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'     => $_GET,
			'post'    => $_POST,
			'request' => $_REQUEST,
			'server'  => $_SERVER,
		);
		_set_cron_array( array() );
		update_option( 'timezone_string', 'America/Chicago' );
		delete_option( 'softglaze_pdft_lock' );
		delete_option( 'softglaze_pdft_settings' );
		update_option( Settings::OPTION, array( 'rule_profile' => 'us_title2_large' ) );
		// Saving the profile asked for a background recompute; each test starts from an idle runner.
		delete_option( 'softglaze_pdft_scan_state' );
		_set_cron_array( array() );

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );

		$rows       = array(
			// name => source, status, uploaded, has_forms, usage_active, usage_total, is_tagged.
			'agenda' => array( 'media', 'analysed', '2019-03-01 15:00:00', 0, 1, 1, 0 ),
			'form'   => array( 'media', 'analysed', '2019-03-01 15:00:00', 1, 2, 2, 0 ),
			'new'    => array( 'media', 'analysed', '2027-05-10 15:00:00', 0, 1, 1, 1 ),
			'remote' => array( 'external', 'external', null, null, 1, 1, null ),
		);
		$repository = new Repository();
		foreach ( $rows as $name => $row ) {
			$id = $repository->upsert(
				array(
					'url_hash'       => sha1( 'workflow-test:' . $name ),
					'url'            => 'external' === $row[0] ? 'https://example.net/docs/' . $name . '.pdf' : 'http://example.org/wp-content/uploads/2019/03/' . $name . '.pdf',
					'source'         => $row[0],
					'scan_status'    => $row[1],
					'file_rel_path'  => 'external' === $row[0] ? null : '2019/03/' . $name . '.pdf',
					'uploaded_gmt'   => $row[2],
					'first_seen_gmt' => null === $row[2] || $row[2] < '2026-11-01' ? '2026-11-01 05:00:00' : $row[2],
					'has_forms'      => $row[3],
					'usage_active'   => $row[4],
					'usage_total'    => $row[5],
					'is_tagged'      => $row[6],
					'text_layer'     => 'analysed' === $row[1] ? 'full' : null,
					'title'          => 'analysed' === $row[1] ? 'Board ' . $name : null,
					'lang'           => 'analysed' === $row[1] ? 'en' : null,
				)
			);
			$this->assertIsInt( $id, $name );
			$this->ids[ $name ] = $id;
		}
		( new Suggestions() )->recompute( array_values( $this->ids ) );

		add_filter( 'query', array( $this, 'record_query' ), 999 );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		set_current_screen( 'media_page_softglaze-pdft' );
	}

	/**
	 * Restores the request globals, the screen and the files.
	 */
	public function tear_down() {
		remove_filter( 'query', array( $this, 'record_query' ), 999 );
		$_GET     = $this->globals_before['get'];
		$_POST    = $this->globals_before['post'];
		$_REQUEST = $this->globals_before['request'];
		$_SERVER  = $this->globals_before['server'];
		unset( $GLOBALS['title'], $GLOBALS['softglaze_pdft_last_die_status'] );
		set_current_screen( 'front' );
		$this->remove_fixture_files();
		parent::tear_down();
	}

	/**
	 * Records the statements on the documents table while $this->queries is an array.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function record_query( $query ) {
		if ( is_array( $this->queries ) && false !== strpos( $query, ( new Repository() )->table_name() ) ) {
			$this->queries[] = $query;
		}
		return $query;
	}

	/**
	 * One row.
	 *
	 * @param string $name Short name.
	 * @return array<string, string|null>
	 */
	private function row( $name ) {
		return ( new Repository() )->get( $this->ids[ $name ] );
	}

	/**
	 * Log rows, oldest first.
	 *
	 * @param int|null $document_id Only this document's rows.
	 * @return array<int, array<string, string|null>>
	 */
	private static function log_rows( $document_id = null ) {
		global $wpdb;
		$table = ( new Log_Repository() )->table_name();
		if ( null === $document_id ) {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $table ), ARRAY_A );
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE document_id = %d ORDER BY id ASC', $table, $document_id ), ARRAY_A );
	}

	/**
	 * The staff columns of every row and the number of log rows.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot() {
		$out = array( 'log' => count( self::log_rows() ) );
		foreach ( array_keys( $this->ids ) as $name ) {
			$row          = $this->row( $name );
			$out[ $name ] = array_intersect_key( $row, array_flip( array( 'triage', 'triage_basis', 'workflow_status', 'assignee', 'answer_in_use', 'answer_reference_only', 'answer_unaltered', 'answer_paper_original', 'posted_override_gmt', 'updated_by', 'updated_gmt', 'scan_status' ) ) );
		}
		return $out;
	}

	/**
	 * Sets up a request to a handler.
	 *
	 * @param string      $method HTTP method.
	 * @param array       $fields POST fields.
	 * @param string|null $nonce  Nonce value, or null for none.
	 * @return void
	 */
	private static function request( $method, array $fields, $nonce ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_POST                     = $fields;
		if ( null !== $nonce ) {
			$_POST['_wpnonce'] = $nonce;
		}
		$_REQUEST = $_POST;
	}

	/**
	 * Runs a process_*_request() method: the wp_die() status, or the redirect URL.
	 *
	 * @param string $method Method of Actions.
	 * @return array{died: int|null, url: string|null}
	 */
	private static function attempt( $method ) {
		try {
			return array(
				'died' => null,
				'url'  => call_user_func( array( Actions::class, $method ) ),
			);
		} catch ( WPDieException $e ) {
			return array(
				'died' => isset( $GLOBALS['softglaze_pdft_last_die_status'] ) ? (int) $GLOBALS['softglaze_pdft_last_die_status'] : -1,
				'url'  => null,
			);
		}
	}

	/**
	 * Records the HTTP status wp_die() was called with, then lets the test handler throw.
	 *
	 * @return void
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
	 * The query arguments of a URL.
	 *
	 * @param string $url URL.
	 * @return array<string, string>
	 */
	private static function query_of( $url ) {
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	/**
	 * The detail screen as printed for a GET request.
	 *
	 * @param int                  $id  Document ID.
	 * @param array<string, string> $get Extra GET values.
	 * @return string
	 */
	private static function detail( $id, array $get = array() ) {
		$_GET = array(
			'page' => 'softglaze-pdft',
			'view' => 'document',
			'id'   => (string) $id,
		) + $get;
		ob_start();
		( new Document_Screen() )->render( $id );
		return (string) ob_get_clean();
	}

	/**
	 * A runner on the fake clock, with small recompute units.
	 *
	 * @param int $unit Documents per recompute unit.
	 * @return Queue_Runner
	 */
	private function runner( $unit = 200 ) {
		$clock = function () {
			$this->now += $this->step;
			return $this->now;
		};
		return new Queue_Runner( null, $clock, null, null, null, new Suggestions( $unit ) );
	}

	/**
	 * Ticks until the runner is idle (at most 50 ticks).
	 *
	 * @param Queue_Runner $runner Runner.
	 * @return array<string, mixed> The last state.
	 */
	private static function run_to_idle( Queue_Runner $runner ) {
		for ( $i = 0; $i < 50; $i++ ) {
			$outcome = $runner->tick( 'cli' );
			if ( 'idle' === $outcome['state']['phase'] ) {
				return $outcome['state'];
			}
		}
		throw new RuntimeException( 'The runner did not reach idle.' );
	}

	/**
	 * The reference text, tests/data/reference-text.md.
	 *
	 * @return string
	 */
	private static function blueprint() {
		$text = file_get_contents( dirname( __DIR__ ) . '/tests/data/reference-text.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads a local file.
		if ( false === $text ) {
			throw new RuntimeException( 'Cannot read the reference text.' );
		}
		return $text;
	}

	/**
	 * Workflow writes one log row per changed field, with the user and the UTC time.
	 */
	public function test_each_change_writes_one_log_row_with_user_and_time() {
		$id       = $this->ids['agenda'];
		$workflow = new Workflow();
		$before   = gmdate( 'Y-m-d H:i:s', time() - 5 );

		$this->assertSame( 'changed', $workflow->set_decision( $id, 'probably_exempt', 'archived_content', 'Board minutes kept for the record.', $this->admin )['result'] );
		$this->assertSame( 'changed', $workflow->set_decision( $id, 'probably_exempt', 'preexisting_document', '', $this->admin )['result'] );
		$this->assertSame( 'changed', $workflow->set_status( $id, 'in_progress', $this->admin )['result'] );
		$this->assertSame( 'changed', $workflow->set_assignee( $id, $this->admin, $this->admin )['result'] );
		$this->assertSame( 'changed', $workflow->set_answers( $id, array( 'q2' => 'yes' ), $this->admin )['result'] );
		$this->assertSame( 'changed', $workflow->set_posted_override( $id, '2018-06-01 05:00:00', $this->admin )['result'] );
		$this->assertSame( 'changed', $workflow->add_note( $id, 'Checked with the clerk.', $this->admin )['result'] );

		$rows = self::log_rows( $id );
		$this->assertSame(
			array(
				array( 'triage', 'undecided', 'probably_exempt/archived_content', 'Board minutes kept for the record.' ),
				array( 'basis', 'archived_content', 'preexisting_document', null ),
				array( 'status', 'not_started', 'in_progress', null ),
				array( 'assignee', '', (string) $this->admin, null ),
				array( 'answer', 'q2:', 'q2:yes', null ),
				array( 'posted_override', '', '2018-06-01 05:00:00', null ),
				array( 'note', null, null, 'Checked with the clerk.' ),
			),
			array_map(
				static function ( $row ) {
					return array( $row['event'], $row['from_value'], $row['to_value'], $row['note'] );
				},
				$rows
			)
		);
		foreach ( $rows as $row ) {
			$this->assertSame( (string) $this->admin, $row['user_id'], $row['event'] );
			$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['created_gmt'] );
			$this->assertGreaterThanOrEqual( $before, $row['created_gmt'], 'UTC time' );
			$this->assertLessThanOrEqual( gmdate( 'Y-m-d H:i:s', time() + 5 ), $row['created_gmt'], 'UTC time' );
			$this->assertNull( $row['batch_id'], 'A single change has no batch.' );
		}

		$stored = $this->row( 'agenda' );
		$this->assertSame( 'probably_exempt', $stored['triage'] );
		$this->assertSame( 'preexisting_document', $stored['triage_basis'] );
		$this->assertSame( 'in_progress', $stored['workflow_status'] );
		$this->assertSame( (string) $this->admin, $stored['assignee'] );
		$this->assertSame( 'yes', $stored['answer_reference_only'] );
		$this->assertSame( '2018-06-01 05:00:00', $stored['posted_override_gmt'] );
		$this->assertSame( (string) $this->admin, $stored['updated_by'] );
		$this->assertNotNull( $stored['updated_gmt'] );
	}

	/**
	 * The detail form's handler writes one row per field that changed and fires the inert hook.
	 */
	public function test_decision_form_handler_logs_each_changed_field() {
		$id    = $this->ids['form'];
		$fired = array();
		add_action(
			'softglaze_pdft_decision_changed',
			static function ( $document_id, $from, $to ) use ( &$fired ) {
				$fired[] = array( $document_id, $from, $to );
			},
			10,
			3
		);

		self::request(
			'POST',
			array(
				'softglaze_pdft_id'       => (string) $id,
				'softglaze_pdft_decision' => 'fix',
				'softglaze_pdft_basis'    => 'archived_content',
				'softglaze_pdft_status'   => 'with_vendor',
				'softglaze_pdft_assignee' => (string) $this->admin,
				'softglaze_pdft_note'     => '',
			),
			wp_create_nonce( Actions::document_nonce( 'decision', $id ) )
		);
		$url = Actions::process_decision_request();

		$this->assertSame( 'decision_saved', self::query_of( $url )['softglaze_pdft_notice'] );
		$this->assertSame(
			array( 'triage:undecided>fix', 'status:not_started>with_vendor', 'assignee:>' . $this->admin ),
			array_map(
				static function ( $row ) {
					return $row['event'] . ':' . $row['from_value'] . '>' . $row['to_value'];
				},
				self::log_rows( $id )
			)
		);
		$this->assertNull( $this->row( 'form' )['triage_basis'], 'A basis is kept only with probably exempt.' );
		$this->assertSame( array( array( $id, 'undecided', 'fix' ) ), $fired );

		// The same values again: nothing changes and nothing is logged.
		self::request(
			'POST',
			array(
				'softglaze_pdft_id'       => (string) $id,
				'softglaze_pdft_decision' => 'fix',
				'softglaze_pdft_status'   => 'with_vendor',
				'softglaze_pdft_assignee' => (string) $this->admin,
			),
			wp_create_nonce( Actions::document_nonce( 'decision', $id ) )
		);
		$this->assertSame( 'decision_unchanged', self::query_of( Actions::process_decision_request() )['softglaze_pdft_notice'] );
		$this->assertCount( 3, self::log_rows( $id ) );
	}

	/**
	 * Values the plugin does not accept change nothing and log nothing.
	 */
	public function test_validation_refuses_and_changes_nothing() {
		$id       = $this->ids['agenda'];
		$workflow = new Workflow();
		$editor   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$before   = $this->snapshot();

		$this->assertSame( 'basis_required', $workflow->set_decision( $id, 'probably_exempt', '', '', $this->admin )['error'] );
		$this->assertSame( 'note_required', $workflow->set_decision( $id, 'probably_exempt', 'other_exception', '', $this->admin )['error'] );
		$this->assertSame( 'invalid', $workflow->set_decision( $id, 'suggestion', '', '', $this->admin )['error'] );
		$this->assertSame( 'invalid', $workflow->set_decision( $id, 'exempt', '', '', $this->admin )['error'] );
		$this->assertSame( 'invalid', $workflow->set_status( $id, 'done', $this->admin )['error'] );
		$this->assertSame( 'assignee_invalid', $workflow->set_assignee( $id, $editor, $this->admin )['error'], 'An editor lacks the plugin capability.' );
		$this->assertSame( 'assignee_invalid', $workflow->set_assignee( $id, 999999, $this->admin )['error'] );
		$this->assertSame( 'invalid', $workflow->set_answers( $id, array( 'q1_us' => 'maybe' ), $this->admin )['error'] );
		$this->assertSame( 'note_too_long', $workflow->add_note( $id, str_repeat( 'a', 2001 ), $this->admin )['error'] );
		$this->assertSame( 'note_empty', $workflow->add_note( $id, " \n ", $this->admin )['error'] );
		$this->assertSame( 'not_found', $workflow->set_status( 999999, 'in_progress', $this->admin )['error'] );

		$this->assertSame( $before, $this->snapshot() );

		$this->assertSame( 'changed', $workflow->add_note( $id, str_repeat( 'a', 2000 ), $this->admin )['result'], '2,000 characters fit.' );
		$this->assertSame( 'changed', $workflow->set_decision( $id, 'probably_exempt', 'other_exception', 'Third-party content outside our control.', $this->admin )['result'] );
		$this->assertSame( 'other_exception', $this->row( 'agenda' )['triage_basis'] );
		$this->assertSame( 'changed', $workflow->set_status( $id, 'in_progress', $this->admin )['result'], 'Another exception needs its note only when it is chosen.' );
	}

	/**
	 * Notes are appended and never edited or deleted: the repository has no such method, no
	 * handler accepts a log row ID, and a second note leaves the first as it was.
	 */
	public function test_notes_are_append_only() {
		$id = $this->ids['agenda'];
		foreach ( ( new ReflectionClass( Log_Repository::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$this->assertDoesNotMatchRegularExpression( '/update|delete|remove|edit|replace|clear|truncate|drop/i', $method->getName(), 'Log_Repository::' . $method->getName() );
		}
		foreach ( ( new ReflectionClass( Workflow::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$this->assertDoesNotMatchRegularExpression( '/(edit|update|delete|remove)_?(note|log|history)/i', $method->getName(), 'Workflow::' . $method->getName() );
		}

		$fields = static function ( $text ) use ( $id ) {
			return array(
				'softglaze_pdft_id'     => (string) $id,
				'softglaze_pdft_note'   => $text,
				'softglaze_pdft_log_id' => '1',
				'softglaze_pdft_action' => 'delete',
			);
		};
		self::request( 'POST', $fields( 'First note.' ), wp_create_nonce( Actions::document_nonce( 'note', $id ) ) );
		$this->assertSame( 'note_added', self::query_of( Actions::process_note_request() )['softglaze_pdft_notice'] );
		$first = self::log_rows( $id );
		$this->assertCount( 1, $first );

		self::request( 'POST', $fields( 'Second note, a correction.' ), wp_create_nonce( Actions::document_nonce( 'note', $id ) ) );
		Actions::process_note_request();
		$rows = self::log_rows( $id );
		$this->assertCount( 2, $rows, 'Appended.' );
		$this->assertSame( $first[0], $rows[0], 'The first note is unchanged.' );

		// The decision and answers handlers ignore a log row ID too.
		$this->track_die_status();
		self::request( 'POST', $fields( '' ) + array( 'softglaze_pdft_decision' => 'undecided' ), wp_create_nonce( Actions::document_nonce( 'decision', $id ) ) );
		self::attempt( 'process_decision_request' );
		self::request( 'POST', $fields( '' ), wp_create_nonce( Actions::document_nonce( 'answers', $id ) ) );
		self::attempt( 'process_answers_request' );
		$this->assertSame( $rows, self::log_rows( $id ) );

		// No REST route of the plugin touches notes or the log.
		$routes = array_keys( rest_get_server()->get_routes( 'softglaze-pdft/v1' ) );
		$this->assertSame( array( '/softglaze-pdft/v1', '/softglaze-pdft/v1/scan' ), $routes );
	}

	/**
	 * S5: a note is shown as text, in paragraphs, with the personal-information hint and no edit or delete control.
	 */
	public function test_note_is_shown_as_text_in_paragraphs() {
		global $wpdb;
		$id = $this->ids['agenda'];

		// Through the form the markup is removed by sanitize_textarea_field(); the line breaks stay.
		( new Workflow() )->add_note( $id, "<img src=x onerror=alert(1)>Kept text\n\nSecond paragraph", $this->admin );
		$rows = self::log_rows( $id );
		$this->assertSame( "Kept text\n\nSecond paragraph", $rows[0]['note'] );

		// A raw value written past the sanitizer is still only text on the screen.
		$wpdb->insert(
			( new Log_Repository() )->table_name(),
			array(
				'document_id' => $id,
				'user_id'     => $this->admin,
				'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'event'       => 'note',
				'note'        => '<img src=x onerror=alert(1)>',
			)
		);
		$html = self::detail( $id );

		$this->assertStringContainsString( '<p>&lt;img src=x onerror=alert(1)&gt;</p>', $html );
		$this->assertStringContainsString( '<p>Kept text</p>', $html );
		$this->assertStringContainsString( '<p>Second paragraph</p>', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( 'Do not put personal information about members of the public in notes.', $html );
		$this->assertStringContainsString( 'maxlength="2000"', $html );
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( array( 'name', 'value' ) as $attribute ) {
				$this->assertDoesNotMatchRegularExpression( '/log_id|delete_note|edit_note/', (string) $tags->get_attribute( $attribute ) );
			}
		}
	}

	/**
	 * Bulk "Set decision" changes nothing without its explicit confirmation field, shows the
	 * confirmation sentence verbatim, and then logs one row per file with one batch ID.
	 */
	public function test_bulk_set_decision_needs_the_confirmation_field() {
		$ids    = array( $this->ids['agenda'], $this->ids['form'], $this->ids['new'] );
		$fields = array(
			'softglaze_pdft_bulk_kind' => 'set_decision',
			'softglaze_pdft_ids'       => array_map( 'strval', $ids ),
			'softglaze_pdft_decision'  => 'probably_exempt',
			'softglaze_pdft_basis'     => 'archived_content',
			'softglaze_pdft_note'      => '',
			'signal'                   => 'untagged',
		);
		$nonce  = wp_create_nonce( Actions::bulk_confirm_nonce( 'set_decision' ) );
		$before = $this->snapshot();

		foreach ( array( null, '', 'no', 'on', '1', 'yes-please' ) as $confirm ) {
			self::request( 'POST', null === $confirm ? $fields : $fields + array( 'softglaze_pdft_confirm' => $confirm ), $nonce );
			$url   = Actions::process_bulk_confirm_request();
			$query = self::query_of( $url );
			$this->assertSame( 'confirm_required', $query['softglaze_pdft_notice'], var_export( $confirm, true ) );
			$this->assertSame( 'bulk', $query['view'] );
			$this->assertSame( 'set_decision', $query['bulk'] );
			$this->assertSame( implode( ',', $ids ), $query['documents'] );
			$this->assertSame( $before, $this->snapshot(), 'Nothing changed without the confirmation.' );
		}

		// The confirmation page: the confirmation sentence for these three files, and a required checkbox.
		preg_match( '/The confirmation reads: "([^"]+)"/', self::blueprint(), $m );
		$expected = str_replace( '{n}', '3', $m[1] );
		$_GET     = array(
			'page'      => 'softglaze-pdft',
			'tab'       => 'documents',
			'view'      => 'bulk',
			'bulk'      => 'set_decision',
			'documents' => implode( ',', $ids ),
		);
		ob_start();
		( new Bulk_Screen() )->render();
		$page = (string) ob_get_clean();
		$this->assertStringContainsString( esc_html( $expected ), $page );
		$this->assertMatchesRegularExpression( '/<input[^>]+name="softglaze_pdft_confirm"[^>]+value="yes"[^>]*required/', $page );
		$this->assertSame( $before, $this->snapshot(), 'Showing the confirmation page changes nothing.' );

		// Another exception needs a note, even with the confirmation.
		self::request( 'POST', array_merge( $fields, array( 'softglaze_pdft_basis' => 'other_exception', 'softglaze_pdft_confirm' => 'yes' ) ), $nonce );
		$this->assertSame( 'note_required', self::query_of( Actions::process_bulk_confirm_request() )['softglaze_pdft_notice'] );
		$this->assertSame( $before, $this->snapshot() );

		self::request( 'POST', $fields + array( 'softglaze_pdft_confirm' => 'yes' ), $nonce );
		$query = self::query_of( Actions::process_bulk_confirm_request() );
		$this->assertSame( 'bulk_decision_done', $query['softglaze_pdft_notice'] );
		$this->assertSame( '3', $query['softglaze_pdft_count'] );
		$this->assertSame( 'documents', $query['tab'] );
		$this->assertSame( 'untagged', $query['signal'], 'Back to the same view.' );

		$batches = array();
		foreach ( $ids as $id ) {
			$rows = self::log_rows( $id );
			$this->assertCount( 1, $rows, 'One row per file.' );
			$this->assertSame( array( 'triage', 'undecided', 'probably_exempt/archived_content', (string) $this->admin ), array( $rows[0]['event'], $rows[0]['from_value'], $rows[0]['to_value'], $rows[0]['user_id'] ) );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{12}$/', (string) $rows[0]['batch_id'] );
			$batches[] = $rows[0]['batch_id'];
			$row       = ( new Repository() )->get( $id );
			$this->assertSame( array( 'probably_exempt', 'archived_content' ), array( $row['triage'], $row['triage_basis'] ) );
		}
		$this->assertCount( 1, array_unique( $batches ), 'One batch ID shared by the files.' );
		$this->assertSame( 'external', $this->row( 'remote' )['scan_status'] );
		$this->assertSame( 'undecided', $this->row( 'remote' )['triage'], 'Not selected.' );
	}

	/**
	 * Set status, Assign, Set answers and Re-analyse log one row per changed file and value, with one
	 * batch ID per action; files that already had the value get no row.
	 */
	public function test_bulk_actions_log_per_file_with_one_batch_id() {
		$ids = array( $this->ids['agenda'], $this->ids['form'] );
		( new Workflow() )->set_status( $this->ids['form'], 'checked', $this->admin );
		$start = count( self::log_rows() );

		self::request(
			'POST',
			array(
				'softglaze_pdft_bulk_kind' => 'set_status',
				'softglaze_pdft_ids'       => array_map( 'strval', $ids ),
				'softglaze_pdft_status'    => 'checked',
			),
			wp_create_nonce( Actions::bulk_confirm_nonce( 'set_status' ) )
		);
		$query = self::query_of( Actions::process_bulk_confirm_request() );
		$this->assertSame( array( 'bulk_status_done', '1', '1' ), array( $query['softglaze_pdft_notice'], $query['softglaze_pdft_count'], $query['softglaze_pdft_skipped'] ) );

		self::request(
			'POST',
			array(
				'softglaze_pdft_bulk_kind' => 'assign',
				'softglaze_pdft_ids'       => array_map( 'strval', $ids ),
				'softglaze_pdft_assignee'  => (string) $this->admin,
			),
			wp_create_nonce( Actions::bulk_confirm_nonce( 'assign' ) )
		);
		$this->assertSame( 'bulk_assign_done', self::query_of( Actions::process_bulk_confirm_request() )['softglaze_pdft_notice'] );

		self::request(
			'POST',
			array(
				'softglaze_pdft_bulk_kind' => 'set_answers',
				'softglaze_pdft_ids'       => array_map( 'strval', $ids ),
				'softglaze_pdft_q1_us'     => 'no',
				'softglaze_pdft_q2'        => 'keep',
				'softglaze_pdft_q3'        => 'unsure',
			),
			wp_create_nonce( Actions::bulk_confirm_nonce( 'set_answers' ) )
		);
		$this->assertSame( 'bulk_answers_done', self::query_of( Actions::process_bulk_confirm_request() )['softglaze_pdft_notice'] );

		self::request(
			'POST',
			array(
				'softglaze_pdft_bulk_action' => 'reanalyse',
				'softglaze_pdft_ids'         => array_map( 'strval', array_merge( $ids, array( $this->ids['remote'] ) ) ),
			),
			wp_create_nonce( Actions::BULK_NONCE )
		);
		$this->assertSame( 'reanalyse_started', self::query_of( Actions::process_bulk_request() )['softglaze_pdft_notice'] );

		$new = array_slice( self::log_rows(), $start );
		$by  = array();
		foreach ( $new as $row ) {
			$by[ $row['event'] . '/' . $row['batch_id'] ][] = array( (int) $row['document_id'], $row['from_value'], $row['to_value'], (int) $row['user_id'] );
		}
		$this->assertCount( 4, $by, 'status, assignee, answer and bulk, each action under its own batch.' );
		$events = array_map(
			static function ( $key ) {
				return strtok( $key, '/' );
			},
			array_keys( $by )
		);
		$this->assertSame( array( 'status', 'assignee', 'answer', 'bulk' ), array_values( array_unique( $events ) ) );

		$batch_of = array();
		foreach ( $new as $row ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{12}$/', (string) $row['batch_id'] );
			$this->assertSame( (string) $this->admin, $row['user_id'] );
			$action                      = 'answer' === $row['event'] ? 'answers' : $row['event'];
			$batch_of[ $action ][]       = $row['batch_id'];
		}
		foreach ( $batch_of as $action => $batch_ids ) {
			$this->assertCount( 1, array_unique( $batch_ids ), $action . ' shares one batch ID' );
		}
		$this->assertCount( 4, array_unique( array_merge( ...array_values( $batch_of ) ) ), 'Each action has its own batch ID.' );

		$status_rows = array();
		foreach ( $new as $row ) {
			if ( 'status' === $row['event'] ) {
				$status_rows[] = $row;
			}
		}
		$this->assertCount( 1, $status_rows, 'The file already checked gets no row.' );
		$this->assertSame( (string) $this->ids['agenda'], $status_rows[0]['document_id'] );

		$answers = array();
		foreach ( $new as $row ) {
			if ( 'answer' === $row['event'] ) {
				$answers[] = $row['document_id'] . ' ' . $row['from_value'] . '>' . $row['to_value'];
			}
		}
		$this->assertSame(
			array(
				$this->ids['agenda'] . ' q1_us:>q1_us:no',
				$this->ids['agenda'] . ' q3:>q3:unsure',
				$this->ids['form'] . ' q1_us:>q1_us:no',
				$this->ids['form'] . ' q3:>q3:unsure',
			),
			$answers,
			'Q2 was left as it is.'
		);
		$this->assertSame( array( 'no', null, 'unsure' ), array( $this->row( 'agenda' )['answer_in_use'], $this->row( 'agenda' )['answer_reference_only'], $this->row( 'agenda' )['answer_unaltered'] ) );

		$bulk = array();
		foreach ( $new as $row ) {
			if ( 'bulk' === $row['event'] ) {
				$bulk[] = array( (int) $row['document_id'], $row['from_value'], $row['to_value'] );
			}
		}
		$this->assertSame( array( array( $this->ids['agenda'], 'analysed', 'reanalyse' ), array( $this->ids['form'], 'analysed', 'reanalyse' ) ), $bulk, 'The external file is not read again and gets no row.' );
	}

	/**
	 * S18: no registered bulk action or admin-post handler copies the suggestion into the decision.
	 */
	public function test_no_bulk_action_or_handler_copies_the_suggestion() {
		$table   = new Documents_List_Table( array( 'screen' => 'media_page_softglaze-pdft' ) );
		$method  = new ReflectionMethod( Documents_List_Table::class, 'get_bulk_actions' );
		$method->setAccessible( true );
		$actions = $method->invoke( $table );
		$this->assertSame( array( 'set_decision', 'set_status', 'set_answers', 'assign', 'reanalyse' ), array_keys( $actions ) );
		foreach ( $actions as $key => $label ) {
			$this->assertDoesNotMatchRegularExpression( '/suggest/i', $key . ' ' . $label );
		}

		// The plugin registers its handlers in wp-admin only (is_admin() is false here), so as wp-admin does.
		Actions::register_hooks();
		global $wp_filter;
		$ours = array();
		foreach ( array_keys( $wp_filter ) as $hook ) {
			if ( preg_match( '/^admin_post_(nopriv_)?softglaze_pdft/', $hook ) ) {
				$ours[] = $hook;
			}
		}
		sort( $ours );
		$this->assertSame( array( 'admin_post_softglaze_pdft_answers', 'admin_post_softglaze_pdft_bulk', 'admin_post_softglaze_pdft_bulk_confirm', 'admin_post_softglaze_pdft_decision', 'admin_post_softglaze_pdft_export_csv', 'admin_post_softglaze_pdft_note', 'admin_post_softglaze_pdft_scan' ), $ours, 'Every handler of the plugin is known to this test, and none is open to visitors.' );

		// Every row has a suggestion that differs from its (undecided) decision.
		foreach ( array_keys( $this->ids ) as $name ) {
			$this->assertNotNull( $this->row( $name )['suggestion'], $name );
		}

		$this->track_die_status();
		$id       = $this->ids['form'];
		$ids      = array_map( 'strval', array_values( $this->ids ) );
		$tempting = array(
			'softglaze_pdft_use_suggestion' => '1',
			'softglaze_pdft_apply'          => 'suggestions',
			'softglaze_pdft_suggestion'     => 'probably_exempt',
		);
		$requests = array(
			array( 'process_decision_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_decision' => 'suggestion' ), Actions::document_nonce( 'decision', $id ) ),
			array( 'process_decision_request', array( 'softglaze_pdft_id' => (string) $id ), Actions::document_nonce( 'decision', $id ) ),
			array( 'process_answers_request', array( 'softglaze_pdft_id' => (string) $id ), Actions::document_nonce( 'answers', $id ) ),
			array( 'process_note_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_note' => 'Use the suggestion.' ), Actions::document_nonce( 'note', $id ) ),
			array( 'process_bulk_request', array( 'softglaze_pdft_bulk_action' => 'apply_suggestions', 'softglaze_pdft_ids' => $ids ), Actions::BULK_NONCE ),
			array( 'process_bulk_request', array( 'softglaze_pdft_bulk_action' => 'set_decision', 'softglaze_pdft_ids' => $ids ), Actions::BULK_NONCE ),
			array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'apply_suggestions', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_confirm' => 'yes' ), Actions::bulk_confirm_nonce( 'apply_suggestions' ) ),
			array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_decision', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_decision' => 'suggestion', 'softglaze_pdft_confirm' => 'yes' ), Actions::bulk_confirm_nonce( 'set_decision' ) ),
			array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_decision', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_confirm' => 'yes' ), Actions::bulk_confirm_nonce( 'set_decision' ) ),
			array( 'process_scan_request', array( 'softglaze_pdft_scan_action' => 'start' ), Actions::SCAN_NONCE ),
		);
		foreach ( $requests as $request ) {
			self::request( 'POST', $request[1] + $tempting, wp_create_nonce( $request[2] ) );
			self::attempt( $request[0] );
			foreach ( array_keys( $this->ids ) as $name ) {
				$this->assertSame( 'undecided', $this->row( $name )['triage'], $request[0] . ' left ' . $name . ' undecided' );
			}
		}

		// The export link only reads.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $tempting + array( '_wpnonce' => wp_create_nonce( Csv_Exporter::NONCE ) );
		$_REQUEST                  = $_GET;
		$export                    = Csv_Exporter::process_request();
		$this->assertCount( count( $this->ids ), $export['ids'] );
		foreach ( array_keys( $this->ids ) as $name ) {
			$this->assertSame( 'undecided', $this->row( $name )['triage'], 'the export left ' . $name . ' undecided' );
		}

		// The writers of staff fields never read a suggestion.
		$root = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner/includes';
		foreach ( array( '/class-workflow.php', '/admin/class-actions.php' ) as $file ) {
			$source = (string) file_get_contents( $root . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads the plugin source.
			// A row's suggestion column; the list filter named "suggestion" is read from $_POST and is only view state.
			$this->assertDoesNotMatchRegularExpression( "/(?<!\\\$_POST|\\\$_GET)\\[\\s*'suggestion(_basis|_reasons)?'\\s*\\]/", $source, $file );
			$this->assertDoesNotMatchRegularExpression( '/->\s*evaluate\s*\(/', $source, $file );
		}
	}

	/**
	 * The per-file "Record this suggestion as our decision" only pre-fills the form: a GET link
	 * without a nonce, and rendering the pre-filled form writes nothing.
	 */
	public function test_record_this_suggestion_only_prefills_the_form() {
		$id = $this->ids['form'];
		( new Workflow() )->set_answers( $id, array( 'q1_us' => 'yes' ), $this->admin );
		$this->assertSame( 'fix', $this->row( 'form' )['suggestion'] );
		$before = $this->snapshot();

		$html = self::detail( $id );
		$tags = new WP_HTML_Tag_Processor( $html );
		$href = null;
		while ( $tags->next_tag( 'a' ) ) {
			if ( $tags->has_class( 'softglaze-pdft-prefill' ) ) {
				$href = (string) $tags->get_attribute( 'href' );
				$this->assertSame( 'fix', $tags->get_attribute( 'data-softglaze-pdft-prefill-decision' ) );
				break;
			}
		}
		$this->assertNotNull( $href, 'The button is there.' );
		$this->assertStringContainsString( 'Record this suggestion as our decision', $html );
		$this->assertLessThan( strpos( $html, 'Record this suggestion as our decision' ), strpos( $html, 'softglaze-pdft-checklist-table' ), 'The button sits under the checklists.' );
		$this->assertStringStartsWith( admin_url( 'upload.php' ), $href );
		$this->assertStringNotContainsString( 'admin-post', $href );
		$query = self::query_of( html_entity_decode( $href ) );
		$this->assertSame( array( 'softglaze-pdft', 'document', (string) $id, 'suggestion' ), array( $query['page'], $query['view'], $query['id'], $query['prefill'] ) );
		$this->assertArrayNotHasKey( '_wpnonce', $query );
		$this->assertMatchesRegularExpression( '/name="softglaze_pdft_decision" value="undecided"[^>]*checked/', $html, 'Without the button the form shows the stored decision.' );

		$prefilled = self::detail( $id, array( 'prefill' => 'suggestion' ) );
		$this->assertMatchesRegularExpression( '/name="softglaze_pdft_decision" value="fix"[^>]*checked/', $prefilled );
		$this->assertDoesNotMatchRegularExpression( '/name="softglaze_pdft_decision" value="undecided"[^>]*checked/', $prefilled );
		$this->assertStringContainsString( 'Nothing is saved until you select Save decision.', $prefilled );
		$this->assertSame( $before, $this->snapshot(), 'Nothing was saved.' );

		// A probably exempt suggestion pre-fills its basis too; "needs answers" has no button.
		( new Workflow() )->set_answers( $this->ids['agenda'], array( 'q1_us' => 'no' ), $this->admin );
		$this->assertSame( array( 'probably_exempt', 'preexisting_document' ), array( $this->row( 'agenda' )['suggestion'], $this->row( 'agenda' )['suggestion_basis'] ) );
		$agenda = self::detail( $this->ids['agenda'], array( 'prefill' => 'suggestion' ) );
		$this->assertMatchesRegularExpression( '/name="softglaze_pdft_basis" value="preexisting_document"[^>]*checked/', $agenda );
		$this->assertMatchesRegularExpression( '/name="softglaze_pdft_decision" value="probably_exempt"[^>]*checked/', $agenda );

		$this->assertSame( 'needs_answers', $this->row( 'remote' )['suggestion'] );
		$this->assertStringNotContainsString( 'Record this suggestion as our decision', self::detail( $this->ids['remote'] ), 'Nothing to record while answers are missing.' );
		$this->assertSame( $before['log'] + 1, count( self::log_rows() ), 'Only the answer above was logged; showing the forms wrote nothing.' );
	}

	/**
	 * Recomputing suggestions, per row and through the runner, never writes the decision.
	 */
	public function test_recompute_never_touches_triage() {
		$workflow = new Workflow();
		$workflow->set_decision( $this->ids['agenda'], 'fix', '', '', $this->admin );
		$workflow->set_decision( $this->ids['new'], 'archive_candidate', '', '', $this->admin );
		$decisions = array_map(
			function ( $name ) {
				return $this->row( $name )['triage'];
			},
			array_keys( $this->ids )
		);

		$this->queries = array();
		$workflow->set_answers( $this->ids['agenda'], array( 'q1_us' => 'no' ), $this->admin );
		$changed = ( new Suggestions() )->recompute( array_values( $this->ids ) );
		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), array( 'rule_profile' => 'us_title2_small' ) ) );
		self::run_to_idle( $this->runner() );
		$recorded      = $this->queries;
		$this->queries = null;

		$this->assertIsInt( $changed );
		$this->assertSame(
			$decisions,
			array_map(
				function ( $name ) {
					return $this->row( $name )['triage'];
				},
				array_keys( $this->ids )
			)
		);
		$this->assertSame( 'probably_exempt', $this->row( 'agenda' )['suggestion'], 'The suggestion changed; the decision did not.' );
		$this->assertSame( 'fix', $this->row( 'agenda' )['triage'] );

		$updates = array_values(
			array_filter(
				$recorded,
				static function ( $query ) {
					return 1 === preg_match( '/^\s*UPDATE/i', $query ) && false !== stripos( $query, 'suggestion' );
				}
			)
		);
		$this->assertNotEmpty( $updates );
		foreach ( $updates as $query ) {
			$this->assertDoesNotMatchRegularExpression( '/`?triage`?\s*=/i', preg_replace( '/WHERE.*$/is', '', $query ), $query );
		}
	}

	/**
	 * Changing the profile while no scan runs starts a recompute-only run that reads no file, works
	 * in small units with the cursor saved after each, and leaves the counts of the last scan.
	 */
	public function test_profile_change_recomputes_in_the_background_without_reading_files() {
		global $wpdb;
		$queued = ( new Repository() )->upsert(
			array(
				'url_hash'       => sha1( 'workflow-test:queued' ),
				'url'            => 'http://example.org/wp-content/uploads/2019/03/queued.pdf',
				'source'         => 'linked_local',
				'scan_status'    => 'queued',
				'file_rel_path'  => '2019/03/queued.pdf',
				'first_seen_gmt' => '2026-11-01 05:00:00',
			)
		);
		$analysed = 0;
		add_action(
			'softglaze_pdft_document_analysed',
			static function () use ( &$analysed ) {
				++$analysed;
			}
		);
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET suggestion = NULL, suggestion_reasons = NULL, priority_score = NULL', ( new Repository() )->table_name() ) );

		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), array( 'rule_profile' => 'us_title2_small' ) ) );
		$state = Queue_Runner::get_state();
		$this->assertSame( array( 'finishing', 'suggest', 'recompute' ), array( $state['phase'], $state['step'], $state['mode'] ) );
		$this->assertNotFalse( wp_next_scheduled( Queue_Runner::BATCH_HOOK ), 'The background chain is scheduled.' );

		// One unit per tick: the clock jumps past the 10 s budget of a REST tick after every read.
		$this->step = 11.0;
		$runner     = $this->runner( 2 );
		$cursors    = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$outcome   = $runner->tick( 'rest' );
			$cursors[] = 'idle' === $outcome['state']['phase'] ? 'idle' : $outcome['state']['cursor']['suggest'];
			if ( 'idle' === $outcome['state']['phase'] ) {
				break;
			}
		}
		$ordered = array_values( $this->ids );
		sort( $ordered );
		$this->assertSame( array( $ordered[1], $ordered[3], 'idle' ), $cursors, 'The cursor is saved after each unit of two rows.' );

		foreach ( array_keys( $this->ids ) as $name ) {
			$this->assertNotNull( $this->row( $name )['suggestion'], $name . ' has its suggestion again' );
		}
		$this->assertSame( 'queued', ( new Repository() )->get( $queued )['scan_status'], 'No file was read.' );
		$this->assertSame( 0, $analysed );
		$this->assertSame( 'needs_answers', $this->row( 'new' )['suggestion'], 'Posted 2027-05-10, before the 2028 date of the small profile.' );
		$this->assertFalse( wp_next_scheduled( Queue_Runner::BATCH_HOOK ) );
	}

	/**
	 * A request during a run is kept and done before the run ends; a scan takes over a recompute.
	 */
	public function test_request_during_a_run_is_kept_and_a_scan_takes_over_a_recompute() {
		$runner = $this->runner();
		$this->assertSame( 'started', $runner->start( $this->admin, 'analyse_only' )['result'] );
		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), array( 'rule_profile' => 'us_title2_small' ) ) );
		$state = Queue_Runner::get_state();
		$this->assertSame( 'analyse_only', $state['mode'], 'The run in progress goes on.' );
		$this->assertTrue( $state['recompute'], 'The request is kept.' );

		self::run_to_idle( $runner );
		$this->assertFalse( Queue_Runner::get_state()['recompute'] );
		$this->assertSame( 'needs_answers', $this->row( 'new' )['suggestion'], 'Worked out with the new profile.' );

		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), array( 'rule_profile' => 'us_title2_large' ) ) );
		$this->assertSame( 'recompute', Queue_Runner::get_state()['mode'] );
		$started = $runner->start( $this->admin, 'full' );
		$this->assertSame( 'started', $started['result'], 'A recompute never blocks a scan.' );
		$this->assertSame( array( 'full', true ), array( $started['state']['mode'], $started['state']['recompute'] ) );
		self::run_to_idle( $runner );
		$this->assertSame( 'fix', $this->row( 'new' )['suggestion'], 'Posted after 2027-04-26 under the large profile.' );
	}

	/**
	 * Changing the archive area prefixes recomputes in_archive_area on the usage rows, the
	 * documents' use counts and their suggestions.
	 */
	public function test_archive_prefix_change_recomputes_archive_flags_and_use() {
		global $wpdb;
		$this->set_permalink_structure( '/%postname%/' );
		$archive = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'archive',
				'post_title'  => 'Archive',
			)
		);
		$page    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_parent'  => $archive,
				'post_name'    => 'old-minutes',
				'post_title'   => 'Old minutes',
				'post_content' => '<a href="https://example.net/docs/minutes-2014.pdf">Minutes 2014</a>',
			)
		);
		$usage   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d', $wpdb->prefix . 'softglaze_pdft_usage', 'post', $page ), ARRAY_A );
		$this->assertSame( '0', $usage['in_archive_area'] );
		$document = (int) $usage['document_id'];
		$this->assertSame( '1', ( new Repository() )->get( $document )['usage_active'] );

		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), array( 'archive_prefixes' => array( '/archive/' ) ) ) );
		$state = Queue_Runner::get_state();
		$this->assertSame( array( 'finishing', 'archive', 'recompute' ), array( $state['phase'], $state['step'], $state['mode'] ) );
		self::run_to_idle( $this->runner() );

		$usage = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d', $wpdb->prefix . 'softglaze_pdft_usage', 'post', $page ), ARRAY_A );
		$this->assertSame( '1', $usage['in_archive_area'] );
		$row = ( new Repository() )->get( $document );
		$this->assertSame( array( '0', '1' ), array( $row['usage_active'], $row['usage_total'] ) );
		$this->assertNotNull( $row['suggestion'] );
		$evaluation = ( new Suggestions() )->evaluate( $row );
		$this->assertSame( 'met', $evaluation['checklists']['archived']['A4']['status'], 'Linked only from the archive area now.' );
	}

	/**
	 * A walk-through: an old agenda answered "not used for a service" becomes
	 * probably exempt (preexisting); the posted date can be set, refused in the future, and cleared.
	 */
	public function test_answers_and_the_posted_date_recompute_the_suggestion() {
		$id = $this->ids['agenda'];
		$this->assertSame( 'needs_answers', $this->row( 'agenda' )['suggestion'] );

		self::request(
			'POST',
			array(
				'softglaze_pdft_id'     => (string) $id,
				'softglaze_pdft_q1_us'  => 'no',
				'softglaze_pdft_q2'     => 'none',
				'softglaze_pdft_q3'     => 'none',
				'softglaze_pdft_posted' => '',
			),
			wp_create_nonce( Actions::document_nonce( 'answers', $id ) )
		);
		$this->assertSame( 'answers_saved', self::query_of( Actions::process_answers_request() )['softglaze_pdft_notice'] );
		$row = $this->row( 'agenda' );
		$this->assertSame( array( 'no', 'probably_exempt', 'preexisting_document' ), array( $row['answer_in_use'], $row['suggestion'], $row['suggestion_basis'] ) );
		$this->assertSame( 'undecided', $row['triage'], 'The suggestion is not a decision.' );

		self::request(
			'POST',
			array(
				'softglaze_pdft_id'     => (string) $id,
				'softglaze_pdft_q1_us'  => 'no',
				'softglaze_pdft_posted' => '2025-01-15',
			),
			wp_create_nonce( Actions::document_nonce( 'answers', $id ) )
		);
		Actions::process_answers_request();
		$this->assertSame( '2025-01-15 06:00:00', $this->row( 'agenda' )['posted_override_gmt'], '00:00 in Chicago (UTC-6 in January) in UTC.' );

		self::request(
			'POST',
			array(
				'softglaze_pdft_id'     => (string) $id,
				'softglaze_pdft_posted' => gmdate( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ),
			),
			wp_create_nonce( Actions::document_nonce( 'answers', $id ) )
		);
		$this->assertSame( 'posted_invalid', self::query_of( Actions::process_answers_request() )['softglaze_pdft_notice'], 'A date in the future is refused.' );

		self::request(
			'POST',
			array(
				'softglaze_pdft_id'     => (string) $id,
				'softglaze_pdft_posted' => '',
			),
			wp_create_nonce( Actions::document_nonce( 'answers', $id ) )
		);
		Actions::process_answers_request();
		$this->assertNull( $this->row( 'agenda' )['posted_override_gmt'], 'Clearing the field removes the override.' );

		$events = array_map(
			static function ( $row ) {
				return $row['event'] . ':' . $row['from_value'] . '>' . $row['to_value'];
			},
			self::log_rows( $id )
		);
		$this->assertSame( array( 'answer:q1_us:>q1_us:no', 'posted_override:>2025-01-15 06:00:00', 'posted_override:2025-01-15 06:00:00>' ), $events );
	}

	/**
	 * A change of the file's content found by the analysis is a `scan` row of the history (user 0).
	 */
	public function test_content_change_is_logged_as_a_scan_event() {
		$file = $this->import_file( self::fixture( 'tagged-en.pdf' ) );
		( new Document_Analysis() )->analyse_document( $file['document'] );
		$first = ( new Repository() )->get( $file['document'] );
		$this->assertSame( 'analysed', $first['scan_status'] );
		$this->assertSame( array(), self::log_rows( $file['document'] ), 'A first read is not a change.' );

		copy( self::fixture( 'hostile-strings.pdf' ), $file['path'] );
		( new Repository() )->requeue( array( $file['document'] ) );
		( new Document_Analysis() )->analyse_document( $file['document'] );
		$second = ( new Repository() )->get( $file['document'] );
		$this->assertNotSame( $first['file_sha1'], $second['file_sha1'] );

		$rows = self::log_rows( $file['document'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'scan', $first['file_sha1'], $second['file_sha1'], '0' ), array( $rows[0]['event'], $rows[0]['from_value'], $rows[0]['to_value'], $rows[0]['user_id'] ) );
		$this->assertNotNull( $second['suggestion'], 'The stored analysis result recomputed the suggestion.' );
	}

	/**
	 * S10: a tampered referer or redirect field never moves a handler off our own admin screen.
	 */
	public function test_tampered_redirects_stay_on_our_admin_url() {
		$id     = $this->ids['agenda'];
		$tamper = array(
			'_wp_http_referer' => 'https://evil.example/steal',
			'redirect_to'      => 'https://evil.example/steal',
			'redirect'         => '//evil.example/steal',
		);
		$cases  = array(
			array( 'process_decision_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_decision' => 'fix' ), Actions::document_nonce( 'decision', $id ) ),
			array( 'process_answers_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_q2' => 'yes' ), Actions::document_nonce( 'answers', $id ) ),
			array( 'process_note_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_note' => 'Hello.' ), Actions::document_nonce( 'note', $id ) ),
			array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_status', 'softglaze_pdft_ids' => array( (string) $id ), 'softglaze_pdft_status' => 'checked' ), Actions::bulk_confirm_nonce( 'set_status' ) ),
			array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_decision', 'softglaze_pdft_ids' => array( (string) $id ), 'softglaze_pdft_decision' => 'fix' ), Actions::bulk_confirm_nonce( 'set_decision' ) ),
			array( 'process_bulk_request', array( 'softglaze_pdft_bulk_action' => 'assign', 'softglaze_pdft_ids' => array( (string) $id ) ), Actions::BULK_NONCE ),
		);
		foreach ( $cases as $case ) {
			self::request( 'POST', $case[1] + $tamper, wp_create_nonce( $case[2] ) );
			$url = call_user_func( array( Actions::class, $case[0] ) );
			$this->assertSame( wp_parse_url( admin_url(), PHP_URL_HOST ), wp_parse_url( $url, PHP_URL_HOST ), $case[0] );
			$this->assertStringStartsWith( admin_url( 'upload.php?page=softglaze-pdft' ), $url, $case[0] );
			$this->assertStringNotContainsString( 'evil.example', $url, $case[0] );
			$this->assertSame( $url, wp_validate_redirect( $url, 'refused' ), $case[0] . ' passes wp_safe_redirect()' );
		}
		$this->assertSame( 'fix', $this->row( 'agenda' )['triage'] );
		$query = self::query_of( Actions::process_bulk_request() );
		$this->assertSame( array( 'bulk', 'assign', (string) $id ), array( $query['view'], $query['bulk'], $query['documents'] ), 'The bulk form leads to the confirmation view.' );
		// wp-admin removes these keys from the address bar after the page loads; the selection must survive a reload.
		$this->assertSame( array(), array_values( array_intersect( array_keys( $query ), wp_removable_query_args() ) ), 'No key of the confirmation view is one wp-admin drops from the address bar.' );
	}

	/**
	 * S1-S3 for the new handlers: POST only, a valid nonce for this form, the plugin capability;
	 * every refusal leaves the rows and the log as they were.
	 */
	public function test_new_handlers_need_post_nonce_and_capability() {
		$this->track_die_status();
		$id         = $this->ids['agenda'];
		$ids        = array( (string) $id, (string) $this->ids['form'] );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$editor     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$cases      = array(
			'decision'          => array( 'process_decision_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_decision' => 'fix', 'softglaze_pdft_status' => 'checked' ), Actions::document_nonce( 'decision', $id ) ),
			'answers'           => array( 'process_answers_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_q1_us' => 'no', 'softglaze_pdft_posted' => '2018-01-01' ), Actions::document_nonce( 'answers', $id ) ),
			'note'              => array( 'process_note_request', array( 'softglaze_pdft_id' => (string) $id, 'softglaze_pdft_note' => 'A note.' ), Actions::document_nonce( 'note', $id ) ),
			'bulk set_decision' => array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_decision', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_decision' => 'fix', 'softglaze_pdft_confirm' => 'yes' ), Actions::bulk_confirm_nonce( 'set_decision' ) ),
			'bulk set_status'   => array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_status', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_status' => 'checked' ), Actions::bulk_confirm_nonce( 'set_status' ) ),
			'bulk set_answers'  => array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'set_answers', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_q1_us' => 'no' ), Actions::bulk_confirm_nonce( 'set_answers' ) ),
			'bulk assign'       => array( 'process_bulk_confirm_request', array( 'softglaze_pdft_bulk_kind' => 'assign', 'softglaze_pdft_ids' => $ids, 'softglaze_pdft_assignee' => (string) $this->admin ), Actions::bulk_confirm_nonce( 'assign' ) ),
		);
		$before     = $this->snapshot();

		foreach ( $cases as $label => $case ) {
			wp_set_current_user( $this->admin );
			self::request( 'GET', $case[1], wp_create_nonce( $case[2] ) );
			$this->assertSame( 405, self::attempt( $case[0] )['died'], $label . ': GET is refused.' );

			self::request( 'POST', $case[1], null );
			$this->assertSame( 403, self::attempt( $case[0] )['died'], $label . ': a missing nonce is refused.' );

			self::request( 'POST', $case[1], 'not-a-nonce' );
			$this->assertSame( 403, self::attempt( $case[0] )['died'], $label . ': a wrong nonce is refused.' );

			$other = 'note' === $label ? Actions::document_nonce( 'decision', $id ) : Actions::document_nonce( 'note', $id );
			self::request( 'POST', $case[1], wp_create_nonce( $other ) );
			$this->assertSame( 403, self::attempt( $case[0] )['died'], $label . ': the nonce of another form is refused.' );

			foreach ( array( $subscriber, $editor ) as $user ) {
				wp_set_current_user( $user );
				self::request( 'POST', $case[1], wp_create_nonce( $case[2] ) );
				$this->assertSame( 403, self::attempt( $case[0] )['died'], $label . ': user ' . $user . ' without the plugin capability is refused.' );
			}
			$this->assertSame( $before, $this->snapshot(), $label . ': nothing changed.' );
		}

		wp_set_current_user( $this->admin );
		self::request( 'POST', array( 'softglaze_pdft_bulk_kind' => 'set_everything' ), wp_create_nonce( Actions::bulk_confirm_nonce( 'set_everything' ) ) );
		$this->assertSame( 400, self::attempt( 'process_bulk_confirm_request' )['died'], 'An unknown bulk kind is refused.' );
		self::request( 'POST', array( 'softglaze_pdft_id' => '999999', 'softglaze_pdft_decision' => 'fix' ), wp_create_nonce( Actions::document_nonce( 'decision', 999999 ) ) );
		$this->assertSame( 404, self::attempt( 'process_decision_request' )['died'], 'An unknown document is refused.' );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * An assignee who is no longer in the "Assigned to" list (another role
	 * now, or past the first 500 people) is the selected choice of the form, and saving the form
	 * with other changes keeps them. "Nobody" is still a choice staff make, and another person who
	 * cannot use Foliosift is still refused.
	 */
	public function test_decision_form_keeps_an_assignee_who_left_the_list() {
		$id    = $this->ids['form'];
		$clerk = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Example Records Clerk',
			)
		);
		$this->assertSame( 'changed', ( new Workflow() )->set_assignee( $id, $clerk, $this->admin )['result'] );
		( new WP_User( $clerk ) )->set_role( 'editor' );
		$this->assertFalse( Triage::is_assignable( $clerk ) );

		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . self::detail( $id ) . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$selected = ( new DOMXPath( $dom ) )->query( '//select[@id="softglaze-pdft-assignee"]/option[@selected]' );
		$this->assertSame( 1, $selected->length, 'One choice is selected.' );
		$this->assertSame( (string) $clerk, $selected->item( 0 )->getAttribute( 'value' ) );
		$this->assertStringContainsString( 'Example Records Clerk', $selected->item( 0 )->textContent );

		// The browser posts the selected choice back with the fields staff changed.
		$logged = count( self::log_rows( $id ) );
		$fields = array(
			'softglaze_pdft_id'       => (string) $id,
			'softglaze_pdft_decision' => 'fix',
			'softglaze_pdft_status'   => 'in_progress',
			'softglaze_pdft_assignee' => (string) $clerk,
			'softglaze_pdft_note'     => '',
		);
		self::request( 'POST', $fields, wp_create_nonce( Actions::document_nonce( 'decision', $id ) ) );
		$this->assertSame( 'decision_saved', self::query_of( Actions::process_decision_request() )['softglaze_pdft_notice'] );
		$row = $this->row( 'form' );
		$this->assertSame( (string) $clerk, $row['assignee'], 'The assignee is kept.' );
		$this->assertSame( array( 'fix', 'in_progress' ), array( $row['triage'], $row['workflow_status'] ) );
		$this->assertSame( array( 'triage', 'status' ), array_column( array_slice( self::log_rows( $id ), $logged ), 'event' ), 'Only what changed is logged.' );

		// Another person who cannot use Foliosift is refused, and nothing changes.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		self::request( 'POST', array( 'softglaze_pdft_assignee' => (string) $editor, 'softglaze_pdft_status' => 'checked' ) + $fields, wp_create_nonce( Actions::document_nonce( 'decision', $id ) ) );
		$this->assertSame( 'assignee_invalid', self::query_of( Actions::process_decision_request() )['softglaze_pdft_notice'] );
		$this->assertSame( array( (string) $clerk, 'in_progress' ), array( $this->row( 'form' )['assignee'], $this->row( 'form' )['workflow_status'] ) );

		// Choosing "Nobody" clears the assignee.
		self::request( 'POST', array( 'softglaze_pdft_assignee' => '0' ) + $fields, wp_create_nonce( Actions::document_nonce( 'decision', $id ) ) );
		$this->assertSame( 'decision_saved', self::query_of( Actions::process_decision_request() )['softglaze_pdft_notice'] );
		$this->assertNull( $this->row( 'form' )['assignee'] );
	}
}
