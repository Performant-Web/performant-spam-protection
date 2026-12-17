<?php
/**
 * The verdict: pass or block, with one reason (SPEC §6 F2, F3).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Runs the three checks every integration relies on. A submission passes only with an empty
 * honeypot, a valid token for its form and enough time; the first check that fails is the reason.
 */
final class Verdict {

	public const TOKEN_FIELD = 'perfspam_token';

	/**
	 * Judge a submission.
	 *
	 * @param string               $form The form it was sent with, e.g. "cf7:12".
	 * @param array<string, mixed> $post The submitted fields.
	 * @param int|null             $now  Unix time of the submission; defaults to now.
	 * @return array{pass: bool, reason: 'honeypot'|'no_token'|'bad_token'|'too_fast'|null}
	 */
	public static function judge( string $form, array $post, ?int $now = null ): array {
		/**
		 * Filters whether a submission is never checked (SPEC §6 F5). Default false.
		 *
		 * @param bool                 $skip Whether to pass it unchecked.
		 * @param string               $form The form it was sent with.
		 * @param array<string, mixed> $post The submitted fields.
		 */
		if ( true === apply_filters( 'perfspam_skip_check', false, $form, $post ) ) {
			return self::result( null );
		}
		if ( ! Honeypot::passes( $post ) ) {
			return self::result( 'honeypot' );
		}
		$token = $post[ self::TOKEN_FIELD ] ?? '';
		if ( '' === $token ) {
			// Without the page's script there is no issue time, so the owner's switch (SPEC Decision 4)
			// passes it on the honeypot alone; the timing check cannot run.
			return true === Settings::get( 'deliver_without_js' ) ? self::result( null ) : self::result( 'no_token' );
		}
		$check = is_string( $token ) ? Token::check( $token, $form, $now ) : null;
		if ( null === $check || ! $check['valid'] || null === $check['issued_at'] ) {
			return self::result( 'bad_token' );
		}
		if ( ! Timing::passes( $check['issued_at'], $now ) ) {
			return self::result( 'too_fast' );
		}
		return self::result( null );
	}

	/**
	 * A reason in plain words, for the log.
	 *
	 * @param string $reason honeypot, no_token, bad_token or too_fast.
	 */
	public static function label( string $reason ): string {
		switch ( $reason ) {
			case 'honeypot':
				return __( 'Filled the hidden field', 'performant-spam-protection' );
			case 'too_fast':
				$seconds = Timing::min_seconds();
				/* translators: %d: the fewest seconds a person takes to send a form. */
				return sprintf( _n( 'Sent in under %d second', 'Sent in under %d seconds', $seconds, 'performant-spam-protection' ), $seconds );
			case 'no_token':
				return __( "No token: sent without the page's script", 'performant-spam-protection' );
			case 'bad_token':
				return __( 'Token expired or changed', 'performant-spam-protection' );
		}
		return $reason;
	}

	/**
	 * A verdict: it passes when there is no reason to block.
	 *
	 * @param 'honeypot'|'no_token'|'bad_token'|'too_fast'|null $reason Why it is blocked, or null.
	 * @return array{pass: bool, reason: 'honeypot'|'no_token'|'bad_token'|'too_fast'|null}
	 */
	private static function result( ?string $reason ): array {
		return array(
			'pass'   => null === $reason,
			'reason' => $reason,
		);
	}
}
