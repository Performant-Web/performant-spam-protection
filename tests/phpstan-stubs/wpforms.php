<?php
/**
 * The parts of WPForms Lite that Integrations\WPForms uses, for PHPStan (checked against 2.0.5).
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

class WPForms_Process {
	/** @var array<int|string, array<string, mixed>> */
	public $errors = array();
	/**
	 * @param array<mixed> $fields
	 * @param array<mixed> $entry
	 * @param array<mixed> $form_data
	 * @param int          $entry_id
	 * @param string       $context
	 * @return void
	 */
	public function entry_email( $fields, $entry, $form_data, $entry_id, $context = '' ) {}
}

class WPForms_Form_Handler {
	/**
	 * @param mixed                $id
	 * @param array<string, mixed> $args
	 * @return mixed
	 */
	public function get( $id = '', array $args = array() ) {}
}

class WPForms_Stub_Main {
	/**
	 * @param string $name
	 * @return object|null
	 */
	public function obj( $name ) {}
}

/** @return WPForms_Stub_Main */
function wpforms() {}
