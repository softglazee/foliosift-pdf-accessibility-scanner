<?php
/**
 * Discovery of linked PDFs and their usage (blueprint sections 7.1, 7.5 and 7.6).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds where PDFs are linked on the current site and records one usage row per document,
 * object and context.
 *
 * Sources (section 7.1): the content of the post types in scan_post_types with the statuses
 * publish, private, future, draft and pending; the parent of each PDF attachment; nav menu
 * custom links and block widgets (scan_menus_widgets); custom fields (scan_custom_fields, off
 * by default). Revisions, autosaves and trashed posts are never read. Each unit of the scan
 * runner reads one page of one source after a cursor and returns the new cursor; saves, status
 * changes, trash, deletion, menu and widget changes update the rows at once (section 7.6).
 *
 * Only the current site's rows are read, and nothing is requested from any server: other
 * websites' PDFs are listed, never downloaded.
 */
final class Link_Discovery {

	/**
	 * Posts per query (blueprint section 6.2).
	 */
	const POSTS_PER_UNIT = 50;

	/**
	 * PDF attachments per query in the parent pass.
	 */
	const PARENTS_PER_UNIT = 200;

	/**
	 * Menu items per query.
	 */
	const MENU_ITEMS_PER_UNIT = 50;

	/**
	 * Custom field rows per query; values can be large.
	 */
	const META_PER_UNIT = 50;

	/**
	 * Stale usage rows deleted per unit at `finishing`.
	 */
	const STALE_PER_UNIT = 500;

	/**
	 * Post statuses whose content is read (section 7.1).
	 */
	const STATUSES = array( 'publish', 'private', 'future', 'draft', 'pending' );

	/**
	 * Post types never read as content: attachments (their parent is a source of its own), menu
	 * items (their own hook and pass) and revisions.
	 */
	const NOT_CONTENT = array( 'attachment', 'nav_menu_item', 'revision' );

	/**
	 * The incremental hooks: hook, method, priority, accepted arguments. add_attachment runs
	 * after Media_Discovery has recorded the new PDF at priority 10.
	 */
	const HOOKS = array(
		array( 'wp_after_insert_post', 'on_after_insert_post', 10, 2 ),
		array( 'add_attachment', 'on_attachment_saved', 20, 1 ),
		array( 'attachment_updated', 'on_attachment_saved', 10, 1 ),
		array( 'trashed_post', 'on_trashed_post', 10, 1 ),
		array( 'deleted_post', 'on_deleted_post', 10, 2 ),
		array( 'wp_update_nav_menu_item', 'on_update_nav_menu_item', 10, 2 ),
		array( 'add_option_widget_block', 'on_widgets_changed', 10, 0 ),
		array( 'update_option_widget_block', 'on_widgets_changed', 10, 0 ),
		array( 'add_option_sidebars_widgets', 'on_widgets_changed', 10, 0 ),
		array( 'update_option_sidebars_widgets', 'on_widgets_changed', 10, 0 ),
	);

	/**
	 * Content scanner (with its URL mapper).
	 *
	 * @var Content_Scanner
	 */
	private $scanner;

	/**
	 * Usage rows.
	 *
	 * @var Usage_Repository
	 */
	private $usage;

	/**
	 * Document rows.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Sets the collaborators.
	 *
	 * @param Content_Scanner|null  $scanner    Scanner; a new one when null.
	 * @param Usage_Repository|null $usage      Usage rows; a new repository when null.
	 * @param Repository|null       $repository Document rows; a new repository when null.
	 */
	public function __construct( $scanner = null, $usage = null, $repository = null ) {
		$this->scanner    = $scanner instanceof Content_Scanner ? $scanner : new Content_Scanner();
		$this->usage      = $usage instanceof Usage_Repository ? $usage : new Usage_Repository();
		$this->repository = $repository instanceof Repository ? $repository : new Repository();
	}

	/**
	 * Hooks the incremental updates. They run on every request type, because content is saved
	 * through wp-admin, the REST API, WP-CLI and cron (scheduled posts).
	 *
	 * @return void
	 */
	public static function register_hooks() {
		foreach ( self::HOOKS as $hook ) {
			add_action( $hook[0], array( __CLASS__, $hook[1] ), $hook[2], $hook[3] );
		}
	}

