<?php
/**
 * The Documents list (WP_List_Table).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage\Admin;

use SoftGlaze\PdfTriage\Classifier;
use SoftGlaze\PdfTriage\Document_Query;
use SoftGlaze\PdfTriage\Repository;
use SoftGlaze\PdfTriage\Triage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table', false ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists the documents table with the filters, search, sort and paging of Document_Query
 * (blueprint section 11.3).
 *
 * The table sits in a GET form (sort links, page number), while the row checkboxes and the
 * bulk-action select belong, through the HTML form attribute, to a separate POST form that
 * goes to admin-post.php. Forms cannot nest, and a bulk action changes state, so it must not
 * travel in the GET form.
 */
final class Documents_List_Table extends \WP_List_Table {

	/**
	 * ID of the POST form the checkboxes and the bulk-action controls belong to.
	 */
	const BULK_FORM = 'softglaze-pdft-bulk-form';

	/**
	 * The view being listed.
	 *
	 * @var Document_Query
	 */
	private $query;

	/**
	 * Page facts from the last prepare_items().
	 *
	 * @var array{total: int, pages: int, page: int, per_page: int}
	 */
	private $page_info = array(
		'total'    => 0,
		'pages'    => 1,
		'page'     => 1,
		'per_page' => Document_Query::PER_PAGE,
	);

	/**
	 * Creates the table for the current request's view.
	 *
	 * @param array<string, mixed> $args 'screen' (WP_Screen or ID) and 'query' (Document_Query).
	 */
	public function __construct( $args = array() ) {
		$screen = isset( $args['screen'] ) && $args['screen'] ? $args['screen'] : get_current_screen();
		parent::__construct(
			array(
				'singular' => 'softglaze-pdft-document',
				'plural'   => 'softglaze-pdft-documents',
				'ajax'     => false,
				'screen'   => $screen ? $screen : 'media_page_' . Menu::SLUG,
			)
		);
		$this->query = isset( $args['query'] ) && $args['query'] instanceof Document_Query ? $args['query'] : new Document_Query( Document_Query::from_request() );
	}

	/**
	 * The view being listed.
	 *
	 * @return Document_Query
	 */
	public function query() {
		return $this->query;
	}

	/**
	 * Page facts from the last prepare_items().
	 *
	 * @return array{total: int, pages: int, page: int, per_page: int}
	 */
	public function page_info() {
		return $this->page_info;
	}

	/**
	 * Columns (blueprint section 11.3, with Size added for sorting by file size).
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox" />',
			'file'       => __( 'File', 'foliosift-pdf-accessibility-scanner' ),
			'signals'    => __( 'Signals', 'foliosift-pdf-accessibility-scanner' ),
			'pages'      => __( 'Pages', 'foliosift-pdf-accessibility-scanner' ),
			'size'       => __( 'Size', 'foliosift-pdf-accessibility-scanner' ),
			'posted'     => __( 'Posted', 'foliosift-pdf-accessibility-scanner' ),
			'used'       => __( 'Used on', 'foliosift-pdf-accessibility-scanner' ),
			'suggestion' => __( 'Suggestion', 'foliosift-pdf-accessibility-scanner' ),
			'decision'   => __( 'Decision', 'foliosift-pdf-accessibility-scanner' ),
			'status'     => __( 'Status', 'foliosift-pdf-accessibility-scanner' ),
			'updated'    => __( 'Updated', 'foliosift-pdf-accessibility-scanner' ),
		);
	}

	/**
	 * Sortable columns; the first click sorts largest or newest first.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'suggestion' => array( 'priority_score', true ),
			'pages'      => array( 'page_count', true ),
			'size'       => array( 'file_size', true ),
			'posted'     => array( 'uploaded_gmt', true ),
			'used'       => array( 'usage_active', true ),
			'updated'    => array( 'updated_gmt', true ),
		);
	}

	/**
	 * The column that holds the row actions and stays visible on small screens.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'file';
	}

	/**
	 * The bulk actions (blueprint section 11.3). Each of the first four opens a confirmation form
	 * where staff choose the value; none of them applies the plugin's suggestions (D14).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array(
			'set_decision' => __( 'Set decision...', 'foliosift-pdf-accessibility-scanner' ),
			'set_status'   => __( 'Set status...', 'foliosift-pdf-accessibility-scanner' ),
			'set_answers'  => __( 'Set answers...', 'foliosift-pdf-accessibility-scanner' ),
			'assign'       => __( 'Assign...', 'foliosift-pdf-accessibility-scanner' ),
			'reanalyse'    => __( 'Re-analyse', 'foliosift-pdf-accessibility-scanner' ),
		);
	}

	/**
	 * Reads one page of the view.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page = min( Document_Query::MAX_PER_PAGE, max( 1, (int) $this->get_items_per_page( Documents_Screen::PER_PAGE_OPTION, Document_Query::PER_PAGE ) ) );
		$page     = $this->query->page( $per_page );

		$this->items     = $page['rows'];
		$this->page_info = array(
			'total'    => $page['total'],
			'pages'    => $page['pages'],
			'page'     => $page['page'],
			'per_page' => $page['per_page'],
		);
		$this->set_pagination_args(
			array(
				'total_items' => $page['total'],
				'per_page'    => $page['per_page'],
				'total_pages' => $page['pages'],
			)
		);
	}

	/**
	 * Adds our class to the table.
	 *
	 * @return string[]
	 */
	protected function get_table_classes() {
		return array_merge( parent::get_table_classes(), array( 'softglaze-pdft-documents-table' ) );
	}

