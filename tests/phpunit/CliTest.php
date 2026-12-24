<?php
/**
 * WP-CLI: wp performant-spam list and release (SPEC §6 F8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Cli;
use Performant\SpamProtection\Log;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers the command's logic: the rows it lists, their shape, and the release messages. The WP_CLI
 * output calls are thin wrappers around these and are checked on the dev site.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class CliTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * Store one blocked row.
	 *
	 * @param string $form   Form slug.
	 * @param string $reason Reason.
	 * @param string $text   A value in the submission.
	 */
	private function row( string $form = 'comments', string $reason = 'too_fast', string $text = 'A real enquiry' ): int {
		return Log::insert(
			array(
				'form'     => $form,
				'form_ref' => '1',
				'reason'   => $reason,
				'fields'   => array(
					'author'  => 'Ada Visitor',
					'email'   => 'ada@example.com',
					'comment' => $text,
					'post_id' => 1,
					'parent'  => 0,
				),
				'ip'       => '192.0.2.7',
				'ua_short' => 'Firefox',
			)
		);
	}

	public function test_lists_held_rows_newest_first(): void {
		$first  = $this->row();
		$second = $this->row();

		$rows = Cli::held();

		$this->assertIsArray( $rows );
		$this->assertSame( array( $second, $first ), array_column( $rows, 'id' ) );
	}

	public function test_lists_only_held_rows(): void {
		$held     = $this->row();
		$released = $this->row();
		Log::set_status( $released, 'released' );

		$this->assertSame( array( $held ), array_column( Cli::held(), 'id' ) );
	}

	public function test_filters_by_form_and_reason(): void {
		$this->row( 'comments', 'too_fast' );
		$wanted = $this->row( 'registration', 'honeypot' );
		$this->row( 'registration', 'too_fast' );

		$by_form = Cli::held( 'registration' );
		$this->assertCount( 2, $by_form );

		$this->assertSame( array( $wanted ), array_column( Cli::held( 'registration', 'honeypot' ), 'id' ) );
	}

	public function test_lists_every_held_row_across_pages(): void {
		for ( $i = 0; $i < 150; $i++ ) {
			$this->row();
		}

		$this->assertCount( 150, Cli::held() );
	}

	public function test_unknown_reason_is_an_error(): void {
		$result = Cli::held( '', 'bored' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'Unknown reason "bored". Use one of: honeypot, no_token, bad_token, too_fast.', $result->get_error_message() );
	}

	public function test_table_format_has_the_five_columns_and_a_short_summary(): void {
		$this->row( 'comments', 'too_fast', str_repeat( 'long text ', 40 ) );

		$rows = Cli::format( Cli::held(), 'table' );

		$this->assertSame( array( 'id', 'time', 'form', 'reason', 'summary' ), array_keys( $rows[0] ) );
		$this->assertSame( 'comments', $rows[0]['form'] );
		$this->assertLessThanOrEqual( 80, mb_strlen( $rows[0]['summary'] ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $rows[0]['time'] );
	}

	public function test_json_format_has_fields_and_no_summary(): void {
		$this->row();

		$rows = Cli::format( Cli::held(), 'json' );

		$this->assertArrayNotHasKey( 'summary', $rows[0] );
		$this->assertSame( 'Ada Visitor', $rows[0]['fields']->author );
	}

	public function test_no_rows_formats_as_an_empty_list(): void {
		$this->assertSame( array(), Cli::format( Cli::held(), 'json' ) );
	}

	public function test_unknown_format_is_an_error(): void {
		$this->assertInstanceOf( WP_Error::class, Cli::check_format( 'xml' ) );
		$this->assertTrue( Cli::check_format( 'csv' ) );
	}

	public function test_parse_id_accepts_only_positive_numbers(): void {
		$this->assertSame( 12, Cli::parse_id( '12' ) );
		$this->assertSame( 0, Cli::parse_id( 'abc' ) );
		$this->assertSame( 0, Cli::parse_id( '-3' ) );
		$this->assertSame( 0, Cli::parse_id( '' ) );
	}

	public function test_release_delivers_a_held_comment(): void {
		$post_id = self::factory()->post->create();
		$id      = Log::insert(
			array(
				'form'     => 'comments',
				'form_ref' => (string) $post_id,
				'reason'   => 'too_fast',
				'fields'   => array(
					'author'  => 'Ada Visitor',
					'email'   => 'ada@example.com',
					'comment' => 'A real enquiry',
					'post_id' => $post_id,
					'parent'  => 0,
				),
				'ip'       => '192.0.2.7',
				'ua_short' => 'Firefox',
			)
		);

		$result = Cli::release_row( $id );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( "Delivered submission {$id}.", $result['message'] );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_release_of_a_delivered_row_is_an_error(): void {
		$id = $this->row( 'comments' );
		Log::set_status( $id, 'released' );

		$result = Cli::release_row( $id );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'That submission has already been delivered.', $result['message'] );
	}

	public function test_release_of_an_unknown_id_is_an_error(): void {
		$result = Cli::release_row( 999999 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'That submission was not found.', $result['message'] );
	}
}
