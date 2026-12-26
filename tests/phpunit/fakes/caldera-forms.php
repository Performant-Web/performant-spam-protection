<?php
// phpcs:ignoreFile -- a test double of a third-party plugin, kept in its shape.
/**
 * A fake of the parts of Caldera Forms 1.9.7 that Integrations\CalderaForms uses. Caldera Forms
 * was closed on WordPress.org in April 2022 and can't be installed in the dev stack, so
 * CalderaFormsTest runs against this instead (SPEC §12.9). It follows classes/core.php: the render
 * filter on the whole form, and process_submission()'s order of submit_start, transient_setup,
 * the error return, then the entry and the mailer. CFCORE_VER is not defined, so the plugin itself
 * still sees Caldera Forms as inactive.
 *
 * @package Performant\SpamProtection
 *
 */

class Caldera_Forms_Forms {
	/** @var array<string, array<string, mixed>> */
	public static array $forms = array();

	public static function get_form( $id_name, $type = 'primary' ) {
		return self::$forms[ $id_name ] ?? false;
	}
}

class Caldera_Forms_Save_Final {
	/** @var array<int, array<string, mixed>> */
	public static array $entries = array();

	public static function create_entry( array $form, array $fields, array $args = array() ) {
		$kept = array_intersect_key( $fields, $form['fields'] );
		if ( ! $kept ) {
			return null;
		}
		self::$entries[] = array( 'form_id' => $form['ID'], 'fields' => $kept );
		return count( self::$entries );
	}

	public static function do_mailer( $form, $entryid = null, $data = null, ?array $settings = null ) {
		$lines = array();
		foreach ( (array) $data as $field_id => $value ) {
			$lines[] = $form['fields'][ $field_id ]['label'] . ': ' . $value;
		}
		wp_mail( $form['mailer']['recipients'], $form['mailer']['email_subject'], implode( "\n", $lines ) );
	}
}

class Caldera_Forms {
	public static function render_form( string $id ): string {
		$form = Caldera_Forms_Forms::get_form( $id );
		$out  = '<form class="caldera_forms_form" method="POST">' . "\r\n"
			. '<input type="hidden" name="_cf_frm_id" value="' . $form['ID'] . '">' . "\r\n"
			. '<input type="text" name="fld_name">' . '<button type="submit">Send</button>' . "\r\n</form>";
		return apply_filters( 'caldera_forms_render_form', $out, $form );
	}

	/**
	 * @return array<string, mixed> The transient data: "error" and "note" when it was stopped.
	 */
	public static function process_submission(): array {
		$form = Caldera_Forms_Forms::get_form( wp_unslash( $_POST['_cf_frm_id'] ) );
		do_action( 'caldera_forms_submit_start', $form, '_cf_process_1' );
		$data      = array_intersect_key( wp_unslash( $_POST ), $form['fields'] );
		$transdata = apply_filters( 'caldera_forms_submit_transient_setup', array( 'transient' => '_cf_process_1', 'data' => $data ) );
		if ( ! empty( $transdata['error'] ) ) {
			$transdata['type'] = 'error';
			return $transdata;
		}
		$entry = Caldera_Forms_Save_Final::create_entry( $form, $data );
		Caldera_Forms_Save_Final::do_mailer( $form, $entry, $data );
		return $transdata;
	}
}
