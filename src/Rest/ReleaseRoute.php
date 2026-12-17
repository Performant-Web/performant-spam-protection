<?php
/**
 * POST performant-spam/v1/log/<id>/release (SPEC §6 F4).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Rest;

use Performant\SpamProtection\Admin\LogScreen;
use Performant\SpamProtection\Release;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Not spam over REST, for whoever can see the log (perfspam_capability). Cookie requests need the
 * REST nonce, as for every WordPress route.
 */
final class ReleaseRoute {

	public const ROUTE = '/log/(?P<id>\d+)/release';

	/**
	 * Register the route, on rest_api_init.
	 */
	public static function register(): void {
		register_rest_route(
			TokenRoute::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Only those who can see the log: 401 when logged out, 403 otherwise.
	 *
	 * @return true|WP_Error
	 */
	public static function permission() {
		if ( current_user_can( LogScreen::capability() ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'performant-spam-protection' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Release the row.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = Release::release( $id );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
				$result->add_data( array( 'status' => 500 ) );
			}
			return $result;
		}
		return new WP_REST_Response(
			array(
				'id'     => $id,
				'status' => 'released',
			)
		);
	}
}
