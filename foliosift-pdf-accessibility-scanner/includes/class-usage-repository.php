<?php
/**
 * Reads and writes the usage table (blueprint section 7.5).
 *
 * @package SoftGlaze\PdfTriage
 */

namespace SoftGlaze\PdfTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per document, object type, object ID and context: where a PDF is linked from.
 *
 * Object types are `post` (contexts `content`, `meta` and `attached`), `menu_item` (context
 * `menu`) and `widget` (context `widget`). Active use (section 7.5) counts the objects that link
 * a document from a published place outside the archive area; being an attachment's parent
 * (`attached`) is a relation, not a link, so it counts in usage_total only.
 *
 * Rows change on every scan batch and every save, so nothing here is cached.
 */
final class Usage_Repository {

	/**
	 * Object types a row may have.
	 */
	const OBJECT_TYPES = array( 'post', 'menu_item', 'widget' );

	/**
	 * Contexts a row may have.
	 */
	const CONTEXTS = array( 'content', 'meta', 'attached', 'menu', 'widget' );

	/**
	 * Rows per statement when many documents are recomputed.
	 */
	const CHUNK = 200;

	/**
	 * Full name of the usage table on the current site.
	 *
	 * @return string
	 */
	public function table_name() {
		return Installer::table_name( 'usage' );
	}

	/**
	 * Inserts a row or, when it exists, refreshes its post type, status, archive flag and
	 * last_seen_gmt; first_seen_gmt is written only on insert.
	 *
	 * @param int                  $document_id Document ID.
	 * @param string               $object_type One of OBJECT_TYPES.
	 * @param int                  $object_id   Object ID.
	 * @param string               $context     One of CONTEXTS.
	 * @param array<string, mixed> $meta        post_type, post_status, in_archive_area.
	 * @param string               $now         MySQL datetime, UTC.
	 * @return bool
	 */
	public function upsert( $document_id, $object_type, $object_id, $context, array $meta, $now ) {
		global $wpdb;

		$document_id = absint( $document_id );
		$object_id   = absint( $object_id );
		if ( 0 === $document_id || ! self::valid( $object_type, $context ) ) {
			return false;
		}
		list( $post_type, $post_status, $archive ) = self::meta_values( $meta );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one statement keeps first_seen_gmt and refreshes the rest.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (document_id, object_type, object_id, context, post_type, post_status, in_archive_area, first_seen_gmt, last_seen_gmt) VALUES (%d, %s, %d, %s, %s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE post_type = %s, post_status = %s, in_archive_area = %d, last_seen_gmt = %s',
				$this->table_name(),
				$document_id,
				$object_type,
				$object_id,
				$context,
				$post_type,
				$post_status,
				$archive,
				$now,
				$now,
				$post_type,
				$post_status,
				$archive,
				$now
			)
		);

