<?php
namespace AgentCommerceCompanion;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public function boot() {
		Telemetry::register();
		add_action( 'init', array( Shopping\Storage::class, 'maybe_install' ) );
		add_action( 'wacc_cleanup', array( Shopping\Storage::class, 'cleanup' ) );
		add_action( 'rest_api_init', array( new Shopping\Api(), 'register' ) );
		add_action( 'rest_api_init', array( new Commerce\McpServer(), 'register' ) );
		( new Shopping\Frontend() )->register();
		( new Commerce\Discovery() )->register();
		add_filter( 'rest_pre_dispatch', array( new UcpGuard(), 'filter' ), 999, 3 );
		if ( is_admin() ) {
			( new Admin() )->register();
			( new ProductAccess() )->register();
		}
	}
}
