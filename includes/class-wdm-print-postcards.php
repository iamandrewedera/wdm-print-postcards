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

		// Order admin: message override metabox.
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_order_metabox' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_order_metabox' ), 10, 2 );
		// Legacy fallback for older WC without woocommerce_process_shop_order_meta.
		add_action( 'save_post_shop_order', array( __CLASS__, 'save_order_metabox_legacy' ), 10, 1 );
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
			return;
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
				'cssUrl'      => WDM_PRINT_POSTCARDS_PLUGIN_URL . 'assets/css/print-postcards.css',
			)
		);
	}

	// -------------------------------------------------------------------------
	// Data retrieval
	// -------------------------------------------------------------------------

	/**
	 * Query WooCommerce orders and collect printable postcard data.
	 *
	 * @param string $mode        'all', 'notprinted', or 'order_range'.
	 * @param string $date_filter Delivery date string to filter by (empty = no filter).
	 * @param int    $order_from  Minimum order ID when mode is order_range (0 = no lower bound).
	 * @param int    $order_to    Maximum order ID when mode is order_range (0 = no upper bound).
	 * @return array Array of card data arrays.
	 */
	private static function get_cards( $mode, $date_filter, $order_from = 0, $order_to = 0 ) {
		$orders = wc_get_orders(
			array(
				'status'  => array( 'wc-processing', 'wc-on-hold', 'wc-pending' ),
				'limit'   => -1,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$cards         = array();
		$product_cache = array();

		foreach ( $orders as $order ) {
			$order_id = $order->get_id();

			// Apply order ID range filter.
			if ( 'order_range' === $mode ) {
				if ( $order_from > 0 && $order_id < $order_from ) {
					continue;
				}
				if ( $order_to > 0 && $order_id > $order_to ) {
					continue;
				}
			}

			$delivery_date = get_post_meta( $order_id, '_delivery_date', true );

			// Apply date filter.
			if ( $date_filter ) {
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

				if ( $width_mm  <= 0 ) { $width_mm  = 100; }
				if ( $height_mm <= 0 ) { $height_mm = 150; }

				// Use admin override message if set, otherwise fall back to customer message.
				$override_message = wc_get_order_item_meta( $item_id, '_wdm_postcard_message_override', true );
				$message          = ( $override_message !== '' && $override_message !== false )
					? $override_message
					: $item->get_meta( 'Postcard message' );

				$cards[] = array(
					'item_id'       => $item_id,
					'order_id'      => $order_id,
					'delivery_date' => $delivery_date,
					'message'       => $message,
					'printed_at'    => $printed_at,
					'product_id'    => $product_id,
					'product_name'  => $label ? $label : $name,
					'width_mm'      => $width_mm,
					'height_mm'     => $height_mm,
				);
			}
		}

		// Sort: group by product sort order, then by order ID ascending.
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
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Convert a dimension value to CSS pixels.
	 *
	 * Mirrors the original PHP helper:
	 *   function convertSize($px) { static $mmSize = 3.365; return intval($px * $mmSize) . 'px'; }
	 *
	 * The stored dimensions are in mm; multiplying by 3.365 gives the screen-pixel
	 * equivalent used throughout the original print layout.
	 *
	 * @param float $value Raw dimension (mm stored in product meta).
	 * @return string CSS value string, e.g. "363px".
	 */
	private static function convert_size( $value ) {
		return intval( $value * 3.365 ) . 'px';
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
		$order_from  = isset( $_GET['print_from'] ) ? absint( $_GET['print_from'] ) : 0;
		$order_to    = isset( $_GET['print_to'] )   ? absint( $_GET['print_to'] )   : 0;

		$cards = self::get_cards( $mode, $date_filter, $order_from, $order_to );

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

		$item_ids = array_column( $cards, 'item_id' );

		$page_slug   = class_exists( 'WDM_Product_Type_Postcard' ) ? 'wdm-postcards' : 'wdm-print-postcards';
		$form_args   = array( 'post_type' => 'product', 'page' => $page_slug );
		if ( class_exists( 'WDM_Product_Type_Postcard' ) ) {
			$form_args['tab'] = 'print';
		}
		$form_action = add_query_arg( $form_args, admin_url( 'edit.php' ) );

		// ── Inline per-product-size CSS ──────────────────────────────────────
		// Each dimension passes through convert_size() which mirrors the original:
		//   convertSize($px) → intval($px * 3.365) . 'px'
		//
		// Original formulas applied before converting:
		//   card width              = card_w + 8
		//   card height             = card_h + 5
		//   corn-right-top/rb       margin-left = card_w + 5
		//   content (body) width    = card_w - 3
		//   content (body) height   = card_h - 5
		//   corn-rb / corn-lb       margin-top  = card_h + 2
		echo '<style>';
		foreach ( $product_dims as $pid => $dims ) {
			$w = (float) $dims['width_mm'];
			$h = (float) $dims['height_mm'];

			// Pre-compute all converted values once.
			$card_w   = self::convert_size( $w + 8 ); // card width
			$card_h   = self::convert_size( $h + 5 ); // card height
			$corn_ml  = self::convert_size( $w + 5 ); // corn-rt / corn-rb margin-left
			$body_w   = self::convert_size( $w - 3 ); // body width
			$body_h   = self::convert_size( $h - 5 ); // body height
			$corn_mt  = self::convert_size( $h + 2 ); // corn-rb / corn-lb margin-top
			$card_ml  = self::convert_size( 5 );       // card margin-left (5 * 3.365 = 16px)

			echo ".wdm-pcard.product-{$pid} { width: {$card_w} !important; height: {$card_h} !important; margin-left: {$card_ml} !important; }";
			echo ".wdm-pcard.product-{$pid} .wdm-pcard__header { width: {$card_w}; }";
			echo ".wdm-pcard.product-{$pid} .wdm-pcard__corn-rt { margin-left: {$corn_ml} !important; }";
			echo ".wdm-pcard.product-{$pid} .wdm-pcard__body { width: {$body_w} !important; height: {$body_h} !important; }";
			echo ".wdm-pcard.product-{$pid} .wdm-pcard__corn-rb { margin-top: {$corn_mt} !important; margin-left: {$corn_ml} !important; }";
			echo ".wdm-pcard.product-{$pid} .wdm-pcard__corn-lb { margin-top: {$corn_mt} !important; }";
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
					<option value="all"         <?php selected( $mode, 'all' ); ?>><?php esc_html_e( 'All active orders', 'wdm-print-postcards' ); ?></option>
					<option value="notprinted"  <?php selected( $mode, 'notprinted' ); ?>><?php esc_html_e( 'Not yet printed', 'wdm-print-postcards' ); ?></option>
					<option value="order_range" <?php selected( $mode, 'order_range' ); ?>><?php esc_html_e( 'Range (order #)', 'wdm-print-postcards' ); ?></option>
				</select>

				<span class="wdm-print-controls__range-wrap<?php echo ( 'order_range' === $mode ) ? ' is-visible' : ''; ?>" id="wdm-range-wrap">
					<label for="wdm-print-from"><?php esc_html_e( 'From:', 'wdm-print-postcards' ); ?></label>
					<input
						type="number"
						id="wdm-print-from"
						name="print_from"
						value="<?php echo esc_attr( $order_from ? $order_from : '' ); ?>"
						placeholder="000"
						class="wdm-print-controls__range-input"
						min="1"
					/>
					<label for="wdm-print-to"><?php esc_html_e( 'To:', 'wdm-print-postcards' ); ?></label>
					<input
						type="number"
						id="wdm-print-to"
						name="print_to"
						value="<?php echo esc_attr( $order_to ? $order_to : '' ); ?>"
						placeholder="000"
						class="wdm-print-controls__range-input"
						min="1"
					/>
				</span>

				<label for="wdm-print-scale"><?php esc_html_e( 'Scale:', 'wdm-print-postcards' ); ?></label>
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

			foreach ( $cards as $card ) :
				$pid = $card['product_id'];

				// Open a new page group when product type changes.
				if ( $pid !== $prev_product_id ) {
					if ( $page_open ) {
						echo '</div><!-- /.wdm-print-page -->';
					}
					echo '<div class="wdm-print-page' . ( $page_open ? ' break-page' : '' ) . '">';
					$page_open = true;
				}
				$prev_product_id = $pid;

				// Strip year from delivery date for compact display.
				$date_short = preg_replace( '/\.\d{4}$/', '', (string) $card['delivery_date'] );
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
					<div class="wdm-pcard__font-plus">+</div>
					<div class="wdm-pcard__font-minus">&minus;</div>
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

	// -------------------------------------------------------------------------
	// Order admin: postcard message override metabox
	// -------------------------------------------------------------------------

	/**
	 * Register the postcard override metabox on the order edit screen.
	 * Registers for both legacy CPT (shop_order) and HPOS screen ID.
	 */
	public static function register_order_metabox() {
		$screens = array( 'shop_order' );

		// Add HPOS screen ID if WooCommerce supports it.
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos_screen = wc_get_page_screen_id( 'shop-order' );
			if ( $hpos_screen && ! in_array( $hpos_screen, $screens, true ) ) {
				$screens[] = $hpos_screen;
			}
		}

		foreach ( $screens as $screen ) {
			add_meta_box(
				'wdm-postcard-override',
				__( 'Postcard Message Override', 'wdm-print-postcards' ),
				array( __CLASS__, 'render_order_metabox' ),
				$screen,
				'normal',
				'default'
			);
		}
	}

	/**
	 * Render the override metabox content on the order edit page.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post object (legacy) or WC_Order (HPOS).
	 */
	public static function render_order_metabox( $post_or_order ) {
		if ( $post_or_order instanceof WP_Post ) {
			$order = wc_get_order( $post_or_order->ID );
		} else {
			$order = $post_or_order;
		}

		if ( ! $order ) {
			return;
		}

		// Find all postcard items in this order.
		$postcard_items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( 'art' === $item->get_meta( 'Postcard type' ) ) {
				$postcard_items[ $item_id ] = $item;
			}
		}

		if ( empty( $postcard_items ) ) {
			echo '<p class="description">' . esc_html__( 'No postcard items found in this order.', 'wdm-print-postcards' ) . '</p>';
			return;
		}

		wp_nonce_field( 'wdm_postcard_override_' . $order->get_id(), 'wdm_postcard_override_nonce' );

		echo '<table class="widefat" style="margin-top:8px;">';
		echo '<thead><tr>';
		echo '<th style="width:160px">' . esc_html__( 'Postcard', 'wdm-print-postcards' ) . '</th>';
		echo '<th>' . esc_html__( 'Customer message', 'wdm-print-postcards' ) . '</th>';
		echo '<th>' . esc_html__( 'Print override (leave blank to use customer message)', 'wdm-print-postcards' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $postcard_items as $item_id => $item ) {
			$product          = wc_get_product( $item->get_product_id() );
			$label            = $product ? trim( (string) $product->get_meta( '_postcard_label', true ) ) : '';
			$product_name     = $label ? $label : ( $product ? $product->get_name() : '#' . $item->get_product_id() );
			$customer_message = (string) $item->get_meta( 'Postcard message' );
			$override         = (string) wc_get_order_item_meta( $item_id, '_wdm_postcard_message_override', true );

			echo '<tr>';
			printf( '<td><strong>%s</strong><br><small>%s</small></td>', esc_html( $product_name ), esc_html__( 'Item #', 'wdm-print-postcards' ) . $item_id );
			printf( '<td><em>%s</em></td>', esc_html( $customer_message ? $customer_message : '—' ) );
			printf(
				'<td><textarea name="wdm_postcard_override[%d]" rows="3" style="width:100%%;font-family:Calibri,sans-serif;font-style:italic;">%s</textarea></td>',
				absint( $item_id ),
				esc_textarea( $override )
			);
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description" style="margin-top:6px;">' . esc_html__( 'If an override is saved here, it replaces the customer message when printing cards.', 'wdm-print-postcards' ) . '</p>';
	}

	/**
	 * Save override messages from the metabox — HPOS-compatible hook.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order    Order object (may be null in older WC).
	 */
	public static function save_order_metabox( $order_id, $order = null ) {
		self::do_save_order_metabox( $order_id );
	}

	/**
	 * Save override messages — legacy save_post fallback.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function save_order_metabox_legacy( $post_id ) {
		// Prevent double-save if woocommerce_process_shop_order_meta already fired.
		if ( did_action( 'woocommerce_process_shop_order_meta' ) ) {
			return;
		}
		self::do_save_order_metabox( $post_id );
	}

	/**
	 * Shared save logic for the override metabox.
	 *
	 * @param int $order_id Order / post ID.
	 */
	private static function do_save_order_metabox( $order_id ) {
		// Nonce check.
		if ( empty( $_POST['wdm_postcard_override_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wdm_postcard_override_nonce'] ) ), 'wdm_postcard_override_' . $order_id ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$overrides = isset( $_POST['wdm_postcard_override'] ) ? (array) $_POST['wdm_postcard_override'] : array();

		foreach ( $overrides as $item_id => $value ) {
			$item_id = absint( $item_id );
			$value   = sanitize_textarea_field( wp_unslash( $value ) );

			if ( $value !== '' ) {
				wc_update_order_item_meta( $item_id, '_wdm_postcard_message_override', $value );
			} else {
				// Empty field = remove override, fall back to customer message.
				wc_delete_order_item_meta( $item_id, '_wdm_postcard_message_override' );
			}
		}
	}
}
