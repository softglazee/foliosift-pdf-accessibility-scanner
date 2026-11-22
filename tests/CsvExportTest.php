<?php
/**
 * The CSV export.
 *
 * @package SoftGlaze\PdfTriage
 */

use SoftGlaze\PdfTriage\Admin\Documents_Screen;
use SoftGlaze\PdfTriage\Admin\Export_Screen;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Suggestions;
use SoftGlaze\PdfTriage\Usage_Repository;
use SoftGlaze\PdfTriage\Workflow;

/**
 * Header, BOM, formula guard, values, filters, nonce and capability, memory at 5,000 rows, and
 * the Export tab.
 */
class CsvExportTest extends WP_UnitTestCase {

	/**
	 * The export's column list, with `producer` after `pdf_version`.
	 */
	const EXPECTED_COLUMNS = array( 'document_id', 'file_name', 'url', 'source', 'attachment_id', 'file_size_bytes', 'page_count', 'pdf_version', 'producer', 'tagged', 'title', 'display_doc_title', 'language', 'text_layer', 'likely_scanned', 'has_form_fields', 'encrypted', 'pdfua_claimed', 'posted_date', 'posted_date_source', 'pdf_created', 'pdf_modified', 'changed_after_cutoff', 'used_on_published_pages', 'used_on_total', 'first_page_url', 'page_urls', 'in_archive_area_only', 'rule_profile', 'cutoff_date', 'suggestion', 'suggestion_basis', 'suggestion_reasons', 'priority_score', 'priority_band', 'decision', 'decision_basis', 'status', 'assignee', 'last_note', 'last_updated_gmt', 'scan_status', 'scan_error', 'scanned_gmt' );

