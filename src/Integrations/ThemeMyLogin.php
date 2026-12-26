<?php
/**
 * Theme My Login: protect its registration form, judge each new account sent from it, block and
 * log what fails, and on Not spam create the account (SPEC §12.2 F9, §6 F4).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Verdict;
use WP_Error;

/**
 * Loaded by Plugin::boot() only when Theme My Login is active (checked against 7.3.1). Its
 * registration form fires core's register_form inside the form, and its handler ends in
 * register_new_user(), so core's registration_errors is where it is judged. A request sent from
 * its form is this class's, not Registration's: one judgement and one log row, as
 * "tml_registration". Its login and lost-password forms are not covered (SPEC §6).
 */
final class ThemeMyLogin {

	public const FORM = 'tml_registration';

	/**
	 * Theme My Login's name for its registration form and action.
	 */
	private const TML_FORM = 'register';

	/**
	 * Whether Theme My Login is rendering its registration form right now.
	 *
	 * @var bool
	 */
	private static bool $in_form = false;

	/**
	 * Whether Not spam is creating an account now: nothing judges that call.
	 *
	 * @var bool
	 */
	private static bool $delivering = false;

	/**
	 * Hook in. Each callback checks that registration is open, so it costs nothing else.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'tml_render_form', array( self::class, 'track_form' ) );
		// Before Registration::render (10), which then leaves the form to us.
		add_action( 'register_form', array( self::class, 'render' ), 5 );
		add_filter( 'registration_errors', array( self::class, 'judge' ), 1, 3 );
		Release::register( self::FORM, array( self::class, 'deliver' ) );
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
		return self::FORM === $form ? __( 'Theme My Login registration', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Note which Theme My Login form is about to render: register_form fires inside it.
	 *
	 * @param mixed $form Theme My Login's form name.
	 */
	public static function track_form( $form ): void {
		self::$in_form = self::TML_FORM === $form;
	}

	/**
	 * Whether register_form is firing inside Theme My Login's registration form, or on its
	 * registration page. Registration leaves both to this class, switched on or not.
	 */
	public static function in_its_form(): bool {
		return self::$in_form || self::is_request();
	}

	/**
	 * Whether this request is Theme My Login's registration (or our Not spam creating one), so
	 * Registration leaves it alone.
	 */
	public static function is_request(): bool {
		return self::$delivering || ( function_exists( 'tml_is_action' ) && tml_is_action( self::TML_FORM ) );
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside Theme My Login's form, once.
	 */
	public static function render(): void {
		if ( ! self::in_its_form() || ! Registration::is_open() ) {
			return;
		}
		echo Assets::protect( self::FORM ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in Assets and Honeypot.
	}

	/**
	 * Judge a registration sent from Theme My Login's form; add the error when it fails. Theme My
	 * Login shows the errors in its own error box and creates no user.
	 *
	 * @param mixed $errors     The errors so far.
	 * @param mixed $user_login The sanitized user name.
	 * @param mixed $user_email The email address.
	 * @return mixed The errors, with ours added on a block.
	 */
	public static function judge( $errors, $user_login = '', $user_email = '' ) {
		if ( self::$delivering || ! $errors instanceof WP_Error || is_multisite() || ! self::is_request() || ! Registration::is_open() ) {
			return $errors;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form with no nonce, as core's; the token is the check.
		$verdict = Verdict::judge( self::FORM, wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return $errors;
		}
		self::log( (string) $verdict['reason'], (string) $user_login, (string) $user_email );
		$errors->add( Registration::ERROR, esc_html__( 'Your registration could not be sent. Please try again.', 'performant-spam-protection' ) );
		return $errors;
	}

	/**
	 * Not spam: create the account through core's registration, which checks the name and email
	 * and sends WordPress's own new-user emails. No password was stored, so the person sets one
	 * through WordPress's link.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		if ( ! Registration::is_open() ) {
			return new WP_Error( 'perfspam_registration_closed', __( 'Registration is closed on this site.', 'performant-spam-protection' ) );
		}
		$fields           = (array) $row['fields'];
		self::$delivering = true;
		try {
			$user_id = register_new_user( (string) ( $fields['user_login'] ?? '' ), (string) ( $fields['user_email'] ?? '' ) );
		} finally {
			self::$delivering = false;
		}
		return is_wp_error( $user_id ) ? $user_id : true;
	}

	/**
	 * Store the attempt with its reason: the user name and email only, never a password.
	 *
	 * @param string $reason     Why it was blocked.
	 * @param string $user_login The user name.
	 * @param string $user_email The email address.
	 */
	private static function log( string $reason, string $user_login, string $user_email ): void {
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => '',
				'reason'   => $reason,
				'fields'   => array(
					'user_login' => $user_login,
					'user_email' => $user_email,
				),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
	}

	/**
	 * Forget the form being rendered, for the next request in the same process (tests, WP-CLI).
	 */
	public static function reset(): void {
		self::$in_form    = false;
		self::$delivering = false;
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
