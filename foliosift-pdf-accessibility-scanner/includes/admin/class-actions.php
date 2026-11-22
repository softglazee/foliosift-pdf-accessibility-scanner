<?php
/**
 * Handlers of the Foliosift forms that post to admin-post.php.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Log_Repository;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Requirements;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Suggestions;
use SoftGlaze\PdfTriage\Triage;
use SoftGlaze\PdfTriage\Workflow;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Start, Pause and Resume forms on the Overview tab, the bulk form of the Documents list and
 * its confirmation forms, and the decision, answers and note forms of the detail view. They work
 * without JavaScript; admin.js sends the scan actions through the REST route instead when it runs.
 *
 * Every handler accepts POST only, checks the nonce of its own form and then the plugin
 * capability, reads each field by name and sanitizes it at the read, and returns to our own
 * screen with wp_safe_redirect(); the way back is built from allow-listed values, never from a
 * referer. None of them reads the plugin's suggestion: staff choose every value they record.
 */
final class Actions {

	/**
	 * The admin-post.php action of the scan form.
	 */
	const SCAN_ACTION = 'softglaze_pdft_scan';

	/**
	 * Nonce action of the scan form.
	 */
	const SCAN_NONCE = 'softglaze_pdft_scan';

	/**
	 * Name of the form button that carries the choice.
	 */
	const SCAN_FIELD = 'softglaze_pdft_scan_action';

	/**
	 * Choices the scan form may send.
	 */
	const SCAN_CHOICES = array( 'start', 'pause', 'resume' );

	/**
	 * The admin-post.php action of the Documents list's bulk form.
	 */
	const BULK_ACTION = 'softglaze_pdft_bulk';

	/**
	 * Nonce action of the bulk form.
	 */
	const BULK_NONCE = 'softglaze_pdft_bulk';

	/**
	 * Bulk actions that exist. None of them applies the plugin's suggestions (blueprint D14).
	 */
	const BULK_CHOICES = array( 'set_decision', 'set_status', 'set_answers', 'assign', 'reanalyse' );

	/**
	 * Bulk actions that record a staff choice, each through its confirmation form.
	 */
	const BULK_KINDS = array( 'set_decision', 'set_status', 'set_answers', 'assign' );

	/**
	 * The admin-post.php action of the confirmation forms.
	 */
	const BULK_CONFIRM_ACTION = 'softglaze_pdft_bulk_confirm';

	/**
	 * The admin-post.php actions of the detail view's forms.
	 */
	const DECISION_ACTION = 'softglaze_pdft_decision';

	/**
	 * The answers form of the detail view.
	 */
	const ANSWERS_ACTION = 'softglaze_pdft_answers';

	/**
	 * The note form of the detail view.
	 */
	const NOTE_ACTION = 'softglaze_pdft_note';

	/**
	 * Most documents one bulk request acts on (more than the largest page of the list).
	 */
	const BULK_LIMIT = 1000;

	/**
	 * Earliest posted date staff can enter.
	 */
	const POSTED_MIN = '1990-01-01';

	/**
	 * Hooks the handlers for logged-in users only (no admin_post_nopriv_ hook).
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_post_' . self::SCAN_ACTION, array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_' . self::BULK_ACTION, array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_' . self::BULK_CONFIRM_ACTION, array( __CLASS__, 'handle_bulk_confirm' ) );
		add_action( 'admin_post_' . self::DECISION_ACTION, array( __CLASS__, 'handle_decision' ) );
		add_action( 'admin_post_' . self::ANSWERS_ACTION, array( __CLASS__, 'handle_answers' ) );
		add_action( 'admin_post_' . self::NOTE_ACTION, array( __CLASS__, 'handle_note' ) );
	}

	/**
	 * Nonce action of one detail-view form of one document, so a nonce can serve no other form.
	 *
	 * @param string $form decision, answers or note.
	 * @param int    $id   Document ID.
	 * @return string
	 */
	public static function document_nonce( $form, $id ) {
		return 'softglaze_pdft_' . sanitize_key( $form ) . '_' . absint( $id );
	}

	/**
	 * Nonce action of one bulk confirmation form.
	 *
	 * @param string $kind One of BULK_KINDS.
	 * @return string
	 */
	public static function bulk_confirm_nonce( $kind ) {
		return 'softglaze_pdft_bulk_confirm_' . sanitize_key( $kind );
	}

