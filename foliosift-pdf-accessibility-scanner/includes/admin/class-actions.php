<?php
/**
 * Handlers of the Foliosift forms that post to admin-post.php.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Start, Pause and Resume forms on the Overview tab. They work without JavaScript;
 * admin.js sends the same actions through the REST route instead when it runs.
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
	 * Hooks the handler for logged-in users only (no admin_post_nopriv_ hook).
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_post_' . self::SCAN_ACTION, array( __CLASS__, 'handle_scan' ) );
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
}
