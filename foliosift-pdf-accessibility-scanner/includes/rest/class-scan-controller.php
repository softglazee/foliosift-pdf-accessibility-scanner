<?php
/**
 * REST route softglaze-pdft/v1/scan.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Rest;

use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Scan_Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET reads the scan; POST changes it (start, pause, resume) or runs one batch (tick).
 *
 * Both need the plugin capability. With cookie authentication, which the Overview screen uses,
 * core's rest_cookie_check_errors() treats a request without a valid X-WP-Nonce as logged out,
 * so the capability check fails for it too.
 */
final class Scan_Controller {

	/**
	 * Route namespace.
	 */
	const ROUTE_NAMESPACE = 'softglaze-pdft/v1';

	/**
	 * Route.
	 */
	const ROUTE = '/scan';

	/**
	 * Values the POST action parameter may take.
	 */
	const ACTIONS = array( 'start', 'pause', 'resume', 'tick' );

	/**
	 * Hooks the route registration.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers GET and POST on /scan.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_scan' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'post_scan' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						'action' => array(
							'description' => __( 'What to do: start, pause or resume the scan, or run one batch (tick).', 'foliosift-pdf-accessibility-scanner' ),
							'type'        => 'string',
							'enum'        => self::ACTIONS,
							'required'    => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback of both methods.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( Plugin::capability() );
	}

	/**
	 * GET: the scan state and the Overview counts. Reads only.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_scan() {
		// Creates this site's tables if a network-activated site has had no admin request yet, so the counts query cannot fail.
		Installer::maybe_install();

		return rest_ensure_response( self::payload( 'state', Queue_Runner::get_state() ) );
	}

	/**
	 * POST: one action.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post_scan( \WP_REST_Request $request ) {
		$action = sanitize_key( (string) $request->get_param( 'action' ) );
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return new \WP_Error( 'softglaze_pdft_unknown_action', __( 'Unknown scan action.', 'foliosift-pdf-accessibility-scanner' ), array( 'status' => 400 ) );
		}

		$runner = new Queue_Runner();
		switch ( $action ) {
			case 'start':
				$outcome = $runner->start( get_current_user_id() );
				break;
			case 'pause':
				$outcome = $runner->pause();
				break;
			case 'resume':
				$outcome = $runner->resume();
				break;
			default:
				$outcome = $runner->tick( 'rest' );
				break;
		}

		return rest_ensure_response( self::payload( $outcome['result'], $outcome['state'] ) );
	}

	/**
	 * Response body: the result key, its sentence, the scan summary and the Overview counts.
	 *
	 * @param string               $result Result key.
	 * @param array<string, mixed> $state  Runner state.
	 * @return array<string, mixed>
	 */
	public static function payload( $result, array $state ) {
		return array(
			'result' => $result,
			'note'   => Scan_Status::result_note( $result ),
			'scan'   => Scan_Status::summary( $state ),
			'totals' => Scan_Status::totals(),
		);
	}
}
