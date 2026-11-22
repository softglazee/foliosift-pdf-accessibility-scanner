<?php
/**
 * Analyses one document row end to end and records what happened.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connects the analyser to the documents table: finds the file through the attachment's stored
 * path, claims the row before a parse, stores the outcome, and ends the claims of a worker that
 * stopped (blueprint sections 5.4 and 5.5).
 *
 * A file gets two attempts. A parse that stops PHP (a fatal error, memory exhaustion, a timeout,
 * or a crash no handler sees) leaves its row `scanning`; the shutdown handler, or else the next
 * tick once the claim is ten minutes old, puts it back to `queued` after the first stop and
 * marks it `failed` after the second.
 */
final class Document_Analysis {

	/**
	 * Option naming the document being parsed, for the shutdown handler.
	 */
	const MARKER_OPTION = 'softglaze_pdft_current_doc';

	/**
	 * Seconds after which a `scanning` claim belongs to a worker that stopped.
	 */
	const STALE_SECONDS = 600;

	/**
	 * Attempts per file (section 5.4).
	 */
	const MAX_ATTEMPTS = 2;

	/**
	 * Statuses a row may be analysed from.
	 */
	const WAITING = array( 'queued', 'deferred_memory' );

	/**
	 * The analyser; created from the settings on first use when none is given.
	 *
	 * @var Pdf_Analyser|null
	 */
	private $analyser;

	/**
	 * Document repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Returns the current time in seconds; tests pass a fake clock.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Sets the collaborators.
	 *
	 * @param Pdf_Analyser|null $analyser   Analyser; one from the settings when null.
	 * @param Repository|null   $repository Repository; a new one when null.
	 * @param callable|null     $clock      Returns the time in seconds; time() when null.
	 */
	public function __construct( $analyser = null, $repository = null, $clock = null ) {
		$this->analyser   = $analyser instanceof Pdf_Analyser ? $analyser : null;
		$this->repository = $repository instanceof Repository ? $repository : new Repository();
		$this->clock      = is_callable( $clock ) ? $clock : static function () {
			return time();
		};
	}

	/**
	 * Analyses one document by ID.
	 *
	 * @param int $document_id Document ID.
	 * @return string The status stored, or '' when the row was not waiting for analysis.
	 */
	public function analyse_document( $document_id ) {
		$row = $this->repository->get( absint( $document_id ) );
		return null === $row ? '' : $this->analyse_row( $row );
	}

	/**
	 * Analyses one document row that is waiting for analysis.
	 *
	 * The file path comes only from the attachment's _wp_attached_file (media rows) or from the
	 * path inside uploads that a link was mapped to (linked_local rows), and goes through
	 * Upload_Path again either way. outside_uploads and external rows are never read.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return string The status stored, or '' when nothing was done.
	 */
	public function analyse_row( array $row ) {
		if ( ! in_array( $row['scan_status'], self::WAITING, true ) ) {
			return '';
		}
		if ( 'media' === $row['source'] ) {
			$attachment_id = absint( $row['attachment_id'] );
			if ( 0 === $attachment_id ) {
				return '';
			}
			$relative = get_post_meta( $attachment_id, '_wp_attached_file', true );
		} elseif ( 'linked_local' === $row['source'] ) {
			$relative = (string) $row['file_rel_path'];
		} else {
			return '';
		}

		$located = Upload_Path::resolve( $relative );
		if ( null !== $located['reason'] ) {
			$map = array(
				'missing'           => array( 'missing', 'file_missing' ),
				'outside_uploads'   => array( 'outside_uploads', 'outside_uploads' ),
				'not_pdf_extension' => array( 'not_pdf', 'not_pdf_extension' ),
			);

			list( $status, $error ) = $map[ $located['reason'] ];
			return $this->store(
				$row,
				array(
					'status'  => $status,
					'error'   => $error,
					'quick'   => null,
					'columns' => array_merge(
						Signals::empty_columns(),
						array(
							'parse_ms'      => null,
							'parse_peak_mb' => null,
						)
					),
					'parsed'  => false,
				),
				null
			);
		}

		$path = $located['path'];
		try {
			$result = $this->analyser()->analyse(
				$path,
				function ( $quick ) use ( $row ) {
					return $this->claim( $row, $quick );
				}
			);
			if ( '' === $result['status'] ) {
				return '';
			}
			return $this->store( $row, $result, $path );
		} finally {
			$this->clear_marker( (int) $row['id'] );
		}
	}

