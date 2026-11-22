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
	 * Statuses counted and listed as "could not be read" (encrypted files have their own count).
	 */
	const UNREADABLE = array( 'corrupt', 'failed', 'too_large', 'deferred_memory', 'not_pdf' );

	/**
	 * Rows shown in the "could not be read" list; the rest are counted.
	 */
	const UNREADABLE_LIST = 20;

	/**
	 * Document sources, in the order the Overview lists them.
	 */
	const SOURCES = array( 'media', 'linked_local', 'outside_uploads', 'external' );

	/**
	 * Row counts for the Overview cards: PDFs found (rows not marked missing) in total and per
	 * source, rows per scan status, the signal counts, how the files are used, and the first
	 * files that could not be read.
	 *
	 * The cache holds numbers and stored codes only; the list's sentences are built on every
	 * read, in the language of the person viewing.
	 *
	 * @return array{found: int, sources: array<string, int>, statuses: array<string, int>, signals: array<string, int>, usage: array<string, int>, suggestions: array<string, int>, decisions: array<string, int>, unreadable: array<int, array<string, string>>}
	 */
	public static function totals() {
		return self::with_list( self::counts() );
	}

	/**
	 * The numbers of totals() without the "could not be read" list: the same cache, so the
	 * network report shows for each site exactly what that site's Overview shows.
	 *
	 * @return array{found: int, sources: array<string, int>, statuses: array<string, int>, signals: array<string, int>, usage: array<string, int>, suggestions: array<string, int>, decisions: array<string, int>, unreadable_rows: array<int, array<string, string|null>>}
	 */
	public static function counts() {
		$cached = get_transient( self::TOTALS_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['found'], $cached['sources'], $cached['statuses'], $cached['signals'], $cached['usage'], $cached['suggestions'], $cached['decisions'], $cached['unreadable_rows'] ) ) {
			return $cached;
		}

		$repository = new Repository();
		$triage     = $repository->triage_counts();
		$totals     = array(
			'found'           => 0,
			'sources'         => array_fill_keys( self::SOURCES, 0 ),
			'statuses'        => array( 'queued' => 0 ),
			'signals'         => $repository->signal_counts( self::UNREADABLE ),
			'usage'           => $repository->usage_counts(),
			'suggestions'     => $triage['suggestions'],
			'decisions'       => $triage['decisions'],
			'unreadable_rows' => $repository->rows_in_statuses( self::UNREADABLE, self::UNREADABLE_LIST ),
		);
		foreach ( $repository->counts() as $source => $by_status ) {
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
	 * Totals with the "could not be read" list built from the stored rows.
	 *
	 * @param array<string, mixed> $totals Cached totals.
	 * @return array<string, mixed>
	 */
	private static function with_list( array $totals ) {
		$totals['unreadable'] = self::unreadable_list( is_array( $totals['unreadable_rows'] ) ? $totals['unreadable_rows'] : array() );
		unset( $totals['unreadable_rows'] );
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
	 * The first files that could not be read, as plain values for the screen and admin.js: file
	 * name, status label, reason and the attachment's edit link. Values are not escaped here;
	 * PHP escapes them when it prints them and admin.js sets them as text.
	 *
	 * @param array<int, array<string, string|null>> $rows Rows from Repository::rows_in_statuses().
	 * @return array<int, array{name: string, status: string, reason: string, edit_url: string}>
	 */
	private static function unreadable_list( array $rows ) {
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = '' !== (string) $row['file_rel_path'] ? wp_basename( (string) $row['file_rel_path'] ) : wp_basename( (string) $row['url'] );
			$edit = absint( $row['attachment_id'] ) > 0 ? get_edit_post_link( absint( $row['attachment_id'] ), 'raw' ) : '';

			$items[] = array(
				'name'     => '' === $name ? __( '(no file name)', 'foliosift-pdf-accessibility-scanner' ) : $name,
				'status'   => self::status_label( (string) $row['scan_status'] ),
				'reason'   => self::error_message( (string) $row['scan_error'], (string) $row['scan_status'] ),
				'edit_url' => is_string( $edit ) ? $edit : '',
			);
		}
		return $items;
	}

	/**
	 * The plain-language text of a stored code (blueprint section 5.5). The code is what is
	 * stored; this text is rendered at output, so a translation or a changed limit shows at once.
	 * A comma-separated list (notes of an analysed file) gives the text of its first known code.
	 *
	 * @param string $code   Code from scan_error.
	 * @param string $status Scan status of the row, for the codes whose text depends on it.
	 * @return string '' for an unknown or empty code.
	 */
	public static function error_message( $code, $status = '' ) {
		foreach ( explode( ',', (string) $code ) as $one ) {
			$text = self::one_error_message( sanitize_key( $one ), $status );
			if ( '' !== $text ) {
				return $text;
			}
		}
		return '';
	}

	/**
	 * Text of one code.
	 *
	 * @param string $code   One code.
	 * @param string $status Scan status of the row.
	 * @return string
	 */
	private static function one_error_message( $code, $status ) {
		switch ( $code ) {
			case 'not_pdf':
				return __( 'This file is not a PDF, although its name ends in .pdf.', 'foliosift-pdf-accessibility-scanner' );
			case 'not_pdf_extension':
				return __( 'The stored file name does not end in .pdf, so the plugin does not read it.', 'foliosift-pdf-accessibility-scanner' );
			case 'encrypted':
				return __( 'Encrypted. The plugin cannot read its structure. Encryption can stop screen readers if the accessibility permission is off; check the file in a PDF editor.', 'foliosift-pdf-accessibility-scanner' );
			case 'parse_error':
				return __( 'The file could not be read. It may be damaged; re-export it from the source document.', 'foliosift-pdf-accessibility-scanner' );
			case 'no_pages':
				return __( 'The file could not be read: no page was found in it. It may be damaged; re-export it from the source document.', 'foliosift-pdf-accessibility-scanner' );
			case 'unreadable':
				return __( 'The file could not be opened on the server, for example because of its file permissions.', 'foliosift-pdf-accessibility-scanner' );
			case 'decode_limit':
				/** This filter is documented in includes/class-pdf-analyser.php */
				$limit = (int) apply_filters( 'softglaze_pdft_decode_limit', Pdf_Analyser::DECODE_LIMIT );
				return sprintf(
					/* translators: %s: size such as "16 MB". */
					__( 'The file could not be read: a compressed stream in it exceeds the safe size (%s).', 'foliosift-pdf-accessibility-scanner' ),
					size_format( max( 1048576, $limit ) )
				);
			case 'nesting_limit':
				return sprintf(
					/* translators: %s: number of levels, such as "1,000". */
					_n( 'The file could not be read: its structure is nested deeper than the safe limit (%s level).', 'The file could not be read: its structure is nested deeper than the safe limit (%s levels).', Pdf_Analyser::MAX_NESTING_DEPTH, 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( Pdf_Analyser::MAX_NESTING_DEPTH )
				);
			case 'comment_run':
				return sprintf(
					/* translators: %s: number of comment lines, such as "10,000". */
					_n( 'The file could not be read: it contains more than %s comment line in a row, which the PDF reader cannot handle safely. Re-export it from the source document.', 'The file could not be read: it contains more than %s comment lines in a row, which the PDF reader cannot handle safely. Re-export it from the source document.', Pdf_Analyser::MAX_COMMENT_RUN, 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( Pdf_Analyser::MAX_COMMENT_RUN )
				);
			case 'too_large':
				return sprintf(
					/* translators: %d: size in megabytes. */
					__( 'Larger than the analysis limit (%d MB). Run the WP-CLI scan on the server or raise the limit in Settings.', 'foliosift-pdf-accessibility-scanner' ),
					(int) Settings::get( 'max_parse_mb' )
				);
			case 'memory':
				return __( 'Needs more memory than this server allows right now.', 'foliosift-pdf-accessibility-scanner' );
			case 'fatal':
			case 'stopped':
				if ( 'queued' === $status ) {
					return __( 'Stopped once while being read; the next batch tries it once more.', 'foliosift-pdf-accessibility-scanner' );
				}
				return __( 'Stopped twice while being read; likely too large or complex for this server.', 'foliosift-pdf-accessibility-scanner' );
			case 'file_missing':
				return __( 'The file is missing from the uploads folder.', 'foliosift-pdf-accessibility-scanner' );
			case 'outside_uploads':
				return __( 'On this site but outside the uploads folder. Not analysed in this version.', 'foliosift-pdf-accessibility-scanner' );
			case 'external':
				return __( 'On another website. The plugin never downloads files from other sites.', 'foliosift-pdf-accessibility-scanner' );
			case 'lang_invalid':
				return __( 'The document language value is not a valid language tag, so the language is shown as missing.', 'foliosift-pdf-accessibility-scanner' );
			case 'lang_too_long':
				return __( 'The document language value is longer than 35 characters, so the language is shown as missing.', 'foliosift-pdf-accessibility-scanner' );
			case 'page_text_error':
				return __( 'The text of a sampled page could not be read; the text layer result is based on the other sampled pages.', 'foliosift-pdf-accessibility-scanner' );
			default:
				return '';
		}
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

		$reading   = in_array( $state['phase'], array( 'analyse', 'finishing' ), true );
		$read      = (int) $state['counts']['analysed'] + (int) $state['counts']['failed'] + (int) $state['counts']['skipped'];
		$suggest   = ! $idle && 'finishing' === $state['phase'] && in_array( $state['step'], Queue_Runner::RECOMPUTE_STEPS, true );
		$suggested = min( (int) $state['suggest_done'], max( 1, (int) $state['suggest_total'] ) );
		if ( $suggest ) {
			// While suggestions are worked out again, the bar counts the files done against all files.
			$max   = max( 1, (int) $state['suggest_total'] );
			$value = 'suggest' === $state['step'] ? $suggested : 0;
		} elseif ( $reading ) {
			// While files are read, the bar counts the files read against those waiting when reading began.
			$max   = max( 1, (int) $state['queue_total'], $read );
			$value = min( $read, $max );
		} elseif ( $idle || 'discover_media' !== $state['phase'] ) {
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
				'text'  => $suggest ? self::suggest_text( $value, $max ) : ( $reading ? self::reading_text( $read, max( (int) $state['queue_total'], $read ) ) : self::progress_text( $found, $idle || 'discover_media' !== $state['phase'] ? $found : $total ) ),
			),
			'progress_label'      => $suggest ? __( 'Files whose suggestion was worked out again', 'foliosift-pdf-accessibility-scanner' ) : ( $reading ? __( 'PDF files read on this server', 'foliosift-pdf-accessibility-scanner' ) : __( 'PDF files found in the Media Library', 'foliosift-pdf-accessibility-scanner' ) ),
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
			'media'           => __( 'In the Media Library', 'foliosift-pdf-accessibility-scanner' ),
			'linked_local'    => __( 'Linked on this site, not in the Media Library', 'foliosift-pdf-accessibility-scanner' ),
			'outside_uploads' => __( 'On this site, outside the uploads folder', 'foliosift-pdf-accessibility-scanner' ),
			'external'        => __( 'On other websites (listed, never downloaded)', 'foliosift-pdf-accessibility-scanner' ),
		);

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
	public static function state_label( $idle, $paused ) {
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
	 * The progress bar's text alternative while files are read.
	 *
	 * @param int $read  Files read in this run.
	 * @param int $total Files to read.
	 * @return string
	 */
	private static function reading_text( $read, $total ) {
		return sprintf(
			/* translators: 1: PDF files read so far, 2: PDF files to read. */
			_n( '%1$s of %2$s PDF file read', '%1$s of %2$s PDF files read', $total, 'foliosift-pdf-accessibility-scanner' ),
			number_format_i18n( $read ),
			number_format_i18n( $total )
		);
	}

	/**
	 * The progress bar's text alternative while suggestions are worked out again.
	 *
	 * @param int $done  Files done.
	 * @param int $total All files.
	 * @return string
	 */
	private static function suggest_text( $done, $total ) {
		return sprintf(
			/* translators: 1: files done so far, 2: all files. */
			_n( 'Suggestions worked out for %1$s of %2$s file', 'Suggestions worked out for %1$s of %2$s files', $total, 'foliosift-pdf-accessibility-scanner' ),
			number_format_i18n( $done ),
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
			$finished = sprintf(
				/* translators: 1: date and time the scan finished, 2: number of PDF files. */
				_n( 'The last scan finished on %1$s. It found %2$s PDF file in the Media Library.', 'The last scan finished on %1$s. It found %2$s PDF files in the Media Library.', $found, 'foliosift-pdf-accessibility-scanner' ),
				self::format_gmt( $state['finished_gmt'] ),
				number_format_i18n( $found )
			);
			$links = (int) $state['counts']['links'];
			if ( $links > 0 ) {
				$finished .= ' ' . sprintf(
					/* translators: %s: number of links. */
					_n( 'It also recorded %s link to a PDF file in content, menus and widgets.', 'It also recorded %s links to PDF files in content, menus and widgets.', $links, 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( $links )
				);
			}
			return $finished;
		}

		$recomputing = 'finishing' === $state['phase'] && in_array( $state['step'], Queue_Runner::RECOMPUTE_STEPS, true );
		if ( $paused && $recomputing ) {
			return __( 'Paused while the suggestions are worked out again. Resume continues from the same place; no file is read again.', 'foliosift-pdf-accessibility-scanner' );
		}
		if ( $recomputing ) {
			if ( 'archive' === $state['step'] ) {
				return sprintf(
					/* translators: %s: number of pages checked so far. */
					_n( 'The archive area changed: checking which links are inside it. %s page checked so far.', 'The archive area changed: checking which links are inside it. %s pages checked so far.', (int) $state['archive_done'], 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( (int) $state['archive_done'] )
				);
			}
			if ( 0 === (int) $state['suggest_total'] ) {
				return __( 'Working out the suggestions again from the stored facts and answers. No file is read again.', 'foliosift-pdf-accessibility-scanner' );
			}
			$total = max( (int) $state['suggest_done'], (int) $state['suggest_total'] );
			return sprintf(
				/* translators: 1: files done so far, 2: all files. */
				_n( 'Working out the suggestions again from the stored facts and answers (no file is read again): %1$s of %2$s file done.', 'Working out the suggestions again from the stored facts and answers (no file is read again): %1$s of %2$s files done.', $total, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( (int) $state['suggest_done'] ),
				number_format_i18n( $total )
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
		} elseif ( 'discover_links' === $state['phase'] && '' !== $state['step'] ) {
			$progress = sprintf(
				/* translators: 1: number of posts, menu links and widgets searched so far, 2: number of links to PDF files found so far. */
				__( 'Searching content, menus and widgets for links to PDF files. Searched so far: %1$s. Links to PDF files found: %2$s.', 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( (int) $state['counts']['items'] ),
				number_format_i18n( (int) $state['counts']['links'] )
			);
		} elseif ( 'analyse' === $state['phase'] ) {
			$read     = (int) $state['counts']['analysed'] + (int) $state['counts']['failed'] + (int) $state['counts']['skipped'];
			$progress = sprintf(
				/* translators: 1: PDF files read so far, 2: PDF files to read. */
				__( 'Reading the PDF files on this server: %1$s of %2$s read.', 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $read ),
				number_format_i18n( max( $read, (int) $state['queue_total'] ) )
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
