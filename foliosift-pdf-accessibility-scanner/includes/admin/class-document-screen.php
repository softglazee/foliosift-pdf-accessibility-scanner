<?php
/**
 * Document detail view of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Classifier;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Log_Repository;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Rule_Profiles;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Suggestions;
use SoftGlaze\PdfTriage\Triage;
use SoftGlaze\PdfTriage\Usage_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One document: its facts, each signal with what it means and how to improve it, where it is
 * used, the two exception checklists with the staff questions, the suggestion, the decision and
 * status form, and the notes and history (blueprint section 11.4).
 *
 * Every block of quoted rule text and every checklist starts with "Quoted for information. Not
 * legal advice." (section 2.5). The suggestion is shown as advice; the decision form shows what
 * staff recorded, and the "Record this suggestion as our decision" control only fills that form.
 */
final class Document_Screen {

	/**
	 * History rows shown.
	 */
	const HISTORY_LIMIT = 200;

	/**
	 * Result keys of the detail view's handlers, by the section that shows them.
	 */
	const NOTICES = array(
		'questions' => array( 'answers_saved', 'answers_unchanged', 'answers_invalid', 'posted_invalid' ),
		'decision'  => array( 'decision_saved', 'decision_unchanged', 'decision_invalid', 'basis_required', 'note_required', 'decision_note_too_long', 'assignee_invalid' ),
		'history'   => array( 'note_added', 'note_empty', 'note_too_long' ),
	);

	/**
	 * Usage rows shown; the rest are counted.
	 */
	const USAGE_LIMIT = 200;

	/**
	 * W3C techniques, linked only (never requested by the plugin).
	 */
	const TECHNIQUES = array(
		'PDF7'  => 'https://www.w3.org/WAI/WCAG21/Techniques/pdf/PDF7',
		'PDF9'  => 'https://www.w3.org/WAI/WCAG21/Techniques/pdf/PDF9',
		'PDF12' => 'https://www.w3.org/WAI/WCAG21/Techniques/pdf/PDF12',
		'PDF16' => 'https://www.w3.org/WAI/WCAG21/Techniques/pdf/PDF16',
		'PDF18' => 'https://www.w3.org/WAI/WCAG21/Techniques/pdf/PDF18',
	);

	/**
	 * Prints the view.
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	public function render( $document_id ) {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		$row = ( new Repository() )->get( absint( $document_id ) );
		?>
		<div class="wrap softglaze-pdft-wrap softglaze-pdft-document">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'documents', false ); ?>
			<p class="softglaze-pdft-back"><a href="<?php echo esc_url( Menu::documents_url() ); ?>"><?php esc_html_e( 'Back to the documents list', 'foliosift-pdf-accessibility-scanner' ); ?></a></p>
			<?php
			if ( null === $row ) {
				echo '<div class="notice inline notice-info"><p>' . esc_html__( 'This document is not in the list. It may have been removed from the list by an uninstall, or the address is wrong.', 'foliosift-pdf-accessibility-scanner' ) . '</p></div>';
			} else {
				// Worked out from the stored facts on every view; a view never writes anything.
				$evaluation = ( new Suggestions() )->evaluate( $row );
				$this->render_header( $row );
				$this->render_signals( $row );
				$this->render_usage( $row );
				$this->render_checklists( $row, $evaluation );
				$this->render_suggestion( $row, $evaluation );
				$this->render_decision_form( $row, $evaluation );
				$this->render_history( $row );
				$this->render_actions( $row );
			}
			Menu::render_footer();
			?>
		</div>
		<?php
	}

	/**
	 * File name, links and the facts about the file.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return void
	 */
	private function render_header( array $row ) {
		$name       = Signal_Badges::file_name( $row );
		$posted     = Document_Query::posted( $row );
		$attachment = absint( $row['attachment_id'] );
		$edit       = $attachment > 0 && current_user_can( 'edit_post', $attachment ) ? get_edit_post_link( $attachment, 'raw' ) : '';
		$reason     = Scan_Status::error_message( (string) $row['scan_error'], (string) $row['scan_status'] );
		$sources    = array(
			'override'   => __( 'set by staff', 'foliosift-pdf-accessibility-scanner' ),
			'upload'     => __( 'the upload date', 'foliosift-pdf-accessibility-scanner' ),
			'first_seen' => __( 'the date Foliosift first found the file; the real date may be earlier', 'foliosift-pdf-accessibility-scanner' ),
		);
		$facts      = array(
			__( 'Where the file is', 'foliosift-pdf-accessibility-scanner' ) => esc_html( Scan_Status::source_label( (string) $row['source'] ) ),
			__( 'Analysis', 'foliosift-pdf-accessibility-scanner' )          => esc_html( Scan_Status::status_label( (string) $row['scan_status'] ) ) . ( '' !== $reason ? '<span class="softglaze-pdft-note">' . esc_html( $reason ) . '</span>' : '' ),
			__( 'Size', 'foliosift-pdf-accessibility-scanner' )              => null === $row['file_size'] ? Signal_Badges::none( __( 'Not known', 'foliosift-pdf-accessibility-scanner' ) ) : esc_html( (string) size_format( (int) $row['file_size'], 1 ) ),
			__( 'Pages', 'foliosift-pdf-accessibility-scanner' )             => null === $row['page_count'] ? Signal_Badges::none( __( 'Not known', 'foliosift-pdf-accessibility-scanner' ) ) : esc_html( number_format_i18n( (int) $row['page_count'] ) ),
			__( 'PDF version', 'foliosift-pdf-accessibility-scanner' )       => null === $row['pdf_version'] ? Signal_Badges::none( __( 'Not known', 'foliosift-pdf-accessibility-scanner' ) ) : esc_html( (string) $row['pdf_version'] ),
			__( 'Posted', 'foliosift-pdf-accessibility-scanner' )            => esc_html( Signal_Badges::date_text( $posted['gmt'] ) ) . '<span class="softglaze-pdft-note">' . esc_html( $sources[ $posted['source'] ] ) . '</span>',
			__( 'First found by Foliosift', 'foliosift-pdf-accessibility-scanner' ) => esc_html( Signal_Badges::date_text( $row['first_seen_gmt'], true ) ),
			__( 'Last read', 'foliosift-pdf-accessibility-scanner' )         => '' === Signal_Badges::date_text( $row['scanned_gmt'], true ) ? Signal_Badges::none( __( 'Not read yet', 'foliosift-pdf-accessibility-scanner' ) ) : esc_html( Signal_Badges::date_text( $row['scanned_gmt'], true ) ),
		);
		if ( ! empty( $row['content_changed_gmt'] ) ) {
			$facts[ __( 'Content last changed', 'foliosift-pdf-accessibility-scanner' ) ] = esc_html( Signal_Badges::date_text( $row['content_changed_gmt'], true ) );
		}
		if ( ! empty( $row['pdf_created_gmt'] ) ) {
			$facts[ __( 'Created (date in the file)', 'foliosift-pdf-accessibility-scanner' ) ] = esc_html( Signal_Badges::date_text( $row['pdf_created_gmt'] ) );
		}
		if ( ! empty( $row['pdf_modified_gmt'] ) ) {
			$facts[ __( 'Modified (date in the file)', 'foliosift-pdf-accessibility-scanner' ) ] = esc_html( Signal_Badges::date_text( $row['pdf_modified_gmt'] ) );
		}
		if ( null !== $row['producer'] && '' !== (string) $row['producer'] ) {
			$facts[ __( 'Made with (producer in the file)', 'foliosift-pdf-accessibility-scanner' ) ] = esc_html( (string) $row['producer'] );
		}
		?>
		<section class="softglaze-pdft-card softglaze-pdft-document-header" aria-labelledby="softglaze-pdft-document-title">
			<h2 id="softglaze-pdft-document-title" class="softglaze-pdft-document-name"><?php echo esc_html( $name ); ?></h2>
			<ul class="softglaze-pdft-document-links">
				<?php if ( '' !== (string) $row['url'] ) : ?>
					<li><a href="<?php echo esc_url( (string) $row['url'] ); ?>"><?php echo 'external' === $row['source'] ? esc_html__( 'Open the file on the other website', 'foliosift-pdf-accessibility-scanner' ) : esc_html__( 'Open the file', 'foliosift-pdf-accessibility-scanner' ); ?></a></li>
				<?php endif; ?>
				<?php if ( is_string( $edit ) && '' !== $edit ) : ?>
					<li><a href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit in the Media Library', 'foliosift-pdf-accessibility-scanner' ); ?></a></li>
				<?php endif; ?>
			</ul>
			<dl class="softglaze-pdft-facts">
				<?php foreach ( $facts as $label => $value ) : ?>
					<dt><?php echo esc_html( $label ); ?></dt>
					<dd>
						<?php
						// Each value was escaped when it was built; wp_kses() checks that only that markup is printed.
						echo wp_kses( $value, Signal_Badges::allowed_html() );
						?>
					</dd>
				<?php endforeach; ?>
			</dl>
			<?php if ( 'external' === $row['source'] ) : ?>
				<p class="description"><?php esc_html_e( 'This file is on another website. Foliosift lists it with the pages that link to it and never downloads it.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Each signal with its value, what it means, how to improve it and the related technique.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return void
	 */
	private function render_signals( array $row ) {
		$sample = (int) Settings::get( 'sample_pages' );
		?>
		<section class="softglaze-pdft-card softglaze-pdft-document-signals" aria-labelledby="softglaze-pdft-signals-title">
			<h2 id="softglaze-pdft-signals-title"><?php esc_html_e( 'Signals', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php if ( 'analysed' !== $row['scan_status'] ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: analysis status, such as "Encrypted". */
							__( 'No signals were read from this file. Analysis status: %s.', 'foliosift-pdf-accessibility-scanner' ),
							Scan_Status::status_label( (string) $row['scan_status'] )
						)
					);
					$reason = Scan_Status::error_message( (string) $row['scan_error'], (string) $row['scan_status'] );
					if ( '' !== $reason ) {
						echo ' ' . esc_html( $reason );
					}
					?>
				</p>
			<?php else : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of pages. */
							_n( 'The text layer is checked on the first %d page of the file.', 'The text layer is checked on the first %d pages of the file.', $sample, 'foliosift-pdf-accessibility-scanner' ),
							$sample
						)
					);
					?>
				</p>
				<ul class="softglaze-pdft-signal-list">
					<?php foreach ( $this->signals( $row, $sample ) as $key => $signal ) : ?>
						<li class="softglaze-pdft-signal" aria-labelledby="<?php echo esc_attr( 'softglaze-pdft-signal-' . $key ); ?>">
							<h3 id="<?php echo esc_attr( 'softglaze-pdft-signal-' . $key ); ?>"><?php echo esc_html( $signal['name'] ); ?></h3>
							<p class="softglaze-pdft-signal-value">
								<?php
								echo wp_kses( Signal_Badges::badge( '', $signal['value'], $signal['state'] ), Signal_Badges::allowed_html() );
								if ( '' !== $signal['detail'] ) {
									echo ' <span class="softglaze-pdft-note">' . esc_html( $signal['detail'] ) . '</span>';
								}
								?>
							</p>
							<p><strong><?php esc_html_e( 'What it means:', 'foliosift-pdf-accessibility-scanner' ); ?></strong> <?php echo esc_html( $signal['meaning'] ); ?></p>
							<?php if ( '' !== $signal['improve'] ) : ?>
								<p><strong><?php esc_html_e( 'How to improve it:', 'foliosift-pdf-accessibility-scanner' ); ?></strong> <?php echo esc_html( $signal['improve'] ); ?></p>
							<?php endif; ?>
							<?php if ( '' !== $signal['technique'] ) : ?>
								<p>
									<strong><?php esc_html_e( 'Related W3C technique:', 'foliosift-pdf-accessibility-scanner' ); ?></strong>
									<a href="<?php echo esc_url( self::TECHNIQUES[ $signal['technique'] ] ); ?>"><?php echo esc_html( $signal['technique'] . ': ' . $signal['technique_title'] ); ?></a>
								</p>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php Menu::render_signal_note(); ?>
		</section>
		<?php
	}

