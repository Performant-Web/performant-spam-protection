<?php
/**
 * WooCommerce registration: protect the My Account registration form, judge each new customer,
 * block and log what fails (SPEC §6 F1, Decisions 3 and 8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Verdict;
use WP_Error;

/**
 * Loaded by Plugin::boot() only when WooCommerce is active. Only the My Account form is covered:
 * checkout's create-account fields are not (SPEC §6). Nothing renders or runs while My Account
 * registration is off. A registration that passes goes on unchanged and nothing is written
 * (SPEC §8); one that fails is stored in the log with its reason (never the password), and
 * WooCommerce shows its usual error notice (SPEC §5 Must never 1).
 */
final class WooRegistration {

	public const FORM = 'woo_registration';

	public const ERROR = 'perfspam_blocked';

	/**
	 * Hook in. Each callback checks that My Account registration is on, so it costs nothing else.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'woocommerce_register_form', array( self::class, 'render' ) );
		add_filter( 'woocommerce_process_registration_errors', array( self::class, 'judge' ), 1, 4 );
	}

	/**
	 * Whether "Allow customers to create an account on the My account page" is on.
	 */
	public static function is_open(): bool {
		return 'yes' === get_option( 'woocommerce_enable_myaccount_registration' );
	}

	/**
	 * Let the form get a token.
	 *
	 * @param mixed $slugs Integration slugs.
	 * @return array<mixed>
	 */
	public static function add_form( $slugs ): array {
		$slugs   = (array) $slugs;
		$slugs[] = self::FORM;
		return $slugs;
	}

	/**
	 * The name in the log's Form column and filter.
	 *
	 * @param mixed $name The name so far.
	 * @param mixed $form Integration slug.
	 */
	public static function name_form( $name, $form ): string {
		return self::FORM === $form ? __( 'WooCommerce registration', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the registration <form>.
	 */
	public static function render(): void {
		if ( ! self::is_open() ) {
			return;
		}
		echo Assets::protect( self::FORM ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in Assets and Honeypot.
	}

	/**
	 * Judge a registration from the My Account form; add our error when it fails. WooCommerce
	 * shows each error as a notice and creates no customer.
	 *
	 * @param mixed $errors   The errors so far.
	 * @param mixed $username The user name, empty when WooCommerce generates it.
	 * @param mixed $password The password: never stored.
	 * @param mixed $email    The email address.
	 * @return mixed The errors, with ours added on a block.
	 */
	public static function judge( $errors, $username = '', $password = '', $email = '' ) {
		unset( $password );
		if ( ! $errors instanceof WP_Error || ! self::is_open() ) {
			return $errors;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked its nonce before this filter; the token is our check.
		$verdict = Verdict::judge( self::FORM, wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return $errors;
		}
		self::log( (string) $verdict['reason'], (string) $username, (string) $email );
		$errors->add( self::ERROR, esc_html__( 'Your registration could not be sent. Please try again.', 'performant-spam-protection' ) );
		return $errors;
	}

	/**
	 * Store the attempt with its reason: the user name (when the form has one) and email only.
	 *
	 * @param string $reason   Why it was blocked.
	 * @param string $username The user name.
	 * @param string $email    The email address.
	 */
	private static function log( string $reason, string $username, string $email ): void {
		$fields = '' === $username ? array() : array( 'user_login' => $username );
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => '',
				'reason'   => $reason,
				'fields'   => $fields + array( 'user_email' => $email ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
	}

	/**
	 * A request header or server value, as plain text.
	 *
	 * @param string $key E.g. REMOTE_ADDR.
	 */
	private static function server( string $key ): string {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';
	}
}
