<?php
/**
 * Who is never checked: trusted users, allow-listed emails and IPs (SPEC §6 F5).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Answers `perfspam_skip_check`. A user who can edit posts (filterable) is never judged; nor is a
 * request from an allow-listed IP, or one whose fields carry an allow-listed email anywhere.
 * The user check comes first and needs no query; the lists are read only when it fails.
 */
final class AllowList {

	/**
	 * Hook in, from Plugin::boot().
	 */
	public static function register(): void {
		add_filter( 'perfspam_skip_check', array( self::class, 'skip' ), 10, 3 );
	}

	/**
	 * Whether a submission is never checked.
	 *
	 * @param mixed                $skip Whether something earlier already skips it.
	 * @param string               $form The form it was sent with.
	 * @param array<string, mixed> $post The submitted fields.
	 */
	public static function skip( $skip, string $form = '', array $post = array() ): bool {
		unset( $form );
		if ( true === $skip || self::trusted_user() ) {
			return true;
		}
		return self::allowed_ip() || self::allowed_email( $post );
	}

	/**
	 * Whether the current user has the trusted capability.
	 */
	private static function trusted_user(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		/**
		 * Filters the capability whose users are never checked (SPEC §6 F5). Default edit_posts.
		 *
		 * @param string $capability Capability.
		 */
		return current_user_can( (string) apply_filters( 'perfspam_trusted_capability', 'edit_posts' ) );
	}

	/**
	 * Whether the request comes from an allow-listed IP, compared as bytes so IPv6 spellings match.
	 */
	private static function allowed_ip(): bool {
		$ips = (array) Settings::get( 'allow_ips' );
		if ( ! $ips ) {
			return false;
		}
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$packed = self::pack( $remote );
		if ( null === $packed ) {
			return false;
		}
		foreach ( $ips as $ip ) {
			if ( self::pack( (string) $ip ) === $packed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An IP address as bytes, or null when it isn't one.
	 *
	 * @param string $ip The address.
	 */
	private static function pack( string $ip ): ?string {
		$packed = '' !== $ip ? @inet_pton( $ip ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid address warns; false is the answer.
		return false === $packed ? null : $packed;
	}

	/**
	 * Whether any submitted value, at any depth, is an allow-listed email.
	 *
	 * @param array<mixed> $post The submitted fields.
	 */
	private static function allowed_email( array $post ): bool {
		$emails = (array) Settings::get( 'allow_emails' );
		if ( ! $emails ) {
			return false;
		}
		$emails = array_flip( array_map( 'strval', $emails ) );
		$found  = false;
		array_walk_recursive(
			$post,
			static function ( $value ) use ( $emails, &$found ) {
				if ( ! $found && is_string( $value ) && isset( $emails[ strtolower( trim( $value ) ) ] ) ) {
					$found = true;
				}
			}
		);
		return $found;
	}
}
