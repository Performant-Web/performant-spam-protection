<?php
/**
 * Theme My Login: its registration form is protected, a registration from it that fails a check is
 * logged once, as tml_registration, and creates no user, and Not spam creates the account
 * (SPEC §12.2 F9, §6 F4). Theme My Login could not be installed in the dev stack (issue #109), so
 * this runs against a fake of its entry points (tests/phpunit/fakes/theme-my-login.php, SPEC §12.9).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\Registration;
use Performant\SpamProtection\Integrations\ThemeMyLogin;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Plugin;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Settings;
use Performant\SpamProtection\Token;
use Perfspam_Fake_TML;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fakes/theme-my-login.php';

/**
 * Covers Integrations\ThemeMyLogin.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class ThemeMyLoginTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
		Registration::reset();
		ThemeMyLogin::reset();
		Perfspam_Fake_TML::$action = '';
		wp_set_current_user( 0 );
		reset_phpmailer_instance();
		$this->open( true );
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
	}

	public function tear_down() {
		global $wpdb;
		remove_filter( 'perfspam_forms', array( ThemeMyLogin::class, 'add_form' ) );
		remove_filter( 'perfspam_form_name', array( ThemeMyLogin::class, 'name_form' ) );
		remove_action( 'tml_render_form', array( ThemeMyLogin::class, 'track_form' ) );
		remove_action( 'register_form', array( ThemeMyLogin::class, 'render' ), 5 );
		remove_filter( 'registration_errors', array( ThemeMyLogin::class, 'judge' ), 1 );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( Settings::OPTION );
		delete_option( Plugin::FORMS_OFF );
		$_POST                     = array();
		Perfspam_Fake_TML::$action = '';
		ThemeMyLogin::reset();
		Registration::reset();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		parent::tear_down();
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

	public function test_without_theme_my_login_it_is_not_active() {
		$this->assertFalse( defined( 'THEME_MY_LOGIN_VERSION' ) );
		$this->assertContains( 'tml_registration', Plugin::integrations() );
		$this->assertNotContains( 'tml_registration', Plugin::active_integrations() );
		$this->assertFalse( has_action( 'tml_render_form', array( ThemeMyLogin::class, 'track_form' ) ) );
	}

	public function test_with_registration_open_its_form_has_our_fields_exactly_once() {
		ThemeMyLogin::register();
		$markup = Perfspam_Fake_TML::render_register_form();

		$this->assertSame( 1, substr_count( $markup, 'name="' . Honeypot::name() . '"' ) );
		$this->assertSame( 1, substr_count( $markup, 'name="perfspam_token"' ) );
		$this->assertSame( 1, substr_count( $markup, 'name="perfspam_started"' ) );
		$this->assertSame( 1, substr_count( $markup, 'data-perfspam-form="tml_registration"' ) );
		$this->assertStringNotContainsString( 'data-perfspam-form="registration"', $markup );
		$this->assertLessThan( strpos( $markup, 'type="submit"' ), strpos( $markup, 'perfspam_token' ) );
	}

	public function test_with_registration_closed_its_form_has_none_of_our_fields() {
		ThemeMyLogin::register();
		$this->open( false );
		$markup = Perfspam_Fake_TML::render_register_form();

		$this->assertStringNotContainsString( 'perfspam', $markup );
		$this->assertStringNotContainsString( Honeypot::name(), $markup );
	}

	public function test_a_passing_registration_creates_the_user_and_writes_no_row() {
		$this->single_site_only();
		ThemeMyLogin::register();
		$fields  = $this->form();
		$user_id = $this->submit( $fields );

		$this->assertIsInt( $user_id );
		$this->assertSame( $fields['user_email'], get_userdata( $user_id )->user_email );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * Each reason refuses the account and writes one row, as tml_registration, with no password.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The reason expected.
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_registration_creates_no_user_and_writes_one_row( string $reason, array $changes, int $age ) {
		$this->single_site_only();
		ThemeMyLogin::register();
		if ( isset( $changes['HONEYPOT'] ) ) {
			$changes = array( Honeypot::name() => $changes['HONEYPOT'] );
		}
		$fields = $this->form( $changes, $age );
		$result = $this->submit( $fields );

		$this->assertWPError( $result );
		$this->assertSame( 'Your registration could not be sent. Please try again.', $result->get_error_message( Registration::ERROR ) );
		$this->assertFalse( get_user_by( 'email', $fields['user_email'] ) );
		$log = Log::query();
		$this->assertSame( 1, $log['total'] );
		$row = $log['rows'][0];
		$this->assertSame( 'tml_registration', $row['form'] );
		$this->assertSame( $reason, $row['reason'] );
		$this->assertSame(
			array(
				'user_login' => $fields['user_login'],
				'user_email' => $fields['user_email'],
			),
			$row['fields']
		);
		$this->assertStringNotContainsString( 'secret-never-stored', (string) wp_json_encode( $row ) );
	}

	public function test_an_allow_listed_email_passes() {
		$this->single_site_only();
		ThemeMyLogin::register();
		$fields = $this->form( array( 'perfspam_token' => '' ) );
		update_option( Settings::OPTION, array( 'allow_emails' => array( $fields['user_email'] ) ) );

		$this->assertIsInt( $this->submit( $fields ) );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_switched_off_nothing_is_checked_or_logged() {
		$this->single_site_only();
		update_option( Plugin::FORMS_OFF, array( 'tml_registration' ) );
		$fields = $this->form( array( 'perfspam_token' => '' ) );

		$this->assertIsInt( $this->submit( $fields ), 'Registration leaves a Theme My Login request alone.' );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_not_spam_creates_the_user_sends_the_new_user_email_and_marks_it_released() {
		$this->single_site_only();
		ThemeMyLogin::register();
		$fields = $this->form( array( 'perfspam_token' => '' ) );
		$this->submit( $fields );
		$id = (int) Log::query()['rows'][0]['id'];
		$this->as_admin_elsewhere();

		$this->assertTrue( Release::release( $id ) );
		$user = get_user_by( 'email', $fields['user_email'] );
		$this->assertInstanceOf( \WP_User::class, $user );
		$this->assertSame( $fields['user_login'], $user->user_login );
		$to = array_map(
			static fn( $mail ) => $mail['to'][0][0],
			tests_retrieve_phpmailer_instance()->mock_sent
		);
		$this->assertContains( $fields['user_email'], $to, "WordPress's new-user email went to the person." );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_not_spam_with_the_email_taken_returns_the_error_and_the_row_stays_held() {
		$this->single_site_only();
		ThemeMyLogin::register();
		$fields = $this->form( array( 'perfspam_token' => '' ) );
		$this->submit( $fields );
		$id = (int) Log::query()['rows'][0]['id'];
		self::factory()->user->create( array( 'user_email' => $fields['user_email'] ) );
		$this->as_admin_elsewhere();

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'email_exists', $result->get_error_code() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_not_spam_with_registration_closed_returns_the_error_and_the_row_stays_held() {
		$this->single_site_only();
		ThemeMyLogin::register();
		$this->submit( $this->form( array( 'perfspam_token' => '' ) ) );
		$id = (int) Log::query()['rows'][0]['id'];
		$this->open( false );
		$this->as_admin_elsewhere();

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'Registration is closed on this site.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_the_log_screen_names_the_form() {
		ThemeMyLogin::register();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'Theme My Login registration', LogTable::form_name( ThemeMyLogin::FORM ) );
	}

	/**
	 * Theme My Login sends a multisite's visitors to wp-signup.php, which Registration judges.
	 */
	private function single_site_only(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Theme My Login hands multisite registration to wp-signup.php.' );
		}
	}

	/**
	 * An administrator clicks Not spam, on a request that is not Theme My Login's.
	 */
	private function as_admin_elsewhere(): void {
		$_POST                     = array();
		Perfspam_Fake_TML::$action = '';
		reset_phpmailer_instance();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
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
	 * Theme My Login's registration fields as a browser sends them: a token issued $age seconds ago.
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
				'perfspam_token' => Token::issue( ThemeMyLogin::FORM, time() - $age ),
			),
			$changes
		);
	}

	/**
	 * Post the form to Theme My Login's register action.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return int|\WP_Error The new user's ID, or the errors.
	 */
	private function submit( array $fields ) {
		$_POST = wp_slash( $fields );
		return Perfspam_Fake_TML::handle_register();
	}
}
