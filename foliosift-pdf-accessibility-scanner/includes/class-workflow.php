<?php
/**
 * Staff changes to a document: decision, basis, status, assignee, answers, posted date, notes
 * (blueprint sections 8.6 and 9).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only writer of the staff fields. Every method validates its value against the Triage
 * allow-lists, writes the changed columns with updated_by and updated_gmt, and adds one log row
 * per change with the user and the UTC time (and the batch ID of a bulk action).
 *
 * The decision is whatever staff chose. Nothing here reads the plugin's suggestion, so no path
 * through this class can turn a suggestion into a decision (blueprint D14).
 *
 * Each method returns array( 'result' => 'changed'|'unchanged'|'error', 'error' => code ).
 */
final class Workflow {

	/**
	 * Document rows.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * The audit log.
	 *
	 * @var Log_Repository
	 */
	private $log;

	/**
	 * Suggestions, recomputed after an answer or the posted date changes.
	 *
	 * @var Suggestions
	 */
	private $suggestions;

	/**
	 * Sets the collaborators.
	 *
	 * @param Repository|null     $repository  Document rows.
	 * @param Log_Repository|null $log         Audit log.
	 * @param Suggestions|null    $suggestions Suggestions.
	 */
	public function __construct( $repository = null, $log = null, $suggestions = null ) {
		$this->repository  = $repository instanceof Repository ? $repository : new Repository();
		$this->log         = $log instanceof Log_Repository ? $log : new Log_Repository();
		$this->suggestions = $suggestions instanceof Suggestions ? $suggestions : new Suggestions();
	}

	/**
	 * Records the organisation's decision and, for probably_exempt, its basis.
	 *
	 * @param int         $id       Document ID.
	 * @param string      $decision One of Triage::DECISIONS.
	 * @param string|null $basis    One of Triage::BASES; required with probably_exempt, ignored otherwise.
	 * @param string      $note     Note; required when the basis becomes other_exception.
	 * @param int         $user_id  Who decided.
	 * @param string|null $batch_id Batch ID of a bulk action.
	 * @return array{result: string, error: string}
	 */
	public function set_decision( $id, $decision, $basis, $note, $user_id, $batch_id = null ) {
		$row = $this->repository->get( absint( $id ) );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		if ( ! is_string( $decision ) || ! in_array( $decision, Triage::DECISIONS, true ) ) {
			return self::error( 'invalid' );
		}
		$basis = 'probably_exempt' === $decision && is_string( $basis ) && '' !== $basis ? $basis : null;
		if ( 'probably_exempt' === $decision && null === $basis ) {
			return self::error( 'basis_required' );
		}
		if ( null !== $basis && ! in_array( $basis, Triage::BASES, true ) ) {
			return self::error( 'invalid' );
		}
		$note = self::clean_note( $note );
		if ( false === $note ) {
			return self::error( 'note_too_long' );
		}

		$old_decision = (string) $row['triage'];
		$old_basis    = null === $row['triage_basis'] ? null : (string) $row['triage_basis'];
		if ( $old_decision === $decision && $old_basis === $basis ) {
			return self::result( 'unchanged' );
		}
		if ( 'other_exception' === $basis && 'other_exception' !== $old_basis && '' === $note ) {
			return self::error( 'note_required' );
		}

		$this->save(
			(int) $row['id'],
			$user_id,
			array(
				'triage'       => $decision,
				'triage_basis' => $basis,
			)
		);
		$with_note = '' === $note ? null : $note;
		if ( $old_decision !== $decision ) {
			$this->log->add( (int) $row['id'], 'triage', self::decision_value( $old_decision, $old_basis ), self::decision_value( $decision, $basis ), $user_id, $batch_id, $with_note );

			/**
			 * Fires after staff changed a document's decision.
			 *
			 * @param int    $document_id Document ID.
			 * @param string $from        Previous decision.
			 * @param string $to          New decision.
			 */
			do_action( 'softglaze_pdft_decision_changed', (int) $row['id'], $old_decision, $decision );
		} else {
			$this->log->add( (int) $row['id'], 'basis', (string) $old_basis, (string) $basis, $user_id, $batch_id, $with_note );
		}

		return self::result( 'changed' );
	}

