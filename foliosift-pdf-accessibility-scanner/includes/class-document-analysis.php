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
 * Locates, claims, analyses and stores one document row, and ends the claims of stopped workers.
 *
 * A file gets two attempts: a parse that stops PHP leaves its row `scanning`; the shutdown handler,
 * or a later tick once the claim is ten minutes old, requeues it once and then marks it `failed`.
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
	 * Attempts per file.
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
	 * The path comes only from the attachment's _wp_attached_file or a mapped local link, and is
	 * checked by Upload_Path again. outside_uploads and external rows are never read.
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
	 * Claims a row before its parse: `scanning`, one more attempt, the quick-scan facts and the marker.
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
	 * Ends claims older than ten minutes: `queued` after a first stop, `failed` after the second.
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
	 * Records, for the shutdown handler, that PHP stopped while the marked document was parsed.
	 *
	 * The row is requeued after its first stop and `failed` after its second; the marker is cleared.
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
		// No suggestion here: a shutdown handler has little memory left; the run's suggest step does it.
		$repository->save( $id, $data );

		return $data['scan_status'];
	}

	/**
	 * Stores an outcome: status and code, every signal column, the quick-scan facts and bookkeeping.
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
			// Nothing was read: the facts recorded earlier stay.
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

		// Logged because editing a file can remove an exception that applied to it.
		$new_key = null === $result['quick'] ? '' : self::content_key( $result['quick'], $path );
		if ( self::key_changed( $row['file_sha1'], $new_key ) ) {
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
	 * The quick-scan facts as columns, with content_changed_gmt when the content key changed.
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
			if ( self::key_changed( $row['file_sha1'], $key ) ) {
				$columns['content_changed_gmt'] = $this->gmt();
			}
		}
		return $columns;
	}

	/**
	 * Whether a new content key shows that the bytes changed. Only keys of the same kind compare:
	 * a changed size cap turns the SHA-1 of the same bytes into a size and time stamp, or back,
	 * so a change of kind only stores the new key.
	 *
	 * @param mixed  $stored Stored key.
	 * @param string $key    New key.
	 * @return bool
	 */
	private static function key_changed( $stored, $key ) {
		$stored = is_string( $stored ) ? $stored : '';
		$key    = (string) $key;
		if ( '' === $stored || '' === $key || self::is_sha1( $stored ) !== self::is_sha1( $key ) ) {
			return false;
		}
		return $stored !== $key;
	}

	/**
	 * Whether a content key is a SHA-1 rather than a size and time stamp.
	 *
	 * @param string $key Content key.
	 * @return bool
	 */
	private static function is_sha1( $key ) {
		return 1 === preg_match( '/^[0-9a-f]{40}$/', $key );
	}

	/**
	 * The change-detection key stored in file_sha1: the SHA-1, or `s<size>m<mtime>` for a file over
	 * the size cap, which is never hashed. The stamp can never be mistaken for a SHA-1.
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
