<?php
/**
 * The staff fields of a document: decision, basis, workflow status, assignee and answers
 * (blueprint section 9.1).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Allow-lists and labels of the values staff record, shared by the forms, the handlers, the list
 * and the history, so a value is checked and named the same way everywhere.
 *
 * The decision is the organisation's own; the suggestion (Classifier) is only advice, and its
 * labels live here too so that the two are never confused on screen.
 */
final class Triage {

	/**
	 * Decisions staff can record. `undecided` is the default.
	 */
	const DECISIONS = array( 'undecided', 'fix', 'probably_exempt', 'archive_candidate' );

	/**
	 * Bases of a probably_exempt decision; other_exception needs a note.
	 */
	const BASES = array( 'preexisting_document', 'archived_content', 'other_exception' );

	/**
	 * Workflow statuses. `retired` never deletes anything: staff remove files in the Media Library.
	 */
	const STATUSES = array( 'not_started', 'in_progress', 'with_vendor', 'remediated', 'checked', 'retired', 'no_action' );

	/**
	 * Staff questions with a stored answer, and their columns (Q4 is the posted date).
	 */
	const ANSWER_COLUMNS = array(
		'q1_us' => 'answer_in_use',
		'q2'    => 'answer_reference_only',
		'q3'    => 'answer_unaltered',
		'q5'    => 'answer_paper_original',
	);

	/**
	 * Suggestions that staff could record as the same decision with the per-file button.
	 */
	const RECORDABLE_SUGGESTIONS = array( 'fix', 'probably_exempt', 'archive_candidate' );

	/**
	 * Most users listed as possible assignees.
	 */
	const ASSIGNEE_LIMIT = 500;

	/**
	 * The label of a decision, with its basis for probably_exempt.
	 *
	 * @param mixed $decision Decision key.
	 * @param mixed $basis    Basis key, or null.
	 * @return string
	 */
	public static function decision_label( $decision, $basis = null ) {
		$labels = array(
			'undecided'         => __( 'Not decided yet', 'foliosift-pdf-accessibility-scanner' ),
			'fix'               => __( 'Fix', 'foliosift-pdf-accessibility-scanner' ),
			'probably_exempt'   => __( 'Probably exempt', 'foliosift-pdf-accessibility-scanner' ),
			'archive_candidate' => __( 'Archive candidate', 'foliosift-pdf-accessibility-scanner' ),
		);
		if ( ! is_string( $decision ) || ! isset( $labels[ $decision ] ) ) {
			return '';
		}
		if ( 'probably_exempt' === $decision && is_string( $basis ) && in_array( $basis, self::BASES, true ) ) {
			return sprintf(
				/* translators: 1: "Probably exempt", 2: the basis, such as "preexisting conventional electronic document". */
				__( '%1$s (%2$s)', 'foliosift-pdf-accessibility-scanner' ),
				$labels[ $decision ],
				self::basis_label( $basis )
			);
		}
		return $labels[ $decision ];
	}

