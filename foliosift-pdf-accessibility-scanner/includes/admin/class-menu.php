<?php
/**
 * Media > PDF Accessibility screen.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin page, routes its tabs and loads its assets on that page only.
 */
final class Menu {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'softglaze-pdft';

	/**
	 * Tabs that exist, in the order of the tabs bar: key => URL value of `tab` ('' for the default).
	 */
	const TABS = array(
		'overview' => '',
		'settings' => 'settings',
	);

	/**
	 * The hook suffix add_media_page() returned, compared on admin_enqueue_scripts.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * The Overview tab.
	 *
	 * @var Overview_Screen
	 */
	private $overview_screen;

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
		$this->overview_screen = new Overview_Screen();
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
	 * Loads the stylesheet on this plugin's screen and nowhere else, and the scan script on its
	 * Overview tab only.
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

		if ( 'overview' !== self::current_tab() ) {
			return;
		}

		wp_enqueue_script(
			'softglaze-pdft-admin',
			SOFTGLAZE_PDFT_URL . 'assets/js/admin.js',
			array(),
			SOFTGLAZE_PDFT_VERSION,
			array( 'in_footer' => true )
		);
		wp_add_inline_script(
			'softglaze-pdft-admin',
			'window.softglazePdftScan = ' . wp_json_encode( Overview_Screen::script_data() ) . ';',
			'before'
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

		$this->overview_screen->render();
	}

	/**
	 * The tab requested in the URL, limited to the tabs that exist.
	 *
	 * @return string A key of TABS.
	 */
	public static function current_tab() {
		// Read-only view state: the tab only chooses what is shown and changes nothing, so it carries no nonce; the value is allow-listed below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.

		$key = array_search( $tab, self::TABS, true );
		return false === $key ? 'overview' : $key;
	}

	/**
	 * Prints the tabs bar.
	 *
	 * @param string $current Key of the tab being shown.
	 * @return void
	 */
	public static function render_tabs( $current ) {
		// TODO(Phase 4): Documents tab. TODO(Phase 6a): Export tab. No phase names the About tab yet.
		$labels = array(
			'overview' => __( 'Overview', 'foliosift-pdf-accessibility-scanner' ),
			'settings' => __( 'Settings', 'foliosift-pdf-accessibility-scanner' ),
		);
		?>
		<nav class="nav-tab-wrapper wp-clearfix softglaze-pdft-tabs" aria-label="<?php esc_attr_e( 'Foliosift sections', 'foliosift-pdf-accessibility-scanner' ); ?>">
			<?php
			foreach ( self::TABS as $key => $value ) :
				$url = admin_url( 'upload.php?page=' . self::SLUG );
				if ( '' !== $value ) {
					$url = add_query_arg( 'tab', $value, $url );
				}
				$active = $key === $current;
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="nav-tab<?php echo $active ? ' nav-tab-active' : ''; ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $labels[ $key ] ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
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
}
