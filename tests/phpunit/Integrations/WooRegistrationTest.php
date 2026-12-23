<?php
/**
 * WooCommerce registration: the My Account form is protected, and a registration that fails a
 * check is logged and refused (SPEC §6 F1). Needs WooCommerce, on by default in .dev.env; only the
 * "no hooks without WooCommerce" case runs without it.
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\WooRegistration;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Token;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Integrations\WooRegistration.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hooks, fired as it does.
 */
class WooRegistrationTest extends WP_UnitTestCase {

	/**
	 * Whether this test called WooRegistration::register() itself (Plugin::boot() had not).
	 *
	 * @var bool
	 */
	private bool $registered_here = false;

	public function set_up() {
		parent::set_up();
		Log::install();
		wp_set_current_user( 0 );
		update_option( 'woocommerce_enable_myaccount_registration', 'yes' );
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = str_repeat( 'Agent ', 40 );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_POST = array();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		if ( $this->registered_here ) {
			// Hooks this test added, so none leak into later tests whatever the test case restores.
			remove_filter( 'perfspam_forms', array( WooRegistration::class, 'add_form' ) );
			remove_filter( 'perfspam_form_name', array( WooRegistration::class, 'name_form' ), 10 );
			remove_action( 'woocommerce_register_form', array( WooRegistration::class, 'render' ) );
			remove_filter( 'woocommerce_process_registration_errors', array( WooRegistration::class, 'judge' ), 1 );
			$this->registered_here = false;
		}
		parent::tear_down();
	}

	/**
	 * The My Account form's fields as a visitor's browser sends them: a token issued $age seconds ago.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function form( array $changes = array(), int $age = 10 ): array {
		$login = 'ada' . strtolower( wp_generate_password( 6, false ) );
		return array_merge(
			array(
				'username'       => $login,
				'email'          => $login . '@example.com',
				'password'       => 'secret-never-stored',
				'register'       => 'Register',
				Honeypot::name() => '',
				'perfspam_token' => Token::issue( WooRegistration::FORM, time() - $age ),
			),
			$changes
		);
	}

	/**
	 * Send the form as WC_Form_Handler::process_registration() does, without its redirect.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return int|WP_Error The new customer's ID, or the errors.
	 */
	private function register( array $fields ) {
		$_POST  = wp_slash( $fields );
		$errors = apply_filters( 'woocommerce_process_registration_errors', new WP_Error(), $fields['username'], $fields['password'], $fields['email'] );
		if ( $errors->has_errors() ) {
			return $errors;
		}
		return wc_create_new_customer( $fields['email'], $fields['username'], $fields['password'] );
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

	public function test_boot_hooks_the_integration_in_when_woocommerce_is_active() {
		$this->woocommerce_only();

		$this->assertSame( 1, has_filter( 'woocommerce_process_registration_errors', array( WooRegistration::class, 'judge' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_register_form', array( WooRegistration::class, 'render' ) ) );
		$this->assertContains( 'woo_registration', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_my_account_form_has_the_honeypot_both_hidden_fields_and_the_marker() {
		$this->woocommerce_only();

		$markup = $this->rendered();

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $markup );
		$this->assertStringContainsString( 'name="perfspam_token"', $markup );
		$this->assertStringContainsString( 'name="perfspam_started"', $markup );
		$this->assertStringContainsString( 'data-perfspam-form="woo_registration"', $markup );
		$this->assertContains( 'woo_registration', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_with_my_account_registration_off_nothing_renders_and_nothing_is_judged() {
		$this->woocommerce_only();
		update_option( 'woocommerce_enable_myaccount_registration', 'no' );

		// WooCommerce prints its own privacy text on this hook; none of ours is there.
		$this->assertStringNotContainsString( 'perfspam', $this->rendered() );
		$_POST  = array( 'perfspam_token' => '' );
		$errors = apply_filters( 'woocommerce_process_registration_errors', new WP_Error(), 'bob', 'pass', 'bob@example.com' );
		$this->assertFalse( $errors->has_errors() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_a_passing_registration_creates_the_customer_and_writes_no_row() {
		$this->woocommerce_only();
		$fields = $this->form( array(), 4 );

		$result = $this->register( $fields );

		$this->assertIsInt( $result );
		$this->assertContains( 'customer', get_userdata( $result )->roles );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A registration that fails gets our error, creates no customer, and is stored with its reason.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_registration_is_refused_and_logged_without_the_password( string $reason, array $changes, int $age ) {
		$this->woocommerce_only();
		if ( isset( $changes['HONEYPOT'] ) ) {
			$changes = array( Honeypot::name() => $changes['HONEYPOT'] );
		}
		$fields = $this->form( $changes, $age );

		$result = $this->register( $fields );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( WooRegistration::ERROR ), $result->get_error_codes() );
		$this->assertSame( 'Your registration could not be sent. Please try again.', $result->get_error_message( WooRegistration::ERROR ) );
		$this->assertFalse( get_user_by( 'email', $fields['email'] ) );
		$log = Log::query();
		$this->assertSame( 1, $log['total'] );
		$row = $log['rows'][0];
		$this->assertSame( $reason, $row['reason'] );
		$this->assertSame( 'woo_registration', $row['form'] );
		$this->assertSame( '', $row['form_ref'] );
		$this->assertSame( '203.0.113.7', $row['ip'] );
		$this->assertSame( 100, mb_strlen( $row['ua_short'] ) );
		$this->assertSame(
			array(
				'user_login' => $fields['username'],
				'user_email' => $fields['email'],
			),
			$row['fields']
		);
		$this->assertStringNotContainsString( 'secret-never-stored', (string) wp_json_encode( $row ) );
	}

	public function test_a_form_without_a_user_name_logs_the_email_only() {
		$this->woocommerce_only();

		$this->register( $this->form( array( 'username' => '' ), 1 ) );

		$this->assertSame( array( 'user_email' => $this->last_email() ), Log::query()['rows'][0]['fields'] );
	}

	public function test_without_woocommerce_no_hooks_are_added() {
		if ( class_exists( 'WooCommerce', false ) ) {
			$this->markTestSkipped( 'WooCommerce is loaded on this stack.' );
		}

		$this->assertFalse( has_action( 'woocommerce_register_form' ) );
		$this->assertFalse( has_filter( 'woocommerce_process_registration_errors' ) );
		$this->assertNotContains( 'woo_registration', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_log_screen_names_the_form() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		// Plugin::boot() adds this name only when WooCommerce is active; tear_down() removes it otherwise.
		if ( ! class_exists( 'WooCommerce', false ) ) {
			WooRegistration::register();
			$this->registered_here = true;
		}

		$this->assertSame( 'WooCommerce registration', LogTable::form_name( WooRegistration::FORM ) );
	}

	/**
	 * What woocommerce_register_form prints.
	 */
	private function rendered(): string {
		ob_start();
		do_action( 'woocommerce_register_form' );
		return (string) ob_get_clean();
	}

	/**
	 * The email of the last form sent.
	 */
	private function last_email(): string {
		return (string) wp_unslash( $_POST['email'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a test's own fixture.
	}

	private function woocommerce_only(): void {
		if ( ! class_exists( 'WooCommerce', false ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded: run bin/dev up WOOCOMMERCE=on.' );
		}
	}
}
