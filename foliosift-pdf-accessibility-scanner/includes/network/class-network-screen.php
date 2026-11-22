<?php
/**
 * Network Admin > Sites > PDF Accessibility report.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Network;

use SoftGlaze\PdfTriage\Admin\Menu;
use SoftGlaze\PdfTriage\Export\Csv_Exporter;
use SoftGlaze\PdfTriage\Scan_Status;
use SoftGlaze\PdfTriage\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The network report screen (blueprint sections 13 and 11.1), its forms and its CSV download.
 *
 * Exists only when the plugin is network-activated. The three forms (refresh, set up, queue a
 * scan) post to admin-post.php and run one batch of ten sites per request, so the screen works
 * without JavaScript; admin.js sends the same batches through the REST route one after another.
 * Every handler checks its nonce and manage_network_options, reads each field by name and
 * returns to this screen with wp_safe_redirect().
 */
final class Network_Screen {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'softglaze-pdft-network';

	/**
	 * The admin-post.php action of the batch forms.
	 */
	const ACTION = 'softglaze_pdft_network';

	/**
	 * Nonce action of the batch forms.
	 */
	const NONCE = 'softglaze_pdft_network';

	/**
	 * The admin-post.php action of the CSV download.
	 */
	const CSV_ACTION = 'softglaze_pdft_network_csv';

	/**
	 * Nonce action of the CSV download.
	 */
	const CSV_NONCE = 'softglaze_pdft_network_csv';

	/**
	 * Field that carries the task.
	 */
	const TASK_FIELD = 'softglaze_pdft_task';

	/**
	 * Field that carries the number of sites already done.
	 */
	const OFFSET_FIELD = 'softglaze_pdft_offset';