	/**
	 * The document row of a mapped link: the attachment's own media row (created when the PDF
	 * attachment has none yet), or the row of the normalised URL for the other kinds.
	 *
	 * @param array<string, mixed>|null $entry From Url_Mapper::map() or map_attachment().
	 * @return int|false Document ID.
	 */
	public function document_for( $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['kind'] ) ) {
			return false;
		}

		switch ( $entry['kind'] ) {
			case 'media':
				$row = $this->repository->get_by_attachment( $entry['attachment_id'] );
				if ( null !== $row ) {
					return (int) $row['id'];
				}
				return ( new Media_Discovery( $this->repository ) )->record_attachment( $entry['attachment_id'] );

			case 'linked_local':
				return $this->record_linked_local( $entry );

			case 'outside_uploads':
			case 'external':
				return $this->record_unread( $entry );
		}

		return false;
	}

	/**
	 * One unit of the content pass: up to 50 posts after the cursor.
	 *
	 * The posts are read by ID range in one prepared query (WP_Query has no "ID greater than",
	 * and an offset would skip or repeat posts saved during the scan) and put in the object cache.
	 *
	 * @param int    $cursor Last post ID handled; 0 to start.
	 * @param string $now    MySQL datetime, UTC, written as last_seen_gmt.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	public function posts_page( $cursor, $now ) {
		global $wpdb;

		$cursor = absint( $cursor );
		$types  = self::content_types();
		if ( empty( $types ) ) {
			return self::page( $cursor, 0, 0, true );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cursor paging by ID range; a cached page would hide posts saved during the scan.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ID > %d AND post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ', ', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') ORDER BY ID ASC LIMIT %d',
				array_merge( array( $wpdb->posts, $cursor ), $types, self::STATUSES, array( self::POSTS_PER_UNIT ) )
			)
		);
		$rows = is_array( $rows ) ? $rows : array();
		update_post_cache( $rows );

		$links    = 0;
		$affected = array();
		foreach ( $rows as $row ) {
			$cursor = (int) $row->ID;
			$post   = get_post( $cursor );
			if ( $post instanceof \WP_Post ) {
				$links += $this->scan_content( $post, $now, $affected );
			}
		}
		$this->usage->recompute( $affected );

		return self::page( $cursor, count( $rows ), $links, count( $rows ) < self::POSTS_PER_UNIT );
	}

	/**
	 * One unit of the parent pass: up to 200 PDF attachments with a parent, after the cursor.
	 *
	 * @param int    $cursor Last attachment ID handled; 0 to start.
	 * @param string $now    MySQL datetime, UTC.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	public function parents_page( $cursor, $now ) {
		global $wpdb;

		$cursor = absint( $cursor );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cursor paging by ID range, as in Media_Discovery.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type = %s AND post_mime_type = %s AND post_status <> %s AND post_parent > 0 AND ID > %d ORDER BY ID ASC LIMIT %d',
				$wpdb->posts,
				'attachment',
				'application/pdf',
				'trash',
				$cursor,
				self::PARENTS_PER_UNIT
			)
		);
		$ids = array_map( 'intval', (array) $ids );

		$links    = 0;
		$affected = array();
		foreach ( $ids as $id ) {
			$cursor = $id;
			$links += $this->sync_parent( $id, $now, $affected );
		}
		$this->usage->recompute( $affected );

		return self::page( $cursor, count( $ids ), $links, count( $ids ) < self::PARENTS_PER_UNIT );
	}

	/**
	 * One unit of the menu pass: up to 50 nav menu items after the cursor. Only custom links
	 * store an address in _menu_item_url.
	 *
	 * @param int    $cursor Last menu item ID handled; 0 to start.
	 * @param string $now    MySQL datetime, UTC.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	public function menus_page( $cursor, $now ) {
		global $wpdb;

		$cursor = absint( $cursor );
		if ( ! Settings::get( 'scan_menus_widgets' ) ) {
			return self::page( $cursor, 0, 0, true );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cursor paging by ID range over menu items and their URL meta.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.ID, p.post_status, m.meta_value AS url FROM %i AS p INNER JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.ID > %d AND p.post_status IN (' . implode( ', ', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') ORDER BY p.ID ASC LIMIT %d',
				array_merge( array( $wpdb->posts, $wpdb->postmeta, '_menu_item_url', 'nav_menu_item', $cursor ), self::STATUSES, array( self::MENU_ITEMS_PER_UNIT ) )
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		$links    = 0;
		$affected = array();
		foreach ( $rows as $row ) {
			$cursor    = (int) $row['ID'];
			$documents = $this->documents_at( (string) $row['url'] );
			$links    += count( $documents );
			$affected  = array_merge( $affected, $this->usage->sync( 'menu_item', $cursor, 'menu', $documents, self::meta( 'nav_menu_item', (string) $row['post_status'], false ), $now ) );
		}
		$this->usage->recompute( $affected );

		return self::page( $cursor, count( $rows ), $links, count( $rows ) < self::MENU_ITEMS_PER_UNIT );
	}

	/**
	 * The widget pass, in one unit: every block widget. A widget placed in a sidebar is
	 * `publish`; one among the inactive widgets is `inactive`. Rows of widgets that no longer
	 * exist are removed.
	 *
	 * @param string $now MySQL datetime, UTC.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	public function widgets_page( $now ) {
		if ( ! Settings::get( 'scan_menus_widgets' ) ) {
			return self::page( 0, 0, 0, true );
		}

		$instances = get_option( 'widget_block', array() );
		$instances = is_array( $instances ) ? $instances : array();
		$active    = self::active_block_widgets();
		$seen      = array();
		$links     = 0;
		$affected  = array();

		foreach ( $instances as $number => $instance ) {
			if ( ! is_int( $number ) || $number <= 0 || ! is_array( $instance ) || ! isset( $instance['content'] ) || ! is_string( $instance['content'] ) ) {
				continue;
			}
			$seen[]    = $number;
			$documents = $this->documents_in( $instance['content'] );
			$links    += count( $documents );
			$affected  = array_merge( $affected, $this->usage->sync( 'widget', $number, 'widget', $documents, self::meta( 'widget_block', isset( $active[ $number ] ) ? 'publish' : 'inactive', false ), $now ) );
		}
		foreach ( array_diff( $this->usage->object_ids( 'widget' ), $seen ) as $gone ) {
			$affected = array_merge( $affected, $this->usage->remove_object( 'widget', $gone ) );
		}
		$this->usage->recompute( $affected );

		return self::page( 0, count( $seen ), $links, true );
	}

	/**
	 * One unit of the custom-field pass (scan_custom_fields only): up to 50 rows whose value
	 * contains ".pdf", after the meta_id cursor. Core's own keys (_wp_*, _menu_item_*) hold file
	 * paths and menu data, not links, and are skipped.
	 *
	 * @param int    $cursor Last meta_id handled; 0 to start.
	 * @param string $now    MySQL datetime, UTC.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	public function meta_page( $cursor, $now ) {
		global $wpdb;

		$cursor = absint( $cursor );
		$types  = self::content_types();
		if ( ! Settings::get( 'scan_custom_fields' ) || empty( $types ) ) {
			return self::page( $cursor, 0, 0, true );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cursor paging by meta_id; the setting warns that this pass is slower.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value FROM %i AS m INNER JOIN %i AS p ON p.ID = m.post_id WHERE m.meta_id > %d AND m.meta_value LIKE %s AND p.post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND p.post_status IN (' . implode( ', ', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') ORDER BY m.meta_id ASC LIMIT %d',
				array_merge( array( $wpdb->postmeta, $wpdb->posts, $cursor, '%' . $wpdb->esc_like( '.pdf' ) . '%' ), $types, self::STATUSES, array( self::META_PER_UNIT ) )
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		$links    = 0;
		$affected = array();
		foreach ( $rows as $row ) {
			$cursor = (int) $row['meta_id'];
			if ( self::is_core_key( (string) $row['meta_key'] ) ) {
				continue;
			}
			$post = get_post( (int) $row['post_id'] );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$meta = $this->post_meta_values( $post );
			foreach ( $this->documents_in( (string) $row['meta_value'] ) as $document_id ) {
				++$links;
				$affected = array_merge( $affected, $this->usage->record_seen( $document_id, 'post', $post->ID, 'meta', $meta, $now ) );
			}
		}
		$this->usage->recompute( $affected );

		return self::page( $cursor, count( $rows ), $links, count( $rows ) < self::META_PER_UNIT );
	}

	/**
	 * One unit of the `archive` step: the posts that link PDFs, after the cursor, placed in or out
	 * of the archive area again from their current address (blueprint section 15: a change of
	 * archive_prefixes applies to the links already recorded). Reads no content and no file.
	 *
	 * @param int $cursor Last post ID handled; 0 to start.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	public function archive_page( $cursor ) {
		$cursor   = absint( $cursor );
		$ids      = $this->usage->object_ids_after( 'post', $cursor, self::POSTS_PER_UNIT );
		$affected = array();
		if ( ! empty( $ids ) ) {
			_prime_post_caches( $ids, false, false );
		}
		foreach ( $ids as $id ) {
			$cursor = $id;
			$post   = get_post( $id );
			if ( $post instanceof \WP_Post ) {
				$affected = array_merge( $affected, $this->usage->update_object( 'post', $id, $this->post_meta_values( $post ) ) );
			}
		}
		$this->usage->recompute( $affected );

		return self::page( $cursor, count( $ids ), 0, count( $ids ) < self::POSTS_PER_UNIT );
	}

	/**
	 * One unit of `finishing`: deletes up to 500 usage rows last seen before the full scan
	 * started, and recomputes their documents.
	 *
	 * @param string $before The run's started_gmt.
	 * @param int    $limit  Most rows.
	 * @return array{removed: int, done: bool}
	 */
	public function remove_stale( $before, $limit = self::STALE_PER_UNIT ) {
		$limit  = max( 1, absint( $limit ) );
		$result = $this->usage->delete_stale( $before, $limit );
		$this->usage->recompute( $result['documents'] );

		return array(
			'removed' => $result['removed'],
			'done'    => $result['removed'] < $limit,
		);
	}

	/**
	 * Every pass to its end without a time budget, then the stale rows, for tests and WP-CLI.
	 * The scan runner calls the passes itself, one unit per call.
	 *
	 * @param string|null $now MySQL datetime, UTC; the current time when null.
	 * @return array{items: int, links: int, stale: int}
	 */
	public function run( $now = null ) {
		$now    = null === $now ? current_time( 'mysql', true ) : $now;
		$totals = array(
			'items' => 0,
			'links' => 0,
			'stale' => 0,
		);

		foreach ( array( 'posts_page', 'parents_page', 'menus_page', 'meta_page' ) as $pass ) {
			$cursor = 0;
			do {
				$page             = $this->$pass( $cursor, $now );
				$cursor           = $page['cursor'];
				$totals['items'] += $page['items'];
				$totals['links'] += $page['links'];
			} while ( ! $page['done'] );
		}
		$page             = $this->widgets_page( $now );
		$totals['items'] += $page['items'];
		$totals['links'] += $page['links'];

		do {
			$stale            = $this->remove_stale( $now );
			$totals['stale'] += $stale['removed'];
		} while ( ! $stale['done'] );

		return $totals;
	}

	/**
	 * Callback of wp_after_insert_post: records the links of a saved post, or removes its rows
	 * when its status is no longer one that is read (trash, auto-draft, inherit). Revisions,
	 * autosaves, attachments and menu items are left to their own paths.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object.
	 * @return void
	 */
	public static function on_after_insert_post( $post_id, $post = null ) {
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, self::NOT_CONTENT, true ) || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}

		if ( ! self::ready() ) {
			return;
		}
		( new self() )->refresh_post( $post );
		Scan_Status::clear_totals();
	}

	/**
	 * Callback of add_attachment and attachment_updated: keeps the "attached to" row of a PDF
	 * attachment in step with its parent.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public static function on_attachment_saved( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return;
		}

		if ( ! self::ready() ) {
			return;
		}
		$discovery = new self();
		$affected  = array();
		$discovery->sync_parent( $attachment_id, current_time( 'mysql', true ), $affected );
		$discovery->usage->recompute( $affected );
		Scan_Status::clear_totals();
	}

	/**
	 * Callback of trashed_post: a post in the trash links nothing.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_trashed_post( $post_id ) {
		if ( ! self::ready() ) {
			return;
		}
		$discovery = new self();
		$discovery->usage->recompute( $discovery->usage->remove_object( 'post', absint( $post_id ) ) );
		Scan_Status::clear_totals();
	}

	/**
	 * Callback of deleted_post: removes the rows of the deleted post or menu item; for a deleted
	 * PDF attachment, its own "attached to" row. Links to a deleted attachment stay listed: the
	 * pages still link it, and the next scan marks its file missing.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    The deleted post.
	 * @return void
	 */
	public static function on_deleted_post( $post_id, $post = null ) {
		$post_id = absint( $post_id );
		$type    = $post instanceof \WP_Post ? $post->post_type : '';

		if ( ! self::ready() ) {
			return;
		}
		$discovery = new self();
		$affected  = $discovery->usage->remove_object( 'nav_menu_item' === $type ? 'menu_item' : 'post', $post_id );
		if ( 'attachment' === $type ) {
			$row = $discovery->repository->get_by_attachment( $post_id );
			if ( null !== $row ) {
				$affected = array_merge( $affected, $discovery->usage->remove_document_context( (int) $row['id'], 'attached' ) );
			}
		}
		$discovery->usage->recompute( $affected );
		Scan_Status::clear_totals();
	}

	/**
	 * Callback of wp_update_nav_menu_item, which core fires after the item's URL is saved.
	 *
	 * @param int $menu_id Menu term ID.
	 * @param int $item_id Menu item post ID.
	 * @return void
	 */
	public static function on_update_nav_menu_item( $menu_id, $item_id ) {
		unset( $menu_id );
		if ( ! Settings::get( 'scan_menus_widgets' ) ) {
			return;
		}
		$item = get_post( absint( $item_id ) );
		if ( ! $item instanceof \WP_Post || 'nav_menu_item' !== $item->post_type ) {
			return;
		}

		if ( ! self::ready() ) {
			return;
		}
		$discovery = new self();
		$url       = get_post_meta( $item->ID, '_menu_item_url', true );
		$documents = in_array( $item->post_status, self::STATUSES, true ) ? $discovery->documents_at( is_string( $url ) ? $url : '' ) : array();
		$discovery->usage->recompute( $discovery->usage->sync( 'menu_item', $item->ID, 'menu', $documents, self::meta( 'nav_menu_item', $item->post_status, false ), current_time( 'mysql', true ) ) );
		Scan_Status::clear_totals();
	}

	/**
	 * Callback of the widget_block and sidebars_widgets option changes: the widget pass again.
	 *
	 * @return void
	 */
	public static function on_widgets_changed() {
		if ( ! Settings::get( 'scan_menus_widgets' ) ) {
			return;
		}

		if ( ! self::ready() ) {
			return;
		}
		( new self() )->widgets_page( current_time( 'mysql', true ) );
		Scan_Status::clear_totals();
	}

	/**
	 * Whether the current site keeps Foliosift's tables, so a save there may be recorded
	 * (Installer::ready(), the rule the upload hook follows too).
	 *
	 * @return bool
	 */
	private static function ready() {
		return Installer::ready();
	}

	/**
	 * Whether a page address is inside the archive area: its path, or its path below the home
	 * path, starts with one of the archive_prefixes (compared without case).
	 *
	 * @param string $url Page URL.
	 * @return bool
	 */
	public static function in_archive_area( $url ) {
		$prefixes = array_filter( (array) Settings::get( 'archive_prefixes' ), 'is_string' );
		if ( empty( $prefixes ) || ! is_string( $url ) ) {
			return false;
		}

		$path       = wp_parse_url( $url, PHP_URL_PATH );
		$path       = strtolower( is_string( $path ) && '' !== $path ? $path : '/' );
		$home_path  = untrailingslashit( strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) );
		$candidates = array( $path );
		if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
			$candidates[] = substr( $path, strlen( $home_path ) );
		}

		foreach ( $prefixes as $prefix ) {
			foreach ( $candidates as $candidate ) {
				if ( '' !== $prefix && 0 === strpos( $candidate, strtolower( $prefix ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Updates one post's rows: its content (and custom fields, when they are searched) when its
	 * type is searched and its status is read; nothing but the rows' status otherwise; all rows
	 * removed when the status is not one that is read.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	private function refresh_post( \WP_Post $post ) {
		$now = current_time( 'mysql', true );
		if ( ! in_array( $post->post_status, self::STATUSES, true ) ) {
			$this->usage->recompute( $this->usage->remove_object( 'post', $post->ID ) );
			return;
		}

		$affected = array();
		if ( in_array( $post->post_type, self::content_types(), true ) ) {
			$this->scan_content( $post, $now, $affected );
			if ( Settings::get( 'scan_custom_fields' ) ) {
				$this->scan_post_meta( $post, $now, $affected );
			}
		}
		$affected = array_merge( $affected, $this->usage->update_object( 'post', $post->ID, $this->post_meta_values( $post ) ) );
		$this->usage->recompute( $affected );
	}

	/**
	 * Records the links in a post's content as its `content` rows.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $now      MySQL datetime, UTC.
	 * @param int[]    $affected Documents to recompute; added to.
	 * @return int Documents linked.
	 */
	private function scan_content( \WP_Post $post, $now, array &$affected ) {
		$documents = $this->documents_in( $post->post_content );
		$affected  = array_merge( $affected, $this->usage->sync( 'post', $post->ID, 'content', $documents, $this->post_meta_values( $post ), $now ) );
		return count( $documents );
	}

	/**
	 * Records the links in one post's custom fields as its `meta` rows.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $now      MySQL datetime, UTC.
	 * @param int[]    $affected Documents to recompute; added to.
	 * @return void
	 */
	private function scan_post_meta( \WP_Post $post, $now, array &$affected ) {
		$documents = array();
		foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
			if ( self::is_core_key( (string) $key ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				if ( is_string( $value ) && false !== stripos( $value, '.pdf' ) ) {
					$documents = array_merge( $documents, $this->documents_in( $value ) );
				}
			}
		}
		$affected = array_merge( $affected, $this->usage->sync( 'post', $post->ID, 'meta', array_unique( $documents ), $this->post_meta_values( $post ), $now ) );
	}

	/**
	 * Keeps a PDF attachment's "attached to" row on its current parent, or removes it when the
	 * attachment has no parent that is read.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $now           MySQL datetime, UTC.
	 * @param int[]  $affected      Documents to recompute; added to.
	 * @return int 1 when a row was written, otherwise 0.
	 */
	private function sync_parent( $attachment_id, $now, array &$affected ) {
		$row = $this->repository->get_by_attachment( $attachment_id );
		if ( null === $row ) {
			return 0;
		}

		$attachment = get_post( $attachment_id );
		$parent     = $attachment instanceof \WP_Post && 'trash' !== $attachment->post_status && $attachment->post_parent > 0 ? get_post( $attachment->post_parent ) : null;
		$readable   = $parent instanceof \WP_Post && in_array( $parent->post_status, self::STATUSES, true ) && ! in_array( $parent->post_type, self::NOT_CONTENT, true );

		$affected = array_merge(
			$affected,
			$this->usage->replace_for_document( (int) $row['id'], 'attached', 'post', $readable ? $parent->ID : 0, $readable ? $this->post_meta_values( $parent ) : array(), $now )
		);
		return $readable ? 1 : 0;
	}

	/**
	 * Document IDs of the links in a field.
	 *
	 * @param string $content Field value.
	 * @return int[]
	 */
	private function documents_in( $content ) {
		return $this->documents( $this->scanner->scan( $content ) );
	}

	/**
	 * Document IDs of one address (a menu link).
	 *
	 * @param string $url URL.
	 * @return int[]
	 */
	private function documents_at( $url ) {
		return '' === $url ? array() : $this->documents( $this->scanner->scan_url( $url ) );
	}

	/**
	 * Document IDs of mapped entries, each once.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries.
	 * @return int[]
	 */
	private function documents( array $entries ) {
		$ids = array();
		foreach ( $entries as $entry ) {
			$id = $this->document_for( $entry );
			if ( false !== $id && $id > 0 ) {
				$ids[] = (int) $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Records a link to a file inside uploads that is not an attachment: queued for analysis
	 * when the file is there, `missing` or `not_pdf` when it is not. A known row whose file
	 * changed (or came back) is queued again, as Media_Discovery does for attachments.
	 *
	 * @param array<string, mixed> $entry From Url_Mapper::map().
	 * @return int|false Document ID.
	 */
	private function record_linked_local( array $entry ) {
		$relative = (string) $entry['file_rel_path'];
		$facts    = array(
			'url_hash'      => $entry['url_hash'],
			'source'        => 'linked_local',
			'file_rel_path' => strlen( $relative ) <= Media_Discovery::MAX_PATH_LENGTH ? $relative : null,
			'file_size'     => null,
			'file_mtime'    => null,
		);
		if ( null !== $entry['path'] ) {
			clearstatcache( true, $entry['path'] );
			$size                = filesize( $entry['path'] );
			$mtime               = filemtime( $entry['path'] );
			$facts['file_size']  = false === $size ? null : (int) $size;
			$facts['file_mtime'] = false === $mtime ? null : (int) $mtime;
		}

		if ( null === $entry['path'] ) {
			$status = 'not_pdf_extension' === $entry['reason'] ? array( 'not_pdf', 'not_pdf_extension' ) : array( 'missing', 'file_missing' );
		} else {
			$status = array( 'queued', null );
		}

		$existing = $this->repository->get_by_url_hash( $entry['url_hash'] );
		if ( null === $existing ) {
			return $this->repository->upsert(
				$facts + array(
					'url'            => $entry['url'],
					'first_seen_gmt' => current_time( 'mysql', true ),
					'scan_status'    => $status[0],
					'scan_error'     => $status[1],
				)
			);
		}

		$changes = array();
		foreach ( array( 'source', 'file_rel_path', 'file_size', 'file_mtime' ) as $column ) {
			if ( (string) $existing[ $column ] !== (string) $facts[ $column ] ) {
				$changes[ $column ] = $facts[ $column ];
			}
		}
		$was_read = in_array( $existing['scan_status'], Media_Discovery::FINISHED, true );
		if ( 'queued' !== $status[0] ) {
			if ( $existing['scan_status'] !== $status[0] && 'scanning' !== $existing['scan_status'] ) {
				$changes['scan_status'] = $status[0];
				$changes['scan_error']  = $status[1];
			}
		} elseif ( 'linked_local' !== $existing['source'] || ( $was_read && ( isset( $changes['file_rel_path'] ) || isset( $changes['file_size'] ) || isset( $changes['file_mtime'] ) || 'missing' === $existing['scan_status'] || 'not_pdf_extension' === $existing['scan_error'] ) ) ) {
			$changes['scan_status']   = 'queued';
			$changes['scan_error']    = null;
			$changes['scan_attempts'] = 0;
		}

		if ( empty( $changes ) ) {
			return (int) $existing['id'];
		}
		return $this->repository->upsert( array( 'url_hash' => $entry['url_hash'] ) + $changes );
	}

	/**
	 * Records a link that is never read: `outside_uploads` or `external`. The row's status is
	 * its kind; the URL is stored, nothing is requested.
	 *
	 * @param array<string, mixed> $entry From Url_Mapper::map().
	 * @return int|false Document ID.
	 */
	private function record_unread( array $entry ) {
		$kind     = (string) $entry['kind'];
		$existing = $this->repository->get_by_url_hash( $entry['url_hash'] );
		if ( null === $existing ) {
			return $this->repository->upsert(
				array(
					'url_hash'       => $entry['url_hash'],
					'url'            => $entry['url'],
					'source'         => $kind,
					'scan_status'    => $kind,
					'scan_error'     => $kind,
					'first_seen_gmt' => current_time( 'mysql', true ),
				)
			);
		}
		if ( $existing['source'] === $kind && $existing['scan_status'] === $kind ) {
			return (int) $existing['id'];
		}

		// The same address now leads somewhere that is not read (for example a link turned into a symbolic link out of uploads).
		return $this->repository->upsert(
			array(
				'url_hash'      => $entry['url_hash'],
				'source'        => $kind,
				'scan_status'   => $kind,
				'scan_error'    => $kind,
				'file_rel_path' => null,
				'file_size'     => null,
				'file_mtime'    => null,
			)
		);
	}

	/**
	 * Post type, status and archive flag of a post's rows.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{post_type: string, post_status: string, in_archive_area: bool}
	 */
	private function post_meta_values( \WP_Post $post ) {
		$archive = false;
		// Drafts and pending posts have no address of their own yet (get_permalink() gives ?p=N).
		if ( ! empty( Settings::get( 'archive_prefixes' ) ) && in_array( $post->post_status, array( 'publish', 'private', 'future' ), true ) && is_post_type_viewable( $post->post_type ) ) {
			$archive = self::in_archive_area( (string) get_permalink( $post ) );
		}
		return self::meta( $post->post_type, $post->post_status, $archive );
	}

	/**
	 * A row description.
	 *
	 * @param string $post_type   Post type, or the widget or menu type.
	 * @param string $post_status Status.
	 * @param bool   $archive     Whether the place is inside the archive area.
	 * @return array{post_type: string, post_status: string, in_archive_area: bool}
	 */
	private static function meta( $post_type, $post_status, $archive ) {
		return array(
			'post_type'       => $post_type,
			'post_status'     => $post_status,
			'in_archive_area' => (bool) $archive,
		);
	}

	/**
	 * The searched post types whose content is read.
	 *
	 * @return string[]
	 */
	private static function content_types() {
		$types = array_filter( (array) Settings::get( 'scan_post_types' ), 'is_string' );

		/**
		 * Filters the post types whose content is searched for links to PDF files.
		 *
		 * Inert in 1.0: the plugin adds no callback. A name the filter adds is kept only when it
		 * is a registered post type; attachments, menu items and revisions are never searched.
		 *
		 * @param string[] $types Post type names from the "Content types to search" setting.
		 */
		$filtered = apply_filters( 'softglaze_pdft_scan_post_types', array_values( $types ) );
		if ( is_array( $filtered ) ) {
			$types = array_filter(
				$filtered,
				static function ( $type ) use ( $types ) {
					return is_string( $type ) && ( in_array( $type, $types, true ) || post_type_exists( $type ) );
				}
			);
		}

		return array_values( array_unique( array_diff( $types, self::NOT_CONTENT ) ) );
	}

	/**
	 * Block widget numbers placed in a sidebar other than the inactive widgets.
	 *
	 * @return array<int, true>
	 */
	private static function active_block_widgets() {
		$active   = array();
		$sidebars = get_option( 'sidebars_widgets', array() );
		foreach ( is_array( $sidebars ) ? $sidebars : array() as $sidebar => $widgets ) {
			if ( ! is_array( $widgets ) || 'wp_inactive_widgets' === $sidebar || 0 === strpos( (string) $sidebar, 'orphaned_widgets' ) ) {
				continue;
			}
			foreach ( $widgets as $widget ) {
				if ( is_string( $widget ) && 1 === preg_match( '/^block-(\d+)$/', $widget, $match ) ) {
					$active[ (int) $match[1] ] = true;
				}
			}
		}
		return $active;
	}

	/**
	 * Whether a custom field key is core's own (paths of attachments, menu data, old slugs).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function is_core_key( $key ) {
		return 0 === strpos( $key, '_wp_' ) || 0 === strpos( $key, '_menu_item_' );
	}

	/**
	 * Result shape of a unit.
	 *
	 * @param int  $cursor Cursor after the unit.
	 * @param int  $items  Objects read.
	 * @param int  $links  Links to PDF documents recorded.
	 * @param bool $done   Whether the pass is complete.
	 * @return array{cursor: int, items: int, links: int, done: bool}
	 */
	private static function page( $cursor, $items, $links, $done ) {
		return array(
			'cursor' => (int) $cursor,
			'items'  => (int) $items,
			'links'  => (int) $links,
			'done'   => (bool) $done,
		);
	}
}
