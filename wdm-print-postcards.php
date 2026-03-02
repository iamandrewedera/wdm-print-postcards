<?php
/**
 * Plugin Name: WDM Print Postcards
 * Plugin URI:  https://wdmarket.lv
 * Description: Print postcard labels for WooCommerce orders. Adds a Print Cards tab to the Postcards admin page.
 * Version:     1.0.0
 * Author:      WD Market
 * Text Domain: wdm-print-postcards
 * Requires Plugins: woocommerce
 *
 * @package WDM_Print_Postcards
 */

defined( 'ABSPATH' ) || exit;

define( 'WDM_PRINT_POSTCARDS_VERSION',     '1.0.0' );
define( 'WDM_PRINT_POSTCARDS_PLUGIN_FILE', __FILE__ );
define( 'WDM_PRINT_POSTCARDS_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'WDM_PRINT_POSTCARDS_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'WDM Print Postcards requires WooCommerce to be active.', 'wdm-print-postcards' ) .
						'</p></div>';
				}
			);
			return;
		}

		require_once WDM_PRINT_POSTCARDS_PLUGIN_DIR . 'includes/class-wdm-print-postcards.php';
		WDM_Print_Postcards::init();
	}
);
