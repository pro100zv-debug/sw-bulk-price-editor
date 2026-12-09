<?php
/**
 * Removes the plugin's tables and options when it is deleted.
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}swbpe_items" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}swbpe_runs" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'swbpe\\_queue\\_%'" ); // phpcs:ignore WordPress.DB
delete_option( 'swbpe_db_version' );
