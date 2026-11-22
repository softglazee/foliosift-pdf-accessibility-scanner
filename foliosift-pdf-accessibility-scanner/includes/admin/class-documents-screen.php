<?php
/**
 * Documents tab of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Classifier;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Requirements;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Triage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The filter form, the list and the bulk form (blueprint section 11.3).
 *
 * Three forms, because forms cannot nest: the filter form (GET, so a new filter starts at page
 * one), the list form around the table (GET: sort links and the page number keep the view),
 * and the bulk form (POST to admin-post.php with its nonce), which the row checkboxes and the
 * bulk-action controls join through their form attribute.
 */
final class Documents_Screen {

	/**
	 * User option of the rows-per-page Screen Option (blueprint section 10.3).
	 */
	const PER_PAGE_OPTION = 'softglaze_pdft_per_page';

	/**
	 * Result keys the bulk handler may pass back in softglaze_pdft_notice.
	 */
	const NOTICES = array( 'reanalyse_started', 'reanalyse_running', 'reanalyse_paused', 'reanalyse_off', 'reanalyse_none', 'bulk_choose', 'bulk_no_items', 'bulk_decision_done', 'bulk_status_done', 'bulk_answers_done', 'bulk_assign_done' );

	/**
	 * The list, created on load-{hook} so that its columns are known to Screen Options.
	 *
	 * @var Documents_List_Table|null
	 */
	private $table = null;

	/**
	 * Filter of set_screen_option_softglaze_pdft_per_page: a whole number from 1 to the
	 * maximum is saved; anything else is not saved.
	 *
	 * @param mixed  $screen_option Value to save, false to skip.
	 * @param string $option        Option name.
	 * @param mixed  $value         Value entered.
	 * @return mixed
	 */
	public static function save_per_page( $screen_option, $option, $value ) {
		if ( self::PER_PAGE_OPTION !== $option ) {
			return $screen_option;
		}
		if ( ! is_scalar( $value ) || 1 !== preg_match( '/^\d{1,4}$/', trim( (string) $value ) ) ) {
			return false;
		}
		$value = (int) $value;
		return $value >= 1 && $value <= Document_Query::MAX_PER_PAGE ? $value : false;
	}

