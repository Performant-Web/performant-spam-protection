<?php
// phpcs:ignoreFile -- a test double of a third-party plugin, kept in its shape.
/**
 * A fake of the parts of Theme My Login 7.3.1 that Integrations\ThemeMyLogin uses. Theme My Login
 * could not be installed in the dev stack (wordpress.org's API said it could not be found, issue
 * #109), so ThemeMyLoginTest runs against this instead (SPEC §12.9). It follows its source:
 * Theme_My_Login_Form::render() fires tml_render_form, then the 'register_form' action field
 * (priority 25) before the submit button (35), buffered by tml_buffer_action_hook();
 * tml_registration_handler() calls register_new_user() with the posted name and email.
 * THEME_MY_LOGIN_VERSION is not defined, so the plugin itself still sees it as inactive.
 *
 * @package Performant\SpamProtection
 */

final class Perfspam_Fake_TML {
	/** The TML action this request is for, as $wp->query_vars['action'] would give it. */
	public static string $action = '';

	/** Render the registration form as Theme_My_Login_Form::render() does. */
	public static function render_register_form(): string {
		do_action( 'tml_render_form', 'register', null );
		ob_start();
		do_action( 'register_form' );
		$action_field = ob_get_clean();
		return '<form name="register" action="/register/" method="post">'
			. '<input name="user_login"><input name="user_email">'
			. $action_field
			. '<input type="submit" name="submit" value="Register"></form>';
	}

	/** Handle a POST to the register action as tml_registration_handler() does. */
	public static function handle_register() {
		self::$action = 'register';
		return register_new_user( (string) ( $_POST['user_login'] ?? '' ), (string) ( $_POST['user_email'] ?? '' ) );
	}
}

function tml_is_action( $action = '' ) {
	if ( '' === Perfspam_Fake_TML::$action ) {
		return false;
	}
	return '' === $action || $action === Perfspam_Fake_TML::$action;
}
