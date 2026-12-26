<?php
/**
 * Toolset Forms: protect its new-post and new-user forms, block and log what fails, and deliver
 * one marked Not spam by saving the post or user the form would have saved (SPEC §12.2 F9, §6 F4).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Verdict;
use WP_Error;

/**
 * Loaded by Plugin::boot() only when Toolset Forms is active. Edit forms are not checked: they
 * change existing content and need a logged-in owner (as bbPress's edit forms, SPEC §6 F1, F5).
 * A submission that passes goes on unchanged and nothing is written (SPEC §8).
 */
final class ToolsetForms {

	public const FORM = 'toolset';

	/** Toolset Forms' post types: post forms and user forms. */
	private const POST_FORM = 'cred-form';
	private const USER_FORM = 'cred-user-form';

	/** Where Toolset Forms keeps a form's settings: form.type (new|edit) and post.post_type/post_status. */
	private const SETTINGS_META = '_cred_form_settings';

	/**
	 * Toolset Forms prints its forms through these shortcodes, so WordPress's own do_shortcode_tag
	 * filter reaches the form's HTML; cred_form_validate ($error_fields, $form_data) runs before it
	 * saves anything, and an error in the list it returns stops the save and is shown on the form.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'render' ), 10, 3 );
		add_filter( 'cred_form_validate', array( self::class, 'judge' ), 10, 2 );
		Release::register( self::FORM, array( self::class, 'deliver' ) );
	}

	/**
	 * Let the forms get a token.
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
		return self::FORM === $form ? __( 'Toolset Forms', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print our fields right after the opening <form> tag of a new-post or new-user form, so before
	 * its submit button; its normal and its AJAX submit both send the whole form.
	 *
	 * @param mixed $out  The shortcode's HTML.
	 * @param mixed $tag  The shortcode's name.
	 * @param mixed $attr Its attributes.
	 * @return mixed
	 */
	public static function render( $out, $tag, $attr ) {
		if ( ! in_array( $tag, array( 'cred_form', 'cred_user_form' ), true ) || ! is_string( $out ) ) {
			return $out;
		}
		$id = self::form_id( is_array( $attr ) ? ( $attr['form'] ?? '' ) : '' );
		$at = strpos( $out, '<form' );
		$at = false === $at ? false : strpos( $out, '>', $at );
		if ( 0 === $id || false === $at || 'new' !== self::setting( $id, 'form', 'type' ) ) {
			return $out;
		}
		return substr_replace( $out, Assets::protect( self::FORM . ':' . $id ), $at + 1, 0 );
	}

