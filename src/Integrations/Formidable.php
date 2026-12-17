<?php
/**
 * Formidable Forms: protect every form, block and log what fails, and deliver one marked Not spam
 * through Formidable's own entry creation (SPEC §6 F1, F4).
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
 * Loaded by Plugin::boot() only when Formidable is active. A submission that passes goes on
 * unchanged and nothing is written (SPEC §8). One that fails gets an error, so Formidable creates
 * no entry and runs no action, and it is stored in the log with its reason (SPEC §5 Must never 1).
 */
final class Formidable {

	public const FORM = 'formidable';

	/**
	 * Field types whose value is an uploaded file: the log keeps the file name only.
	 */
	private const FILE_TYPES = array( 'file' );

	/**
	 * Field types that hold no value of the visitor's, or one we must never store.
	 */
	private const SKIPPED_TYPES = array( 'password', 'submit', 'html', 'captcha', 'divider', 'break', 'end_divider' );

	/**
	 * Hooks checked against Formidable 7.2: frm_entry_form ($form, $form_action, $errors) fires in
	 * views/frm-entries/form.php inside the <form>, for the normal and the AJAX submit alike;
	 * frm_validate_entry ($errors, $values, $args with posted_fields) ends FrmEntryValidate::validate(),
	 * which both FrmEntriesController::process_entry() and the AJAX submit call once per submission,
	 * before FrmEntry::create(). Any error stops the entry there.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'frm_entry_form', array( self::class, 'render' ), 10, 1 );
		add_filter( 'frm_validate_entry', array( self::class, 'judge' ), 10, 3 );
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
		return self::FORM === $form ? __( 'Formidable Forms', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the form, so both the normal and
	 * the AJAX submit (which serialises the whole form) send them.
	 *
	 * @param mixed $form The form.
	 */
	public static function render( $form ): void {
		$id = is_object( $form ) && isset( $form->id ) ? absint( $form->id ) : 0;
		if ( $id ) {
			echo Assets::protect( self::FORM . ':' . $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assets::protect() escapes its markup.
		}
	}

	/**
	 * Judge a submission; on a fail, log it and add an error so Formidable stops there. A
	 * submission Formidable has already refused (a required field, its own spam check) is left to it.
	 *
	 * @param mixed $errors Formidable's errors, by field key.
	 * @param mixed $values The submitted values, with form_id and item_meta.
	 * @param mixed $args   Formidable's arguments: exclude and posted_fields.
	 * @return mixed The errors, with ours added on a fail.
	 */
	public static function judge( $errors, $values, $args ) {
		$values = (array) $values;
		$id     = absint( $values['form_id'] ?? 0 );
		if ( ! $id || ! empty( $errors ) || ! is_array( $errors ) ) {
			return $errors;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form, the token is the check; Verdict reads only its own fields.
		$verdict = Verdict::judge( self::FORM . ':' . $id, wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return $errors;
		}
		$posted = is_array( $args ) ? (array) ( $args['posted_fields'] ?? array() ) : array();
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => (string) $id,
				'reason'   => (string) $verdict['reason'],
				'fields'   => self::fields( (array) ( $values['item_meta'] ?? array() ), $posted ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		// Formidable shows the "spam" key as the form's message, on its normal and its AJAX submit.
		$errors['spam'] = esc_html__( 'Your message could not be sent. Please try again.', 'performant-spam-protection' );
		return $errors;
	}

	/**
	 * Not spam: create the entry through Formidable's own entry creation with the stored values.
	 * FrmEntry::create() runs no validation, so our judgement is off by construction, and the entry
	 * is stored and its "after create" actions (email notifications) run as for a passing
	 * submission (SPEC §6 F4). Files were not kept.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		$form_id = (int) $row['form_ref'];
		$form    = $form_id ? \FrmForm::getOne( $form_id ) : null;
		if ( ! is_object( $form ) || 'trash' === ( $form->status ?? '' ) ) {
			return new WP_Error( 'perfspam_form_gone', __( 'The form this message was sent with no longer exists.', 'performant-spam-protection' ) );
		}
		$entry = \FrmEntry::create(
			array(
				'form_id'   => $form_id,
				'item_key'  => '',
				'item_meta' => self::stored_values( $row ),
			)
		);
		if ( $entry ) {
			return true;
		}
		return new WP_Error( 'perfspam_formidable_failed', __( 'Formidable Forms could not store the entry. Check that the form still accepts entries.', 'performant-spam-protection' ) );
	}

	/**
	 * The values to store, per field its id, label, type and value; no password fields, and for
	 * an upload the file names only.
	 *
	 * @param array<mixed> $item_meta The submitted values, by field ID.
	 * @param array<mixed> $posted    The form's fields Formidable validated.
	 * @return array<string, array<string, mixed>>
	 */
	private static function fields( array $item_meta, array $posted ): array {
		$kept = array();
		foreach ( $posted as $field ) {
			$type = is_object( $field ) ? (string) ( $field->type ?? '' ) : '';
			if ( ! is_object( $field ) || ! isset( $field->id ) || in_array( $type, self::SKIPPED_TYPES, true ) ) {
				continue;
			}
			$value = $item_meta[ $field->id ] ?? '';
			if ( in_array( $type, self::FILE_TYPES, true ) ) {
				$value = implode( ', ', array_map( 'wp_basename', array_filter( array_map( 'strval', (array) $value ) ) ) );
			}
			$kept[ (string) $field->id ] = array(
				'id'    => (int) $field->id,
				'name'  => (string) ( $field->name ?? '' ),
				'type'  => $type,
				'value' => $value,
			);
		}
		return $kept;
	}

	/**
	 * The stored values back as item_meta, without uploads (the files were not kept).
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return array<int, mixed>
	 */
	private static function stored_values( array $row ): array {
		$meta = array();
		foreach ( (array) $row['fields'] as $field ) {
			if ( is_array( $field ) && isset( $field['id'] ) && ! in_array( $field['type'] ?? '', self::FILE_TYPES, true ) ) {
				$meta[ (int) $field['id'] ] = $field['value'] ?? '';
			}
		}
		return $meta;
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
