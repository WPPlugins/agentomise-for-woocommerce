<?php
namespace AgentCommerceCompanion;

defined( 'ABSPATH' ) || exit;

/** Stores fixed event codes and numeric summaries only; never request data. */
final class EventLog {
	const OPTION = 'wacc_events';
	const LIMIT = 50;
	const RETENTION = 604800;

	public static function record( $event, array $context = array() ) {
		if ( empty( Settings::get()['logging'] ) ) {
			return;
		}
		$allowed = array( 'settings_saved', 'readiness_checked', 'catalog_audited', 'verification_recorded', 'verification_cleared' );
		if ( ! in_array( $event, $allowed, true ) ) {
			return;
		}
		$safe = array();
		foreach ( array( 'checked', 'issues', 'checks', 'http_status' ) as $key ) {
			if ( isset( $context[ $key ] ) && is_numeric( $context[ $key ] ) ) {
				$safe[ $key ] = max( 0, (int) $context[ $key ] );
			}
		}
		$events = self::all();
		array_unshift( $events, array( 'time' => time(), 'event' => $event, 'summary' => $safe ) );
		update_option( self::OPTION, array_slice( $events, 0, self::LIMIT ), false );
	}

	public static function all() {
		$events = get_option( self::OPTION, array() );
		return is_array( $events ) ? array_values( array_filter( $events, static function ( $event ) {
			return is_array( $event ) && isset( $event['time'] ) && $event['time'] >= time() - self::RETENTION;
		} ) ) : array();
	}
}