	/**
	 * Claims a row just before its parse: `scanning`, one more attempt, the quick-scan facts
	 * (so a row whose parse stops the worker keeps them) and the marker for the shutdown handler.
	 *
	 * @param array<string, string|null> $row   Row as read before the claim.
	 * @param array<string, mixed>       $quick Quick_Scan facts.
	 * @return bool Whether the row was claimed.
	 */
	public function claim( array $row, array $quick ) {
		$id = (int) $row['id'];
		if ( ! $this->repository->claim( $id, $this->gmt() ) ) {
			return false;
		}
		$this->repository->save( $id, $this->quick_columns( $row, $quick ) );
		update_option( self::MARKER_OPTION, (string) $id, false );
		return true;
	}

	/**
	 * Ends the claims older than ten minutes: back to `queued` after a first stop, `failed`
	 * after the second.
	 *
	 * @return array{requeued: int, failed: int}
	 */
	public function recover_stale_claims() {
		$now = (int) call_user_func( $this->clock );
		return $this->repository->recover_stale(
			gmdate( 'Y-m-d H:i:s', $now - self::STALE_SECONDS ),
			self::MAX_ATTEMPTS,
			gmdate( 'Y-m-d H:i:s', $now ),
			SOFTGLAZE_PDFT_SIGNALS_VERSION
		);
	}

	/**
	 * Records that PHP stopped while the marked document was being parsed; for the shutdown
	 * handler. The row goes back to `queued` after its first stop and becomes `failed` after its
	 * second, with $reason as its code; the marker is cleared.
	 *
	 * @param string $reason Code stored in scan_error, such as `fatal`.
	 * @return string|null The new status, or null when no document was marked.
	 */
	public static function record_stop( $reason ) {
		$id = absint( get_option( self::MARKER_OPTION, 0 ) );
		if ( 0 === $id ) {
			return null;
		}
		delete_option( self::MARKER_OPTION );

		$repository = new Repository();
		$row        = $repository->get( $id );
		if ( null === $row || 'scanning' !== $row['scan_status'] ) {
			return null;
		}

		$failed = (int) $row['scan_attempts'] >= self::MAX_ATTEMPTS;
		$data   = array(
			'scan_status' => $failed ? 'failed' : 'queued',
			'scan_error'  => sanitize_key( $reason ),
			'claimed_gmt' => null,
		);
		if ( $failed ) {
			$data['scanned_gmt']     = current_time( 'mysql', true );
			$data['signals_version'] = SOFTGLAZE_PDFT_SIGNALS_VERSION;
		}
		// The suggestion is left to the suggest step of the run: this runs in a shutdown handler with little memory left.
		$repository->save( $id, $data );

		return $data['scan_status'];
	}

