<?php
/**
 * Not spam: deliver a held submission through its form's normal path (SPEC §6 F4, §7 Release).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use WP_Error;

/**
 * Each integration registers how it delivers a stored row. Releasing a held row calls that delivery
 * and, only when it succeeds, marks the row released; a failed delivery leaves it held, so nothing
 * is lost (SPEC §5 Must never 1).
 */
final class Release {

	/**
	 * Deliveries by form slug.
	 *
	 * @var array<string, callable>
	 */
	private static array $deliveries = array();

	/**
	 * Register a form's delivery.
	 *
	 * @param string   $form    Integration slug, e.g. "comments".
	 * @param callable $deliver Takes the log row (array) and returns true or a WP_Error.
	 */
	public static function register( string $form, callable $deliver ): void {
		self::$deliveries[ $form ] = $deliver;
	}

	/**
	 * Deliver a held row and mark it released.
	 *
	 * @param int $id Log row ID.
	 * @return true|WP_Error
	 */
	public static function release( int $id ) {
		$row = Log::get( $id );
		if ( null === $row || 'deleted' === $row['status'] ) {
			return new WP_Error( 'perfspam_not_found', __( 'That submission was not found.', 'performant-spam-protection' ), array( 'status' => 404 ) );
		}
		if ( 'held' !== $row['status'] ) {
			return new WP_Error( 'perfspam_not_held', __( 'That submission has already been delivered.', 'performant-spam-protection' ), array( 'status' => 409 ) );
		}
		$deliver = self::$deliveries[ (string) $row['form'] ] ?? null;
		if ( null === $deliver ) {
			return new WP_Error( 'perfspam_no_delivery', __( "The form this was sent from isn't active, so it can't be delivered.", 'performant-spam-protection' ), array( 'status' => 422 ) );
		}
		$result = $deliver( $row );
		if ( true !== $result ) {
			return $result instanceof WP_Error ? $result : new WP_Error( 'perfspam_delivery_failed', __( 'It could not be delivered.', 'performant-spam-protection' ) );
		}
		Log::set_status( $id, 'released' );
		return true;
	}
}
