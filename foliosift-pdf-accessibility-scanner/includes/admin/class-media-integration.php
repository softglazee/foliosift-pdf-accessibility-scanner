<?php
/**
 * Foliosift in the Media Library: the list column and the attachment details field.
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Installer;
use SoftGlaze\PdfTriage\Plugin;
use SoftGlaze\PdfTriage\Triage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "PDF triage" column of the Media Library list and a read-only summary in the attachment
 * details (blueprint section 11.8, F12). Both are shown to users with the plugin capability
 * only, because the link leads to the Foliosift screens.
 *
 * The values of a page of attachments come from one IN() query run in the_posts, so the
 * column adds exactly one query to the Media Library page whatever the number of rows.
 */
final class Media_Integration {

	/**
	 * Column key and attachment field key.
	 */
	const COLUMN = 'softglaze_pdft';

	/**
	 * Rows read for the current request, keyed by attachment ID. False marks a PDF that was
	 * looked up and has no row.
	 *
	 * @var array<int, array<string, string|null>|false>
	 */
	private static $rows = array();

	/**
	 * Hooks the column, the prefetch, the field and the stylesheet.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_filter( 'manage_media_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'the_posts', array( __CLASS__, 'on_the_posts' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'add_field' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Forgets the rows read in this request.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$rows = array();
	}

	/**
	 * Adds "PDF triage" before the Date column.
	 *
	 * @param array<string, string> $columns Media list columns.
	 * @return array<string, string>
	 */
	public static function add_column( $columns ) {
		$columns = (array) $columns;
		if ( ! current_user_can( Plugin::capability() ) ) {
			return $columns;
		}

		$label = __( 'PDF triage', 'foliosift-pdf-accessibility-scanner' );
		if ( ! isset( $columns['date'] ) ) {
			$columns[ self::COLUMN ] = $label;
			return $columns;
		}

		$out = array();
		foreach ( $columns as $key => $value ) {
			if ( 'date' === $key ) {
				$out[ self::COLUMN ] = $label;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Reads the rows of the PDFs in a page of attachments: the main query of the Media Library
	 * list, or the attachment query of the media modal (admin-ajax.php).
	 *
	 * @param \WP_Post[] $posts Posts found.
	 * @param \WP_Query  $query The query.
	 * @return \WP_Post[] Unchanged.
	 */
	public static function on_the_posts( $posts, $query ) {
		if ( ! is_array( $posts ) || empty( $posts ) || ! $query instanceof \WP_Query || ! is_admin() ) {
			return $posts;
		}

		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$listing = $query->is_main_query() && $screen instanceof \WP_Screen && 'upload' === $screen->id;
		$modal   = wp_doing_ajax() && 'attachment' === $query->get( 'post_type' );
		if ( ( $listing || $modal ) && current_user_can( Plugin::capability() ) ) {
			self::prefetch( $posts );
		}
		return $posts;
	}

	/**
	 * Reads the rows of the PDF attachments among $posts in one query.
	 *
	 * @param \WP_Post[] $posts Attachments.
	 * @return void
	 */
	public static function prefetch( array $posts ) {
		global $wpdb;

		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && 'attachment' === $post->post_type && 'application/pdf' === $post->post_mime_type && ! isset( self::$rows[ (int) $post->ID ] ) ) {
				$ids[] = (int) $post->ID;
			}
		}
		if ( empty( $ids ) || SOFTGLAZE_PDFT_DB_VERSION !== get_option( Installer::VERSION_OPTION ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one query for the whole page of attachments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, attachment_id, url, source, file_rel_path, scan_status, scan_error, is_tagged, title, lang, text_layer, likely_scanned, usage_active, usage_total, triage, triage_basis FROM %i WHERE attachment_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( Installer::table_name( 'documents' ) ), $ids )
			),
			ARRAY_A
		);

		foreach ( $ids as $id ) {
			self::$rows[ $id ] = false;
		}
		foreach ( (array) $rows as $row ) {
			self::$rows[ (int) $row['attachment_id'] ] = $row;
		}
	}

	/**
	 * Prints the column for one attachment: PDFs only, from the rows read for the page.
	 *
	 * @param string $column_name Column key.
	 * @param int    $post_id     Attachment ID.
	 * @return void
	 */
	public static function render_column( $column_name, $post_id ) {
		if ( self::COLUMN !== $column_name || 'application/pdf' !== get_post_mime_type( $post_id ) || ! current_user_can( Plugin::capability() ) ) {
			return;
		}

		$post_id = absint( $post_id );
		if ( ! isset( self::$rows[ $post_id ] ) ) {
			// Not part of a prefetched page (another plugin's list, for example): read this one row.
			$post = get_post( $post_id );
			self::prefetch( $post instanceof \WP_Post ? array( $post ) : array() );
		}
		$row = isset( self::$rows[ $post_id ] ) ? self::$rows[ $post_id ] : false;
		echo wp_kses( self::summary( $row, false ), Signal_Badges::allowed_html() );
	}

