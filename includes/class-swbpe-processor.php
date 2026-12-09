<?php
/**
 * Applies and undoes price changes in small batches through the WooCommerce API,
 * so _price, the lookup table, variable price ranges and caches stay correct.
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Batch processor.
 */
class SWBPE_Processor {

	/**
	 * Items per request.
	 *
	 * @return int
	 */
	public static function batch_size() {
		return max( 1, (int) apply_filters( 'swbpe_batch_size', 25 ) );
	}

	/**
	 * Processes the next batch of a run.
	 *
	 * @param int $run_id Run ID.
	 * @return array State of the run.
	 * @throws Exception When the run does not exist.
	 */
	public static function run_batch( $run_id ) {
		$run = SWBPE_Log::get_run( $run_id );
		if ( ! $run ) {
			throw new Exception( 'run_not_found' );
		}
		if ( 'running' !== $run['status'] ) {
			return self::state( $run );
		}

		$rule    = json_decode( $run['rule'], true );
		$queue   = SWBPE_Log::get_queue( $run_id );
		$offset  = (int) $run['processed'];
		$slice   = array_slice( $queue, $offset, self::batch_size() );
		$updated = 0;
		$skipped = 0;
		$parents = array();

		foreach ( $slice as $id ) {
			try {
				if ( self::apply_one( (int) $id, $rule, $run_id, $parents ) ) {
					++$updated;
				} else {
					++$skipped;
				}
			} catch ( Throwable $e ) {
				++$skipped;
			}
		}
		self::sync_parents( $parents );

		$data = array(
			'processed' => $offset + count( $slice ),
			'updated'   => (int) $run['updated'] + $updated,
			'skipped'   => (int) $run['skipped'] + $skipped,
		);
		if ( $data['processed'] >= count( $queue ) ) {
			$data['status'] = 'done';
			SWBPE_Log::delete_queue( $run_id );
		}
		SWBPE_Log::update_run( $run_id, $data );

		do_action( 'swbpe_batch_processed', $run_id, $slice );

		return self::state( array_merge( $run, $data ) );
	}

	/**
	 * Changes one product or variation.
	 *
	 * @param int   $id      Product ID.
	 * @param array $rule    Rule.
	 * @param int   $run_id  Run ID.
	 * @param array $parents Collected parent IDs (by reference).
	 * @return bool True if changed.
	 */
	private static function apply_one( $id, array $rule, $run_id, array &$parents ) {
		$product = wc_get_product( $id );
		if ( ! $product || ! ( $product->is_type( 'simple' ) || $product->is_type( 'variation' ) ) ) {
			return false;
		}

		$old_regular = (string) $product->get_regular_price( 'edit' );
		$old_sale    = (string) $product->get_sale_price( 'edit' );
		$result      = SWBPE_Calculator::compute( $old_regular, $old_sale, $rule );
		if ( 'ok' !== $result['status'] ) {
			return false;
		}

		$product->set_regular_price( $result['regular'] );
		$product->set_sale_price( $result['sale'] );
		$product->save();

		SWBPE_Log::add_item( $run_id, $id, array( $old_regular, $old_sale ), array( $result['regular'], $result['sale'] ) );

		if ( $product->is_type( 'variation' ) ) {
			$parents[ (int) $product->get_parent_id() ] = true;
		}
		return true;
	}

	/**
	 * Restores the next batch of a run's old prices.
	 *
	 * An item is restored only if its prices are still the ones this run set;
	 * if they were changed again later, it is left alone and counted as a conflict.
	 *
	 * @param int $run_id Run ID.
	 * @return array State of the run.
	 * @throws Exception When the run does not exist or cannot be undone.
	 */
	public static function undo_batch( $run_id ) {
		$run = SWBPE_Log::get_run( $run_id );
		if ( ! $run ) {
			throw new Exception( 'run_not_found' );
		}
		if ( ! in_array( $run['status'], array( 'done', 'stopped', 'undoing' ), true ) ) {
			return self::state( $run );
		}

		$items     = SWBPE_Log::get_items( $run_id, (int) $run['undo_pointer'], self::batch_size() );
		$restored  = 0;
		$conflicts = 0;
		$parents   = array();
		$pointer   = (int) $run['undo_pointer'];

		foreach ( $items as $item ) {
			$pointer = (int) $item['id'];
			try {
				$product = wc_get_product( (int) $item['product_id'] );
				if ( ! $product ) {
					++$conflicts;
					continue;
				}
				$cur_regular = $product->get_regular_price( 'edit' );
				$cur_sale    = $product->get_sale_price( 'edit' );
				if ( ! SWBPE_Calculator::equal_prices( $cur_regular, $item['new_regular'] ) || ! SWBPE_Calculator::equal_prices( $cur_sale, $item['new_sale'] ) ) {
					++$conflicts;
					continue;
				}
				$product->set_regular_price( $item['old_regular'] );
				$product->set_sale_price( $item['old_sale'] );
				$product->save();
				if ( $product->is_type( 'variation' ) ) {
					$parents[ (int) $product->get_parent_id() ] = true;
				}
				++$restored;
			} catch ( Throwable $e ) {
				++$conflicts;
			}
		}
		self::sync_parents( $parents );

		$data = array(
			'status'       => count( $items ) < self::batch_size() ? 'undone' : 'undoing',
			'undo_pointer' => $pointer,
			'restored'     => (int) $run['restored'] + $restored,
			'conflicts'    => (int) $run['conflicts'] + $conflicts,
		);
		SWBPE_Log::update_run( $run_id, $data );

		return self::state( array_merge( $run, $data ) );
	}

	/**
	 * Refreshes price ranges and caches of variable products.
	 *
	 * @param array $parents parent_id => true.
	 */
	private static function sync_parents( array $parents ) {
		foreach ( array_keys( $parents ) as $parent_id ) {
			if ( $parent_id && class_exists( 'WC_Product_Variable' ) ) {
				WC_Product_Variable::sync( $parent_id );
			}
			if ( $parent_id ) {
				wc_delete_product_transients( $parent_id );
			}
		}
	}

	/**
	 * Public state of a run for the browser.
	 *
	 * @param array $run Run row.
	 * @return array
	 */
	public static function state( array $run ) {
		return array(
			'run_id'    => (int) $run['id'],
			'status'    => $run['status'],
			'total'     => (int) $run['total'],
			'processed' => (int) $run['processed'],
			'updated'   => (int) $run['updated'],
			'skipped'   => (int) $run['skipped'],
			'restored'  => (int) $run['restored'],
			'conflicts' => (int) $run['conflicts'],
		);
	}
}
