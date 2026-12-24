<?php
/**
 * WPForms Lite: protect every form, block and log what fails, and deliver one marked Not spam
 * through WPForms' own notifications (SPEC §6 F1, F4).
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
 * Loaded by Plugin::boot() only when WPForms is active. A submission that passes goes on unchanged
 * and nothing is written (SPEC §8). One that fails gets a form-level error, so WPForms saves no
 * entry and sends no notification, and it is stored in the log with its reason (SPEC §5 Must
 * never 1). WPForms Lite stores no entries, so Not spam sends the notifications only.
 */
final class WPForms {

	public const FORM = 'wpforms';

	/**
	 * Hooks checked against WPForms Lite 2.0.5: wpforms_display_submit_before ($form_data), fired
	 * inside the <form> just before the submit button; wpforms_process ($fields, $entry,
	 * $form_data), fired in WPForms_Process::process() once the fields are validated and formatted,
	 * before its last error check, the entry save and the notifications.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'wpforms_display_submit_before', array( self::class, 'render' ) );
		add_action( 'wpforms_process', array( self::class, 'judge' ), 10, 3 );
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
		return self::FORM === $form ? __( 'WPForms', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the form, so both WPForms' normal
	 * and its AJAX submit send them.
	 *
	 * @param mixed $form_data The form's data and settings.
	 */
	public static function render( $form_data ): void {
		$id = absint( is_array( $form_data ) ? ( $form_data['id'] ?? 0 ) : 0 );
		if ( $id ) {
			echo Assets::protect( self::FORM . ':' . $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assets::protect() escapes its markup.
		}
	}

	/**
	 * Judge a submission; on a fail, log it and give WPForms a form-level error so it stops there.
	 * A submission WPForms has already refused (a required field, its own anti-spam) is left to it.
	 *
	 * @param mixed $fields    WPForms' formatted fields.
	 * @param mixed $entry     The raw submission.
	 * @param mixed $form_data The form's data and settings.
	 */
	public static function judge( $fields, $entry, $form_data ): void {
		$process = wpforms()->obj( 'process' );
		$id      = absint( is_array( $form_data ) ? ( $form_data['id'] ?? 0 ) : 0 );
		if ( ! $id || ! $process instanceof \WPForms_Process || ! empty( $process->errors[ $id ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form; the token is the check.
		$verdict = Verdict::judge( self::FORM . ':' . $id, wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return;
		}
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => (string) $id,
				'reason'   => (string) $verdict['reason'],
				'fields'   => self::fields( (array) $fields ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		$process->errors[ $id ]['header'] = esc_html__( 'Your message could not be sent. Please try again.', 'performant-spam-protection' );
	}

	/**
	 * Not spam: send the form's notifications through WPForms' own sender with the stored fields,
	 * as a passing submission would (SPEC §6 F4). WPForms Lite keeps no entries, so nothing else is
	 * stored. Files were not kept, so they are not attached.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		$forms     = wpforms()->obj( 'form' );
		$process   = wpforms()->obj( 'process' );
		$form_data = $forms instanceof \WPForms_Form_Handler ? $forms->get( (int) $row['form_ref'], array( 'content_only' => true ) ) : null;
		if ( ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return new WP_Error( 'perfspam_form_gone', __( 'The form this message was sent with no longer exists.', 'performant-spam-protection' ) );
		}
		if ( ! $process instanceof \WPForms_Process ) {
			return new WP_Error( 'perfspam_wpforms_failed', __( 'WPForms could not send the notification.', 'performant-spam-protection' ) );
		}
		$sent   = 0;
		$failed = false;
		$count  = static function ( $args ) use ( &$sent ) {
			++$sent;
			return $args;
		};
		$fail   = static function () use ( &$failed ) {
			$failed = true;
		};
		add_filter( 'wp_mail', $count, PHP_INT_MAX );
		add_action( 'wp_mail_failed', $fail );
		// Send now, not through WPForms' "Optimize Email Sending" queue, so we know it was handed over.
		add_filter( 'wpforms_tasks_entry_emails_trigger_send_same_process', '__return_true', PHP_INT_MAX );
		try {
			$process->entry_email( self::stored_fields( (array) $row['fields'] ), array(), $form_data, 0, 'entry' );
		} finally {
			remove_filter( 'wpforms_tasks_entry_emails_trigger_send_same_process', '__return_true', PHP_INT_MAX );
			remove_action( 'wp_mail_failed', $fail );
			remove_filter( 'wp_mail', $count, PHP_INT_MAX );
		}
		if ( $sent > 0 && ! $failed ) {
			return true;
		}
		return new WP_Error( 'perfspam_wpforms_failed', __( 'WPForms could not send the notification. Check that the form has a notification turned on.', 'performant-spam-protection' ) );
	}

	/**
	 * The formatted fields to store: per field its id, label, type and value; no password fields.
	 *
	 * @param array<mixed> $fields WPForms' formatted fields, by field ID.
	 * @return array<int|string, array<string, mixed>>
	 */
	private static function fields( array $fields ): array {
		$kept = array();
		foreach ( $fields as $key => $field ) {
			if ( ! is_array( $field ) || 'password' === ( $field['type'] ?? '' ) ) {
				continue;
			}
			$kept[ $key ] = array(
				'id'    => $field['id'] ?? $key,
				'name'  => (string) ( $field['name'] ?? '' ),
				'type'  => (string) ( $field['type'] ?? '' ),
				'value' => self::value( $field ),
			);
		}
		return $kept;
	}

	/**
	 * A field's value as text; for an upload, the file names only, never the file.
	 *
	 * @param array<string, mixed> $field A formatted field.
	 */
	private static function value( array $field ): string {
		$value = is_scalar( $field['value'] ?? null ) ? (string) $field['value'] : '';
		if ( 'file-upload' !== ( $field['type'] ?? '' ) ) {
			return $value;
		}
		$names = array_map( 'wp_basename', array_filter( array_map( 'trim', explode( "\n", $value ) ) ) );
		return implode( ', ', $names );
	}

	/**
	 * The stored fields back in WPForms' shape, for its notification and smart tags.
	 *
	 * @param array<mixed> $stored The log row's fields.
	 * @return array<int|string, array<string, mixed>>
	 */
	private static function stored_fields( array $stored ): array {
		$fields = array();
		foreach ( $stored as $key => $field ) {
			if ( is_array( $field ) ) {
				$field['value_raw'] = $field['value'] ?? '';
				$fields[ $key ]     = $field;
			}
		}
		return $fields;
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
