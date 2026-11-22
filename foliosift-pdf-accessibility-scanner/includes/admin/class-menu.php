<?php
/**
 * Media > PDF Accessibility screen.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin page, routes its tabs and the document detail view, and loads its assets
 * on that page only.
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
		'overview'  => '',
		'documents' => 'documents',
		'settings'  => 'settings',
		'export'    => 'export',
		'about'     => 'about',
	);

	/**
	 * Result keys of our admin-post redirects, removed from the address bar after the page loads
	 * so a reload does not repeat the message.
	 */
	const RESULT_ARGS = array( 'softglaze_pdft_notice', 'softglaze_pdft_count', 'softglaze_pdft_skipped' );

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
	 * The Documents tab.
	 *
	 * @var Documents_Screen
	 */
	private $documents_screen;

	/**
	 * The document detail view.
	 *
	 * @var Document_Screen
	 */
	private $document_screen;

	/**
	 * The Settings tab.
	 *
	 * @var Settings_Screen
	 */
	private $settings_screen;

	/**
	 * The confirmation forms of the bulk actions.
	 *
	 * @var Bulk_Screen
	 */
	private $bulk_screen;

	/**
	 * The Export tab.
	 *
	 * @var Export_Screen
	 */
	private $export_screen;

	/**
	 * The About tab.
	 *
	 * @var About_Screen
	 */
	private $about_screen;

	/**
	 * Creates the tab screens.
	 */
	public function __construct() {
		$this->overview_screen  = new Overview_Screen();
		$this->documents_screen = new Documents_Screen();
		$this->document_screen  = new Document_Screen();
		$this->settings_screen  = new Settings_Screen();
		$this->bulk_screen      = new Bulk_Screen();
		$this->export_screen    = new Export_Screen();
		$this->about_screen     = new About_Screen();
	}

	/**
	 * Hooks the menu, the asset loader and the per-page Screen Option.
	 *
	 * The Screen Option filter is added here, before admin_init: core saves Screen Options in
	 * set_screen_options(), which wp-admin/admin.php calls before admin_init.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'set_screen_option_' . Documents_Screen::PER_PAGE_OPTION, array( Documents_Screen::class, 'save_per_page' ), 10, 3 );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_query_args' ) );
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
			add_action( 'load-' . $this->hook_suffix, array( $this, 'load_screen' ) );
		}
	}

	/**
	 * Runs on load-{hook} of our screen, before any output: what the shown tab needs from
	 * WordPress before the page header is printed (settings fields, Screen Options, list columns).
	 *
	 * @return void
	 */
	public function load_screen() {
		if ( '' !== self::current_view() ) {
			return;
		}

		$tab = self::current_tab();
		if ( 'settings' === $tab ) {
			$this->settings_screen->register_fields();
		} elseif ( 'documents' === $tab ) {
			$this->documents_screen->load();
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

		$view     = self::current_view();
		$overview = '' === $view && 'overview' === self::current_tab();
		// The script drives the scan on Overview and fills the decision forms on the detail and bulk views.
		if ( ! $overview && '' === $view ) {
			return;
		}

		wp_enqueue_script(
			'softglaze-pdft-admin',
			SOFTGLAZE_PDFT_URL . 'assets/js/admin.js',
			array(),
			SOFTGLAZE_PDFT_VERSION,
			array( 'in_footer' => true )
		);
		if ( $overview ) {
			wp_add_inline_script(
				'softglaze-pdft-admin',
				'window.softglazePdftScan = ' . wp_json_encode( Overview_Screen::script_data() ) . ';',
				'before'
			);
		}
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

		if ( 'document' === self::current_view() ) {
			$this->document_screen->render( self::current_document_id() );
			return;
		}
		if ( 'bulk' === self::current_view() ) {
			$this->bulk_screen->render();
			return;
		}

		$tab = self::current_tab();
		if ( 'settings' === $tab ) {
			$this->settings_screen->render();
			return;
		}
		if ( 'documents' === $tab ) {
			$this->documents_screen->render();
			return;
		}
		if ( 'export' === $tab ) {
			$this->export_screen->render();
			return;
		}
		if ( 'about' === $tab ) {
			$this->about_screen->render();
			return;
		}
		$extra = self::extra_tabs();
		if ( isset( $extra[ $tab ] ) ) {
			self::render_extra_tab( $tab, $extra[ $tab ] );
			return;
		}

		$this->overview_screen->render();
	}

	/**
	 * Tabs added through the softglaze_pdft_admin_tabs filter, after the built-in ones.
	 *
	 * @return array<string, array{label: string, callback: callable}>
	 */
	public static function extra_tabs() {
		/**
		 * Filters the extra tabs of Media > PDF Accessibility.
		 *
		 * Inert in 1.0: the plugin adds no callback. Each entry adds one tab after About. The key is
		 * the tab's value in the address (`tab=<key>`, passed through sanitize_key()), `label` the
		 * text of the tab (escaped when printed) and `callback` prints the tab's content between
		 * the tabs bar and the footer, after the screen has checked the plugin capability. The
		 * built-in tabs cannot be removed, renamed or replaced; an entry with a built-in key, an
		 * empty label or no callable callback is ignored.
		 *
		 * @param array<string, array{label: string, callback: callable}> $tabs Extra tabs. Default empty.
		 */
		$filtered = apply_filters( 'softglaze_pdft_admin_tabs', array() );

		$tabs = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $key => $tab ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || isset( self::TABS[ $key ] ) || in_array( $key, self::TABS, true ) || ! is_array( $tab ) ) {
				continue;
			}
			if ( ! isset( $tab['label'], $tab['callback'] ) || ! is_string( $tab['label'] ) || '' === trim( $tab['label'] ) || ! is_callable( $tab['callback'] ) ) {
				continue;
			}
			$tabs[ $key ] = array(
				'label'    => $tab['label'],
				'callback' => $tab['callback'],
			);
		}
		return $tabs;
	}

	/**
	 * Prints a tab added through the softglaze_pdft_admin_tabs filter.
	 *
	 * @param string                                   $key Tab key.
	 * @param array{label: string, callback: callable} $tab The tab.
	 * @return void
	 */
	private static function render_extra_tab( $key, array $tab ) {
		?>
		<div class="wrap softglaze-pdft-wrap softglaze-pdft-extra-tab">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php self::render_tabs( $key ); ?>
			<?php call_user_func( $tab['callback'] ); ?>
			<?php self::render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * The tab requested in the URL, limited to the tabs that exist.
	 *
	 * @return string A key of TABS, or of extra_tabs().
	 */
	public static function current_tab() {
		// Read-only view state: the tab only chooses what is shown and changes nothing, so it carries no nonce; the value is allow-listed below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.

		$key = array_search( $tab, self::TABS, true );
		if ( false !== $key ) {
			return $key;
		}
		return '' !== $tab && array_key_exists( $tab, self::extra_tabs() ) ? $tab : 'overview';
	}

	/**
	 * The view requested in the URL: 'document' for the detail view, 'bulk' for a bulk
	 * confirmation form, '' otherwise.
	 *
	 * @return string
	 */
	public static function current_view() {
		// Read-only view state: the view only chooses what is shown, so it carries no nonce; the value is allow-listed below.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.

		return in_array( $view, array( 'document', 'bulk' ), true ) ? $view : '';
	}

	/**
	 * Whether the detail view was asked to pre-fill its decision form with the suggestion (the
	 * "Record this suggestion as our decision" link without JavaScript).
	 *
	 * @return bool
	 */
	public static function wants_prefill() {
		// Read-only view state: it only pre-selects form controls and saves nothing, so it carries no nonce; the value is allow-listed.
		$prefill = isset( $_GET['prefill'] ) ? sanitize_key( wp_unslash( $_GET['prefill'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, allow-listed.

		return 'suggestion' === $prefill;
	}

	/**
	 * The document ID requested for the detail view.
	 *
	 * @return int 0 when none.
	 */
	public static function current_document_id() {
		// Read-only view state: the ID only chooses which document is shown, so it carries no nonce; the screen checks that the row exists.
		return isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state, absint.
	}

	/**
	 * Address of a tab.
	 *
	 * @param string               $tab  A key of TABS.
	 * @param array<string, mixed> $args More query arguments, already allow-listed.
	 * @return string Not escaped.
	 */
	public static function tab_url( $tab, array $args = array() ) {
		$url = admin_url( 'upload.php?page=' . self::SLUG );
		if ( isset( self::TABS[ $tab ] ) && '' !== self::TABS[ $tab ] ) {
			$url = add_query_arg( 'tab', self::TABS[ $tab ], $url );
		} elseif ( ! isset( self::TABS[ $tab ] ) && array_key_exists( $tab, self::extra_tabs() ) ) {
			$url = add_query_arg( 'tab', $tab, $url );
		}
		return empty( $args ) ? $url : add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), $url );
	}

	/**
	 * Address of the Documents tab for a view.
	 *
	 * @param array<string, mixed> $view View state; only allow-listed values that differ from the default are kept.
	 * @return string Not escaped.
	 */
	public static function documents_url( array $view = array() ) {
		return self::tab_url( 'documents', Document_Query::view_args( $view ) );
	}

	/**
	 * Address of a document's detail view.
	 *
	 * @param int $document_id Document ID.
	 * @return string Not escaped.
	 */
	public static function document_url( $document_id ) {
		return add_query_arg(
			array(
				'view' => 'document',
				'id'   => absint( $document_id ),
			),
			admin_url( 'upload.php?page=' . self::SLUG )
		);
	}

	/**
	 * Address of a bulk action's confirmation form for selected documents.
	 *
	 * @param string               $kind One of Actions::BULK_KINDS.
	 * @param int[]                $ids  Document IDs.
	 * @param array<string, mixed> $view List view to return to.
	 * @return string Not escaped.
	 */
	public static function bulk_url( $kind, array $ids, array $view = array() ) {
		return self::tab_url(
			'documents',
			array_merge(
				Document_Query::view_args( $view ),
				// The selection is not named `ids`: core lists that key in wp_removable_query_args(), so wp-admin would drop it from the address bar and a reload would show no files.
				array(
					'view'      => 'bulk',
					'bulk'      => sanitize_key( $kind ),
					'documents' => implode( ',', array_map( 'absint', $ids ) ),
				)
			)
		);
	}

	/**
	 * Adds our result keys to the arguments wp-admin removes from the address bar.
	 *
	 * @param string[] $args Removable query arguments.
	 * @return string[]
	 */
	public static function removable_query_args( $args ) {
		return array_merge( (array) $args, self::RESULT_ARGS );
	}

	/**
	 * Prints the tabs bar.
	 *
	 * @param string $current Key of the tab being shown.
	 * @param bool   $exact   False when a page inside the tab is shown (the detail view): the tab
	 *                        is marked as the current section, not as the current page.
	 * @return void
	 */
	public static function render_tabs( $current, $exact = true ) {
		$labels = array(
			'overview'  => __( 'Overview', 'foliosift-pdf-accessibility-scanner' ),
			'documents' => __( 'Documents', 'foliosift-pdf-accessibility-scanner' ),
			'settings'  => __( 'Settings', 'foliosift-pdf-accessibility-scanner' ),
			'export'    => __( 'Export', 'foliosift-pdf-accessibility-scanner' ),
			'about'     => __( 'About', 'foliosift-pdf-accessibility-scanner' ),
		);
		foreach ( self::extra_tabs() as $key => $tab ) {
			$labels[ $key ] = $tab['label'];
		}
		?>
		<nav class="nav-tab-wrapper wp-clearfix softglaze-pdft-tabs" aria-label="<?php esc_attr_e( 'Foliosift sections', 'foliosift-pdf-accessibility-scanner' ); ?>">
			<?php
			foreach ( array_keys( $labels ) as $key ) :
				$active = $key === $current;
				?>
				<a href="<?php echo esc_url( self::tab_url( $key ) ); ?>" class="nav-tab<?php echo $active ? ' nav-tab-active' : ''; ?>"<?php echo $active ? ' aria-current="' . esc_attr( $exact ? 'page' : 'true' ) . '"' : ''; ?>><?php echo esc_html( $labels[ $key ] ); ?></a>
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

	/**
	 * Prints the sentence that goes under every signal summary (blueprint section 2.5).
	 *
	 * @return void
	 */
	public static function render_signal_note() {
		?>
		<p class="softglaze-pdft-signal-note"><?php esc_html_e( 'Signals are automated reads of the file\'s structure. A PDF can show every signal and still have problems that only a manual check finds, such as reading order, alternative text, table structure and colour contrast.', 'foliosift-pdf-accessibility-scanner' ); ?></p>
		<?php
	}
}
