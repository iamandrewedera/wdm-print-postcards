<?php
/**
 * WDM Print Postcards - Admin class
 *
 * Handles the Print Cards tab on the Postcards admin page.
 * Queries WooCommerce orders for postcard items, renders a print-ready layout,
 * and provides AJAX for marking cards as printed.
 *
 * @package WDM_Print_Postcards
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
class WDM_Print_Postcards {

	/**
	 * Register all hooks.
	 */
	public static function init() {
		// Integrate into the existing wdm-postcards admin page tab system.
		add_filter( 'wdm_postcards_admin_tabs', array( __CLASS__, 'register_tab' ) );
		add_action( 'wdm_postcards_admin_tab_content', array( __CLASS__, 'render_tab_content' ) );
		add_action( 'wdm_postcards_admin_enqueue_assets', array( __CLASS__, 'enqueue_assets' ) );

		// Fallback standalone page when wdm-postcards plugin is not active.
		add_action( 'admin_menu', array( __CLASS__, 'maybe_register_standalone_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_standalone_assets' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_wdm_mark_postcards_printed', array( __CLASS__, 'ajax_mark_as_printed' ) );
	}

	// -------------------------------------------------------------------------
	// Tab integration with wdm-postcards
	// -------------------------------------------------------------------------

	/**
	 * Add "Print Cards" tab to the postcards admin page.
	 *
	 * @param array $tabs Existing tabs.
	 * @return array
	 */
	public static function register_tab( $tabs ) {
		$tabs['print'] = __( 'Print Cards', 'wdm-print-postcards' );
		return $tabs;
	}

	/**
	 * Dispatch tab content rendering.
	 *
	 * @param string $tab Active tab key.
	 */
	public static function render_tab_content( $tab ) {
		if ( 'print' !== $tab ) {
			return;
		}
		self::render_print_page();
	}

	/**
	 * Enqueue assets for the print tab.
	 *
	 * @param string $tab Active tab key.
	 */
	public static function enqueue_assets( $tab ) {
		if ( 'print' !== $tab ) {
			return;
		}
		self::do_enqueue_assets();
	}

	// -------------------------------------------------------------------------
	// Standalone fallback (when wdm-postcards is not present)
	// -------------------------------------------------------------------------

	/**
	 * Register a standalone admin page if the postcards plugin is not active.
	 */
	public static function maybe_register_standalone_menu() {
		if ( class_exists( 'WDM_Product_Type_Postcard' ) ) {
			return; // Integrated via the main plugin's tab system.
		}

		add_submenu_page(
			'edit.php?post_type=product',
			__( 'Print Postcards', 'wdm-print-postcards' ),
			__( 'Print Postcards', 'wdm-print-postcards' ),
			'manage_woocommerce',
			'wdm-print-postcards',
			array( __CLASS__, 'render_standalone_page' )
		);
	}

	/**
	 * Render standalone page (wraps the print page in a WP admin frame).
	 */
	public static function render_standalone_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Print Postcards', 'wdm-print-postcards' ) . '</h1>';
		self::render_print_page();
		echo '</div>';
	}

	/**
	 * Enqueue assets for the standalone page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_standalone_assets( $hook ) {
		if ( class_exists( 'WDM_Product_Type_Postcard' ) ) {
			return;
		}
		if ( empty( $_GET['page'] ) || 'wdm-print-postcards' !== $_GET['page'] ) {
			return;
		}
		self::do_enqueue_assets();
	}

	/**
	 * Actually enqueue scripts and styles.
	 */
	private static function do_enqueue_assets() {
		wp_enqueue_style(
			'wdm-print-postcards',
			WDM_PRINT_POSTCARDS_PLUGIN_URL . 'assets/css/print-postcards.css',
			array(),
			WDM_PRINT_POSTCARDS_VERSION
		);

		wp_enqueue_script(
			'wdm-print-postcards',
			WDM_PRINT_POSTCARDS_PLUGIN_URL . 'assets/js/print-postcards.js',
			array( 'jquery' ),
			WDM_PRINT_POSTCARDS_VERSION,
			true
		);

		wp_localize_script(
			'wdm-print-postcards',
			'wdmPrintPostcards',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'wdm_print_postcards' ),
				'confirmMark' => __( 'Mark all visible cards as printed? They will be hidden from the "Not yet printed" filter.', 'wdm-print-postcards' ),
				'markedMsg'   => __( 'Cards marked as printed.', 'wdm-print-postcards' ),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Data retrieval
	// -------------------------------------------------------------------------

	/**
	 * Query WooCommerce orders and collect printable postcard data.
	 *
	 * @param string $mode        'all' or 'notprinted'.
	 * @param string $date_filter Delivery date string to filter by (empty = no filter).
	 * @return array Array of card data arrays.
	 */
	private static function get_cards( $mode, $date_filter ) {
		$orders = wc_get_orders(
			array(
				'status'  => array( 'wc-processing', 'wc-on-hold', 'wc-pending' ),
				'limit'   => -1,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$cards            = array();
		$product_cache    = array();

		foreach ( $orders as $order ) {
            $delivery_date = get_post_meta($order->get_id(), '_delivery_date', true);

			// Apply date filter.
			if ( $date_filter ) {
				// Normalise both sides to avoid whitespace/format issues.
				if ( trim( $delivery_date ) !== trim( $date_filter ) ) {
					continue;
				}
			}

			foreach ( $order->get_items() as $item_id => $item ) {
				$postcard_type = $item->get_meta( 'Postcard type' );
				if ( 'art' !== $postcard_type ) {
					continue;
				}

				$printed_at = wc_get_order_item_meta( $item_id, '_wdm_postcard_printed', true );

				// Apply printed filter.
				if ( 'notprinted' === $mode && $printed_at ) {
					continue;
				}

				$product_id = $item->get_product_id();

				if ( ! isset( $product_cache[ $product_id ] ) ) {
					$product_cache[ $product_id ] = wc_get_product( $product_id );
				}
				$product = $product_cache[ $product_id ];

				$width_mm  = $product ? (int) $product->get_meta( '_postcard_width_mm', true )  : 100;
				$height_mm = $product ? (int) $product->get_meta( '_postcard_height_mm', true ) : 150;
				$label     = $product ? trim( (string) $product->get_meta( '_postcard_label', true ) ) : '';
				$name      = $product ? $product->get_name() : '#' . $product_id;

				// Fall back sensibly if dimensions are not set.
				if ( $width_mm  <= 0 ) { $width_mm  = 100; }
				if ( $height_mm <= 0 ) { $height_mm = 150; }

				$cards[] = array(
					'item_id'       => $item_id,
					'order_id'      => $order->get_id(),
					'delivery_date' => $delivery_date,
					'message'       => $item->get_meta( 'Postcard message' ),
					'printed_at'    => $printed_at,
					'product_id'    => $product_id,
					'product_name'  => $postcard_type,
					'width_mm'      => $width_mm,
					'height_mm'     => $height_mm,
				);
			}
		}

		// Sort: group by product (type), then by order ID ascending.
		usort(
			$cards,
			function ( $a, $b ) {
				if ( $a['product_id'] !== $b['product_id'] ) {
					return $a['product_id'] - $b['product_id'];
				}
				return $a['order_id'] - $b['order_id'];
			}
		);

		return $cards;
	}

	// -------------------------------------------------------------------------
	// Rendering
	// -------------------------------------------------------------------------

	/**
	 * Render the full print page (filters + card layout).
	 */
	public static function render_print_page() {
		$mode        = isset( $_GET['print_mode'] ) ? sanitize_key( $_GET['print_mode'] ) : 'notprinted';
		$date_filter = isset( $_GET['print_date'] ) ? sanitize_text_field( wp_unslash( $_GET['print_date'] ) ) : '';

		$cards = self::get_cards( $mode, $date_filter );

		// Collect unique product dimensions for inline CSS.
		$product_dims = array();
		foreach ( $cards as $card ) {
			$pid = $card['product_id'];
			if ( ! isset( $product_dims[ $pid ] ) ) {
				$product_dims[ $pid ] = array(
					'width_mm'  => $card['width_mm'],
					'height_mm' => $card['height_mm'],
				);
			}
		}

		// Collect all item IDs on this page for "mark as printed".
		$item_ids = array_column( $cards, 'item_id' );

		// Build the current page URL for the filter form action.
		// Works whether rendered as an integrated tab or standalone page.
		$page_slug   = class_exists( 'WDM_Product_Type_Postcard' ) ? 'wdm-postcards' : 'wdm-print-postcards';
		$form_args   = array(
			'post_type' => 'product',
			'page'      => $page_slug,
		);
		if ( class_exists( 'WDM_Product_Type_Postcard' ) ) {
			$form_args['tab'] = 'print';
		}
		$form_action = add_query_arg( $form_args, admin_url( 'edit.php' ) );

		// Inline per-product-size CSS.
		echo '<style>';
		foreach ( $product_dims as $pid => $dims ) {
			$w = $dims['width_mm'];
			$h = $dims['height_mm'];
			printf(
				'.wdm-pcard.product-%1$d { width: %2$dmm; height: %3$dmm; } ' .
				'.wdm-pcard.product-%1$d .wdm-pcard__corn-rt { left: %2$dmm; } ' .
				'.wdm-pcard.product-%1$d .wdm-pcard__corn-rb { top: %3$dmm; left: %2$dmm; } ' .
				'.wdm-pcard.product-%1$d .wdm-pcard__corn-lb { top: %3$dmm; } ' .
				'.wdm-pcard.product-%1$d .wdm-pcard__body { width: calc(%2$dmm - 6mm); height: calc(%3$dmm - 8mm); }',
				absint( $pid ),
				absint( $w ),
				absint( $h )
			);
		}
		echo '</style>';

		?>
		<div class="wdm-print-controls" id="wdm-print-controls">

			<form method="get" action="<?php echo esc_url( $form_action ); ?>" class="wdm-print-controls__filters">
				<input type="hidden" name="post_type" value="product" />
				<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>" />
				<?php if ( class_exists( 'WDM_Product_Type_Postcard' ) ) : ?>
				<input type="hidden" name="tab" value="print" />
				<?php endif; ?>

				<label for="wdm-print-date"><?php esc_html_e( 'Delivery date:', 'wdm-print-postcards' ); ?></label>
				<input
					type="text"
					id="wdm-print-date"
					name="print_date"
					value="<?php echo esc_attr( $date_filter ); ?>"
					placeholder="<?php esc_attr_e( 'e.g. 15.03.2026', 'wdm-print-postcards' ); ?>"
					class="wdm-print-controls__date-input"
				/>

				<label for="wdm-print-mode"><?php esc_html_e( 'Show:', 'wdm-print-postcards' ); ?></label>
				<select id="wdm-print-mode" name="print_mode">
					<option value="all" <?php selected( $mode, 'all' ); ?>><?php esc_html_e( 'All active orders', 'wdm-print-postcards' ); ?></option>
					<option value="notprinted" <?php selected( $mode, 'notprinted' ); ?>><?php esc_html_e( 'Not yet printed', 'wdm-print-postcards' ); ?></option>
				</select>

				<label for="wdm-print-scale"><?php esc_html_e( 'Card scale:', 'wdm-print-postcards' ); ?></label>
				<input
					type="number"
					id="wdm-print-scale"
					min="50"
					max="200"
					value="100"
					step="5"
					class="wdm-print-controls__scale-input"
				/>%

				<button type="submit" class="button"><?php esc_html_e( 'Apply', 'wdm-print-postcards' ); ?></button>
			</form>

			<div class="wdm-print-controls__actions">
				<button type="button" class="button button-primary" id="wdm-btn-print">
					<?php esc_html_e( 'Send to printer', 'wdm-print-postcards' ); ?>
				</button>
				<?php if ( ! empty( $cards ) ) : ?>
				<button type="button" class="button" id="wdm-btn-mark-printed">
					<?php esc_html_e( 'Mark all on this page as printed', 'wdm-print-postcards' ); ?>
				</button>
				<?php endif; ?>
			</div>

		</div><!-- /.wdm-print-controls -->

		<?php if ( empty( $cards ) ) : ?>
			<p class="wdm-print-empty">
				<?php esc_html_e( 'No postcard orders found for the selected filters.', 'wdm-print-postcards' ); ?>
			</p>
		<?php else : ?>

		<div class="wdm-print-wrap" id="wdm-print-wrap">
			<?php
			$prev_product_id = null;
			$page_open       = false;

			foreach ( $cards as $index => $card ) :
				$pid = $card['product_id'];

				// Open a new print page group when product type changes or on first card.
				if ( $pid !== $prev_product_id ) {
					if ( $page_open ) {
						echo '</div><!-- /.wdm-print-page -->';
					}
					echo '<div class="wdm-print-page' . ( $page_open ? ' wdm-page-break' : '' ) . '">';
					$page_open = true;
				}
				$prev_product_id = $pid;

				// Shorten delivery date — strip year if format is DD.MM.YYYY.
				$date_short = preg_replace( '/\.\d{4}$/', '', (string) $card['delivery_date'] );
				// Also handle YYYY-MM-DD format.
				$date_short = preg_replace( '/^\d{4}-\d{2}-/', '', $date_short );
				?>
				<div
					class="wdm-pcard product-<?php echo esc_attr( $pid ); ?>"
					data-item-id="<?php echo esc_attr( $card['item_id'] ); ?>"
					data-font-size="14"
					<?php if ( $card['printed_at'] ) : ?>data-printed="1"<?php endif; ?>
				>
					<div class="wdm-pcard__header">
						<b><?php echo esc_html( $card['product_name'] ); ?></b>
						&#x2B07; <?php echo esc_html( $card['order_id'] ); ?>
						&#x2B07; <?php echo esc_html( $date_short ); ?>
					</div>
					<div class="wdm-pcard__font-plus" title="+">+</div>
					<div class="wdm-pcard__font-minus" title="&minus;">&minus;</div>
					<div class="wdm-pcard__corn wdm-pcard__corn-lt"></div>
					<div class="wdm-pcard__corn wdm-pcard__corn-rt"></div>
					<div class="wdm-pcard__body">
						<div
							class="wdm-pcard__text"
							contenteditable="true"
							spellcheck="true"
						><?php echo esc_html( $card['message'] ); ?></div>
					</div>
					<div class="wdm-pcard__corn wdm-pcard__corn-lb"></div>
					<div class="wdm-pcard__corn wdm-pcard__corn-rb"></div>
				</div>
			<?php endforeach; ?>

			<?php if ( $page_open ) : ?>
			</div><!-- /.wdm-print-page -->
			<?php endif; ?>
		</div><!-- /.wdm-print-wrap -->

		<?php endif; ?>

		<script>
		var wdmPrintItemIds = <?php echo wp_json_encode( array_map( 'intval', $item_ids ) ); ?>;
		</script>
		<?php
	}

	// -------------------------------------------------------------------------
	// AJAX: mark as printed
	// -------------------------------------------------------------------------

	/**
	 * AJAX handler — mark a set of order item IDs as printed.
	 */
	public static function ajax_mark_as_printed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'wdm-print-postcards' ) ), 403 );
		}

		check_ajax_referer( 'wdm_print_postcards', 'nonce' );

		$raw_ids  = isset( $_POST['items'] ) ? (array) $_POST['items'] : array();
		$item_ids = array_filter( array_map( 'absint', $raw_ids ) );

		if ( empty( $item_ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No items provided.', 'wdm-print-postcards' ) ) );
		}

		$timestamp = current_time( 'timestamp' );
		$count     = 0;

		foreach ( $item_ids as $item_id ) {
			wc_update_order_item_meta( $item_id, '_wdm_postcard_printed', $timestamp );
			++$count;
		}

		wp_send_json_success(
			array(
				'count'   => $count,
				'message' => sprintf(
					/* translators: %d: number of cards marked */
					_n( '%d card marked as printed.', '%d cards marked as printed.', $count, 'wdm-print-postcards' ),
					$count
				),
			)
		);
	}
}
