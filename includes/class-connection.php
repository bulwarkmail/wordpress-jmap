<?php
/**
 * What the plugin remembers about the connection: hosts besides the configured
 * one that may receive the password, why mail last failed to go out, and
 * whether to explain the Sent folder setting.
 *
 * @package Bulwark_JMAP_Mail
 * @license AGPL-3.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Bulwark_JMAP_Connection {

	const OPTION_NAME = 'bulwark_jmap_state';

	/**
	 * Runs on every load. A site that already had an account configured before
	 * this was recorded takes over the hosts its mail server uses, once, and
	 * goes on keeping copies in Sent as it always did.
	 */
	public static function init() {
		if ( false !== get_option( self::OPTION_NAME ) ) {
			return;
		}

		$options = get_option( 'bulwark_jmap_settings', array() );
		$state   = self::blank( isset( $options['server_url'] ) ? $options['server_url'] : '' );

		if ( ! empty( $options['password'] ) ) {
			$state['adopt']       = true;
			$state['sent_notice'] = true;

			$options['keep_sent'] = 1;
			update_option( 'bulwark_jmap_settings', $options );
		}
		self::save( $state );
	}

	/**
	 * The state for a server address. Another address starts over.
	 *
	 * @param string $server_url Configured server URL.
	 * @return array
	 */
	public static function get( $server_url ) {
		$state = get_option( self::OPTION_NAME );
		$blank = self::blank( $server_url );

		return is_array( $state ) && isset( $state['server'] ) && $state['server'] === $blank['server']
			? array_merge( $blank, $state )
			: $blank;
	}

	public static function save( $state ) {
		update_option( self::OPTION_NAME, $state, false );
	}

	public static function set( $server_url, $key, $value ) {
		$state = self::get( $server_url );
		if ( $state[ $key ] !== $value ) {
			$state[ $key ] = $value;
			self::save( $state );
		}
	}

	/**
	 * Whether the password may go to another host over https: the administrator
	 * confirmed it, or the site was already using it.
	 *
	 * @param string $server_url Configured server URL.
	 * @param string $host       Other host.
	 * @return bool
	 */
	public static function may_use( $server_url, $host ) {
		$state = self::get( $server_url );
		if ( in_array( $host, $state['hosts'], true ) ) {
			return true;
		}
		if ( ! $state['adopt'] ) {
			return false;
		}

		$state['hosts'][] = $host;
		self::save( $state );

		return true;
	}

	/**
	 * Allow the host that is waiting for a confirmation.
	 *
	 * @param string $server_url Configured server URL.
	 * @param string $host       Host the administrator saw.
	 */
	public static function confirm( $server_url, $host ) {
		$state = self::get( $server_url );
		if ( '' === $host || $state['pending'] !== $host ) {
			return;
		}

		$state['hosts'][] = $host;
		$state['pending'] = '';
		$state['error']   = '';
		self::save( $state );
	}

	private static function blank( $server_url ) {
		return array(
			'server'      => Bulwark_JMAP_Client::secure_server_url( rtrim( $server_url, '/' ) ),
			'hosts'       => array(),
			'adopt'       => false,
			'pending'     => '',
			'error'       => '',
			'sent_notice' => false,
		);
	}
}
