<?php
/**
 * Caldera Forms: protect every form, block and log what fails, and deliver one marked Not spam
 * through Caldera Forms' own entry saving and mailer (SPEC §12.2 F9, §6 F4).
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
 * Loaded by Plugin::boot() only when Caldera Forms is active. A submission that passes goes on
 * unchanged and nothing is written (SPEC §8). One that fails is stored in the log with its reason
 * and Caldera Forms stops it with its own error, before it saves an entry or sends mail.
 */
final class CalderaForms {

	public const FORM = 'caldera';

	/**
	 * Field types whose value is an uploaded file: the log keeps the file name only.
	 */
	private const FILE_TYPES = array( 'file', 'advanced_file', 'cf2_file' );

	/**
	 * Field types that hold no value of the visitor's, or one we must never store.
	 */
	private const SKIPPED_TYPES = array( 'password', 'button', 'html', 'section_break', 'summary', 'recaptcha' );

	/**
	 * The error for the submission being processed, set by judge() and handed to Caldera Forms
	 * by stop(); null while it passes.
	 *
	 * @var string|null
	 */
	private static ?string $error = null;

	/**
	 * Hooks checked against Caldera Forms 1.9.7 (classes/core.php): caldera_forms_render_form
	 * ($out, $form) filters the whole form's HTML; caldera_forms_submit_start ($form, $process_id)
	 * fires in process_submission() for the normal and the AJAX submit, before any field is read;
	 * caldera_forms_submit_transient_setup ($transdata) comes right after, and a transdata with
	 * "error" and "note" sends the visitor back with that note before any processor, entry or mail
	 * runs, as Caldera Forms itself does for "Permission denied".
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_filter( 'caldera_forms_render_form', array( self::class, 'render' ), 10, 2 );
		add_action( 'caldera_forms_submit_start', array( self::class, 'judge' ), 10, 1 );
		add_filter( 'caldera_forms_submit_transient_setup', array( self::class, 'stop' ), 10, 1 );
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
		return self::FORM === $form ? __( 'Caldera Forms', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the form, right after Caldera
	 * Forms' own hidden form-ID field, so before every field and the submit button; both the
	 * normal and the AJAX submit (which serialises the whole form) send them.
	 *
	 * @param mixed $out  The form's HTML.
	 * @param mixed $form The form's config.
	 * @return mixed The HTML, with our fields.
	 */
	public static function render( $out, $form ) {
		$id = self::form_id( $form );
		if ( '' === $id || ! is_string( $out ) ) {
			return $out;
		}
		$at = strpos( $out, 'name="_cf_frm_id"' );
		$at = false === $at ? false : strpos( $out, '>', $at );
		if ( false === $at ) {
			return $out;
		}
		return substr_replace( $out, Assets::protect( self::FORM . ':' . $id ), $at + 1, 0 );
	}

	/**
	 * Judge a submission; on a fail, log it and keep the error for stop().
	 *
	 * @param mixed $form The form's config.
	 */
	public static function judge( $form ): void {
		self::$error = null;
		$id          = self::form_id( $form );
		if ( '' === $id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form, the token is the check; Verdict reads only its own fields.
		$post    = (array) wp_unslash( $_POST );
		$verdict = Verdict::judge( self::FORM . ':' . $id, $post );
		if ( $verdict['pass'] ) {
			return;
		}
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => $id,
				'reason'   => (string) $verdict['reason'],
				'fields'   => self::fields( (array) $form['fields'], $post ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		self::$error = __( 'Your message could not be sent. Please try again.', 'performant-spam-protection' );
	}

	/**
	 * Hand a failed submission's error to Caldera Forms, which then shows it and stops.
	 *
	 * @param mixed $transdata Caldera Forms' data for this submission.
	 * @return mixed
	 */
	public static function stop( $transdata ) {
		if ( null === self::$error || ! is_array( $transdata ) ) {
			return $transdata;
		}
		$transdata['error'] = true;
		$transdata['note']  = esc_html( self::$error );
		self::$error        = null;
		return $transdata;
	}

	/**
	 * Not spam: save the entry and run the form's mailer through Caldera Forms with the stored
	 * values. Neither runs the submit hooks, so our judgement is off by construction (SPEC §6 F4).
	 * Files were not kept.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		$form = \Caldera_Forms_Forms::get_form( (string) $row['form_ref'] );
		if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
			return new WP_Error( 'perfspam_form_gone', __( 'The form this message was sent with no longer exists.', 'performant-spam-protection' ) );
		}
		$values = self::stored_values( $row, (array) $form['fields'] );
		$entry  = \Caldera_Forms_Save_Final::create_entry( $form, $values );
		if ( ! $entry || ! ( is_int( $entry ) || is_string( $entry ) ) ) {
			return new WP_Error( 'perfspam_caldera_failed', __( 'Caldera Forms could not store the entry. Check that the form still has its fields.', 'performant-spam-protection' ) );
		}
		\Caldera_Forms_Save_Final::do_mailer( $form, $entry, $values );
		return true;
	}

	/**
	 * The values to store, keyed by field slug: its id, label, type and value; no password
	 * fields, and for an upload the file names only.
	 *
	 * @param array<mixed> $fields The form's fields, by field ID.
	 * @param array<mixed> $post   The submitted values.
	 * @return array<string, array<string, mixed>>
	 */
	private static function fields( array $fields, array $post ): array {
		$kept = array();
		foreach ( $fields as $field_id => $field ) {
			$type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
			if ( ! is_array( $field ) || in_array( $type, self::SKIPPED_TYPES, true ) ) {
				continue;
			}
			$value = $post[ $field_id ] ?? '';
			if ( in_array( $type, self::FILE_TYPES, true ) ) {
				$value = implode( ', ', array_map( 'wp_basename', array_filter( array_map( 'strval', (array) $value ) ) ) );
			}
			$slug          = (string) ( $field['slug'] ?? $field_id );
			$kept[ $slug ] = array(
				'id'    => (string) $field_id,
				'name'  => (string) ( $field['label'] ?? '' ),
				'type'  => $type,
				'value' => $value,
			);
		}
		return $kept;
	}

	/**
	 * The stored values back by field ID, for the fields the form still has, without uploads.
	 *
	 * @param array<string, mixed> $row    The log row.
	 * @param array<mixed>         $fields The form's fields, by field ID.
	 * @return array<string, mixed>
	 */
	private static function stored_values( array $row, array $fields ): array {
		$values = array();
		foreach ( (array) $row['fields'] as $field ) {
			$id = is_array( $field ) ? (string) ( $field['id'] ?? '' ) : '';
			if ( isset( $fields[ $id ] ) && ! in_array( $field['type'] ?? '', self::FILE_TYPES, true ) ) {
				$values[ $id ] = $field['value'] ?? '';
			}
		}
		return $values;
	}

	/**
	 * A form's ID (e.g. CF5f1e2d3c4b5a6), letters, digits and underscores only.
	 *
	 * @param mixed $form The form's config.
	 */
	private static function form_id( $form ): string {
		return is_array( $form ) ? (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $form['ID'] ?? '' ) ) : '';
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
