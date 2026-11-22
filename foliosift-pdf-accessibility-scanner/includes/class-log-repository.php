<?php
/**
 * The audit log of staff changes and notes (blueprint section 9.2).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Append-only: rows are added and read, never changed or removed. A correction is a new row.
 * The table goes only with the whole site's data (uninstall with its toggle on, or the site
 * deleted on a network).
 *
 * Values are stored as written by Workflow: a decision as `decision` or `decision/basis`, an
 * answer as `question:answer`, a posted date as `Y-m-d H:i:s` in UTC, an assignee as a user ID;
 * '' means none. User 0 is the plugin itself (a change it found while reading a file).
 */
final class Log_Repository {

	/**
	 * Events of section 9.2.
	 */
	const EVENTS = array( 'note', 'triage', 'basis', 'status', 'assignee', 'answer', 'posted_override', 'scan', 'bulk' );

	/**
	 * Longest note, in characters.
	 */
	const NOTE_MAX = 2000;

	/**
	 * Width of the from_value and to_value columns.
	 */
	const VALUE_MAX = 40;

	/**
	 * Length of a batch ID.
	 */
	const BATCH_LENGTH = 12;

	/**
	 * Full name of the log table on the current site.
	 *
	 * @return string
	 */
	public function table_name() {
		return Installer::table_name( 'log' );
	}

	/**
	 * A new batch ID shared by the rows of one bulk action.
	 *
	 * @return string 12 letters and digits.
	 */
	public static function new_batch_id() {
		return wp_generate_password( self::BATCH_LENGTH, false, false );
	}

	/**
	 * Adds one row.
	 *
	 * @param int         $document_id Document ID.
	 * @param string      $event       One of EVENTS.
	 * @param string|null $from        Value before.
	 * @param string|null $to          Value after.
	 * @param int         $user_id     Who made the change; 0 for the plugin.
	 * @param string|null $batch_id    Batch ID of a bulk action.
	 * @param string|null $note        Note text (plain; sanitized here).
	 * @return int|false The new row ID.
	 */
	public function add( $document_id, $event, $from, $to, $user_id, $batch_id = null, $note = null ) {
		global $wpdb;

		$document_id = absint( $document_id );
		if ( 0 === $document_id || ! in_array( $event, self::EVENTS, true ) ) {
			return false;
		}
		$batch_id = is_string( $batch_id ) && 1 === preg_match( '/^[A-Za-z0-9]{12}$/', $batch_id ) ? $batch_id : null;
		if ( null !== $note ) {
			$note = mb_substr( sanitize_textarea_field( (string) $note ), 0, self::NOTE_MAX );
			$note = '' === trim( $note ) ? null : $note;
		}

		$data = array(
			'document_id' => $document_id,
			'user_id'     => absint( $user_id ),
			'created_gmt' => current_time( 'mysql', true ),
			'event'       => $event,
			'from_value'  => self::value( $from ),
			'to_value'    => self::value( $to ),
			'batch_id'    => $batch_id,
			'note'        => $note,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table; wpdb::insert() prepares every value with its format.
		$inserted = $wpdb->insert( $this->table_name(), $data, array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ) );
		return $inserted ? (int) $wpdb->insert_id : false;
	}

	/**
	 * A document's rows, newest first.
	 *
	 * @param int $document_id Document ID.
	 * @param int $limit       Most rows.
	 * @return array<int, array<string, string|null>>
	 */
	public function for_document( $document_id, $limit = 200 ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows are added with every staff change.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE document_id = %d ORDER BY id DESC LIMIT %d', $this->table_name(), absint( $document_id ), max( 1, absint( $limit ) ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many rows a document has.
	 *
	 * @param int $document_id Document ID.
	 * @return int
	 */
	public function count_for_document( $document_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows are added with every staff change.
		return absint( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE document_id = %d', $this->table_name(), absint( $document_id ) ) ) );
	}

	/**
	 * A value as stored: NULL stays NULL, anything else becomes text of at most 40 characters.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function value( $value ) {
		if ( null === $value ) {
			return null;
		}
		return mb_substr( sanitize_text_field( (string) $value ), 0, self::VALUE_MAX );
	}
}
