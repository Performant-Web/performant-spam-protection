<?php
/**
 * The signed, stateless token (SPEC §6 F2, §7 Token).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Makes and checks base64url( form|issued_at ).hmac, signed with the site's nonce salt. Nothing is
 * stored, so issuing or checking one never touches the database (SPEC §8), and nothing in a cached
 * page expires, because the page's script asks for a token only when the form is used (Must never 3).
 */
final class Token {

	/** Longest form name: the integration slug plus the form's ref, e.g. "cf7:12". */
	public const FORM_MAX_LENGTH = 140;

	private const DEFAULT_TTL  = 12 * HOUR_IN_SECONDS;
	private const FUTURE_SLACK = 60;
	private const SEPARATOR    = '|';

	/**
	 * A token for a form.
	 *
	 * @param string   $form The form, e.g. "cf7:12" or "comments".
	 * @param int|null $now  Unix time to issue at; defaults to now.
	 */
	public static function issue( string $form, ?int $now = null ): string {
		$payload = $form . self::SEPARATOR . ( $now ?? time() );
		return self::encode( $payload ) . '.' . self::sign( $payload );
	}

	/**
	 * Check a token against the form it was sent with.
	 *
	 * @param string   $token The token the visitor sent.
	 * @param string   $form  The form it was sent with.
	 * @param int|null $now   Unix time to check at; defaults to now.
	 * @return array{valid: bool, issued_at: int|null, error: 'missing'|'malformed'|'signature'|'form'|'expired'|null}
	 */
	public static function check( string $token, string $form, ?int $now = null ): array {
		if ( '' === $token ) {
			return self::result( 'missing' );
		}
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $parts[1] ) ) {
			return self::result( 'malformed' );
		}
		$payload = self::decode( $parts[0] );
		if ( null === $payload ) {
			return self::result( 'malformed' );
		}
		// A changed character that still decodes to the same bytes is tampering too.
		if ( self::encode( $payload ) !== $parts[0] || ! hash_equals( self::sign( $payload ), $parts[1] ) ) {
			return self::result( 'signature' );
		}
		return self::check_payload( $payload, $form, $now ?? time() );
	}

	/**
	 * Check a payload whose signature is good: the form, the issue time and the lifetime.
	 *
	 * @param string $payload form|issued_at.
	 * @param string $form    The form it was sent with.
	 * @param int    $now     Unix time to check at.
	 * @return array{valid: bool, issued_at: int|null, error: 'missing'|'malformed'|'signature'|'form'|'expired'|null}
	 */
	private static function check_payload( string $payload, string $form, int $now ): array {
		$at = strrpos( $payload, self::SEPARATOR );
		if ( false === $at || ! preg_match( '/\A[0-9]{1,12}\z/', substr( $payload, $at + 1 ) ) ) {
			return self::result( 'malformed' );
		}
		$issued_at = (int) substr( $payload, $at + 1 );
		if ( $issued_at > $now + self::FUTURE_SLACK ) {
			return self::result( 'malformed' );
		}
		if ( ! hash_equals( substr( $payload, 0, $at ), $form ) ) {
			return self::result( 'form', $issued_at );
		}
		if ( $now - $issued_at > self::ttl() ) {
			return self::result( 'expired', $issued_at );
		}
		return array(
			'valid'     => true,
			'issued_at' => $issued_at,
			'error'     => null,
		);
	}

	/**
	 * How long a token stays valid, in seconds.
	 */
	private static function ttl(): int {
		/**
		 * Filters how long a token stays valid, in seconds. Default 12 hours.
		 *
		 * @param int $ttl Seconds.
		 */
		return max( 1, (int) apply_filters( 'perfspam_token_ttl', self::DEFAULT_TTL ) );
	}

	/**
	 * The signature of a payload.
	 *
	 * @param string $payload form|issued_at.
	 */
	private static function sign( string $payload ): string {
		return hash_hmac( 'sha256', $payload, wp_salt( 'nonce' ) . 'perfspam' );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $value Bytes.
	 */
	private static function encode( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the token's documented format.
	}

	/**
	 * Decode base64url, or null when it isn't.
	 *
	 * @param string $value Base64url text.
	 */
	private static function decode( string $value ): ?string {
		if ( '' === $value || ! preg_match( '/\A[A-Za-z0-9_-]+\z/', $value ) ) {
			return null;
		}
		$decoded = base64_decode( strtr( $value, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the token's documented format.
		return false === $decoded || '' === $decoded ? null : $decoded;
	}

	/**
	 * A failed check.
	 *
	 * @param 'missing'|'malformed'|'signature'|'form'|'expired' $error     Why.
	 * @param int|null                                           $issued_at When it was issued, once known.
	 * @return array{valid: bool, issued_at: int|null, error: 'missing'|'malformed'|'signature'|'form'|'expired'|null}
	 */
	private static function result( string $error, ?int $issued_at = null ): array {
		return array(
			'valid'     => false,
			'issued_at' => $issued_at,
			'error'     => $error,
		);
	}
}
