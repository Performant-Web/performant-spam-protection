<?php
// phpcs:ignoreFile -- a test double of a third-party plugin, kept in its shape.
/**
 * A fake of the parts of Toolset Forms that Integrations\ToolsetForms uses. Toolset Forms is sold
 * under a licence and is not on WordPress.org, so it can't be installed in the dev stack and
 * ToolsetFormsTest runs against this instead (SPEC §12.9). Its forms are posts of type cred-form
 * and cred-user-form with their settings in _cred_form_settings; the [cred_form] and
 * [cred_user_form] shortcodes print them; a submission runs cred_form_validate with
 * array( $fields, $errors ) and the form data, saves nothing when an error comes back, and
 * otherwise saves the post or user and fires cred_save_data. CRED_FE_VERSION is not defined, so
 * the plugin itself still sees Toolset Forms as inactive.
 *
 * @package Performant\SpamProtection
 */

class Perfspam_Fake_Toolset_Forms {

	public static function register(): void {
		foreach ( array( 'cred-form', 'cred-user-form' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				register_post_type( $type, array( 'public' => false ) );
			}
		}
		add_shortcode( 'cred_form', array( self::class, 'shortcode' ) );
		add_shortcode( 'cred_user_form', array( self::class, 'shortcode' ) );
	}

	/**
	 * @param array<string, mixed> $settings form: type, user_role; post: post_type, post_status.
	 */
	public static function create_form( string $type, string $title, array $settings ): int {
		$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => $title, 'post_status' => 'private' ) );
		update_post_meta( $id, '_cred_form_settings', (object) $settings );
		return $id;
	}

	public static function shortcode( $attr ): string {
		return '<div class="cred-form-wrapper"><form id="cred_form_' . esc_attr( $attr['form'] ) . '" class="cred-form" method="post">'
			. '<input type="text" name="post_title"><button type="submit" name="form_submit_1">Submit</button></form></div>';
	}

	/**
	 * The submit: validate, then save the post or user and fire cred_save_data.
	 *
	 * @return array{errors: array<string, string>, saved: int}
	 */
	public static function submit( int $form_id ): array {
		$form     = get_post( $form_id );
		$settings = (array) get_post_meta( $form_id, '_cred_form_settings', true );
		$is_user  = 'cred-user-form' === $form->post_type;
		$data     = array( 'id' => $form_id, 'post_type' => $is_user ? 'user' : $settings['post']['post_type'], 'form_type' => $settings['form']['type'] );
		$values   = wp_unslash( $_POST );
		$fields   = array();
		foreach ( $values as $name => $value ) {
			$fields[ $name ] = array( 'value' => $value, 'name' => $name );
		}
		list( , $errors ) = apply_filters( 'cred_form_validate', array( $fields, array() ), $data );
		if ( $errors ) {
			return array( 'errors' => $errors, 'saved' => 0 );
		}
		if ( $is_user ) {
			$saved = wp_insert_user( array( 'user_login' => $values['user_login'], 'user_email' => $values['user_email'], 'user_pass' => $values['user_pass'] ) );
		} else {
			$saved = wp_insert_post( array( 'post_type' => $settings['post']['post_type'], 'post_status' => $settings['post']['post_status'], 'post_title' => $values['post_title'] ) );
		}
		do_action( 'cred_save_data', $saved, $data );
		return array( 'errors' => array(), 'saved' => (int) $saved );
	}
}
