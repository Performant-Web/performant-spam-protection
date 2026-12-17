<?php
/**
 * The parts of Formidable Forms that Integrations\Formidable uses, for PHPStan (checked against 7.2).
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

class FrmAppHelper {}

class FrmForm {
	/**
	 * @param int|string $id
	 * @param int|false  $blog_id
	 * @return object|null
	 */
	public static function getOne( $id, $blog_id = false ) {}
}

class FrmEntry {
	/**
	 * @param array<string, mixed> $values
	 * @return bool|int
	 */
	public static function create( $values ) {}
}
