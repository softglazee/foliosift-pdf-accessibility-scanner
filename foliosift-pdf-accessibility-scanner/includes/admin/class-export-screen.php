<?php
/**
 * Export tab of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The export form (blueprint section 11.6): which files the export holds, the column picker,
 * the byte order mark, the section 2.5 footer directly above the button, and a GET form to
 * admin-post.php with its nonce. The file is built only when the form is sent.
 */
final class Export_Screen {

	/**
	 * Prints the tab.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		// Read-only view state: the filters only choose which files the form will export, so they carry no nonce; Document_Query allow-lists every value.
		$view    = Document_Query::from_request();
		$filters = Csv_Exporter::filter_args( $view );
		$count   = count( ( new Document_Query( $view ) )->ids() );
		?>
		<div class="wrap softglaze-pdft-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'export' ); ?>
			<?php self::render_notice(); ?>
			<h2><?php esc_html_e( 'Export to CSV', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p><?php esc_html_e( 'The file lists the PDF files of the view below, one row per file, with their signals, where they are used, the suggestion, your decision, status and last note. It opens in Excel, LibreOffice and other spreadsheet programs.', 'foliosift-pdf-accessibility-scanner' ); ?></p>

			<section class="softglaze-pdft-card softglaze-pdft-export-files" aria-labelledby="softglaze-pdft-export-files-title">
				<h3 id="softglaze-pdft-export-files-title"><?php esc_html_e( 'Files in this export', 'foliosift-pdf-accessibility-scanner' ); ?></h3>
				<?php self::render_summary( $view ); ?>
				<p class="softglaze-pdft-export-count">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of files. */
							_n( '%s file will be exported.', '%s files will be exported.', $count, 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( $count )
						)
					);
					?>
				</p>
				<p><a href="<?php echo esc_url( Menu::documents_url( $filters ) ); ?>"><?php esc_html_e( 'Choose other files on the Documents tab', 'foliosift-pdf-accessibility-scanner' ); ?></a></p>
			</section>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="softglaze-pdft-export-form">
				<input type="hidden" name="action" value="<?php echo esc_attr( Csv_Exporter::ACTION ); ?>" />
				<?php wp_nonce_field( Csv_Exporter::NONCE, '_wpnonce', false ); ?>
				<?php foreach ( $filters as $name => $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
				<?php endforeach; ?>

				<fieldset class="softglaze-pdft-card softglaze-pdft-export-columns" aria-describedby="softglaze-pdft-export-columns-help">
					<legend><?php esc_html_e( 'Columns', 'foliosift-pdf-accessibility-scanner' ); ?></legend>
					<p class="description" id="softglaze-pdft-export-columns-help"><?php esc_html_e( 'Clear the columns you do not need. The first row of the file names each column as shown in brackets.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
					<input type="hidden" name="columns[]" value="<?php echo esc_attr( Csv_Exporter::NO_COLUMN ); ?>" />
					<ul class="softglaze-pdft-column-list">
						<?php
						foreach ( Csv_Exporter::columns() as $column ) :
							$id = 'softglaze-pdft-column-' . str_replace( '_', '-', $column );
							?>
							<li>
								<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="columns[]" value="<?php echo esc_attr( $column ); ?>"<?php checked( true ); ?> />
								<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( Csv_Exporter::column_label( $column ) ); ?> <code>(<?php echo esc_html( $column ); ?>)</code></label>
							</li>
						<?php endforeach; ?>
					</ul>
				</fieldset>

				<fieldset class="softglaze-pdft-card softglaze-pdft-export-options" aria-describedby="softglaze-pdft-export-bom-help">
					<legend><?php esc_html_e( 'Byte order mark', 'foliosift-pdf-accessibility-scanner' ); ?></legend>
					<?php // The hidden field sends off when the box is unticked; a ticked box sends on after it, and the last value wins. ?>
					<input type="hidden" name="bom" value="off" />
					<input type="checkbox" id="softglaze-pdft-export-bom" name="bom" value="on"<?php checked( (bool) Settings::get( 'csv_bom' ) ); ?> />
					<label for="softglaze-pdft-export-bom"><?php esc_html_e( 'Start the file with a UTF-8 byte order mark', 'foliosift-pdf-accessibility-scanner' ); ?></label>
					<p class="description" id="softglaze-pdft-export-bom-help"><?php esc_html_e( 'Excel uses it to show accented and non-Latin characters correctly. Leave it out for tools that expect plain UTF-8. The default comes from Settings.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
				</fieldset>

				<p class="description">
					<?php
					$zone = wp_timezone_string();
					// A site set to a UTC offset has no zone name, only "+02:00".
					$zone = 1 === preg_match( '/^[+-]/', $zone ) ? 'UTC' . $zone : $zone;
					echo esc_html(
						sprintf(
							/* translators: %s: the site's time zone, such as "America/Chicago" or "UTC+02:00". */
							__( 'Dates in columns whose names end in _gmt are in UTC; the other dates are in the site\'s time zone (%s). A cell that would start with =, +, -, @, a tab or a line break starts with an apostrophe instead, so spreadsheet programs show it as text. Yes and no values, statuses and suggestions use the same short English keys in every language.', 'foliosift-pdf-accessibility-scanner' ),
							$zone
						)
					);
					?>
				</p>

				<?php Menu::render_footer(); ?>

				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Download CSV', 'foliosift-pdf-accessibility-scanner' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'No file is saved on the server: the CSV goes straight to your browser.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			</form>
		</div>
		<?php
	}

	/**
	 * The filters of the view in plain words, or a sentence saying the export holds every file.
	 *
	 * @param array<string, mixed> $view Sanitized view state.
	 * @return void
	 */
	private static function render_summary( array $view ) {
		$items = array();
		if ( '' !== $view['s'] ) {
			$items[] = array( __( 'File name or title', 'foliosift-pdf-accessibility-scanner' ), $view['s'] );
		}
		foreach ( Documents_Screen::filter_choices() as $name => $choice ) {
			if ( '' !== $view[ $name ] && isset( $choice['options'][ $view[ $name ] ] ) ) {
				$items[] = array( $choice['label'], $choice['options'][ $view[ $name ] ] );
			}
		}
		if ( 'yes' === $view['differs'] ) {
			$items[] = array( __( 'Decision differs from suggestion', 'foliosift-pdf-accessibility-scanner' ), __( 'Yes', 'foliosift-pdf-accessibility-scanner' ) );
		}
		if ( '' !== $view['posted_from'] ) {
			$items[] = array( __( 'Posted from', 'foliosift-pdf-accessibility-scanner' ), $view['posted_from'] );
		}
		if ( '' !== $view['posted_to'] ) {
			$items[] = array( __( 'Posted to', 'foliosift-pdf-accessibility-scanner' ), $view['posted_to'] );
		}

		if ( empty( $items ) ) {
			?>
			<p><?php esc_html_e( 'Every file in the list: no filter is set.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php
			return;
		}
		?>
		<p><?php esc_html_e( 'The files that match all of these filters:', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		<ul class="softglaze-pdft-export-filters">
			<?php foreach ( $items as $item ) : ?>
				<li><span class="softglaze-pdft-export-filter-name"><?php echo esc_html( $item[0] ); ?>:</span> <?php echo esc_html( $item[1] ); ?></li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The message after the export link came back without a column.
	 *
	 * @return void
	 */
	private static function render_notice() {
		// Read-only view state: the key only chooses which sentence is shown after the redirect, so it carries no nonce; the value is allow-listed.
		$notice = isset( $_GET['softglaze_pdft_notice'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		if ( 'export_no_columns' !== $notice ) {
			return;
		}
		?>
		<div class="notice inline notice-warning">
			<p><?php esc_html_e( 'Choose at least one column for the file. Nothing was exported.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</div>
		<?php
	}
}
