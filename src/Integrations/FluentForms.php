<?php
/**
 * Fluent Forms: protect every form, block and log what fails, and deliver one marked Not spam
 * through Fluent Forms' own submission handling (SPEC §6 F1, F4).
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
 * Loaded by Plugin::boot() only when Fluent Forms is active. A submission that passes goes on
 * unchanged and nothing is written (SPEC §8). One that fails gets a validation error, so Fluent
 * Forms stores no entry and sends no notification, and it is stored in the log with its reason
 * (SPEC §5 Must never 1).
 */
final class FluentForms {

	public const FORM = 'fluentforms';

	/**
	 * Field elements whose value is an uploaded file's address: the log keeps the file name only.
	 */
	private const FILE_ELEMENTS = array( 'input_file', 'input_image' );

	/**
	 * True while Not spam replays a row, so our own judgement is off for that call.
	 *
	 * @var bool
	 */
	private static bool $delivering = false;

	/**
	 * Hooks checked against Fluent Forms 7.0.1: fluentform/render_item_submit_button ($item, $form)
	 * prints the submit button inside the <form> (fluentform/render_item_step_end in a multi-step
	 * form), so ours, at priority 9, comes just before it; fluentform/validation_errors ($errors,
	 * $formData, $form, $fields) runs in FormValidationService::validateSubmission(), before the
	 * entry is inserted, and any error stops the submission there.
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'fluentform/render_item_submit_button', array( self::class, 'render' ), 9, 2 );
		add_action( 'fluentform/render_item_step_end', array( self::class, 'render' ), 9, 2 );
		add_filter( 'fluentform/validation_errors', array( self::class, 'judge' ), 10, 4 );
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
		return self::FORM === $form ? __( 'Fluent Forms', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the form, before its submit
	 * button, so Fluent Forms' AJAX submit (which serialises the whole form) sends them.
	 *
	 * @param mixed $item The submit button's settings.
	 * @param mixed $form The form.
	 */
	public static function render( $item, $form ): void {
		$id = self::form_id( $form );
		if ( $id ) {
			echo Assets::protect( self::FORM . ':' . $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assets::protect() escapes its markup.
		}
	}

	/**
	 * Judge a submission; on a fail, log it and add a validation error so Fluent Forms stops there.
	 * A submission Fluent Forms has already refused (a required field, say) is left to it.
	 *
	 * @param mixed $errors    Fluent Forms' validation errors, by input name.
	 * @param mixed $form_data The submitted values Fluent Forms accepted, by input name.
	 * @param mixed $form      The form.
	 * @param mixed $fields    The form's inputs, by input name.
	 * @return mixed The errors, with ours added on a fail.
	 */
	public static function judge( $errors, $form_data, $form, $fields ) {
		$id = self::form_id( $form );
		if ( self::$delivering || ! $id || ! empty( $errors ) ) {
			return $errors;
		}
		$verdict = Verdict::judge( self::FORM . ':' . $id, self::raw_submission() );
		if ( $verdict['pass'] ) {
			return $errors;
		}
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => (string) $id,
				'reason'   => (string) $verdict['reason'],
				'fields'   => self::fields( (array) $form_data, (array) $fields, $id ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		$errors             = (array) $errors;
		$errors['perfspam'] = array( 'perfspam' => esc_html__( 'Your message could not be sent. Please try again.', 'performant-spam-protection' ) );
		return $errors;
	}

	/**
	 * Not spam: run the stored values through Fluent Forms' own submission handling, our judgement
	 * off, so the entry is stored and the notifications are sent as for a passing submission
	 * (SPEC §6 F4). Files were not kept, so they are left out.
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver( array $row ) {
		$form_id = (int) $row['form_ref'];
		if ( ! $form_id || ! \FluentForm\App\Models\Form::find( $form_id ) ) {
			return new WP_Error( 'perfspam_form_gone', __( 'The form this message was sent with no longer exists.', 'performant-spam-protection' ) );
		}
		$entry  = 0;
		$record = static function ( $insert_id ) use ( &$entry ) {
			$entry = (int) $insert_id;
		};
		add_action( 'fluentform/submission_inserted', $record, 1 );
		// The admin's own IP must not count against Fluent Forms' submissions-per-IP limit.
		add_filter( 'fluentform/prevent_malicious_attacks', '__return_false', PHP_INT_MAX );
		self::$delivering = true;
		try {
			( new \FluentForm\App\Services\Form\SubmissionHandlerService() )->handleSubmission( self::stored_values( $row ), $form_id );
		} catch ( \FluentForm\Framework\Validator\ValidationException $e ) {
			$entry = 0;
		} finally {
			self::$delivering = false;
			remove_filter( 'fluentform/prevent_malicious_attacks', '__return_false', PHP_INT_MAX );
			remove_action( 'fluentform/submission_inserted', $record, 1 );
		}
		if ( $entry > 0 ) {
			return true;
		}
		return new WP_Error( 'perfspam_fluentforms_failed', __( 'Fluent Forms could not store the entry. Check that the form still accepts entries.', 'performant-spam-protection' ) );
	}

	/**
	 * The values to store: Fluent Forms' accepted values without its internal keys or password
	 * fields; for an upload, the file names only.
	 *
	 * @param array<mixed> $form_data The accepted values, by input name.
	 * @param array<mixed> $fields    The form's inputs, by input name.
	 * @param int          $id        Form ID.
	 * @return array<string, mixed>
	 */
	private static function fields( array $form_data, array $fields, int $id ): array {
		$internal = (array) \FluentForm\App\Helpers\Helper::getWhiteListedFields( $id );
		$kept     = array();
		foreach ( $form_data as $name => $value ) {
			$name    = (string) $name;
			$element = self::element( $fields[ $name ] ?? array() );
			if ( in_array( $name, $internal, true ) || 'input_password' === $element ) {
				continue;
			}
			if ( in_array( $element, self::FILE_ELEMENTS, true ) ) {
				$value = implode( ', ', array_map( 'wp_basename', array_filter( array_map( 'strval', (array) $value ) ) ) );
				$name  = '_file_' . $name;
			}
			$kept[ $name ] = $value;
		}
		return $kept;
	}

	/**
	 * The stored values back as a submission, without the file names (the files were not kept).
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return array<string, mixed>
	 */
	private static function stored_values( array $row ): array {
		$values = array();
		foreach ( (array) $row['fields'] as $name => $value ) {
			if ( 0 !== strpos( (string) $name, '_file_' ) && '_truncated' !== $name ) {
				$values[ (string) $name ] = $value;
			}
		}
		$values['_wp_http_referer'] = '';
		return $values;
	}

	/**
	 * The whole submission as the browser sent it: Fluent Forms' AJAX submit sends the serialised
	 * form in "data"; its parsed values leave out fields it doesn't know, such as ours.
	 *
	 * @return array<mixed>
	 */
	private static function raw_submission(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a public form, the token is the check; parsed into values only Verdict reads, as Fluent Forms parses it.
		$data = isset( $_POST['data'] ) && is_string( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : '';
		parse_str( (string) $data, $parsed );
		return $parsed;
	}

	/**
	 * An input's element type, e.g. input_text.
	 *
	 * @param mixed $field The input, as Fluent Forms parses it.
	 */
	private static function element( $field ): string {
		if ( ! is_array( $field ) ) {
			return '';
		}
		return (string) ( $field['element'] ?? ( $field['raw']['element'] ?? '' ) );
	}

	/**
	 * A form's ID from Fluent Forms' form object.
	 *
	 * @param mixed $form The form.
	 */
	private static function form_id( $form ): int {
		return is_object( $form ) && isset( $form->id ) ? absint( $form->id ) : 0;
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
