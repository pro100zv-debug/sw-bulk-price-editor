<?php
/**
 * History summaries are shown in the current admin language,
 * whatever language they were saved in.
 *
 * Run: php tests/summary.php
 *
 * @package SW_Bulk_Price_Editor
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'SWBPE_FILE', __FILE__ );

// Fake translation to Spanish, as if the admin language were es_ES.
$GLOBALS['es'] = array(
	'Regular price'             => 'Precio normal',
	'Sale price'                => 'Precio rebajado',
	'Categories'                => 'Categorías',
	'Products'                  => 'Productos',
	'Remove sale price'         => 'Quitar precio rebajado',
	'Ending in .99'             => 'Terminado en ,99',
	'−%s%% from regular price'  => '−%s%% sobre el precio normal',
);
function __( $s ) { return isset( $GLOBALS['es'][ $s ] ) ? $GLOBALS['es'][ $s ] : $s; }
function add_action() {}
function add_filter() {}
function plugin_basename( $f ) { return basename( $f ); }
function wc_format_localized_decimal( $v ) { return str_replace( '.', ',', (string) $v ); }

require dirname( __DIR__ ) . '/includes/class-swbpe-admin.php';

$fails = 0;
function check( $name, $got, $want ) {
	global $fails;
	if ( $got === $want ) {
		echo "  ok   $name\n";
	} else {
		++$fails;
		echo "  FAIL $name\n       got:  $got\n       want: $want\n";
	}
}

$rule = fn( $t, $op, $v, $r = 'none' ) => json_encode( array( 'target' => $t, 'op' => $op, 'value' => $v, 'rounding' => $r, 'decimals' => 2 ) );

check(
	'Russian run shown in Spanish',
	SWBPE_Admin::display_summary( array( 'summary' => 'Обычная цена: = 21 · Категории: Sudaderas mujer · Color: Aguamarina, Manzana', 'rule' => $rule( 'regular', 'set', 21 ) ) ),
	'Precio normal: = 21 · Categorías: Sudaderas mujer · Color: Aguamarina, Manzana'
);
check(
	'English run shown in Spanish, rounding and decimals',
	SWBPE_Admin::display_summary( array( 'summary' => 'Regular price: +10.5%, Ending in .99 · Categories: Polos', 'rule' => $rule( 'regular', 'inc_pct', 10.5, '99' ) ) ),
	'Precio normal: +10,5%, Terminado en ,99 · Categorías: Polos'
);
check(
	'Sale discount, no categories',
	SWBPE_Admin::display_summary( array( 'summary' => 'Цена распродажи: −20% от обычной цены · Talla: M', 'rule' => $rule( 'sale', 'sale_pct_of_regular', 20 ) ) ),
	'Precio rebajado: −20% sobre el precio normal · Talla: M'
);
check(
	'Remove sale price',
	SWBPE_Admin::display_summary( array( 'summary' => 'Sale price: Remove sale price', 'rule' => $rule( 'sale', 'clear_sale', null ) ) ),
	'Precio rebajado: Quitar precio rebajado'
);
check(
	'Russian products label shown in Spanish',
	SWBPE_Admin::display_summary( array( 'summary' => 'Обычная цена: = 21 · Товары: Deep Wheel, Eco Urbano', 'rule' => $rule( 'regular', 'set', 21 ) ) ),
	'Precio normal: = 21 · Productos: Deep Wheel, Eco Urbano'
);
check(
	'Broken rule keeps stored text',
	SWBPE_Admin::display_summary( array( 'summary' => 'Обычная цена: = 5', 'rule' => '' ) ),
	'Обычная цена: = 5'
);

echo "\n" . ( $fails ? "$fails FAILED" : 'All summary tests passed' ) . "\n";
exit( $fails ? 1 : 0 );
