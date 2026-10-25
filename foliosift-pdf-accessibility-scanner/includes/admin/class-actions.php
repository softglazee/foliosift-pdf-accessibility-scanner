<?php
/**
 * Handlers of the Foliosift forms that post to admin-post.php.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Requirements;
use SoftGlaze\PdfTriage\Scan_Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Start, Pause and Resume forms on the Overview tab, and the bulk form of the Documents
 * list. They work without JavaScript; admin.js sends the scan actions through the REST route
 * instead when it runs.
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
	 * Bulk actions that exist.
	 */
	const BULK_CHOICES = array( 'reanalyse' );

	/**
	 * Most documents one bulk request acts on (more than the largest page of the list).
	 */
	const BULK_LIMIT = 1000;

	/**
	 * Hooks the handlers for logged-in users only (no admin_post_nopriv_ hook).
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_post_' . self::SCAN_ACTION, array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_' . self::BULK_ACTION, array( __CLASS__, 'handle_bulk' ) );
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
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs the form on the Foliosift screen.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 405 ) );
		}

		check_admin_referer( self::SCAN_NONCE );

		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change the scan.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 403 ) );
		}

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
	 * Handles the Documents list's bulk form, then returns to the same view of the list.
	 *
	 * @return void
	 */
	public static function handle_bulk() {
		wp_safe_redirect( self::process_bulk_request() );
		exit;
	}

	/**
	 * Checks the bulk request and applies it: POST only, a valid nonce, the plugin capability,
	 * a bulk action from the allow-list, and the selected IDs as positive integers. Any failure
	 * stops in wp_die() and changes nothing. The way back is built from the allow-listed view
	 * state only, never from a referer, so it always stays on the Documents tab.
	 *
	 * @return string URL of the Documents tab with the result keys.
	 */
	public static function process_bulk_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs the form on the Foliosift screen.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 405 ) );
		}

		check_admin_referer( self::BULK_NONCE );

		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these files.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 403 ) );
		}

		$which  = isset( $_POST['softglaze_pdft_bulk_apply'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_apply'] ) ) : 'top';
		$top    = isset( $_POST['softglaze_pdft_bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_action'] ) ) : '';
		$bottom = isset( $_POST['softglaze_pdft_bulk_action2'] ) ? sanitize_key( wp_unslash( $_POST['softglaze_pdft_bulk_action2'] ) ) : '';
		$choice = 'bottom' === $which ? $bottom : $top;
		$ids    = isset( $_POST['softglaze_pdft_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['softglaze_pdft_ids'] ) ) : array();
		$ids    = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::BULK_LIMIT );
		$view   = Document_Query::sanitize(
			array(
				'signal'      => isset( $_POST['signal'] ) ? sanitize_key( wp_unslash( $_POST['signal'] ) ) : '',
				'source'      => isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '',
				'scan_status' => isset( $_POST['scan_status'] ) ? sanitize_key( wp_unslash( $_POST['scan_status'] ) ) : '',
				'used'        => isset( $_POST['used'] ) ? sanitize_key( wp_unslash( $_POST['used'] ) ) : '',
				'posted_from' => isset( $_POST['posted_from'] ) ? sanitize_text_field( wp_unslash( $_POST['posted_from'] ) ) : '',
				'posted_to'   => isset( $_POST['posted_to'] ) ? sanitize_text_field( wp_unslash( $_POST['posted_to'] ) ) : '',
				's'           => isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '',
				'orderby'     => isset( $_POST['orderby'] ) ? sanitize_key( wp_unslash( $_POST['orderby'] ) ) : '',
				'order'       => isset( $_POST['order'] ) ? sanitize_key( wp_unslash( $_POST['order'] ) ) : '',
				'paged'       => isset( $_POST['paged'] ) ? absint( wp_unslash( $_POST['paged'] ) ) : 1,
			)
		);
		$back   = Menu::documents_url( $view );

		if ( '' === $choice || '-1' === $choice ) {
			return add_query_arg( 'softglaze_pdft_notice', 'bulk_choose', $back );
		}
		if ( ! in_array( $choice, self::BULK_CHOICES, true ) ) {
			wp_die( esc_html__( 'Unknown bulk action.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 400 ) );
		}
		if ( empty( $ids ) ) {
			return add_query_arg( 'softglaze_pdft_notice', 'bulk_no_items', $back );
		}

		return add_query_arg( self::reanalyse( $ids ), $back );
	}

	/**
	 * Queues the selected files that are read on this server and makes sure something reads
	 * them: a new analysis-only run when no scan is in progress, otherwise the scan in progress.
	 *
	 * @param int[] $ids Selected document IDs.
	 * @return array<string, string|int> Result keys for the way back.
	 */
	private static function reanalyse( array $ids ) {
		// TODO(Phase 5b): one log row per file with a shared batch ID (blueprint section 9.2), once the log repository exists.
		$repository = new Repository();
		$repository->requeue( $ids );
		$counts = $repository->count_selected( $ids );
		Scan_Status::clear_totals();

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
}