	/**
	 * Handles the scan form, then returns to the Overview tab.
	 *
	 * @return void
	 */
	public static function handle_scan() {
		wp_safe_redirect( self::process_scan_request() );
		exit;
	}

	/**
	 * Checks the request and applies the choice: POST only, a valid nonce, the plugin
	 * capability and a choice from the allow-list. Any failure stops in wp_die() and changes nothing.
	 *
	 * @return string URL of the Overview tab with the result key.
	 */
	public static function process_scan_request() {
		self::require_post();
		check_admin_referer( self::SCAN_NONCE );
		self::require_capability( __( 'Sorry, you are not allowed to change the scan.', 'foliosift-pdf-accessibility-scanner' ) );

		$choice = isset( $_POST[ self::SCAN_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::SCAN_FIELD ] ) ) : '';
		if ( ! in_array( $choice, self::SCAN_CHOICES, true ) ) {
			wp_die( esc_html__( 'Unknown scan action.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 400 ) );
		}

		$runner = new Queue_Runner();
		if ( 'start' === $choice ) {
			$outcome = $runner->start( get_current_user_id() );
		} elseif ( 'pause' === $choice ) {
			$outcome = $runner->pause();
		} else {
			$outcome = $runner->resume();
		}

		return add_query_arg( 'softglaze_pdft_notice', $outcome['result'], admin_url( 'upload.php?page=' . Menu::SLUG ) );
	}

	/**
	 * Handles the Documents list's bulk form, then returns to the same view of the list or goes to
	 * the confirmation form of the chosen action.
	 *
	 * @return void
	 */
	public static function handle_bulk() {
		wp_safe_redirect( self::process_bulk_request() );
		exit;
	}

	/**
	 * Checks the bulk request: POST only, a valid nonce, the plugin capability, a bulk action from
	 * the allow-list, and the selected IDs as positive integers. Re-analyse runs at once; the four
	 * actions that record a staff choice lead to their confirmation form and change nothing here.
	 *
	 * @return string URL of the Documents tab, or of the confirmation view.
	 */
	public static function process_bulk_request() {
		self::require_post();
		$input  = self::bulk_input( self::BULK_NONCE );
		$choice = 'bottom' === $input['apply'] ? $input['action2'] : $input['action'];
		$back   = Menu::documents_url( $input['view'] );

		if ( '' === $choice || '-1' === $choice ) {
			return add_query_arg( 'softglaze_pdft_notice', 'bulk_choose', $back );
		}
		if ( ! in_array( $choice, self::BULK_CHOICES, true ) ) {
			wp_die( esc_html__( 'Unknown bulk action.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 400 ) );
		}
		if ( empty( $input['ids'] ) ) {
			return add_query_arg( 'softglaze_pdft_notice', 'bulk_no_items', $back );
		}
		if ( 'reanalyse' !== $choice ) {
			return Menu::bulk_url( $choice, $input['ids'], $input['view'] );
		}

		return add_query_arg( self::reanalyse( $input['ids'] ), $back );
	}

	/**
	 * Handles a bulk confirmation form, then returns to the Documents list.
	 *
	 * @return void
	 */
	public static function handle_bulk_confirm() {
		wp_safe_redirect( self::process_bulk_confirm_request() );
		exit;
	}

	/**
	 * Records one staff choice on the selected files: POST only, a kind from the allow-list, the
	 * nonce of that kind's form, the plugin capability, the IDs as positive integers and the value
	 * from its allow-list. "Set decision" also needs the explicit confirmation field (blueprint
	 * section 8.6). One log row per changed file, all with one batch ID.
	 *
	 * @return string URL of the Documents list, or of the confirmation form when something is missing.
	 */
	public static function process_bulk_confirm_request() {
		self::require_post();
		// The kind names the nonce action, so it is read first; nothing changes before check_admin_referer() in bulk_input().
		$kind = isset( $_POST['softglaze_pdft_bulk_kind'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read to build the nonce action; verified next.
		if ( ! in_array( $kind, self::BULK_KINDS, true ) ) {
			wp_die( esc_html__( 'Unknown bulk action.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 400 ) );
		}
		$input = self::bulk_input( self::bulk_confirm_nonce( $kind ) );
		$ids   = $input['ids'];
		$form  = Menu::bulk_url( $kind, $ids, $input['view'] );
		if ( empty( $ids ) ) {
			return add_query_arg( 'softglaze_pdft_notice', 'bulk_no_items', Menu::documents_url( $input['view'] ) );
		}

		switch ( $kind ) {
			case 'set_decision':
				$outcome = self::bulk_decision( $ids, $input );
				break;
			case 'set_status':
				$outcome = self::bulk_status( $ids, $input );
				break;
			case 'set_answers':
				$outcome = self::bulk_answers( $ids, $input );
				break;
			default:
				$outcome = self::bulk_assign( $ids, $input );
		}

		if ( isset( $outcome['error'] ) ) {
			return add_query_arg( 'softglaze_pdft_notice', $outcome['error'], $form );
		}
		return add_query_arg(
			array(
				'softglaze_pdft_notice'  => $outcome['notice'],
				'softglaze_pdft_count'   => $outcome['changed'],
				'softglaze_pdft_skipped' => $outcome['unchanged'],
			),
			Menu::documents_url( $input['view'] )
		);
	}

	/**
	 * Handles the decision form of the detail view.
	 *
	 * @return void
	 */
	public static function handle_decision() {
		wp_safe_redirect( self::process_decision_request() );
		exit;
	}

	/**
	 * Saves the decision, basis, status and assignee of one document, as chosen by staff. Every
	 * value is checked before anything is written, so a refused form changes nothing.
	 *
	 * @return string URL of the detail view.
	 */
	public static function process_decision_request() {
		self::require_post();
		$id = isset( $_POST['softglaze_pdft_id'] ) ? absint( wp_unslash( $_POST['softglaze_pdft_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read to build the nonce action of this document's form; verified next.
		check_admin_referer( self::document_nonce( 'decision', $id ) );
		self::require_capability( __( 'Sorry, you are not allowed to change this file.', 'foliosift-pdf-accessibility-scanner' ) );
		$row = self::require_document( $id );

		$decision = isset( $_POST['softglaze_pdft_decision'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_decision'] ) ) : (string) $row['triage'];
		$basis    = isset( $_POST['softglaze_pdft_basis'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_basis'] ) ) : (string) $row['triage_basis'];
		$status   = isset( $_POST['softglaze_pdft_status'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_status'] ) ) : (string) $row['workflow_status'];
		$assignee = isset( $_POST['softglaze_pdft_assignee'] ) ? absint( wp_unslash( $_POST['softglaze_pdft_assignee'] ) ) : absint( $row['assignee'] );
		$note     = isset( $_POST['softglaze_pdft_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['softglaze_pdft_note'] ) ) : '';

		if ( ! in_array( $decision, Triage::DECISIONS, true ) || ! in_array( $status, Triage::STATUSES, true ) ) {
			return self::document_back( $id, 'decision_invalid', 'decision' );
		}
		// The form posts the current assignee back as it is; it is kept even when that person can no longer be assigned, so saving other fields never unassigns a file.
		$reassign = absint( $row['assignee'] ) !== $assignee;
		if ( $reassign && $assignee > 0 && ! Triage::is_assignable( $assignee ) ) {
			return self::document_back( $id, 'assignee_invalid', 'decision' );
		}

		$user     = get_current_user_id();
		$workflow = new Workflow();
		$result   = $workflow->set_decision( $id, $decision, $basis, $note, $user );
		if ( 'error' === $result['result'] ) {
			$codes = array(
				'invalid'       => 'decision_invalid',
				'note_too_long' => 'decision_note_too_long',
			);
			return self::document_back( $id, isset( $codes[ $result['error'] ] ) ? $codes[ $result['error'] ] : $result['error'], 'decision' );
		}
		$changed = 'changed' === $result['result'];
		$changed = 'changed' === $workflow->set_status( $id, $status, $user )['result'] || $changed;
		if ( $reassign ) {
			$changed = 'changed' === $workflow->set_assignee( $id, $assignee, $user )['result'] || $changed;
		}
		// A note given without a new decision is a note of its own; with one, it is stored with the decision.
		if ( '' !== trim( $note ) && 'unchanged' === $result['result'] ) {
			$changed = 'changed' === $workflow->add_note( $id, $note, $user )['result'] || $changed;
		}

		return self::document_back( $id, $changed ? 'decision_saved' : 'decision_unchanged', 'decision' );
	}

	/**
	 * Handles the answers form of the detail view.
	 *
	 * @return void
	 */
	public static function handle_answers() {
		wp_safe_redirect( self::process_answers_request() );
		exit;
	}

	/**
	 * Saves the staff answers (Q1-US, Q2, Q3, Q5) and the posted date (Q4) of one document, then
	 * works its suggestion out again. A question that is not in the form keeps its answer.
	 *
	 * @return string URL of the detail view.
	 */
	public static function process_answers_request() {
		self::require_post();
		$id = isset( $_POST['softglaze_pdft_id'] ) ? absint( wp_unslash( $_POST['softglaze_pdft_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read to build the nonce action of this document's form; verified next.
		check_admin_referer( self::document_nonce( 'answers', $id ) );
		self::require_capability( __( 'Sorry, you are not allowed to change this file.', 'foliosift-pdf-accessibility-scanner' ) );
		self::require_document( $id );

		$raw        = array(
			'q1_us' => isset( $_POST['softglaze_pdft_q1_us'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q1_us'] ) ) : 'keep',
			'q2'    => isset( $_POST['softglaze_pdft_q2'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q2'] ) ) : 'keep',
			'q3'    => isset( $_POST['softglaze_pdft_q3'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q3'] ) ) : 'keep',
			'q5'    => isset( $_POST['softglaze_pdft_q5'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q5'] ) ) : 'keep',
		);
		$posted     = isset( $_POST['softglaze_pdft_posted'] ) ? sanitize_text_field( wp_unslash( $_POST['softglaze_pdft_posted'] ) ) : null;
		$has_posted = null !== $posted;

		$answers = self::answers_from( $raw, 'none' );
		if ( null === $answers ) {
			return self::document_back( $id, 'answers_invalid', 'questions' );
		}
		$posted_gmt = null;
		if ( $has_posted && '' !== $posted ) {
			$posted_gmt = self::posted_gmt( $posted );
			if ( null === $posted_gmt ) {
				return self::document_back( $id, 'posted_invalid', 'questions' );
			}
		}

		$user     = get_current_user_id();
		$workflow = new Workflow();
		$changed  = ! empty( $answers ) && 'changed' === $workflow->set_answers( $id, $answers, $user )['result'];
		if ( $has_posted ) {
			$changed = 'changed' === $workflow->set_posted_override( $id, $posted_gmt, $user )['result'] || $changed;
		}

		return self::document_back( $id, $changed ? 'answers_saved' : 'answers_unchanged', 'questions' );
	}

	/**
	 * Handles the note form of the detail view.
	 *
	 * @return void
	 */
	public static function handle_note() {
		wp_safe_redirect( self::process_note_request() );
		exit;
	}

	/**
	 * Adds a note to one document. Notes are appended; no handler edits or deletes one.
	 *
	 * @return string URL of the detail view.
	 */
	public static function process_note_request() {
		self::require_post();
		$id = isset( $_POST['softglaze_pdft_id'] ) ? absint( wp_unslash( $_POST['softglaze_pdft_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read to build the nonce action of this document's form; verified next.
		check_admin_referer( self::document_nonce( 'note', $id ) );
		self::require_capability( __( 'Sorry, you are not allowed to change this file.', 'foliosift-pdf-accessibility-scanner' ) );
		self::require_document( $id );

		$note   = isset( $_POST['softglaze_pdft_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['softglaze_pdft_note'] ) ) : '';
		$result = ( new Workflow() )->add_note( $id, $note, get_current_user_id() );

		return self::document_back( $id, 'error' === $result['result'] ? $result['error'] : 'note_added', 'history' );
	}

	/**
	 * Answers read from a form: keep (left out), yes, no, unsure, or the clearing value (null).
	 *
	 * @param array<string, string> $raw   Question => submitted value.
	 * @param string                $clear The value that clears an answer.
	 * @return array<string, string|null>|null Null when a value is not allowed.
	 */
	private static function answers_from( array $raw, $clear ) {
		$answers = array();
		foreach ( $raw as $question => $value ) {
			if ( 'keep' === $value ) {
				continue;
			}
			if ( $clear === $value ) {
				$answers[ $question ] = null;
			} elseif ( in_array( $value, Rule_Profiles::ANSWERS, true ) ) {
				$answers[ $question ] = $value;
			} else {
				return null;
			}
		}
		return $answers;
	}

	/**
	 * A posted date entered as Y-m-d, from 1990-01-01 to today in the site's time zone, as 00:00
	 * of that day in UTC (the same rule as the cut-off).
	 *
	 * @param string $date Date entered.
	 * @return string|null Y-m-d H:i:s in UTC, or null when the date is not allowed.
	 */
	private static function posted_gmt( $date ) {
		$date  = trim( $date );
		$today = wp_date( 'Y-m-d' );
		if ( ! Rule_Profiles::is_date( $date ) || $date < self::POSTED_MIN || $date > $today ) {
			return null;
		}
		return Rule_Profiles::cutoff_gmt( $date, wp_timezone() );
	}

	/**
	 * Bulk "Set decision": staff chose the decision and, for probably_exempt, the basis.
	 *
	 * @param int[]                $ids   Document IDs.
	 * @param array<string, mixed> $input Fields from bulk_input().
	 * @return array<string, mixed>
	 */
	private static function bulk_decision( array $ids, array $input ) {
		$decision = $input['decision'];
		$basis    = $input['basis'];
		if ( '' === $decision ) {
			return array( 'error' => 'value_required' );
		}
		if ( ! in_array( $decision, Triage::DECISIONS, true ) ) {
			return array( 'error' => 'value_invalid' );
		}
		if ( 'probably_exempt' === $decision && ! in_array( $basis, Triage::BASES, true ) ) {
			return array( 'error' => 'basis_required' );
		}
		$note = Workflow::clean_note( $input['note'] );
		if ( false === $note ) {
			return array( 'error' => 'note_too_long' );
		}
		if ( 'probably_exempt' === $decision && 'other_exception' === $basis && '' === $note ) {
			return array( 'error' => 'note_required' );
		}
		if ( 'yes' !== $input['confirm'] ) {
			return array( 'error' => 'confirm_required' );
		}

		$workflow = new Workflow();
		$batch    = Log_Repository::new_batch_id();
		$user     = get_current_user_id();
		return self::bulk_apply(
			$ids,
			'bulk_decision_done',
			static function ( $id ) use ( $workflow, $decision, $basis, $note, $user, $batch ) {
				return $workflow->set_decision( $id, $decision, $basis, $note, $user, $batch );
			}
		);
	}

	/**
	 * Bulk "Set status".
	 *
	 * @param int[]                $ids   Document IDs.
	 * @param array<string, mixed> $input Fields from bulk_input().
	 * @return array<string, mixed>
	 */
	private static function bulk_status( array $ids, array $input ) {
		$status = $input['status'];
		if ( '' === $status ) {
			return array( 'error' => 'value_required' );
		}
		if ( ! in_array( $status, Triage::STATUSES, true ) ) {
			return array( 'error' => 'value_invalid' );
		}

		$workflow = new Workflow();
		$batch    = Log_Repository::new_batch_id();
		$user     = get_current_user_id();
		return self::bulk_apply(
			$ids,
			'bulk_status_done',
			static function ( $id ) use ( $workflow, $status, $user, $batch ) {
				return $workflow->set_status( $id, $status, $user, $batch );
			}
		);
	}

	/**
	 * Bulk "Assign": a user with the plugin capability, or nobody (0).
	 *
	 * @param int[]                $ids   Document IDs.
	 * @param array<string, mixed> $input Fields from bulk_input().
	 * @return array<string, mixed>
	 */
	private static function bulk_assign( array $ids, array $input ) {
		$assignee = $input['assignee'];
		if ( null === $assignee ) {
			return array( 'error' => 'value_required' );
		}
		if ( $assignee > 0 && ! Triage::is_assignable( $assignee ) ) {
			return array( 'error' => 'assignee_invalid' );
		}

		$workflow = new Workflow();
		$batch    = Log_Repository::new_batch_id();
		$user     = get_current_user_id();
		return self::bulk_apply(
			$ids,
			'bulk_assign_done',
			static function ( $id ) use ( $workflow, $assignee, $user, $batch ) {
				return $workflow->set_assignee( $id, $assignee, $user, $batch );
			}
		);
	}

	/**
	 * Bulk "Set answers" (Q1-US, Q2, Q3): each left as it is, set, or cleared; then the
	 * suggestions of the selection are worked out again in one pass.
	 *
	 * @param int[]                $ids   Document IDs.
	 * @param array<string, mixed> $input Fields from bulk_input().
	 * @return array<string, mixed>
	 */
	private static function bulk_answers( array $ids, array $input ) {
		$answers = self::answers_from(
			array(
				'q1_us' => $input['q1_us'],
				'q2'    => $input['q2'],
				'q3'    => $input['q3'],
			),
			'none'
		);
		if ( null === $answers ) {
			return array( 'error' => 'value_invalid' );
		}
		if ( empty( $answers ) ) {
			return array( 'error' => 'value_required' );
		}

		$workflow = new Workflow();
		$batch    = Log_Repository::new_batch_id();
		$user     = get_current_user_id();
		$outcome  = self::bulk_apply(
			$ids,
			'bulk_answers_done',
			static function ( $id ) use ( $workflow, $answers, $user, $batch ) {
				return $workflow->set_answers( $id, $answers, $user, $batch, false );
			}
		);
		( new Suggestions() )->recompute( $ids );
		return $outcome;
	}

	/**
	 * Applies one change to each file and counts what changed.
	 *
	 * @param int[]    $ids    Document IDs.
	 * @param string   $notice Result key.
	 * @param callable $change Receives one ID; returns a Workflow outcome.
	 * @return array{notice: string, changed: int, unchanged: int}
	 */
	private static function bulk_apply( array $ids, $notice, callable $change ) {
		$changed   = 0;
		$unchanged = 0;
		foreach ( $ids as $id ) {
			$result = $change( $id );
			if ( 'changed' === $result['result'] ) {
				++$changed;
			} else {
				++$unchanged;
			}
		}
		Scan_Status::clear_totals();
		return array(
			'notice'    => $notice,
			'changed'   => $changed,
			'unchanged' => $unchanged,
		);
	}

	/**
	 * Queues the selected files that are read on this server and makes sure something reads
	 * them: a new analysis-only run when no scan is in progress, otherwise the scan in progress.
	 * One `bulk` log row per queued file, all with one batch ID.
	 *
	 * @param int[] $ids Selected document IDs.
	 * @return array<string, string|int> Result keys for the way back.
	 */
	private static function reanalyse( array $ids ) {
		$repository = new Repository();
		$before     = $repository->statuses( $ids );
		$repository->requeue( $ids );
		$counts = $repository->count_selected( $ids );
		Scan_Status::clear_totals();

		$log   = new Log_Repository();
		$batch = Log_Repository::new_batch_id();
		$user  = get_current_user_id();
		foreach ( $before as $id => $row ) {
			if ( in_array( $row['source'], Repository::READ_SOURCES, true ) && ! in_array( $row['scan_status'], array( 'scanning', 'missing' ), true ) ) {
				$log->add( $id, 'bulk', $row['scan_status'], 'reanalyse', $user, $batch );
			}
		}

		$queued  = $counts['queued'];
		$skipped = max( 0, $counts['found'] - $queued );
		if ( 0 === $queued ) {
			$notice = 'reanalyse_none';
		} elseif ( ! Requirements::analysis_available() ) {
			$notice = 'reanalyse_off';
		} else {
			$runner  = new Queue_Runner();
			$outcome = $runner->start( get_current_user_id(), 'analyse_only' );
			if ( 'started' === $outcome['result'] ) {
				$notice = 'reanalyse_started';
			} else {
				$notice = empty( $outcome['state']['paused'] ) ? 'reanalyse_running' : 'reanalyse_paused';
			}
		}

		return array(
			'softglaze_pdft_notice'  => $notice,
			'softglaze_pdft_count'   => $queued,
			'softglaze_pdft_skipped' => $skipped,
		);
	}

	/**
	 * Checks the nonce and the capability of a bulk form, then reads its fields by name: the IDs
	 * (positive integers, each once, at most BULK_LIMIT), the list view it came from (allow-listed,
	 * for the way back) and the values the forms may send, each sanitized at the read.
	 *
	 * @param string $nonce_action Nonce action of the form.
	 * @return array<string, mixed>
	 */
	private static function bulk_input( $nonce_action ) {
		check_admin_referer( $nonce_action );
		self::require_capability( __( 'Sorry, you are not allowed to change these files.', 'foliosift-pdf-accessibility-scanner' ) );

		$ids  = isset( $_POST['softglaze_pdft_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['softglaze_pdft_ids'] ) ) : array();
		$view = array(
			'signal'      => isset( $_POST['signal'] ) ? sanitize_key( wp_unslash( $_POST['signal'] ) ) : '',
			'source'      => isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '',
			'scan_status' => isset( $_POST['scan_status'] ) ? sanitize_key( wp_unslash( $_POST['scan_status'] ) ) : '',
			'used'        => isset( $_POST['used'] ) ? sanitize_key( wp_unslash( $_POST['used'] ) ) : '',
			'suggestion'  => isset( $_POST['suggestion'] ) ? sanitize_key( wp_unslash( $_POST['suggestion'] ) ) : '',
			'decision'    => isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '',
			'workflow'    => isset( $_POST['workflow'] ) ? sanitize_key( wp_unslash( $_POST['workflow'] ) ) : '',
			'assignee'    => isset( $_POST['assignee'] ) ? sanitize_key( wp_unslash( $_POST['assignee'] ) ) : '',
			'differs'     => isset( $_POST['differs'] ) ? sanitize_key( wp_unslash( $_POST['differs'] ) ) : '',
			'cutoff'      => isset( $_POST['cutoff'] ) ? sanitize_key( wp_unslash( $_POST['cutoff'] ) ) : '',
			'posted_from' => isset( $_POST['posted_from'] ) ? sanitize_text_field( wp_unslash( $_POST['posted_from'] ) ) : '',
			'posted_to'   => isset( $_POST['posted_to'] ) ? sanitize_text_field( wp_unslash( $_POST['posted_to'] ) ) : '',
			's'           => isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '',
			'orderby'     => isset( $_POST['orderby'] ) ? sanitize_key( wp_unslash( $_POST['orderby'] ) ) : '',
			'order'       => isset( $_POST['order'] ) ? sanitize_key( wp_unslash( $_POST['order'] ) ) : '',
			'paged'       => isset( $_POST['paged'] ) ? absint( wp_unslash( $_POST['paged'] ) ) : 1,
		);

		return array(
			'ids'      => array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::BULK_LIMIT ),
			'view'     => Document_Query::sanitize( $view ),
			'apply'    => isset( $_POST['softglaze_pdft_bulk_apply'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_apply'] ) ) : 'top',
			'action'   => isset( $_POST['softglaze_pdft_bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_action'] ) ) : '',
			'action2'  => isset( $_POST['softglaze_pdft_bulk_action2'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_action2'] ) ) : '',
			'decision' => isset( $_POST['softglaze_pdft_decision'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_decision'] ) ) : '',
			'basis'    => isset( $_POST['softglaze_pdft_basis'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_basis'] ) ) : '',
			'note'     => isset( $_POST['softglaze_pdft_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['softglaze_pdft_note'] ) ) : '',
			'confirm'  => isset( $_POST['softglaze_pdft_confirm'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_confirm'] ) ) : '',
			'status'   => isset( $_POST['softglaze_pdft_status'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_status'] ) ) : '',
			'assignee' => isset( $_POST['softglaze_pdft_assignee'] ) ? absint( wp_unslash( $_POST['softglaze_pdft_assignee'] ) ) : null,
			'q1_us'    => isset( $_POST['softglaze_pdft_q1_us'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q1_us'] ) ) : 'keep',
			'q2'       => isset( $_POST['softglaze_pdft_q2'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q2'] ) ) : 'keep',
			'q3'       => isset( $_POST['softglaze_pdft_q3'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_q3'] ) ) : 'keep',
		);
	}

	/**
	 * The way back to a document's detail view with a result key.
	 *
	 * @param int    $id      Document ID.
	 * @param string $notice  Result key.
	 * @param string $section decision, questions or history: where the page opens.
	 * @return string
	 */
	private static function document_back( $id, $notice, $section ) {
		return add_query_arg( 'softglaze_pdft_notice', sanitize_key( $notice ), Menu::document_url( $id ) ) . '#softglaze-pdft-' . sanitize_key( $section );
	}

	/**
	 * Stops anything but a POST request before any other check (test plan S3).
	 *
	 * @return void
	 */
	private static function require_post() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs the form on the Foliosift screen.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 405 ) );
		}
	}

	/**
	 * Stops a user without the plugin capability. A nonce is not authorization.
	 *
	 * @param string $message What the user was trying to do.
	 * @return void
	 */
	private static function require_capability( $message ) {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html( $message ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 403 ) );
		}
	}

	/**
	 * The row of a document, or a stop when there is none.
	 *
	 * @param int $id Document ID.
	 * @return array<string, string|null>
	 */
	private static function require_document( $id ) {
		$row = ( new Repository() )->get( $id );
		if ( null === $row ) {
			wp_die( esc_html__( 'This document is not in the list.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not found', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 404 ) );
		}
		return $row;
	}
}
