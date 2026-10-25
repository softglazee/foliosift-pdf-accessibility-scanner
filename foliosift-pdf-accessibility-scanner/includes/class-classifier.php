<?php
/**
 * Exception checklists, the primary suggestion, its hints and the priority score
 * (blueprint sections 8.3, 8.4 and 8.7).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns one document's facts and staff answers into a suggestion.
 *
 * The decision logic is pure: it reads only its arguments (the document row, its usage rows,
 * the profile settings, the site's time zone given to the constructor) and never reads an option,
 * runs a query or writes anything, so the same inputs always give the same suggestion. The
 * suggestion is advice to staff. Nothing here, or anywhere else, copies it into the staff
 * decision (`triage`, blueprint D14).
 *
 * TODO(Phase 5b): persist suggestion, suggestion_basis, suggestion_reasons and priority_score on
 * the document rows through a recompute step of the runner (no file is read again), run when the
 * profile settings, the answers, the usage rows or an analysis change (blueprint sections 8.6 and 15).
 */
final class Classifier {

	/**
	 * A condition that holds.
	 */
	const MET = 'met';

	/**
	 * A condition that does not hold.
	 */
	const NOT_MET = 'not_met';

	/**
	 * A condition the plugin cannot decide without an answer from staff.
	 */
	const UNKNOWN = 'unknown';

	/**
	 * Condition statuses.
	 */
	const STATUSES = array( self::MET, self::NOT_MET, self::UNKNOWN );

	/**
	 * Suggestions (section 8.4).
	 */
	const SUGGESTIONS = array( 'needs_profile', 'probably_exempt', 'archive_candidate', 'fix', 'needs_answers' );

	/**
	 * Bases of a probably_exempt suggestion.
	 */
	const BASES = array( 'preexisting_document', 'archived_content' );

	/**
	 * Suggestions that get a priority score (section 8.7).
	 */
	const PRIORITY_SUGGESTIONS = array( 'fix', 'needs_answers' );

	/**
	 * Conditions of the two checklists (section 8.3): B for 28 CFR 35.201(b), A for 35.201(a).
	 */
	const PREEXISTING = array( 'B1', 'B2', 'B3', 'B4' );

	/**
	 * Conditions of the archived web content checklist.
	 */
	const ARCHIVED = array( 'A1', 'A2', 'A3', 'A4' );

	/**
	 * Where a condition's status comes from.
	 */
	const SOURCES = array( 'file_type', 'upload_date', 'answer', 'first_seen', 'file_metadata', 'change_detection', 'usage' );

	/**
	 * Words that make a linking page look like a service (section 8.4 hints). Matched at the start
	 * of a word, so "information" or "platform" do not count as "form".
	 */
	const SERVICE_WORDS = array( 'apply', 'application', 'form', 'permit', 'licen', 'register', 'registration', 'enrol', 'enroll', 'benefit', 'request' );

	/**
	 * Highest priority score.
	 */
	const PRIORITY_CAP = 100;

	/**
	 * Lowest score of the High band.
	 */
	const BAND_HIGH = 60;

	/**
	 * Lowest score of the Medium band.
	 */
	const BAND_MEDIUM = 30;

	/**
	 * Points of each priority part (section 8.7).
	 */
	const POINTS = array(
		'used_on_active_pages' => 30,
		'per_active_page'      => 4,
		'active_pages_counted' => 5,
		'form_fields'          => 20,
		'no_text_layer'        => 15,
		'untagged'             => 10,
		'no_title'             => 5,
		'no_language'          => 5,
		'posted_after_cutoff'  => 10,
	);

	/**
	 * The site's time zone; cut-off dates begin at its midnight.
	 *
	 * @var \DateTimeZone
	 */
	private $timezone;

	/**
	 * Returns the current Unix time; only stamps the result.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Sets up a classifier.
	 *
	 * @param \DateTimeZone $timezone The site's time zone (wp_timezone() at the caller).
	 * @param callable|null $clock    Returns the current Unix time. Default time().
	 */
	public function __construct( \DateTimeZone $timezone, $clock = null ) {
		$this->timezone = $timezone;
		$this->clock    = is_callable( $clock ) ? $clock : 'time';
	}

