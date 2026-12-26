<?php
/**
 * WordPress registration: protect wp-login.php?action=register and the multisite signup form,
 * judge each new account, block and log what fails (SPEC §6 F1, F2, F6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Verdict;
use WP_Error;

/**
 * Nothing renders or runs while registration is closed. A registration that passes goes on
 * unchanged and nothing is written (SPEC §8). One that fails is stored in the log with its
 * reason (never the password), and the form shows its usual error box (SPEC §5 Must never 1).
 */
final class Registration {

	public const FORM = 'registration';

	public const ERROR = 'perfspam_blocked';

	/**
	 * The wp-signup.php steps that send a new user's name and email.
	 */
	private const SIGNUP_STAGES = array( 'validate-user-signup', 'validate-blog-signup' );

	/**
	 * Whether this request's signup was already judged: wp-signup.php may validate it twice.
	 *
	 * @var bool
	 */
	private static bool $judged = false;

	/**
	 * The reason this request's signup was blocked, or null when it passed.
	 *
	 * @var string|null
	 */
	private static ?string $judged_reason = null;

	/**
	 * Hook in, from Plugin::boot(). Each callback checks that registration is open, so a closed
	 * site costs nothing beyond the hook.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'register_form', array( self::class, 'render' ) );
		add_action( 'signup_extra_fields', array( self::class, 'render' ) );
		add_action( 'signup_blogform', array( self::class, 'render_blog_step' ) );
		add_filter( 'registration_errors', array( self::class, 'judge_registration' ), 1, 3 );
		add_filter( 'wpmu_validate_user_signup', array( self::class, 'judge_signup' ), 1 );
	}

	/**
	 * Whether visitors can create an account here.
	 */
	public static function is_open(): bool {
		if ( is_multisite() ) {
			return in_array( get_site_option( 'registration' ), array( 'user', 'all' ), true );
		}
		return (bool) get_option( 'users_can_register' );
	}

	/**
	 * Let the registration form get a token.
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
		return self::FORM === $form ? __( 'Registration', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the registration <form>. On
	 * wp-login.php the script is printed by login_footer, which core hooks to wp_print_footer_scripts.
	 */
	public static function render(): void {
		if ( ! self::is_open() || ThemeMyLogin::in_its_form() ) {
			return;
		}
		echo Assets::protect( self::FORM ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in Assets and Honeypot.
	}

	/**
	 * A visitor signing up for a user and a site sends the user's details again with the site
	 * form, and that step is judged too, so it needs the fields as well.
	 */
	public static function render_blog_step(): void {
		if ( ! is_user_logged_in() ) {
			self::render();
		}
	}

	/**
	 * Judge a registration from wp-login.php; add the error when it fails.
	 *
	 * @param mixed $errors     The errors so far.
	 * @param mixed $user_login The sanitized user name.
	 * @param mixed $user_email The email address.
	 * @return mixed The errors, with ours added on a block.
	 */
	public static function judge_registration( $errors, $user_login = '', $user_email = '' ) {
		// Theme My Login's form is judged by ThemeMyLogin, or by nothing when it is switched off.
		if ( ! $errors instanceof WP_Error || is_multisite() || ! self::is_open() || ThemeMyLogin::is_request() ) {
			return $errors;
		}
		$reason = self::failure( (string) $user_login, (string) $user_email );
		if ( null !== $reason ) {
			$errors->add( self::ERROR, self::message() );
		}
		return $errors;
	}

	/**
	 * Judge a signup from the multisite wp-signup.php; add the error when it fails. The same filter
	 * runs when an administrator adds a user, so only the public signup steps are judged.
	 *
	 * @param mixed $result The validation result: user_name, user_email, errors.
	 * @return mixed The result, with our error added on a block.
	 */
	public static function judge_signup( $result ) {
		if ( ! is_array( $result ) || ! ( $result['errors'] ?? null ) instanceof WP_Error || ! self::is_signup_request() ) {
			return $result;
		}
		$reason = self::failure( (string) ( $result['user_name'] ?? '' ), (string) ( $result['user_email'] ?? '' ) );
		if ( null !== $reason ) {
			$result['errors']->add( self::ERROR, self::message() );
			// wp-signup.php shows only the field errors and "generic", so the visitor sees it there.
			$result['errors']->add( 'generic', self::message() );
		}
		return $result;
	}

	/**
	 * Whether this is a visitor's signup on wp-signup.php, with signups open.
	 */
	private static function is_signup_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only to tell the form apart; wp-signup.php checks its own nonce.
		$stage = isset( $_POST['stage'] ) ? sanitize_key( wp_unslash( (string) $_POST['stage'] ) ) : '';
		return is_multisite() && ! is_admin() && in_array( $stage, self::SIGNUP_STAGES, true ) && self::is_open();
	}

	/**
	 * Run the checks once per request and log a failure. Null when it passes.
	 *
	 * @param string $user_login The user name.
	 * @param string $user_email The email address.
	 * @return string|null The reason it was blocked.
	 */
	private static function failure( string $user_login, string $user_email ): ?string {
		if ( self::$judged ) {
			return self::$judged_reason;
		}
		self::$judged = true;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form; the token is the check.
		$verdict = Verdict::judge( self::FORM, wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return null;
		}
		self::$judged_reason = (string) $verdict['reason'];
		self::log( self::$judged_reason, $user_login, $user_email );
		return self::$judged_reason;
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
	 * What the visitor sees on a block: it doesn't say why (provisional, issue #9).
	 */
	private static function message(): string {
		return esc_html__( 'Your registration could not be sent. Please try again.', 'performant-spam-protection' );
	}

	/**
	 * Forget this request's verdict, for the next request in the same process (tests, WP-CLI).
	 */
	public static function reset(): void {
		self::$judged        = false;
		self::$judged_reason = null;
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
