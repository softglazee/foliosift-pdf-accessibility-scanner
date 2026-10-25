<?php
/**
 * Document detail view of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;
use SoftGlaze\PdfTriage\Usage_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One document: its facts, each signal with what it means and how to improve it, and where it
 * is used (blueprint section 11.4, the parts built in Phase 4).
 */
final class Document_Screen {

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
				$this->render_header( $row );
				$this->render_signals( $row );
				$this->render_usage( $row );
				// TODO(Phase 5b): exception checklists, the suggestion with its reasons and the "Record this suggestion as our decision" button, the decision and status form, notes and history, and the softglaze_pdft_document_actions buttons (blueprint sections 8.3, 8.6, 9, 11.4 and 18).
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
				$place  = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'foliosift-pdf-accessibility-scanner' );
				$object = get_post_type_object( $post->post_type );
				$type   = null === $object ? $post->post_type : $object->labels->singular_name;
				$edit   = get_edit_post_link( $post, 'raw' );
				if ( is_string( $edit ) && '' !== $edit ) {
					$links[] = array( $edit, __( 'Edit', 'foliosift-pdf-accessibility-scanner' ), $place );
				}
				if ( in_array( $post->post_status, array( 'publish', 'private' ), true ) && is_post_type_viewable( $post->post_type ) ) {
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
}
