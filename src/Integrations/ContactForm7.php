<?php
/**
 * Contact Form 7: protect every form, block and log what fails, and deliver one marked Not spam
 * through Contact Form 7's own mail (SPEC §6 F1, F4).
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
 * Loaded by Plugin::boot() only when Contact Form 7 is active. A submission that passes goes on
 * unchanged and nothing is written (SPEC §8). One that fails is marked spam, so Contact Form 7
 * sends no mail and shows the form's own spam message, and it is stored in the log with its
 * reason (SPEC §5 Must never 1). Uploaded files are not kept: the log has each file's name only.
 */
final class ContactForm7 {

	public const FORM = 'cf7';

	/**
	 * Hook in. Hooks checked against Contact Form 7 6.2: wpcf7_form_elements (the form's inner
	 * HTML) and wpcf7_spam ($spam, WPCF7_Submission), applied in WPCF7_Submission::spam().
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_filter( 'wpcf7_form_elements', array( self::class, 'render' ) );
		add_filter( 'wpcf7_spam', array( self::class, 'judge' ), 9, 2 );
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
		return self::FORM === $form ? __( 'Contact Form 7', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Add the honeypot, the hidden fields and the marker inside the form, so Contact Form 7's own
	 * JavaScript submit sends them.
	 *
	 * @param mixed $html The form's inner HTML.
	 * @return mixed The HTML with our fields added.
	 */
	public static function render( $html ) {
		$form = wpcf7_get_current_contact_form();
		if ( ! $form instanceof \WPCF7_ContactForm || ! is_string( $html ) ) {
			return $html;
		}
		return $html . Assets::protect( self::FORM . ':' . $form->id() );
	}

	/**
	 * Judge a submission; mark it spam and log it when it fails.
	 *
	 * @param mixed $spam       Contact Form 7's verdict so far.
	 * @param mixed $submission The submission.
	 * @return mixed The verdict, unchanged on a pass; true on a block.
	 */
	public static function judge( $spam, $submission = null ) {
		if ( ! $submission instanceof \WPCF7_Submission ) {
			return $spam;
		}
		$form = $submission->get_contact_form();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form; the token is the check.
		$verdict = Verdict::judge( self::FORM . ':' . $form->id(), wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return $spam;
		}
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => (string) $form->id(),
				'reason'   => (string) $verdict['reason'],
				'fields'   => self::fields( $form, (array) $submission->get_posted_data() ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		return true;
	}

	/**
	 * Not spam: send the stored values through Contact Form 7's own submission, with every spam
	 * check off for this one call, so its Mail, Mail (2) and anything listening (e.g. Flamingo)
	 * act as on a normal send (SPEC §6 F4). Files were not kept, so they are not attached.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		$form = wpcf7_contact_form( (int) $row['form_ref'] );
		if ( ! $form instanceof \WPCF7_ContactForm ) {
			return new WP_Error( 'perfspam_form_gone', __( 'The form this message was sent with no longer exists.', 'performant-spam-protection' ) );
		}
		if ( null !== \WPCF7_Submission::get_instance() ) {
			return new WP_Error( 'perfspam_cf7_busy', __( 'Contact Form 7 has already handled a message in this request. Please try again.', 'performant-spam-protection' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- saved to put back; the release route checked the admin's capability and nonce.
		$saved = array( $_POST, $_FILES, $_SERVER );

		$_POST  = wp_slash( array_diff_key( (array) $row['fields'], array_flip( self::file_fields( $form ) ) ) );
		$_FILES = array();
		// The visitor's address and browser, for Contact Form 7's [_remote_ip] and [_user_agent].
		$_SERVER['REMOTE_ADDR']     = (string) $row['ip'];
		$_SERVER['HTTP_USER_AGENT'] = (string) $row['ua_short'];
		$user_id                    = get_current_user_id();
		wp_set_current_user( 0 );
		add_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX );
		try {
			$result = $form->submit();
		} finally {
			remove_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX );
			wp_set_current_user( $user_id );
			list( $_POST, $_FILES, $_SERVER ) = $saved;
			self::forget_submission();
		}
		if ( 'mail_sent' === ( $result['status'] ?? '' ) ) {
			return true;
		}
		$message = wp_strip_all_tags( (string) ( $result['message'] ?? '' ) );
		return new WP_Error( 'perfspam_cf7_failed', '' !== $message ? $message : __( 'Contact Form 7 could not send the message.', 'performant-spam-protection' ) );
	}

	/**
	 * Clear the submission our delivery made. Contact Form 7 keeps one submission per request, and
	 * the log screen's bulk Not spam delivers several rows in one request.
	 */
	private static function forget_submission(): void {
		if ( ! property_exists( \WPCF7_Submission::class, 'instance' ) ) {
			return;
		}
		$instance = new \ReflectionProperty( \WPCF7_Submission::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}

	/**
	 * The values of the form's own fields: no internals, none of ours, no passwords, and a file
	 * field's original file name instead of the file.
	 *
	 * @param \WPCF7_ContactForm   $form   The form.
	 * @param array<string, mixed> $posted Contact Form 7's posted data.
	 * @return array<string, mixed>
	 */
	private static function fields( \WPCF7_ContactForm $form, array $posted ): array {
		$fields = array();
		foreach ( $form->scan_form_tags( array( 'feature' => 'name-attr' ) ) as $tag ) {
			$name = (string) $tag->name;
			if ( '' === $name || 'password' === $tag->basetype || isset( $fields[ $name ] ) ) {
				continue;
			}
			if ( 'file' === $tag->basetype ) {
				$fields[ $name ] = self::file_name( $name );
			} elseif ( array_key_exists( $name, $posted ) ) {
				$fields[ $name ] = $posted[ $name ];
			}
		}
		return $fields;
	}

	/**
	 * The names of the form's file fields.
	 *
	 * @param \WPCF7_ContactForm $form The form.
	 * @return list<string>
	 */
	private static function file_fields( \WPCF7_ContactForm $form ): array {
		$names = array();
		foreach ( $form->scan_form_tags( array( 'basetype' => 'file' ) ) as $tag ) {
			$names[] = (string) $tag->name;
		}
		return $names;
	}

	/**
	 * The original name of an uploaded file (or names, comma separated), as plain text.
	 *
	 * @param string $field The file field's name.
	 */
	private static function file_name( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below; the token is the check.
		$names = isset( $_FILES[ $field ]['name'] ) ? wp_unslash( $_FILES[ $field ]['name'] ) : '';
		return implode( ', ', array_map( 'sanitize_text_field', array_filter( (array) $names, 'is_string' ) ) );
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