	/**
	 * The label of a basis.
	 *
	 * @param mixed $basis Basis key.
	 * @return string
	 */
	public static function basis_label( $basis ) {
		$labels = array(
			'preexisting_document' => __( 'preexisting conventional electronic document, 28 CFR 35.201(b)', 'foliosift-pdf-accessibility-scanner' ),
			'archived_content'     => __( 'archived web content, 28 CFR 35.201(a)', 'foliosift-pdf-accessibility-scanner' ),
			'other_exception'      => __( 'another exception, explained in a note', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $basis ) && isset( $labels[ $basis ] ) ? $labels[ $basis ] : '';
	}

	/**
	 * The label of a workflow status.
	 *
	 * @param mixed $status Status key.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'not_started' => __( 'Not started', 'foliosift-pdf-accessibility-scanner' ),
			'in_progress' => __( 'In progress', 'foliosift-pdf-accessibility-scanner' ),
			'with_vendor' => __( 'With a vendor', 'foliosift-pdf-accessibility-scanner' ),
			'remediated'  => __( 'Remediated', 'foliosift-pdf-accessibility-scanner' ),
			'checked'     => __( 'Checked by staff', 'foliosift-pdf-accessibility-scanner' ),
			'retired'     => __( 'Removed from the site by staff', 'foliosift-pdf-accessibility-scanner' ),
			'no_action'   => __( 'No action', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $status ) && isset( $labels[ $status ] ) ? $labels[ $status ] : '';
	}

	/**
	 * The label of a suggestion (Classifier::SUGGESTIONS), with its basis for probably_exempt.
	 *
	 * @param mixed $suggestion Suggestion key, or null when it was not worked out yet.
	 * @param mixed $basis      Basis key, or null.
	 * @return string
	 */
	public static function suggestion_label( $suggestion, $basis = null ) {
		$labels = array(
			'needs_profile'     => __( 'Needs a rule profile', 'foliosift-pdf-accessibility-scanner' ),
			'probably_exempt'   => __( 'Probably exempt', 'foliosift-pdf-accessibility-scanner' ),
			'archive_candidate' => __( 'Archive candidate', 'foliosift-pdf-accessibility-scanner' ),
			'fix'               => __( 'Fix', 'foliosift-pdf-accessibility-scanner' ),
			'needs_answers'     => __( 'Needs answers', 'foliosift-pdf-accessibility-scanner' ),
		);
		if ( ! is_string( $suggestion ) || ! isset( $labels[ $suggestion ] ) ) {
			return __( 'Not worked out yet', 'foliosift-pdf-accessibility-scanner' );
		}
		if ( 'probably_exempt' === $suggestion && is_string( $basis ) && in_array( $basis, Classifier::BASES, true ) ) {
			return sprintf(
				/* translators: 1: "Probably exempt", 2: the basis, such as "preexisting conventional electronic document". */
				__( '%1$s (%2$s)', 'foliosift-pdf-accessibility-scanner' ),
				$labels[ $suggestion ],
				self::basis_label( $basis )
			);
		}
		return $labels[ $suggestion ];
	}

	/**
	 * The label of a priority band.
	 *
	 * @param mixed $band 'high', 'medium' or 'low'.
	 * @return string
	 */
	public static function band_label( $band ) {
		$labels = array(
			'high'   => __( 'High priority', 'foliosift-pdf-accessibility-scanner' ),
			'medium' => __( 'Medium priority', 'foliosift-pdf-accessibility-scanner' ),
			'low'    => __( 'Low priority', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $band ) && isset( $labels[ $band ] ) ? $labels[ $band ] : '';
	}

	/**
	 * The label of an answer; null or '' is "Not answered".
	 *
	 * @param mixed $answer yes, no, unsure, or null.
	 * @return string
	 */
	public static function answer_label( $answer ) {
		$labels = array(
			'yes'    => __( 'Yes', 'foliosift-pdf-accessibility-scanner' ),
			'no'     => __( 'No', 'foliosift-pdf-accessibility-scanner' ),
			'unsure' => __( 'Unsure', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $answer ) && isset( $labels[ $answer ] ) ? $labels[ $answer ] : __( 'Not answered', 'foliosift-pdf-accessibility-scanner' );
	}

	/**
	 * A short name of a staff question, for the history and the bulk form.
	 *
	 * @param mixed $question q1_us, q2, q3, q4 or q5.
	 * @return string
	 */
	public static function question_name( $question ) {
		$labels = array(
			'q1_us' => __( 'Q1 (used for a service)', 'foliosift-pdf-accessibility-scanner' ),
			'q2'    => __( 'Q2 (kept only for reference)', 'foliosift-pdf-accessibility-scanner' ),
			'q3'    => __( 'Q3 (unchanged since archived)', 'foliosift-pdf-accessibility-scanner' ),
			'q4'    => __( 'Q4 (posted date)', 'foliosift-pdf-accessibility-scanner' ),
			'q5'    => __( 'Q5 (copy of a paper original)', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $question ) && isset( $labels[ $question ] ) ? $labels[ $question ] : '';
	}

	/**
	 * Users who may be assigned a file: those with the plugin capability.
	 *
	 * @return \WP_User[]
	 */
	public static function assignable_users() {
		$users = get_users(
			array(
				'capability' => Plugin::capability(),
				'orderby'    => 'display_name',
				'order'      => 'ASC',
				'number'     => self::ASSIGNEE_LIMIT,
			)
		);
		return is_array( $users ) ? $users : array();
	}

	/**
	 * Whether a user may be assigned a file.
	 *
	 * @param mixed $user_id User ID.
	 * @return bool
	 */
	public static function is_assignable( $user_id ) {
		$user_id = absint( $user_id );
		return $user_id > 0 && false !== get_userdata( $user_id ) && user_can( $user_id, Plugin::capability() );
	}

	/**
	 * The name a user is shown under, or a placeholder for a user that no longer exists.
	 *
	 * @param mixed $user_id User ID; 0 is Foliosift itself.
	 * @return string
	 */
	public static function user_name( $user_id ) {
		$user_id = absint( $user_id );
		if ( 0 === $user_id ) {
			return __( 'Foliosift', 'foliosift-pdf-accessibility-scanner' );
		}
		$user = get_userdata( $user_id );
		/* translators: %d: user ID. */
		return false === $user ? sprintf( __( 'Deleted user %d', 'foliosift-pdf-accessibility-scanner' ), $user_id ) : (string) $user->display_name;
	}
}