	/**
	 * A caption for screen readers saying what the table holds, its order and the page.
	 *
	 * @return void
	 */
	public function print_table_description() {
		$args       = $this->query->args();
		$labels     = array(
			'priority_score' => __( 'priority', 'foliosift-pdf-accessibility-scanner' ),
			'file_size'      => __( 'file size', 'foliosift-pdf-accessibility-scanner' ),
			'page_count'     => __( 'number of pages', 'foliosift-pdf-accessibility-scanner' ),
			'uploaded_gmt'   => __( 'posted date', 'foliosift-pdf-accessibility-scanner' ),
			'usage_active'   => __( 'use on published pages', 'foliosift-pdf-accessibility-scanner' ),
			'updated_gmt'    => __( 'last change by staff', 'foliosift-pdf-accessibility-scanner' ),
		);
		$dated      = in_array( $args['orderby'], array( 'uploaded_gmt', 'updated_gmt' ), true );
		$descending = 'DESC' === $args['order'];
		if ( $dated ) {
			$direction = $descending ? __( 'newest first', 'foliosift-pdf-accessibility-scanner' ) : __( 'oldest first', 'foliosift-pdf-accessibility-scanner' );
		} else {
			$direction = $descending ? __( 'highest first', 'foliosift-pdf-accessibility-scanner' ) : __( 'lowest first', 'foliosift-pdf-accessibility-scanner' );
		}

		$caption = sprintf(
			/* translators: 1: what the list is sorted by, such as "file size". 2: "highest first" or a similar direction. 3: current page number. 4: number of pages. */
			__( 'PDF files, sorted by %1$s, %2$s. Page %3$s of %4$s.', 'foliosift-pdf-accessibility-scanner' ),
			$labels[ $args['orderby'] ],
			$direction,
			number_format_i18n( $this->page_info['page'] ),
			number_format_i18n( $this->page_info['pages'] )
		);
		echo '<caption class="screen-reader-text">' . esc_html( $caption ) . '</caption>';
	}

	/**
	 * The navigation above and below the table, without core's bulk nonce field: the nonce of
	 * the bulk action is in its own POST form, and a nonce in this GET form would end up in the
	 * address of every filtered or paged view.
	 *
	 * @param string $which 'top' or 'bottom'.
	 * @return void
	 */
	protected function display_tablenav( $which ) {
		if ( 'bottom' === $which && ! $this->has_items() ) {
			return;
		}
		?>
		<div class="tablenav <?php echo esc_attr( $which ); ?>">
			<?php if ( $this->has_items() ) : ?>
				<div class="alignleft actions bulkactions">
					<?php $this->bulk_actions( $which ); ?>
				</div>
			<?php endif; ?>
			<?php $this->pagination( $which ); ?>
			<br class="clear" />
		</div>
		<?php
	}

