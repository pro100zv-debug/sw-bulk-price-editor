<?php
/**
 * Change history: runs and per-item old/new prices (used for undo).
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Database tables for runs and the change log.
 */
class SWBPE_Log {

	const DB_VERSION = '1.0.0';
	const KEEP_RUNS  = 30;

	/**
	 * Runs table name.
	 *
	 * @return string
	 */
	public static function runs_table() {
		global $wpdb;
		return $wpdb->prefix . 'swbpe_runs';
	}

	/**
	 * Items table name.
	 *
	 * @return string
	 */
	public static function items_table() {
		global $wpdb;
		return $wpdb->prefix . 'swbpe_items';
	}

	/**
	 * Creates or updates the tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs_table();
		$items   = self::items_table();

		dbDelta(
			"CREATE TABLE {$runs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			summary text NOT NULL,
			rule longtext NOT NULL,
			total int(11) unsigned NOT NULL DEFAULT 0,
			processed int(11) unsigned NOT NULL DEFAULT 0,
			updated int(11) unsigned NOT NULL DEFAULT 0,
			skipped int(11) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'running',
			undo_pointer bigint(20) unsigned NOT NULL DEFAULT 0,
			restored int(11) unsigned NOT NULL DEFAULT 0,
			conflicts int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			old_regular varchar(40) NOT NULL DEFAULT '',
			old_sale varchar(40) NOT NULL DEFAULT '',
			new_regular varchar(40) NOT NULL DEFAULT '',
			new_sale varchar(40) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY run_id (run_id)
			) {$charset};"
		);
		update_option( 'swbpe_db_version', self::DB_VERSION, false );
	}

	/**
	 * Installs the tables if the plugin was updated or copied without activation.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'swbpe_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates a run and stores its queue of IDs.
	 *
	 * @param string $summary Human readable summary.
	 * @param array  $rule    Normalized rule.
	 * @param int[]  $ids     IDs to process.
	 * @return int Run ID.
	 */
	public static function create_run( $summary, array $rule, array $ids ) {
		global $wpdb;
		$wpdb->insert(
			self::runs_table(),
			array(
				'created_at' => current_time( 'mysql' ),
				'user_id'    => get_current_user_id(),
				'summary'    => $summary,
				'rule'       => wp_json_encode( $rule ),
				'total'      => count( $ids ),
				'status'     => 'running',
			)
		);
		$run_id = (int) $wpdb->insert_id;
		update_option( 'swbpe_queue_' . $run_id, $ids, false );
		self::cleanup();
		return $run_id;
	}

	/**
	 * Gets a run.
	 *
	 * @param int $run_id Run ID.
	 * @return array|null
	 */
	public static function get_run( $run_id ) {
		global $wpdb;
		$table = self::runs_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? $row : null;
	}

	/**
	 * Updates run columns.
	 *
	 * @param int   $run_id Run ID.
	 * @param array $data   Columns.
	 */
	public static function update_run( $run_id, array $data ) {
		global $wpdb;
		$wpdb->update( self::runs_table(), $data, array( 'id' => (int) $run_id ) );
	}

	/**
	 * Gets the queue of a run.
	 *
	 * @param int $run_id Run ID.
	 * @return int[]
	 */
	public static function get_queue( $run_id ) {
		$q = get_option( 'swbpe_queue_' . (int) $run_id, array() );
		return is_array( $q ) ? $q : array();
	}

	/**
	 * Removes the queue of a finished run.
	 *
	 * @param int $run_id Run ID.
	 */
	public static function delete_queue( $run_id ) {
		delete_option( 'swbpe_queue_' . (int) $run_id );
	}

	/**
	 * Logs one changed item.
	 *
	 * @param int   $run_id     Run ID.
	 * @param int   $product_id Product or variation ID.
	 * @param array $old        [regular, sale].
	 * @param array $new        [regular, sale].
	 */
	public static function add_item( $run_id, $product_id, array $old, array $new ) {
		global $wpdb;
		$wpdb->insert(
			self::items_table(),
			array(
				'run_id'      => (int) $run_id,
				'product_id'  => (int) $product_id,
				'old_regular' => (string) $old[0],
				'old_sale'    => (string) $old[1],
				'new_regular' => (string) $new[0],
				'new_sale'    => (string) $new[1],
			)
		);
	}

	/**
	 * Next logged items of a run after a given item ID.
	 *
	 * @param int $run_id Run ID.
	 * @param int $after  Last processed item ID.
	 * @param int $limit  Limit.
	 * @return array
	 */
	public static function get_items( $run_id, $after, $limit ) {
		global $wpdb;
		$table = self::items_table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE run_id = %d AND id > %d ORDER BY id ASC LIMIT %d", $run_id, $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Number of logged items of a run.
	 *
	 * @param int $run_id Run ID.
	 * @return int
	 */
	public static function count_items( $run_id ) {
		global $wpdb;
		$table = self::items_table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE run_id = %d", $run_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Latest runs.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function latest_runs( $limit = 20 ) {
		global $wpdb;
		$table = self::runs_table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Keeps only the latest runs and their logs.
	 */
	private static function cleanup() {
		global $wpdb;
		$runs  = self::runs_table();
		$items = self::items_table();
		$keep  = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$runs} ORDER BY id DESC LIMIT 1 OFFSET %d", self::KEEP_RUNS - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $keep ) {
			$old = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$runs} WHERE id < %d", $keep ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $old as $id ) {
				delete_option( 'swbpe_queue_' . (int) $id );
			}
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$items} WHERE run_id < %d", $keep ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$runs} WHERE id < %d", $keep ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	}
}
