<?php
/** Delete only this companion's site-local data. Never modify orders or upstream settings. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Network activation is not supported; cleanup covers the current site only.
foreach ( array( 'wacc_settings', 'wacc_readiness', 'wacc_verification', 'wacc_events', 'wacc_schema', 'wacc_telemetry', 'wacc_usage_notice' ) as $wacc_option ) {
	delete_option( $wacc_option );
}
wp_clear_scheduled_hook( 'wacc_cleanup' );
wp_clear_scheduled_hook( 'wacc_send_usage' );
global $wpdb;
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wacc_usage' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes only this plugin's site-local tables; schema deletion is intentional.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wacc_carts' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes only this plugin's site-local tables; schema deletion is intentional.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wacc_rates' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes only this plugin's site-local tables; schema deletion is intentional.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wacc_attempts' ) );
