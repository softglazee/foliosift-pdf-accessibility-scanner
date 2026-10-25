<?php
/**
 * What the Overview screen and the scan REST route say about a scan.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the runner's state and the documents table's counts into the plain values and the
 * translated sentences that the screen prints and admin.js updates. One place, so the page as
 * first printed and the page as updated by the script always say the same thing.
 */
final class Scan_Status {

	/**
	 * Cache of the Overview counts (blueprint section 10.3); cleared after every tick and upload.
	 */
	const TOTALS_TRANSIENT = 'softglaze_pdft_overview_counts';

	/**
	 * Row counts for the Overview cards: PDFs found (rows not marked missing) in total and per
	 * source, and rows per scan status.
	 *
	 * @return array{found: int, sources: array<string, int>, statuses: array<string, int>}
	 */
	public static function totals() {
		$cached = get_transient( self::TOTALS_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['found'], $cached['sources'], $cached['statuses'] ) ) {
			return $cached;
		}

		$totals = array(
			'found'    => 0,
			'sources'  => array( 'media' => 0 ),
			'statuses' => array( 'queued' => 0 ),
		);
		foreach ( ( new Repository() )->counts() as $source => $by_status ) {
			foreach ( $by_status as $status => $count ) {
				$totals['statuses'][ $status ] = ( isset( $totals['statuses'][ $status ] ) ? $totals['statuses'][ $status ] : 0 ) + $count;
				if ( 'missing' === $status ) {
					continue;
				}
				$totals['sources'][ $source ] = ( isset( $totals['sources'][ $source ] ) ? $totals['sources'][ $source ] : 0 ) + $count;
				$totals['found']             += $count;
			}
		}

