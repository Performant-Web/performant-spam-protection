<?php
/**
 * POST performant-spam/v1/log/<id>/release (SPEC §6 F4).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Rest;

use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Rest\ReleaseRoute through rest_do_request().
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class ReleaseRouteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
		$this->login( 'administrator' );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * Log in as a new user with the role.
	 *
	 * @param string $role Role.
	 */
	private function login( string $role ): void {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	/**
	 * A held row.
	 *
	 * @param string $form The form.
	 */
	private function held( string $form = 'comments' ): int {
		$post_id = self::factory()->post->create();
		return Log::insert(
			array(
				'form'     => $form,
				'form_ref' => (string) $post_id,
				'reason'   => 'honeypot',
				'fields'   => array(
					'author'  => 'Ada',
					'email'   => 'ada@example.com',
					'comment' => 'Hello ' . wp_generate_password( 8, false ),
					'post_id' => $post_id,
				),
			)
		);
	}

	/**
	 * Release the row through the route.
	 *
	 * @param int $id Row ID.
	 */
	private function release( int $id ): \WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'POST', '/performant-spam/v1/log/' . $id . '/release' ) );
	}

	public function test_an_admin_releases_a_held_row() {
		$id       = $this->held();
		$response = $this->release( $id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'id'     => $id,
				'status' => 'released',
			),
			$response->get_data()
		);
	}

	public function test_anonymous_is_401_and_a_subscriber_403() {
		$id = $this->held();
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->release( $id )->get_status() );
		$this->login( 'subscriber' );
		$this->assertSame( 403, $this->release( $id )->get_status() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_the_capability_filter_is_honoured() {
		$id = $this->held();
		$this->login( 'editor' );
		$this->assertSame( 403, $this->release( $id )->get_status() );
		$cap = static fn() => 'moderate_comments';
		add_filter( 'perfspam_capability', $cap );
		$this->assertSame( 200, $this->release( $id )->get_status() );
		remove_filter( 'perfspam_capability', $cap );
	}

	public function test_the_error_statuses() {
		$this->assertSame( 404, $this->release( 999999 )->get_status() );
		$this->assertSame( 'perfspam_not_found', $this->release( 999999 )->get_data()['code'] );

		$id = $this->held();
		$this->release( $id );
		$this->assertSame( 409, $this->release( $id )->get_status() );

		$this->assertSame( 422, $this->release( $this->held( 'gone-plugin' ) )->get_status() );

		Release::register( 'failing', static fn() => new WP_Error( 'nope', 'Could not.' ) );
		$response = $this->release( $this->held( 'failing' ) );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'Could not.', $response->get_data()['message'] );
	}
}
