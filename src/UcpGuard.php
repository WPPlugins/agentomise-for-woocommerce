<?php
namespace AgentCommerceCompanion;

defined( 'ABSPATH' ) || exit;

/** Narrow guard for the documented WooCommerce AI local REST namespace. */
final class UcpGuard {
	public static function should_block( $route, $method, $paused ) {
		if ( ! $paused || in_array( strtoupper( $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		// The catalogue uses POST for reads, so preserve only the known read routes.
		$route = '/' . trim( $route, '/' );
		if ( strpos( $route, '/wc/ucp/v1/' ) !== 0 ) {
			return false;
		}
		$catalog_reads = array( '/wc/ucp/v1/catalog/search', '/wc/ucp/v1/catalog/lookup', '/wc/ucp/v1/catalog/product' );
		return ! ( strtoupper( $method ) === 'POST' && in_array( $route, $catalog_reads, true ) );
	}

	public function filter( $result, $server, $request ) {
		if ( self::should_block( $request->get_route(), $request->get_method(), ! empty( Settings::get()['paused'] ) ) ) {
			return new \WP_Error(
				'wacc_purchasing_paused',
				__( 'Agent cart and checkout changes are temporarily paused by the merchant.', 'agentomise-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}
		return $result;
	}
}
