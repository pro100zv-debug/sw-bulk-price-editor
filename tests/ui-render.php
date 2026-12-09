<?php
/**
 * Prints the admin page as a standalone HTML file for browser tests
 * (AJAX is replaced by a fake in tests/ui-test.py).
 *
 * Run: php tests/ui-render.php > /tmp/swbpe.html
 *
 * @package SW_Bulk_Price_Editor
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'SWBPE_VERSION', '1.0.0' );
define( 'SWBPE_FILE', __FILE__ );
define( 'SWBPE_URL', '' );

function __( $s ) { return $s; }
function esc_html__( $s ) { return htmlspecialchars( $s ); }
function esc_html_e( $s ) { echo htmlspecialchars( $s ); }
function esc_attr_e( $s ) { echo htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function current_user_can() { return true; }
function is_wp_error() { return false; }
function add_action() {}
function add_filter() {}
function plugin_basename( $f ) { return basename( $f ); }
function wc_attribute_taxonomy_name( $n ) { return 'pa_' . $n; }
function wc_get_attribute_taxonomies() {
	return array(
		(object) array( 'attribute_name' => 'color', 'attribute_label' => 'Color' ),
		(object) array( 'attribute_name' => 'talla', 'attribute_label' => 'Talla' ),
	);
}
function get_terms( $a ) {
	$t = array(
		'product_cat' => array( 0 => array( array( 10, 'Camisetas' ), array( 11, 'Polos' ) ), 10 => array( array( 12, 'Manga corta' ) ) ),
		'pa_color'    => array( array( 'negro', 'Negro' ), array( 'blanco', 'Blanco' ) ),
		'pa_talla'    => array( array( 'm', 'M' ), array( 'l', 'L' ) ),
	);
	if ( 'product_cat' === $a['taxonomy'] ) {
		$list = isset( $t['product_cat'][ $a['parent'] ] ) ? $t['product_cat'][ $a['parent'] ] : array();
		return array_map( fn( $x ) => (object) array( 'term_id' => $x[0], 'name' => $x[1] ), $list );
	}
	return array_map( fn( $x ) => (object) array( 'slug' => $x[0], 'name' => $x[1] ), $t[ $a['taxonomy'] ] );
}

class SWBPE_Log {
	public static function latest_runs() {
		return array(
			array( 'id' => 7, 'created_at' => '2026-12-09 10:00:00', 'summary' => 'Regular price: +10%', 'rule' => '{"target":"regular","op":"inc_pct","value":10,"rounding":"none"}', 'updated' => 4, 'total' => 4, 'status' => 'done', 'conflicts' => 0 ),
			array( 'id' => 6, 'created_at' => '2026-12-09 09:00:00', 'summary' => 'Sale price: = 9', 'rule' => '{"target":"sale","op":"set","value":9,"rounding":"none"}', 'updated' => 2, 'total' => 9, 'status' => 'running', 'conflicts' => 0 ),
		);
	}
}
function mysql2date( $f, $d ) { return $d; }
function get_option() { return 'Y-m-d'; }
function wc_format_localized_decimal( $v ) { return str_replace( '.', ',', (string) $v ); }

require dirname( __DIR__ ) . '/includes/class-swbpe-admin.php';

$admin = new SWBPE_Admin();
ob_start();
$admin->render();
$page = ob_get_clean();
$css  = file_get_contents( dirname( __DIR__ ) . '/assets/admin.css' );
$js   = file_get_contents( dirname( __DIR__ ) . '/assets/admin.js' );
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style><?php echo $css; ?></style>
<script src="file:///usr/share/javascript/jquery/jquery.min.js"></script>
<script>window.SWBPE = { ajax: '/ajax', nonce: 'n', i18n: {
	searching: 'Searching…', confirmApply: 'Change prices of %d items?', confirmUndo: 'Restore?',
	applying: 'Changing prices: %1$d of %2$d', undoing: 'Restoring prices: %1$d of %2$d',
	doneApply: 'Done. Changed: %1$d, skipped: %2$d.', doneUndo: 'Done. Restored: %1$d, left as is: %2$d.',
	error: 'Error:', connection: 'Connection problem.', previewFirst: 'Filters changed. Click Preview again.', valueRequired: 'Enter a value.' } };</script>
</head><body><?php echo $page; ?>
<script>window.__installFake && window.__installFake();</script>
<script><?php echo $js; ?></script>
</body></html>