	/**
	 * Evaluates one document.
	 *
	 * @param array<string, mixed>             $document      Document row (columns of softglaze_pdft_documents).
	 * @param array<int, array<string, mixed>> $usage_rows    Its usage rows (context, object_type,
	 *                                                         post_status, in_archive_area), each with
	 *                                                         the linking object's title and slug.
	 * @param mixed                            $profile       The rule_profile setting.
	 * @param mixed                            $custom_cutoff The custom_cutoff setting.
	 * @return array<string, mixed> profile, cutoff, cutoff_gmt, posted, checklists, suggestion,
	 *                              basis, reasons, reasons_code, hints, priority, evaluated_gmt.
	 */
	public function classify( array $document, array $usage_rows, $profile, $custom_cutoff = '' ) {
		$profile    = Rule_Profiles::exists( $profile ) ? $profile : '';
		$cutoff     = Rule_Profiles::cutoff_date( $profile, $custom_cutoff );
		$cutoff_gmt = null === $cutoff ? null : Rule_Profiles::cutoff_gmt( $cutoff, $this->timezone );
		$posted     = self::posted( $document );
		$links      = self::links( $usage_rows );

		if ( null === $cutoff_gmt ) {
			$checklists = array();
			$decision   = array(
				'suggestion' => 'needs_profile',
				'basis'      => null,
				'reasons'    => array( '' === $profile ? 'profile:not_set' : 'profile:no_cutoff' ),
			);
		} else {
			$checklists = array(
				'preexisting' => self::preexisting( $document, $posted, $cutoff_gmt ),
				'archived'    => self::archived( $document, $posted, $cutoff_gmt, $links ),
			);
			$decision   = self::suggest( $checklists );
		}

		// Hints and priority are worked out after the suggestion and are never fed back into it.
		$late     = null !== $cutoff_gmt && '' !== $posted['gmt'] && ! Rule_Profiles::is_before( $posted['gmt'], $cutoff_gmt );
		$priority = in_array( $decision['suggestion'], self::PRIORITY_SUGGESTIONS, true )
			? self::priority( $document, $late )
			: array(
				'score' => null,
				'raw'   => null,
				'band'  => null,
				'parts' => array(),
			);

		return array(
			'profile'       => $profile,
			'cutoff'        => $cutoff,
			'cutoff_gmt'    => $cutoff_gmt,
			'posted'        => $posted,
			'checklists'    => $checklists,
			'suggestion'    => $decision['suggestion'],
			'basis'         => $decision['basis'],
			'reasons'       => $decision['reasons'],
			'reasons_code'  => self::encode_reasons( $decision['reasons'] ),
			'hints'         => self::hints( $document, $links, $posted, $decision['suggestion'] ),
			'priority'      => $priority,
			'evaluated_gmt' => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) ),
		);
	}

	/**
	 * The primary suggestion from the two checklists alone (section 8.4).
	 *
	 * @param array<string, array<string, array<string, mixed>>> $checklists 'preexisting' (B1-B4) and 'archived' (A1-A4).
	 * @return array{suggestion: string, basis: string|null, reasons: string[]}
	 */
	public static function suggest( array $checklists ) {
		$status = array();
		$lists  = array(
			'preexisting' => self::PREEXISTING,
			'archived'    => self::ARCHIVED,
		);
		foreach ( $lists as $list => $ids ) {
			foreach ( $ids as $id ) {
				$value         = isset( $checklists[ $list ][ $id ]['status'] ) ? $checklists[ $list ][ $id ]['status'] : self::UNKNOWN;
				$status[ $id ] = in_array( $value, self::STATUSES, true ) ? $value : self::UNKNOWN;
			}
		}

		$all  = static function ( array $ids, $wanted ) use ( $status ) {
			foreach ( $ids as $id ) {
				if ( $wanted !== $status[ $id ] ) {
					return false;
				}
			}
			return true;
		};
		$pick = static function ( array $ids, $wanted ) use ( $status ) {
			$out = array();
			foreach ( $ids as $id ) {
				if ( $wanted === $status[ $id ] ) {
					$out[] = $id . ':' . $wanted;
				}
			}
			return $out;
		};

		if ( $all( self::PREEXISTING, self::MET ) ) {
			return array(
				'suggestion' => 'probably_exempt',
				'basis'      => 'preexisting_document',
				'reasons'    => $pick( self::PREEXISTING, self::MET ),
			);
		}
		if ( $all( self::ARCHIVED, self::MET ) ) {
			return array(
				'suggestion' => 'probably_exempt',
				'basis'      => 'archived_content',
				'reasons'    => $pick( self::ARCHIVED, self::MET ),
			);
		}
		if ( $all( array( 'A1', 'A2', 'A3' ), self::MET ) && self::NOT_MET === $status['A4'] ) {
			return array(
				'suggestion' => 'archive_candidate',
				'basis'      => null,
				'reasons'    => array( 'A1:met', 'A2:met', 'A3:met', 'A4:not_met' ),
			);
		}

		$b_fails = $pick( array( 'B2', 'B3', 'B4' ), self::NOT_MET );
		$a_fails = $pick( array( 'A1', 'A2', 'A3' ), self::NOT_MET );
		if ( array() !== $b_fails && array() !== $a_fails ) {
			return array(
				'suggestion' => 'fix',
				'basis'      => null,
				'reasons'    => array_merge( $b_fails, $a_fails ),
			);
		}

		return array(
			'suggestion' => 'needs_answers',
			'basis'      => null,
			'reasons'    => array_merge( $pick( self::PREEXISTING, self::UNKNOWN ), $pick( self::ARCHIVED, self::UNKNOWN ) ),
		);
	}

	/**
	 * The priority score of a document (section 8.7). No traffic data is used.
	 *
	 * Signal parts count only for an analysed file, as the signal filters of the list do; a
	 * partly tagged file and a partial text layer add nothing.
	 *
	 * @param array<string, mixed> $document                  Document row.
	 * @param bool                 $posted_on_or_after_cutoff Whether the posted date is on or after the cut-off.
	 * @return array{score: int, raw: int, band: string, parts: array<int, array{code: string, points: int}>}
	 */
	public static function priority( array $document, $posted_on_or_after_cutoff ) {
		$parts  = array();
		$active = isset( $document['usage_active'] ) ? max( 0, (int) $document['usage_active'] ) : 0;

		if ( $active > 0 ) {
			$parts[] = array(
				'code'   => 'used_on_active_pages',
				'points' => self::POINTS['used_on_active_pages'],
			);
			$parts[] = array(
				'code'   => 'active_pages',
				'points' => self::POINTS['per_active_page'] * min( $active, self::POINTS['active_pages_counted'] ),
			);
		}

		if ( 'analysed' === self::text( $document, 'scan_status' ) ) {
			$signals = array(
				'form_fields'   => '1' === self::text( $document, 'has_forms' ),
				'no_text_layer' => 'none' === self::text( $document, 'text_layer' ),
				'untagged'      => '0' === self::text( $document, 'is_tagged' ),
				'no_title'      => '' === self::text( $document, 'title' ),
				'no_language'   => '' === self::text( $document, 'lang' ),
			);
			foreach ( $signals as $code => $applies ) {
				if ( $applies ) {
					$parts[] = array(
						'code'   => $code,
						'points' => self::POINTS[ $code ],
					);
				}
			}
		}

		if ( $posted_on_or_after_cutoff ) {
			$parts[] = array(
				'code'   => 'posted_after_cutoff',
				'points' => self::POINTS['posted_after_cutoff'],
			);
		}

		$raw = 0;
		foreach ( $parts as $part ) {
			$raw += $part['points'];
		}
		$score = min( $raw, self::PRIORITY_CAP );

		return array(
			'score' => $score,
			'raw'   => $raw,
			'band'  => self::band( $score ),
			'parts' => $parts,
		);
	}

	/**
	 * The band of a score: High from 60, Medium from 30, Low below.
	 *
	 * @param int|null $score Score.
	 * @return string|null 'high', 'medium', 'low', or null without a score.
	 */
	public static function band( $score ) {
		if ( null === $score ) {
			return null;
		}
		if ( $score >= self::BAND_HIGH ) {
			return 'high';
		}
		return $score >= self::BAND_MEDIUM ? 'medium' : 'low';
	}

	/**
	 * The reasons as stored in suggestion_reasons (at most 8 conditions, so under 255 bytes).
	 *
	 * @param string[] $reasons Reasons from suggest().
	 * @return string
	 */
	public static function encode_reasons( array $reasons ) {
		return implode( ',', self::valid_reasons( $reasons ) );
	}

	/**
	 * Reads suggestion_reasons back; anything that is not a known reason is dropped.
	 *
	 * @param mixed $code Stored value.
	 * @return string[]
	 */
	public static function decode_reasons( $code ) {
		return is_string( $code ) && '' !== $code ? self::valid_reasons( explode( ',', $code ) ) : array();
	}

	/**
	 * The text of a condition (section 8.3).
	 *
	 * @param string $id Condition ID, B1 to B4 or A1 to A4.
	 * @return string
	 */
	public static function condition_label( $id ) {
		$labels = array(
			'B1' => __( 'It is a conventional electronic document (PDF)', 'foliosift-pdf-accessibility-scanner' ),
			'B2' => __( 'It was available on the site before the cut-off', 'foliosift-pdf-accessibility-scanner' ),
			'B3' => __( 'It is not currently used to apply for, gain access to, or participate in services', 'foliosift-pdf-accessibility-scanner' ),
			'B4' => __( 'It has not been changed since the cut-off (ADA.gov guidance)', 'foliosift-pdf-accessibility-scanner' ),
			'A1' => __( 'Created before the cut-off, or reproduces paper or physical media created before it', 'foliosift-pdf-accessibility-scanner' ),
			'A2' => __( 'Retained exclusively for reference, research, or recordkeeping', 'foliosift-pdf-accessibility-scanner' ),
			'A3' => __( 'Not altered or updated after the date of archiving', 'foliosift-pdf-accessibility-scanner' ),
			'A4' => __( 'Organised and stored in a dedicated area clearly identified as archived', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $id ) && isset( $labels[ $id ] ) ? $labels[ $id ] : '';
	}

	/**
	 * The text of a condition status.
	 *
	 * @param string $status met, not_met or unknown.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			self::MET     => __( 'Met', 'foliosift-pdf-accessibility-scanner' ),
			self::NOT_MET => __( 'Not met', 'foliosift-pdf-accessibility-scanner' ),
			self::UNKNOWN => __( 'Unknown', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $status ) && isset( $labels[ $status ] ) ? $labels[ $status ] : '';
	}

	/**
	 * Where a condition's status comes from, as the checklist names it.
	 *
	 * @param string $source One of SOURCES.
	 * @return string
	 */
	public static function source_label( $source ) {
		$labels = array(
			'file_type'        => __( 'from the file type', 'foliosift-pdf-accessibility-scanner' ),
			'upload_date'      => __( 'from the upload date', 'foliosift-pdf-accessibility-scanner' ),
			'answer'           => __( 'from your answer', 'foliosift-pdf-accessibility-scanner' ),
			'first_seen'       => __( 'from the date the plugin first found the file (uncertain)', 'foliosift-pdf-accessibility-scanner' ),
			'file_metadata'    => __( 'from file metadata', 'foliosift-pdf-accessibility-scanner' ),
			'change_detection' => __( 'from change detection', 'foliosift-pdf-accessibility-scanner' ),
			'usage'            => __( 'from where the file is linked', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $source ) && isset( $labels[ $source ] ) ? $labels[ $source ] : '';
	}

	/**
	 * The sentence of a hint (section 8.4). Plain text: the page title in it is escaped at output.
	 *
	 * @param array<string, string> $hint Hint from classify().
	 * @return string
	 */
	public static function hint_message( array $hint ) {
		switch ( isset( $hint['code'] ) ? (string) $hint['code'] : '' ) {
			case 'likely_in_use':
				return __( 'Likely in use: it has fillable form fields and is linked from a published page.', 'foliosift-pdf-accessibility-scanner' );
			case 'service_page':
				return sprintf(
					/* translators: %s: title of the page that links the file. */
					__( 'Linked from a page that looks like a service: %s.', 'foliosift-pdf-accessibility-scanner' ),
					isset( $hint['title'] ) ? (string) $hint['title'] : ''
				);
			case 'not_linked_active':
				return __( 'Not linked from any active page. You could also move it to your archive area or remove it from the site.', 'foliosift-pdf-accessibility-scanner' );
			case 'date_uncertain':
				return __( 'Posted date is uncertain. Set it on this screen.', 'foliosift-pdf-accessibility-scanner' );
		}
		return '';
	}

	/**
	 * The text of a priority part, for the list of parts that added up.
	 *
	 * @param string $code Part code.
	 * @return string
	 */
	public static function priority_part_label( $code ) {
		$labels = array(
			'used_on_active_pages' => __( 'Linked from a published page', 'foliosift-pdf-accessibility-scanner' ),
			'active_pages'         => __( 'Published pages that link it (4 points each, up to 5 pages)', 'foliosift-pdf-accessibility-scanner' ),
			'form_fields'          => __( 'Has fillable form fields', 'foliosift-pdf-accessibility-scanner' ),
			'no_text_layer'        => __( 'No text layer found', 'foliosift-pdf-accessibility-scanner' ),
			'untagged'             => __( 'No structure tags', 'foliosift-pdf-accessibility-scanner' ),
			'no_title'             => __( 'No title set', 'foliosift-pdf-accessibility-scanner' ),
			'no_language'          => __( 'No language set', 'foliosift-pdf-accessibility-scanner' ),
			'posted_after_cutoff'  => __( 'Posted on or after the cut-off', 'foliosift-pdf-accessibility-scanner' ),
		);
		return is_string( $code ) && isset( $labels[ $code ] ) ? $labels[ $code ] : '';
	}

	/**
	 * Checklist for 28 CFR 35.201(b), preexisting conventional electronic documents.
	 *
	 * @param array<string, mixed>               $document   Document row.
	 * @param array{gmt: string, source: string} $posted     Posted date from posted().
	 * @param string                             $cutoff_gmt Cut-off moment in UTC.
	 * @return array<string, array<string, mixed>>
	 */
	private static function preexisting( array $document, array $posted, $cutoff_gmt ) {
		$in_use   = self::answer( $document, 'answer_in_use' );
		$changed  = self::datetime( $document, 'content_changed_gmt' );
		$modified = self::datetime( $document, 'pdf_modified_gmt' );
		$first    = self::datetime( $document, 'first_seen_gmt' );

		if ( null !== $changed && ! Rule_Profiles::is_before( $changed, $cutoff_gmt ) ) {
			$b4 = self::condition( self::NOT_MET, 'change_detection' );
		} elseif ( null !== $modified && ! Rule_Profiles::is_before( $modified, $cutoff_gmt ) ) {
			$b4 = self::condition( self::NOT_MET, 'file_metadata' );
		} elseif ( null !== $first && Rule_Profiles::is_before( $first, $cutoff_gmt ) ) {
			// Watched since before the cut-off, and change detection has seen no change since.
			$b4 = self::condition( self::MET, 'change_detection' );
		} elseif ( null !== $modified ) {
			$b4 = self::condition( self::MET, 'file_metadata' );
		} else {
			$b4 = self::condition( self::UNKNOWN, 'change_detection' );
		}

		return array(
			'B1' => self::condition( self::MET, 'file_type' ),
			'B2' => self::posted_condition( self::before_status( $posted['gmt'], $cutoff_gmt ), $posted ),
			'B3' => self::condition( self::answer_status( $in_use, 'no', 'yes' ), 'answer', 'q1_us' ),
			'B4' => $b4,
		);
	}

	/**
	 * Checklist for 28 CFR 35.201(a) and the 35.104 definition of archived web content.
	 *
	 * @param array<string, mixed>               $document   Document row.
	 * @param array{gmt: string, source: string} $posted     Posted date from posted().
	 * @param string                             $cutoff_gmt Cut-off moment in UTC.
	 * @param array<int, array<string, mixed>>   $links      Usage rows that are links.
	 * @return array<string, array<string, mixed>>
	 */
	private static function archived( array $document, array $posted, $cutoff_gmt, array $links ) {
		$in_use    = self::answer( $document, 'answer_in_use' );
		$reference = self::answer( $document, 'answer_reference_only' );
		$unaltered = self::answer( $document, 'answer_unaltered' );
		$paper     = self::answer( $document, 'answer_paper_original' );
		$created   = self::datetime( $document, 'pdf_created_gmt' );
		$changed   = self::datetime( $document, 'content_changed_gmt' );
		$modified  = self::datetime( $document, 'pdf_modified_gmt' );

		// A1 is never unknown: without evidence it is not met, so new uploads go to "fix", not all to "needs answers".
		if ( self::MET === self::before_status( $posted['gmt'], $cutoff_gmt ) ) {
			$a1 = self::posted_condition( self::MET, $posted );
		} elseif ( null !== $created && Rule_Profiles::is_before( $created, $cutoff_gmt ) ) {
			$a1 = self::condition( self::MET, 'file_metadata' );
		} elseif ( 'yes' === $paper ) {
			$a1 = self::condition( self::MET, 'answer', 'q5' );
		} elseif ( 'no' === $paper ) {
			$a1 = self::condition( self::NOT_MET, 'answer', 'q5' );
		} else {
			$a1 = self::posted_condition( self::NOT_MET, $posted );
		}

		if ( 'yes' === $in_use ) {
			$a2 = self::condition( self::NOT_MET, 'answer', 'q1_us' );
		} else {
			$a2 = self::condition( self::answer_status( $reference, 'yes', 'no' ), 'answer', 'q2' );
		}

		// The archiving date is unknown to the plugin, so any change after the cut-off counts against A3.
		if ( 'no' === $unaltered ) {
			$a3 = self::condition( self::NOT_MET, 'answer', 'q3' );
		} elseif ( null !== $changed && ! Rule_Profiles::is_before( $changed, $cutoff_gmt ) ) {
			$a3 = self::condition( self::NOT_MET, 'change_detection' );
		} elseif ( null !== $modified && ! Rule_Profiles::is_before( $modified, $cutoff_gmt ) ) {
			$a3 = self::condition( self::NOT_MET, 'file_metadata' );
		} elseif ( 'yes' === $unaltered ) {
			$a3 = self::condition( self::MET, 'answer', 'q3' );
		} else {
			$a3 = self::condition( self::UNKNOWN, 'answer', 'q3' );
		}

		// A file linked from nowhere is not "in" an archive area.
		$archive_only = array() !== $links;
		foreach ( $links as $link ) {
			if ( 1 !== (int) ( isset( $link['in_archive_area'] ) ? $link['in_archive_area'] : 0 ) ) {
				$archive_only = false;
			}
		}
		$active = isset( $document['usage_active'] ) ? (int) $document['usage_active'] : 0;
		$a4     = self::condition( $archive_only && 0 === $active ? self::MET : self::NOT_MET, 'usage' );

		return array(
			'A1' => $a1,
			'A2' => $a2,
			'A3' => $a3,
			'A4' => $a4,
		);
	}

	/**
	 * The hints of section 8.4, in the order the blueprint lists them.
	 *
	 * @param array<string, mixed>               $document   Document row.
	 * @param array<int, array<string, mixed>>   $links      Usage rows that are links.
	 * @param array{gmt: string, source: string} $posted     Posted date.
	 * @param string                             $suggestion The suggestion already made.
	 * @return array<int, array<string, string>>
	 */
	private static function hints( array $document, array $links, array $posted, $suggestion ) {
		$hints  = array();
		$active = isset( $document['usage_active'] ) ? (int) $document['usage_active'] : 0;

		if ( '1' === self::text( $document, 'has_forms' ) && $active > 0 && null === self::answer( $document, 'answer_in_use' ) ) {
			$hints[] = array( 'code' => 'likely_in_use' );
		}

		$pattern = '/(?<![\p{L}\p{N}])(?:' . implode( '|', self::SERVICE_WORDS ) . ')/iu';
		foreach ( $links as $link ) {
			$title = isset( $link['title'] ) && is_scalar( $link['title'] ) ? trim( (string) $link['title'] ) : '';
			$slug  = isset( $link['slug'] ) && is_scalar( $link['slug'] ) ? (string) $link['slug'] : '';
			if ( 1 === preg_match( $pattern, $title ) || 1 === preg_match( $pattern, $slug ) ) {
				$hints[] = array(
					'code'  => 'service_page',
					'title' => '' !== $title ? $title : $slug,
				);
				break;
			}
		}

		if ( 'probably_exempt' === $suggestion && 0 === $active && 'yes' === self::answer( $document, 'answer_reference_only' ) ) {
			$hints[] = array( 'code' => 'not_linked_active' );
		}

		if ( 'first_seen' === $posted['source'] ) {
			$hints[] = array( 'code' => 'date_uncertain' );
		}

		return $hints;
	}

	/**
	 * The posted date and where it comes from (Document_Query::posted(), the date the list shows),
	 * with an invalid stored value read as no date.
	 *
	 * @param array<string, mixed> $document Document row.
	 * @return array{gmt: string, source: string} source 'override', 'upload' or 'first_seen'.
	 */
	private static function posted( array $document ) {
		$row    = array();
		$fields = array( 'posted_override_gmt', 'uploaded_gmt', 'first_seen_gmt' );
		foreach ( $fields as $key ) {
			$row[ $key ] = self::datetime( $document, $key );
		}
		$posted = Document_Query::posted( $row );
		return array(
			'gmt'    => Rule_Profiles::is_datetime( $posted['gmt'] ) ? $posted['gmt'] : '',
			'source' => $posted['source'],
		);
	}

	/**
	 * The usage rows that are links. Being an attachment's parent (context attached) is a relation,
	 * not a link, as for usage_active (Phase 3).
	 *
	 * @param array<int, mixed> $usage_rows Usage rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function links( array $usage_rows ) {
		$links = array();
		foreach ( $usage_rows as $row ) {
			if ( is_array( $row ) && ( ! isset( $row['context'] ) || 'attached' !== $row['context'] ) ) {
				$links[] = $row;
			}
		}
		return $links;
	}

	/**
	 * A condition built from the posted date, naming where that date comes from.
	 *
	 * @param string                             $status Status.
	 * @param array{gmt: string, source: string} $posted Posted date.
	 * @return array<string, mixed>
	 */
	private static function posted_condition( $status, array $posted ) {
		switch ( $posted['source'] ) {
			case 'override':
				return self::condition( $status, 'answer', 'q4' );
			case 'upload':
				return self::condition( $status, 'upload_date' );
		}
		return self::condition( $status, 'first_seen', null, true );
	}

	/**
	 * One condition result.
	 *
	 * @param string      $status    met, not_met or unknown.
	 * @param string      $source    One of SOURCES.
	 * @param string|null $question  The staff question it comes from.
	 * @param bool        $uncertain Whether the date behind it is only the first-seen date.
	 * @return array{status: string, source: string, question: string|null, uncertain: bool}
	 */
	private static function condition( $status, $source, $question = null, $uncertain = false ) {
		return array(
			'status'    => $status,
			'source'    => $source,
			'question'  => $question,
			'uncertain' => $uncertain,
		);
	}

	/**
	 * Status of a date against the cut-off: met before it, not met on or after it, unknown without a date.
	 *
	 * @param string $gmt        Y-m-d H:i:s in UTC, or ''.
	 * @param string $cutoff_gmt Cut-off moment.
	 * @return string
	 */
	private static function before_status( $gmt, $cutoff_gmt ) {
		if ( '' === $gmt ) {
			return self::UNKNOWN;
		}
		return Rule_Profiles::is_before( $gmt, $cutoff_gmt ) ? self::MET : self::NOT_MET;
	}

	/**
	 * Status from an answer: met for one answer, not met for another, unknown otherwise.
	 *
	 * @param string|null $answer   yes, no, unsure or null.
	 * @param string      $meets    The answer that meets the condition.
	 * @param string      $fails    The answer that fails it.
	 * @return string
	 */
	private static function answer_status( $answer, $meets, $fails ) {
		if ( $meets === $answer ) {
			return self::MET;
		}
		return $fails === $answer ? self::NOT_MET : self::UNKNOWN;
	}

	/**
	 * A staff answer, or null when unanswered or not an allowed value.
	 *
	 * @param array<string, mixed> $document Document row.
	 * @param string               $key      Column.
	 * @return string|null
	 */
	private static function answer( array $document, $key ) {
		$value = isset( $document[ $key ] ) ? $document[ $key ] : null;
		return is_string( $value ) && in_array( $value, Rule_Profiles::ANSWERS, true ) ? $value : null;
	}

	/**
	 * A stored UTC datetime, or null when missing or invalid.
	 *
	 * @param array<string, mixed> $document Document row.
	 * @param string               $key      Column.
	 * @return string|null
	 */
	private static function datetime( array $document, $key ) {
		$value = isset( $document[ $key ] ) ? $document[ $key ] : null;
		return Rule_Profiles::is_datetime( $value ) ? $value : null;
	}

	/**
	 * A column as a string ('' for NULL or a missing key).
	 *
	 * @param array<string, mixed> $document Document row.
	 * @param string               $key      Column.
	 * @return string
	 */
	private static function text( array $document, $key ) {
		return isset( $document[ $key ] ) && is_scalar( $document[ $key ] ) ? (string) $document[ $key ] : '';
	}

	/**
	 * Keeps the reasons that have a known form.
	 *
	 * @param array<int, mixed> $reasons Candidate reasons.
	 * @return string[]
	 */
	private static function valid_reasons( array $reasons ) {
		$valid = array();
		foreach ( $reasons as $reason ) {
			if ( is_string( $reason ) && 1 === preg_match( '/^(?:[AB][1-4]:(?:met|not_met|unknown)|profile:(?:not_set|no_cutoff))\z/', $reason ) ) {
				$valid[] = $reason;
			}
		}
		return $valid;
	}
}