		return false !== $written;
	}

	/**
	 * Makes one object's rows of one context match the documents it links now: upserts those,
	 * deletes the others.
	 *
	 * @param string               $object_type  One of OBJECT_TYPES.
	 * @param int                  $object_id    Object ID.
	 * @param string               $context      One of CONTEXTS.
	 * @param int[]                $document_ids Documents the object links now.
	 * @param array<string, mixed> $meta         post_type, post_status, in_archive_area.
	 * @param string               $now          MySQL datetime, UTC.
	 * @return int[] Documents whose counters may have changed.
	 */
	public function sync( $object_type, $object_id, $context, array $document_ids, array $meta, $now ) {
		global $wpdb;

		if ( ! self::valid( $object_type, $context ) ) {
			return array();
		}
		$object_id    = absint( $object_id );
		$document_ids = self::ids( $document_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$existing = self::ids( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT document_id FROM %i WHERE object_type = %s AND object_id = %d AND context = %s', $this->table_name(), $object_type, $object_id, $context ) ) );

		foreach ( $document_ids as $document_id ) {
			$this->upsert( $document_id, $object_type, $object_id, $context, $meta, $now );
		}

		$remove = array_values( array_diff( $existing, $document_ids ) );
		if ( ! empty( $remove ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE object_type = %s AND object_id = %d AND context = %s AND document_id IN (' . implode( ', ', array_fill( 0, count( $remove ), '%d' ) ) . ')',
					array_merge( array( $this->table_name(), $object_type, $object_id, $context ), $remove )
				)
			);
		}

		return self::ids( array_merge( $existing, $document_ids ) );
	}

	/**
	 * Gives a document at most one row of a context, on the given object (the `attached` relation
	 * of an attachment and its parent). An object ID of 0 removes the document's rows of that context.
	 *
	 * @param int                  $document_id Document ID.
	 * @param string               $context     One of CONTEXTS.
	 * @param string               $object_type One of OBJECT_TYPES.
	 * @param int                  $object_id   Object ID, or 0 for none.
	 * @param array<string, mixed> $meta        post_type, post_status, in_archive_area.
	 * @param string               $now         MySQL datetime, UTC.
	 * @return int[] The document, when anything may have changed.
	 */
	public function replace_for_document( $document_id, $context, $object_type, $object_id, array $meta, $now ) {
		global $wpdb;

		$document_id = absint( $document_id );
		$object_id   = absint( $object_id );
		if ( 0 === $document_id || ! self::valid( $object_type, $context ) ) {
			return array();
		}

		// No row has object ID 0, so with $object_id 0 this removes all of the document's rows of the context.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE document_id = %d AND context = %s AND NOT ( object_type = %s AND object_id = %d )', $this->table_name(), $document_id, $context, $object_type, $object_id ) );
		if ( $object_id > 0 ) {
			$this->upsert( $document_id, $object_type, $object_id, $context, $meta, $now );
		}

		return array( $document_id );
	}

	/**
	 * Adds or refreshes one row without removing others (custom fields, whose rows of one post
	 * can span several units; rows not seen in a full scan are removed at `finishing`).
	 *
	 * @param int                  $document_id Document ID.
	 * @param string               $object_type One of OBJECT_TYPES.
	 * @param int                  $object_id   Object ID.
	 * @param string               $context     One of CONTEXTS.
	 * @param array<string, mixed> $meta        post_type, post_status, in_archive_area.
	 * @param string               $now         MySQL datetime, UTC.
	 * @return int[] The document.
	 */
	public function record_seen( $document_id, $object_type, $object_id, $context, array $meta, $now ) {
		return $this->upsert( $document_id, $object_type, $object_id, $context, $meta, $now ) ? array( absint( $document_id ) ) : array();
	}

	/**
	 * Deletes every row of an object (a deleted or trashed post, a deleted menu item, a removed widget).
	 *
	 * @param string $object_type One of OBJECT_TYPES.
	 * @param int    $object_id   Object ID.
	 * @return int[] Documents whose counters may have changed.
	 */
	public function remove_object( $object_type, $object_id ) {
		global $wpdb;

		if ( ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return array();
		}
		$object_id = absint( $object_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$documents = self::ids( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT document_id FROM %i WHERE object_type = %s AND object_id = %d', $this->table_name(), $object_type, $object_id ) ) );
		if ( ! empty( $documents ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_type = %s AND object_id = %d', $this->table_name(), $object_type, $object_id ) );
		}
		return $documents;
	}

	/**
	 * Deletes a document's rows of one context.
	 *
	 * @param int    $document_id Document ID.
	 * @param string $context     One of CONTEXTS.
	 * @return int[] The document.
	 */
	public function remove_document_context( $document_id, $context ) {
		global $wpdb;

		if ( ! in_array( $context, self::CONTEXTS, true ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE document_id = %d AND context = %s', $this->table_name(), absint( $document_id ), $context ) );
		return array( absint( $document_id ) );
	}

	/**
	 * Sets the post type, status and archive flag of every row of an object (a post whose status
	 * or address changed).
	 *
	 * @param string               $object_type One of OBJECT_TYPES.
	 * @param int                  $object_id   Object ID.
	 * @param array<string, mixed> $meta        post_type, post_status, in_archive_area.
	 * @return int[] Documents whose counters may have changed.
	 */
	public function update_object( $object_type, $object_id, array $meta ) {
		global $wpdb;

		if ( ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return array();
		}
		$object_id                                 = absint( $object_id );
		list( $post_type, $post_status, $archive ) = self::meta_values( $meta );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$documents = self::ids( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT document_id FROM %i WHERE object_type = %s AND object_id = %d AND ( post_type <> %s OR post_status <> %s OR in_archive_area <> %d OR post_type IS NULL OR post_status IS NULL )', $this->table_name(), $object_type, $object_id, $post_type, $post_status, $archive ) ) );
		if ( ! empty( $documents ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET post_type = %s, post_status = %s, in_archive_area = %d WHERE object_type = %s AND object_id = %d', $this->table_name(), $post_type, $post_status, $archive, $object_type, $object_id ) );
		}
		return $documents;
	}

	/**
	 * Deletes up to $limit rows last seen before $before (a full scan's start), oldest ID first.
	 *
	 * @param string $before MySQL datetime, UTC.
	 * @param int    $limit  Most rows.
	 * @return array{removed: int, documents: int[]}
	 */
	public function delete_stale( $before, $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, document_id FROM %i WHERE last_seen_gmt < %s ORDER BY id ASC LIMIT %d', $this->table_name(), $before, max( 1, absint( $limit ) ) ), ARRAY_A );
		$ids  = self::ids( wp_list_pluck( (array) $rows, 'id' ) );
		if ( empty( $ids ) ) {
			return array(
				'removed'   => 0,
				'documents' => array(),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $this->table_name() ), $ids )
			)
		);

		return array(
			'removed'   => is_int( $removed ) ? $removed : 0,
			'documents' => self::ids( wp_list_pluck( (array) $rows, 'document_id' ) ),
		);
	}

	/**
	 * Recomputes usage_total and usage_active on the documents rows (section 7.5): distinct
	 * objects, and distinct objects that link the document from a published place outside the
	 * archive area. Then the documents' suggestions, because the archive-area condition (A4), the
	 * hints and the priority read where a file is linked.
	 *
	 * @param int[] $document_ids Document IDs.
	 * @return void
	 */
	public function recompute( array $document_ids ) {
		global $wpdb;

		$document_ids = self::ids( $document_ids );
		foreach ( array_chunk( $document_ids, self::CHUNK ) as $chunk ) {
			// One string per object instead of COUNT(DISTINCT type, id), which only MySQL accepts (the SQLite database of WordPress Playground refuses it). Both columns are NOT NULL and a type never holds ':', so the count is the same.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables; counters change with every usage change.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i AS d SET d.usage_total = ( SELECT COUNT(DISTINCT CONCAT(u.object_type, ':', u.object_id)) FROM %i AS u WHERE u.document_id = d.id ), d.usage_active = ( SELECT COUNT(DISTINCT CONCAT(a.object_type, ':', a.object_id)) FROM %i AS a WHERE a.document_id = d.id AND a.post_status = %s AND a.in_archive_area = 0 AND a.context <> %s ) WHERE d.id IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( Installer::table_name( 'documents' ), $this->table_name(), $this->table_name(), 'publish', 'attached' ), $chunk )
				)
			);
		}

		if ( ! empty( $document_ids ) ) {
			( new Suggestions() )->recompute( $document_ids );
		}
	}

	/**
	 * IDs of the objects of one type that have rows, after a cursor, in ID order.
	 *
	 * @param string $object_type One of OBJECT_TYPES.
	 * @param int    $after_id    Cursor: the last object ID handled.
	 * @param int    $limit       Most IDs.
	 * @return int[]
	 */
	public function object_ids_after( $object_type, $after_id, $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; cursor paging by object ID.
		return self::ids( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT object_id FROM %i WHERE object_type = %s AND object_id > %d ORDER BY object_id ASC LIMIT %d', $this->table_name(), (string) $object_type, absint( $after_id ), max( 1, absint( $limit ) ) ) ) );
	}

	/**
	 * Rows of one document, in ID order.
	 *
	 * @param int $document_id Document ID.
	 * @return array<int, array<string, string|null>>
	 */
	public function rows_for_document( $document_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE document_id = %d ORDER BY id ASC', $this->table_name(), absint( $document_id ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rows of one object, in ID order.
	 *
	 * @param string $object_type One of OBJECT_TYPES.
	 * @param int    $object_id   Object ID.
	 * @return array<int, array<string, string|null>>
	 */
	public function rows_for_object( $object_type, $object_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d ORDER BY id ASC', $this->table_name(), (string) $object_type, absint( $object_id ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * IDs of the objects of one type that have rows.
	 *
	 * @param string $object_type One of OBJECT_TYPES.
	 * @return int[]
	 */
	public function object_ids( $object_type ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; rows change every batch.
		return self::ids( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT object_id FROM %i WHERE object_type = %s', $this->table_name(), (string) $object_type ) ) );
	}

	/**
	 * Whether an object type and context are known.
	 *
	 * @param string $object_type Object type.
	 * @param string $context     Context.
	 * @return bool
	 */
	private static function valid( $object_type, $context ) {
		return in_array( $object_type, self::OBJECT_TYPES, true ) && in_array( $context, self::CONTEXTS, true );
	}

	/**
	 * The stored values of a row's description: post type and status (20 characters each, the
	 * column width) and the archive flag.
	 *
	 * @param array<string, mixed> $meta post_type, post_status, in_archive_area.
	 * @return array{0: string, 1: string, 2: int}
	 */
	private static function meta_values( array $meta ) {
		return array(
			substr( sanitize_key( isset( $meta['post_type'] ) ? (string) $meta['post_type'] : '' ), 0, 20 ),
			substr( sanitize_key( isset( $meta['post_status'] ) ? (string) $meta['post_status'] : '' ), 0, 20 ),
			empty( $meta['in_archive_area'] ) ? 0 : 1,
		);
	}

	/**
	 * Positive integers, unique, in the given order.
	 *
	 * @param array<int, mixed> $values Values.
	 * @return int[]
	 */
	private static function ids( array $values ) {
		return array_values( array_unique( array_filter( array_map( 'absint', $values ) ) ) );
	}
}
