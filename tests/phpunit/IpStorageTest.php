<?php
/**
 * How an IP address is stored in the log (SPEC §7, §10).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\IpStorage;
use Performant\SpamProtection\Settings;
use WP_UnitTestCase;

/**
 * Covers IpStorage.
 */
class IpStorageTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Each setting with an input and what is stored.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function provide_cases(): array {
		return array(
			'full v4'     => array( 'full', '203.0.113.7', '203.0.113.7' ),
			'full v6'     => array( 'full', '2001:db8::1', '2001:db8::1' ),
			'short v4'    => array( 'short', '203.0.113.7', '203.0.113.0' ),
			'short v6'    => array( 'short', '2001:db8::1', '2001:db8::' ),
			'none v4'     => array( 'none', '203.0.113.7', '' ),
			'none v6'     => array( 'none', '2001:db8::1', '' ),
			'full empty'  => array( 'full', '', '' ),
			'short empty' => array( 'short', '', '' ),
			'none empty'  => array( 'none', '', '' ),
			'full bad'    => array( 'full', 'not-an-ip', '' ),
			'short bad'   => array( 'short', 'not-an-ip', '' ),
			'none bad'    => array( 'none', 'not-an-ip', '' ),
		);
	}

	/**
	 * The stored value for each case.
	 *
	 * @dataProvider provide_cases
	 * @param string $setting  The ip_storage setting.
	 * @param string $ip       The input.
	 * @param string $expected What is stored.
	 */
	public function test_for_log( string $setting, string $ip, string $expected ) {
		update_option( Settings::OPTION, array( 'ip_storage' => $setting ) );
		$this->assertSame( $expected, IpStorage::for_log( $ip ) );
	}

	public function test_no_setting_stored_means_full() {
		$this->assertSame( '203.0.113.7', IpStorage::for_log( '203.0.113.7' ) );
	}
}
