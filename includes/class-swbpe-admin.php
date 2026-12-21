<?php
/**
 * Admin page (WooCommerce → SW Bulk Prices) and AJAX endpoints.
 *
 * @package SW_Bulk_Price_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class SWBPE_Admin {

	const SLUG         = 'sw-bulk-price-editor';
	const PREVIEW_ROWS = 200;

	/**
	 * Page hook suffix.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Registers hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 20 );
		add_filter( 'plugin_action_links_' . plugin_basename( SWBPE_FILE ), array( $this, 'action_links' ) );
		foreach ( array( 'preview', 'start', 'batch', 'undo', 'history' ) as $action ) {
			add_action( 'wp_ajax_swbpe_' . $action, array( $this, 'ajax_' . $action ) );
		}
	}

	/**
	 * Menu item under WooCommerce.
	 */
	public function menu() {
		$this->hook = (string) add_submenu_page(
			'woocommerce',
			'SW Bulk Prices',
			'SW Bulk Prices',
			'manage_woocommerce',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Link in the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open', 'sw-bulk-price-editor' ) . '</a>' );
		return $links;
	}

	/**
	 * Scripts and styles, only on this page.
	 *
	 * @param string $hook Current hook.
	 */
	public function assets( $hook ) {
		if ( ! $this->hook || $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'swbpe-admin', SWBPE_URL . 'assets/admin.css', array(), SWBPE_VERSION );
		// If WooCommerce's searchable selects are not available, plain multi-selects still work.
		$deps = wp_script_is( 'wc-enhanced-select', 'registered' ) ? array( 'jquery', 'wc-enhanced-select' ) : array( 'jquery' );
		wp_enqueue_script( 'swbpe-admin', SWBPE_URL . 'assets/admin.js', $deps, SWBPE_VERSION, true );
		wp_localize_script(
			'swbpe-admin',
			'SWBPE',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'swbpe' ),
				'i18n'  => array(
					'searching'     => __( 'Searching…', 'sw-bulk-price-editor' ),
					'confirmApply'  => __( 'Change prices of %d items? You can undo it later in History.', 'sw-bulk-price-editor' ),
					'confirmUndo'   => __( 'Restore the old prices of this change?', 'sw-bulk-price-editor' ),
					'applying'      => __( 'Changing prices: %1$d of %2$d', 'sw-bulk-price-editor' ),
					'undoing'       => __( 'Restoring prices: %1$d of %2$d', 'sw-bulk-price-editor' ),
					'doneApply'     => __( 'Done. Changed: %1$d, skipped: %2$d.', 'sw-bulk-price-editor' ),
					'doneUndo'      => __( 'Done. Restored: %1$d, left as is (changed again later): %2$d.', 'sw-bulk-price-editor' ),
					'error'         => __( 'Error:', 'sw-bulk-price-editor' ),
					'connection'    => __( 'Connection problem. Click Continue in History to resume.', 'sw-bulk-price-editor' ),
					'previewFirst'  => __( 'Filters changed. Click Preview again.', 'sw-bulk-price-editor' ),
					'valueRequired' => __( 'Enter a value.', 'sw-bulk-price-editor' ),
				),
			)
		);
	}

	/**
	 * Reason labels.
	 *
	 * @return array
	 */
	public static function reasons() {
		return array(
			'no_regular'     => __( 'No regular price', 'sw-bulk-price-editor' ),
			'no_sale'        => __( 'No sale price', 'sw-bulk-price-editor' ),
			'not_positive'   => __( 'New price would be zero or less', 'sw-bulk-price-editor' ),
			'sale_not_lower' => __( 'Sale price would not be lower than regular price', 'sw-bulk-price-editor' ),
			'unchanged'      => __( 'Price stays the same', 'sw-bulk-price-editor' ),
		);
	}

	/**
	 * Operation labels.
	 *
	 * @return array
	 */
	public static function ops() {
		return array(
			'set'                 => __( 'Set exact price', 'sw-bulk-price-editor' ),
			'inc_pct'             => __( 'Increase by %', 'sw-bulk-price-editor' ),
			'dec_pct'             => __( 'Decrease by %', 'sw-bulk-price-editor' ),
			'inc_amt'             => __( 'Increase by amount', 'sw-bulk-price-editor' ),
			'dec_amt'             => __( 'Decrease by amount', 'sw-bulk-price-editor' ),
			'sale_pct_of_regular' => __( 'Discount % from regular price', 'sw-bulk-price-editor' ),
			'clear_sale'          => __( 'Remove sale price', 'sw-bulk-price-editor' ),
		);
	}

	/**
	 * Rounding labels.
	 *
	 * @return array
	 */
	public static function roundings() {
		return array(
			'none' => __( 'No rounding', 'sw-bulk-price-editor' ),
			'int'  => __( 'Whole number', 'sw-bulk-price-editor' ),
			'99'   => __( 'Ending in .99', 'sw-bulk-price-editor' ),
			'95'   => __( 'Ending in .95', 'sw-bulk-price-editor' ),
			'90'   => __( 'Ending in .90', 'sw-bulk-price-editor' ),
		);
	}

	/**
	 * Renders the page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$attributes = function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array();
		?>
		<div class="wrap swbpe">
			<h1>SW Bulk Price Editor <span class="swbpe-ver">v<?php echo esc_html( SWBPE_VERSION ); ?></span></h1>

			<form id="swbpe-form" autocomplete="off">
				<div class="swbpe-card">
					<h2><?php esc_html_e( '1. Which products', 'sw-bulk-price-editor' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Product types', 'sw-bulk-price-editor' ); ?></th>
							<td>
								<label><input type="checkbox" name="f[types][]" value="simple" checked> <?php esc_html_e( 'Simple products', 'sw-bulk-price-editor' ); ?></label><br>
								<label><input type="checkbox" name="f[types][]" value="variable" checked> <?php esc_html_e( 'Variations of variable products', 'sw-bulk-price-editor' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="swbpe-cats"><?php esc_html_e( 'Categories', 'sw-bulk-price-editor' ); ?></label></th>
							<td>
								<select id="swbpe-cats" name="f[categories][]" multiple class="wc-enhanced-select swbpe-select" data-placeholder="<?php esc_attr_e( 'All categories', 'sw-bulk-price-editor' ); ?>">
									<?php $this->category_options(); ?>
								</select>
								<p class="description"><?php esc_html_e( 'Subcategories are included.', 'sw-bulk-price-editor' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="swbpe-products"><?php esc_html_e( 'Products', 'sw-bulk-price-editor' ); ?></label></th>
							<td>
								<select id="swbpe-products" name="f[products][]" multiple class="wc-product-search swbpe-select" data-action="woocommerce_json_search_products" data-placeholder="<?php esc_attr_e( 'All products', 'sw-bulk-price-editor' ); ?>"></select>
								<p class="description"><?php esc_html_e( 'Search by name or SKU. A variable product includes all its variations.', 'sw-bulk-price-editor' ); ?></p>
							</td>
						</tr>
						<?php foreach ( $attributes as $attr ) : ?>
							<?php
							$tax   = wc_attribute_taxonomy_name( $attr->attribute_name );
							$terms = get_terms(
								array(
									'taxonomy'   => $tax,
									'hide_empty' => false,
								)
							);
							if ( is_wp_error( $terms ) || ! $terms ) {
								continue;
							}
							?>
							<tr>
								<th scope="row"><label for="swbpe-<?php echo esc_attr( $tax ); ?>"><?php echo esc_html( $attr->attribute_label ); ?></label></th>
								<td>
									<select id="swbpe-<?php echo esc_attr( $tax ); ?>" name="f[attr][<?php echo esc_attr( $tax ); ?>][]" multiple class="wc-enhanced-select swbpe-select" data-placeholder="<?php esc_attr_e( 'Any value', 'sw-bulk-price-editor' ); ?>">
										<?php foreach ( $terms as $term ) : ?>
											<option value="<?php echo esc_attr( $term->slug ); ?>"><?php echo esc_html( $term->name ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Options', 'sw-bulk-price-editor' ); ?></th>
							<td>
								<label><input type="checkbox" name="f[include_any]" value="1" checked> <?php esc_html_e( 'Include variations set to "Any" value of a selected attribute', 'sw-bulk-price-editor' ); ?></label>
								<p class="description"><?php esc_html_e( 'Within one attribute any selected value matches; between attributes all must match.', 'sw-bulk-price-editor' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Product status', 'sw-bulk-price-editor' ); ?></th>
							<td>
								<label><input type="checkbox" name="f[statuses][]" value="publish" checked> <?php esc_html_e( 'Published', 'sw-bulk-price-editor' ); ?></label>&nbsp;&nbsp;
								<label><input type="checkbox" name="f[statuses][]" value="private" checked> <?php esc_html_e( 'Private', 'sw-bulk-price-editor' ); ?></label>&nbsp;&nbsp;
								<label><input type="checkbox" name="f[statuses][]" value="draft" checked> <?php esc_html_e( 'Draft', 'sw-bulk-price-editor' ); ?></label>&nbsp;&nbsp;
								<label><input type="checkbox" name="f[statuses][]" value="pending"> <?php esc_html_e( 'Pending review', 'sw-bulk-price-editor' ); ?></label>
							</td>
						</tr>
					</table>
				</div>

				<div class="swbpe-card">
					<h2><?php esc_html_e( '2. What to change', 'sw-bulk-price-editor' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="swbpe-target"><?php esc_html_e( 'Price', 'sw-bulk-price-editor' ); ?></label></th>
							<td>
								<select id="swbpe-target" name="r[target]">
									<option value="regular"><?php esc_html_e( 'Regular price', 'sw-bulk-price-editor' ); ?></option>
									<option value="sale"><?php esc_html_e( 'Sale price', 'sw-bulk-price-editor' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="swbpe-op"><?php esc_html_e( 'Action', 'sw-bulk-price-editor' ); ?></label></th>
							<td>
								<select id="swbpe-op" name="r[op]">
									<?php foreach ( self::ops() as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>"<?php echo in_array( $key, array( 'sale_pct_of_regular', 'clear_sale' ), true ) ? ' data-sale-only="1"' : ''; ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr class="swbpe-value-row">
							<th scope="row"><label for="swbpe-value"><?php esc_html_e( 'Value', 'sw-bulk-price-editor' ); ?></label></th>
							<td><input id="swbpe-value" name="r[value]" type="text" inputmode="decimal" class="small-text" placeholder="10"> <span id="swbpe-unit"></span></td>
						</tr>
						<tr class="swbpe-value-row">
							<th scope="row"><label for="swbpe-rounding"><?php esc_html_e( 'Rounding', 'sw-bulk-price-editor' ); ?></label></th>
							<td>
								<select id="swbpe-rounding" name="r[rounding]">
									<?php foreach ( self::roundings() as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					</table>
				</div>

				<p class="swbpe-actions">
					<button type="button" class="button button-secondary" id="swbpe-preview"><?php esc_html_e( 'Preview', 'sw-bulk-price-editor' ); ?></button>
					<button type="button" class="button button-primary" id="swbpe-apply" disabled><?php esc_html_e( 'Apply', 'sw-bulk-price-editor' ); ?></button>
					<span id="swbpe-msg" class="swbpe-msg" aria-live="polite"></span>
				</p>
			</form>

			<div id="swbpe-progress" class="swbpe-progress" hidden><div class="swbpe-bar"><span></span></div><p></p></div>
			<div id="swbpe-result"></div>

			<div class="swbpe-card">
				<h2><?php esc_html_e( 'History', 'sw-bulk-price-editor' ); ?></h2>
				<div id="swbpe-history"><?php echo $this->history_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Category options with hierarchy.
	 *
	 * @param int $parent Parent term ID.
	 * @param int $depth  Depth.
	 */
	private function category_options( $parent = 0, $depth = 0 ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'parent'     => $parent,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) ) {
			return;
		}
		foreach ( $terms as $term ) {
			echo '<option value="' . esc_attr( $term->term_id ) . '">' . esc_html( str_repeat( '— ', $depth ) . $term->name ) . '</option>';
			$this->category_options( $term->term_id, $depth + 1 );
		}
	}

	/**
	 * History table.
	 *
	 * @return string
	 */
	private function history_html() {
		$runs = SWBPE_Log::latest_runs( 20 );
		if ( ! $runs ) {
			return '<p class="description">' . esc_html__( 'No changes yet.', 'sw-bulk-price-editor' ) . '</p>';
		}
		$statuses = array(
			'running' => __( 'Interrupted', 'sw-bulk-price-editor' ),
			'done'    => __( 'Done', 'sw-bulk-price-editor' ),
			'undoing' => __( 'Undo interrupted', 'sw-bulk-price-editor' ),
			'undone'  => __( 'Undone', 'sw-bulk-price-editor' ),
		);
		$html  = '<table class="widefat striped swbpe-table"><thead><tr>';
		$html .= '<th>' . esc_html__( 'Date', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Change', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Changed', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Status', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th></th></tr></thead><tbody>';
		foreach ( $runs as $run ) {
			$status = isset( $statuses[ $run['status'] ] ) ? $statuses[ $run['status'] ] : $run['status'];
			if ( 'undone' === $run['status'] && (int) $run['conflicts'] > 0 ) {
				/* translators: %d: number of items not restored. */
				$status .= ' · ' . sprintf( __( '%d left as is', 'sw-bulk-price-editor' ), (int) $run['conflicts'] );
			}
			$button = '';
			if ( 'running' === $run['status'] ) {
				$button = '<button type="button" class="button swbpe-continue" data-run="' . esc_attr( $run['id'] ) . '">' . esc_html__( 'Continue', 'sw-bulk-price-editor' ) . '</button>';
			} elseif ( in_array( $run['status'], array( 'done', 'undoing' ), true ) && (int) $run['updated'] > 0 ) {
				$button = '<button type="button" class="button swbpe-undo" data-run="' . esc_attr( $run['id'] ) . '">' . esc_html__( 'Undo', 'sw-bulk-price-editor' ) . '</button>';
			}
			$html .= '<tr>';
			$html .= '<td>' . esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', $run['created_at'] ) ) . '</td>';
			$html .= '<td>' . esc_html( self::display_summary( $run ) ) . '</td>';
			$html .= '<td>' . esc_html( (int) $run['updated'] . ' / ' . (int) $run['total'] ) . '</td>';
			$html .= '<td>' . esc_html( $status ) . '</td>';
			$html .= '<td>' . $button . '</td>';
			$html .= '</tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Price part of a summary, in the current admin language.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	public static function price_summary( array $rule ) {
		$ops    = self::ops();
		$rounds = self::roundings();
		$op     = isset( $rule['op'], $ops[ $rule['op'] ] ) ? $rule['op'] : 'set';
		$price  = ( isset( $rule['target'] ) && 'sale' === $rule['target'] ) ? __( 'Sale price', 'sw-bulk-price-editor' ) : __( 'Regular price', 'sw-bulk-price-editor' );
		$v      = wc_format_localized_decimal( isset( $rule['value'] ) ? (string) $rule['value'] : '' );
		$forms  = array(
			'set'                 => '= ' . $v,
			'inc_pct'             => '+' . $v . '%',
			'dec_pct'             => '−' . $v . '%',
			'inc_amt'             => '+' . $v,
			'dec_amt'             => '−' . $v,
			/* translators: %s: percentage. */
			'sale_pct_of_regular' => sprintf( __( '−%s%% from regular price', 'sw-bulk-price-editor' ), $v ),
			'clear_sale'          => $ops['clear_sale'],
		);
		$what   = $price . ': ' . $forms[ $op ];
		if ( 'clear_sale' !== $op && isset( $rule['rounding'], $rounds[ $rule['rounding'] ] ) && 'none' !== $rule['rounding'] ) {
			$what .= ', ' . $rounds[ $rule['rounding'] ];
		}
		return $what;
	}

	/**
	 * Summary of a stored run in the current admin language.
	 *
	 * The price part is rebuilt from the stored rule; the "Categories" label is
	 * translated; category and attribute names stay as they are in the store.
	 * Works for runs saved in any language (English, Spanish, Russian).
	 *
	 * @param array $run Run row.
	 * @return string
	 */
	public static function display_summary( array $run ) {
		$parts = explode( ' · ', (string) $run['summary'] );
		$rule  = json_decode( (string) $run['rule'], true );
		if ( is_array( $rule ) ) {
			$parts[0] = self::price_summary( $rule );
		}
		$labels = array(
			'Categories' => array( 'Categories', 'Categorías', 'Категории' ),
			'Products'   => array( 'Products', 'Productos', 'Товары' ),
		);
		foreach ( $parts as $i => $part ) {
			foreach ( $labels as $key => $variants ) {
				foreach ( $variants as $label ) {
					if ( 0 === strpos( $part, $label . ': ' ) ) {
						$parts[ $i ] = ( 'Products' === $key ? __( 'Products', 'sw-bulk-price-editor' ) : __( 'Categories', 'sw-bulk-price-editor' ) ) . substr( $part, strlen( $label ) );
						break 2;
					}
				}
			}
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Human readable summary of filters and rule.
	 *
	 * @param array $f    Parsed filters.
	 * @param array $rule Rule.
	 * @return string
	 */
	private function summary( array $f, array $rule ) {
		$parts   = array();
		$parts[] = self::price_summary( $rule );

		if ( $f['categories'] ) {
			$names = array();
			foreach ( $f['categories'] as $id ) {
				$term = get_term( $id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			$parts[] = __( 'Categories', 'sw-bulk-price-editor' ) . ': ' . implode( ', ', $names );
		}
		if ( ! empty( $f['products'] ) ) {
			$names = array();
			foreach ( $f['products'] as $id ) {
				$title = get_the_title( $id );
				$names[] = '' !== $title ? $title : '#' . $id;
			}
			$parts[] = __( 'Products', 'sw-bulk-price-editor' ) . ': ' . implode( ', ', $names );
		}
		foreach ( $f['attrs'] as $tax => $slugs ) {
			$names = array();
			foreach ( $slugs as $slug ) {
				$term    = get_term_by( 'slug', $slug, $tax );
				$names[] = $term ? $term->name : $slug;
			}
			$parts[] = wc_attribute_label( $tax ) . ': ' . implode( ', ', $names );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Common AJAX checks and input.
	 *
	 * @return array [filters, rule]
	 */
	private function input() {
		check_ajax_referer( 'swbpe', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'sw-bulk-price-editor' ) ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
		$f = isset( $_POST['f'] ) && is_array( $_POST['f'] ) ? wp_unslash( $_POST['f'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$r = isset( $_POST['r'] ) && is_array( $_POST['r'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['r'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:enable

		$filters = SWBPE_Query::parse_filters( $f );
		$rule    = SWBPE_Calculator::normalize_rule( $r, wc_get_price_decimals() );
		$error   = SWBPE_Calculator::validate_rule( $rule );
		if ( $error ) {
			$messages = array(
				'value_required' => __( 'Enter a value.', 'sw-bulk-price-editor' ),
				'value_negative' => __( 'The value cannot be negative.', 'sw-bulk-price-editor' ),
				'pct_too_big'    => __( 'The percentage must be less than 100.', 'sw-bulk-price-editor' ),
			);
			wp_send_json_error( array( 'message' => $messages[ $error ] ) );
		}
		if ( ! $filters['types'] ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one product type.', 'sw-bulk-price-editor' ) ) );
		}
		if ( ! $filters['statuses'] ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one product status.', 'sw-bulk-price-editor' ) ) );
		}
		return array( $filters, $rule );
	}

	/**
	 * IDs for filters.
	 *
	 * @param array $filters Parsed filters.
	 * @return int[]
	 */
	private function find( array $filters ) {
		global $wpdb;
		return SWBPE_Query::find_ids( SWBPE_Query::resolve( $filters ), $wpdb );
	}

	/**
	 * AJAX: preview.
	 */
	public function ajax_preview() {
		list( $filters, $rule ) = $this->input();
		try {
			global $wpdb;
			$ids     = $this->find( $filters );
			$reasons = self::reasons();
			$counts  = array();
			$changed = array();
			$skipped = array();
			$n_ok    = 0;

			foreach ( array_chunk( $ids, 2000 ) as $chunk ) {
				foreach ( SWBPE_Query::fetch_rows( $chunk, $wpdb ) as $row ) {
					$res = SWBPE_Calculator::compute( $row['regular'], $row['sale'], $rule );
					if ( 'ok' === $res['status'] ) {
						++$n_ok;
						if ( count( $changed ) < self::PREVIEW_ROWS ) {
							$changed[] = $this->preview_row( $row, $res, '' );
						}
					} else {
						$counts[ $res['reason'] ] = isset( $counts[ $res['reason'] ] ) ? $counts[ $res['reason'] ] + 1 : 1;
						if ( count( $skipped ) < self::PREVIEW_ROWS ) {
							$skipped[] = $this->preview_row( $row, $res, $reasons[ $res['reason'] ] );
						}
					}
				}
			}

			$reason_list = array();
			foreach ( $counts as $code => $count ) {
				$reason_list[] = array(
					'label' => $reasons[ $code ],
					'count' => $count,
				);
			}
			$rows = array_slice( array_merge( $changed, $skipped ), 0, self::PREVIEW_ROWS );

			wp_send_json_success(
				array(
					'html'  => $this->preview_html( count( $ids ), $n_ok, $reason_list, $rows ),
					'count' => $n_ok,
				)
			);
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * One preview row.
	 *
	 * @param array  $row    Row from fetch_rows().
	 * @param array  $res    Calculator result.
	 * @param string $reason Skip reason label.
	 * @return array
	 */
	private function preview_row( array $row, array $res, $reason ) {
		return array(
			'id'          => $row['id'],
			'edit'        => $row['parent'] ? $row['parent'] : $row['id'],
			'title'       => $row['title'],
			'old_regular' => $row['regular'],
			'new_regular' => $res['regular'],
			'old_sale'    => $row['sale'],
			'new_sale'    => $res['sale'],
			'reason'      => $reason,
		);
	}

	/**
	 * Preview HTML.
	 *
	 * @param int   $found   Found items.
	 * @param int   $ok      Items that will change.
	 * @param array $reasons Skip reasons with counts.
	 * @param array $rows    Rows.
	 * @return string
	 */
	private function preview_html( $found, $ok, array $reasons, array $rows ) {
		/* translators: 1: found items, 2: items that will change. */
		$html = '<div class="swbpe-card"><h2>' . esc_html( sprintf( __( 'Found: %1$d · Will change: %2$d', 'sw-bulk-price-editor' ), $found, $ok ) ) . '</h2>';
		if ( $reasons ) {
			$html .= '<ul class="swbpe-reasons">';
			foreach ( $reasons as $r ) {
				/* translators: 1: reason, 2: count. */
				$html .= '<li>' . esc_html( sprintf( __( 'Skipped — %1$s: %2$d', 'sw-bulk-price-editor' ), $r['label'], $r['count'] ) ) . '</li>';
			}
			$html .= '</ul>';
		}
		if ( ! $rows ) {
			return $html . '<p>' . esc_html__( 'Nothing matches these filters.', 'sw-bulk-price-editor' ) . '</p></div>';
		}
		if ( $found > count( $rows ) ) {
			/* translators: %d: number of rows shown. */
			$html .= '<p class="description">' . esc_html( sprintf( __( 'Showing the first %d rows.', 'sw-bulk-price-editor' ), count( $rows ) ) ) . '</p>';
		}
		$html .= '<table class="widefat striped swbpe-table"><thead><tr>';
		$html .= '<th>' . esc_html__( 'Product', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Regular price', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Sale price', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Status', 'sw-bulk-price-editor' ) . '</th>';
		$html .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$skip  = '' !== $row['reason'];
			$html .= '<tr class="' . ( $skip ? 'swbpe-skip' : '' ) . '">';
			$html .= '<td><a href="' . esc_url( admin_url( 'post.php?post=' . (int) $row['edit'] . '&action=edit' ) ) . '" target="_blank">' . esc_html( $row['title'] ) . '</a> <span class="swbpe-id">#' . (int) $row['id'] . '</span></td>';
			$html .= '<td>' . $this->diff( $row['old_regular'], $row['new_regular'] ) . '</td>';
			$html .= '<td>' . $this->diff( $row['old_sale'], $row['new_sale'] ) . '</td>';
			$html .= '<td>' . ( $skip ? esc_html( $row['reason'] ) : esc_html__( 'Will change', 'sw-bulk-price-editor' ) ) . '</td>';
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * Old → new cell.
	 *
	 * @param string $old Old.
	 * @param string $new New.
	 * @return string
	 */
	private function diff( $old, $new ) {
		$o = '' === $old ? '—' : wc_format_localized_price( $old );
		if ( SWBPE_Calculator::equal_prices( $old, $new ) ) {
			return esc_html( $o );
		}
		$n = '' === $new ? '—' : wc_format_localized_price( $new );
		return '<span class="swbpe-old">' . esc_html( $o ) . '</span> → <strong>' . esc_html( $n ) . '</strong>';
	}

	/**
	 * AJAX: start a run.
	 */
	public function ajax_start() {
		list( $filters, $rule ) = $this->input();
		try {
			$ids = $this->find( $filters );
			if ( ! $ids ) {
				wp_send_json_error( array( 'message' => __( 'Nothing matches these filters.', 'sw-bulk-price-editor' ) ) );
			}
			$run_id = SWBPE_Log::create_run( $this->summary( $filters, $rule ), $rule, $ids );
			wp_send_json_success( SWBPE_Processor::state( SWBPE_Log::get_run( $run_id ) ) );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Checks for run endpoints.
	 *
	 * @return int Run ID.
	 */
	private function run_input() {
		check_ajax_referer( 'swbpe', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'sw-bulk-price-editor' ) ), 403 );
		}
		return isset( $_POST['run'] ) ? absint( $_POST['run'] ) : 0;
	}

	/**
	 * AJAX: next batch.
	 */
	public function ajax_batch() {
		$run_id = $this->run_input();
		try {
			wp_send_json_success( SWBPE_Processor::run_batch( $run_id ) );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: next undo batch.
	 */
	public function ajax_undo() {
		$run_id = $this->run_input();
		try {
			wp_send_json_success( SWBPE_Processor::undo_batch( $run_id ) );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: history HTML.
	 */
	public function ajax_history() {
		$this->run_input();
		wp_send_json_success( array( 'html' => $this->history_html() ) );
	}
}