	/**
	 * Adds the read-only summary to the attachment details of a PDF (edit screen and media modal).
	 *
	 * @param array<string, mixed> $form_fields Attachment fields.
	 * @param \WP_Post|null        $post        Attachment.
	 * @return array<string, mixed>
	 */
	public static function add_field( $form_fields, $post ) {
		$form_fields = (array) $form_fields;
		if ( ! $post instanceof \WP_Post || 'application/pdf' !== $post->post_mime_type || ! current_user_can( Plugin::capability() ) ) {
			return $form_fields;
		}

		$id = (int) $post->ID;
		if ( ! isset( self::$rows[ $id ] ) ) {
			self::prefetch( array( $post ) );
		}
		$row = isset( self::$rows[ $id ] ) ? self::$rows[ $id ] : false;

		$form_fields[ self::COLUMN ] = array(
			'label'         => esc_html__( 'PDF triage', 'foliosift-pdf-accessibility-scanner' ),
			'input'         => 'html',
			'html'          => self::summary( $row, true ),
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);
		return $form_fields;
	}

	/**
	 * Loads the stylesheet on the Media Library and on the edit screen of a PDF attachment.
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}

		$load = 'upload.php' === $hook_suffix;
		if ( 'post.php' === $hook_suffix ) {
			$screen = get_current_screen();
			$post   = get_post();
			$load   = $screen instanceof \WP_Screen && 'attachment' === $screen->id && $post instanceof \WP_Post && 'application/pdf' === $post->post_mime_type;
		}
		if ( ! $load ) {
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
	 * The badges, a link to the detail view and, in the field, the title read from the file.
	 *
	 * @param array<string, string|null>|false $row  Document row, or false when the PDF is not listed.
	 * @param bool                             $full Whether to add the title and the use (attachment field).
	 * @return string Escaped HTML.
	 */
	private static function summary( $row, $full ) {
		if ( false === $row ) {
			return '<div class="softglaze-pdft-media"><p class="softglaze-pdft-media-empty">' . esc_html__( 'Not listed yet. Start a scan on Media > PDF Accessibility to read this file.', 'foliosift-pdf-accessibility-scanner' ) . '</p></div>';
		}

		$name  = Signal_Badges::file_name( $row );
		$html  = '<div class="softglaze-pdft-media">';
		$html .= Signal_Badges::badge_list( $row );
		if ( $full ) {
			$title = null !== $row['title'] && '' !== (string) $row['title'] ? (string) $row['title'] : '';
			$html .= '<p class="softglaze-pdft-media-line"><span class="softglaze-pdft-media-label">' . esc_html__( 'Title in the file:', 'foliosift-pdf-accessibility-scanner' ) . '</span> ';
			$html .= '' === $title ? esc_html__( 'none', 'foliosift-pdf-accessibility-scanner' ) : esc_html( $title );
			$html .= '</p>';
			$html .= '<p class="softglaze-pdft-media-line"><span class="softglaze-pdft-media-label">' . esc_html__( 'Used on:', 'foliosift-pdf-accessibility-scanner' ) . '</span> ';
			$html .= esc_html(
				sprintf(
					/* translators: 1: number of published places that link the file, 2: number of all places found. */
					__( '%1$s published, %2$s in total', 'foliosift-pdf-accessibility-scanner' ),
					number_format_i18n( (int) $row['usage_active'] ),
					number_format_i18n( (int) $row['usage_total'] )
				)
			);
			$html .= '</p>';
		}
		// The staff decision, in the column and in the field (blueprint section 11.8).
		$html .= '<p class="softglaze-pdft-media-line"><span class="softglaze-pdft-media-label">' . esc_html__( 'Decision:', 'foliosift-pdf-accessibility-scanner' ) . '</span> ' . esc_html( Triage::decision_label( $row['triage'], $row['triage_basis'] ) ) . '</p>';
		$html .= '<p class="softglaze-pdft-media-link"><a href="' . esc_url( Menu::document_url( (int) $row['id'] ) ) . '">';
		$html .= esc_html__( 'Foliosift details', 'foliosift-pdf-accessibility-scanner' );
		/* translators: %s: file name. */
		$html .= '<span class="screen-reader-text"> ' . esc_html( sprintf( __( 'of %s', 'foliosift-pdf-accessibility-scanner' ), $name ) ) . '</span>';
		$html .= '</a></p>';
		return $html . '</div>';
	}
}
