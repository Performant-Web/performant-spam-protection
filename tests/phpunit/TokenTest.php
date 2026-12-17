<?php
/**
 * The signed, stateless token: issue, check, tampering, expiry (SPEC §6 F2, §7 Token, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Token;
use WP_UnitTestCase;

/**
 * Covers Token::issue() and Token::check().
 */
class TokenTest extends WP_UnitTestCase {

	private const NOW = 1800000000;

	public function tear_down() {
		remove_all_filters( 'perfspam_token_ttl' );
		parent::tear_down();
	}

	/**
	 * Replace one character of a string with a different character from the same alphabet.
	 *
	 * @param string $value    The string.
	 * @param int    $position Which character.
	 */
	private function change_char( string $value, int $position ): string {
		$value[ $position ] = 'a' === $value[ $position ] ? 'b' : 'a';
		return $value;
	}

	public function test_an_issued_token_checks_valid() {
		$token  = Token::issue( 'cf7:12', self::NOW );
		$result = Token::check( $token, 'cf7:12', self::NOW + 10 );
		$this->assertSame(
			array(
				'valid'     => true,
				'issued_at' => self::NOW,
				'error'     => null,
			),
			$result
		);
	}

	public function test_a_changed_character_in_the_payload_is_a_signature_error() {
		$token = Token::issue( 'cf7:12', self::NOW );
		$this->assertSame( 'signature', Token::check( $this->change_char( $token, 0 ), 'cf7:12', self::NOW )['error'] );
		$dot = strpos( $token, '.' );
		$this->assertSame( 'signature', Token::check( $this->change_char( $token, $dot - 1 ), 'cf7:12', self::NOW )['error'] );
	}

	public function test_a_changed_character_in_the_signature_is_a_signature_error() {
		$token  = Token::issue( 'comments', self::NOW );
		$result = Token::check( $this->change_char( $token, strlen( $token ) - 1 ), 'comments', self::NOW );
		$this->assertFalse( $result['valid'] );
		$this->assertSame( 'signature', $result['error'] );
	}

	public function test_a_token_for_another_form_is_a_form_error() {
		$token = Token::issue( 'cf7:12', self::NOW );
		$this->assertSame( 'form', Token::check( $token, 'cf7:13', self::NOW )['error'] );
	}

	public function test_a_token_is_valid_for_twelve_hours_and_expired_one_second_later() {
		$token = Token::issue( 'comments', self::NOW );
		$this->assertTrue( Token::check( $token, 'comments', self::NOW + 12 * HOUR_IN_SECONDS )['valid'] );
		$result = Token::check( $token, 'comments', self::NOW + 12 * HOUR_IN_SECONDS + 1 );
		$this->assertFalse( $result['valid'] );
		$this->assertSame( 'expired', $result['error'] );
		$this->assertSame( self::NOW, $result['issued_at'] );
	}

	public function test_the_lifetime_can_be_filtered() {
		add_filter( 'perfspam_token_ttl', static fn() => 60 );
		$token = Token::issue( 'comments', self::NOW );
		$this->assertSame( 'expired', Token::check( $token, 'comments', self::NOW + 61 )['error'] );
	}

	public function test_an_empty_token_is_missing() {
		$this->assertSame(
			array(
				'valid'     => false,
				'issued_at' => null,
				'error'     => 'missing',
			),
			Token::check( '', 'comments', self::NOW )
		);
	}

	public function test_garbage_is_malformed() {
		foreach ( array( 'garbage', 'a.b', '!!!.' . str_repeat( 'a', 64 ), '.' . str_repeat( 'a', 64 ) ) as $garbage ) {
			$this->assertSame( 'malformed', Token::check( $garbage, 'comments', self::NOW )['error'], $garbage );
		}
	}

	public function test_a_token_from_more_than_a_minute_in_the_future_is_malformed() {
		$this->assertTrue( Token::check( Token::issue( 'comments', self::NOW + 60 ), 'comments', self::NOW )['valid'] );
		$this->assertSame( 'malformed', Token::check( Token::issue( 'comments', self::NOW + 61 ), 'comments', self::NOW )['error'] );
	}

	public function test_issuing_and_checking_run_no_query_and_write_no_option_or_transient() {
		global $wpdb;
		$writes = array();
		$record = static function ( $name ) use ( &$writes ) {
			$writes[] = $name;
		};
		add_action( 'added_option', $record );
		add_action( 'updated_option', $record );
		add_action( 'setted_transient', $record );
		add_action( 'setted_site_transient', $record );
		wp_salt( 'nonce' );
		$queries = $wpdb->num_queries;

		$token = Token::issue( 'comments' );
		Token::check( $token, 'comments' );

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( array(), $writes );
	}
}
