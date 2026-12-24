<?php
/**
 * The verdict: pass or block, with one reason, and the reasons in plain words (SPEC §6 F2, F3).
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
 * Covers Verdict::judge() and Verdict::label().
 */
class VerdictTest extends WP_UnitTestCase {

	private const NOW  = 1800000000;
	private const FORM = 'cf7:12';

	public function tear_down() {
		remove_all_filters( 'perfspam_skip_check' );
		remove_all_filters( 'perfspam_min_seconds' );
		remove_all_filters( 'perfspam_token_ttl' );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Turn on the owner's "deliver without JavaScript" switch (SPEC Decision 4).
	 */
	private function switch_on(): void {
		update_option( Settings::OPTION, array( 'deliver_without_js' => true ) );
	}

	/**
	 * A clean submission: empty honeypot, a token for the form issued 10 seconds ago.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @return array<string, mixed>
	 */
	private function post( array $changes = array() ): array {
		return array_merge(
			array(
				'your-message'   => 'Hello',
				Honeypot::name() => '',
				'perfspam_token' => Token::issue( self::FORM, self::NOW - 10 ),
			),
			$changes
		);
	}

	/**
	 * The reason a submission gets.
	 *
	 * @param array<string, mixed> $post The submitted fields.
	 */
	private function reason( array $post ): ?string {
		return Verdict::judge( self::FORM, $post, self::NOW )['reason'];
	}

	public function test_a_clean_submission_passes() {
		$this->assertSame(
			array(
				'pass'   => true,
				'reason' => null,
			),
			Verdict::judge( self::FORM, $this->post(), self::NOW )
		);
	}

	public function test_a_filled_honeypot_is_blocked() {
		$this->assertSame(
			array(
				'pass'   => false,
				'reason' => 'honeypot',
			),
			Verdict::judge( self::FORM, $this->post( array( Honeypot::name() => 'x' ) ), self::NOW )
		);
	}

	public function test_no_token_is_blocked() {
		$post = $this->post();
		unset( $post['perfspam_token'] );
		$this->assertSame( 'no_token', $this->reason( $post ) );
		$this->assertSame( 'no_token', $this->reason( $this->post( array( 'perfspam_token' => '' ) ) ) );
	}

	public function test_no_token_passes_when_the_switch_is_on_and_the_honeypot_is_empty() {
		$this->switch_on();
		$post = $this->post();
		unset( $post['perfspam_token'] );
		$this->assertSame(
			array(
				'pass'   => true,
				'reason' => null,
			),
			Verdict::judge( self::FORM, $post, self::NOW )
		);
		$this->assertSame(
			array(
				'pass'   => true,
				'reason' => null,
			),
			Verdict::judge( self::FORM, $this->post( array( 'perfspam_token' => '' ) ), self::NOW )
		);
	}

	public function test_a_filled_honeypot_is_still_blocked_with_the_switch_on() {
		$this->switch_on();
		$post = $this->post( array( Honeypot::name() => 'x' ) );
		unset( $post['perfspam_token'] );
		$this->assertSame( 'honeypot', $this->reason( $post ) );
	}

	public function test_a_bad_token_is_still_blocked_with_the_switch_on() {
		$this->switch_on();
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => 'nonsense' ) ) ) );
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => Token::issue( 'comments', self::NOW - 10 ) ) ) ) );
	}

	public function test_a_bad_token_is_blocked() {
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => 'nonsense' ) ) ) );
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => Token::issue( 'comments', self::NOW - 10 ) ) ) ) );
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => Token::issue( self::FORM, self::NOW - DAY_IN_SECONDS ) ) ) ) );
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => array( 'x' ) ) ) ) );
	}

	public function test_too_fast_is_blocked() {
		$this->assertSame( 'too_fast', $this->reason( $this->post( array( 'perfspam_token' => Token::issue( self::FORM, self::NOW - 2 ) ) ) ) );
	}

	public function test_the_honeypot_wins_when_several_fail() {
		$post = $this->post( array( Honeypot::name() => 'x' ) );
		unset( $post['perfspam_token'] );
		$this->assertSame( 'honeypot', $this->reason( $post ) );
		$fast = array(
			Honeypot::name() => 'x',
			'perfspam_token' => Token::issue( self::FORM, self::NOW - 1 ),
		);
		$this->assertSame( 'honeypot', $this->reason( $this->post( $fast ) ) );
	}

	public function test_a_bad_token_comes_before_too_fast() {
		$this->assertSame( 'bad_token', $this->reason( $this->post( array( 'perfspam_token' => Token::issue( 'comments', self::NOW - 1 ) ) ) ) );
	}

	public function test_skip_check_passes_everything() {
		add_filter( 'perfspam_skip_check', '__return_true' );
		$post = array( Honeypot::name() => 'x' );
		$this->assertSame(
			array(
				'pass'   => true,
				'reason' => null,
			),
			Verdict::judge( self::FORM, $post, self::NOW )
		);
	}

	public function test_skip_check_gets_the_form_and_the_post() {
		$seen = array();
		add_filter(
			'perfspam_skip_check',
			static function ( $skip, $form, $post ) use ( &$seen ) {
				$seen = array( $form, $post );
				return $skip;
			},
			10,
			3
		);
		$post = $this->post();
		Verdict::judge( self::FORM, $post, self::NOW );
		$this->assertSame( array( self::FORM, $post ), $seen );
	}

	public function test_each_label() {
		$this->assertSame( 'Filled the hidden field', Verdict::label( 'honeypot' ) );
		$this->assertSame( 'Sent in under 3 seconds', Verdict::label( 'too_fast' ) );
		$this->assertSame( "No token: sent without the page's script", Verdict::label( 'no_token' ) );
		$this->assertSame( 'Token expired or changed', Verdict::label( 'bad_token' ) );
	}

	public function test_the_too_fast_label_follows_the_filter() {
		add_filter(
			'perfspam_min_seconds',
			static function () {
				return 5;
			}
		);
		$this->assertSame( 'Sent in under 5 seconds', Verdict::label( 'too_fast' ) );
	}
}