	/**
	 * Judge a new-post or new-user submission; on a fail, log it and add the form's error.
	 *
	 * @param mixed $error_fields Toolset Forms' list( $fields, $errors ).
	 * @param mixed $form_data    id, post_type and form_type of the form.
	 * @return mixed
	 */
	public static function judge( $error_fields, $form_data ) {
		$id = is_array( $form_data ) ? absint( $form_data['id'] ?? 0 ) : 0;
		if ( 0 === $id || 'edit' === ( $form_data['form_type'] ?? '' ) || 'new' !== self::setting( $id, 'form', 'type' ) ) {
			return $error_fields;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form, the token is the check; Verdict reads only its own fields.
		$post    = (array) wp_unslash( $_POST );
		$verdict = Verdict::judge( self::FORM . ':' . $id, $post );
		if ( $verdict['pass'] ) {
			return $error_fields;
		}
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => (string) $id,
				'reason'   => (string) $verdict['reason'],
				'fields'   => self::fields( $post ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		$error_fields       = is_array( $error_fields ) ? array_values( $error_fields ) + array( array(), array() ) : array( array(), array() );
		$errors             = (array) $error_fields[1];
		$errors['perfspam'] = __( 'Your message could not be sent. Please try again.', 'performant-spam-protection' );
		return array( $error_fields[0], $errors );
	}

	/**
	 * Not spam: save the post or the user the form would have saved, with the stored values, then
	 * fire Toolset Forms' cred_save_data so the site's own code runs as for a passing submission.
	 * Our judgement is on cred_form_validate, which this never runs (SPEC §6 F4). Files were not kept.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		$id   = absint( $row['form_ref'] ?? 0 );
		$form = $id ? get_post( $id ) : null;
		if ( ! $form || ! in_array( $form->post_type, array( self::POST_FORM, self::USER_FORM ), true ) || 'trash' === $form->post_status ) {
			return new WP_Error( 'perfspam_form_gone', __( 'The form this message was sent with no longer exists.', 'performant-spam-protection' ) );
		}
		$values = array_map( 'strval', array_filter( (array) $row['fields'], 'is_scalar' ) );
		$saved  = self::USER_FORM === $form->post_type ? self::save_user( $id, $values ) : self::save_post( $id, $values );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$form_data = array(
			'id'        => $id,
			'post_type' => self::USER_FORM === $form->post_type ? 'user' : self::setting( $id, 'post', 'post_type' ),
			'form_type' => 'new',
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Toolset Forms' own hook.
		do_action( 'cred_save_data', $saved, $form_data );
		return true;
	}

	/**
	 * Create the post with the type and status the form is set to give; Toolset's custom fields
	 * (wpcf-*) become its post meta.
	 *
	 * @param int                   $id     The form's ID.
	 * @param array<string, string> $values The stored values.
	 * @return int|WP_Error The new post's ID.
	 */
	private static function save_post( int $id, array $values ) {
		$type   = self::setting( $id, 'post', 'post_type' );
		$status = self::setting( $id, 'post', 'post_status' );
		$post   = array(
			'post_type'    => '' !== $type ? $type : 'post',
			'post_status'  => '' !== $status ? $status : 'pending',
			'post_title'   => $values['post_title'] ?? '',
			'post_content' => $values['post_content'] ?? '',
			'post_excerpt' => $values['post_excerpt'] ?? '',
			'meta_input'   => self::custom_fields( $values ),
		);
		return wp_insert_post( wp_slash( $post ), true );
	}

	/**
	 * Create the user with the form's role and without a password: WordPress's own new-user mail
	 * sends the link to set one, and the site's admin is told as for a passing registration.
	 *
	 * @param int                   $id     The form's ID.
	 * @param array<string, string> $values The stored values.
	 * @return int|WP_Error The new user's ID.
	 */
	private static function save_user( int $id, array $values ) {
		$role  = self::setting( $id, 'form', 'user_role' );
		$email = $values['user_email'] ?? '';
		$login = $values['user_login'] ?? '';
		$user  = array(
			'user_login'  => '' !== $login ? $login : $email,
			'user_email'  => $email,
			'user_url'    => $values['user_url'] ?? '',
			'first_name'  => $values['first_name'] ?? '',
			'last_name'   => $values['last_name'] ?? '',
			'nickname'    => $values['nickname'] ?? '',
			'description' => $values['description'] ?? '',
			'role'        => '' !== $role && get_role( $role ) ? $role : (string) get_option( 'default_role', 'subscriber' ),
			'meta_input'  => self::custom_fields( $values ),
		);
		// wp_insert_user() unslashes its fields and meta, as wp_create_user() expects; the
		// password is hashed as given, so it is added after slashing.
		$user              = wp_slash( $user );
		$user['user_pass'] = wp_generate_password( 24 );
		$user_id           = wp_insert_user( $user );
		if ( ! is_wp_error( $user_id ) ) {
			wp_new_user_notification( $user_id, null, 'both' );
		}
		return $user_id;
	}

	/**
	 * Toolset's custom fields among the stored values; no other name becomes meta, so a sender
	 * can't set meta the form doesn't have.
	 *
	 * @param array<string, string> $values The stored values.
	 * @return array<string, string>
	 */
	private static function custom_fields( array $values ): array {
		return array_filter( $values, static fn( $name ) => 0 === strpos( $name, 'wpcf-' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * The values to store, by Toolset's field name: no nonce, internal key, button, password or
	 * field of ours; for an upload, its file name only.
	 *
	 * @param array<mixed> $post The submitted values.
	 * @return array<string, mixed>
	 */
	private static function fields( array $post ): array {
		$kept = array();
		foreach ( $post as $name => $value ) {
			$name = (string) $name;
			if ( '_' === substr( $name, 0, 1 ) || preg_match( '/pass|nonce|form_submit|^perfspam_|^cred_/i', $name ) || Honeypot::name() === $name ) {
				continue;
			}
			$kept[ $name ] = is_array( $value ) ? implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : (string) $value;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read for the log only.
		foreach ( $_FILES as $name => $file ) {
			$names = is_array( $file ) ? array_filter( array_map( 'strval', (array) ( $file['name'] ?? array() ) ) ) : array();
			if ( $names ) {
				$kept[ (string) $name ] = implode( ', ', array_map( 'wp_basename', array_map( 'sanitize_file_name', $names ) ) );
			}
		}
		return $kept;
	}

	/**
	 * One value of a form's settings, as text; '' when it has none.
	 *
	 * @param int    $id      The form's ID.
	 * @param string $section form or post.
	 * @param string $key     The setting.
	 */
	private static function setting( int $id, string $section, string $key ): string {
		$settings = (array) get_post_meta( $id, self::SETTINGS_META, true );
		$section  = isset( $settings[ $section ] ) ? (array) $settings[ $section ] : array();
		return isset( $section[ $key ] ) && is_scalar( $section[ $key ] ) ? (string) $section[ $key ] : '';
	}

	/**
	 * A form's ID from the shortcode's form attribute: its ID, or its slug or title.
	 *
	 * @param mixed $form The attribute.
	 */
	private static function form_id( $form ): int {
		$form = is_scalar( $form ) ? trim( (string) $form ) : '';
		if ( '' === $form || ctype_digit( $form ) ) {
			return absint( $form );
		}
		$found = get_page_by_path( sanitize_title( $form ), OBJECT, array( self::POST_FORM, self::USER_FORM ) );
		return $found instanceof \WP_Post ? $found->ID : 0;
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