	/**
	 * Stores an outcome: the status and code, every signal column (NULL when not read), the
	 * quick-scan facts when the quick scan ran, and the bookkeeping columns.
	 *
	 * @param array<string, string|null> $row    Row as read before the analysis.
	 * @param array<string, mixed>       $result From Pdf_Analyser::analyse(), or a location failure.
	 * @param string|null                $path   The file read, or null when none was.
	 * @return string The status stored.
	 */
	private function store( array $row, array $result, $path ) {
		$id   = (int) $row['id'];
		$data = array_merge(
			$result['columns'],
			array(
				'scan_status'     => $result['status'],
				'scan_error'      => $result['error'],
				'scan_attempts'   => 0,
				'claimed_gmt'     => null,
				'scanned_gmt'     => $this->gmt(),
				'signals_version' => SOFTGLAZE_PDFT_SIGNALS_VERSION,
			)
		);
		if ( null === $result['quick'] ) {
			// Nothing was read: the facts recorded earlier (size, hash, version) stay as they were.
			unset( $data['pdf_version'], $data['is_encrypted'] );
		} elseif ( empty( $result['parsed'] ) ) {
			$data = array_merge( $data, $this->quick_columns( $row, $result['quick'], $path ) );
		}
		if ( null !== $path ) {
			clearstatcache( true, $path );
			$mtime = filemtime( $path );
			if ( false !== $mtime ) {
				$data['file_mtime'] = (int) $mtime;
			}
		}

		$this->repository->save( $id, $data );

		// A file read before whose bytes differ now was edited: the history says so, because editing can remove an exception (blueprint section 2.3).
		$new_key = null === $result['quick'] ? '' : self::content_key( $result['quick'], $path );
		if ( ! empty( $row['file_sha1'] ) && '' !== $new_key && $row['file_sha1'] !== $new_key ) {
			( new Log_Repository() )->add( $id, 'scan', (string) $row['file_sha1'], $new_key, 0 );
		}
		( new Suggestions() )->recompute( array( $id ) );

		/**
		 * Fires after an analysis attempt stored its outcome.
		 *
		 * @param int   $document_id Document ID.
		 * @param array $signals     The stored scan_status, scan_error and signal columns.
		 */
		do_action( 'softglaze_pdft_document_analysed', $id, $data );

		return (string) $result['status'];
	}

	/**
	 * The quick-scan facts as columns, with content_changed_gmt when the file's content key (see
	 * content_key()) differs from the one recorded before.
	 *
	 * @param array<string, string|null> $row   Row as read before the analysis.
	 * @param array<string, mixed>       $quick Quick_Scan facts.
	 * @param string|null                $path  The file looked at, or null when none was.
	 * @return array<string, mixed>
	 */
	private function quick_columns( array $row, array $quick, $path = null ) {
		$columns = array(
			'pdf_version'  => $quick['pdf_version'],
			'is_encrypted' => null === $quick['status'] ? (int) $quick['is_encrypted'] : null,
		);
		if ( null !== $quick['file_size'] ) {
			$columns['file_size'] = (int) $quick['file_size'];
		}
		$key = self::content_key( $quick, $path );
		if ( '' !== $key ) {
			$columns['file_sha1'] = $key;
			if ( ! empty( $row['file_sha1'] ) && $row['file_sha1'] !== $key ) {
				$columns['content_changed_gmt'] = $this->gmt();
			}
		}
		return $columns;
	}

	/**
	 * What change detection compares, stored in file_sha1: the file's SHA-1, or for a file over
	 * the size cap, which is never hashed (Quick_Scan), `s<size>m<modification time>`. So for such
	 * a file a new size or a new modification time counts as a change of content, the same signal
	 * that queues it again (Media_Discovery). The stamp is never 40 hexadecimal digits, so it cannot
	 * be taken for a SHA-1.
	 *
	 * @param array<string, mixed> $quick Quick_Scan facts.
	 * @param string|null          $path  The file looked at, or null when none was.
	 * @return string '' when neither is known.
	 */
	private static function content_key( array $quick, $path ) {
		if ( ! empty( $quick['file_sha1'] ) ) {
			return (string) $quick['file_sha1'];
		}
		if ( null === $quick['file_size'] || ! is_string( $path ) ) {
			return '';
		}
		clearstatcache( true, $path );
		$mtime = filemtime( $path );
		return false === $mtime ? '' : substr( 's' . (int) $quick['file_size'] . 'm' . (int) $mtime, 0, 40 );
	}

	/**
	 * Clears the marker when it still names this document.
	 *
	 * @param int $id Document ID.
	 * @return void
	 */
	private function clear_marker( $id ) {
		if ( absint( get_option( self::MARKER_OPTION, 0 ) ) === $id ) {
			delete_option( self::MARKER_OPTION );
		}
	}

	/**
	 * The analyser, created from the settings on first use.
	 *
	 * @return Pdf_Analyser
	 */
	private function analyser() {
		if ( null === $this->analyser ) {
			$this->analyser = Pdf_Analyser::from_settings();
		}
		return $this->analyser;
	}

	/**
	 * Current time as a MySQL datetime in UTC.
	 *
	 * @return string
	 */
	private function gmt() {
		return gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) );
	}
}