	/**
	 * The signals of a file that was read, with their texts.
	 *
	 * @param array<string, string|null> $row    Document row.
	 * @param int                        $sample Pages sampled for the text layer.
	 * @return array<string, array{name: string, value: string, state: string, detail: string, meaning: string, improve: string, technique: string, technique_title: string}>
	 */
	private function signals( array $row, $sample ) {
		$yes  = __( 'Yes', 'foliosift-pdf-accessibility-scanner' );
		$no   = __( 'No', 'foliosift-pdf-accessibility-scanner' );
		$flag = static function ( $value, $good_when_set = true ) use ( $yes, $no ) {
			if ( null === $value ) {
				return array( __( 'Unknown', 'foliosift-pdf-accessibility-scanner' ), 'unknown' );
			}
			$set = '1' === (string) $value;
			return array( $set ? $yes : $no, $set === $good_when_set ? 'yes' : 'no' );
		};

		$tech = array(
			'PDF7'  => __( 'Performing OCR on a scanned PDF document to provide actual text', 'foliosift-pdf-accessibility-scanner' ),
			'PDF9'  => __( 'Providing headings by marking content with heading tags in PDF documents', 'foliosift-pdf-accessibility-scanner' ),
			'PDF12' => __( 'Providing name, role, value information for form fields in PDF documents', 'foliosift-pdf-accessibility-scanner' ),
			'PDF16' => __( 'Setting the default language using the /Lang entry in the document catalog of a PDF document', 'foliosift-pdf-accessibility-scanner' ),
			'PDF18' => __( 'Specifying the document title using the Title entry in the document information dictionary of a PDF document', 'foliosift-pdf-accessibility-scanner' ),
		);
		$make = static function ( $name, array $value, $detail, $meaning, $improve, $technique ) use ( $tech ) {
			return array(
				'name'            => $name,
				'value'           => $value[0],
				'state'           => $value[1],
				'detail'          => $detail,
				'meaning'         => $meaning,
				'improve'         => $improve,
				'technique'       => $technique,
				'technique_title' => '' === $technique ? '' : $tech[ $technique ],
			);
		};

		$has_title   = null !== $row['title'] && '' !== (string) $row['title'];
		$has_lang    = null !== $row['lang'] && '' !== (string) $row['lang'];
		$title_from  = 'xmp' === $row['title_source'] ? __( 'Read from the XMP metadata.', 'foliosift-pdf-accessibility-scanner' ) : __( 'Read from the document information.', 'foliosift-pdf-accessibility-scanner' );
		$lang_reason = '';
		foreach ( array( 'lang_invalid', 'lang_too_long' ) as $code ) {
			if ( in_array( $code, explode( ',', (string) $row['scan_error'] ), true ) ) {
				$lang_reason = Scan_Status::error_message( $code );
			}
		}
		$texts = array(
			'full'    => array( __( 'Found on the sampled pages', 'foliosift-pdf-accessibility-scanner' ), 'yes' ),
			'partial' => array( __( 'Found on some sampled pages only', 'foliosift-pdf-accessibility-scanner' ), 'partial' ),
			'none'    => array( __( 'Not found', 'foliosift-pdf-accessibility-scanner' ), 'no' ),
		);
		$text  = isset( $texts[ (string) $row['text_layer'] ] ) ? $texts[ (string) $row['text_layer'] ] : array( __( 'Unknown', 'foliosift-pdf-accessibility-scanner' ), 'unknown' );
		$forms = $flag( $row['has_forms'] );
		if ( null !== $row['has_forms'] ) {
			// Form fields are a fact to know about the file, not a problem: no colour of their own.
			$forms[1] = '1' === (string) $row['has_forms'] ? 'info' : 'unknown';
		}
		$pdfua = null !== $row['pdfua_part'] && '' !== (string) $row['pdfua_part']
			/* translators: %s: PDF/UA part number, such as "1". */
			? array( sprintf( __( 'Claims PDF/UA-%s; not verified', 'foliosift-pdf-accessibility-scanner' ), (string) $row['pdfua_part'] ), 'info' )
			: array( __( 'No claim', 'foliosift-pdf-accessibility-scanner' ), 'unknown' );

		return array(
			'struct'        => $make(
				__( 'Structure tags present', 'foliosift-pdf-accessibility-scanner' ),
				$flag( $row['has_struct_tree'] ),
				'',
				__( 'The file has a structure tree (tags) that tells assistive technology what each part is, such as headings, paragraphs, lists and tables.', 'foliosift-pdf-accessibility-scanner' ),
				__( 'Export a tagged PDF from the program that made the document, or add tags in a PDF editor, and check that headings are tagged as headings.', 'foliosift-pdf-accessibility-scanner' ),
				'PDF9'
			),
			'marked'        => $make(
				__( 'Marked as tagged', 'foliosift-pdf-accessibility-scanner' ),
				$flag( $row['is_marked'] ),
				'',
				__( 'The file declares that its content is tagged (MarkInfo Marked). PDF readers use this flag to decide whether to use the tags.', 'foliosift-pdf-accessibility-scanner' ),
				__( 'Programs that export tagged PDFs set this flag. If tags are present but the flag is not, save the file again from a PDF editor that sets it.', 'foliosift-pdf-accessibility-scanner' ),
				''
			),
			'title'         => $make(
				__( 'Title set', 'foliosift-pdf-accessibility-scanner' ),
				$has_title ? array( (string) $row['title'], 'yes' ) : array( __( 'Missing', 'foliosift-pdf-accessibility-scanner' ), 'no' ),
				$has_title ? $title_from : '',
				__( 'A document title is stored in the file. Screen readers announce it, and PDF viewers and browsers can show it instead of the file name.', 'foliosift-pdf-accessibility-scanner' ),
				__( 'Set a descriptive title in the document properties of the source document or of the PDF.', 'foliosift-pdf-accessibility-scanner' ),
				'PDF18'
			),
			'display_title' => $make(
				__( 'Title shown in the window bar', 'foliosift-pdf-accessibility-scanner' ),
				$flag( $row['display_doc_title'] ),
				'',
				__( 'The file asks PDF viewers to show its title, not its file name, in the window or tab.', 'foliosift-pdf-accessibility-scanner' ),
				__( 'In a PDF editor, set the initial view to show the document title.', 'foliosift-pdf-accessibility-scanner' ),
				'PDF18'
			),
			'lang'          => $make(
				__( 'Language set', 'foliosift-pdf-accessibility-scanner' ),
				$has_lang ? array( (string) $row['lang'], 'yes' ) : array( __( 'Missing', 'foliosift-pdf-accessibility-scanner' ), 'no' ),
				$lang_reason,
				__( 'The default language lets screen readers read the text with the right voice and pronunciation.', 'foliosift-pdf-accessibility-scanner' ),
				__( 'Set the document language in the PDF\'s properties, or in the source document before exporting it.', 'foliosift-pdf-accessibility-scanner' ),
				'PDF16'
			),
			'text'          => $make(
				__( 'Text layer found', 'foliosift-pdf-accessibility-scanner' ),
				$text,
				null === $row['text_sample_chars'] ? '' : sprintf(
					/* translators: %s: number of characters. */
					_n( '%s character of text on the sampled pages.', '%s characters of text on the sampled pages.', (int) $row['text_sample_chars'], 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( (int) $row['text_sample_chars'] )
				),
				sprintf(
					/* translators: %d: number of pages. */
					_n( 'Text that can be selected and read aloud was looked for on the first %d page. Without it, a screen reader has nothing to read.', 'Text that can be selected and read aloud was looked for on the first %d pages. Without it, a screen reader has nothing to read.', $sample, 'foliosift-pdf-accessibility-scanner' ),
					$sample
				),
				__( 'If the pages are pictures of text, export the file again from its source document, or run text recognition (OCR) in a PDF editor and check the result.', 'foliosift-pdf-accessibility-scanner' ),
				'PDF7'
			),
			'scanned'       => $make(
				__( 'Likely scanned', 'foliosift-pdf-accessibility-scanner' ),
				$flag( $row['likely_scanned'], false ),
				'',
				__( 'No text was found on the sampled pages, but the file contains images, so its pages are probably scans or pictures of text.', 'foliosift-pdf-accessibility-scanner' ),
				__( 'Export the file again from its source document, or run text recognition (OCR) and check the result.', 'foliosift-pdf-accessibility-scanner' ),
				'PDF7'
			),
			'forms'         => $make(
				__( 'Form fields', 'foliosift-pdf-accessibility-scanner' ),
				$forms,
				'',
				__( 'The file has fillable form fields. Each field needs a name that assistive technology can read, and the fields need a logical order.', 'foliosift-pdf-accessibility-scanner' ),
				'1' === (string) $row['has_forms'] ? __( 'In a PDF editor, give every field a tooltip that says what to enter, and check the order in which the fields are reached.', 'foliosift-pdf-accessibility-scanner' ) : '',
				'PDF12'
			),
			'encrypted'     => $make(
				__( 'Encrypted', 'foliosift-pdf-accessibility-scanner' ),
				$flag( $row['is_encrypted'], false ),
				'',
				__( 'Encryption can stop screen readers when the permission for accessibility is turned off.', 'foliosift-pdf-accessibility-scanner' ),
				'1' === (string) $row['is_encrypted'] ? __( 'If the file must stay encrypted, keep the accessibility permission on; otherwise save it without encryption.', 'foliosift-pdf-accessibility-scanner' ) : '',
				''
			),
			'pdfua'         => $make(
				__( 'PDF/UA claim', 'foliosift-pdf-accessibility-scanner' ),
				$pdfua,
				'',
				__( 'The file\'s metadata can say that it follows PDF/UA, the ISO standard for accessible PDF. Foliosift reads the claim only; it does not check it.', 'foliosift-pdf-accessibility-scanner' ),
				'',
				''
			),
		);
	}

	/**
	 * The places that link the file, with edit and view links and the archive-area marker.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return void
	 */
	private function render_usage( array $row ) {
		$rows  = ( new Usage_Repository() )->rows_for_document( (int) $row['id'] );
		$found = count( $rows );
		$rows  = array_slice( $rows, 0, self::USAGE_LIMIT );
		$posts = array();
		foreach ( $rows as $usage ) {
			if ( in_array( $usage['object_type'], array( 'post', 'menu_item' ), true ) ) {
				$posts[] = (int) $usage['object_id'];
			}
		}
		if ( ! empty( $posts ) ) {
			_prime_post_caches( array_values( array_unique( $posts ) ), false, false );
		}
		?>
		<section class="softglaze-pdft-card softglaze-pdft-document-usage" aria-labelledby="softglaze-pdft-usage-title">
			<h2 id="softglaze-pdft-usage-title"><?php esc_html_e( 'Where it is used', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p>
				<?php
				$active = (int) $row['usage_active'];
				$total  = (int) $row['usage_total'];
				echo esc_html(
					sprintf(
						/* translators: %s: number of published places outside the archive area. */
						_n( 'Used on %s published place outside the archive area.', 'Used on %s published places outside the archive area.', $active, 'foliosift-pdf-accessibility-scanner' ),
						number_format_i18n( $active )
					)
					. ' '
					. sprintf(
						/* translators: %s: number of all places found. */
						_n( 'Linked from %s place in total.', 'Linked from %s places in total.', $total, 'foliosift-pdf-accessibility-scanner' ),
						number_format_i18n( $total )
					)
				);
				?>
			</p>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php esc_html_e( 'No link to this file was found in the content, menus or widgets of this site.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php else : ?>
				<div class="softglaze-pdft-table-scroll" role="region" aria-labelledby="softglaze-pdft-usage-caption" tabindex="0">
					<table class="widefat striped softglaze-pdft-usage-table">
						<caption id="softglaze-pdft-usage-caption"><?php esc_html_e( 'Places that link to this file', 'foliosift-pdf-accessibility-scanner' ); ?></caption>
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Place', 'foliosift-pdf-accessibility-scanner' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Type', 'foliosift-pdf-accessibility-scanner' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'foliosift-pdf-accessibility-scanner' ); ?></th>
								<th scope="col"><?php esc_html_e( 'How it links', 'foliosift-pdf-accessibility-scanner' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Links', 'foliosift-pdf-accessibility-scanner' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $rows as $usage ) {
								$this->render_usage_row( $usage );
							}
							?>
						</tbody>
					</table>
				</div>
				<?php if ( $found > count( $rows ) ) : ?>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of places not listed. */
								_n( '%s more place is not listed here.', '%s more places are not listed here.', $found - count( $rows ), 'foliosift-pdf-accessibility-scanner' ),
								number_format_i18n( $found - count( $rows ) )
							)
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Use counts links from published posts and pages outside the archive area, published menu links and block widgets placed in a sidebar. Being attached to a post is listed, but is not counted as use.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</section>
		<?php
	}

	/**
	 * One place that links the file.
	 *
	 * @param array<string, string|null> $usage Usage row.
	 * @return void
	 */
	private function render_usage_row( array $usage ) {
		$object_id = absint( $usage['object_id'] );
		$status    = (string) $usage['post_status'];
		$links     = array();
		$contexts  = array(
			'content'  => __( 'In the content', 'foliosift-pdf-accessibility-scanner' ),
			'meta'     => __( 'In a custom field', 'foliosift-pdf-accessibility-scanner' ),
			'attached' => __( 'Attached to it (not counted as use)', 'foliosift-pdf-accessibility-scanner' ),
			'menu'     => __( 'Menu link', 'foliosift-pdf-accessibility-scanner' ),
			'widget'   => __( 'Block widget', 'foliosift-pdf-accessibility-scanner' ),
		);
		$context   = isset( $contexts[ $usage['context'] ] ) ? $contexts[ $usage['context'] ] : (string) $usage['context'];

		if ( 'widget' === $usage['object_type'] ) {
			/* translators: %s: widget number. */
			$place  = sprintf( __( 'Block widget %s', 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( $object_id ) );
			$type   = __( 'Widget', 'foliosift-pdf-accessibility-scanner' );
			$status = 'publish' === $status ? __( 'Placed in a sidebar', 'foliosift-pdf-accessibility-scanner' ) : __( 'Inactive widgets', 'foliosift-pdf-accessibility-scanner' );
			if ( current_theme_supports( 'widgets' ) && current_user_can( 'edit_theme_options' ) ) {
				$links[] = array( admin_url( 'widgets.php' ), __( 'Edit', 'foliosift-pdf-accessibility-scanner' ), $place );
			}
		} else {
			$post = get_post( $object_id );
			if ( null === $post ) {
				$place = __( '(no longer on the site; the next full scan removes this row)', 'foliosift-pdf-accessibility-scanner' );
				$type  = 'menu_item' === $usage['object_type'] ? __( 'Menu link', 'foliosift-pdf-accessibility-scanner' ) : (string) $usage['post_type'];
			} elseif ( 'menu_item' === $usage['object_type'] ) {
				$place = '' !== $post->post_title ? $post->post_title : __( '(menu link without a label)', 'foliosift-pdf-accessibility-scanner' );
				$menus = wp_get_post_terms( $object_id, 'nav_menu' );
				$menu  = is_array( $menus ) && ! empty( $menus ) ? $menus[0] : null;
				/* translators: %s: menu name. */
				$type = null === $menu ? __( 'Menu link', 'foliosift-pdf-accessibility-scanner' ) : sprintf( __( 'Link in the menu %s', 'foliosift-pdf-accessibility-scanner' ), $menu->name );
				if ( null !== $menu && current_theme_supports( 'menus' ) && current_user_can( 'edit_theme_options' ) ) {
					$edit_menu = add_query_arg(
						array(
							'action' => 'edit',
							'menu'   => (int) $menu->term_id,
						),
						admin_url( 'nav-menus.php' )
					);
					$links[]   = array( $edit_menu, __( 'Edit', 'foliosift-pdf-accessibility-scanner' ), $place );
				}
			} else {
				// A site that widens softglaze_pdft_capability can give the screen to people who may not read every post, such as other users' drafts and private posts.
				$readable = current_user_can( 'read_post', $post->ID );
				if ( ! $readable ) {
					$place = __( '(title not shown: you cannot view this item)', 'foliosift-pdf-accessibility-scanner' );
				} else {
					$place = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'foliosift-pdf-accessibility-scanner' );
				}
				$object = get_post_type_object( $post->post_type );
				$type   = null === $object ? $post->post_type : $object->labels->singular_name;
				$edit   = get_edit_post_link( $post, 'raw' );
				if ( is_string( $edit ) && '' !== $edit ) {
					$links[] = array( $edit, __( 'Edit', 'foliosift-pdf-accessibility-scanner' ), $place );
				}
				if ( $readable && in_array( $post->post_status, array( 'publish', 'private' ), true ) && is_post_type_viewable( $post->post_type ) ) {
					$links[] = array( get_permalink( $post ), __( 'View', 'foliosift-pdf-accessibility-scanner' ), $place );
				} elseif ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) && is_post_type_viewable( $post->post_type ) && current_user_can( 'edit_post', $post->ID ) ) {
					$links[] = array( get_preview_post_link( $post ), __( 'Preview', 'foliosift-pdf-accessibility-scanner' ), $place );
				}
			}
			$object_status = get_post_status_object( $status );
			$status        = null === $object_status ? $status : $object_status->label;
		}
		?>
		<tr>
			<td class="softglaze-pdft-usage-place"><?php echo esc_html( $place ); ?></td>
			<td><?php echo esc_html( $type ); ?></td>
			<td>
				<?php echo esc_html( $status ); ?>
				<?php if ( '1' === (string) $usage['in_archive_area'] ) : ?>
					<?php echo wp_kses( Signal_Badges::badge( '', __( 'In the archive area (not counted as use)', 'foliosift-pdf-accessibility-scanner' ), 'info' ), Signal_Badges::allowed_html() ); ?>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( $context ); ?></td>
			<td class="softglaze-pdft-usage-links">
				<?php if ( empty( $links ) ) : ?>
					<?php echo wp_kses( Signal_Badges::none( __( 'No link', 'foliosift-pdf-accessibility-scanner' ) ), Signal_Badges::allowed_html() ); ?>
				<?php else : ?>
					<?php foreach ( $links as $link ) : ?>
						<?php
						/* translators: 1: "Edit", "View" or "Preview". 2: title of the page, menu link or widget. */
						$label = sprintf( __( '%1$s: %2$s', 'foliosift-pdf-accessibility-scanner' ), $link[1], $link[2] );
						?>
						<a href="<?php echo esc_url( (string) $link[0] ); ?>" aria-label="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( $link[1] ); ?></a>
					<?php endforeach; ?>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * The two exception checklists, each with the label, the quoted rule text and its citation,
	 * then the conditions with their status and source; then the staff questions.
	 *
	 * @param array<string, string|null> $row        Document row.
	 * @param array<string, mixed>       $evaluation From Suggestions::evaluate().
	 * @return void
	 */
	private function render_checklists( array $row, array $evaluation ) {
		$profile = $evaluation['profile'];
		?>
		<section id="softglaze-pdft-checklists" class="softglaze-pdft-card softglaze-pdft-document-checklists" aria-labelledby="softglaze-pdft-checklists-title">
			<h2 id="softglaze-pdft-checklists-title"><?php esc_html_e( 'Exception checklists', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php self::render_profile_line( $evaluation ); ?>
			<?php if ( empty( $evaluation['checklists'] ) ) : ?>
				<p>
					<?php
					echo esc_html(
						'' === $profile
							? __( 'No rule profile is set, so the two exceptions are not evaluated for this file. The answers below are kept and used once a profile is chosen.', 'foliosift-pdf-accessibility-scanner' )
							: __( 'The custom profile has no valid cut-off date, so the two exceptions are not evaluated for this file.', 'foliosift-pdf-accessibility-scanner' )
					);
					?>
				</p>
			<?php else : ?>
				<?php
				$lists = array(
					'preexisting' => array(
						'title'  => __( 'Preexisting conventional electronic documents, 28 CFR 35.201(b)', 'foliosift-pdf-accessibility-scanner' ),
						'ids'    => Classifier::PREEXISTING,
						'quotes' => array( '35.201(b)', '35.104-conventional' ),
					),
					'archived'    => array(
						'title'  => __( 'Archived web content, 28 CFR 35.201(a) and 35.104', 'foliosift-pdf-accessibility-scanner' ),
						'ids'    => Classifier::ARCHIVED,
						'quotes' => array( '35.201(a)', '35.104-archived' ),
					),
				);
				foreach ( $lists as $key => $list ) :
					$heading = 'softglaze-pdft-checklist-title-' . $key;
					?>
					<h3 id="<?php echo esc_attr( $heading ); ?>"><?php echo esc_html( $list['title'] ); ?></h3>
					<div class="softglaze-pdft-exception-checklist" role="group" aria-labelledby="<?php echo esc_attr( $heading ); ?>">
						<p class="softglaze-pdft-legal-label"><?php echo esc_html( Rule_Profiles::not_legal_advice_label() ); ?></p>
						<?php
						foreach ( $list['quotes'] as $quote_id ) {
							self::render_quote( $quote_id );
						}
						?>
						<?php // A narrow screen scrolls the table inside this region, never the page (WCAG 1.4.10). ?>
						<div class="softglaze-pdft-table-scroll" role="region" aria-labelledby="<?php echo esc_attr( 'softglaze-pdft-checklist-caption-' . $key ); ?>" tabindex="0">
						<table class="widefat striped softglaze-pdft-checklist-table">
							<caption id="<?php echo esc_attr( 'softglaze-pdft-checklist-caption-' . $key ); ?>">
								<?php
								/* translators: %s: name of the exception, such as "Archived web content, 28 CFR 35.201(a) and 35.104". */
								echo esc_html( sprintf( __( 'Conditions of %s for this file', 'foliosift-pdf-accessibility-scanner' ), $list['title'] ) );
								?>
							</caption>
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Condition', 'foliosift-pdf-accessibility-scanner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Result', 'foliosift-pdf-accessibility-scanner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Where the result comes from', 'foliosift-pdf-accessibility-scanner' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $list['ids'] as $condition_id ) : ?>
									<?php $condition = $evaluation['checklists'][ $key ][ $condition_id ]; ?>
									<tr>
										<th scope="row"><?php echo esc_html( $condition_id . '. ' . Classifier::condition_label( $condition_id ) ); ?></th>
										<td><?php echo wp_kses( self::status_badge( $condition['status'] ), Signal_Badges::allowed_html() ); ?></td>
										<td><?php echo esc_html( self::source_text( $condition ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						</div>
						<?php if ( 'preexisting' === $key ) : ?>
							<?php $guidance = Rule_Profiles::ada_guidance(); ?>
							<p class="softglaze-pdft-guidance">
								<strong><?php echo esc_html( $guidance['label'] . ':' ); ?></strong>
								<?php echo esc_html( $guidance['text'] ); ?>
								<a href="<?php echo esc_url( $guidance['url'] ); ?>"><?php esc_html_e( 'Fact sheet on ADA.gov', 'foliosift-pdf-accessibility-scanner' ); ?></a>
							</p>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
			<?php $this->render_questions( $row, $evaluation ); ?>
		</section>
		<?php
	}

	/**
	 * The rule profile in force and its cut-off, with a link to Settings.
	 *
	 * @param array<string, mixed> $evaluation From Suggestions::evaluate().
	 * @return void
	 */
	private static function render_profile_line( array $evaluation ) {
		$settings = Menu::tab_url( 'settings' );
		?>
		<p class="softglaze-pdft-profile-line">
			<?php
			if ( '' === $evaluation['profile'] ) {
				echo esc_html__( 'Rule profile: Not set.', 'foliosift-pdf-accessibility-scanner' ) . ' ';
				echo '<a href="' . esc_url( $settings ) . '">' . esc_html__( 'Choose the profile your organisation has decided applies to it in Settings', 'foliosift-pdf-accessibility-scanner' ) . '</a>';
			} else {
				/* translators: %s: rule profile, such as "Title II of the Americans with Disabilities Act (ADA): public entity with a total population of 50,000 or more (rule date April 26, 2027)". */
				echo esc_html( sprintf( __( 'Rule profile: %s.', 'foliosift-pdf-accessibility-scanner' ), Rule_Profiles::label( $evaluation['profile'] ) ) ) . ' ';
				if ( null !== $evaluation['cutoff_gmt'] ) {
					/* translators: %s: cut-off date. */
					echo esc_html( sprintf( __( 'Cut-off: %s, from 00:00 in the site\'s time zone.', 'foliosift-pdf-accessibility-scanner' ), Signal_Badges::date_text( $evaluation['cutoff_gmt'] ) ) ) . ' ';
				}
				echo '<a href="' . esc_url( $settings ) . '">' . esc_html__( 'Change it in Settings', 'foliosift-pdf-accessibility-scanner' ) . '</a>';
			}
			?>
		</p>
		<?php
	}

	/**
	 * One block of quoted rule text with its citation as a link to the eCFR (never requested).
	 * The caller prints the label before it.
	 *
	 * @param string $quote_id Key of Rule_Profiles::quotes().
	 * @return void
	 */
	public static function render_quote( $quote_id ) {
		$quote = Rule_Profiles::quote( $quote_id );
		if ( null === $quote ) {
			return;
		}
		?>
		<figure class="softglaze-pdft-quote-block">
			<blockquote class="softglaze-pdft-quote" cite="<?php echo esc_url( $quote['url'] ); ?>" data-softglaze-pdft-quote="<?php echo esc_attr( $quote_id ); ?>">
				<?php foreach ( $quote['paragraphs'] as $i => $paragraph ) : ?>
					<p><?php echo 0 === $i && '' !== $quote['section_label'] ? '<strong>' . esc_html( $quote['section_label'] ) . '</strong> ' : ''; ?><?php echo esc_html( $paragraph ); ?></p>
				<?php endforeach; ?>
			</blockquote>
			<figcaption class="softglaze-pdft-cite">
				<a href="<?php echo esc_url( $quote['url'] ); ?>"><?php echo esc_html( $quote['citation'] ); ?></a>
				<?php
				echo esc_html(
					isset( $quote['amended_by'] )
						/* translators: %s: amending order, such as "AG Order No. 6742-2026, 91 FR 20912, Apr. 20, 2026". */
						? ' ' . sprintf( __( '(eCFR, as amended by %s)', 'foliosift-pdf-accessibility-scanner' ), $quote['amended_by'] )
						: ' ' . __( '(eCFR)', 'foliosift-pdf-accessibility-scanner' )
				);
				?>
			</figcaption>
		</figure>
		<?php
	}

	/**
	 * The staff questions as radio groups and the posted date, in one form.
	 *
	 * @param array<string, string|null> $row        Document row.
	 * @param array<string, mixed>       $evaluation From Suggestions::evaluate().
	 * @return void
	 */
	private function render_questions( array $row, array $evaluation ) {
		$id        = (int) $row['id'];
		$questions = array( 'q1_us', 'q2', 'q3' );
		$cutoff    = null === $evaluation['cutoff_gmt'] ? '' : Signal_Badges::date_text( $evaluation['cutoff_gmt'] );
		if ( '' !== $cutoff && Rule_Profiles::asks_paper_original( $evaluation['posted']['gmt'], $evaluation['profile'], Settings::get( 'custom_cutoff' ), wp_timezone() ) ) {
			$questions[] = 'q5';
		}
		$numbers  = array(
			'q1_us' => 'Q1',
			'q2'    => 'Q2',
			'q3'    => 'Q3',
			'q5'    => 'Q5',
		);
		$override = null === $row['posted_override_gmt'] ? '' : wp_date( 'Y-m-d', (int) strtotime( $row['posted_override_gmt'] . ' UTC' ) );
		$upload   = empty( $row['uploaded_gmt'] ) ? '' : Signal_Badges::date_text( $row['uploaded_gmt'] );
		?>
		<h3 id="softglaze-pdft-questions"><?php esc_html_e( 'Questions for your staff', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
		<?php self::render_notice( 'questions' ); ?>
		<p class="description"><?php esc_html_e( 'Your answers decide the conditions marked "from your answer". Each change is recorded in the history with your name.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="softglaze-pdft-questions-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( Actions::ANSWERS_ACTION ); ?>" />
			<input type="hidden" name="softglaze_pdft_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( Actions::document_nonce( 'answers', $id ), '_wpnonce', false ); ?>
			<?php foreach ( $questions as $question ) : ?>
				<?php
				$current = $row[ Triage::ANSWER_COLUMNS[ $question ] ];
				$current = is_string( $current ) && in_array( $current, Rule_Profiles::ANSWERS, true ) ? $current : 'none';
				?>
				<fieldset class="softglaze-pdft-question softglaze-pdft-radio-group">
					<legend><span class="softglaze-pdft-question-number"><?php echo esc_html( $numbers[ $question ] ); ?></span> <?php echo esc_html( Rule_Profiles::question( $question, $cutoff ) ); ?></legend>
					<?php foreach ( array( 'yes', 'no', 'unsure', 'none' ) as $answer ) : ?>
						<?php $field = 'softglaze-pdft-' . str_replace( '_', '-', $question ) . '-' . $answer; ?>
						<span class="softglaze-pdft-radio">
							<input type="radio" id="<?php echo esc_attr( $field ); ?>" name="<?php echo esc_attr( 'softglaze_pdft_' . $question ); ?>" value="<?php echo esc_attr( $answer ); ?>"<?php checked( $current, $answer ); ?> />
							<label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( 'none' === $answer ? Triage::answer_label( null ) : Triage::answer_label( $answer ) ); ?></label>
						</span>
					<?php endforeach; ?>
				</fieldset>
			<?php endforeach; ?>
			<p class="softglaze-pdft-question softglaze-pdft-posted">
				<label for="softglaze-pdft-posted"><span class="softglaze-pdft-question-number">Q4</span> <?php echo esc_html( Rule_Profiles::question( 'q4' ) ); ?></label>
				<input type="date" id="softglaze-pdft-posted" name="softglaze_pdft_posted" value="<?php echo esc_attr( $override ); ?>" min="<?php echo esc_attr( Actions::POSTED_MIN ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" aria-describedby="softglaze-pdft-posted-help" />
				<span id="softglaze-pdft-posted-help" class="description">
					<?php
					if ( '' !== $upload ) {
						/* translators: %s: upload date. */
						echo esc_html( sprintf( __( 'Leave it empty to use the upload date, %s. A migrated site often shows the import date as the upload date.', 'foliosift-pdf-accessibility-scanner' ), $upload ) );
					} else {
						esc_html_e( 'Leave it empty to use the date Foliosift first found the file; the real date may be earlier.', 'foliosift-pdf-accessibility-scanner' );
					}
					?>
				</span>
			</p>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save answers', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * The suggestion with its reasons, hints and priority, and the per-file control that fills the
	 * decision form with it (blueprint section 8.6). The control sits under the checklists.
	 *
	 * @param array<string, string|null> $row        Document row.
	 * @param array<string, mixed>       $evaluation From Suggestions::evaluate().
	 * @return void
	 */
	private function render_suggestion( array $row, array $evaluation ) {
		$suggestion = $evaluation['suggestion'];
		$priority   = $evaluation['priority'];
		$reasons    = array(
			'profile:not_set'   => __( 'No rule profile is set in Settings.', 'foliosift-pdf-accessibility-scanner' ),
			'profile:no_cutoff' => __( 'The custom profile has no valid cut-off date in Settings.', 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<section id="softglaze-pdft-suggestion" class="softglaze-pdft-card softglaze-pdft-document-suggestion" aria-labelledby="softglaze-pdft-suggestion-title">
			<h2 id="softglaze-pdft-suggestion-title"><?php esc_html_e( 'Suggestion', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p class="softglaze-pdft-suggestion-value">
				<strong><?php echo esc_html( Triage::suggestion_label( $suggestion, $evaluation['basis'] ) ); ?></strong>
				<?php if ( null !== $priority['score'] ) : ?>
					<?php echo wp_kses( self::band_badge( $priority['band'], (int) $priority['score'] ), Signal_Badges::allowed_html() ); ?>
				<?php endif; ?>
			</p>
			<p><?php esc_html_e( 'The plugin works this out from the checklists above. It is not a decision and not legal advice: your organisation decides, in the form below.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<h3><?php esc_html_e( 'Why', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
			<ul class="softglaze-pdft-reasons">
				<?php foreach ( $evaluation['reasons'] as $reason ) : ?>
					<?php
					if ( isset( $reasons[ $reason ] ) ) {
						$text = $reasons[ $reason ];
					} else {
						list( $condition_id, $status ) = explode( ':', $reason );
						$text                          = sprintf(
							/* translators: 1: condition ID and text, such as "B3. It is not currently used to apply for ...". 2: Met, Not met or Unknown. */
							__( '%1$s: %2$s', 'foliosift-pdf-accessibility-scanner' ),
							$condition_id . '. ' . Classifier::condition_label( $condition_id ),
							Classifier::status_label( $status )
						);
					}
					?>
					<li><?php echo esc_html( $text ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( ! empty( $evaluation['hints'] ) ) : ?>
				<h3><?php esc_html_e( 'Hints', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
				<ul class="softglaze-pdft-hints">
					<?php foreach ( $evaluation['hints'] as $hint ) : ?>
						<li><?php echo esc_html( Classifier::hint_message( $hint ) ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p class="description"><?php esc_html_e( 'Hints never change the suggestion.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php endif; ?>
			<?php if ( null !== $priority['score'] ) : ?>
				<h3><?php esc_html_e( 'Priority', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: score from 0 to 100, 2: band, such as "High priority". */
							__( 'Score %1$s of 100 (%2$s). These parts added up:', 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( (int) $priority['score'] ),
							Triage::band_label( $priority['band'] )
						)
					);
					?>
				</p>
				<?php if ( empty( $priority['parts'] ) ) : ?>
					<p><?php esc_html_e( 'None: the file is not linked from a published page and no signal added points.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
				<?php else : ?>
					<ul class="softglaze-pdft-priority-parts">
						<?php foreach ( $priority['parts'] as $part ) : ?>
							<li>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: what added points, 2: number of points. */
										_n( '%1$s: %2$s point', '%1$s: %2$s points', (int) $part['points'], 'foliosift-pdf-accessibility-scanner' ),
										Classifier::priority_part_label( $part['code'] ),
										number_format_i18n( (int) $part['points'] )
									)
								);
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( in_array( $suggestion, Triage::RECORDABLE_SUGGESTIONS, true ) ) : ?>
				<?php
				$basis   = 'probably_exempt' === $suggestion ? (string) $evaluation['basis'] : '';
				$url     = add_query_arg( 'prefill', 'suggestion', Menu::document_url( (int) $row['id'] ) ) . '#softglaze-pdft-decision';
				$message = self::prefill_message( $evaluation );
				?>
				<p class="softglaze-pdft-prefill-wrap">
					<a class="button softglaze-pdft-prefill" href="<?php echo esc_url( $url ); ?>" data-softglaze-pdft-prefill-decision="<?php echo esc_attr( $suggestion ); ?>" data-softglaze-pdft-prefill-basis="<?php echo esc_attr( $basis ); ?>" data-softglaze-pdft-prefill-message="<?php echo esc_attr( $message ); ?>" aria-describedby="softglaze-pdft-prefill-help"><?php esc_html_e( 'Record this suggestion as our decision', 'foliosift-pdf-accessibility-scanner' ); ?></a>
					<span id="softglaze-pdft-prefill-help" class="description"><?php esc_html_e( 'Fills in the decision form below with this suggestion. Nothing is saved until you select Save decision.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
				</p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The decision, basis, status and assignee form: what staff recorded, or the suggestion when
	 * the page was opened from "Record this suggestion as our decision" (nothing saved yet).
	 *
	 * @param array<string, string|null> $row        Document row.
	 * @param array<string, mixed>       $evaluation From Suggestions::evaluate().
	 * @return void
	 */
	private function render_decision_form( array $row, array $evaluation ) {
		$id       = (int) $row['id'];
		$prefill  = Menu::wants_prefill() && in_array( $evaluation['suggestion'], Triage::RECORDABLE_SUGGESTIONS, true );
		$decision = $prefill ? $evaluation['suggestion'] : (string) $row['triage'];
		$basis    = $prefill ? (string) $evaluation['basis'] : (string) $row['triage_basis'];
		$assignee = absint( $row['assignee'] );
		$users    = Triage::assignable_users();
		// An assignee missing from the list (another role now, or past ASSIGNEE_LIMIT) still gets a selected choice: otherwise the browser posts "Nobody" and saving any other field unassigns the file.
		$listed = 0 === $assignee;
		foreach ( $users as $user ) {
			$listed = $listed || (int) $user->ID === $assignee;
		}
		?>
		<section id="softglaze-pdft-decision" class="softglaze-pdft-card softglaze-pdft-document-decision" aria-labelledby="softglaze-pdft-decision-title">
			<h2 id="softglaze-pdft-decision-title"><?php esc_html_e( 'Decision and status', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php self::render_notice( 'decision' ); ?>
			<div class="softglaze-pdft-prefill-status" role="status" aria-live="polite">
				<?php if ( $prefill ) : ?>
					<div class="notice inline notice-info">
						<p><?php echo esc_html( self::prefill_message( $evaluation ) ); ?></p>
					</div>
				<?php endif; ?>
			</div>
			<p class="description"><?php esc_html_e( 'Your organisation\'s decision about this file. The plugin never records a decision by itself.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<form id="softglaze-pdft-decision-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="softglaze-pdft-decision-form" data-softglaze-pdft-decision-form>
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::DECISION_ACTION ); ?>" />
				<input type="hidden" name="softglaze_pdft_id" value="<?php echo esc_attr( (string) $id ); ?>" />
				<?php wp_nonce_field( Actions::document_nonce( 'decision', $id ), '_wpnonce', false ); ?>
				<?php self::render_decision_fields( 'softglaze-pdft-decision', $decision, $basis, true ); ?>
				<p class="softglaze-pdft-field">
					<label for="softglaze-pdft-status"><?php esc_html_e( 'Status', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<select id="softglaze-pdft-status" name="softglaze_pdft_status">
						<?php foreach ( Triage::STATUSES as $status ) : ?>
							<option value="<?php echo esc_attr( $status ); ?>"<?php selected( (string) $row['workflow_status'], $status ); ?>><?php echo esc_html( Triage::status_label( $status ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p class="softglaze-pdft-field">
					<label for="softglaze-pdft-assignee"><?php esc_html_e( 'Assigned to', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<select id="softglaze-pdft-assignee" name="softglaze_pdft_assignee" aria-describedby="softglaze-pdft-assignee-help">
						<option value="0"<?php selected( $assignee, 0 ); ?>><?php esc_html_e( 'Nobody', 'foliosift-pdf-accessibility-scanner' ); ?></option>
						<?php if ( ! $listed ) : ?>
							<option value="<?php echo esc_attr( (string) $assignee ); ?>"<?php selected( true ); ?>><?php echo esc_html( self::unlisted_assignee_label( $assignee ) ); ?></option>
						<?php endif; ?>
						<?php foreach ( $users as $user ) : ?>
							<option value="<?php echo esc_attr( (string) $user->ID ); ?>"<?php selected( $assignee, (int) $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option>
						<?php endforeach; ?>
					</select>
					<span id="softglaze-pdft-assignee-help" class="description"><?php esc_html_e( 'People who can use Foliosift on this site.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
				</p>
				<p class="softglaze-pdft-field">
					<label for="softglaze-pdft-decision-note"><?php esc_html_e( 'Note (required for another exception)', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<textarea id="softglaze-pdft-decision-note" name="softglaze_pdft_note" rows="3" maxlength="<?php echo esc_attr( (string) Log_Repository::NOTE_MAX ); ?>" aria-describedby="softglaze-pdft-decision-note-help"></textarea>
					<span id="softglaze-pdft-decision-note-help" class="description"><?php esc_html_e( 'Do not put personal information about members of the public in notes.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
				</p>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save decision', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	/**
	 * The current assignee's choice when they are not in the "Assigned to" list: their name, and a
	 * note when they can no longer use Foliosift (another role now, or a deleted account).
	 *
	 * @param int $user_id Assignee.
	 * @return string Plain text.
	 */
	private static function unlisted_assignee_label( $user_id ) {
		$name = Triage::user_name( $user_id );
		if ( Triage::is_assignable( $user_id ) ) {
			return $name;
		}
		/* translators: %s: name of the person the file is assigned to. */
		return sprintf( __( '%s (cannot use Foliosift now)', 'foliosift-pdf-accessibility-scanner' ), $name );
	}

	/**
	 * What the page says once the decision form is filled in with the suggestion.
	 *
	 * @param array<string, mixed> $evaluation From Suggestions::evaluate().
	 * @return string Plain text.
	 */
	private static function prefill_message( array $evaluation ) {
		return sprintf(
			/* translators: %s: the suggestion, such as "Fix". */
			__( 'The form is filled in with the suggestion: %s. Nothing is saved until you select Save decision.', 'foliosift-pdf-accessibility-scanner' ),
			Triage::suggestion_label( $evaluation['suggestion'], $evaluation['basis'] )
		);
	}

	/**
	 * The decision and basis radio groups, shared with the bulk "Set decision" form.
	 *
	 * @param string $prefix       ID prefix.
	 * @param string $decision     Selected decision, or '' for none.
	 * @param string $basis        Selected basis, or ''.
	 * @param bool   $with_default Whether "Not decided yet" is offered first.
	 * @return void
	 */
	public static function render_decision_fields( $prefix, $decision, $basis, $with_default ) {
		$decisions = $with_default ? Triage::DECISIONS : array( 'fix', 'probably_exempt', 'archive_candidate', 'undecided' );
		?>
		<fieldset class="softglaze-pdft-radio-group softglaze-pdft-decision-choice" data-softglaze-pdft-decision-choice>
			<legend><?php esc_html_e( 'Decision', 'foliosift-pdf-accessibility-scanner' ); ?></legend>
			<?php foreach ( $decisions as $value ) : ?>
				<?php $field = $prefix . '-' . str_replace( '_', '-', $value ); ?>
				<span class="softglaze-pdft-radio">
					<input type="radio" id="<?php echo esc_attr( $field ); ?>" name="softglaze_pdft_decision" value="<?php echo esc_attr( $value ); ?>"<?php checked( $decision, $value ); ?> />
					<label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( Triage::decision_label( $value ) ); ?></label>
				</span>
			<?php endforeach; ?>
		</fieldset>
		<fieldset class="softglaze-pdft-radio-group softglaze-pdft-basis-choice" data-softglaze-pdft-basis-choice aria-describedby="<?php echo esc_attr( $prefix . '-basis-help' ); ?>">
			<legend><?php esc_html_e( 'Basis (only for Probably exempt)', 'foliosift-pdf-accessibility-scanner' ); ?></legend>
			<?php foreach ( Triage::BASES as $value ) : ?>
				<?php $field = $prefix . '-basis-' . str_replace( '_', '-', $value ); ?>
				<span class="softglaze-pdft-radio">
					<input type="radio" id="<?php echo esc_attr( $field ); ?>" name="softglaze_pdft_basis" value="<?php echo esc_attr( $value ); ?>"<?php checked( $basis, $value ); ?> />
					<label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( ucfirst( Triage::basis_label( $value ) ) ); ?></label>
				</span>
			<?php endforeach; ?>
			<p id="<?php echo esc_attr( $prefix . '-basis-help' ); ?>" class="description"><?php esc_html_e( 'Which exception your organisation relies on. Another exception needs a note that explains it.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * The add-a-note form and the history, newest first. Nothing here edits or deletes a row.
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return void
	 */
	private function render_history( array $row ) {
		$id   = (int) $row['id'];
		$rows = ( new Log_Repository() )->for_document( $id, self::HISTORY_LIMIT );
		?>
		<section id="softglaze-pdft-history" class="softglaze-pdft-card softglaze-pdft-document-history" aria-labelledby="softglaze-pdft-history-title">
			<h2 id="softglaze-pdft-history-title"><?php esc_html_e( 'Notes and history', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php self::render_notice( 'history' ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="softglaze-pdft-note-form">
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::NOTE_ACTION ); ?>" />
				<input type="hidden" name="softglaze_pdft_id" value="<?php echo esc_attr( (string) $id ); ?>" />
				<?php wp_nonce_field( Actions::document_nonce( 'note', $id ), '_wpnonce', false ); ?>
				<p class="softglaze-pdft-field">
					<label for="softglaze-pdft-note"><?php esc_html_e( 'Add a note', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<textarea id="softglaze-pdft-note" name="softglaze_pdft_note" rows="4" maxlength="<?php echo esc_attr( (string) Log_Repository::NOTE_MAX ); ?>" aria-describedby="softglaze-pdft-note-help"></textarea>
					<span id="softglaze-pdft-note-help" class="description"><?php esc_html_e( 'Do not put personal information about members of the public in notes. Notes cannot be edited or deleted; to correct one, add another.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
				</p>
				<p><button type="submit" class="button"><?php esc_html_e( 'Add note', 'foliosift-pdf-accessibility-scanner' ); ?></button></p>
			</form>
			<h3><?php esc_html_e( 'History', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php esc_html_e( 'No change has been recorded for this file yet.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php else : ?>
				<ol class="softglaze-pdft-history">
					<?php foreach ( $rows as $entry ) : ?>
						<li>
							<p class="softglaze-pdft-history-meta">
								<time datetime="<?php echo esc_attr( str_replace( ' ', 'T', (string) $entry['created_gmt'] ) . 'Z' ); ?>"><?php echo esc_html( Signal_Badges::date_text( $entry['created_gmt'], true ) ); ?></time>,
								<?php echo esc_html( Triage::user_name( $entry['user_id'] ) ); ?>
								<?php if ( ! empty( $entry['batch_id'] ) ) : ?>
									<span class="softglaze-pdft-note"><?php esc_html_e( '(part of a bulk change)', 'foliosift-pdf-accessibility-scanner' ); ?></span>
								<?php endif; ?>
							</p>
							<?php $what = self::history_text( $entry ); ?>
							<?php if ( '' !== $what ) : ?>
								<p class="softglaze-pdft-history-what"><?php echo esc_html( $what ); ?></p>
							<?php endif; ?>
							<?php if ( null !== $entry['note'] && '' !== (string) $entry['note'] ) : ?>
								<div class="softglaze-pdft-history-note"><?php echo wp_kses_post( wpautop( esc_html( (string) $entry['note'] ) ) ); ?></div>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * What one history row records, as a sentence.
	 *
	 * @param array<string, string|null> $entry Log row.
	 * @return string Plain text.
	 */
	private static function history_text( array $entry ) {
		$from = (string) $entry['from_value'];
		$to   = (string) $entry['to_value'];
		switch ( $entry['event'] ) {
			case 'triage':
				return sprintf(
					/* translators: 1: previous decision, 2: new decision. */
					__( 'Decision changed from %1$s to %2$s.', 'foliosift-pdf-accessibility-scanner' ),
					self::decision_text( $from ),
					self::decision_text( $to )
				);
			case 'basis':
				return sprintf(
					/* translators: 1: previous basis, 2: new basis. */
					__( 'Basis changed from %1$s to %2$s.', 'foliosift-pdf-accessibility-scanner' ),
					'' === $from ? __( 'none', 'foliosift-pdf-accessibility-scanner' ) : Triage::basis_label( $from ),
					'' === $to ? __( 'none', 'foliosift-pdf-accessibility-scanner' ) : Triage::basis_label( $to )
				);
			case 'status':
				return sprintf(
					/* translators: 1: previous status, 2: new status. */
					__( 'Status changed from %1$s to %2$s.', 'foliosift-pdf-accessibility-scanner' ),
					Triage::status_label( $from ),
					Triage::status_label( $to )
				);
			case 'assignee':
				return '' === $to
					? __( 'No longer assigned to anybody.', 'foliosift-pdf-accessibility-scanner' )
					/* translators: %s: name of the person. */
					: sprintf( __( 'Assigned to %s.', 'foliosift-pdf-accessibility-scanner' ), Triage::user_name( $to ) );
			case 'answer':
				$question = (string) strtok( $to, ':' );
				return sprintf(
					/* translators: 1: question, such as "Q2 (kept only for reference)". 2: previous answer. 3: new answer. */
					__( 'Answer to %1$s changed from %2$s to %3$s.', 'foliosift-pdf-accessibility-scanner' ),
					Triage::question_name( $question ),
					Triage::answer_label( (string) substr( $from, strlen( $question ) + 1 ) ),
					Triage::answer_label( (string) substr( $to, strlen( $question ) + 1 ) )
				);
			case 'posted_override':
				return '' === $to
					? __( 'Posted date set back to the upload date (or the date Foliosift first found the file).', 'foliosift-pdf-accessibility-scanner' )
					/* translators: %s: date. */
					: sprintf( __( 'Posted date set to %s.', 'foliosift-pdf-accessibility-scanner' ), Signal_Badges::date_text( $to ) );
			case 'scan':
				return __( 'Foliosift read the file again and found that its content changed. Editing a document can affect whether an exception applies.', 'foliosift-pdf-accessibility-scanner' );
			case 'bulk':
				return __( 'Queued to be read again (bulk action Re-analyse).', 'foliosift-pdf-accessibility-scanner' );
		}
		return '';
	}

	/**
	 * A logged decision value (`decision` or `decision/basis`) as text.
	 *
	 * @param string $value Logged value.
	 * @return string
	 */
	private static function decision_text( $value ) {
		$parts = explode( '/', $value, 2 );
		return Triage::decision_label( $parts[0], isset( $parts[1] ) ? $parts[1] : null );
	}

	/**
	 * Extra links that other code adds to the detail view (blueprint section 18; none in 1.0).
	 *
	 * @param array<string, string|null> $row Document row.
	 * @return void
	 */
	private function render_actions( array $row ) {
		/**
		 * Filters the extra links shown on a document's detail view.
		 *
		 * @param array $actions Links, each array( 'url' => string, 'label' => string ).
		 * @param array $row     The document row.
		 */
		$actions = apply_filters( 'softglaze_pdft_document_actions', array(), $row );
		$links   = array();
		foreach ( is_array( $actions ) ? $actions : array() as $action ) {
			if ( is_array( $action ) && isset( $action['url'], $action['label'] ) && is_string( $action['url'] ) && is_string( $action['label'] ) && '' !== $action['label'] ) {
				$links[] = $action;
			}
		}
		if ( empty( $links ) ) {
			return;
		}
		?>
		<section class="softglaze-pdft-card softglaze-pdft-document-actions" aria-labelledby="softglaze-pdft-actions-title">
			<h2 id="softglaze-pdft-actions-title"><?php esc_html_e( 'More actions', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<ul>
				<?php foreach ( $links as $link ) : ?>
					<li><a href="<?php echo esc_url( $link['url'] ); ?>"><?php echo esc_html( $link['label'] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * The result of a detail-view form after its redirect, in the section of that form.
	 *
	 * @param string $section questions, decision or history.
	 * @return void
	 */
	private static function render_notice( $section ) {
		// Read-only view state: the key only chooses which sentence is shown after the redirect, so it carries no nonce; it is allow-listed below.
		$notice = isset( $_GET['softglaze_pdft_notice'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		if ( ! isset( self::NOTICES[ $section ] ) || ! in_array( $notice, self::NOTICES[ $section ], true ) ) {
			return;
		}

		$messages = array(
			'answers_saved'          => __( 'Your answers were saved, and the suggestion was worked out again.', 'foliosift-pdf-accessibility-scanner' ),
			'answers_unchanged'      => __( 'Nothing changed: the answers were already as you sent them.', 'foliosift-pdf-accessibility-scanner' ),
			'answers_invalid'        => __( 'An answer was not one of the choices, so nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'posted_invalid'         => __( 'The posted date must be a date from 1990 until today, so nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'decision_saved'         => __( 'The decision and status were saved and recorded in the history.', 'foliosift-pdf-accessibility-scanner' ),
			'decision_unchanged'     => __( 'Nothing changed: the decision and status were already as you sent them.', 'foliosift-pdf-accessibility-scanner' ),
			'decision_invalid'       => __( 'A value was not one of the choices, so nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'basis_required'         => __( 'Choose the basis for Probably exempt. Nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'note_required'          => __( 'Another exception needs a note that explains it. Nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'decision_note_too_long' => __( 'The note is longer than 2,000 characters. Nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'assignee_invalid'       => __( 'Files can be assigned only to people who can use Foliosift. Nothing was saved.', 'foliosift-pdf-accessibility-scanner' ),
			'note_added'             => __( 'The note was added to the history.', 'foliosift-pdf-accessibility-scanner' ),
			'note_empty'             => __( 'Write the note first. Nothing was added.', 'foliosift-pdf-accessibility-scanner' ),
			'note_too_long'          => __( 'The note is longer than 2,000 characters. Nothing was added.', 'foliosift-pdf-accessibility-scanner' ),
		);
		$success  = in_array( $notice, array( 'answers_saved', 'decision_saved', 'note_added' ), true );
		$neutral  = in_array( $notice, array( 'answers_unchanged', 'decision_unchanged' ), true );
		$class    = $success ? 'notice-success' : ( $neutral ? 'notice-info' : 'notice-error' );
		?>
		<div class="notice inline <?php echo esc_attr( $class ); ?>">
			<p><?php echo esc_html( $messages[ $notice ] ); ?></p>
		</div>
		<?php
	}

	/**
	 * A badge for a condition status: a check for met, a cross for not met, a dash for unknown.
	 *
	 * @param string $status met, not_met or unknown.
	 * @return string Escaped HTML.
	 */
	private static function status_badge( $status ) {
		$states = array(
			Classifier::MET     => 'yes',
			Classifier::NOT_MET => 'no',
			Classifier::UNKNOWN => 'unknown',
		);
		return Signal_Badges::badge( '', Classifier::status_label( $status ), isset( $states[ $status ] ) ? $states[ $status ] : 'unknown' );
	}

	/**
	 * Where a condition's status comes from, with the question it was answered in.
	 *
	 * @param array<string, mixed> $condition Condition from the classifier.
	 * @return string Plain text.
	 */
	private static function source_text( array $condition ) {
		$text = Classifier::source_label( $condition['source'] );
		if ( 'answer' === $condition['source'] && ! empty( $condition['question'] ) ) {
			/* translators: 1: "from your answer", 2: question, such as "Q2 (kept only for reference)". */
			$text = sprintf( __( '%1$s to %2$s', 'foliosift-pdf-accessibility-scanner' ), $text, Triage::question_name( $condition['question'] ) );
		}
		return $text;
	}

	/**
	 * A badge for a priority band with its score.
	 *
	 * @param string $band  high, medium or low.
	 * @param int    $score Score.
	 * @return string Escaped HTML.
	 */
	public static function band_badge( $band, $score ) {
		$states = array(
			'high'   => 'no',
			'medium' => 'partial',
			'low'    => 'info',
		);
		return Signal_Badges::badge(
			'',
			sprintf(
				/* translators: 1: band, such as "High priority", 2: score from 0 to 100. */
				__( '%1$s, %2$s of 100', 'foliosift-pdf-accessibility-scanner' ),
				Triage::band_label( $band ),
				number_format_i18n( $score )
			),
			isset( $states[ $band ] ) ? $states[ $band ] : 'info'
		);
	}
}
