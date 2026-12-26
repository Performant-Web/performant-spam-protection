<?php
/**
 * Registration: the form is protected, and a registration that fails a check is logged and
 * refused (SPEC §6 F1, F2, F6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\Registration;
use Performant\SpamProtection\Integrations\ThemeMyLogin;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Token;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fakes/theme-my-login.php';

/**
 * Covers Integrations\Registration.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hooks, fired as core does.
 */
class RegistrationTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
		Registration::reset();
		wp_set_current_user( 0 );
		$this->open( true );
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = str_repeat( 'Agent ', 40 );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_POST = array();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		Registration::reset();
		parent::tear_down();
	}

	/**
	 * Open or close registration, the way this install does it.
	 *
	 * @param bool $open Whether visitors may register.
	 */
	private function open( bool $open ): void {
		if ( is_multisite() ) {
			update_site_option( 'registration', $open ? 'user' : 'none' );
			return;
		}
		update_option( 'users_can_register', $open ? 1 : 0 );
	}

	/**
	 * The registration form's fields as a visitor's browser sends them: a token issued $age seconds ago.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function form( array $changes = array(), int $age = 10 ): array {
		$login = 'ada' . strtolower( wp_generate_password( 6, false ) );
		return array_merge(
			array(
				'user_login'     => $login,
				'user_email'     => $login . '@example.com',
				'user_pass'      => 'secret-never-stored',
				Honeypot::name() => '',
				'perfspam_token' => Token::issue( Registration::FORM, time() - $age ),
			),
			$changes
		);
	}

	/**
	 * Send the form as wp-login.php?action=register does.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return int|WP_Error The new user's ID, or the errors.
	 */
	private function register( array $fields ) {
		$_POST = wp_slash( $fields );
		return register_new_user( $fields['user_login'], $fields['user_email'] );
	}

	/**
	 * Each way a registration fails, and the reason it gets.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: int}>
	 */
	public static function failures(): array {
		return array(
			'honeypot'  => array( 'honeypot', array( 'HONEYPOT' => 'filled' ), 10 ),
			'no token'  => array( 'no_token', array( 'perfspam_token' => '' ), 10 ),
			'bad token' => array( 'bad_token', array( 'perfspam_token' => 'not.a-token' ), 10 ),
			'too fast'  => array( 'too_fast', array(), 1 ),
		);
	}

	public function test_the_register_form_has_the_honeypot_both_hidden_fields_and_the_marker() {
		ob_start();
		do_action( 'register_form' );
		$markup = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $markup );
		$this->assertStringContainsString( 'name="perfspam_token"', $markup );
		$this->assertStringContainsString( 'name="perfspam_started"', $markup );
		$this->assertStringContainsString( 'data-perfspam-form="registration"', $markup );
	}

	public function test_the_registration_form_can_get_a_token() {
		$this->assertContains( 'registration', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_a_passing_registration_creates_the_user_and_writes_no_row() {
		$this->single_site_only();

		$result = $this->register( $this->form( array(), 4 ) );

		$this->assertIsInt( $result );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A registration that fails gets our error, creates no user, and is stored with its reason.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_registration_is_refused_and_logged_without_the_password( string $reason, array $changes, int $age ) {
		$this->single_site_only();
		if ( isset( $changes['HONEYPOT'] ) ) {
			$changes = array( Honeypot::name() => $changes['HONEYPOT'] );
		}
		$fields = $this->form( $changes, $age );

		$result = $this->register( $fields );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertContains( Registration::ERROR, $result->get_error_codes() );
		$this->assertSame( 'Your registration could not be sent. Please try again.', $result->get_error_message( Registration::ERROR ) );
		$this->assertFalse( get_user_by( 'login', $fields['user_login'] ) );
		$log = Log::query();
		$this->assertSame( 1, $log['total'] );
		$row = $log['rows'][0];
		$this->assertSame( $reason, $row['reason'] );
		$this->assertSame( 'registration', $row['form'] );
		$this->assertSame( '', $row['form_ref'] );
		$this->assertSame( '203.0.113.7', $row['ip'] );
		$this->assertSame( 100, mb_strlen( $row['ua_short'] ) );
		$this->assertSame(
			array(
				'user_login' => $fields['user_login'],
				'user_email' => $fields['user_email'],
			),
			$row['fields']
		);
		$this->assertStringNotContainsString( 'secret-never-stored', (string) wp_json_encode( $row ) );
	}

	public function test_with_registration_closed_nothing_renders_and_nothing_is_judged() {
		$this->open( false );

		ob_start();
		do_action( 'register_form' );
		do_action( 'signup_extra_fields', new WP_Error() );
		$markup = (string) ob_get_clean();
		$this->assertSame( '', $markup );

		$_POST  = array(
			'stage'          => 'validate-user-signup',
			'perfspam_token' => '',
		);
		$errors = apply_filters( 'registration_errors', new WP_Error(), 'bob', 'bob@example.com' );
		$this->assertFalse( $errors->has_errors() );
		$result = apply_filters( 'wpmu_validate_user_signup', $this->signup_result() );
		$this->assertFalse( $result['errors']->has_errors() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_multisite_signup_form_has_the_fields() {
		$this->multisite_only();

		ob_start();
		do_action( 'signup_extra_fields', new WP_Error() );
		$markup = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-perfspam-form="registration"', $markup );
		$this->assertStringContainsString( 'name="perfspam_token"', $markup );
	}

	public function test_multisite_signup_that_fails_gets_the_error_and_a_row() {
		$this->multisite_only();
		$_POST = wp_slash( array_merge( $this->form( array( 'perfspam_token' => '' ) ), array( 'stage' => 'validate-user-signup' ) ) );

		$result = wpmu_validate_user_signup( 'bobsignup', 'bob@example.com' );

		$this->assertContains( Registration::ERROR, $result['errors']->get_error_codes() );
		$this->assertNotEmpty( $result['errors']->get_error_message( 'generic' ) );
		$log = Log::query();
		$this->assertSame( 1, $log['total'] );
		$this->assertSame( 'no_token', $log['rows'][0]['reason'] );
		$this->assertSame(
			array(
				'user_login' => 'bobsignup',
				'user_email' => 'bob@example.com',
			),
			$log['rows'][0]['fields']
		);
	}

	public function test_multisite_signup_that_passes_gets_no_error() {
		$this->multisite_only();
		$_POST = wp_slash( array_merge( $this->form(), array( 'stage' => 'validate-user-signup' ) ) );

		$result = wpmu_validate_user_signup( 'bobsignup', 'bob@example.com' );

		$this->assertNotContains( Registration::ERROR, $result['errors']->get_error_codes() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_multisite_users_added_outside_the_signup_form_are_not_judged() {
		$this->multisite_only();
		$_POST = array();

		$result = wpmu_validate_user_signup( 'bobadmin', 'bob@example.com' );

		$this->assertNotContains( Registration::ERROR, $result['errors']->get_error_codes() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A validation result as wpmu_validate_user_signup() builds it.
	 *
	 * @return array{user_name: string, orig_username: string, user_email: string, errors: WP_Error}
	 */
	private function signup_result(): array {
		return array(
			'user_name'     => 'bob',
			'orig_username' => 'bob',
			'user_email'    => 'bob@example.com',
			'errors'        => new WP_Error(),
		);
	}

	private function single_site_only(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site registration; multisite uses wp-signup.php.' );
		}
	}

	private function multisite_only(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite signup.' );
		}
	}

	public function test_a_wp_login_registration_is_still_judged_here_with_theme_my_login_on() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'wp-login.php registration is single site only; multisite uses wp-signup.php.' );
		}
		ThemeMyLogin::register();
		$result = $this->register( $this->form( array( 'perfspam_token' => '' ) ) );
		remove_action( 'register_form', array( ThemeMyLogin::class, 'render' ), 5 );
		remove_filter( 'registration_errors', array( ThemeMyLogin::class, 'judge' ), 1 );
		remove_action( 'tml_render_form', array( ThemeMyLogin::class, 'track_form' ) );
		remove_filter( 'perfspam_forms', array( ThemeMyLogin::class, 'add_form' ) );
		remove_filter( 'perfspam_form_name', array( ThemeMyLogin::class, 'name_form' ) );

		$this->assertWPError( $result );
		$log = Log::query();
		$this->assertSame( 1, $log['total'] );
		$this->assertSame( 'registration', $log['rows'][0]['form'] );
	}
}
