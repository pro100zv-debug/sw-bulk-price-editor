<?php
/**
 * Price calculation. Pure PHP, no WordPress calls, so it can be tested on its own.
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Computes new regular/sale prices from a rule.
 */
class SWBPE_Calculator {

	const TARGETS   = array( 'regular', 'sale' );
	const OPS       = array( 'set', 'inc_pct', 'dec_pct', 'inc_amt', 'dec_amt', 'sale_pct_of_regular', 'clear_sale' );
	const ROUNDINGS = array( 'none', 'int', '99', '95', '90' );

	/**
	 * Cleans a raw rule (from a form) into a safe structure.
	 *
	 * @param array $raw      Raw rule.
	 * @param int   $decimals Price decimals of the store.
	 * @return array
	 */
	public static function normalize_rule( array $raw, $decimals = 2 ) {
		$target   = isset( $raw['target'] ) && in_array( $raw['target'], self::TARGETS, true ) ? $raw['target'] : 'regular';
		$op       = isset( $raw['op'] ) && in_array( $raw['op'], self::OPS, true ) ? $raw['op'] : 'set';
		$rounding = isset( $raw['rounding'] ) && in_array( (string) $raw['rounding'], self::ROUNDINGS, true ) ? (string) $raw['rounding'] : 'none';
		$value    = isset( $raw['value'] ) ? str_replace( ',', '.', trim( (string) $raw['value'] ) ) : '';
		$value    = is_numeric( $value ) ? (float) $value : null;

		// These two operations only make sense for the sale price.
		if ( 'regular' === $target && in_array( $op, array( 'sale_pct_of_regular', 'clear_sale' ), true ) ) {
			$op = 'set';
		}

		return array(
			'target'   => $target,
			'op'       => $op,
			'value'    => $value,
			'rounding' => $rounding,
			'decimals' => max( 0, min( 4, (int) $decimals ) ),
		);
	}

	/**
	 * Returns an error code if the rule cannot be applied, or '' if it is valid.
	 *
	 * @param array $rule Normalized rule.
	 * @return string
	 */
	public static function validate_rule( array $rule ) {
		if ( 'clear_sale' === $rule['op'] ) {
			return '';
		}
		if ( null === $rule['value'] ) {
			return 'value_required';
		}
		if ( $rule['value'] < 0 ) {
			return 'value_negative';
		}
		if ( in_array( $rule['op'], array( 'dec_pct', 'sale_pct_of_regular' ), true ) && $rule['value'] >= 100 ) {
			return 'pct_too_big';
		}
		return '';
	}

	/**
	 * Rounds a price according to the rounding mode.
	 *
	 * Endings (.99/.95/.90) go to the nearest ending at or above the price:
	 * 10.20 → 10.99, 10.99 → 10.99, 11.00 → 11.99.
	 *
	 * @param float  $v        Price.
	 * @param string $mode     Rounding mode.
	 * @param int    $decimals Decimals.
	 * @return float
	 */
	public static function round_price( $v, $mode, $decimals ) {
		$v = round( (float) $v, 6 );
		switch ( $mode ) {
			case 'int':
				$v = round( $v );
				break;
			case '99':
			case '95':
			case '90':
				$ending  = ( (int) $mode ) / 100;
				$rounded = ceil( $v ) - 1 + $ending;
				if ( $rounded < $v - 1e-9 ) {
					$rounded += 1;
				}
				$v = $rounded;
				break;
		}
		return round( $v, $decimals );
	}

	/**
	 * Applies an arithmetic operation.
	 *
	 * @param float  $base  Current price.
	 * @param string $op    Operation.
	 * @param float  $value Value.
	 * @return float
	 */
	public static function apply_op( $base, $op, $value ) {
		switch ( $op ) {
			case 'inc_pct':
				return $base * ( 1 + $value / 100 );
			case 'dec_pct':
				return $base * ( 1 - $value / 100 );
			case 'inc_amt':
				return $base + $value;
			case 'dec_amt':
				return $base - $value;
			default:
				return $value;
		}
	}