	/**
	 * Sets the workflow status.
	 *
	 * @param int         $id       Document ID.
	 * @param string      $status   One of Triage::STATUSES.
	 * @param int         $user_id  Who changed it.
	 * @param string|null $batch_id Batch ID of a bulk action.
	 * @return array{result: string, error: string}
	 */
	public function set_status( $id, $status, $user_id, $batch_id = null ) {
		$row = $this->repository->get( absint( $id ) );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		if ( ! is_string( $status ) || ! in_array( $status, Triage::STATUSES, true ) ) {
			return self::error( 'invalid' );
		}
		if ( (string) $row['workflow_status'] === $status ) {
			return self::result( 'unchanged' );
		}

		$this->save( (int) $row['id'], $user_id, array( 'workflow_status' => $status ) );
		$this->log->add( (int) $row['id'], 'status', (string) $row['workflow_status'], $status, $user_id, $batch_id );
		return self::result( 'changed' );
	}

	/**
	 * Assigns the file to a user with the plugin capability, or to nobody (0).
	 *
	 * @param int         $id       Document ID.
	 * @param int         $assignee User ID, or 0.
	 * @param int         $user_id  Who changed it.
	 * @param string|null $batch_id Batch ID of a bulk action.
	 * @return array{result: string, error: string}
	 */
	public function set_assignee( $id, $assignee, $user_id, $batch_id = null ) {
		$row = $this->repository->get( absint( $id ) );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		$assignee = absint( $assignee );
		if ( $assignee > 0 && ! Triage::is_assignable( $assignee ) ) {
			return self::error( 'assignee_invalid' );
		}
		$old = absint( $row['assignee'] );
		if ( $old === $assignee ) {
			return self::result( 'unchanged' );
		}

		$this->save( (int) $row['id'], $user_id, array( 'assignee' => 0 === $assignee ? null : $assignee ) );
		$this->log->add( (int) $row['id'], 'assignee', 0 === $old ? '' : (string) $old, 0 === $assignee ? '' : (string) $assignee, $user_id, $batch_id );
		return self::result( 'changed' );
	}

	/**
	 * Sets answers to the staff questions; null or '' clears an answer. Questions not in $answers
	 * keep theirs. The suggestion is worked out again unless the caller does it for a whole batch.
	 *
	 * @param int                        $id        Document ID.
	 * @param array<string, string|null> $answers   Question (q1_us, q2, q3, q5) => yes, no, unsure, or null.
	 * @param int                        $user_id   Who answered.
	 * @param string|null                $batch_id  Batch ID of a bulk action.
	 * @param bool                       $recompute Whether to recompute the suggestion now.
	 * @return array{result: string, error: string}
	 */
	public function set_answers( $id, array $answers, $user_id, $batch_id = null, $recompute = true ) {
		$row = $this->repository->get( absint( $id ) );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}

		$changes = array();
		foreach ( $answers as $question => $answer ) {
			if ( ! isset( Triage::ANSWER_COLUMNS[ $question ] ) ) {
				return self::error( 'invalid' );
			}
			$answer = '' === $answer ? null : $answer;
			if ( null !== $answer && ! in_array( $answer, Rule_Profiles::ANSWERS, true ) ) {
				return self::error( 'invalid' );
			}
			$column = Triage::ANSWER_COLUMNS[ $question ];
			$old    = null === $row[ $column ] ? null : (string) $row[ $column ];
			if ( $old !== $answer ) {
				$changes[ $question ] = array( $old, $answer );
			}
		}
		if ( empty( $changes ) ) {
			return self::result( 'unchanged' );
		}