	/**
	 * The bulk-action select and its button, both belonging to the POST form. The names differ
	 * from core's `action`, which admin-post.php reads as the handler name.
	 *
	 * @param string $which 'top' or 'bottom'.
	 * @return void
	 */
	protected function bulk_actions( $which = '' ) {
		$which   = 'bottom' === $which ? 'bottom' : 'top';
		$name    = 'bottom' === $which ? 'softglaze_pdft_bulk_action2' : 'softglaze_pdft_bulk_action';
		$id      = 'softglaze-pdft-bulk-action-' . $which;
		$actions = $this->get_bulk_actions();
		?>
		<label for="<?php echo esc_attr( $id ); ?>" class="screen-reader-text"><?php esc_html_e( 'Choose a bulk action for the selected files', 'foliosift-pdf-accessibility-scanner' ); ?></label>
		<select name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>" form="<?php echo esc_attr( self::BULK_FORM ); ?>">
			<option value="-1"><?php esc_html_e( 'Bulk actions', 'foliosift-pdf-accessibility-scanner' ); ?></option>
			<?php foreach ( $actions as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="submit" class="button action" form="<?php echo esc_attr( self::BULK_FORM ); ?>" name="softglaze_pdft_bulk_apply" value="<?php echo esc_attr( $which ); ?>"><?php esc_html_e( 'Apply', 'foliosift-pdf-accessibility-scanner' ); ?></button>
		<?php
	}

	/**
	 * What the list says when no row matches.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( $this->query->is_filtered() ) {
			esc_html_e( 'No PDF files match these filters. Change or clear the filters to see more files.', 'foliosift-pdf-accessibility-scanner' );
			return;
		}

		$any = false;
		foreach ( ( new Repository() )->counts() as $by_status ) {
			if ( array_sum( $by_status ) > 0 ) {
				$any = true;
				break;
			}
		}
		if ( $any ) {
			esc_html_e( 'No PDF files on this page. Go back to the first page of the list.', 'foliosift-pdf-accessibility-scanner' );
			return;
		}

		echo wp_kses(
			sprintf(
				/* translators: %s: "Overview", linked to the Overview tab. */
				__( 'No PDF files are listed yet. Start a scan on the %s tab to list the PDF files in the Media Library and in content.', 'foliosift-pdf-accessibility-scanner' ),
				'<a href="' . esc_url( Menu::tab_url( 'overview' ) ) . '">' . esc_html__( 'Overview', 'foliosift-pdf-accessibility-scanner' ) . '</a>'
			),
			array(
				'a' => array(
					'href' => array(),
				),
			)
		);
	}

	/**
	 * The row checkbox, a member of the bulk POST form.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_cb( $item ) {
		$id = absint( $item['id'] );
		return sprintf(
			'<input type="checkbox" form="%1$s" name="softglaze_pdft_ids[]" value="%2$s" id="softglaze-pdft-select-%2$s" /><label class="label-covers-full-cell" for="softglaze-pdft-select-%2$s"><span class="screen-reader-text">%3$s</span></label>',
			esc_attr( self::BULK_FORM ),
			esc_attr( (string) $id ),
			/* translators: %s: file name. */
			esc_html( sprintf( __( 'Select %s', 'foliosift-pdf-accessibility-scanner' ), Signal_Badges::file_name( $item ) ) )
		);
	}

	/**
	 * File name linked to the detail view, where the file is, and the title read from it.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_file( $item ) {
		$html  = '<strong><a class="row-title" href="' . esc_url( Menu::document_url( (int) $item['id'] ) ) . '">' . esc_html( Signal_Badges::file_name( $item ) ) . '</a></strong>';
		$html .= '<span class="softglaze-pdft-file-meta">' . Signal_Badges::source( (string) $item['source'] ) . '</span>';
		if ( null !== $item['title'] && '' !== (string) $item['title'] ) {
			$html .= '<span class="softglaze-pdft-pdf-title"><span class="screen-reader-text">' . esc_html__( 'Title in the file:', 'foliosift-pdf-accessibility-scanner' ) . ' </span>' . esc_html( (string) $item['title'] ) . '</span>';
		}
		return $html;
	}

	/**
	 * The four signal badges, or the analysis status of a file that was not read.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_signals( $item ) {
		return Signal_Badges::badge_list( $item );
	}

	/**
	 * Page count.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_pages( $item ) {
		if ( null === $item['page_count'] ) {
			return Signal_Badges::none( __( 'Not known', 'foliosift-pdf-accessibility-scanner' ) );
		}
		return esc_html( number_format_i18n( (int) $item['page_count'] ) );
	}

	/**
	 * File size.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_size( $item ) {
		if ( null === $item['file_size'] ) {
			return Signal_Badges::none( __( 'Not known', 'foliosift-pdf-accessibility-scanner' ) );
		}
		return esc_html( (string) size_format( (int) $item['file_size'], 1 ) );
	}

	/**
	 * Posted date, with a note when it is the date the plugin first saw the file.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_posted( $item ) {
		$posted = Document_Query::posted( $item );
		$html   = esc_html( Signal_Badges::date_text( $posted['gmt'] ) );
		if ( 'first_seen' === $posted['source'] ) {
			$html .= '<span class="softglaze-pdft-note">' . esc_html__( 'first seen by Foliosift', 'foliosift-pdf-accessibility-scanner' ) . '</span>';
		} elseif ( 'override' === $posted['source'] ) {
			$html .= '<span class="softglaze-pdft-note">' . esc_html__( 'set by staff', 'foliosift-pdf-accessibility-scanner' ) . '</span>';
		}
		return $html;
	}

	/**
	 * Use on published pages and in total.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_used( $item ) {
		return esc_html(
			sprintf(
				/* translators: 1: number of published places that link the file, 2: number of all places found. */
				__( '%1$s published, %2$s in total', 'foliosift-pdf-accessibility-scanner' ),
				number_format_i18n( (int) $item['usage_active'] ),
				number_format_i18n( (int) $item['usage_total'] )
			)
		);
	}

	/**
	 * Suggestion with priority band.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_suggestion( $item ) {
		if ( null === $item['suggestion'] ) {
			return Signal_Badges::none( Triage::suggestion_label( null ) );
		}
		$html = '<span class="softglaze-pdft-suggestion">' . esc_html( Triage::suggestion_label( $item['suggestion'], $item['suggestion_basis'] ) ) . '</span>';
		if ( null !== $item['priority_score'] ) {
			$score = (int) $item['priority_score'];
			$html .= Document_Screen::band_badge( (string) Classifier::band( $score ), $score );
		}
		return $html;
	}

	/**
	 * Staff decision.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_decision( $item ) {
		if ( 'undecided' === $item['triage'] ) {
			return '<span class="softglaze-pdft-undecided">' . esc_html( Triage::decision_label( 'undecided' ) ) . '</span>';
		}
		return '<strong class="softglaze-pdft-decision">' . esc_html( Triage::decision_label( $item['triage'], $item['triage_basis'] ) ) . '</strong>';
	}

	/**
	 * Workflow status.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_status( $item ) {
		$html     = esc_html( Triage::status_label( $item['workflow_status'] ) );
		$assignee = absint( $item['assignee'] );
		if ( $assignee > 0 ) {
			/* translators: %s: name of the person. */
			$html .= '<span class="softglaze-pdft-note">' . esc_html( sprintf( __( 'Assigned to %s', 'foliosift-pdf-accessibility-scanner' ), Triage::user_name( $assignee ) ) ) . '</span>';
		}
		return $html;
	}

	/**
	 * Last change by staff.
	 *
	 * @param array<string, string|null> $item Document row.
	 * @return string
	 */
	public function column_updated( $item ) {
		$text = Signal_Badges::date_text( $item['updated_gmt'] );
		return '' === $text ? Signal_Badges::none( __( 'Never', 'foliosift-pdf-accessibility-scanner' ) ) : esc_html( $text );
	}

	/**
	 * Any column without its own method.
	 *
	 * @param array<string, string|null> $item        Document row.
	 * @param string                     $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * Row actions under the file name: details, the file itself, and its Media Library entry.
	 *
	 * @param array<string, string|null> $item        Document row.
	 * @param string                     $column_name Column key.
	 * @param string                     $primary     Primary column key.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $primary !== $column_name ) {
			return '';
		}

		$name    = Signal_Badges::file_name( $item );
		$actions = array(
			'view' => sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( Menu::document_url( (int) $item['id'] ) ),
				/* translators: %s: file name. */
				esc_attr( sprintf( __( 'View details of %s', 'foliosift-pdf-accessibility-scanner' ), $name ) ),
				esc_html__( 'View details', 'foliosift-pdf-accessibility-scanner' )
			),
		);
		if ( '' !== (string) $item['url'] ) {
			$actions['open'] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( (string) $item['url'] ),
				/* translators: %s: file name. */
				esc_attr( sprintf( __( 'Open %s', 'foliosift-pdf-accessibility-scanner' ), $name ) ),
				esc_html__( 'Open file', 'foliosift-pdf-accessibility-scanner' )
			);
		}
		$attachment = absint( $item['attachment_id'] );
		if ( $attachment > 0 && current_user_can( 'edit_post', $attachment ) ) {
			$edit = get_edit_post_link( $attachment, 'raw' );
			if ( is_string( $edit ) && '' !== $edit ) {
				$actions['media'] = sprintf(
					'<a href="%1$s" aria-label="%2$s">%3$s</a>',
					esc_url( $edit ),
					/* translators: %s: file name. */
					esc_attr( sprintf( __( 'Edit %s in the Media Library', 'foliosift-pdf-accessibility-scanner' ), $name ) ),
					esc_html__( 'Media Library', 'foliosift-pdf-accessibility-scanner' )
				);
			}
		}

		return $this->row_actions( $actions );
	}
}
