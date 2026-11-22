<?php
/**
 * Confirmation forms of the Documents list's bulk actions.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Log_Repository;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Triage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The small form that each bulk action opens (blueprint section 11.3): the selected files, the
 * value staff choose, and for "Set decision" the confirmation of section 8.6 with a checkbox that
 * must be ticked. It works without JavaScript. Showing it changes nothing: the form posts to
 * admin-post.php, where the nonce, the capability and every value are checked.
 *
 * There is no form here, or anywhere, that records the plugin's suggestions as decisions.
 */
final class Bulk_Screen {

	/**
	 * File names listed; the rest are counted.
	 */
	const LIST_LIMIT = 50;

	/**
	 * Result keys the confirmation handler may send back here.
	 */
	const NOTICES = array( 'confirm_required', 'value_required', 'value_invalid', 'basis_required', 'note_required', 'note_too_long', 'assignee_invalid' );

	/**
	 * Prints the view.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		// Read-only view state: the kind and the IDs only choose which form and which files are shown; the form itself carries the nonce, and the handler checks everything again.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		$kind = isset( $_GET['bulk'] ) ? sanitize_key( wp_unslash( $_GET['bulk'] ) ) : '';
		$list = isset( $_GET['documents'] ) ? sanitize_text_field( wp_unslash( $_GET['documents'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$ids  = array_slice( array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $list ) ) ) ) ), 0, Actions::BULK_LIMIT );
		$view = Document_Query::view_args( Document_Query::from_request() );
		$rows = in_array( $kind, Actions::BULK_KINDS, true ) ? Document_Query::rows( $ids ) : array();
		$back = Menu::documents_url( $view );
		?>
		<div class="wrap softglaze-pdft-wrap softglaze-pdft-bulk">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'documents', false ); ?>
			<p class="softglaze-pdft-back"><a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel and go back to the documents list', 'foliosift-pdf-accessibility-scanner' ); ?></a></p>
			<?php if ( empty( $rows ) ) : ?>
				<div class="notice inline notice-info"><p><?php esc_html_e( 'No files are selected. Select files on the Documents list, then choose a bulk action.', 'foliosift-pdf-accessibility-scanner' ); ?></p></div>
			<?php else : ?>
				<?php $this->render_form( $kind, $rows, $view ); ?>
			<?php endif; ?>
			<?php Menu::render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * The form of one bulk action.
	 *
	 * @param string                                 $kind One of Actions::BULK_KINDS.
	 * @param array<int, array<string, string|null>> $rows Selected rows.
	 * @param array<string, string|int>              $view List view to return to.
	 * @return void
	 */
	private function render_form( $kind, array $rows, array $view ) {
		$count  = count( $rows );
		$titles = array(
			/* translators: %s: number of files. */
			'set_decision' => _n( 'Set the decision for %s file', 'Set the decision for %s files', $count, 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: number of files. */
			'set_status'   => _n( 'Set the status of %s file', 'Set the status of %s files', $count, 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: number of files. */
			'set_answers'  => _n( 'Set answers for %s file', 'Set answers for %s files', $count, 'foliosift-pdf-accessibility-scanner' ),
			/* translators: %s: number of files. */
			'assign'       => _n( 'Assign %s file', 'Assign %s files', $count, 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<section class="softglaze-pdft-card softglaze-pdft-bulk-form" aria-labelledby="softglaze-pdft-bulk-title">
			<h2 id="softglaze-pdft-bulk-title"><?php echo esc_html( sprintf( $titles[ $kind ], number_format_i18n( $count ) ) ); ?></h2>
			<?php self::render_notice(); ?>
			<?php self::render_files( $rows ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-softglaze-pdft-decision-form>
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::BULK_CONFIRM_ACTION ); ?>" />
				<input type="hidden" name="softglaze_pdft_bulk_kind" value="<?php echo esc_attr( $kind ); ?>" />
				<?php wp_nonce_field( Actions::bulk_confirm_nonce( $kind ), '_wpnonce', false ); ?>
				<?php foreach ( $rows as $row ) : ?>
					<input type="hidden" name="softglaze_pdft_ids[]" value="<?php echo esc_attr( (string) absint( $row['id'] ) ); ?>" />
				<?php endforeach; ?>
				<?php foreach ( $view as $name => $value ) : ?>
					<?php if ( in_array( $name, Document_Query::KEYS, true ) ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
					<?php endif; ?>
				<?php endforeach; ?>
				<?php
				switch ( $kind ) {
					case 'set_decision':
						self::decision_fields( $count );
						break;
					case 'set_status':
						self::status_fields();
						break;
					case 'set_answers':
						self::answer_fields();
						break;
					default:
						self::assign_fields();
				}
				?>
			</form>
		</section>
		<?php
	}

	/**
	 * The selected files, by name.
	 *
	 * @param array<int, array<string, string|null>> $rows Selected rows.
	 * @return void
	 */
	private static function render_files( array $rows ) {
		$shown = array_slice( $rows, 0, self::LIST_LIMIT );
		?>
		<h3><?php esc_html_e( 'Selected files', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
		<ul class="softglaze-pdft-bulk-files">
			<?php foreach ( $shown as $row ) : ?>
				<li><?php echo esc_html( Signal_Badges::file_name( $row ) ); ?> <span class="softglaze-pdft-note"><?php echo esc_html( Triage::decision_label( $row['triage'], $row['triage_basis'] ) ); ?></span></li>
			<?php endforeach; ?>
		</ul>
		<?php if ( count( $rows ) > count( $shown ) ) : ?>
			<p class="description">
				<?php
				$more = count( $rows ) - count( $shown );
				/* translators: %s: number of files. */
				echo esc_html( sprintf( _n( 'And %s more file.', 'And %s more files.', $more, 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( $more ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * "Set decision": the value staff choose, the basis, a note, and the confirmation.
	 *
	 * @param int $count Number of files.
	 * @return void
	 */
	private static function decision_fields( $count ) {
		Document_Screen::render_decision_fields( 'softglaze-pdft-bulk', '', '', false );
		?>
		<p class="softglaze-pdft-field">
			<label for="softglaze-pdft-bulk-note"><?php esc_html_e( 'Note for every selected file (required for another exception)', 'foliosift-pdf-accessibility-scanner' ); ?></label>
			<textarea id="softglaze-pdft-bulk-note" name="softglaze_pdft_note" rows="3" maxlength="<?php echo esc_attr( (string) Log_Repository::NOTE_MAX ); ?>" aria-describedby="softglaze-pdft-bulk-note-help"></textarea>
			<span id="softglaze-pdft-bulk-note-help" class="description"><?php esc_html_e( 'Do not put personal information about members of the public in notes.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
		</p>
		<div class="softglaze-pdft-confirm">
			<p id="softglaze-pdft-confirm-text">
				<strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of files. */
							_n( 'You are recording your organisation\'s decision for %s file. The plugin does not make this decision, and its suggestions are not legal advice. Continue?', 'You are recording your organisation\'s decision for %s files. The plugin does not make this decision, and its suggestions are not legal advice. Continue?', $count, 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( $count )
						)
					);
					?>
				</strong>
			</p>
			<p>
				<input type="checkbox" id="softglaze-pdft-confirm" name="softglaze_pdft_confirm" value="yes" required aria-describedby="softglaze-pdft-confirm-text" />
				<label for="softglaze-pdft-confirm"><?php esc_html_e( 'Yes, record this decision for the selected files', 'foliosift-pdf-accessibility-scanner' ); ?></label>
			</p>
		</div>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Record the decision', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
		<?php
	}

	/**
	 * "Set status".
	 *
	 * @return void
	 */
	private static function status_fields() {
		?>
		<p class="softglaze-pdft-field">
			<label for="softglaze-pdft-bulk-status"><?php esc_html_e( 'New status', 'foliosift-pdf-accessibility-scanner' ); ?></label>
			<select id="softglaze-pdft-bulk-status" name="softglaze_pdft_status" required>
				<option value=""><?php esc_html_e( 'Choose a status', 'foliosift-pdf-accessibility-scanner' ); ?></option>
				<?php foreach ( Triage::STATUSES as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>"><?php echo esc_html( Triage::status_label( $status ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Set the status', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
		<?php
	}

	/**
	 * "Set answers" for Q1-US, Q2 and Q3, each left as it is unless staff choose an answer.
	 *
	 * @return void
	 */
	private static function answer_fields() {
		$numbers = array(
			'q1_us' => 'Q1',
			'q2'    => 'Q2',
			'q3'    => 'Q3',
		);
		$choices = array(
			'keep'   => __( 'Leave as it is', 'foliosift-pdf-accessibility-scanner' ),
			'yes'    => Triage::answer_label( 'yes' ),
			'no'     => Triage::answer_label( 'no' ),
			'unsure' => Triage::answer_label( 'unsure' ),
			'none'   => Triage::answer_label( null ),
		);
		?>
		<p class="description"><?php esc_html_e( 'The answers are saved on every selected file, and their suggestions are worked out again.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		<?php foreach ( $numbers as $question => $number ) : ?>
			<fieldset class="softglaze-pdft-question softglaze-pdft-radio-group">
				<legend><span class="softglaze-pdft-question-number"><?php echo esc_html( $number ); ?></span> <?php echo esc_html( Rule_Profiles::question( $question ) ); ?></legend>
				<?php foreach ( $choices as $value => $label ) : ?>
					<?php $field = 'softglaze-pdft-bulk-' . str_replace( '_', '-', $question ) . '-' . $value; ?>
					<span class="softglaze-pdft-radio">
						<input type="radio" id="<?php echo esc_attr( $field ); ?>" name="<?php echo esc_attr( 'softglaze_pdft_' . $question ); ?>" value="<?php echo esc_attr( $value ); ?>"<?php checked( 'keep', $value ); ?> />
						<label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $label ); ?></label>
					</span>
				<?php endforeach; ?>
			</fieldset>
		<?php endforeach; ?>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save the answers', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
		<?php
	}

	/**
	 * "Assign": a person who can use Foliosift, or nobody.
	 *
	 * @return void
	 */
	private static function assign_fields() {
		?>
		<p class="softglaze-pdft-field">
			<label for="softglaze-pdft-bulk-assignee"><?php esc_html_e( 'Assign to', 'foliosift-pdf-accessibility-scanner' ); ?></label>
			<select id="softglaze-pdft-bulk-assignee" name="softglaze_pdft_assignee" aria-describedby="softglaze-pdft-bulk-assignee-help">
				<option value="0"><?php esc_html_e( 'Nobody', 'foliosift-pdf-accessibility-scanner' ); ?></option>
				<?php foreach ( Triage::assignable_users() as $user ) : ?>
					<option value="<?php echo esc_attr( (string) $user->ID ); ?>"><?php echo esc_html( $user->display_name ); ?></option>
				<?php endforeach; ?>
			</select>
			<span id="softglaze-pdft-bulk-assignee-help" class="description"><?php esc_html_e( 'People who can use Foliosift on this site.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
		</p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Assign', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
		<?php
	}

	/**
	 * Why the form came back, after its redirect.
	 *
	 * @return void
	 */
	private static function render_notice() {
		// Read-only view state: the key only chooses which sentence is shown after the redirect, so it carries no nonce; it is allow-listed below.
		$notice = isset( $_GET['softglaze_pdft_notice'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		if ( ! in_array( $notice, self::NOTICES, true ) ) {
			return;
		}
		$messages = array(
			'confirm_required' => __( 'Tick the confirmation to record the decision. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
			'value_required'   => __( 'Choose a value first. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
			'value_invalid'    => __( 'A value was not one of the choices. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
			'basis_required'   => __( 'Choose the basis for Probably exempt. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
			'note_required'    => __( 'Another exception needs a note that explains it. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
			'note_too_long'    => __( 'The note is longer than 2,000 characters. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
			'assignee_invalid' => __( 'Files can be assigned only to people who can use Foliosift. Nothing was changed.', 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<div class="notice inline notice-error">
			<p><?php echo esc_html( $messages[ $notice ] ); ?></p>
		</div>
		<?php
	}
}
