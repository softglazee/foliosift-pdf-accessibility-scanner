<?php
/**
 * About tab of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the plugin does and does not do, the bundled libraries with their versions and licences,
 * and the official pages the quoted rule text comes from (blueprint section 11.7).
 *
 * The rule sources are plain links: the plugin never requests them. The library list is read
 * from licenses/third-party-notices.txt, the file that ships beside the libraries, and printed as
 * text.
 */
final class About_Screen {

	/**
	 * The notices file, relative to the plugin folder.
	 */
	const NOTICES_FILE = 'licenses/third-party-notices.txt';

	/**
	 * Prints the tab.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}
		?>
		<div class="wrap softglaze-pdft-wrap softglaze-pdft-about">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'about' ); ?>
			<?php $this->render_does(); ?>
			<?php $this->render_does_not(); ?>
			<?php $this->render_libraries(); ?>
			<?php $this->render_sources(); ?>
			<?php Menu::render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * What the plugin does.
	 *
	 * @return void
	 */
	private function render_does() {
		$items = array(
			__( 'Lists the PDF files in the Media Library, and the PDF files linked from posts, pages, menus, block widgets and templates.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Reads each file on this server: structure tags, title, document language, whether there is a text layer or only scanned images, page count, form fields, encryption and dates.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Shows where each file is used, and whether those pages are published.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Quotes the two exceptions of the U.S. Department of Justice rule (28 CFR 35.201), asks your staff the questions the plugin cannot answer from the site, and suggests fix, probably exempt or archive candidate with its reasons.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Keeps the decision, status, answers and dated notes your staff record for each file, with a history of every change.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Exports the list as a CSV file, and on a multisite network shows a report with the totals of every site.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Offers the same scan, counts and export in WP-CLI: wp softglaze-pdft scan, status, export and network-report.', 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<section class="softglaze-pdft-card" aria-labelledby="softglaze-pdft-about-does-title">
			<h2 id="softglaze-pdft-about-does-title"><?php esc_html_e( 'What Foliosift does', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p><?php esc_html_e( 'Foliosift helps your staff find, prioritise and document the PDF files on this site that need remediation.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php self::render_list( $items ); ?>
		</section>
		<?php
	}

	/**
	 * What the plugin does not do.
	 *
	 * @return void
	 */
	private function render_does_not() {
		$items = array(
			__( 'It does not fix, tag, OCR or convert PDF files.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'It does not decide whether an exception applies to a file. A suggestion is not a decision: your staff record every decision.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'It does not move, rename, replace or delete files or attachments.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'It does not download files from other websites. PDF files on other sites are listed, never requested.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'It sends no file and no data anywhere, and it collects nothing about visitors.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'It adds nothing to the public pages of your site.', 'foliosift-pdf-accessibility-scanner' ),
			__( 'Automated signals cannot find every problem in a file, such as reading order, alternative text, table structure and colour contrast. Those need a manual check.', 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<section class="softglaze-pdft-card" aria-labelledby="softglaze-pdft-about-not-title">
			<h2 id="softglaze-pdft-about-not-title"><?php esc_html_e( 'What Foliosift does not do', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php self::render_list( $items ); ?>
		</section>
		<?php
	}

	/**
	 * The bundled libraries, from the notices file.
	 *
	 * @return void
	 */
	private function render_libraries() {
		$blocks = self::notice_blocks();
		?>
		<section class="softglaze-pdft-card softglaze-pdft-credits" aria-labelledby="softglaze-pdft-credits-title">
			<h2 id="softglaze-pdft-credits-title"><?php esc_html_e( 'Bundled libraries', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php if ( empty( $blocks ) ) : ?>
				<p><?php esc_html_e( 'The file licenses/third-party-notices.txt is missing from the plugin folder.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'From licenses/third-party-notices.txt in the plugin folder. Each library keeps its own licence file beside its code.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
				<?php self::render_notices( $blocks ); ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The official pages behind the quoted rule text and the signals, as links only.
	 *
	 * @return void
	 */
	private function render_sources() {
		$ecfr    = 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/';
		$sources = array(
			array( $ecfr . 'subpart-H', __( 'eCFR: 28 CFR part 35, subpart H, web and mobile accessibility', 'foliosift-pdf-accessibility-scanner' ) ),
			array( $ecfr . 'section-35.104', __( 'eCFR: 28 CFR 35.104, definitions (archived web content, conventional electronic documents)', 'foliosift-pdf-accessibility-scanner' ) ),
			array( $ecfr . 'section-35.200', __( 'eCFR: 28 CFR 35.200, requirements and compliance dates', 'foliosift-pdf-accessibility-scanner' ) ),
			array( $ecfr . 'section-35.201', __( 'eCFR: 28 CFR 35.201, exceptions', 'foliosift-pdf-accessibility-scanner' ) ),
			array( 'https://www.ada.gov/resources/2024-03-08-web-rule/', __( 'ADA.gov: fact sheet of the U.S. Department of Justice on the web and mobile accessibility rule', 'foliosift-pdf-accessibility-scanner' ) ),
			array( 'https://www.w3.org/TR/WCAG21/', __( 'W3C: Web Content Accessibility Guidelines (WCAG) 2.1', 'foliosift-pdf-accessibility-scanner' ) ),
			array( 'https://www.w3.org/WAI/WCAG21/Techniques/', __( 'W3C: Techniques for WCAG 2.1, with the PDF techniques the signals refer to', 'foliosift-pdf-accessibility-scanner' ) ),
		);
		?>
		<section class="softglaze-pdft-card" aria-labelledby="softglaze-pdft-about-sources-title">
			<h2 id="softglaze-pdft-about-sources-title"><?php esc_html_e( 'Where the rule text comes from', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p><?php esc_html_e( 'The rule text quoted on the Settings tab and on each file\'s page is taken word for word from the Electronic Code of Federal Regulations (eCFR). Rules can change: check the current text at these official pages. They are links only; the plugin never requests them.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<ul class="softglaze-pdft-about-list">
				<?php foreach ( $sources as $source ) : ?>
					<li><a href="<?php echo esc_url( $source[0] ); ?>"><?php echo esc_html( $source[1] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * A bulleted list of sentences.
	 *
	 * @param string[] $items Sentences.
	 * @return void
	 */
	private static function render_list( array $items ) {
		?>
		<ul class="softglaze-pdft-about-list">
			<?php foreach ( $items as $item ) : ?>
				<li><?php echo esc_html( $item ); ?></li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The blocks of the shipped notices file, its title block left out.
	 *
	 * @return array<int, string[]>
	 */
	public static function notice_blocks() {
		$file = plugin_dir_path( SOFTGLAZE_PDFT_FILE ) . self::NOTICES_FILE;
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$text = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file shipped with the plugin.
		return false === $text ? array() : self::parse_notices( $text );
	}

	/**
	 * Splits a notices text into blocks of non-empty lines. The first block is the file's own
	 * title, which the screen replaces with a translated heading.
	 *
	 * @param string $text Text of the notices file.
	 * @return array<int, string[]>
	 */
	public static function parse_notices( $text ) {
		$blocks = array();
		foreach ( (array) preg_split( '/\n\s*\n/', str_replace( "\r\n", "\n", trim( (string) $text ) ) ) as $block ) {
			$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) $block ) ), 'strlen' ) );
			if ( ! empty( $lines ) ) {
				$blocks[] = $lines;
			}
		}
		return array_slice( $blocks, 1 );
	}

	/**
	 * Prints notice blocks as text: a one-line block as a paragraph, a longer one as a heading
	 * (the package and version) with its lines in a list.
	 *
	 * @param array<int, string[]> $blocks From parse_notices().
	 * @return void
	 */
	public static function render_notices( array $blocks ) {
		foreach ( $blocks as $lines ) {
			$lines = array_values( array_map( 'strval', (array) $lines ) );
			if ( empty( $lines ) ) {
				continue;
			}
			if ( 1 === count( $lines ) ) {
				?>
				<p><?php echo esc_html( $lines[0] ); ?></p>
				<?php
				continue;
			}
			?>
			<h3><?php echo esc_html( $lines[0] ); ?></h3>
			<ul class="softglaze-pdft-credit-list">
				<?php foreach ( array_slice( $lines, 1 ) as $line ) : ?>
					<li><?php echo esc_html( $line ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php
		}
	}
}
