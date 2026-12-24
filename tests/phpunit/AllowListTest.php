<?php
/**
 * Who is never checked (SPEC §6 F5).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Settings;
use Performant\SpamProtection\Token;
use Performant\SpamProtection\Verdict;
use WP_UnitTestCase;

/**
 * Covers AllowList through Verdict::judge().
 */
class AllowListTest extends WP_UnitTestCase {

	private const NOW  = 1800000000;
	private const FORM = 'cf7:12';

	public function set_up() {
		parent::set_up();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	public function tear_down() {
		remove_all_filters( 'perfspam_trusted_capability' );
		delete_option( Settings::OPTION );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		parent::tear_down();
	}

	/**
	 * A submission with a filled honeypot: blocked unless it is never checked.
	 *
	 * @param array<string, mixed> $changes Fields to add.
	 * @return array<string, mixed>
	 */
	private function spam( array $changes = array() ): array {
		return array_merge(
			array(
				'your-message'   => 'Hello',
				Honeypot::name() => 'filled',
				'perfspam_token' => Token::issue( self::FORM, self::NOW - 10 ),
			),
			$changes
		);
	}

	/**
	 * Whether a submission passes.
	 *
	 * @param array<string, mixed> $post The submitted fields.
	 */
	private function passes( array $post ): bool {
		return Verdict::judge( self::FORM, $post, self::NOW )['pass'];
	}

	/**
	 * Save the allow-lists.
	 *
	 * @param string[] $emails Emails.
	 * @param string[] $ips    IPs.
	 */
	private function allow( array $emails = array(), array $ips = array() ): void {
		update_option(
			Settings::OPTION,
			array(
				'allow_emails' => $emails,
				'allow_ips'    => $ips,
			),
			false
		);
	}

	public function test_editors_and_administrators_are_never_judged() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->passes( $this->spam() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->passes( $this->spam() ) );
	}

	public function test_a_subscriber_is_judged() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $this->passes( $this->spam() ) );
	}

	public function test_the_trusted_capability_is_filterable() {
		add_filter( 'perfspam_trusted_capability', static fn() => 'manage_options' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $this->passes( $this->spam() ) );
	}

	public function test_an_allow_listed_ip_passes() {
		$this->allow( array(), array( '203.0.113.9' ) );
		$this->assertTrue( $this->passes( $this->spam() ) );
	}

	public function test_ipv6_written_two_ways_matches() {
		$this->allow( array(), array( '2001:db8::1' ) );
		$_SERVER['REMOTE_ADDR'] = '2001:0DB8:0000:0000:0000:0000:0000:0001';
		$this->assertTrue( $this->passes( $this->spam() ) );
	}

	public function test_an_allow_listed_email_anywhere_in_the_fields_passes() {
		$this->allow( array( 'friend@example.com' ) );
		$this->assertTrue( $this->passes( $this->spam( array( 'your-email' => ' Friend@Example.COM ' ) ) ) );
		$this->assertTrue( $this->passes( $this->spam( array( 'wpforms' => array( 'fields' => array( 3 => 'FRIEND@example.com' ) ) ) ) ) );
	}

	public function test_a_near_miss_email_is_judged() {
		$this->allow( array( 'friend@example.com' ), array( '198.51.100.1' ) );
		$this->assertFalse( $this->passes( $this->spam( array( 'your-email' => 'friend@example.co' ) ) ) );
		$this->assertFalse( $this->passes( $this->spam( array( 'your-email' => 'xfriend@example.com' ) ) ) );
	}

	public function test_empty_lists_and_a_visitor_leave_the_verdict_unchanged() {
		wp_set_current_user( 0 );
		$this->assertSame( 'honeypot', Verdict::judge( self::FORM, $this->spam(), self::NOW )['reason'] );
		$this->assertTrue( $this->passes( $this->spam( array( Honeypot::name() => '' ) ) ) );
	}
}
