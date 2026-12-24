<?php
/**
 * POST performant-spam/v1/token (SPEC §7 Token, §5 Must never 3).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Token;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Rest\TokenRoute through rest_do_request(), as an anonymous visitor.
 */
class TokenRouteTest extends WP_UnitTestCase {

	private const ROUTE = '/performant-spam/v1/token';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( 0 );
		add_filter( 'perfspam_forms', array( $this, 'register_forms' ) );
	}

	public function tear_down() {
		wp_using_ext_object_cache( false );
		wp_cache_flush();
		unset( $_SERVER['REMOTE_ADDR'] );
		remove_filter( 'perfspam_forms', array( $this, 'register_forms' ) );
		parent::tear_down();
	}

	/**
	 * The integrations a test site has.
	 *
	 * @param string[] $forms Integration slugs.
	 * @return string[]
	 */
	public function register_forms( $forms ): array {
		return array_merge( (array) $forms, array( 'cf7', 'comments' ) );
	}

	/**
	 * Send a request to the route.
	 *
	 * @param string                    $method HTTP method.
	 * @param array<string, mixed>|null $body   JSON body, or none.
	 */
	private function request( string $method, ?array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, self::ROUTE );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_an_anonymous_post_gets_a_valid_token_that_is_never_cached() {
		$response = $this->request( 'POST', array( 'form' => 'cf7:12' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsInt( $data['issued_at'] );
		$this->assertTrue( Token::check( $data['token'], 'cf7:12' )['valid'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? null );
	}

	public function test_an_integration_slug_on_its_own_is_a_form() {
		$this->assertSame( 200, $this->request( 'POST', array( 'form' => 'comments' ) )->get_status() );
	}

	public function test_a_missing_form_is_a_400() {
		$this->assertSame( 400, $this->request( 'POST', null )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', array( 'form' => '' ) )->get_status() );
	}

	public function test_an_unknown_form_is_a_400() {
		$response = $this->request( 'POST', array( 'form' => 'nosuchform:3' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfspam_unknown_form', $response->as_error()->get_error_code() );
	}

	public function test_a_badly_shaped_or_too_long_form_is_a_400() {
		$this->assertSame( 400, $this->request( 'POST', array( 'form' => 'cf7:' . str_repeat( '1', 137 ) ) )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', array( 'form' => 'cf7:1|2' ) )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', array( 'form' => array( 'cf7' ) ) )->get_status() );
	}

	public function test_a_form_of_exactly_140_characters_is_accepted() {
		$this->assertSame( 200, $this->request( 'POST', array( 'form' => 'cf7:' . str_repeat( '1', 136 ) ) )->get_status() );
	}

	/**
	 * Use a persistent object cache (the in-memory one, with the flag set), as a real site with Redis would.
	 */
	private function with_object_cache(): void {
		wp_using_ext_object_cache( true );
		wp_cache_flush();
	}

	public function test_the_61st_token_request_from_one_address_in_ten_minutes_is_a_429() {
		$this->with_object_cache();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertSame( 200, $this->request( 'POST', array( 'form' => 'cf7:12' ) )->get_status(), "request $i" );
		}
		$response = $this->request( 'POST', array( 'form' => 'cf7:12' ) );
		$this->assertSame( 429, $response->get_status() );
		$this->assertGreaterThan( 0, (int) $response->get_headers()['Retry-After'] );
		$this->assertLessThanOrEqual( 600, (int) $response->get_headers()['Retry-After'] );
	}

	public function test_another_address_still_gets_a_token_when_one_is_limited() {
		$this->with_object_cache();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		for ( $i = 0; $i < 61; $i++ ) {
			$this->request( 'POST', array( 'form' => 'cf7:12' ) );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
		$this->assertSame( 200, $this->request( 'POST', array( 'form' => 'cf7:12' ) )->get_status() );
	}

	public function test_without_a_persistent_object_cache_there_is_no_limit() {
		wp_using_ext_object_cache( false );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 65; $i++ ) {
			$this->assertSame( 200, $this->request( 'POST', array( 'form' => 'cf7:12' ) )->get_status(), "request $i" );
		}
	}

	public function test_the_token_request_writes_no_option_or_transient() {
		$this->with_object_cache();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		global $wpdb;
		$queries_before = $wpdb->num_queries;
		$this->request( 'POST', array( 'form' => 'cf7:12' ) );
		$this->assertSame( $queries_before, $wpdb->num_queries, 'The token request ran a database query.' );
	}

	public function test_get_is_not_a_route() {
		$response = $this->request( 'GET', null );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->as_error()->get_error_code() );
	}
}
