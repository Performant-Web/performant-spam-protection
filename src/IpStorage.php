<?php
/**
 * The IP address as the log keeps it (SPEC §7, §10).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the "IP addresses in the log" setting: full, shortened or none.
 */
final class IpStorage {

	/**
	 * What to store for an address.
	 *
	 * @param string $ip The request's address.
	 * @return string The address to store; empty when invalid, empty or not kept.
	 */
	public static function for_log( string $ip ): string {
		$mode = Settings::get( 'ip_storage' );
		if ( 'none' === $mode || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		return 'short' === $mode ? (string) wp_privacy_anonymize_ip( $ip ) : $ip;
	}
}