		set_transient( self::TOTALS_TRANSIENT, $totals, 10 * MINUTE_IN_SECONDS );
		return $totals;
	}

	/**
	 * Forgets the cached counts.
	 *
	 * @return void
	 */
	public static function clear_totals() {
		delete_transient( self::TOTALS_TRANSIENT );
	}

	/**
	 * The scan as plain values and sentences.
	 *
	 * @param array<string, mixed> $state Runner state.
	 * @return array<string, mixed>
	 */
	public static function summary( array $state ) {
		$idle    = 'idle' === $state['phase'];
		$paused  = ! $idle && $state['paused'];
		$found   = (int) $state['counts']['found'];
		$total   = max( (int) $state['total'], $found );
		$has_run = '' !== $state['run_id'];

		if ( $idle || 'discover_media' !== $state['phase'] ) {
			// Discovery is complete (or never started): the bar shows what the last run found.
			$max   = max( 1, $found );
			$value = $has_run ? $max : 0;
		} else {
			$max   = max( 1, $total );
			$value = min( $found, $max );
		}

		$next = wp_next_scheduled( Queue_Runner::BATCH_HOOK );

		return array(
			'phase'               => $state['phase'],
			'step'                => $state['step'],
			'paused'              => $paused,
			'running'             => ! $idle && ! $paused,
			'idle'                => $idle,
			'run_id'              => $state['run_id'],
			'found'               => $found,
			'total'               => $total,
			'progress'            => array(
				'value' => $value,
				'max'   => $max,
				'text'  => self::progress_text( $found, $idle || 'discover_media' !== $state['phase'] ? $found : $total ),
			),
			'state_label'         => self::state_label( $idle, $paused ),
			'message'             => self::message( $state, $idle, $paused, $found, $total ),
			'started_text'        => self::format_gmt( $state['started_gmt'] ),
			'last_tick_text'      => self::format_gmt( $state['last_tick_gmt'] ),
			'last_full_scan_text' => '' === $state['last_full_scan_gmt'] ? __( 'Never', 'foliosift-pdf-accessibility-scanner' ) : self::format_gmt( $state['last_full_scan_gmt'] ),
			'next_tick'           => false === $next ? null : (int) $next,
			'next_tick_text'      => self::next_tick_text( $next ),
		);
	}

	/**
	 * A sentence about one action's result, for the line under the progress bar. Empty when the
	 * state message says enough.
	 *
	 * @param string $result Result key from Queue_Runner.
	 * @return string
	 */
	public static function result_note( $result ) {
		switch ( $result ) {
			case 'busy':
				return __( 'Another batch is running at the moment, for example from WP-Cron or WP-CLI. This window waits and tries again.', 'foliosift-pdf-accessibility-scanner' );
			case 'already_running':
				return __( 'A scan is already in progress, so no new scan was started.', 'foliosift-pdf-accessibility-scanner' );
			case 'not_running':
				return __( 'No scan is in progress.', 'foliosift-pdf-accessibility-scanner' );
			case 'already_paused':
				return __( 'The scan was already paused.', 'foliosift-pdf-accessibility-scanner' );
			case 'not_paused':
				return __( 'The scan is not paused.', 'foliosift-pdf-accessibility-scanner' );
			default:
				return '';
		}
	}

	/**
	 * Label of a scan status.
	 *
	 * @param string $status Scan status key.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'queued'          => __( 'Waiting for analysis', 'foliosift-pdf-accessibility-scanner' ),
			'scanning'        => __( 'Being read now', 'foliosift-pdf-accessibility-scanner' ),
			'analysed'        => __( 'Analysed', 'foliosift-pdf-accessibility-scanner' ),
			'not_pdf'         => __( 'Not a PDF file', 'foliosift-pdf-accessibility-scanner' ),
			'encrypted'       => __( 'Encrypted', 'foliosift-pdf-accessibility-scanner' ),
			'corrupt'         => __( 'Could not be read', 'foliosift-pdf-accessibility-scanner' ),
			'too_large'       => __( 'Larger than the analysis limit', 'foliosift-pdf-accessibility-scanner' ),
			'deferred_memory' => __( 'Needs more memory', 'foliosift-pdf-accessibility-scanner' ),
			'failed'          => __( 'Stopped while being read', 'foliosift-pdf-accessibility-scanner' ),
			'missing'         => __( 'File missing', 'foliosift-pdf-accessibility-scanner' ),
			'outside_uploads' => __( 'Outside the uploads folder', 'foliosift-pdf-accessibility-scanner' ),
			'external'        => __( 'On another website', 'foliosift-pdf-accessibility-scanner' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * Label of a document source.
	 *
	 * @param string $source Source key.
	 * @return string
	 */
	public static function source_label( $source ) {
		$labels = array(
			'media' => __( 'In the Media Library', 'foliosift-pdf-accessibility-scanner' ),
		);
		// TODO(Phase 3): labels of the linked sources (linked on this site, outside uploads, on other websites).

		return isset( $labels[ $source ] ) ? $labels[ $source ] : $source;
	}

	/**
	 * When the next background batch runs.
	 *
	 * @param int|false $next Timestamp from wp_next_scheduled().
	 * @return string
	 */
	public static function next_tick_text( $next ) {
		if ( false === $next ) {
			return __( 'No background batch is scheduled.', 'foliosift-pdf-accessibility-scanner' );
		}

		$when = wp_date( (string) get_option( 'time_format' ), (int) $next );
		if ( (int) $next <= time() ) {
			/* translators: %s: time of day the batch was due. */
			return sprintf( __( 'A background batch is due now (scheduled for %s). WP-Cron runs it with the next visit to the site.', 'foliosift-pdf-accessibility-scanner' ), $when );
		}

		return sprintf(
			/* translators: 1: time of day, 2: time from now, such as "12 seconds". */
			__( 'Next background batch at %1$s (in %2$s).', 'foliosift-pdf-accessibility-scanner' ),
			$when,
			human_time_diff( time(), (int) $next )
		);
	}

	/**
	 * Not running, Running or Paused.
	 *
	 * @param bool $idle   Whether no scan is in progress.
	 * @param bool $paused Whether the scan in progress is paused.
	 * @return string
	 */
	private static function state_label( $idle, $paused ) {
		if ( $idle ) {
			return __( 'Not running', 'foliosift-pdf-accessibility-scanner' );
		}
		return $paused ? __( 'Paused', 'foliosift-pdf-accessibility-scanner' ) : __( 'Running', 'foliosift-pdf-accessibility-scanner' );
	}

	/**
	 * The progress bar's text alternative.
	 *
	 * @param int $found PDFs found so far.
	 * @param int $total PDFs expected.
	 * @return string
	 */
	private static function progress_text( $found, $total ) {
		return sprintf(
			/* translators: 1: PDF files found so far, 2: PDF files expected. */
			_n( '%1$s of %2$s PDF file found', '%1$s of %2$s PDF files found', $total, 'foliosift-pdf-accessibility-scanner' ),
			number_format_i18n( $found ),
			number_format_i18n( $total )
		);
	}

	/**
	 * The status line that is read out when it changes (aria-live).
	 *
	 * @param array<string, mixed> $state  Runner state.
	 * @param bool                 $idle   Whether no scan is in progress.
	 * @param bool                 $paused Whether the scan is paused.
	 * @param int                  $found  PDFs found in this run.
	 * @param int                  $total  PDFs expected in this run.
	 * @return string
	 */
	private static function message( array $state, $idle, $paused, $found, $total ) {
		if ( $idle ) {
			if ( '' === $state['finished_gmt'] ) {
				return __( 'No scan has run yet. Start a scan to list the PDF files in the Media Library.', 'foliosift-pdf-accessibility-scanner' );
			}
			return sprintf(
				/* translators: 1: date and time the scan finished, 2: number of PDF files. */
				_n( 'The last scan finished on %1$s. It found %2$s PDF file in the Media Library.', 'The last scan finished on %1$s. It found %2$s PDF files in the Media Library.', $found, 'foliosift-pdf-accessibility-scanner' ),
				self::format_gmt( $state['finished_gmt'] ),
				number_format_i18n( $found )
			);
		}

		if ( $paused ) {
			if ( 'discover_media' === $state['phase'] && 'missing' !== $state['step'] ) {
				return sprintf(
					/* translators: 1: PDF files found so far, 2: PDF files expected. */
					__( 'Scan paused: %1$s of %2$s PDF files found in the Media Library. Resume continues from the same place.', 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( $found ),
					number_format_i18n( $total )
				);
			}
			return sprintf(
				/* translators: %s: number of PDF files found. */
				_n( 'Scan paused: %s PDF file found in the Media Library. Resume continues from the same place.', 'Scan paused: %s PDF files found in the Media Library. Resume continues from the same place.', $found, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $found )
			);
		}

		if ( 'discover_media' === $state['phase'] && 'missing' !== $state['step'] ) {
			$progress = sprintf(
				/* translators: 1: PDF files found so far, 2: PDF files expected. */
				__( 'Listing the PDF files in the Media Library: %1$s of %2$s found.', 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $found ),
				number_format_i18n( $total )
			);
		} elseif ( 'discover_media' === $state['phase'] ) {
			$progress = sprintf(
				/* translators: %s: number of PDF files found. */
				_n( 'Checking for PDF files removed from the Media Library. %s PDF file found.', 'Checking for PDF files removed from the Media Library. %s PDF files found.', $found, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $found )
			);
		} elseif ( 'finishing' === $state['phase'] ) {
			$progress = sprintf(
				/* translators: %s: number of PDF files found. */
				_n( 'Finishing the scan: %s PDF file found.', 'Finishing the scan: %s PDF files found.', $found, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $found )
			);
		} else {
			$progress = sprintf(
				/* translators: %s: number of PDF files found. */
				_n( 'Media Library list complete: %s PDF file found. The scan continues.', 'Media Library list complete: %s PDF files found. The scan continues.', $found, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $found )
			);
		}

		return $progress;
	}

	/**
	 * A stored UTC time in the site's date and time format and time zone.
	 *
	 * @param string $gmt MySQL datetime in UTC, or ''.
	 * @return string '' when empty.
	 */
	private static function format_gmt( $gmt ) {
		if ( '' === $gmt ) {
			return '';
		}
		$timestamp = strtotime( $gmt . ' UTC' );
		if ( false === $timestamp ) {
			return '';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
