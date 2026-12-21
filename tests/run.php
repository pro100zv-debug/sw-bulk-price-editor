<?php
/**
 * Tests on SQLite: real SQL of the plugin against WordPress-like tables,
 * with small fake versions of the WordPress/WooCommerce functions it uses.
 *
 * Run: php tests/run.php
 *
 * @package SW_Bulk_Price_Editor
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

// ---------------------------------------------------------------- fake wpdb.
class Fake_WPDB {
	public $prefix             = 'wp_';
	public $posts              = 'wp_posts';
	public $postmeta           = 'wp_postmeta';
	public $term_relationships = 'wp_term_relationships';
	public $insert_id          = 0;
	public $pdo;
	public $queries            = 0;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$pdo = $this->pdo;
		$i   = 0;
		return preg_replace_callback(
			'/%[dsf]/',
			function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ];
				return '%s' === $m[0] ? $pdo->quote( (string) $v ) : ( '%d' === $m[0] ? (string) (int) $v : (string) (float) $v );
			},
			$sql
		);
	}
	public function get_col( $sql ) {
		++$this->queries;
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}
	public function get_results( $sql, $mode = null ) {
		++$this->queries;
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
	}
	public function get_row( $sql, $mode = null ) {
		$r = $this->get_results( $sql );
		return $r ? $r[0] : null;
	}
	public function get_var( $sql ) {
		$r = $this->pdo->query( $sql )->fetch( PDO::FETCH_NUM );
		return $r ? $r[0] : null;
	}
	public function query( $sql ) {
		return $this->pdo->exec( $sql );
	}
	public function insert( $table, $data ) {
		$cols = implode( ',', array_keys( $data ) );
		$ph   = implode( ',', array_fill( 0, count( $data ), '?' ) );
		$this->pdo->prepare( "INSERT INTO $table ($cols) VALUES ($ph)" )->execute( array_values( $data ) );
		$this->insert_id = (int) $this->pdo->lastInsertId();
	}
	public function update( $table, $data, $where ) {
		$set = implode( ',', array_map( fn( $k ) => "$k = ?", array_keys( $data ) ) );
		$wh  = implode( ' AND ', array_map( fn( $k ) => "$k = ?", array_keys( $where ) ) );
		$this->pdo->prepare( "UPDATE $table SET $set WHERE $wh" )->execute( array_merge( array_values( $data ), array_values( $where ) ) );
	}
}

$GLOBALS['wpdb'] = new Fake_WPDB();
$GLOBALS['opts'] = array();
$GLOBALS['sync'] = array();

// ------------------------------------------------- fake WordPress functions.
function current_time() { return '2026-12-09 10:00:00'; }
function get_current_user_id() { return 1; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
function apply_filters( $tag, $v ) { return $v; }
function do_action() {}
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
function sanitize_title( $t ) { return strtolower( preg_replace( '/[^A-Za-z0-9%\-_]+/', '-', trim( $t ) ) ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( $v ); }
function wc_get_attribute_taxonomy_names() { return array( 'pa_color', 'pa_talla' ); }
function wc_delete_product_transients( $id ) { $GLOBALS['sync'][] = 'transients:' . $id; }

class WC_Product_Variable {
	public static function sync( $id ) { $GLOBALS['sync'][] = 'sync:' . $id; }
}

function meta( $id, $key ) {
	global $wpdb;
	$v = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key ) );
	return null === $v ? '' : $v;
}
function set_meta( $id, $key, $value ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key ) );
	$wpdb->insert( 'wp_postmeta', array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) );
}

class Fake_Product {
	public $id, $type, $parent, $reg, $sale;
	public static $saves = 0;
	public function __construct( $id, $type, $parent ) {
		$this->id     = $id;
		$this->type   = $type;
		$this->parent = $parent;
		$this->reg    = meta( $id, '_regular_price' );
		$this->sale   = meta( $id, '_sale_price' );
	}
	public function is_type( $t ) { return $t === $this->type; }
	public function get_parent_id() { return $this->parent; }
	public function get_regular_price( $c = 'view' ) { return $this->reg; }
	public function get_sale_price( $c = 'view' ) { return $this->sale; }
	public function set_regular_price( $v ) { $this->reg = $v; }
	public function set_sale_price( $v ) { $this->sale = $v; }
	public function save() {
		++self::$saves;
		set_meta( $this->id, '_regular_price', $this->reg );
		set_meta( $this->id, '_sale_price', $this->sale );
		set_meta( $this->id, '_price', '' !== $this->sale ? $this->sale : $this->reg );
	}
}

function wc_get_product( $id ) {
	global $wpdb;
	$p = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM wp_posts WHERE ID = %d', $id ) );
	if ( ! $p ) {
		return false;
	}
	if ( 'product_variation' === $p['post_type'] ) {
		return new Fake_Product( (int) $id, 'variation', (int) $p['post_parent'] );
	}
	$type = $wpdb->get_var( $wpdb->prepare( "SELECT t.slug FROM wp_term_relationships r JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = r.term_taxonomy_id JOIN wp_terms t ON t.term_id = tt.term_id WHERE r.object_id = %d AND tt.taxonomy = 'product_type'", $id ) );
	return new Fake_Product( (int) $id, $type, 0 );
}

require dirname( __DIR__ ) . '/includes/class-swbpe-calculator.php';
require dirname( __DIR__ ) . '/includes/class-swbpe-query.php';
require dirname( __DIR__ ) . '/includes/class-swbpe-log.php';
require dirname( __DIR__ ) . '/includes/class-swbpe-processor.php';

// ------------------------------------------------------------ test helpers.
$fails = 0;
$count = 0;
function check( $name, $got, $want ) {
	global $fails, $count;
	++$count;
	if ( $got === $want ) {
		echo "  ok   $name\n";
	} else {
		++$fails;
		echo "  FAIL $name\n       got:  " . json_encode( $got ) . "\n       want: " . json_encode( $want ) . "\n";
	}
}

// ---------------------------------------------------------------- schema.
$db = $GLOBALS['wpdb'];
$db->query( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_parent INTEGER DEFAULT 0, post_title TEXT)' );
$db->query( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)' );
$db->query( 'CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, slug TEXT)' );
$db->query( 'CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT)' );
$db->query( 'CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)' );
$db->query( "CREATE TABLE wp_swbpe_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, user_id INTEGER DEFAULT 0, summary TEXT, rule TEXT, total INTEGER DEFAULT 0, processed INTEGER DEFAULT 0, updated INTEGER DEFAULT 0, skipped INTEGER DEFAULT 0, status TEXT DEFAULT 'running', undo_pointer INTEGER DEFAULT 0, restored INTEGER DEFAULT 0, conflicts INTEGER DEFAULT 0)" );
$db->query( "CREATE TABLE wp_swbpe_items (id INTEGER PRIMARY KEY AUTOINCREMENT, run_id INTEGER, product_id INTEGER, old_regular TEXT DEFAULT '', old_sale TEXT DEFAULT '', new_regular TEXT DEFAULT '', new_sale TEXT DEFAULT '')" );

// Terms: tt id = term id for simplicity.
$terms = array(
	1  => array( 'simple', 'product_type' ),
	2  => array( 'variable', 'product_type' ),
	10 => array( 'camisetas', 'product_cat' ),
	11 => array( 'polos', 'product_cat' ),
	20 => array( 'negro', 'pa_color' ),
	21 => array( 'blanco', 'pa_color' ),
	22 => array( 'verde', 'pa_color' ),
	30 => array( 'm', 'pa_talla' ),
	31 => array( 'l', 'pa_talla' ),
);
foreach ( $terms as $id => $t ) {
	$db->insert( 'wp_terms', array( 'term_id' => $id, 'slug' => $t[0] ) );
	$db->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $id, 'term_id' => $id, 'taxonomy' => $t[1] ) );
}

function product( $id, $type, $status, $title, $tts, $reg = '', $sale = '' ) {
	global $db;
	$db->insert( 'wp_posts', array( 'ID' => $id, 'post_type' => 'product', 'post_status' => $status, 'post_title' => $title ) );
	foreach ( array_merge( array( 'simple' === $type ? 1 : 2 ), $tts ) as $tt ) {
		$db->insert( 'wp_term_relationships', array( 'object_id' => $id, 'term_taxonomy_id' => $tt ) );
	}
	if ( 'simple' === $type ) {
		set_meta( $id, '_regular_price', $reg );
		set_meta( $id, '_sale_price', $sale );
	}
}
function variation( $id, $parent, $status, $color, $talla, $reg, $sale = '' ) {
	global $db;
	$db->insert( 'wp_posts', array( 'ID' => $id, 'post_type' => 'product_variation', 'post_status' => $status, 'post_parent' => $parent, 'post_title' => "Var $id" ) );
	set_meta( $id, 'attribute_pa_color', $color );
	set_meta( $id, 'attribute_pa_talla', $talla );
	set_meta( $id, '_regular_price', $reg );
	set_meta( $id, '_sale_price', $sale );
}

product( 100, 'simple', 'publish', 'Camiseta negra M', array( 10, 20, 30 ), '10' );
product( 101, 'simple', 'publish', 'Camiseta blanca L', array( 10, 21, 31 ), '12', '9' );
product( 102, 'simple', 'draft', 'Polo negro M', array( 11, 20, 30 ), '20' );
product( 200, 'variable', 'publish', 'Camiseta variable', array( 10, 20, 21, 30, 31 ) );
variation( 201, 200, 'publish', 'negro', 'm', '15' );
variation( 202, 200, 'publish', 'negro', 'l', '15' );
variation( 203, 200, 'publish', 'blanco', 'm', '16', '14' );
variation( 204, 200, 'publish', '', 'm', '17' );     // "Any color".
variation( 205, 200, 'trash', 'negro', 'm', '15' );  // Trashed: never touched.
variation( 206, 200, 'private', 'negro', 'm', '15' ); // Disabled variation.
product( 300, 'variable', 'publish', 'Polo variable', array( 11, 20, 30 ) );
variation( 301, 300, 'publish', 'negro', 'm', '20' );

function variation_size_only( $id, $parent, $talla, $reg ) {
	global $db;
	$db->insert( 'wp_posts', array( 'ID' => $id, 'post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => $parent, 'post_title' => "Var $id" ) );
	set_meta( $id, 'attribute_pa_talla', $talla );
	set_meta( $id, '_regular_price', $reg );
	set_meta( $id, '_sale_price', '' );
}
// Like buje.es: one color per product (parent attribute), variations only by size.
$db->insert( 'wp_terms', array( 'term_id' => 13, 'slug' => 'sudaderas' ) );
$db->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => 13, 'term_id' => 13, 'taxonomy' => 'product_cat' ) );
$db->insert( 'wp_terms', array( 'term_id' => 23, 'slug' => 'manzana' ) );
$db->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => 23, 'term_id' => 23, 'taxonomy' => 'pa_color' ) );
product( 400, 'variable', 'publish', 'Deep Wheel', array( 13, 23, 30, 31 ) );
variation_size_only( 401, 400, 'm', '22.90' );
variation_size_only( 402, 400, 'l', '22.90' );
product( 410, 'variable', 'publish', 'Eco Urbano', array( 13, 22, 30 ) );
variation_size_only( 411, 410, 'm', '22.90' );

function resolved( $over = array() ) {
	return array_merge(
		array(
			'types'       => array( 'simple', 'variable' ),
			'statuses'    => array( 'publish' ),
			'type_tt'     => array( 'simple' => 1, 'variable' => 2 ),
			'cat_tt'      => null,
			'attrs'       => array(),
			'include_any' => true,
		),
		$over
	);
}
$color = fn( $slugs, $tt ) => array( 'meta_key' => 'attribute_pa_color', 'slugs' => $slugs, 'tt' => $tt );
$talla = fn( $slugs, $tt ) => array( 'meta_key' => 'attribute_pa_talla', 'slugs' => $slugs, 'tt' => $tt );

// ------------------------------------------------------------- calculator.
echo "Calculator\n";
$rule = fn( $t, $op, $v, $r = 'none' ) => SWBPE_Calculator::normalize_rule( array( 'target' => $t, 'op' => $op, 'value' => $v, 'rounding' => $r ), 2 );
$c    = fn( $reg, $sale, $rl ) => SWBPE_Calculator::compute( $reg, $sale, $rl );

check( '+10% regular', $c( '10', '', $rule( 'regular', 'inc_pct', '10' ) )['regular'], '11.00' );
check( '+10% with comma value', $c( '10', '', $rule( 'regular', 'inc_pct', '10,5' ) )['regular'], '11.05' );
check( '-25% regular', $c( '20', '', $rule( 'regular', 'dec_pct', '25' ) )['regular'], '15.00' );
check( 'set regular', $c( '20', '', $rule( 'regular', 'set', '18.5' ) )['regular'], '18.50' );
check( 'set regular on empty price', $c( '', '', $rule( 'regular', 'set', '18' ) )['regular'], '18.00' );
check( '+amount', $c( '20', '', $rule( 'regular', 'inc_amt', '2.5' ) )['regular'], '22.50' );
check( 'round .99 up', $c( '10', '', $rule( 'regular', 'inc_pct', '2', '99' ) )['regular'], '10.99' );
check( 'round .99 stays', SWBPE_Calculator::round_price( 10.99, '99', 2 ), 10.99 );
check( 'round .99 from 11.00', SWBPE_Calculator::round_price( 11.0, '99', 2 ), 11.99 );
check( 'round .95', SWBPE_Calculator::round_price( 12.3, '95', 2 ), 12.95 );
check( 'round int', SWBPE_Calculator::round_price( 12.5, 'int', 2 ), 13.0 );
check( 'regular below sale → skip', $c( '12', '9', $rule( 'regular', 'dec_pct', '30' ) )['reason'], 'sale_not_lower' );
check( 'percent on empty regular → skip', $c( '', '', $rule( 'regular', 'inc_pct', '10' ) )['reason'], 'no_regular' );
check( 'sale = 20% off regular', $c( '16', '', $rule( 'sale', 'sale_pct_of_regular', '20' ) )['sale'], '12.80' );
check( 'sale keeps regular', $c( '16', '', $rule( 'sale', 'sale_pct_of_regular', '20' ) )['regular'], '16' );
check( 'sale set >= regular → skip', $c( '16', '', $rule( 'sale', 'set', '16' ) )['reason'], 'sale_not_lower' );
check( 'sale -10% of empty sale → skip', $c( '16', '', $rule( 'sale', 'dec_pct', '10' ) )['reason'], 'no_sale' );
check( 'clear sale', $c( '16', '14', $rule( 'sale', 'clear_sale', '' ) )['sale'], '' );
check( 'clear empty sale → skip', $c( '16', '', $rule( 'sale', 'clear_sale', '' ) )['reason'], 'no_sale' );
check( 'unchanged → skip', $c( '10.00', '', $rule( 'regular', 'set', '10' ) )['reason'], 'unchanged' );
check( 'zero → skip', $c( '10', '', $rule( 'regular', 'dec_amt', '10' ) )['reason'], 'not_positive' );
check( 'sale-only op forced off for regular', $rule( 'regular', 'clear_sale', '' )['op'], 'set' );
check( 'validate: empty value', SWBPE_Calculator::validate_rule( $rule( 'regular', 'inc_pct', '' ) ), 'value_required' );
check( 'validate: 100% decrease', SWBPE_Calculator::validate_rule( $rule( 'regular', 'dec_pct', '100' ) ), 'pct_too_big' );
check( 'validate: clear sale needs no value', SWBPE_Calculator::validate_rule( $rule( 'sale', 'clear_sale', '' ) ), '' );

// ---------------------------------------------------------------- filters.
echo "Filters\n";
$f = SWBPE_Query::parse_filters(
	array(
		'types'       => array( 'simple', 'hack' ),
		'statuses'    => array( 'publish', 'trash' ),
		'categories'  => array( '10', 'x' ),
		'attr'        => array(
			'pa_color' => array( 'negro', 'Blanco' ),
			'pa_evil'  => array( 'x' ),
			'pa_talla' => array(),
		),
		'include_any' => '1',
	)
);
check( 'types cleaned', $f['types'], array( 'simple' ) );
check( 'statuses cleaned', $f['statuses'], array( 'publish' ) );
check( 'categories cleaned', $f['categories'], array( 10 ) );
check( 'unknown/empty attributes dropped', $f['attrs'], array( 'pa_color' => array( 'negro', 'blanco' ) ) );
check( 'include_any', $f['include_any'], true );

// ------------------------------------------------------------------ query.
echo "Query\n";
$q = fn( $over ) => SWBPE_Query::find_ids( resolved( $over ), $db );

check( 'negro + M in Camisetas', $q( array( 'cat_tt' => array( 10 ), 'attrs' => array( $color( array( 'negro' ), array( 20 ) ), $talla( array( 'm' ), array( 30 ) ) ) ) ), array( 100, 201, 204, 206 ) );
check( 'same without "Any"', $q( array( 'cat_tt' => array( 10 ), 'include_any' => false, 'attrs' => array( $color( array( 'negro' ), array( 20 ) ), $talla( array( 'm' ), array( 30 ) ) ) ) ), array( 100, 201, 206 ) );
check( 'blanco OR verde', $q( array( 'cat_tt' => array( 10, 11 ), 'attrs' => array( $color( array( 'blanco', 'verde' ), array( 21, 22 ) ) ) ) ), array( 101, 203, 204 ) );
check( 'Polos, published + draft', $q( array( 'cat_tt' => array( 11 ), 'statuses' => array( 'publish', 'draft' ) ) ), array( 102, 301 ) );
check( 'only simple', $q( array( 'types' => array( 'simple' ) ) ), array( 100, 101 ) );
check( 'only variations, no attribute filters', $q( array( 'types' => array( 'variable' ), 'cat_tt' => array( 10, 11 ) ) ), array( 201, 202, 203, 204, 206, 301 ) );
check( 'verde only: "Any" needs parent with verde', $q( array( 'cat_tt' => array( 10, 11 ), 'attrs' => array( $color( array( 'verde' ), array( 22 ) ) ) ) ), array() );
check( 'deleted value → nothing', $q( array( 'attrs' => array( $color( array(), array() ) ) ) ), array() );
check( 'empty category → nothing', $q( array( 'cat_tt' => array() ) ), array() );

check( 'parent-level color (variations only by size)', $q( array( 'cat_tt' => array( 13 ), 'attrs' => array( $color( array( 'manzana' ), array( 23 ) ) ) ) ), array( 401, 402 ) );
check( 'parent-level color + variation size', $q( array( 'cat_tt' => array( 13 ), 'attrs' => array( $color( array( 'manzana', 'verde' ), array( 23, 22 ) ), $talla( array( 'm' ), array( 30 ) ) ) ) ), array( 401, 411 ) );
check( 'parent-level color, works without "Any" too', $q( array( 'cat_tt' => array( 13 ), 'include_any' => false, 'attrs' => array( $color( array( 'verde' ), array( 22 ) ) ) ) ), array( 411 ) );

check( 'one simple product', $q( array( 'products' => array( 100 ) ) ), array( 100 ) );
check( 'one variable product = its variations', $q( array( 'products' => array( 200 ) ) ), array( 201, 202, 203, 204, 206 ) );
check( 'products + attribute', $q( array( 'products' => array( 200, 300 ), 'attrs' => array( $color( array( 'negro' ), array( 20 ) ), $talla( array( 'm' ), array( 30 ) ) ) ) ), array( 201, 204, 206, 301 ) );
check( 'products + other category = nothing', $q( array( 'products' => array( 100 ), 'cat_tt' => array( 11 ) ) ), array() );
check( 'variable product with only simple type = nothing', $q( array( 'products' => array( 200 ), 'types' => array( 'simple' ) ) ), array() );
$pf = SWBPE_Query::parse_filters( array( 'types' => array( 'simple' ), 'statuses' => array( 'publish' ), 'products' => array( '200', 'x', '200', '0' ) ) );
check( 'products parsed', $pf['products'], array( 200 ) );

$rows = SWBPE_Query::fetch_rows( array( 101, 203 ), $db );
check( 'fetch_rows prices', array( $rows[101]['regular'], $rows[101]['sale'], $rows[203]['sale'], $rows[203]['parent'] ), array( '12', '9', '14', 200 ) );

// -------------------------------------------------------------- processor.
echo "Apply and undo\n";
$ids    = $q( array( 'cat_tt' => array( 10 ), 'attrs' => array( $color( array( 'negro' ), array( 20 ) ), $talla( array( 'm' ), array( 30 ) ) ) ) );
$rl     = $rule( 'regular', 'inc_pct', '10' );
$run_id = SWBPE_Log::create_run( 'test', $rl, $ids );

// Batch size is 25 by default; with 4 items one request finishes the run.
$st = SWBPE_Processor::run_batch( $run_id );
check( 'run finished', $st['status'], 'done' );
check( 'run counts', array( $st['processed'], $st['updated'], $st['skipped'] ), array( 4, 4, 0 ) );
check( 'simple +10%', meta( 100, '_regular_price' ), '11.00' );
check( 'variation +10%', meta( 201, '_regular_price' ), '16.50' );
check( '_price updated', meta( 201, '_price' ), '16.50' );
check( '"Any color" variation +10%', meta( 204, '_regular_price' ), '18.70' );
check( 'other color untouched', meta( 203, '_regular_price' ), '16' );
check( 'trashed untouched', meta( 205, '_regular_price' ), '15' );
check( 'parent synced once', array_values( array_unique( $GLOBALS['sync'] ) ), array( 'sync:200', 'transients:200' ) );
check( 'queue removed', get_option( 'swbpe_queue_' . $run_id, 'gone' ), 'gone' );
check( 'log items', SWBPE_Log::count_items( $run_id ), 4 );

// Someone edits one variation by hand before undo.
set_meta( 201, '_regular_price', '30' );
$st = SWBPE_Processor::undo_batch( $run_id );
check( 'undo finished', $st['status'], 'undone' );
check( 'undo counts', array( $st['restored'], $st['conflicts'] ), array( 3, 1 ) );
check( 'simple restored', meta( 100, '_regular_price' ), '10' );
check( 'any-color restored', meta( 204, '_regular_price' ), '17' );
check( 'hand-edited kept', meta( 201, '_regular_price' ), '30' );
$st = SWBPE_Processor::undo_batch( $run_id );
check( 'second undo does nothing', $st['restored'], 3 );

// Sale price run with skips.
$ids    = $q( array( 'types' => array( 'variable' ), 'cat_tt' => array( 10 ) ) );
$run_id = SWBPE_Log::create_run( 'sale', $rule( 'sale', 'sale_pct_of_regular', '20', '99' ), $ids );
$st     = SWBPE_Processor::run_batch( $run_id );
check( 'sale run counts', array( $st['updated'], $st['skipped'] ), array( 5, 0 ) );
check( 'sale 20% off 15 → 12.99', meta( 202, '_sale_price' ), '12.99' );
check( 'regular kept', meta( 202, '_regular_price' ), '15' );

// Big queue split in batches.
echo "Batches\n";
for ( $i = 1000; $i < 1060; $i++ ) {
	product( $i, 'simple', 'publish', "Bulk $i", array( 11 ), '5' );
}
$ids    = $q( array( 'types' => array( 'simple' ), 'cat_tt' => array( 11 ) ) );
$run_id = SWBPE_Log::create_run( 'bulk', $rule( 'regular', 'set', '7' ), $ids );
$calls  = 0;
do {
	$st = SWBPE_Processor::run_batch( $run_id );
	++$calls;
} while ( 'running' === $st['status'] && $calls < 10 );
check( '60 items in 3 requests of 25', array( $calls, $st['updated'] ), array( 3, 60 ) );
check( 'last bulk item', meta( 1059, '_regular_price' ), '7.00' );

echo "\n" . ( $fails ? "$fails of $count FAILED" : "All $count tests passed" ) . "\n";
exit( $fails ? 1 : 0 );
