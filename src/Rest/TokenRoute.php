<?php
/**
 * POST performant-spam/v1/token (SPEC §7 Token).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Rest;

use Performant\SpamProtection\Token;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Hands a visitor a token for a form. Public and without a nonce: the page that calls it may have
 * been cached for a week, and a nonce in it would have expired (SPEC §5 Must never 3). POST only,
 * with Cache-Control: no-store, so no cache keeps a token either.
 */
final class TokenRoute {

	public const NAMESPACE = 'performant-spam/v1';
	public const ROUTE     = '/token';

	/** An integration slug, then optionally ":" and the form's ref: "comments", "cf7:12". */
	private const FORM_PATTERN = '/\A([a-z0-9_-]+)(?::[A-Za-z0-9_-]+)?\z/';

	/**
	 * Register the route, on rest_api_init.
	 */
	public static function register(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'form' => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 1,
						'maxLength' => Token::FORM_MAX_LENGTH,
					),
				),
			)
		);
	}

	/**
	 * Issue a token for the requested form.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$form = (string) $request->get_param( 'form' );
		if ( ! self::is_registered( $form ) ) {
			return new WP_Error(
				'perfspam_unknown_form',
				__( 'This form is not protected on this site.', 'performant-spam-protection' ),
				array( 'status' => 400 )
			);
		}
		$now      = time();
		$response = new WP_REST_Response(
			array(
				'token'     => Token::issue( $form, $now ),
				'issued_at' => $now,
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Whether the form is well formed and belongs to an integration that's active.
	 *
	 * @param string $form E.g. "cf7:12".
	 */
	private static function is_registered( string $form ): bool {
		if ( strlen( $form ) > Token::FORM_MAX_LENGTH || ! preg_match( self::FORM_PATTERN, $form, $matches ) ) {
			return false;
		}
		/**
		 * Filters the integrations whose forms can get a token: a list of slugs, e.g. "cf7", "comments".
		 * A form is "<slug>" or "<slug>:<ref>".
		 *
		 * @param string[] $slugs Integration slugs.
		 */
		$slugs = (array) apply_filters( 'perfspam_forms', array() );
		return in_array( $matches[1], $slugs, true );
	}
}
