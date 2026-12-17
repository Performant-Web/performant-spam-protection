<?php
/**
 * The daily prune of the blocked-submissions log (SPEC §5 Must never 7, Decision 2, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Deletes rows older than the retention period, then the oldest rows above the cap, 500 at a time
 * and for at most 20 seconds per run; whatever is left waits for tomorrow's run.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table; nothing to cache.
 */
final class Prune {

	/** The WP-Cron event, scheduled daily by Lifecycle. */
	public const HOOK = 'perfspam_prune';

	private const BATCH               = 500;
	private const TIME_BUDGET_SECONDS = 20;
	private const DEFAULT_RETENTION   = 30;
	private const DEFAULT_MAX_ROWS    = 1000;

	/**
	 * The scheduled run: retention first, then the cap. Does nothing when the table is missing.
	 */
	public static function run(): void {
		if ( ! Log::exists() ) {
			return;
		}
		$started = microtime( true );
		self::delete_expired( $started );
		self::delete_over_cap( $started );
	}

	/**
	 * What the status line shows (F7): row count, the cap and the retention period.
	 *
	 * @return array{rows: int, cap: int, retention_days: int}
	 */
	public static function status(): array {
		global $wpdb;
		$rows = Log::exists()
			? (int) Log::quietly( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ) )
			: 0;
		return array(
			'rows'           => $rows,
			'cap'            => self::max_rows(),
			'retention_days' => self::retention_days(),
		);
	}

	/**
	 * Delete rows older than the retention period, oldest first, while full batches keep coming.
	 *
	 * @param float $started microtime() when the run began.
	 */
	private static function delete_expired( float $started ): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::retention_days() * DAY_IN_SECONDS );
		do {
			$deleted = Log::quietly(
				static fn() => $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE ts < %s ORDER BY ts ASC, id ASC LIMIT %d',
						Log::table(),
						$cutoff,
						self::BATCH
					)
				)
			);
		} while ( self::BATCH === $deleted && self::time_left( $started ) );
	}

	/**
	 * Delete the oldest rows until the table is at the cap. Each batch is never larger than the
	 * rows still over the cap, so the table doesn't drop below it.
	 *
	 * @param float $started microtime() when the run began.
	 */
	private static function delete_over_cap( float $started ): void {
		global $wpdb;
		$excess = self::count() - self::max_rows();
		while ( $excess > 0 && self::time_left( $started ) ) {
			$batch   = min( self::BATCH, $excess );
			$deleted = Log::quietly(
				static fn() => $wpdb->query(
					$wpdb->prepare( 'DELETE FROM %i ORDER BY ts ASC, id ASC LIMIT %d', Log::table(), $batch )
				)
			);
			if ( ! is_int( $deleted ) || $deleted <= 0 ) {
				return;
			}
			$excess -= $deleted;
		}
	}

	/**
	 * Rows in the table right now.
	 */
	private static function count(): int {
		global $wpdb;
		return (int) Log::quietly( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ) );
	}

	/**
	 * Whether the run still has its time budget.
	 *
	 * @param float $started microtime() when the run began.
	 */
	private static function time_left( float $started ): bool {
		return ( microtime( true ) - $started ) < self::TIME_BUDGET_SECONDS;
	}

	/**
	 * Days kept. A value below 1 is the default.
	 */
	private static function retention_days(): int {
		$days = (int) apply_filters( 'perfspam_retention_days', self::DEFAULT_RETENTION );
		return $days >= 1 ? $days : self::DEFAULT_RETENTION;
	}

	/**
	 * Rows kept. A value below 1 is the default.
	 */
	private static function max_rows(): int {
		$rows = (int) apply_filters( 'perfspam_max_rows', self::DEFAULT_MAX_ROWS );
		return $rows >= 1 ? $rows : self::DEFAULT_MAX_ROWS;
	}
}