	/**
	 * Computes the new prices of one product or variation.
	 *
	 * @param string|float $regular Current regular price ('' if empty).
	 * @param string|float $sale    Current sale price ('' if empty).
	 * @param array        $rule    Normalized rule.
	 * @return array status (ok|skip), regular, sale (strings, '' = empty), reason.
	 */
	public static function compute( $regular, $sale, array $rule ) {
		$reg      = self::num( $regular );
		$sal      = self::num( $sale );
		$decimals = $rule['decimals'];
		$value    = (float) $rule['value'];
		$new_reg  = $reg;
		$new_sale = $sal;

		if ( 'regular' === $rule['target'] ) {
			if ( 'set' !== $rule['op'] && null === $reg ) {
				return self::skip( $regular, $sale, 'no_regular' );
			}
			$n = self::round_price( self::apply_op( (float) $reg, $rule['op'], $value ), $rule['rounding'], $decimals );
			if ( $n <= 0 ) {
				return self::skip( $regular, $sale, 'not_positive' );
			}
			if ( null !== $sal && $sal >= $n ) {
				return self::skip( $regular, $sale, 'sale_not_lower' );
			}
			$new_reg = $n;
		} else {
			if ( 'clear_sale' === $rule['op'] ) {
				if ( null === $sal ) {
					return self::skip( $regular, $sale, 'no_sale' );
				}
				$new_sale = null;
			} else {
				if ( 'sale_pct_of_regular' === $rule['op'] ) {
					if ( null === $reg ) {
						return self::skip( $regular, $sale, 'no_regular' );
					}
					$n = $reg * ( 1 - $value / 100 );
				} elseif ( 'set' === $rule['op'] ) {
					$n = $value;
				} else {
					if ( null === $sal ) {
						return self::skip( $regular, $sale, 'no_sale' );
					}
					$n = self::apply_op( $sal, $rule['op'], $value );
				}
				$n = self::round_price( $n, $rule['rounding'], $decimals );
				if ( $n <= 0 ) {
					return self::skip( $regular, $sale, 'not_positive' );
				}
				if ( null === $reg ) {
					return self::skip( $regular, $sale, 'no_regular' );
				}
				if ( $n >= $reg ) {
					return self::skip( $regular, $sale, 'sale_not_lower' );
				}
				$new_sale = $n;
			}
		}

		if ( self::same( $reg, $new_reg ) && self::same( $sal, $new_sale ) ) {
			return self::skip( $regular, $sale, 'unchanged' );
		}

		// The price that is not being changed is kept exactly as stored.
		return array(
			'status'  => 'ok',
			'regular' => self::same( $reg, $new_reg ) ? (string) $regular : self::fmt( $new_reg, $decimals ),
			'sale'    => self::same( $sal, $new_sale ) ? (string) $sale : self::fmt( $new_sale, $decimals ),
			'reason'  => '',
		);
	}

	/**
	 * True if two stored prices are equal (numerically).
	 *
	 * @param mixed $a Price.
	 * @param mixed $b Price.
	 * @return bool
	 */
	public static function equal_prices( $a, $b ) {
		return self::same( self::num( $a ), self::num( $b ) );
	}

	/**
	 * Parses a stored price.
	 *
	 * @param mixed $v Value.
	 * @return float|null
	 */
	public static function num( $v ) {
		if ( null === $v ) {
			return null;
		}
		$v = trim( str_replace( ',', '.', (string) $v ) );
		return ( '' === $v || ! is_numeric( $v ) ) ? null : (float) $v;
	}

	/**
	 * Compares two parsed prices.
	 *
	 * @param float|null $a Price.
	 * @param float|null $b Price.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		if ( null === $a || null === $b ) {
			return $a === $b;
		}
		return abs( $a - $b ) < 0.00001;
	}

	/**
	 * Formats a price for storage.
	 *
	 * @param float|null $v        Price.
	 * @param int        $decimals Decimals.
	 * @return string
	 */
	private static function fmt( $v, $decimals ) {
		return null === $v ? '' : number_format( (float) $v, $decimals, '.', '' );
	}

	/**
	 * Skip result.
	 *
	 * @param mixed  $regular Current regular.
	 * @param mixed  $sale    Current sale.
	 * @param string $reason  Reason code.
	 * @return array
	 */
	private static function skip( $regular, $sale, $reason ) {
		return array(
			'status'  => 'skip',
			'regular' => (string) $regular,
			'sale'    => (string) $sale,
			'reason'  => $reason,
		);
	}
}