	/**
	 * Runs on load-{hook} for this tab: the per-page Screen Option, the screen-reader headings
	 * and the list.
	 *
	 * @return void
	 */
	public function load() {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'PDF files per page', 'foliosift-pdf-accessibility-scanner' ),
				'default' => Document_Query::PER_PAGE,
				'option'  => self::PER_PAGE_OPTION,
			)
		);

		$screen = get_current_screen();
		if ( $screen ) {
			$screen->set_screen_reader_content(
				array(
					'heading_pagination' => __( 'PDF files list navigation', 'foliosift-pdf-accessibility-scanner' ),
					'heading_list'       => __( 'PDF files list', 'foliosift-pdf-accessibility-scanner' ),
				)
			);
		}

		$this->table = new Documents_List_Table( array( 'screen' => $screen ) );
	}

	/**
	 * Prints the tab.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}
		if ( null === $this->table ) {
			$this->load();
		}

		$this->table->prepare_items();
		$args = $this->table->query()->args();
		$view = Document_Query::view_args( $args );
		?>
		<div class="wrap softglaze-pdft-wrap softglaze-pdft-wide">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'documents' ); ?>
			<?php $this->render_notice(); ?>
			<?php $this->render_filters( $args ); ?>

			<form id="<?php echo esc_attr( Documents_List_Table::BULK_FORM ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::BULK_ACTION ); ?>" />
				<?php wp_nonce_field( Actions::BULK_NONCE, '_wpnonce', false ); ?>
				<?php self::hidden_fields( $view ); ?>
			</form>

			<form method="get" action="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" class="softglaze-pdft-list-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>" />
				<input type="hidden" name="tab" value="documents" />
				<?php self::hidden_fields( array_diff_key( $view, array( 'paged' => true ) ) ); ?>
				<?php $this->table->display(); ?>
			</form>

			<?php Menu::render_signal_note(); ?>
			<?php Menu::render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * The list filters that choose one value from a list, in the order the filter form shows
	 * them, with their labels; the cut-off filter only while a rule profile with a cut-off is set.
	 * The Export tab names the filters of an export with the same words.
	 *
	 * @return array<string, array{label: string, any: string, options: array<string, string>}>
	 */
	public static function filter_choices() {
		$signals = array(
			'untagged'       => __( 'Untagged', 'foliosift-pdf-accessibility-scanner' ),
			'partly_tagged'  => __( 'Partly tagged', 'foliosift-pdf-accessibility-scanner' ),
			'tagged'         => __( 'Structure tags present and marked as tagged', 'foliosift-pdf-accessibility-scanner' ),
			'no_title'       => __( 'Title missing', 'foliosift-pdf-accessibility-scanner' ),
			'no_language'    => __( 'Language missing', 'foliosift-pdf-accessibility-scanner' ),
			'no_text'        => __( 'No text layer found', 'foliosift-pdf-accessibility-scanner' ),
			'partial_text'   => __( 'Text layer on some pages only', 'foliosift-pdf-accessibility-scanner' ),
			'likely_scanned' => __( 'Likely scanned', 'foliosift-pdf-accessibility-scanner' ),
			'forms'          => __( 'Has form fields', 'foliosift-pdf-accessibility-scanner' ),
			'encrypted'      => __( 'Encrypted', 'foliosift-pdf-accessibility-scanner' ),
			'not_read'       => __( 'Not read (damaged, too large, not a PDF)', 'foliosift-pdf-accessibility-scanner' ),
		);
		$sources = array();
		foreach ( Scan_Status::SOURCES as $source ) {
			$sources[ $source ] = Scan_Status::source_label( $source );
		}
		$statuses = array();
		foreach ( Document_Query::SCAN_STATUSES as $status ) {
			$statuses[ $status ] = Scan_Status::status_label( $status );
		}
		$used        = array(
			'active'        => __( 'Used on published pages', 'foliosift-pdf-accessibility-scanner' ),
			'inactive_only' => __( 'Linked only from drafts, private pages, the archive area or inactive widgets', 'foliosift-pdf-accessibility-scanner' ),
			'none'          => __( 'No link to it found on this site', 'foliosift-pdf-accessibility-scanner' ),
		);
		$suggestions = array();
		foreach ( Classifier::SUGGESTIONS as $suggestion ) {
			$suggestions[ $suggestion ] = Triage::suggestion_label( $suggestion );
		}
		$suggestions['none'] = Triage::suggestion_label( null );
		$decisions           = array();
		foreach ( Triage::DECISIONS as $decision ) {
			$decisions[ $decision ] = Triage::decision_label( $decision );
		}
		$workflow = array();
		foreach ( Triage::STATUSES as $status ) {
			$workflow[ $status ] = Triage::status_label( $status );
		}
		$assignees = array( 'none' => __( 'Nobody', 'foliosift-pdf-accessibility-scanner' ) );
		foreach ( Triage::assignable_users() as $user ) {
			$assignees[ (string) $user->ID ] = (string) $user->display_name;
		}

		$choices = array(
			'signal'      => array(
				'label'   => __( 'Signal', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Any signal', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $signals,
			),
			'used'        => array(
				'label'   => __( 'Where it is used', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Anywhere or nowhere', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $used,
			),
			'source'      => array(
				'label'   => __( 'Where the file is', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Any place', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $sources,
			),
			'scan_status' => array(
				'label'   => __( 'Analysis status', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Any status', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $statuses,
			),
			'suggestion'  => array(
				'label'   => __( 'Suggestion', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Any suggestion', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $suggestions,
			),
			'decision'    => array(
				'label'   => __( 'Decision', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Any decision', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $decisions,
			),
			'workflow'    => array(
				'label'   => __( 'Status', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Any status', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $workflow,
			),
			'assignee'    => array(
				'label'   => __( 'Assigned to', 'foliosift-pdf-accessibility-scanner' ),
				'any'     => __( 'Anyone or nobody', 'foliosift-pdf-accessibility-scanner' ),
				'options' => $assignees,
			),
		);

		$cutoff = Document_Query::cutoff_gmt();
		if ( '' !== $cutoff ) {
			$choices['cutoff'] = array(
				/* translators: %s: cut-off date of the rule profile. */
				'label'   => sprintf( __( 'Posted before or after %s', 'foliosift-pdf-accessibility-scanner' ), Signal_Badges::date_text( $cutoff ) ),
				'any'     => __( 'Any date', 'foliosift-pdf-accessibility-scanner' ),
				'options' => array(
					'before' => __( 'Before the cut-off', 'foliosift-pdf-accessibility-scanner' ),
					'after'  => __( 'On or after the cut-off', 'foliosift-pdf-accessibility-scanner' ),
				),
			);
		}

		return $choices;
	}

	/**
	 * The filter form: search and every filter, each with a visible label.
	 *
	 * @param array<string, mixed> $args Sanitized view state.
	 * @return void
	 */
	private function render_filters( array $args ) {
		$keep = array_intersect_key( Document_Query::view_args( $args ), array_flip( array( 'orderby', 'order' ) ) );
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" class="softglaze-pdft-filters" role="search" aria-labelledby="softglaze-pdft-filters-title">
			<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>" />
			<input type="hidden" name="tab" value="documents" />
			<?php self::hidden_fields( $keep ); ?>
			<h2 id="softglaze-pdft-filters-title"><?php esc_html_e( 'Find files', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<div class="softglaze-pdft-filter-fields">
				<p class="softglaze-pdft-filter softglaze-pdft-filter-search">
					<label for="softglaze-pdft-search"><?php esc_html_e( 'File name or title', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<input type="search" id="softglaze-pdft-search" name="s" value="<?php echo esc_attr( $args['s'] ); ?>" maxlength="<?php echo esc_attr( (string) Document_Query::SEARCH_LENGTH ); ?>" />
				</p>
				<?php
				foreach ( self::filter_choices() as $name => $choice ) {
					self::select( $name, $choice['label'], $choice['any'], $choice['options'], $args[ $name ] );
				}
				?>
				<p class="softglaze-pdft-filter softglaze-pdft-filter-check">
					<input type="checkbox" id="softglaze-pdft-filter-differs" name="differs" value="yes"<?php checked( 'yes', $args['differs'] ); ?> />
					<label for="softglaze-pdft-filter-differs"><?php esc_html_e( 'Decision differs from suggestion', 'foliosift-pdf-accessibility-scanner' ); ?></label>
				</p>
				<p class="softglaze-pdft-filter">
					<label for="softglaze-pdft-posted-from"><?php esc_html_e( 'Posted from', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<input type="date" id="softglaze-pdft-posted-from" name="posted_from" value="<?php echo esc_attr( $args['posted_from'] ); ?>" min="1990-01-01" max="2100-12-31" />
				</p>
				<p class="softglaze-pdft-filter">
					<label for="softglaze-pdft-posted-to"><?php esc_html_e( 'Posted to', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<input type="date" id="softglaze-pdft-posted-to" name="posted_to" value="<?php echo esc_attr( $args['posted_to'] ); ?>" min="1990-01-01" max="2100-12-31" />
				</p>
			</div>
			<p class="softglaze-pdft-filter-actions">
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'foliosift-pdf-accessibility-scanner' ); ?></button>
				<?php if ( $this->table->query()->is_filtered() ) : ?>
					<a class="button-link softglaze-pdft-clear" href="<?php echo esc_url( Menu::documents_url( $keep ) ); ?>"><?php esc_html_e( 'Clear filters', 'foliosift-pdf-accessibility-scanner' ); ?></a>
				<?php endif; ?>
				<span class="softglaze-pdft-count">
					<?php
					$info = $this->table->page_info();
					echo esc_html(
						sprintf(
							/* translators: %s: number of files. */
							_n( '%s file in this view.', '%s files in this view.', $info['total'], 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( $info['total'] )
						)
					);
					?>
				</span>
				<a class="softglaze-pdft-export-link" href="<?php echo esc_url( Menu::tab_url( 'export', Csv_Exporter::filter_args( $args ) ) ); ?>"><?php esc_html_e( 'Export this view as CSV', 'foliosift-pdf-accessibility-scanner' ); ?></a>
			</p>
			<p class="description"><?php esc_html_e( 'The posted date is the upload date of a Media Library file, or the date Foliosift first found a linked file.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</form>
		<?php
	}

	/**
	 * One labelled filter select.
	 *
	 * @param string                $name    Field name.
	 * @param string                $label   Visible label.
	 * @param string                $any     Text of the "no filter" option.
	 * @param array<string, string> $options Value => label.
	 * @param string                $current Selected value.
	 * @return void
	 */
	private static function select( $name, $label, $any, array $options, $current ) {
		$id = 'softglaze-pdft-filter-' . str_replace( '_', '-', $name );
		?>
		<p class="softglaze-pdft-filter">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
				<option value=""><?php echo esc_html( $any ); ?></option>
				<?php foreach ( $options as $value => $text ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $current, $value ); ?>><?php echo esc_html( $text ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}

	/**
	 * Hidden inputs for view-state values.
	 *
	 * @param array<string, string|int> $values Allow-listed values.
	 * @return void
	 */
	private static function hidden_fields( array $values ) {
		foreach ( $values as $name => $value ) {
			if ( ! in_array( $name, Document_Query::KEYS, true ) ) {
				continue;
			}
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
	}

	/**
	 * The result of the bulk action, after its redirect.
	 *
	 * @return void
	 */
	private function render_notice() {
		// Read-only view state: these keys only choose which sentence is shown after the redirect, so they carry no nonce; the key is allow-listed and the numbers are absint.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		$notice  = isset( $_GET['softglaze_pdft_notice'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_notice'] ) ) : '';
		$count   = isset( $_GET['softglaze_pdft_count'] ) ? min( 1000, absint( wp_unslash( $_GET['softglaze_pdft_count'] ) ) ) : 0;
		$skipped = isset( $_GET['softglaze_pdft_skipped'] ) ? min( 1000, absint( wp_unslash( $_GET['softglaze_pdft_skipped'] ) ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $notice, self::NOTICES, true ) ) {
			return;
		}

		if ( 0 === strpos( $notice, 'bulk_' ) && '_done' === substr( $notice, -5 ) ) {
			$this->render_bulk_done( $notice, $count, $skipped );
			return;
		}

		$waiting = sprintf(
			/* translators: %s: number of files. */
			_n( '%s file is waiting to be read again.', '%s files are waiting to be read again.', $count, 'foliosift-pdf-accessibility-scanner' ),
			number_format_i18n( $count )
		);
		switch ( $notice ) {
			case 'reanalyse_started':
				$message = $waiting . ' ' . _n( 'It is read in the background, and this list shows its new signals when it is done.', 'They are read in the background, and this list shows the new signals when they are done.', $count, 'foliosift-pdf-accessibility-scanner' );
				break;
			case 'reanalyse_running':
				$message = $waiting . ' ' . _n( 'The scan in progress reads it before it finishes.', 'The scan in progress reads them before it finishes.', $count, 'foliosift-pdf-accessibility-scanner' );
				break;
			case 'reanalyse_paused':
				$message = $waiting . ' ' . _n( 'The scan is paused; resume it on the Overview tab to read it.', 'The scan is paused; resume it on the Overview tab to read them.', $count, 'foliosift-pdf-accessibility-scanner' );
				break;
			case 'reanalyse_off':
				$message = $waiting . ' ' . Requirements::analysis_message();
				break;
			case 'reanalyse_none':
				$message = __( 'None of the selected files can be read on this server, so nothing was changed.', 'foliosift-pdf-accessibility-scanner' );
				break;
			case 'bulk_choose':
				$message = __( 'Choose a bulk action, then select Apply.', 'foliosift-pdf-accessibility-scanner' );
				break;
			default:
				$message = __( 'Select at least one file, then choose the bulk action.', 'foliosift-pdf-accessibility-scanner' );
		}
		if ( $skipped > 0 && 0 === strpos( $notice, 'reanalyse' ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of files. */
				_n( '%s selected file was left as it is: it is on another website, outside the uploads folder, missing, or being read right now.', '%s selected files were left as they are: they are on another website, outside the uploads folder, missing, or being read right now.', $skipped, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $skipped )
			);
		}
		$success = in_array( $notice, array( 'reanalyse_started', 'reanalyse_running' ), true );
		?>
		<div class="notice inline <?php echo esc_attr( $success ? 'notice-success' : 'notice-info' ); ?>">
			<p><?php echo esc_html( $message ); ?></p>
		</div>
		<?php
	}

	/**
	 * The result of a bulk action that recorded a staff choice.
	 *
	 * @param string $notice  bulk_decision_done, bulk_status_done, bulk_answers_done or bulk_assign_done.
	 * @param int    $count   Files changed.
	 * @param int    $skipped Files that already had the value.
	 * @return void
	 */
	private function render_bulk_done( $notice, $count, $skipped ) {
		$done    = array(
			/* translators: %s: number of files. */
			'bulk_decision_done' => _n( 'Your decision was recorded for %s file.', 'Your decision was recorded for %s files.', $count, 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: number of files. */
			'bulk_status_done'   => _n( 'The status was set on %s file.', 'The status was set on %s files.', $count, 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: number of files. */
			'bulk_answers_done'  => _n( 'The answers were saved on %s file, and its suggestion was worked out again.', 'The answers were saved on %s files, and their suggestions were worked out again.', $count, 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: number of files. */
			'bulk_assign_done'   => _n( '%s file was assigned.', '%s files were assigned.', $count, 'foliosift-pdf-accessibility-scanner' ),
		);
		$message = sprintf( $done[ $notice ], number_format_i18n( $count ) );
		if ( $skipped > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of files. */
				_n( '%s selected file already had this value and was left as it is.', '%s selected files already had this value and were left as they are.', $skipped, 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( $skipped )
			);
		}
		$message .= ' ' . __( 'Each change is recorded in the file\'s history.', 'foliosift-pdf-accessibility-scanner' );
		?>
		<div class="notice inline notice-success">
			<p><?php echo esc_html( $message ); ?></p>
		</div>
		<?php
	}
}
