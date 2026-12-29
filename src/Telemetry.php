<?php
namespace AgentCommerceCompanion;

defined( 'ABSPATH' ) || exit;

final class Telemetry {
	const OPTION = 'wacc_telemetry';
	const HOOK = 'wacc_send_usage';
	const URL = 'https://agentomise.com/wp-json/agentomise/v1/telemetry';
	const EVENTS = array( 'carts', 'handoffs', 'attempts', 'paid', 'handoff_error', 'checkout_uncertain', 'quote_changed' );

	public static function register() {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'send' ) );
		add_action( 'woocommerce_cart_emptied', array( self::class, 'clear_origin' ) );
		add_action( 'woocommerce_checkout_order_created', array( self::class, 'browser_order' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'browser_order' ) );
		add_action( 'woocommerce_payment_complete', array( self::class, 'paid' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'paid' ) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wacc_usage';
	}

	public static function id() {
		$state = get_option( self::OPTION, array() );
		return ! empty( $state['id'] ) && 'production' === wp_get_environment_type()
			&& $state['site'] === hash( 'sha256', home_url() ) ? $state['id'] : '';
	}

	public static function consent( $allow ) {
		global $wpdb;
		if ( ! $allow ) {
			delete_option( self::OPTION );
			wp_clear_scheduled_hook( self::HOOK );
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
			return true;
		}
		if ( self::id() ) { return true; }
		if ( 'production' !== wp_get_environment_type() ) { return false; }
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $table (
			bucket varchar(64) NOT NULL,
			report_day date NOT NULL,
			metric varchar(24) NOT NULL,
			hits bigint unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (bucket),
			KEY report_day (report_day)
		) $collate;" );
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ) ) { return false; }
		update_option( self::OPTION, array(
			'id' => wp_generate_uuid4(), 'site' => hash( 'sha256', home_url() ),
			'start' => gmdate( 'Y-m-d' ), 'version' => 1,
		), false );
		self::schedule();
		return (bool) self::id();
	}

	public static function schedule() {
		if ( self::id() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + wp_rand( 60, 3600 ), 'hourly', self::HOOK );
		}
	}

	public static function count( $metric ) {
		global $wpdb;
		try {
			if ( ! self::id() || 'paid' === $metric || ! in_array( $metric, self::EVENTS, true ) ) { return; }
			$day = gmdate( 'Y-m-d' );
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (bucket,report_day,metric) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE hits=hits+1',
				self::table(), $day . $metric, $day, $metric
			) );
			if ( 'handoffs' === $metric ) {
				WC()->session->set( 'wacc_origin', array( hash( 'sha256', self::id() ), array_keys( WC()->cart->get_cart() ) ) );
			}
		} catch ( \Throwable $ignored ) {
			// Optional instrumentation must never interrupt checkout.
		}
	}

	public static function clear_origin() {
		try {
			if ( WC()->session && WC()->session->get( 'wacc_origin' ) ) {
				WC()->session->set( 'wacc_origin', null );
			}
		} catch ( \Throwable $ignored ) {}
	}

	public static function browser_order( $order ) {
		try {
			if ( ! self::id() || ! WC()->session || ! WC()->cart ) { return; }
			$origin = WC()->session->get( 'wacc_origin' );
			if ( $origin && $origin[0] === hash( 'sha256', self::id() ) && array_intersect( $origin[1], array_keys( WC()->cart->get_cart() ) ) ) {
				self::track_order( $order );
				WC()->session->set( 'wacc_origin', null );
			}
		} catch ( \Throwable $ignored ) {}
	}

	// Local, short-lived attribution only. Never transmit order keys or identifiers.
	public static function track_order( $order ) {
		global $wpdb;
		try {
			$id = self::id();
			if ( ! $id || ! $order ) { return; }
			$key = hash_hmac( 'sha256', (string) $order->get_id(), $id );
			$wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO %i (bucket,report_day,metric) VALUES (%s,%s,'pending')",
				self::table(), $key, gmdate( 'Y-m-d' )
			) );
			self::paid( $order->get_id() );
		} catch ( \Throwable $ignored ) {}
	}

	public static function paid( $order_id ) {
		global $wpdb;
		try {
			$id = self::id();
			if ( ! $id ) { return; }
			$key = hash_hmac( 'sha256', (string) $order_id, $id );
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE bucket=%s AND metric='pending'", self::table(), $key ) ) ) { return; }
			$order = wc_get_order( $order_id );
			if ( $order && $order->is_paid() ) {
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET metric='paid',report_day=%s WHERE bucket=%s AND metric='pending'", self::table(), gmdate( 'Y-m-d' ), $key ) );
			}
		} catch ( \Throwable $ignored ) {}
	}

	public static function report( $day ) {
		global $wpdb, $wp_version;
		$counts = array_fill_keys( self::EVENTS, 0 );
		if ( self::id() ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT metric,SUM(hits) AS total FROM %i WHERE report_day=%s GROUP BY metric', self::table(), $day ) );
			foreach ( $rows as $row ) {
				if ( isset( $counts[ $row->metric ] ) ) { $counts[ $row->metric ] = min( 100000000, (int) $row->total ); }
			}
		}
		$checks = array_column( get_option( Readiness::OPTION, array() )['checks'] ?? array(), 'status' );
		$minor = static function ( $value ) {
			return preg_match( '/^\d+\.\d+/', $value, $matches ) ? $matches[0] : '0.0';
		};
		return array(
			'schema' => 1, 'installation' => self::id() ?: 'generated after consent', 'day' => $day,
			'plugin' => WACC_VERSION, 'wp' => $minor( $wp_version ), 'wc' => $minor( defined( 'WC_VERSION' ) ? WC_VERSION : '' ),
			'php' => $minor( PHP_VERSION ), 'mode' => Settings::status(),
			'readiness' => ! $checks ? 'unknown' : ( in_array( 'fail', $checks, true ) ? 'failed' : 'no_failures' ),
			'counts' => $counts,
		);
	}

	public static function send() {
		global $wpdb;
		$id = self::id();
		if ( ! $id ) { return; }
		$state = get_option( self::OPTION );
		$today = gmdate( 'Y-m-d' );
		$oldest = gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE report_day < %s AND (metric != 'pending' OR report_day < %s)", self::table(), $oldest, gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ) ) );
		if ( ! isset( $state['start'], $state['id'] ) ) { return; }
		$day = max( $oldest, $state['start'] );
		if ( $day >= $today || ( $state['retry'] ?? 0 ) > time() ) { return; }
		$body = wp_json_encode( self::report( $day ) );
		// Bypass the request-local option cache in case another request revoked consent.
		$current = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION ) ) );
		if ( $current !== $state || $id !== $state['id'] ) { return; }
		$response = wp_safe_remote_post( self::URL, array(
			'user-agent' => 'Agentomise-Telemetry/1.0', 'timeout' => 5, 'redirection' => 0,
			'headers' => array( 'Content-Type' => 'application/json' ), 'body' => $body, 'limit_response_size' => 512,
		) );
		if ( 204 === wp_remote_retrieve_response_code( $response ) ) {
			$state['start'] = gmdate( 'Y-m-d', strtotime( $day . ' UTC' ) + DAY_IN_SECONDS );
			unset( $state['retry'], $state['delay'] );
		} else {
			$state['delay'] = min( 24, 2 * ( $state['delay'] ?? 0.5 ) );
			$state['retry'] = time() + HOUR_IN_SECONDS * $state['delay'];
		}
		// Compare-and-swap prevents a late response from restoring withdrawn consent.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value=%s WHERE option_name=%s AND option_value=%s', $wpdb->options, maybe_serialize( $state ), self::OPTION, maybe_serialize( $current ) ) );
		wp_cache_delete( self::OPTION, 'options' );
	}
}
