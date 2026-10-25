<?php
/**
 * Media > PDF Accessibility screen.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Requirements;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin page and loads its stylesheet on that page only.
 */
final class Menu {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'softglaze-pdft';

	/**
	 * The hook suffix add_media_page() returned, compared on admin_enqueue_scripts.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * The Settings tab.
	 *
	 * @var Settings_Screen
	 */
	private $settings_screen;

	/**
	 * Creates the tab screens.
	 */
	public function __construct() {
		$this->settings_screen = new Settings_Screen();
	}

	/**
	 * Hooks the menu and the asset loader.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Adds Media > PDF Accessibility.
	 *
	 * @return void
	 */
	public function add_page() {
		$hook_suffix = add_media_page(
			__( 'Foliosift – PDF Accessibility Scanner', 'foliosift-pdf-accessibility-scanner' ),
			__( 'PDF Accessibility', 'foliosift-pdf-accessibility-scanner' ),
			Plugin::capability(),
			self::SLUG,
			array( $this, 'render_page' )
		);

		$this->hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
		if ( '' !== $this->hook_suffix ) {
			// The settings fields are needed only when this screen loads.
			add_action( 'load-' . $this->hook_suffix, array( $this->settings_screen, 'register_fields' ) );
		}
	}

	/**
	 * Loads the stylesheet on this plugin's screen and nowhere else.
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'softglaze-pdft-admin',
			SOFTGLAZE_PDFT_URL . 'assets/css/admin.css',
			array(),
			SOFTGLAZE_PDFT_VERSION
		);
	}

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'foliosift-pdf-accessibility-scanner' ) );
		}

		if ( 'settings' === self::current_tab() ) {
			$this->settings_screen->render();
			return;
		}

		// TODO(Phase 1b): the tabs bar (Overview, Settings) and the Overview tab replace this requirements view.
		$checks    = Requirements::checks();
		$available = Requirements::analysis_available();
		$notices   = self::third_party_notices();
		?>
		<div class="wrap softglaze-pdft-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<section class="softglaze-pdft-card softglaze-pdft-requirements <?php echo esc_attr( $available ? 'is-ok' : 'is-missing' ); ?>" aria-labelledby="softglaze-pdft-requirements-title">
				<h2 id="softglaze-pdft-requirements-title"><?php esc_html_e( 'Requirements', 'foliosift-pdf-accessibility-scanner' ); ?></h2>
				<p class="softglaze-pdft-status">
					<span class="dashicons <?php echo esc_attr( $available ? 'dashicons-yes-alt' : 'dashicons-warning' ); ?>" aria-hidden="true"></span>
					<?php
					if ( $available ) {
						esc_html_e( 'This server can read PDF files with the bundled parser.', 'foliosift-pdf-accessibility-scanner' );
					} else {
						esc_html_e( 'PDF analysis is off because a requirement below is missing.', 'foliosift-pdf-accessibility-scanner' );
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
			</section>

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

			<?php self::render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * The tab requested in the URL, limited to the tabs that exist.
	 *
	 * @return string '' for the default view.
	 */
	private static function current_tab() {
		// Read-only view state: the tab only chooses what is shown and changes nothing, so it carries no nonce; the value is allow-listed below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.

		return in_array( $tab, array( 'settings' ), true ) ? $tab : '';
	}

	/**
	 * Prints the not-legal-advice footer that every Foliosift screen carries (blueprint section 2.5).
	 *
	 * A div rather than a footer element: inside the main landmark of wp-admin, a footer
	 * element is exposed as a second contentinfo landmark (axe landmark-contentinfo-is-top-level).
	 *
	 * @return void
	 */
	public static function render_footer() {
		$ecfr = '<a href="' . esc_url( 'https://www.ecfr.gov/current/title-28/chapter-I/part-35/subpart-H' ) . '">eCFR</a>';
		$ada  = '<a href="' . esc_url( 'https://www.ada.gov/resources/2024-03-08-web-rule/' ) . '">ADA.gov</a>';
		?>
		<div class="softglaze-pdft-footer">
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: "eCFR", linked to the rule text in the Electronic Code of Federal Regulations. 2: "ADA.gov", linked to the Department of Justice fact sheet. */
						__( 'Foliosift helps you find, prioritise and document PDFs for remediation. It is not legal advice, and it does not make any document or website compliant with any law or standard. Suggestions are based on the rule text quoted on these screens and on the answers your staff give. Your organisation decides whether an exception applies. Check the current rule in the %1$s and at %2$s.', 'foliosift-pdf-accessibility-scanner' ),
						$ecfr,
						$ada
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>
		</div>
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