	/**
	 * The hook suffix add_submenu_page() returned, compared on admin_enqueue_scripts.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Hooks the menu page, its assets and its handlers, on a network where the plugin is
	 * network-activated only.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! Network_Report::available() ) {
			return;
		}
		add_action( 'network_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		// Logged-in users only: there is no admin_post_nopriv_ hook.
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_batch' ) );
		add_action( 'admin_post_' . self::CSV_ACTION, array( __CLASS__, 'handle_csv' ) );
	}

	/**
	 * Adds Sites > PDF Accessibility report.
	 *
	 * @return void
	 */
	public function add_page() {
		$hook_suffix       = add_submenu_page(
			'sites.php',
			__( 'Foliosift network report', 'foliosift-pdf-accessibility-scanner' ),
			__( 'PDF Accessibility report', 'foliosift-pdf-accessibility-scanner' ),
			Network_Report::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
	}

	/**
	 * The stored hook suffix ('' before add_page() ran or when the user may not see the page).
	 *
	 * @return string
	 */
	public function hook_suffix() {
		return $this->hook_suffix;
	}

	/**
	 * Loads the stylesheet and the script on this screen only. The hook suffix is compared, not
	 * the screen ID: in the network admin only the screen ID gains "-network".
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'softglaze-pdft-admin', SOFTGLAZE_PDFT_URL . 'assets/css/admin.css', array(), SOFTGLAZE_PDFT_VERSION );
		wp_enqueue_script( 'softglaze-pdft-admin', SOFTGLAZE_PDFT_URL . 'assets/js/admin.js', array(), SOFTGLAZE_PDFT_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script( 'softglaze-pdft-admin', 'window.softglazePdftNetwork = ' . wp_json_encode( self::script_data() ) . ';', 'before' );
	}

	/**
	 * Data for admin.js: the route, the REST nonce, where to go when a task is done, and the
	 * sentences it shows (translated here).
	 *
	 * @return array<string, mixed>
	 */
	public static function script_data() {
		return array(
			'restUrl'   => rest_url( 'softglaze-pdft/v1/network' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'reportUrl' => self::page_url(),
			'i18n'      => array(
				/* translators: 1: sites done so far, 2: all sites. */
				'progress' => __( 'Sites done: %1$s of %2$s.', 'foliosift-pdf-accessibility-scanner' ),
				'failed'   => __( 'The server did not answer this request. This window tries again shortly.', 'foliosift-pdf-accessibility-scanner' ),
				'stopped'  => __( 'This window could not reach the server three times in a row, so it stopped. The sites done so far are kept. Use the button again to continue.', 'foliosift-pdf-accessibility-scanner' ),
				'reload'   => __( 'Done. Loading the report again.', 'foliosift-pdf-accessibility-scanner' ),
			),
		);
	}

	/**
	 * Address of this screen.
	 *
	 * @param array<string, mixed> $args Query arguments, already allow-listed.
	 * @return string Not escaped.
	 */
	public static function page_url( array $args = array() ) {
		$url = network_admin_url( 'sites.php?page=' . self::SLUG );
		return empty( $args ) ? $url : add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), $url );
	}

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! Network_Report::can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		$report = Network_Report::cached();
		$rows   = null === $report ? array() : $report['rows'];
		$sites  = Network_Report::site_count();
		$pages  = max( 1, (int) ceil( count( $rows ) / Network_Report::PAGE ) );
		$paged  = min( $pages, max( 1, self::requested_page() ) );
		?>
		<div class="wrap softglaze-pdft-wrap softglaze-pdft-wide softglaze-pdft-network" id="softglaze-pdft-network">
			<h1><?php esc_html_e( 'Foliosift network report', 'foliosift-pdf-accessibility-scanner' ); ?></h1>
			<?php $this->render_status( $report, $rows, $sites ); ?>
			<?php
			if ( ! empty( $rows ) ) {
				$this->render_table( $rows, $paged );
				$this->render_pagination( $paged, $pages );
			}
			?>
			<section class="softglaze-pdft-card softglaze-pdft-network-export" aria-labelledby="softglaze-pdft-network-export-title">
				<h2 id="softglaze-pdft-network-export-title"><?php esc_html_e( 'Export', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
				<p><?php esc_html_e( 'The CSV file has the same columns as the table, one row per site and the totals row. It is built from the report shown here; no file is saved on the server.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
				<?php Menu::render_footer(); ?>
				<?php if ( ! empty( $rows ) ) : ?>
					<p><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', self::CSV_ACTION, admin_url( 'admin-post.php' ) ), self::CSV_NONCE ) ); ?>"><?php esc_html_e( 'Export network CSV', 'foliosift-pdf-accessibility-scanner' ); ?></a></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Refresh the report first; the CSV is built from it.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/**
	 * The page number asked for in the URL.
	 *
	 * @return int 1 or more.
	 */
	private static function requested_page() {
		// Read-only view state: the page number only chooses which rows are shown, so it carries no nonce; absint, then kept inside the pages that exist.
		$paged = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, absint and range-checked.
		return max( 1, $paged );
	}

	/**
	 * What the report holds, the result of the last form, the three forms and the progress region.
	 *
	 * @param array<string, mixed>|null        $report Cached report.
	 * @param array<int, array<string, mixed>> $rows   Its rows.
	 * @param int                              $sites  Sites in the network now.
	 * @return void
	 */
	private function render_status( $report, array $rows, $sites ) {
		$not_set_up = 0;
		foreach ( $rows as $row ) {
			if ( empty( $row['set_up'] ) ) {
				++$not_set_up;
			}
		}
		$stopped = null !== $report && null !== $report['next_offset'];
		?>
		<section class="softglaze-pdft-card softglaze-pdft-network-status" aria-labelledby="softglaze-pdft-network-status-title">
			<h2 id="softglaze-pdft-network-status-title"><?php esc_html_e( 'Report', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
			<?php $this->render_notice( $sites ); ?>
			<?php if ( null === $report ) : ?>
				<p><?php esc_html_e( 'No report yet. Refresh builds it: the totals of each site are read on that site, ten sites per request, and kept for 12 hours.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php elseif ( $stopped ) : ?>
				<p>
					<?php
					// The stopped refresh's own count; "Sites in the network" below keeps the count there is now.
					$of = max( (int) $report['total'], (int) $report['next_offset'] );
					echo esc_html(
						sprintf(
							/* translators: 1: sites done, 2: sites in the network. */
							_n( 'The last refresh stopped after %1$s of %2$s site. Continue it, or refresh the whole report again.', 'The last refresh stopped after %1$s of %2$s sites. Continue it, or refresh the whole report again.', $of, 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( (int) $report['next_offset'] ),
							number_format_i18n( $of )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<dl class="softglaze-pdft-facts">
				<dt><?php esc_html_e( 'Sites in the network', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( $sites ) ); ?></dd>
				<dt><?php esc_html_e( 'Sites in this report', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( count( $rows ) ) ); ?></dd>
				<dt><?php esc_html_e( 'Not set up yet', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd><?php echo esc_html( number_format_i18n( $not_set_up ) ); ?></dd>
				<dt><?php esc_html_e( 'Report built', 'foliosift-pdf-accessibility-scanner' ); ?></dt>
				<dd><?php echo esc_html( null === $report || '' === $report['finished_gmt'] ? __( 'Not yet', 'foliosift-pdf-accessibility-scanner' ) : self::date_text( $report['finished_gmt'] ) ); ?></dd>
			</dl>

			<div class="softglaze-pdft-network-actions">
				<?php
				self::render_form( 'refresh', 0, null === $report ? __( 'Build the report', 'foliosift-pdf-accessibility-scanner' ) : __( 'Refresh the report', 'foliosift-pdf-accessibility-scanner' ), true );
				if ( $stopped ) {
					self::render_form( 'refresh', (int) $report['next_offset'], __( 'Continue the refresh', 'foliosift-pdf-accessibility-scanner' ), false );
				}
				if ( $not_set_up > 0 ) {
					self::render_form( 'setup', 0, __( 'Set up on all sites', 'foliosift-pdf-accessibility-scanner' ), false );
				}
				self::render_form( 'queue', 0, __( 'Queue a scan on every site', 'foliosift-pdf-accessibility-scanner' ), false );
				?>
			</div>

			<div class="softglaze-pdft-network-progress" hidden>
				<p id="softglaze-pdft-network-progress-label" class="softglaze-pdft-progress-label"><?php esc_html_e( 'Sites done', 'foliosift-pdf-accessibility-scanner' ); ?></p>
				<div class="softglaze-pdft-progress" role="progressbar" aria-labelledby="softglaze-pdft-network-progress-label" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) max( 1, $sites ) ); ?>" aria-valuenow="0">
					<progress class="softglaze-pdft-progress-bar" max="<?php echo esc_attr( (string) max( 1, $sites ) ); ?>" value="0" aria-hidden="true"></progress>
				</div>
			</div>
			<p class="softglaze-pdft-network-message" aria-live="polite"></p>

			<?php if ( $not_set_up > 0 ) : ?>
				<p><?php esc_html_e( 'A site that is not set up yet has none of the plugin\'s tables. They are created on the site\'s first visit to its dashboard, or for every such site with "Set up on all sites".', 'foliosift-pdf-accessibility-scanner' ); ?></p>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Each form works on ten sites per request until every site is done. Set up creates the plugin\'s tables on sites that have none yet. Queue a scan starts a scan on each site, which then runs in that site\'s own background batches (WP-Cron). Every file is read on its own site\'s server; nothing is sent anywhere.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		</section>
		<?php
	}

	/**
	 * The result of a batch form after its redirect, and the Continue form while a task is not
	 * done. The keys are read-only view state.
	 *
	 * @param int $sites Sites in the network.
	 * @return void
	 */
	private function render_notice( $sites ) {
		// Read-only view state: these keys only choose the sentence and the Continue form shown after a redirect, so they carry no nonce; each is allow-listed or absint. The Continue form itself carries a nonce.
		$notice = isset( $_GET['softglaze_pdft_notice'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		$task   = isset( $_GET['softglaze_pdft_task'] ) ? sanitize_key( wp_unslash( $_GET['softglaze_pdft_task'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.
		$next   = isset( $_GET['softglaze_pdft_next'] ) ? absint( wp_unslash( $_GET['softglaze_pdft_next'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, absint.
		if ( ! in_array( $task, Network_Report::TASKS, true ) || ! in_array( $notice, array( $task . '_done', $task . '_partial' ), true ) ) {
			return;
		}

		if ( $task . '_partial' === $notice ) {
			?>
			<div class="notice inline notice-info">
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: sites done so far, 2: all sites. */
							__( 'Sites done: %1$s of %2$s. Continue with the next ten sites.', 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( min( $next, $sites ) ),
							number_format_i18n( $sites )
						)
					);
					?>
				</p>
				<?php self::render_form( $task, $next, __( 'Continue', 'foliosift-pdf-accessibility-scanner' ), true ); ?>
			</div>
			<?php
			return;
		}

		$messages = array(
			'refresh' => __( 'The report was refreshed for every site.', 'foliosift-pdf-accessibility-scanner' ),
			'setup'   => __( 'Every site now has the plugin\'s tables.', 'foliosift-pdf-accessibility-scanner' ),
			'queue'   => __( 'A scan was queued on every site that was not scanning already. Each runs in its own background batches; refresh the report later to see the results.', 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<div class="notice inline notice-success"><p><?php echo esc_html( $messages[ $task ] ); ?></p></div>
		<?php
	}

	/**
	 * One batch form.
	 *
	 * @param string $task    One of Network_Report::TASKS.
	 * @param int    $offset  Sites already done.
	 * @param string $label   Button text.
	 * @param bool   $primary Whether this is the main button.
	 * @return void
	 */
	private static function render_form( $task, $offset, $label, $primary ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="softglaze-pdft-network-form" data-softglaze-pdft-network-task="<?php echo esc_attr( $task ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( self::TASK_FIELD ); ?>" value="<?php echo esc_attr( $task ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( self::OFFSET_FIELD ); ?>" value="<?php echo esc_attr( (string) absint( $offset ) ); ?>" />
			<?php // The nonce input is written out: wp_nonce_field() gives every form on the page the same id. ?>
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>" />
			<button type="submit" class="<?php echo esc_attr( $primary ? 'button button-primary' : 'button' ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * The table of one page of sites, with the totals of all sites in its footer.
	 *
	 * @param array<int, array<string, mixed>> $rows  All rows.
	 * @param int                              $paged Page shown.
	 * @return void
	 */
	private function render_table( array $rows, $paged ) {
		$columns = self::columns();
		$first   = ( $paged - 1 ) * Network_Report::PAGE;
		$shown   = array_slice( $rows, $first, Network_Report::PAGE, true );
		$totals  = Network_Report::totals( $rows );
		?>
		<div class="softglaze-pdft-table-scroll" role="region" aria-labelledby="softglaze-pdft-network-caption" tabindex="0">
			<table class="widefat striped softglaze-pdft-network-table">
				<caption id="softglaze-pdft-network-caption">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: first site shown, 2: last site shown, 3: sites in the report. */
							__( 'PDF files on each site: sites %1$s to %2$s of %3$s', 'foliosift-pdf-accessibility-scanner' ),
							number_format_i18n( $first + 1 ),
							number_format_i18n( $first + count( $shown ) ),
							number_format_i18n( count( $rows ) )
						)
					);
					?>
				</caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Site', 'foliosift-pdf-accessibility-scanner' ); ?></th>
						<?php foreach ( $columns as $label ) : ?>
							<th scope="col"><?php echo esc_html( $label ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $shown as $row ) : ?>
						<tr>
							<th scope="row">
								<a href="<?php echo esc_url( (string) $row['admin_url'] ); ?>"><?php echo esc_html( '' === (string) $row['name'] ? __( '(no site title)', 'foliosift-pdf-accessibility-scanner' ) : (string) $row['name'] ); ?></a>
								<span class="softglaze-pdft-note"><?php echo esc_html( (string) $row['url'] ); ?></span>
							</th>
							<?php if ( empty( $row['set_up'] ) ) : ?>
								<td colspan="<?php echo esc_attr( (string) count( $columns ) ); ?>" class="softglaze-pdft-not-set-up"><?php esc_html_e( 'Not set up yet', 'foliosift-pdf-accessibility-scanner' ); ?></td>
							<?php else : ?>
								<?php foreach ( self::cells( $row ) as $cell ) : ?>
									<td><?php echo esc_html( $cell ); ?></td>
								<?php endforeach; ?>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<th scope="row">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: sites in the report, 2: sites set up. */
									__( 'All sites: %1$s (%2$s set up)', 'foliosift-pdf-accessibility-scanner' ),
									number_format_i18n( $totals['sites'] ),
									number_format_i18n( $totals['set_up'] )
								)
							);
							?>
						</th>
						<?php foreach ( self::cells( $totals, true ) as $cell ) : ?>
							<td><?php echo esc_html( $cell ); ?></td>
						<?php endforeach; ?>
					</tr>
				</tfoot>
			</table>
		</div>
		<?php
	}

	/**
	 * Column labels after the Site column, in the order of the CSV.
	 *
	 * @return array<string, string>
	 */
	private static function columns() {
		return array(
			'found'              => __( 'PDFs found', 'foliosift-pdf-accessibility-scanner' ),
			'analysed'           => __( 'Analysed', 'foliosift-pdf-accessibility-scanner' ),
			'untagged'           => __( 'Untagged', 'foliosift-pdf-accessibility-scanner' ),
			'likely_scanned'     => __( 'Likely scanned', 'foliosift-pdf-accessibility-scanner' ),
			'missing_title'      => __( 'Missing title', 'foliosift-pdf-accessibility-scanner' ),
			'missing_language'   => __( 'Missing language', 'foliosift-pdf-accessibility-scanner' ),
			'forms'              => __( 'With form fields', 'foliosift-pdf-accessibility-scanner' ),
			'fix'                => __( 'Suggested: fix', 'foliosift-pdf-accessibility-scanner' ),
			'probably_exempt'    => __( 'Suggested: probably exempt', 'foliosift-pdf-accessibility-scanner' ),
			'archive_candidate'  => __( 'Suggested: archive candidate', 'foliosift-pdf-accessibility-scanner' ),
			'undecided'          => __( 'Undecided', 'foliosift-pdf-accessibility-scanner' ),
			'decided_percent'    => __( 'Decided', 'foliosift-pdf-accessibility-scanner' ),
			'last_full_scan_gmt' => __( 'Last full scan', 'foliosift-pdf-accessibility-scanner' ),
			'scan_state'         => __( 'Scan', 'foliosift-pdf-accessibility-scanner' ),
		);
	}

	/**
	 * The text of each cell after the Site cell, for a site row or the totals row.
	 *
	 * @param array<string, mixed> $row    Site row, or the totals.
	 * @param bool                 $totals Whether this is the totals row (no date or state).
	 * @return string[]
	 */
	private static function cells( array $row, $totals = false ) {
		$cells = array();
		foreach ( array_keys( self::columns() ) as $key ) {
			if ( 'decided_percent' === $key ) {
				$cells[] = number_format_i18n( (int) $row[ $key ] ) . '%';
			} elseif ( 'last_full_scan_gmt' === $key ) {
				$cells[] = $totals ? '' : ( '' === (string) $row[ $key ] ? __( 'Never', 'foliosift-pdf-accessibility-scanner' ) : self::date_text( (string) $row[ $key ] ) );
			} elseif ( 'scan_state' === $key ) {
				$cells[] = $totals || ! in_array( $row[ $key ], Network_Report::SCAN_STATES, true ) ? '' : Scan_Status::state_label( 'idle' === $row[ $key ], 'paused' === $row[ $key ] );
			} else {
				$cells[] = number_format_i18n( (int) $row[ $key ] );
			}
		}
		return $cells;
	}

	/**
	 * Previous and next page links, when there is more than one page.
	 *
	 * @param int $paged Page shown.
	 * @param int $pages Pages.
	 * @return void
	 */
	private function render_pagination( $paged, $pages ) {
		if ( $pages < 2 ) {
			return;
		}
		?>
		<nav class="softglaze-pdft-network-pages" aria-label="<?php esc_attr_e( 'Pages of the network report', 'foliosift-pdf-accessibility-scanner' ); ?>">
			<?php if ( $paged > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( self::page_url( array( 'paged' => $paged - 1 ) ) ); ?>"><?php esc_html_e( 'Previous 100 sites', 'foliosift-pdf-accessibility-scanner' ); ?></a>
			<?php endif; ?>
			<span>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: page shown, 2: pages. */
						__( 'Page %1$s of %2$s', 'foliosift-pdf-accessibility-scanner' ),
						number_format_i18n( $paged ),
						number_format_i18n( $pages )
					)
				);
				?>
			</span>
			<?php if ( $paged < $pages ) : ?>
				<a class="button" href="<?php echo esc_url( self::page_url( array( 'paged' => $paged + 1 ) ) ); ?>"><?php esc_html_e( 'Next 100 sites', 'foliosift-pdf-accessibility-scanner' ); ?></a>
			<?php endif; ?>
		</nav>
		<?php
	}

	/**
	 * A stored UTC time in the network's date and time format.
	 *
	 * @param string $gmt MySQL datetime in UTC.
	 * @return string
	 */
	private static function date_text( $gmt ) {
		$timestamp = strtotime( $gmt . ' UTC' );
		if ( false === $timestamp ) {
			return '';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Handles a batch form, then returns to the screen.
	 *
	 * @return void
	 */
	public static function handle_batch() {
		wp_safe_redirect( self::process_batch_request() );
		exit;
	}

	/**
	 * Checks the request and runs one batch: POST only, a valid nonce, manage_network_options on a
	 * network where the plugin is network-activated, a task from the allow-list. Any failure stops
	 * in wp_die() and changes nothing.
	 *
	 * @return string The screen's address with the result.
	 */
	public static function process_batch_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs the form on the Foliosift network report.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 405 ) );
		}
		check_admin_referer( self::NONCE );
		if ( ! Network_Report::can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change the network report.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 403 ) );
		}

		$task   = isset( $_POST[ self::TASK_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::TASK_FIELD ] ) ) : '';
		$offset = isset( $_POST[ self::OFFSET_FIELD ] ) ? absint( wp_unslash( $_POST[ self::OFFSET_FIELD ] ) ) : 0;
		if ( ! in_array( $task, Network_Report::TASKS, true ) ) {
			wp_die( esc_html__( 'Unknown network action.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 400 ) );
		}

		$result = Network_Report::run_batch( $task, $offset );

		return self::page_url(
			array(
				'softglaze_pdft_notice' => $task . ( $result['done'] ? '_done' : '_partial' ),
				'softglaze_pdft_task'   => $task,
				'softglaze_pdft_next'   => $result['next_offset'],
			)
		);
	}

	/**
	 * Sends the network CSV.
	 *
	 * @return void
	 */
	public static function handle_csv() {
		$export = self::process_csv_request();

		Csv_Exporter::send_headers( $export['filename'] );
		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- output stream, not a file.
		if ( false !== $out ) {
			Network_Report::stream_csv( $out, $export['bom'] );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- output stream, not a file.
		}
		exit;
	}

	/**
	 * Checks the CSV request: a valid nonce first, then manage_network_options. Read only.
	 *
	 * @return array{filename: string, bom: bool}
	 */
	public static function process_csv_request() {
		check_admin_referer( self::CSV_NONCE );
		if ( ! Network_Report::can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export the network report.', 'foliosift-pdf-accessibility-scanner' ), esc_html__( 'Not allowed', 'foliosift-pdf-accessibility-scanner' ), array( 'response' => 403 ) );
		}

		return array(
			'filename' => Network_Report::filename(),
			'bom'      => (bool) Settings::get( 'csv_bom' ),
		);
	}
}
