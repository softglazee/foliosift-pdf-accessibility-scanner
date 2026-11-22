<?php
/**
 * Works out the stored suggestion of documents.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the Classifier on document rows and stores its suggestion, basis, reasons and priority.
 *
 * The write is conditional on the classifier's inputs being unchanged, so a recompute never
 * overwrites a newer staff answer. The staff decision (`triage`) is never written here.
 */
final class Suggestions {

	/**
	 * Documents per runner unit and per query.
	 */
	const UNIT = 200;

	/**
	 * Columns of a document row the classifier reads; the conditional write repeats them.
	 */
	const INPUTS = array(
		'scan_status',
		'uploaded_gmt',
		'first_seen_gmt',
		'posted_override_gmt',
		'content_changed_gmt',
		'pdf_created_gmt',
		'pdf_modified_gmt',
		'usage_active',
		'usage_total',
		'has_forms',
		'text_layer',
		'is_tagged',
		'title',
		'lang',
		'answer_in_use',
		'answer_reference_only',
		'answer_unaltered',
		'answer_paper_original',
	);

	/**
	 * Input columns compared as numbers.
	 */
	const INT_INPUTS = array( 'usage_active', 'usage_total', 'has_forms', 'is_tagged' );

	/**
	 * Documents per runner unit.
	 *
	 * @var int
	 */
	private $unit;

	/**
	 * Sets the unit size.
	 *
	 * @param int $unit Documents per runner unit; tests pass a small one.
	 */
	public function __construct( $unit = self::UNIT ) {
		$this->unit = max( 1, absint( $unit ) );
	}

	/**
	 * The classification of one document as it stands, for the detail screen. Writes nothing.
	 *
	 * The title and slug of a linking post the current user may not read are left out, so no hint
	 * shows them; only the hints use them.
	 *
	 * @param array<string, string|null> $row Document row (all columns).
	 * @return array<string, mixed> Classifier::classify() result.
	 */
	public function evaluate( array $row ) {
		$usage = $this->usage_rows( array( (int) $row['id'] ) );
		$usage = isset( $usage[ (int) $row['id'] ] ) ? $usage[ (int) $row['id'] ] : array();
		foreach ( $usage as $index => $use ) {
			// A widened softglaze_pdft_capability can reach people who may not read every post (drafts, private posts).
			if ( 'post' === $use['object_type'] && ! current_user_can( 'read_post', (int) $use['object_id'] ) ) {
				$usage[ $index ]['title'] = null;
				$usage[ $index ]['slug']  = null;
			}
		}
		return $this->classifier()->classify( $row, $usage, Settings::get( 'rule_profile' ), Settings::get( 'custom_cutoff' ) );
	}

	/**
	 * Works out and stores the suggestion of the given documents.
	 *
	 * @param int[] $ids Document IDs.
	 * @return int Rows whose stored suggestion changed.
	 */
	public function recompute( array $ids ) {
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$changed = 0;
		if ( empty( $ids ) || SOFTGLAZE_PDFT_DB_VERSION !== get_option( Installer::VERSION_OPTION ) ) {
			return 0;
		}

		$classifier = $this->classifier();
		$profile    = Settings::get( 'rule_profile' );
		$cutoff     = Settings::get( 'custom_cutoff' );
		foreach ( array_chunk( $ids, self::UNIT ) as $chunk ) {
			$usage = $this->usage_rows( $chunk );
			foreach ( $this->rows( $chunk ) as $row ) {
				$id     = (int) $row['id'];
				$result = $classifier->classify( $row, isset( $usage[ $id ] ) ? $usage[ $id ] : array(), $profile, $cutoff );
				if ( $this->store( $row, $result ) ) {
					++$changed;
				}
			}
		}

		if ( $changed > 0 ) {
			Scan_Status::clear_totals();
		}
		return $changed;
	}

	/**
	 * One unit of the runner's `suggest` step: the documents after the cursor, in ID order.
	 *
	 * @param int $after_id Cursor: the last document ID handled.
	 * @return array{cursor: int, processed: int, changed: int, done: bool}
	 */
	public function recompute_page( $after_id ) {
		global $wpdb;

		$after_id = absint( $after_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; cursor paging by ID.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', Installer::table_name( 'documents' ), $after_id, $this->unit ) ) );

		return array(
			'cursor'    => empty( $ids ) ? $after_id : (int) end( $ids ),
			'processed' => count( $ids ),
			'changed'   => empty( $ids ) ? 0 : $this->recompute( $ids ),
			'done'      => count( $ids ) < $this->unit,
		);
	}

	/**
	 * How many documents a full recompute goes through.
	 *
	 * @return int
	 */
	public static function count_documents() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the count changes every batch.
		return absint( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Installer::table_name( 'documents' ) ) ) );
	}

	/**
	 * The usage rows of the documents, with the linking post's title and slug for the hints.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, array<int, array<string, string|null>>> Rows keyed by document ID.
	 */
	public function usage_rows( array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table joined to posts; usage changes with every save.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.document_id, u.object_type, u.object_id, u.context, u.post_status, u.in_archive_area, p.post_title AS title, p.post_name AS slug FROM %i AS u LEFT JOIN %i AS p ON p.ID = u.object_id AND u.object_type = %s WHERE u.document_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY u.id ASC',
				array_merge( array( Installer::table_name( 'usage' ), $wpdb->posts, 'post' ), $ids )
			),
			ARRAY_A
		);

		$by_document = array();
		foreach ( (array) $rows as $row ) {
			$by_document[ (int) $row['document_id'] ][] = $row;
		}
		return $by_document;
	}

	/**
	 * The documents' rows.
	 *
	 * @param int[] $ids Document IDs.
	 * @return array<int, array<string, string|null>>
	 */
	private function rows( array $ids ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( Installer::table_name( 'documents' ) ), $ids )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Stores one result when it differs from the stored one.
	 *
	 * @param array<string, string|null> $row    Row as read.
	 * @param array<string, mixed>       $result Classifier result.
	 * @return bool Whether the row changed.
	 */
	private function store( array $row, array $result ) {
		global $wpdb;

		$set  = array(
			'suggestion'         => $result['suggestion'],
			'suggestion_basis'   => $result['basis'],
			'suggestion_reasons' => '' === $result['reasons_code'] ? null : $result['reasons_code'],
			'priority_score'     => null === $result['priority']['score'] ? null : (int) $result['priority']['score'],
		);
		$same = true;
		foreach ( $set as $column => $value ) {
			$stored = $row[ $column ];
			if ( ( null === $value ) !== ( null === $stored ) || ( null !== $value && (string) $value !== (string) $stored ) ) {
				$same = false;
			}
		}
		if ( $same ) {
			return false;
		}

		$where         = array( 'id' => (int) $row['id'] );
		$where_formats = array( '%d' );
		foreach ( self::INPUTS as $column ) {
			$where[ $column ] = $row[ $column ];
			$where_formats[]  = in_array( $column, self::INT_INPUTS, true ) ? '%d' : '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; update() prepares every value; the WHERE repeats the inputs read so a newer change wins.
		$updated = $wpdb->update( Installer::table_name( 'documents' ), $set, $where, array( '%s', '%s', '%s', '%d' ), $where_formats );
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * A classifier in the site's time zone.
	 *
	 * @return Classifier
	 */
	private function classifier() {
		return new Classifier( wp_timezone() );
	}
}
