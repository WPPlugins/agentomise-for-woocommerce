<?php
/**
 * Plugin Name: Agentomise for WooCommerce
 * Plugin URI: https://agentomise.com/
 * Description: Let customer agents shop and submit purchases through native WooCommerce checkout and installed payment gateways.
 * Version: 0.5.0
 * Requires at least: 6.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Agentomise contributors
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: agentomise-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'WACC_VERSION', '0.5.0' );
define( 'WACC_FILE', __FILE__ );

register_activation_hook( __FILE__, static function ( $network_wide ) {
	if ( $network_wide ) {
		wp_die( esc_html__( 'Activate Agentomise on individual sites. Network activation is not supported.', 'agentomise-for-woocommerce' ) );
	}
	AgentCommerceCompanion\Shopping\Storage::install();
} );

register_deactivation_hook( __FILE__, static function () {
	wp_clear_scheduled_hook( 'wacc_cleanup' );
	wp_clear_scheduled_hook( 'wacc_send_usage' );
} );

spl_autoload_register( static function ( $class ) {
	$prefix = 'AgentCommerceCompanion\\';
	if ( strpos( $class, $prefix ) !== 0 ) {
		return;
	}
	$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	if ( is_file( $file ) ) {
		require_once $file;
	}
} );

add_action( 'plugins_loaded', static function () {
	( new AgentCommerceCompanion\Plugin() )->boot();
} );
