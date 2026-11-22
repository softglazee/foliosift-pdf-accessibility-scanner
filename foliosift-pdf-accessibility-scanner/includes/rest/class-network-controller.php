<?php
/**
 * REST route softglaze-pdft/v1/network.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Rest;

use SoftGlaze\PdfTriage\Network\Network_Report;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET reads the cached network report's summary; POST runs one batch of ten sites (refresh, set
 * up or queue a scan). Registered only on a network where the plugin is network-activated, and
 * both methods need manage_network_options. With cookie authentication a request without a valid
 * X-WP-Nonce counts as logged out, so it fails the same check.
 */
final class Network_Controller {

	/**
	 * Route.
	 */
	const ROUTE = '/network';

	/**
	 * Hooks the route registration.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers GET and POST on /network.
	 *
	 * @return void
	 */
	public static function register_routes() {
		if ( ! Network_Report::available() ) {
			return;
		}

		register_rest_route(
			Scan_Controller::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_report' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'post_batch' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						'task'   => array(
							'description' => __( 'What to do on the next ten sites: refresh the report, set up the sites that have no tables, or queue a scan.', 'foliosift-pdf-accessibility-scanner' ),
							'type'        => 'string',
							'enum'        => Network_Report::TASKS,
							'required'    => true,
						),
						'offset' => array(
							'description' => __( 'Number of sites already done.', 'foliosift-pdf-accessibility-scanner' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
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
		return Network_Report::can_manage();
	}

	/**
	 * GET: the cached report's state and totals. Reads only.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_report() {
		$report = Network_Report::cached();
		$rows   = null === $report ? array() : $report['rows'];

		return rest_ensure_response(
			array(
				'sites'        => Network_Report::site_count(),
				'finished_gmt' => null === $report ? '' : $report['finished_gmt'],
				'next_offset'  => null === $report ? null : $report['next_offset'],
				'totals'       => Network_Report::totals( $rows ),
			)
		);
	}

	/**
	 * POST: one batch.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function post_batch( \WP_REST_Request $request ) {
		$task = sanitize_key( (string) $request->get_param( 'task' ) );
		if ( ! in_array( $task, Network_Report::TASKS, true ) ) {
			return new \WP_Error( 'softglaze_pdft_unknown_task', __( 'Unknown network action.', 'foliosift-pdf-accessibility-scanner' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response( Network_Report::run_batch( $task, absint( $request->get_param( 'offset' ) ) ) );
	}
}