	/**
	 * Request globals before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $globals_before = array();

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private $admin = 0;

	/**
	 * A site in Chicago with no profile, and an administrator.
	 */
	public function set_up() {
		parent::set_up();
		$this->globals_before = array(
			'get'     => $_GET,
			'request' => $_REQUEST,
			'server'  => $_SERVER,
		);
		update_option( 'timezone_string', 'America/Chicago' );
		delete_option( Settings::OPTION );
		delete_option( 'softglaze_pdft_scan_state' );
		_set_cron_array( array() );
		$this->admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'csv-admin',
			)
		);
		wp_set_current_user( $this->admin );
		$GLOBALS['softglaze_pdft_last_die_status'] = null;
	}

	/**
	 * Restores the request globals and the screen.
	 */
	public function tear_down() {
		$_GET     = $this->globals_before['get'];
		$_REQUEST = $this->globals_before['request'];
		$_SERVER  = $this->globals_before['server'];
		unset( $GLOBALS['title'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * One document row with plain defaults.
	 *
	 * @param string               $name Unique name.
	 * @param array<string, mixed> $data Column values.
	 * @return int
	 */
	private static function seed( $name, array $data = array() ) {
		return ( new Repository() )->upsert(
			$data + array(
				'url_hash'       => sha1( 'csv-test:' . $name ),
				'url'            => 'http://example.org/wp-content/uploads/2019/03/' . $name . '.pdf',
				'source'         => 'media',
				'file_rel_path'  => '2019/03/' . $name . '.pdf',
				'scan_status'    => 'analysed',
				'uploaded_gmt'   => '2019-03-01 15:00:00',
				'first_seen_gmt' => '2026-11-01 05:00:00',
			)
		);
	}

	/**
	 * Streams documents into memory.
	 *
	 * @param int[]         $ids     Document IDs.
	 * @param string[]|null $columns Columns; every column when null.
	 * @param bool          $bom     Whether to write the byte order mark.
	 * @return array{count: int, raw: string, rows: array<int, array<int, string>>}
	 */
	private static function export( array $ids, $columns = null, $bom = false ) {
		$out   = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test reads a memory stream.
		$count = Csv_Exporter::stream( $out, $ids, null === $columns ? Csv_Exporter::columns() : $columns, $bom );
		rewind( $out );
		$raw = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test reads a memory stream.

		return array(
			'count' => $count,
			'raw'   => $raw,
			'rows'  => self::parse( $raw ),
		);
	}

	/**
	 * CSV text back into rows, as a spreadsheet reads it (BOM removed, RFC 4180 quoting).
	 *
	 * @param string $raw CSV text.
	 * @return array<int, array<int, string>>
	 */
	private static function parse( $raw ) {
		if ( 0 === strpos( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test reads a memory stream.
		fwrite( $handle, $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- test writes a memory stream.
		rewind( $handle );
		$rows = array();
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- reading a CSV.
			$rows[] = $line;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test reads a memory stream.
		return $rows;
	}

	/**
	 * One exported row as column => value.
	 *
	 * @param array<int, array<int, string>> $rows Parsed CSV.
	 * @param int                            $line Row after the header (0 for the first).
	 * @return array<string, string>
	 */
	private static function assoc( array $rows, $line = 0 ) {
		return array_combine( $rows[0], $rows[ $line + 1 ] );
	}

	/**
	 * Records the HTTP status wp_die() was called with, then lets the test handler throw.
	 *
	 * @return void
	 */
	private function track_die_status() {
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
	 * Sets the GET request of the export link.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 * @return void
	 */
	private static function request( array $query ) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $query;
		$_REQUEST                  = $query;
	}

	/**
	 * Runs the request check and returns the export, the redirect URL or the wp_die() status.
	 *
	 * @return array{died: int|null, result: mixed}
	 */
	private static function run_request() {
		try {
			return array(
				'died'   => null,
				'result' => Csv_Exporter::process_request(),
			);
		} catch ( WPDieException $e ) {
			return array(
				'died'   => (int) $GLOBALS['softglaze_pdft_last_die_status'],
				'result' => null,
			);
		}
	}

	/**
	 * The handler is registered for logged-in users only.
	 */
	public function test_handler_is_registered_for_logged_in_users_only() {
		$this->assertNotFalse( has_action( 'admin_post_softglaze_pdft_export_csv', array( Csv_Exporter::class, 'handle_request' ) ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_softglaze_pdft_export_csv' ) );
		$this->assertSame( 500, Csv_Exporter::CHUNK );
	}

	/**
	 * The header row is the column list, in order.
	 */
	public function test_header_row_lists_every_column_in_order() {
		$this->assertSame( self::EXPECTED_COLUMNS, Csv_Exporter::columns() );

		$id  = self::seed( 'header' );
		$csv = self::export( array( $id ) );
		$this->assertSame( 1, $csv['count'] );
		$this->assertCount( 2, $csv['rows'] );
		$this->assertSame( self::EXPECTED_COLUMNS, $csv['rows'][0] );
		$this->assertSame( "document_id,file_name,url,source,attachment_id,file_size_bytes,page_count,pdf_version,producer,tagged,title,display_doc_title,language,text_layer,likely_scanned,has_form_fields,encrypted,pdfua_claimed,posted_date,posted_date_source,pdf_created,pdf_modified,changed_after_cutoff,used_on_published_pages,used_on_total,first_page_url,page_urls,in_archive_area_only,rule_profile,cutoff_date,suggestion,suggestion_basis,suggestion_reasons,priority_score,priority_band,decision,decision_basis,status,assignee,last_note,last_updated_gmt,scan_status,scan_error,scanned_gmt\n", substr( $csv['raw'], 0, strpos( $csv['raw'], "\n" ) + 1 ) );

		// The filter may remove and reorder columns; a key it invents is dropped.
		$filter = static function () {
			return array( 'title', 'document_id', 'invented_column' );
		};
		add_filter( 'softglaze_pdft_export_columns', $filter );
		$this->assertSame( array( 'title', 'document_id' ), Csv_Exporter::columns() );
		remove_filter( 'softglaze_pdft_export_columns', $filter );
	}

	/**
	 * The byte order mark is written when asked for, and the request falls back to the setting.
	 */
	public function test_bom_on_and_off() {
		$id = self::seed( 'bom', array( 'title' => 'Procès-verbal München' ) );

		$with = self::export( array( $id ), array( 'document_id', 'title' ), true );
		$this->assertSame( "\xEF\xBB\xBF", substr( $with['raw'], 0, 3 ) );
		$this->assertSame( 'Procès-verbal München', self::assoc( $with['rows'] )['title'] );

		$without = self::export( array( $id ), array( 'document_id', 'title' ), false );
		$this->assertSame( 'document_id,title', substr( $without['raw'], 0, 17 ) );
		$this->assertSame( 'Procès-verbal München', self::assoc( $without['rows'] )['title'], 'UTF-8 either way' );

		$nonce = wp_create_nonce( Csv_Exporter::NONCE );
		foreach ( array(
			array( 'on', true, true ),
			array( 'off', true, false ),
			array( 'on', false, true ),
			array( 'off', false, false ),
			array( null, true, true ),
			array( null, false, false ),
			array( 'sideways', false, false ),
		) as $case ) {
			list( $value, $setting, $expected ) = $case;
			update_option( Settings::OPTION, array( 'csv_bom' => $setting ) );
			$query = array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
			);
			if ( null !== $value ) {
				$query['bom'] = $value;
			}
			self::request( $query );
			$result = self::run_request();
			$this->assertNull( $result['died'] );
			$this->assertSame( $expected, $result['result']['bom'], wp_json_encode( $case ) );
		}
	}

	/**
	 * S9: every cell that starts with =, +, -, @, tab or CR gets a leading apostrophe.
	 */
	public function test_formula_guard_for_each_lead_character() {
		foreach ( array( '=1+1', '+1', '-1', '@SUM(A1)', "\tTab", "\rReturn" ) as $value ) {
			$this->assertSame( "'" . $value, Csv_Exporter::guard( $value ), wp_json_encode( $value ) );
		}
		foreach ( array( '', 'Agenda', '1-2', '2019-03-01', "'quoted", ' =space first' ) as $value ) {
			$this->assertSame( $value, Csv_Exporter::guard( $value ), wp_json_encode( $value ) );
		}
		$this->assertSame( '12', Csv_Exporter::guard( 12 ) );
		$this->assertSame( '', Csv_Exporter::guard( null ) );

		$ids = array();
		foreach ( array( '=' => '=HYPERLINK("http://example.invalid","x")', 'plus' => '+cmd|\' /C calc\'!A0', 'minus' => '-2+3', 'at' => '@SUM(1+1)', 'tab' => "\t=1+1", 'cr' => "\r=1+1" ) as $name => $title ) {
			$ids[ $name ] = self::seed(
				'guard-' . sanitize_key( $name ),
				array(
					'title'    => $title,
					'producer' => $title,
				)
			);
			// The title column holds what the PDF said; written directly so a leading tab or CR survives.
			global $wpdb;
			$wpdb->update( Installer::table_name( 'documents' ), array( 'title' => $title ), array( 'id' => $ids[ $name ] ) );
		}
		( new Workflow() )->add_note( $ids['='], '=1+1 in a note', $this->admin );
		( new Workflow() )->add_note( $ids['plus'], '@note', $this->admin );

		$csv = self::export( array_values( $ids ), array( 'document_id', 'title', 'producer', 'last_note' ) );
		$this->assertSame( count( $ids ), $csv['count'] );
		$by_id = array();
		foreach ( array_slice( $csv['rows'], 1 ) as $row ) {
			$by_id[ (int) $row[0] ] = $row;
		}
		$this->assertSame( '\'=HYPERLINK("http://example.invalid","x")', $by_id[ $ids['='] ][1] );
		$this->assertSame( '\'=HYPERLINK("http://example.invalid","x")', $by_id[ $ids['='] ][2], 'F23: the producer is guarded too' );
		$this->assertSame( '\'+cmd|\' /C calc\'!A0', $by_id[ $ids['plus'] ][1] );
		$this->assertSame( "'-2+3", $by_id[ $ids['minus'] ][1] );
		$this->assertSame( "'@SUM(1+1)", $by_id[ $ids['at'] ][1] );
		$this->assertSame( "'\t=1+1", $by_id[ $ids['tab'] ][1] );
		$this->assertSame( "'\r=1+1", $by_id[ $ids['cr'] ][1] );
		$this->assertSame( "'=1+1 in a note", $by_id[ $ids['='] ][3] );
		$this->assertSame( "'@note", $by_id[ $ids['plus'] ][3] );
	}

	/**
	 * Every column of one fully described row.
	 */
	public function test_values_of_one_row() {
		update_option( Settings::OPTION, array( 'rule_profile' => 'us_title2_large' ) );
		$attachment = self::factory()->attachment->create_object(
			array(
				'file'           => '2019/03/agenda.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$page       = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'permits',
				'post_title'  => 'Permits',
			)
		);
		$draft      = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'Draft',
			)
		);
		$id         = self::seed(
			'agenda',
			array(
				'attachment_id'       => $attachment,
				'file_rel_path'       => '2019/03/agenda.pdf',
				'url'                 => 'http://example.org/wp-content/uploads/2019/03/agenda.pdf',
				'file_size'           => 4747,
				'page_count'          => 3,
				'pdf_version'         => '1.7',
				'producer'            => 'Writer',
				'is_tagged'           => 2,
				'title'               => 'Agenda, March',
				'display_doc_title'   => 1,
				'lang'                => 'en-US',
				'text_layer'          => 'partial',
				'likely_scanned'      => 0,
				'has_forms'           => 1,
				'is_encrypted'        => 0,
				'pdfua_part'          => '1',
				'uploaded_gmt'        => '2019-03-01 03:00:00',
				'pdf_created_gmt'     => '2019-02-27 18:30:00',
				'pdf_modified_gmt'    => '2027-05-01 12:00:00',
				'scanned_gmt'         => '2026-11-20 10:00:00',
				'answer_in_use'       => 'yes',
				'triage'              => 'fix',
				'workflow_status'     => 'in_progress',
				'assignee'            => $this->admin,
				'updated_gmt'         => '2026-11-21 09:15:00',
				'scan_error'          => 'page_text_error',
				'first_seen_gmt'      => '2026-11-01 05:00:00',
				'posted_override_gmt' => null,
			)
		);
		$usage      = new Usage_Repository();
		$now        = '2026-11-20 10:00:00';
		$usage->upsert(
			$id,
			'post',
			$page,
			'content',
			array(
				'post_type'       => 'page',
				'post_status'     => 'publish',
				'in_archive_area' => 0,
			),
			$now
		);
		$usage->upsert(
			$id,
			'post',
			$draft,
			'content',
			array(
				'post_type'       => 'page',
				'post_status'     => 'draft',
				'in_archive_area' => 0,
			),
			$now
		);
		$usage->recompute( array( $id ) );
		( new Workflow() )->add_note( $id, 'First note', $this->admin );
		( new Workflow() )->add_note( $id, 'Sent to the vendor, line one' . "\n" . 'line two', $this->admin );
		self::set_columns_raw( $id, array( 'updated_gmt' => '2026-11-21 09:15:00' ) );
		$row = ( new Repository() )->get( $id );
		$this->assertSame( 'fix', $row['suggestion'] );

		$csv   = self::export( array( $id ) );
		$cells = self::assoc( $csv['rows'] );

		$this->assertSame( (string) $id, $cells['document_id'] );
		$this->assertSame( 'agenda.pdf', $cells['file_name'] );
		$this->assertSame( 'http://example.org/wp-content/uploads/2019/03/agenda.pdf', $cells['url'] );
		$this->assertSame( 'media', $cells['source'] );
		$this->assertSame( (string) $attachment, $cells['attachment_id'] );
		$this->assertSame( '4747', $cells['file_size_bytes'] );
		$this->assertSame( '3', $cells['page_count'] );
		$this->assertSame( '1.7', $cells['pdf_version'] );
		$this->assertSame( 'Writer', $cells['producer'] );
		$this->assertSame( 'partly', $cells['tagged'] );
		$this->assertSame( 'Agenda, March', $cells['title'] );
		$this->assertSame( 'yes', $cells['display_doc_title'] );
		$this->assertSame( 'en-US', $cells['language'] );
		$this->assertSame( 'partial', $cells['text_layer'] );
		$this->assertSame( 'no', $cells['likely_scanned'] );
		$this->assertSame( 'yes', $cells['has_form_fields'] );
		$this->assertSame( 'no', $cells['encrypted'] );
		$this->assertSame( '1', $cells['pdfua_claimed'] );
		// 03:00 UTC on 1 March is the evening of 28 February in Chicago.
		$this->assertSame( '2019-02-28', $cells['posted_date'] );
		$this->assertSame( 'upload', $cells['posted_date_source'] );
		$this->assertSame( '2019-02-27 12:30:00', $cells['pdf_created'] );
		$this->assertSame( '2027-05-01 07:00:00', $cells['pdf_modified'] );
		$this->assertSame( 'yes', $cells['changed_after_cutoff'], 'ModDate after 2027-04-26: B4 not met' );
		$this->assertSame( '1', $cells['used_on_published_pages'] );
		$this->assertSame( '2', $cells['used_on_total'] );
		$this->assertSame( get_permalink( $page ), $cells['first_page_url'] );
		$this->assertSame( get_permalink( $page ) . '|' . get_permalink( $draft ), $cells['page_urls'] );
		$this->assertSame( 'no', $cells['in_archive_area_only'] );
		$this->assertSame( 'us_title2_large', $cells['rule_profile'] );
		$this->assertSame( '2027-04-26', $cells['cutoff_date'] );
		$this->assertSame( 'fix', $cells['suggestion'] );
		$this->assertSame( '', $cells['suggestion_basis'] );
		$this->assertSame( str_replace( ',', '|', (string) $row['suggestion_reasons'] ), $cells['suggestion_reasons'] );
		$this->assertSame( (string) $row['priority_score'], $cells['priority_score'] );
		$this->assertContains( $cells['priority_band'], array( 'high', 'medium', 'low' ) );
		$this->assertSame( 'fix', $cells['decision'] );
		$this->assertSame( '', $cells['decision_basis'] );
		$this->assertSame( 'in_progress', $cells['status'] );
		$this->assertSame( 'csv-admin', $cells['assignee'], 'the display name, which the factory sets to the login here' );
		$this->assertSame( "Sent to the vendor, line one\nline two", $cells['last_note'], 'the latest note, line break kept' );
		$this->assertSame( '2026-11-21 09:15:00', $cells['last_updated_gmt'] );
		$this->assertSame( 'analysed', $cells['scan_status'] );
		$this->assertSame( 'page_text_error', $cells['scan_error'] );
		$this->assertSame( '2026-11-20 10:00:00', $cells['scanned_gmt'] );

		// Without a profile the profile columns are empty; a linked row has no attachment ID; the first-seen date is the posted date.
		update_option( Settings::OPTION, array( 'rule_profile' => '' ) );
		$linked = self::seed(
			'linked',
			array(
				'source'         => 'external',
				'url'            => 'https://example.invalid/files/report%20final.pdf',
				'file_rel_path'  => null,
				'uploaded_gmt'   => null,
				'scan_status'    => 'external',
				'first_seen_gmt' => '2026-11-01 05:00:00',
			)
		);
		$cells  = self::assoc( self::export( array( $linked ) )['rows'] );
		$this->assertSame( 'report final.pdf', $cells['file_name'] );
		$this->assertSame( '', $cells['attachment_id'] );
		$this->assertSame( '2026-11-01', $cells['posted_date'] );
		$this->assertSame( 'first_seen', $cells['posted_date_source'] );
		$this->assertSame( '', $cells['rule_profile'] );
		$this->assertSame( '', $cells['cutoff_date'] );
		$this->assertSame( '', $cells['changed_after_cutoff'] );
		$this->assertSame( '', $cells['tagged'] );
		$this->assertSame( '', $cells['first_page_url'] );
		$this->assertSame( 'undecided', $cells['decision'] );
		$this->assertSame( 'not_started', $cells['status'] );
		$this->assertSame( '', $cells['last_note'] );
	}

	/**
	 * Writes columns directly.
	 *
	 * @param int                  $id   Document ID.
	 * @param array<string, mixed> $data Columns.
	 * @return void
	 */
	private static function set_columns_raw( $id, array $data ) {
		global $wpdb;
		$wpdb->update( Installer::table_name( 'documents' ), $data, array( 'id' => $id ) );
	}

	/**
	 * F8: the export has the rows of the current filter, in document ID order.
	 */
	public function test_current_filter_decides_the_rows() {
		$ids = array();
		foreach ( array( 'fix', 'undecided', 'fix', 'archive_candidate', 'fix' ) as $n => $decision ) {
			$ids[] = self::seed(
				'filter-' . $n,
				array(
					'triage'     => $decision,
					'file_size'  => 1000 - $n,
					'is_tagged'  => $n % 2,
					'text_layer' => 'full',
				)
			);
		}

		$nonce = wp_create_nonce( Csv_Exporter::NONCE );
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
				'decision' => 'fix',
				'orderby'  => 'file_size',
				'order'    => 'asc',
			)
		);
		$result = self::run_request()['result'];
		$this->assertSame( array( $ids[0], $ids[2], $ids[4] ), $result['ids'], 'ID order, whatever the list sort' );
		$expected = ( new Document_Query( array( 'decision' => 'fix' ) ) )->ids();
		sort( $expected );
		$this->assertSame( $expected, $result['ids'] );
		$this->assertSame( 3, self::export( $result['ids'] )['count'] );

		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
				'decision' => 'fix',
				'signal'   => 'untagged',
			)
		);
		$this->assertSame( array( $ids[0], $ids[2], $ids[4] ), self::run_request()['result']['ids'] );

		// A value outside the allow-list is no filter, as on the Documents tab.
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
				'decision' => "fix' OR 1=1 --",
			)
		);
		$this->assertSame( $ids, self::run_request()['result']['ids'] );
	}

	/**
	 * The column picker: chosen columns in list order, unknown keys dropped, none chosen goes back
	 * to the Export tab, no column field means every column.
	 */
	public function test_column_picker() {
		$nonce = wp_create_nonce( Csv_Exporter::NONCE );
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
				'columns'  => array( 'none', 'title', 'document_id', 'bogus', '<script>' ),
			)
		);
		$this->assertSame( array( 'document_id', 'title' ), self::run_request()['result']['columns'] );

		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
				'columns'  => array( 'none' ),
				'decision' => 'fix',
			)
		);
		$url = self::run_request()['result'];
		$this->assertIsString( $url );
		$this->assertStringStartsWith( admin_url( 'upload.php?page=softglaze-pdft&tab=export' ), $url );
		$this->assertStringContainsString( 'decision=fix', $url );
		$this->assertStringContainsString( 'softglaze_pdft_notice=export_no_columns', $url );

		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => $nonce,
			)
		);
		$this->assertSame( Csv_Exporter::columns(), self::run_request()['result']['columns'] );
	}

	/**
	 * S1, S2: a nonce and the plugin capability are required; nothing is exported otherwise.
	 */
	public function test_nonce_and_capability_are_required() {
		$this->track_die_status();
		self::seed( 'secret', array( 'title' => 'Not for editors' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		self::request( array( 'action' => Csv_Exporter::ACTION ) );
		$this->assertSame( 403, self::run_request()['died'], 'no nonce' );

		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => 'not-a-nonce',
			)
		);
		$this->assertSame( 403, self::run_request()['died'], 'wrong nonce' );

		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => wp_create_nonce( 'softglaze_pdft_scan' ),
			)
		);
		$this->assertSame( 403, self::run_request()['died'], 'a nonce of another form' );

		wp_set_current_user( $editor );
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => wp_create_nonce( Csv_Exporter::NONCE ),
			)
		);
		$this->assertSame( 403, self::run_request()['died'], 'an editor with a nonce of their own' );

		wp_set_current_user( 0 );
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => wp_create_nonce( Csv_Exporter::NONCE ),
			)
		);
		$this->assertSame( 403, self::run_request()['died'], 'logged out' );

		wp_set_current_user( $this->admin );
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => wp_create_nonce( Csv_Exporter::NONCE ),
			)
		);
		$done = self::run_request();
		$this->assertNull( $done['died'] );
		$this->assertCount( 1, $done['result']['ids'] );
		$this->assertMatchesRegularExpression( '/^softglaze-pdft-example\.org-\d{4}-\d{2}-\d{2}\.csv$/', $done['result']['filename'] );

		// The capability filter widens access only through code (S11).
		$filter = static function () {
			return 'edit_pages';
		};
		add_filter( 'softglaze_pdft_capability', $filter );
		wp_set_current_user( $editor );
		self::request(
			array(
				'action'   => Csv_Exporter::ACTION,
				'_wpnonce' => wp_create_nonce( Csv_Exporter::NONCE ),
			)
		);
		$this->assertNull( self::run_request()['died'] );
		remove_filter( 'softglaze_pdft_capability', $filter );
	}

	/**
	 * 5,000 rows with usage rows and notes stream in under 30 s and under
	 * 64 MB above the memory in use before the export.
	 */
	public function test_five_thousand_rows_stay_under_64_mb() {
		global $wpdb;
		update_option( Settings::OPTION, array( 'rule_profile' => 'us_title2_large' ) );
		$pages = array();
		for ( $p = 0; $p < 40; $p++ ) {
			$pages[] = self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 0 === $p % 5 ? 'draft' : 'publish',
				)
			);
		}

		$documents = Installer::table_name( 'documents' );
		$columns   = array( 'url_hash', 'url', 'source', 'file_rel_path', 'file_size', 'uploaded_gmt', 'first_seen_gmt', 'scan_status', 'page_count', 'is_tagged', 'title', 'lang', 'text_layer', 'has_forms', 'pdf_modified_gmt', 'producer', 'triage', 'workflow_status', 'suggestion', 'priority_score' );
		for ( $start = 1; $start <= 5000; $start += 250 ) {
			$groups = array();
			$values = array( $documents );
			for ( $n = $start; $n < $start + 250; $n++ ) {
				$groups[] = '(' . implode( ', ', array_fill( 0, count( $columns ), '%s' ) ) . ')';
				$values   = array_merge(
					$values,
					array(
						sha1( 'csv-bulk:' . $n ),
						'http://example.org/wp-content/uploads/2020/01/bulk-' . $n . '.pdf',
						'media',
						'2020/01/bulk-' . $n . '.pdf',
						(string) ( 20000 + $n ),
						'2020-01-15 12:00:00',
						'2026-11-01 05:00:00',
						'analysed',
						(string) ( 1 + $n % 40 ),
						(string) ( $n % 3 ),
						'Example County Minutes ' . $n . ' - Gebühren, café',
						'en-US',
						'full',
						(string) ( $n % 2 ),
						'2021-06-01 00:00:00',
						0 === $n % 50 ? '=HYPERLINK("http://example.invalid","x")' : 'Writer',
						0 === $n % 4 ? 'fix' : 'undecided',
						'not_started',
						'needs_answers',
						(string) ( $n % 100 ),
					)
				);
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statement is built from placeholders only.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (' . implode( ', ', $columns ) . ') VALUES ' . implode( ', ', $groups ), $values ) );
		}
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id', $documents ) ) );
		$this->assertCount( 5000, $ids );

		$usage  = Installer::table_name( 'usage' );
		$groups = array();
		$values = array( $usage );
		foreach ( $ids as $i => $id ) {
			foreach ( array( 0, 1 ) as $k ) {
				$groups[] = '(%d, %s, %d, %s, %s, %s, %d, %s, %s)';
				$page     = $pages[ ( $i + $k * 7 ) % count( $pages ) ];
				$values   = array_merge( $values, array( $id, 'post', $page, 'content', 'page', get_post_status( $page ), 0, '2026-11-01 05:00:00', '2026-11-01 05:00:00' ) );
			}
			if ( count( $groups ) >= 400 ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statement is built from placeholders only.
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (document_id, object_type, object_id, context, post_type, post_status, in_archive_area, first_seen_gmt, last_seen_gmt) VALUES ' . implode( ', ', $groups ), $values ) );
				$groups = array();
				$values = array( $usage );
			}
		}
		$log = new SoftGlaze\PdfTriage\Log_Repository();
		foreach ( array_slice( $ids, 0, 1000 ) as $id ) {
			$log->add( $id, 'note', null, null, $this->admin, null, 'Checked by the clerk; send to vendor in spring. Ünïcödé.' );
		}
		wp_cache_flush();

		$bytes = 0;
		$lines = 0;
		gc_collect_cycles();
		$before = memory_get_usage();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$started = microtime( true );
		ob_start(
			static function ( $chunk ) use ( &$bytes, &$lines ) {
				$bytes += strlen( $chunk );
				$lines += substr_count( $chunk, "\n" );
				return '';
			},
			65536
		);
		$out   = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the export's own output stream.
		$count = Csv_Exporter::stream( $out, $ids, Csv_Exporter::columns(), true );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the export's own output stream.
		ob_end_clean();
		$seconds = microtime( true ) - $started;
		$peak    = memory_get_peak_usage() - $before;

		fwrite( STDERR, sprintf( "\n[CsvExportTest] 5,000 rows: %d rows, %d lines, %s bytes, %.2f s, peak %.1f MB above %.1f MB in use (PHP %s)\n", $count, $lines, number_format( $bytes ), $seconds, $peak / MB_IN_BYTES, $before / MB_IN_BYTES, PHP_VERSION ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- measurement printed for the phase report.

		$this->assertSame( 5000, $count );
		$this->assertGreaterThanOrEqual( 5001, $lines );
		$this->assertLessThan( 30.0, $seconds );
		$this->assertLessThan( 64 * MB_IN_BYTES, $peak );
	}

	/**
	 * No deprecation from the CSV writer (PHP 8.4 deprecates leaving out fputcsv()'s escape), and
	 * every fputcsv() call in the plugin passes all five arguments.
	 */
	public function test_no_deprecation_and_every_fputcsv_has_five_arguments() {
		$id     = self::seed( 'deprecation', array( 'title' => 'A "quoted" title, with a comma and a back\\slash' ) );
		$errors = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the test records every notice the export raises.
		set_error_handler(
			static function ( $errno, $errstr ) use ( &$errors ) {
				$errors[] = $errno . ': ' . $errstr;
				return true;
			}
		);
		$csv = self::export( array( $id ), array( 'document_id', 'title' ) );
		restore_error_handler();
		$this->assertSame( array(), $errors );
		$this->assertSame( 'A "quoted" title, with a comma and a back\\slash', self::assoc( $csv['rows'] )['title'] );
		$this->assertStringContainsString( '"A ""quoted"" title, with a comma and a back\\slash"', $csv['raw'], 'RFC 4180 quoting, no escape character' );

		$root  = dirname( __DIR__ ) . '/foliosift-pdf-accessibility-scanner/includes';
		$calls = 0;
		$tree  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $tree as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads the plugin source.
			if ( preg_match_all( '/\bfputcsv\s*\(([^;]*)\);/', $source, $m ) ) {
				foreach ( $m[1] as $args ) {
					++$calls;
					$this->assertSame( 4, substr_count( $args, ',' ) - substr_count( $args, "','" ), $file->getFilename() . ': fputcsv(' . $args . ')' );
					$this->assertStringContainsString( "',', '\"', ''", $args );
				}
			}
		}
		$this->assertGreaterThan( 0, $calls );
	}

	/**
	 * The Export tab: filter summary, count, column picker, BOM checkbox, the not-legal-advice footer
	 * above the button, a GET form to admin-post.php with the nonce and the filters.
	 */
	public function test_export_tab() {
		update_option( Settings::OPTION, array( 'csv_bom' => false ) );
		self::seed( 'tab-fix', array( 'triage' => 'fix' ) );
		self::seed( 'tab-other' );
		$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php?page=softglaze-pdft&tab=export';
		$_SERVER['HTTP_HOST']   = 'example.org';
		set_current_screen( 'media_page_softglaze-pdft' );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		$_GET             = array(
			'page'     => 'softglaze-pdft',
			'tab'      => 'export',
			'decision' => 'fix',
			's'        => 'tab-fix',
		);

		ob_start();
		( new Export_Screen() )->render();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $html, '<h1' ) );
		$this->assertMatchesRegularExpression( '/<a [^>]*class="nav-tab nav-tab-active"[^>]*aria-current="page"[^>]*>Export<\/a>/', $html );
		$this->assertStringContainsString( 'Decision: Fix', wp_strip_all_tags( $html ) );
		$this->assertStringContainsString( 'File name or title: tab-fix', wp_strip_all_tags( $html ) );
		$this->assertMatchesRegularExpression( '/<form [^>]*method="get"[^>]*action="' . preg_quote( esc_url( admin_url( 'admin-post.php' ) ), '/' ) . '"/', $html );
		$this->assertStringContainsString( 'name="action" value="softglaze_pdft_export_csv"', $html );
		$this->assertMatchesRegularExpression( '/name="_wpnonce" value="([a-f0-9]+)"/', $html );
		preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $html, $nonce );
		$this->assertSame( 1, wp_verify_nonce( $nonce[1], Csv_Exporter::NONCE ) );
		$this->assertStringContainsString( 'name="decision" value="fix"', $html );
		foreach ( Csv_Exporter::columns() as $column ) {
			$this->assertMatchesRegularExpression( '/<input type="checkbox" [^>]*name="columns\[\]" value="' . $column . '" checked/', $html, $column );
		}
		$this->assertStringContainsString( 'name="columns[]" value="none"', $html );
		$this->assertMatchesRegularExpression( '/<input type="hidden" name="bom" value="off"/', $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" [^>]*name="bom" value="on"(?! checked)/', $html, 'the setting is off' );
		$footer = strpos( $html, 'softglaze-pdft-footer' );
		$button = strpos( $html, 'Download CSV' );
		$this->assertNotFalse( $footer );
		$this->assertNotFalse( $button );
		$this->assertLessThan( $button, $footer, 'the section 2.5 footer is above the button' );
		$this->assertStringContainsString( 'It is not legal advice', $html );
		$this->assertStringContainsString( '1 file', wp_strip_all_tags( $html ) );
	}

	/**
	 * The Documents tab links to the Export tab with its filters.
	 */
	public function test_documents_tab_links_to_the_export_with_its_filters() {
		self::seed( 'link-fix', array( 'triage' => 'fix' ) );
		$_SERVER['REQUEST_URI'] = '/wp-admin/upload.php?page=softglaze-pdft&tab=documents';
		$_SERVER['HTTP_HOST']   = 'example.org';
		set_current_screen( 'media_page_softglaze-pdft' );
		$GLOBALS['title'] = 'Foliosift – PDF Accessibility Scanner'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test stands in for wp-admin.
		$_GET             = array(
			'page'     => 'softglaze-pdft',
			'tab'      => 'documents',
			'decision' => 'fix',
			'orderby'  => 'file_size',
			'paged'    => '2',
		);
		$screen           = new Documents_Screen();
		$screen->load();
		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( esc_url( admin_url( 'upload.php?page=softglaze-pdft&tab=export&decision=fix' ) ), $html );
	}
}
