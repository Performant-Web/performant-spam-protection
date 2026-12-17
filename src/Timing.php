<?php
/**
 * Time to submit (SPEC §6 F2, §11 Decision 1).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * A submission sent sooner than the minimum after the form was first used is a robot. The start
 * is the token's signed issue time (the token is fetched on the visitor's first focus), never a
 * field the browser sends, which a robot could forge.
 */
final class Timing {

	private const DEFAULT_MIN_SECONDS = 3;

	/**
	 * The fewest seconds a person takes from first using a form to sending it.
	 */
	public static function min_seconds(): int {
		/**
		 * Filters the fewest seconds between first using a form and sending it. Default 3.
		 *
		 * @param int $seconds Seconds.
		 */
		return max( 0, (int) apply_filters( 'perfspam_min_seconds', self::DEFAULT_MIN_SECONDS ) );
	}

	/**
	 * Whether enough time passed since the token was issued.
	 *
	 * @param int      $issued_at The token's signed issue time.
	 * @param int|null $now       Unix time of the submission; defaults to now.
	 */
	public static function passes( int $issued_at, ?int $now = null ): bool {
		return ( $now ?? time() ) - $issued_at >= self::min_seconds();
	}
}
