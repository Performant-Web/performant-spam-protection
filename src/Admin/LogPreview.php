<?php
/**
 * The log row's sender and one-line preview, for every covered form (SPEC §6 F3).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each integration stores its own keys (comments `comment`, bbPress `content`, Contact Form 7 the
 * form's tag names, WPForms `{ id, name, type, value }`, Fluent Forms its input names), so the
 * sender and text are found here in one place rather than per form in the table. Returns plain
 * text; the table escapes it.
 */
final class LogPreview {

	/** Keys whose value is the text, first non-empty wins. */
	private const TEXT_KEYS = array( 'comment', 'message', 'content', 'title' );

	/** Keys that name the sender, in the order they are shown. */
	private const SENDER_KEYS = array( 'author', 'name', 'names', 'your-name', 'email', 'your-email', 'user_login', 'user_email' );

	/**
	 * The sender and the start of the text.
	 *
	 * @param array<mixed> $fields The row's stored fields.
	 * @return array{who: string, text: string}
	 */
	public static function of( array $fields ): array {
		$text = self::text( $fields );
		$cut  = mb_substr( $text, 0, LogTable::PREVIEW ) . ( mb_strlen( $text ) > LogTable::PREVIEW ? '…' : '' );
		return array(
			'who'  => self::who( $fields ),
			'text' => $cut,
		);
	}

	/**
	 * The text: a known text key, otherwise the longest value that isn't the sender.
	 *
	 * @param array<mixed> $fields The row's stored fields.
	 */
	private static function text( array $fields ): string {
		$values = self::values( $fields );
		foreach ( self::TEXT_KEYS as $key ) {
			if ( '' !== ( $values[ $key ] ?? '' ) ) {
				return $values[ $key ];
			}
		}
		$longest = '';
		foreach ( array_diff_key( $values, array_flip( self::SENDER_KEYS ) ) as $value ) {
			if ( mb_strlen( $value ) > mb_strlen( $longest ) && ! is_email( $value ) ) {
				$longest = $value;
			}
		}
		return $longest;
	}

	/**
	 * The sender: the sender keys joined with " · ", otherwise the first email address.
	 *
	 * @param array<mixed> $fields The row's stored fields.
	 */
	private static function who( array $fields ): string {
		$who = array();
		foreach ( self::SENDER_KEYS as $key ) {
			$value = $fields[ $key ] ?? '';
			$value = is_array( $value ) ? implode( ' ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) ) : $value;
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$who[] = trim( (string) $value );
			}
		}
		if ( $who ) {
			return implode( ' · ', $who );
		}
		foreach ( self::values( $fields ) as $value ) {
			if ( is_email( $value ) ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * The values that can be read: a top-level scalar, or the `value` of a top-level array (WPForms).
	 *
	 * @param array<mixed> $fields The row's stored fields.
	 * @return array<string, string>
	 */
	private static function values( array $fields ): array {
		$values = array();
		foreach ( $fields as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = $value['value'] ?? null;
			}
			if ( is_scalar( $value ) ) {
				$values[ (string) $key ] = (string) $value;
			}
		}
		return $values;
	}
}
