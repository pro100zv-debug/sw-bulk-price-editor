<?php
/**
 * Finds the products and variations that match the filters.
 * Only reads the database with plain SQL: no product objects are loaded here.
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filter parsing and SQL search.
 */
class SWBPE_Query {

	const TYPES    = array( 'simple', 'variable' );
	const STATUSES = array( 'publish', 'private', 'draft', 'pending' );

	/**
	 * Cleans raw filters from the form.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function parse_filters( array $in ) {
		$types = isset( $in['types'] ) ? array_values( array_intersect( self::TYPES, (array) $in['types'] ) ) : array();

		$statuses = isset( $in['statuses'] ) ? array_values( array_intersect( self::STATUSES, (array) $in['statuses'] ) ) : array();

		$categories = isset( $in['categories'] ) ? array_values( array_filter( array_map( 'absint', (array) $in['categories'] ) ) ) : array();

		$products = isset( $in['products'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) $in['products'] ) ) ) ) : array();

		$attrs = array();
		if ( ! empty( $in['attr'] ) && is_array( $in['attr'] ) ) {
			$allowed = function_exists( 'wc_get_attribute_taxonomy_names' ) ? wc_get_attribute_taxonomy_names() : array();
			foreach ( $in['attr'] as $tax => $slugs ) {
				$tax = sanitize_key( $tax );
				if ( ! in_array( $tax, $allowed, true ) ) {
					continue;
				}
				$slugs = array_values( array_unique( array_filter( array_map( 'sanitize_title', array_map( 'wp_unslash', (array) $slugs ) ) ) ) );
				if ( $slugs ) {
					$attrs[ $tax ] = $slugs;
				}
			}
		}

		return array(
			'types'       => $types,
			'statuses'    => $statuses,
			'categories'  => $categories,
			'products'    => $products,
			'attrs'       => $attrs,
			'include_any' => ! empty( $in['include_any'] ),
		);
	}

	/**
	 * Turns parsed filters into term_taxonomy IDs (WordPress lookups).
	 *
	 * @param array $f Parsed filters.
	 * @return array
	 */
	public static function resolve( array $f ) {
		$type_tt = array();
		foreach ( self::TYPES as $type ) {
			$term             = get_term_by( 'slug', $type, 'product_type' );
			$type_tt[ $type ] = $term ? (int) $term->term_taxonomy_id : 0;
		}

		$cat_tt = null;
		if ( $f['categories'] ) {
			$term_ids = $f['categories'];
			foreach ( $f['categories'] as $id ) {
				$children = get_term_children( $id, 'product_cat' );
				if ( is_array( $children ) ) {
					$term_ids = array_merge( $term_ids, $children );
				}
			}
			$terms  = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'include'    => array_unique( array_map( 'intval', $term_ids ) ),
					'hide_empty' => false,
				)
			);
			$cat_tt = is_wp_error( $terms ) ? array() : array_map( 'intval', wp_list_pluck( $terms, 'term_taxonomy_id' ) );
		}

		$attrs = array();
		foreach ( $f['attrs'] as $tax => $slugs ) {
			$terms   = get_terms(
				array(
					'taxonomy'   => $tax,
					'slug'       => $slugs,
					'hide_empty' => false,
				)
			);
			$terms   = is_wp_error( $terms ) ? array() : $terms;
			$attrs[] = array(
				'meta_key' => 'attribute_' . $tax, // phpcs:ignore WordPress.DB.SlowDBQuery
				'slugs'    => wp_list_pluck( $terms, 'slug' ),
				'tt'       => array_map( 'intval', wp_list_pluck( $terms, 'term_taxonomy_id' ) ),
			);
		}

		return array(
			'types'       => $f['types'],
			'statuses'    => $f['statuses'],
			'type_tt'     => $type_tt,
			'cat_tt'      => $cat_tt,
			'products'    => isset( $f['products'] ) ? $f['products'] : array(),
			'attrs'       => $attrs,
			'include_any' => $f['include_any'],
		);
	}

	/**
	 * Returns IDs of simple products and variations to update.
	 *
	 * Selected products (if any) limit the search to those products and their
	 * variations. Inside one attribute any of the selected values matches; between
	 * attributes all must match. Variations set to "Any <attribute>" match
	 * when include_any is on and the parent product has one of the values.
	 *
	 * @param array $r    Resolved filters (see resolve()).
	 * @param wpdb  $db   Database object.
	 * @return int[]
	 */
	public static function find_ids( array $r, $db ) {
		if ( ! $r['types'] || ! $r['statuses'] ) {
			return array();
		}
		if ( null !== $r['cat_tt'] && ! $r['cat_tt'] ) {
			return array();
		}
		foreach ( $r['attrs'] as $a ) {
			if ( ! $a['tt'] ) {
				return array(); // A selected value no longer exists: nothing can match.
			}
		}

		$ids = array();
		if ( in_array( 'simple', $r['types'], true ) && $r['type_tt']['simple'] ) {
			$ids = array_merge( $ids, self::find_simple( $r, $db ) );
		}
		if ( in_array( 'variable', $r['types'], true ) && $r['type_tt']['variable'] ) {
			$ids = array_merge( $ids, self::find_variations( $r, $db ) );
		}
		$ids = array_map( 'intval', $ids );
		sort( $ids );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Simple products.
	 *
	 * @param array $r  Resolved filters.
	 * @param wpdb  $db Database.
	 * @return array
	 */
	private static function find_simple( array $r, $db ) {
		$tr     = $db->term_relationships;
		$args   = $r['statuses'];
		$sql    = "SELECT p.ID FROM {$db->posts} p WHERE p.post_type = 'product' AND p.post_status IN (" . self::ph( $r['statuses'], '%s' ) . ')';
		$sql   .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id = %d)";
		$args[] = $r['type_tt']['simple'];

		if ( null !== $r['cat_tt'] ) {
			$sql .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id IN (" . self::ph( $r['cat_tt'], '%d' ) . '))';
			$args = array_merge( $args, $r['cat_tt'] );
		}
		if ( ! empty( $r['products'] ) ) {
			$sql .= ' AND p.ID IN (' . self::ph( $r['products'], '%d' ) . ')';
			$args = array_merge( $args, $r['products'] );
		}
		foreach ( $r['attrs'] as $a ) {
			$sql .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id IN (" . self::ph( $a['tt'], '%d' ) . '))';
			$args = array_merge( $args, $a['tt'] );
		}

		return $db->get_col( $db->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Variations of variable products.
	 *
	 * @param array $r  Resolved filters.
	 * @param wpdb  $db Database.
	 * @return array
	 */
	private static function find_variations( array $r, $db ) {
		$tr   = $db->term_relationships;
		$pm   = $db->postmeta;
		$sql  = "SELECT v.ID FROM {$db->posts} v INNER JOIN {$db->posts} p ON p.ID = v.post_parent";
		$sql .= " WHERE v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private')";
		$sql .= " AND p.post_type = 'product' AND p.post_status IN (" . self::ph( $r['statuses'], '%s' ) . ')';
		$args = $r['statuses'];

		$sql   .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id = %d)";
		$args[] = $r['type_tt']['variable'];

		if ( null !== $r['cat_tt'] ) {
			$sql .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id IN (" . self::ph( $r['cat_tt'], '%d' ) . '))';
			$args = array_merge( $args, $r['cat_tt'] );
		}
		if ( ! empty( $r['products'] ) ) {
			$sql .= ' AND p.ID IN (' . self::ph( $r['products'], '%d' ) . ')';
			$args = array_merge( $args, $r['products'] );
		}

		foreach ( $r['attrs'] as $a ) {
			// 1) The variation itself has one of the selected values.
			$match  = "v.ID IN (SELECT post_id FROM {$pm} WHERE meta_key = %s AND meta_value IN (" . self::ph( $a['slugs'], '%s' ) . '))';
			$args[] = $a['meta_key'];
			$args   = array_merge( $args, $a['slugs'] );

			// 2) The attribute is not used for variations (e.g. one color per product,
			// variations only by size): the parent product must have the value.
			$match .= " OR (v.ID NOT IN (SELECT post_id FROM {$pm} WHERE meta_key = %s)";
			$match .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id IN (" . self::ph( $a['tt'], '%d' ) . ')))';
			$args[] = $a['meta_key'];
			$args   = array_merge( $args, $a['tt'] );

			// 3) The variation is set to "Any <attribute>".
			if ( $r['include_any'] ) {
				$match .= " OR (v.ID IN (SELECT post_id FROM {$pm} WHERE meta_key = %s AND meta_value = '')";
				$match .= " AND p.ID IN (SELECT object_id FROM {$tr} WHERE term_taxonomy_id IN (" . self::ph( $a['tt'], '%d' ) . ')))';
				$args[] = $a['meta_key'];
				$args   = array_merge( $args, $a['tt'] );
			}
			$sql .= ' AND (' . $match . ')';
		}

		return $db->get_col( $db->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Reads title, parent and current prices for a list of IDs (two queries per 500 IDs).
	 *
	 * @param int[] $ids IDs.
	 * @param wpdb  $db  Database.
	 * @return array id => [id, title, parent, regular, sale]
	 */
	public static function fetch_rows( array $ids, $db ) {
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$ph    = self::ph( $chunk, '%d' );
			$posts = $db->get_results( $db->prepare( "SELECT ID, post_title, post_parent FROM {$db->posts} WHERE ID IN ($ph)", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $posts as $p ) {
				$out[ (int) $p['ID'] ] = array(
					'id'      => (int) $p['ID'],
					'title'   => $p['post_title'],
					'parent'  => (int) $p['post_parent'],
					'regular' => '',
					'sale'    => '',
				);
			}
			$meta = $db->get_results( $db->prepare( "SELECT post_id, meta_key, meta_value FROM {$db->postmeta} WHERE meta_key IN ('_regular_price', '_sale_price') AND post_id IN ($ph)", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $meta as $m ) {
				$id = (int) $m['post_id'];
				if ( isset( $out[ $id ] ) ) {
					$out[ $id ][ '_regular_price' === $m['meta_key'] ? 'regular' : 'sale' ] = (string) $m['meta_value'];
				}
			}
		}
		$sorted = array();
		foreach ( $ids as $id ) {
			if ( isset( $out[ $id ] ) ) {
				$sorted[ $id ] = $out[ $id ];
			}
		}
		return $sorted;
	}

	/**
	 * Placeholder list.
	 *
	 * @param array  $items Items.
	 * @param string $ph    Placeholder.
	 * @return string
	 */
	private static function ph( array $items, $ph ) {
		return implode( ', ', array_fill( 0, count( $items ), $ph ) );
	}
}
