<?php
/**
 * The honeypot: its name, its markup and its check (SPEC §6 F2, §5 Must never 3, 4 and 5).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Honeypot;
use WP_UnitTestCase;

/**
 * Covers Honeypot::name(), Honeypot::field() and Honeypot::passes().
 */
class HoneypotTest extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'salt' );
		parent::tear_down();
	}

	/**
	 * A different nonce salt, as another site would have.
	 *
	 * @param string $salt   The salt.
	 * @param string $scheme The scheme.
	 */
	public function other_salt( $salt, $scheme ) {
		return 'nonce' === $scheme ? 'another site' : $salt;
	}

	public function test_the_name_is_stable_on_one_site() {
		$this->assertSame( Honeypot::name(), Honeypot::name() );
		$this->assertMatchesRegularExpression( '/\Af[0-9a-f]{10}\z/', Honeypot::name() );
	}

	public function test_the_name_changes_with_the_salt() {
		$name = Honeypot::name();
		add_filter( 'salt', array( $this, 'other_salt' ), 10, 2 );
		$this->assertNotSame( $name, Honeypot::name() );
	}

	public function test_the_name_never_says_spam_or_honeypot() {
		$this->assertStringNotContainsString( 'spam', Honeypot::name() );
		$this->assertStringNotContainsString( 'honeypot', Honeypot::name() );
	}

	public function test_the_markup_is_hidden_out_of_the_tab_order_and_labelled() {
		$html = Honeypot::field();
		$this->assertStringContainsString( 'tabindex="-1"', $html );
		$this->assertStringContainsString( 'aria-hidden="true"', $html );
		$this->assertStringContainsString( 'autocomplete="off"', $html );
		$this->assertStringContainsString( 'Leave this field empty', $html );
		$this->assertStringContainsString( 'position:absolute;left:-9999px', $html );
		$this->assertStringNotContainsString( 'display:none', $html );
		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
	}

	/**
	 * A nonce in the markup would change with the nonce lifetime, so this fails if one is added,
	 * without waiting for the clock to move.
	 */
	public function test_the_markup_is_byte_identical_when_the_nonce_lifetime_changes() {
		$first = Honeypot::field();
		add_filter(
			'nonce_life',
			static function () {
				return 1;
			}
		);
		$this->assertSame( $first, Honeypot::field() );
	}

	/**
	 * The name is removed first: it is ten hex characters, and six digits in a row can occur by chance.
	 */
	public function test_the_markup_holds_no_timestamp() {
		$markup = str_replace( Honeypot::name(), '', Honeypot::field() );
		$this->assertDoesNotMatchRegularExpression( '/\d{6,}/', $markup );
	}

	public function test_a_filled_field_fails() {
		$this->assertFalse( Honeypot::passes( array( Honeypot::name() => 'http://spam.example' ) ) );
		$this->assertFalse( Honeypot::passes( array( Honeypot::name() => ' ' ) ) );
		$this->assertFalse( Honeypot::passes( array( Honeypot::name() => array( 'x' ) ) ) );
	}

	public function test_an_empty_or_absent_field_passes() {
		$this->assertTrue( Honeypot::passes( array( Honeypot::name() => '' ) ) );
		$this->assertTrue( Honeypot::passes( array( 'comment' => 'Hello' ) ) );
	}
}
