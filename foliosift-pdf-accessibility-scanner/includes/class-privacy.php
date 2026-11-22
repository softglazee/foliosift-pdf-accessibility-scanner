<?php
/**
 * Suggested privacy policy text.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds Foliosift's paragraph to Settings > Privacy > Policy Guide (blueprint section 17).
 *
 * What the plugin stores: facts read from the PDF files on this site, the URLs and post IDs where
 * they are used, staff answers, decisions and notes, and the user IDs of the staff who made
 * changes. No visitor data, no IP addresses, and nothing is sent anywhere.
 */
final class Privacy {

	/**
	 * Hooks the policy text into wp-admin.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	/**
	 * The suggested text, plain.
	 *
	 * @return string
	 */
	public static function text() {
		return __( 'Foliosift stores, in your database, facts about the PDF files on this site and notes written by your staff. It does not collect information about visitors and does not send data to any external service.', 'foliosift-pdf-accessibility-scanner' );
	}

	/**
	 * Registers the text with core's privacy policy guide (admin_init, as core asks).
	 *
	 * @return void
	 */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Foliosift', '<p>' . esc_html( self::text() ) . '</p>' );
	}
}
