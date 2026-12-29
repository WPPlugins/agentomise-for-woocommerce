<?php
namespace AgentCommerceCompanion;

defined( 'ABSPATH' ) || exit;

final class Settings {
	const OPTION = 'wacc_settings';

	public static function get() {
		$stored = get_option( self::OPTION, array() );
		$value = array_merge(
			array( 'paused' => false, 'logging' => false, 'shopping_enabled' => false, 'agent_checkout_enabled' => false ),
			is_array( $stored ) ? array_intersect_key( $stored, array( 'paused' => 1, 'logging' => 1, 'shopping_enabled' => 1, 'agent_checkout_enabled' => 1 ) ) : array()
		);
		// Legacy handoff-only sites migrate conservatively; never enable native purchases implicitly.
		$status = ! $value['shopping_enabled'] ? 'off' : ( $value['paused'] || ! $value['agent_checkout_enabled'] ? 'browse' : 'shopping' );
		if ( $status === 'browse' ) { $value['paused'] = true; }
		$value['shopping_status'] = $status;
		return $value;
	}

	public static function status() { return self::get()['shopping_status']; }

	public static function legacy_handoff_only() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) && ! empty( $stored['shopping_enabled'] ) && empty( $stored['agent_checkout_enabled'] ) && empty( $stored['paused'] );
	}

	public static function save( array $input ) {
		if ( array_key_exists( 'shopping_status', $input ) ) {
			$status = is_string( $input['shopping_status'] ) && in_array( $input['shopping_status'], array( 'off', 'browse', 'shopping' ), true ) ? $input['shopping_status'] : 'off';
			$input['shopping_enabled'] = $status !== 'off';
			$input['agent_checkout_enabled'] = $status !== 'off';
			$input['paused'] = $status === 'browse';
		}
		$value = array( 'paused' => ! empty( $input['paused'] ), 'logging' => ! empty( $input['logging'] ), 'shopping_enabled' => ! empty( $input['shopping_enabled'] ), 'agent_checkout_enabled' => ! empty( $input['agent_checkout_enabled'] ) );
		update_option( self::OPTION, $value, false );
		if ( ! $value['logging'] ) {
			delete_option( EventLog::OPTION );
		}
	}
}
