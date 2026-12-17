<?php
/**
 * The parts of Contact Form 7 that Integrations\ContactForm7 uses, for PHPStan (checked against 6.2).
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

class WPCF7_FormTag {
	/** @var string */
	public $type = '';
	/** @var string */
	public $basetype = '';
	/** @var string */
	public $name = '';
}

class WPCF7_ContactForm {
	/** @return int */
	public function id() {}
	/**
	 * @param string|array<string, mixed> $cond
	 * @return list<WPCF7_FormTag>
	 */
	public function scan_form_tags( $cond = null ) {}
	/**
	 * @param string|array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public function submit( $options = '' ) {}
}

class WPCF7_Submission {
	/**
	 * @param WPCF7_ContactForm|null      $contact_form
	 * @param string|array<string, mixed> $options
	 * @return WPCF7_Submission|null
	 */
	public static function get_instance( $contact_form = null, $options = '' ) {}
	/** @return WPCF7_ContactForm */
	public function get_contact_form() {}
	/**
	 * @param string $name
	 * @return mixed
	 */
	public function get_posted_data( $name = '' ) {}
}

/** @return WPCF7_ContactForm|null */
function wpcf7_get_current_contact_form() {}

/**
 * @param int $id
 * @return WPCF7_ContactForm|null
 */
function wpcf7_contact_form( $id ) {}
