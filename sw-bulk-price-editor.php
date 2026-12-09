<?php
/**
 * Plugin Name:          SW Bulk Price Editor
 * Description:          Bulk change WooCommerce prices by category and attributes: exact price, percentage or amount, with preview and undo.
 * Version:              1.0.4
 * Author:               SergioWeb
 * Author URI:           https://sergioweb.es/
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.0
 * WC tested up to:      10.3
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          sw-bulk-price-editor
 * Domain Path:          /languages
 * Update URI:           https://github.com/pro100zv-debug/sw-bulk-price-editor
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'ABSPATH' ) || exit;

define( 'SWBPE_VERSION', '1.0.4' );
define( 'SWBPE_FILE', __FILE__ );
define( 'SWBPE_DIR', plugin_dir_path( __FILE__ ) );
define( 'SWBPE_URL', plugin_dir_url( __FILE__ ) );

require_once SWBPE_DIR . 'includes/class-swbpe-calculator.php';
require_once SWBPE_DIR . 'includes/class-swbpe-query.php';
require_once SWBPE_DIR . 'includes/class-swbpe-log.php';
require_once SWBPE_DIR . 'includes/class-swbpe-processor.php';
require_once SWBPE_DIR . 'includes/class-swbpe-admin.php';

register_activation_hook( __FILE__, array( 'SWBPE_Log', 'install' ) );

// The plugin only edits products, but WooCommerce asks every plugin to declare HPOS support.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

// Regional Spanish/Russian variants (es_MX, ru_UA…) use the bundled base translation.
add_filter(
	'load_textdomain_mofile',
	function ( $mofile, $domain ) {
		if ( 'sw-bulk-price-editor' !== $domain || file_exists( $mofile ) ) {
			return $mofile;
		}
		$map = array(
			'es' => 'es_ES',
			'ru' => 'ru_RU',
		);
		$locale = determine_locale();
		$lang   = substr( $locale, 0, 2 );
		if ( isset( $map[ $lang ] ) ) {
			$fallback = SWBPE_DIR . 'languages/sw-bulk-price-editor-' . $map[ $lang ] . '.mo';
			if ( file_exists( $fallback ) ) {
				return $fallback;
			}
		}
		return $mofile;
	},
	10,
	2
);

add_action(
	'plugins_loaded',
	function () {
		load_plugin_textdomain( 'sw-bulk-price-editor', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( is_admin() ) {
			SWBPE_Log::maybe_upgrade();
			new SWBPE_Admin();
		}
	}
);

// Updates from GitHub releases (checked only in the admin and by WP-Cron).
if ( ( is_admin() || wp_doing_cron() ) && file_exists( SWBPE_DIR . 'plugin-update-checker/plugin-update-checker.php' ) ) {
	require_once SWBPE_DIR . 'plugin-update-checker/plugin-update-checker.php';
	$swbpe_updates = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/pro100zv-debug/sw-bulk-price-editor/',
		__FILE__,
		'sw-bulk-price-editor'
	);
	$swbpe_updates->setBranch( 'main' );
	$swbpe_updates->getVcsApi()->enableReleaseAssets();

	// Icon and banner on the WordPress update screens.
	$swbpe_updates->addResultFilter(
		function ( $info ) {
			if ( $info ) {
				$info->icons   = array(
					'1x' => SWBPE_URL . 'assets/icon-128x128.png',
					'2x' => SWBPE_URL . 'assets/icon-256x256.png',
				);
				$info->banners = array(
					'low'  => SWBPE_URL . 'assets/banner-772x250.png',
					'high' => SWBPE_URL . 'assets/banner-1544x500.png',
				);
			}
			return $info;
		}
	);
}