		$columns = array();
		foreach ( $changes as $question => $change ) {
			$columns[ Triage::ANSWER_COLUMNS[ $question ] ] = $change[1];
		}
		$this->save( (int) $row['id'], $user_id, $columns );
		foreach ( $changes as $question => $change ) {
			$this->log->add( (int) $row['id'], 'answer', $question . ':' . (string) $change[0], $question . ':' . (string) $change[1], $user_id, $batch_id );
		}
		if ( $recompute ) {
			$this->suggestions->recompute( array( (int) $row['id'] ) );
		}
		return self::result( 'changed' );
	}

	/**
	 * Sets the posted-date override (Q4), or removes it with null or ''.
	 *
	 * @param int         $id      Document ID.
	 * @param string|null $gmt     Y-m-d H:i:s in UTC, or null.
	 * @param int         $user_id Who set it.
	 * @return array{result: string, error: string}
	 */
	public function set_posted_override( $id, $gmt, $user_id ) {
		$row = $this->repository->get( absint( $id ) );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		$gmt = '' === $gmt ? null : $gmt;
		if ( null !== $gmt && ! Rule_Profiles::is_datetime( $gmt ) ) {
			return self::error( 'invalid' );
		}
		$old = null === $row['posted_override_gmt'] ? null : (string) $row['posted_override_gmt'];
		if ( $old === $gmt ) {
			return self::result( 'unchanged' );
		}

		$this->save( (int) $row['id'], $user_id, array( 'posted_override_gmt' => $gmt ) );
		$this->log->add( (int) $row['id'], 'posted_override', (string) $old, (string) $gmt, $user_id );
		$this->suggestions->recompute( array( (int) $row['id'] ) );
		return self::result( 'changed' );
	}

	/**
	 * Adds a note. Notes are never edited or deleted; a correction is a new note.
	 *
	 * @param int    $id      Document ID.
	 * @param string $text    Note text.
	 * @param int    $user_id Who wrote it.
	 * @return array{result: string, error: string}
	 */
	public function add_note( $id, $text, $user_id ) {
		$row = $this->repository->get( absint( $id ) );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		$note = self::clean_note( $text );
		if ( false === $note ) {
			return self::error( 'note_too_long' );
		}
		if ( '' === $note ) {
			return self::error( 'note_empty' );
		}

		$this->save( (int) $row['id'], $user_id, array() );
		$this->log->add( (int) $row['id'], 'note', null, null, $user_id, null, $note );
		return self::result( 'changed' );
	}

	/**
	 * A note as stored: sanitize_textarea_field(), '' when empty, false when too long.
	 *
	 * @param mixed $text Text.
	 * @return string|false
	 */
	public static function clean_note( $text ) {
		$note = sanitize_textarea_field( is_scalar( $text ) ? (string) $text : '' );
		if ( mb_strlen( $note ) > Log_Repository::NOTE_MAX ) {
			return false;
		}
		return '' === trim( $note ) ? '' : $note;
	}

	/**
	 * A decision as the log stores it: the decision, and its basis after a slash.
	 *
	 * @param string      $decision Decision.
	 * @param string|null $basis    Basis.
	 * @return string
	 */
	public static function decision_value( $decision, $basis ) {
		return null === $basis || '' === $basis ? (string) $decision : $decision . '/' . $basis;
	}

	/**
	 * Writes the changed columns with who changed the row and when.
	 *
	 * @param int                  $id      Document ID.
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $columns Changed columns.
	 * @return void
	 */
	private function save( $id, $user_id, array $columns ) {
		$columns['updated_by']  = absint( $user_id );
		$columns['updated_gmt'] = current_time( 'mysql', true );
		$this->repository->save( $id, $columns );
		Scan_Status::clear_totals();
	}

	/**
	 * A successful outcome.
	 *
	 * @param string $result 'changed' or 'unchanged'.
	 * @return array{result: string, error: string}
	 */
	private static function result( $result ) {
		return array(
			'result' => $result,
			'error'  => '',
		);
	}

	/**
	 * A refusal; nothing was written.
	 *
	 * @param string $code Error code.
	 * @return array{result: string, error: string}
	 */
	private static function error( $code ) {
		return array(
			'result' => 'error',
			'error'  => $code,
		);
	}
}
