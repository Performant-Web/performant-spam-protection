<?php
/**
 * The parts of WP-CLI that src/Cli.php uses, for PHPStan. WP-CLI is not in the test run, so the
 * command's wrappers are checked against these signatures only.
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

namespace {
	class WP_CLI {
		/** @param mixed $callable */
		public static function add_command( string $name, $callable, array $args = array() ): bool {
			return true;
		}
		/** @param string|\WP_Error $message */
		public static function error( $message, bool $return = false ): void {}
		public static function log( string $message ): void {}
		public static function success( string $message ): void {}
	}
}

namespace WP_CLI\Utils {
	/** @param array<int, array<string, mixed>> $items */
	function format_items( string $format, array $items, array $fields ): void {}
}
