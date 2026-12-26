<?php
/**
 * The parts of Caldera Forms that Integrations\CalderaForms uses, for PHPStan (checked against 1.9.7).
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

class Caldera_Forms_Forms {
	/**
	 * @param string $id_name
	 * @param string $type
	 * @return array<string, mixed>|false|null
	 */
	public static function get_form( $id_name, $type = 'primary' ) {}
}

class Caldera_Forms_Save_Final {
	/**
	 * @param array<string, mixed> $form
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed> $args
	 * @return array<mixed>|int|string|null
	 */
	public static function create_entry( array $form, array $fields, array $args = array() ) {}

	/**
	 * @param array<string, mixed>      $form
	 * @param int|string|null           $entryid
	 * @param array<string, mixed>|null $data
	 * @param array<string, mixed>|null $settings
	 * @return void
	 */
	public static function do_mailer( $form, $entryid = null, $data = null, ?array $settings = null ) {}
}
