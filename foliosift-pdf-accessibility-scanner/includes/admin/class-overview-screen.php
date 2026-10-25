<?php
/**
 * Overview tab of Media > PDF Accessibility.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Queue_Runner;
use SoftGlaze\PdfTriage\Requirements;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The scan box, the counts, the signal summary with the files that could not be read, and the
 * System box (blueprint section 11.2, the parts built in Phases 1b and 2b).
 *
 * Everything is printed by PHP and works without JavaScript: the buttons are admin-post forms.
 * admin.js then takes over the same buttons, sends one REST request at a time and updates the
 * elements that carry a data-softglaze-pdft-* attribute.
 */
final class Overview_Screen {

	/**
	 * Result keys the admin-post handler may pass back in softglaze_pdft_notice.
	 */
	const NOTICES = array( 'started', 'already_running', 'paused', 'already_paused', 'resumed', 'not_paused', 'not_running' );

	/**
	 * Prints the tab.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		$scan   = Scan_Status::summary( Queue_Runner::get_state() );
		$totals = Scan_Status::totals();
		?>
		<div class="wrap softglaze-pdft-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php Menu::render_tabs( 'overview' ); ?>
			<?php $this->render_notice(); ?>
			<?php $this->render_scan_box( $scan ); ?>
			<?php $this->render_counts( $totals ); ?>
			<?php $this->render_signals( $totals ); ?>
			<?php $this->render_unreadable( $totals ); ?>
			<?php $this->render_system_box( $scan ); ?>
			<?php $this->render_credits(); ?>
			<?php
			// TODO(Phase 5b): suggestion and decision breakdown, the "Highest priority" list and the rule profile box.
			Menu::render_footer();
			?>
		</div>
		<?php
	}

	/**
	 * Data for admin.js, printed before it with wp_add_inline_script().
	 *
	 * @return array<string, mixed>
	 */
	public static function script_data() {
		return array(
			'restUrl' => rest_url( 'softglaze-pdft/v1/scan' ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'scan'    => Scan_Status::summary( Queue_Runner::get_state() ),
			'totals'  => Scan_Status::totals(),
			'i18n'    => array(
				'stopped'        => __( 'This window could not reach the server three times in a row, so it stopped sending scan batches. The scan keeps its place on the server. Select Resume to try again, or reload the page.', 'foliosift-pdf-accessibility-scanner' ),
				'failed'         => __( 'The server did not answer this request. This window tries again shortly.', 'foliosift-pdf-accessibility-scanner' ),
				/* translators: %s: number of files. */
				'unreadableMore' => __( 'Files in these states not listed here: %s.', 'foliosift-pdf-accessibility-scanner' ),
			),
		);
	}

	/**
	 * The result of an admin-post action, after its redirect.
	 *
	 * @return void
	 */
	private function render_notice() {
		// Read-only view state: the key only chooses which sentence is shown after the redirect, so it carries no nonce; it is allow-listed below.
		$notice = isset( $_GET['softglaze_pdft_notice'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		if ( ! in_array( $notice, self::NOTICES, true ) ) {
			return;
		}

		$messages = array(
			'started'         => __( 'The scan has started. It runs in small background batches; this page shows the progress.', 'foliosift-pdf-accessibility-scanner' ),
			'paused'          => __( 'The scan is paused. Resume continues from the same place.', 'foliosift-pdf-accessibility-scanner' ),
			'resumed'         => __( 'The scan continues from where it was paused.', 'foliosift-pdf-accessibility-scanner' ),
			'already_running' => Scan_Status::result_note( 'already_running' ),
			'already_paused'  => Scan_Status::result_note( 'already_paused' ),
			'not_paused'      => Scan_Status::result_note( 'not_paused' ),
			'not_running'     => Scan_Status::result_note( 'not_running' ),
		);
		$success  = in_array( $notice, array( 'started', 'paused', 'resumed' ), true );
		?>
		<div class="notice inline <?php echo esc_attr( $success ? 'notice-success' : 'notice-info' ); ?>">
			<p><?php echo esc_html( $messages[ $notice ] ); ?></p>
		</div>
		<?php
	}

	/**
	 * State, progress bar, status line, times and the Start, Pause and Resume buttons.
	 *
	 * @param array<string, mixed> $scan From Scan_Status::summary().
	 * @return void
	 */
	private function render_scan_box( array $scan ) {
		$buttons = array(
			'start'  => array(
				'label'   => __( 'Start scan', 'foliosift-pdf-accessibility-scanner' ),
				'class'   => 'button button-primary',
				'visible' => $scan['idle'],
			),
			'pause'  => array(
				'label'   => __( 'Pause', 'foliosift-pdf-accessibility-scanner' ),
				'class'   => 'button',
				'visible' => $scan['running'],
			),
			'resume' => array(
				'label'   => __( 'Resume', 'foliosift-pdf-accessibility-scanner' ),
				'class'   => 'button button-primary',
				'visible' => $scan['paused'],
			),
		);
		?>
		<section id="softglaze-pdft-scan" class="softglaze-pdft-card softglaze-pdft-scan" aria-labelledby="softglaze-pdft-scan-title">
			<h2 id="softglaze-pdft-scan-title"><?php esc_html_e( 'Scan', 'foliosift-pdf-accessibility-scanner' ); ?></h2>

			<p class="softglaze-pdft-scan-state">
				<?php esc_html_e( 'Status:', 'foliosift-pdf-accessibility-scanner' ); ?>
				<strong data-softglaze-pdft-field="state_label"><?php echo esc_html( $scan['state_label'] ); ?></strong>
			</p>

			<p id="softglaze-pdft-progress-label" class="softglaze-pdft-progress-label" data-softglaze-pdft-field="progress_label"><?php echo esc_html( $scan['progress_label'] ); ?></p>
			<div class="softglaze-pdft-progress" role="progressbar" aria-labelledby="softglaze-pdft-progress-label" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) $scan['progress']['max'] ); ?>" aria-valuenow="<?php echo esc_attr( (string) $scan['progress']['value'] ); ?>" aria-valuetext="<?php echo esc_attr( $scan['progress']['text'] ); ?>">
				<progress class="softglaze-pdft-progress-bar" max="<?php echo esc_attr( (string) $scan['progress']['max'] ); ?>" value="<?php echo esc_attr( (string) $scan['progress']['value'] ); ?>" aria-hidden="true"></progress>
			</div>

			<p id="softglaze-pdft-scan-message" class="softglaze-pdft-scan-message" aria-live="polite"><?php echo esc_html( $scan['message'] ); ?></p>
			<p class="softglaze-pdft-scan-note" data-softglaze-pdft-field="note" hidden></p>

			<dl class="softglaze-pdft-facts">
				<dt><?php esc_html_e( 'Started', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd data-softglaze-pdft-field="started_text"><?php echo esc_html( '' === $scan['started_text'] ? __( 'Not started yet', 'foliosift-pdf-accessibility-scanner' ) : $scan['started_text'] ); ?></dd>
				<dt><?php esc_html_e( 'Last batch', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd data-softglaze-pdft-field="last_tick_text"><?php echo esc_html( '' === $scan['last_tick_text'] ? __( 'None yet', 'foliosift-pdf-accessibility-scanner' ) : $scan['last_tick_text'] ); ?></dd>
				<dt><?php esc_html_e( 'Last full scan', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd data-softglaze-pdft-field="last_full_scan_text"><?php echo esc_html( $scan['last_full_scan_text'] ); ?></dd>
			</dl>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="softglaze-pdft-scan-form">
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::SCAN_ACTION ); ?>" />
				<?php wp_nonce_field( Actions::SCAN_NONCE ); ?>
				<?php foreach ( $buttons as $value => $button ) : ?>
					<button type="submit" name="<?php echo esc_attr( Actions::SCAN_FIELD ); ?>" value="<?php echo esc_attr( $value ); ?>" class="<?php echo esc_attr( $button['class'] ); ?>" data-softglaze-pdft-button="<?php echo esc_attr( $value ); ?>"<?php echo $button['visible'] ? '' : ' hidden'; ?>><?php echo esc_html( $button['label'] ); ?></button>
				<?php endforeach; ?>
			</form>

			<div class="softglaze-pdft-scan-stopped" role="alert" hidden>
				<p data-softglaze-pdft-field="stopped"></p>
				<button type="button" class="button button-primary" data-softglaze-pdft-button="retry"><?php esc_html_e( 'Resume', 'foliosift-pdf-accessibility-scanner' ); ?></button>
			</div>

			<p class="description">
				<?php esc_html_e( 'A scan runs in small batches: in the background through WP-Cron, and from this window while it is open, one batch at a time. Every file is read on this server only.', 'foliosift-pdf-accessibility-scanner' ); ?>
			</p>
			<noscript>
				<p class="description"><?php esc_html_e( 'JavaScript is off, so this page does not update by itself. Reload it to see the progress of the background batches.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			</noscript>
		</section>
		<?php
	}

	/**
	 * PDFs found by source, how they are used, and documents by scan status.
	 *
	 * @param array{found: int, sources: array<string, int>, statuses: array<string, int>, usage: array<string, int>} $totals From Scan_Status::totals().
	 * @return void
	 */
	private function render_counts( array $totals ) {
		$sources = array(
			'found' => array( __( 'In total', 'foliosift-pdf-accessibility-scanner' ), $totals['found'] ),
		);
		foreach ( Scan_Status::SOURCES as $source ) {
			$sources[ 'source:' . $source ] = array( Scan_Status::source_label( $source ), isset( $totals['sources'][ $source ] ) ? (int) $totals['sources'][ $source ] : 0 );
		}
		$usage    = array(
			'usage:active'        => array( __( 'Used on published pages', 'foliosift-pdf-accessibility-scanner' ), (int) $totals['usage']['active'] ),
			'usage:inactive_only' => array( __( 'Linked only from drafts, private pages, the archive area or inactive widgets', 'foliosift-pdf-accessibility-scanner' ), (int) $totals['usage']['inactive_only'] ),
			'usage:none'          => array( __( 'No link to it found on this site', 'foliosift-pdf-accessibility-scanner' ), (int) $totals['usage']['none'] ),
		);
		$statuses = array();
		foreach ( $totals['statuses'] as $status => $count ) {
			$statuses[ 'status:' . $status ] = array( Scan_Status::status_label( $status ), $count );
		}
		if ( ! isset( $statuses['status:missing'] ) ) {
			$statuses['status:missing'] = array( Scan_Status::status_label( 'missing' ), 0 );
		}
		?>
		<div class="softglaze-pdft-columns">
			<section class="softglaze-pdft-card" aria-labelledby="softglaze-pdft-found-title">
				<h2 id="softglaze-pdft-found-title"><?php esc_html_e( 'PDF files found', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
				<?php $this->render_stat_list( $sources ); ?>
			</section>
			<section class="softglaze-pdft-card" aria-labelledby="softglaze-pdft-usage-title">
				<h2 id="softglaze-pdft-usage-title"><?php esc_html_e( 'Where the files are used', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
				<?php $this->render_stat_list( $usage ); ?>
				<p class="description"><?php esc_html_e( 'Use counts links from published posts and pages outside the archive area, published menu links and block widgets placed in a sidebar. Being attached to a post is listed, but is not counted as use.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			</section>
			<section class="softglaze-pdft-card" aria-labelledby="softglaze-pdft-status-title">
				<h2 id="softglaze-pdft-status-title"><?php esc_html_e( 'Analysis status', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
				<?php $this->render_stat_list( $statuses ); ?>
			</section>
		</div>
		<?php
	}

	/**
	 * The signal summary of the files read so far (blueprint section 11.2), with the section 2.5
	 * sentence under it.
	 *
	 * @param array<string, mixed> $totals From Scan_Status::totals().
	 * @return void
	 */
	private function render_signals( array $totals ) {
		$signals = $totals['signals'];
		$items   = array(
			'analysed'         => __( 'Files read (analysed)', 'foliosift-pdf-accessibility-scanner' ),
			'tagged'           => __( 'Tagged: structure tags present and marked as tagged', 'foliosift-pdf-accessibility-scanner' ),
			'partly_tagged'    => __( 'Partly tagged: only one of the two', 'foliosift-pdf-accessibility-scanner' ),
			'untagged'         => __( 'Untagged', 'foliosift-pdf-accessibility-scanner' ),
			'likely_scanned'   => __( 'Likely scanned: no text layer found, images present', 'foliosift-pdf-accessibility-scanner' ),
			'missing_title'    => __( 'Missing title', 'foliosift-pdf-accessibility-scanner' ),
			'missing_language' => __( 'Missing language', 'foliosift-pdf-accessibility-scanner' ),
			'forms'            => __( 'With form fields', 'foliosift-pdf-accessibility-scanner' ),
			'encrypted'        => __( 'Encrypted', 'foliosift-pdf-accessibility-scanner' ),
			'unreadable'       => __( 'Not read, for any reason (listed below)', 'foliosift-pdf-accessibility-scanner' ),
		);
		$list    = array();
		foreach ( $items as $key => $label ) {
			$list[ 'signal:' . $key ] = array( $label, isset( $signals[ $key ] ) ? (int) $signals[ $key ] : 0 );
		}
		$off = Requirements::analysis_message();
		?>
		<section class="softglaze-pdft-card softglaze-pdft-signals" aria-labelledby="softglaze-pdft-signals-title">
			<h2 id="softglaze-pdft-signals-title"><?php esc_html_e( 'Signals', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php if ( '' !== $off ) : ?>
				<p class="softglaze-pdft-analysis-off"><strong><?php echo esc_html( $off ); ?></strong></p>
			<?php endif; ?>
			<?php $this->render_stat_list( $list ); ?>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of pages. */
						_n( 'The text layer is checked on the first %d page of each file (Settings, Analysis limits).', 'The text layer is checked on the first %d pages of each file (Settings, Analysis limits).', (int) Settings::get( 'sample_pages' ), 'foliosift-pdf-accessibility-scanner' ),
						(int) Settings::get( 'sample_pages' )
					)
				);
				?>
			</p>
			<p class="softglaze-pdft-signal-note"><?php esc_html_e( 'Signals are automated reads of the file\'s structure. A PDF can show every signal and still have problems that only a manual check finds, such as reading order, alternative text, table structure and colour contrast.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</section>
		<?php
	}

	/**
	 * The files that could not be read, with the reason of each (the first 20).
	 *
	 * @param array<string, mixed> $totals From Scan_Status::totals().
	 * @return void
	 */
	private function render_unreadable( array $totals ) {
		$items = $totals['unreadable'];
		$more  = max( 0, (int) $totals['signals']['unreadable'] - count( $items ) );
		?>
		<section class="softglaze-pdft-card softglaze-pdft-unreadable" aria-labelledby="softglaze-pdft-unreadable-title">
			<h2 id="softglaze-pdft-unreadable-title"><?php esc_html_e( 'Files that could not be read', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p class="softglaze-pdft-unreadable-empty"<?php echo empty( $items ) ? '' : ' hidden'; ?>><?php esc_html_e( 'None so far. Files that are damaged, not PDF files, too large or need more memory are listed here with the reason.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<ul class="softglaze-pdft-unreadable-list" data-softglaze-pdft-list="unreadable"<?php echo empty( $items ) ? ' hidden' : ''; ?>>
				<?php foreach ( $items as $item ) : ?>
					<li>
						<?php if ( '' !== $item['edit_url'] ) : ?>
							<a class="softglaze-pdft-file" href="<?php echo esc_url( $item['edit_url'] ); ?>"><?php echo esc_html( $item['name'] ); ?></a>
						<?php else : ?>
							<span class="softglaze-pdft-file"><?php echo esc_html( $item['name'] ); ?></span>
						<?php endif; ?>
						<span class="softglaze-pdft-file-status"><?php echo esc_html( $item['status'] ); ?></span>
						<span class="softglaze-pdft-file-reason"><?php echo esc_html( $item['reason'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="description" data-softglaze-pdft-field="unreadable_more"<?php echo $more > 0 ? '' : ' hidden'; ?>>
				<?php
				/* translators: %s: number of files. */
				echo esc_html( sprintf( __( 'Files in these states not listed here: %s.', 'foliosift-pdf-accessibility-scanner' ), number_format_i18n( $more ) ) );
				?>
			</p>
		</section>
		<?php
	}

	/**
	 * A list of labelled numbers.
	 *
	 * @param array<string, array{0: string, 1: int}> $items Count key => array( label, number ).
	 * @return void
	 */
	private function render_stat_list( array $items ) {
		?>
		<ul class="softglaze-pdft-stats">
			<?php foreach ( $items as $key => $item ) : ?>
				<li>
					<span class="softglaze-pdft-stat-label"><?php echo esc_html( $item[0] ); ?></span>
					<span class="softglaze-pdft-stat-number" data-softglaze-pdft-count="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( number_format_i18n( $item[1] ) ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * Requirements, limits, memory and WP-Cron (blueprint section 11.2, System box).
	 *
	 * @param array<string, mixed> $scan From Scan_Status::summary().
	 * @return void
	 */
	private function render_system_box( array $scan ) {
		$checks    = Requirements::checks();
		$available = Requirements::analysis_available();
		$budget    = new Queue_Runner();
		$cron_off  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		?>
		<section class="softglaze-pdft-card softglaze-pdft-requirements <?php echo esc_attr( $available ? 'is-ok' : 'is-missing' ); ?>" aria-labelledby="softglaze-pdft-system-title">
			<h2 id="softglaze-pdft-system-title"><?php esc_html_e( 'System', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<p class="softglaze-pdft-status">
				<span class="dashicons <?php echo esc_attr( $available ? 'dashicons-yes-alt' : 'dashicons-warning' ); ?>" aria-hidden="true"></span>
				<?php
				if ( $available ) {
					esc_html_e( 'This server can read PDF files with the bundled parser.', 'foliosift-pdf-accessibility-scanner' );
				} else {
					echo esc_html( Requirements::analysis_message() );
				}
				?>
			</p>
			<ul class="softglaze-pdft-checklist">
				<?php foreach ( $checks as $check ) : ?>
					<li class="<?php echo esc_attr( $check['met'] ? 'is-met' : 'is-missing' ); ?>">
						<span class="dashicons <?php echo esc_attr( $check['met'] ? 'dashicons-yes' : 'dashicons-no' ); ?>" aria-hidden="true"></span>
						<span class="softglaze-pdft-check-label"><?php echo esc_html( $check['label'] ); ?>:</span>
						<strong><?php echo $check['met'] ? esc_html__( 'Available', 'foliosift-pdf-accessibility-scanner' ) : esc_html__( 'Missing', 'foliosift-pdf-accessibility-scanner' ); ?></strong>
						<span class="softglaze-pdft-check-help"><?php echo esc_html( $check['help'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<dl class="softglaze-pdft-facts">
				<dt><?php esc_html_e( 'Largest file read in full', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: size in megabytes. */
							__( '%d MB (Settings, Analysis limits)', 'foliosift-pdf-accessibility-scanner' ),
							(int) Settings::get( 'max_parse_mb' )
						)
					);
					?>
				</dd>
				<dt><?php esc_html_e( 'PHP memory limit', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd><?php echo esc_html( (string) ini_get( 'memory_limit' ) ); ?></dd>
				<dt><?php esc_html_e( 'Time per batch', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: seconds for a background batch, 2: seconds for a batch sent from this screen. */
							__( 'Up to %1$s seconds in the background and %2$s seconds from this screen.', 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( $budget->time_budget( 'cron' ) ),
							number_format_i18n( $budget->time_budget( 'rest' ) )
						)
					);
					?>
				</dd>
				<dt><?php esc_html_e( 'Background batches (WP-Cron)', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd>
					<span data-softglaze-pdft-field="next_tick_text"><?php echo esc_html( $scan['next_tick_text'] ); ?></span>
					<?php if ( $cron_off ) : ?>
						<span class="softglaze-pdft-check-help"><?php esc_html_e( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so background batches run only when the server itself calls wp-cron.php. A scan also continues while this screen is open.', 'foliosift-pdf-accessibility-scanner' ); ?></span>
					<?php endif; ?>
				</dd>
			</dl>
		</section>
		<?php
	}

	/**
	 * The bundled libraries, from licenses/third-party-notices.txt.
	 *
	 * @return void
	 */
	private function render_credits() {
		// The About tab will carry these once a phase builds it; no phase names it yet, so they stay on Overview.
		$notices = self::third_party_notices();
		?>
		<section class="softglaze-pdft-card softglaze-pdft-credits" aria-labelledby="softglaze-pdft-credits-title">
			<h2 id="softglaze-pdft-credits-title"><?php esc_html_e( 'Bundled libraries', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php if ( empty( $notices ) ) : ?>
				<p><?php esc_html_e( 'The file licenses/third-party-notices.txt is missing from the plugin folder.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php else : ?>
				<?php foreach ( $notices as $lines ) : ?>
					<?php if ( 1 === count( $lines ) ) : ?>
						<p><?php echo esc_html( $lines[0] ); ?></p>
					<?php else : ?>
						<h3><?php echo esc_html( $lines[0] ); ?></h3>
						<ul class="softglaze-pdft-credit-list">
							<?php foreach ( array_slice( $lines, 1 ) as $line ) : ?>
								<li><?php echo esc_html( $line ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				<?php endforeach; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Reads licenses/third-party-notices.txt as blocks of non-empty lines.
	 *
	 * The file's first block is its own title, which the screen replaces with a translated heading.
	 *
	 * @return array<int, string[]>
	 */
	private static function third_party_notices() {
		if ( ! is_readable( plugin_dir_path( SOFTGLAZE_PDFT_FILE ) . 'licenses/third-party-notices.txt' ) ) {
			return array();
		}

		$text = file_get_contents( plugin_dir_path( SOFTGLAZE_PDFT_FILE ) . 'licenses/third-party-notices.txt' );
		if ( false === $text ) {
			return array();
		}

		$blocks = array();
		foreach ( preg_split( '/\n\s*\n/', str_replace( "\r\n", "\n", trim( $text ) ) ) as $block ) {
			$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $block ) ), 'strlen' ) );
			if ( ! empty( $lines ) ) {
				$blocks[] = $lines;
			}
		}

		return array_slice( $blocks, 1 );
	}
}
