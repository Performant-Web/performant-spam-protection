<?php
/**
 * Not spam: Release and the comments delivery (SPEC §6 F4, §5 Must never 1).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Release and Integrations\Comments::deliver().
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class ReleaseTest extends WP_UnitTestCase {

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
	 * Store a held comment on the post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $text    The comment.
	 * @param string $form    The form.
	 */
	private function held( int $post_id, string $text = 'A real enquiry', string $form = 'comments' ): int {
		return Log::insert(
			array(
				'form'     => $form,
				'form_ref' => (string) $post_id,
				'reason'   => 'too_fast',
				'fields'   => array(
					'author'  => 'Ada Visitor',
					'email'   => 'ada@example.com',
					'url'     => 'https://example.org',
					'comment' => $text,
					'post_id' => $post_id,
					'parent'  => 0,
				),
				'ip'       => '192.0.2.7',
				'ua_short' => 'Firefox',
			)
		);
	}

	/**
	 * The comments on the post, any status.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Comment[]
	 */
	private function comments( int $post_id ): array {
		return get_comments(
			array(
				'post_id' => $post_id,
				'status'  => 'all',
			)
		);
	}

	public function test_releasing_a_held_comment_inserts_it_held_for_moderation_and_marks_the_row_released() {
		update_option( 'comment_moderation', '1' );
		$post_id = self::factory()->post->create();
		$id      = $this->held( $post_id, 'Hello <script>alert(1)</script>there' );

		$this->assertTrue( Release::release( $id ) );

		$comments = $this->comments( $post_id );
		$this->assertCount( 1, $comments );
		$comment = $comments[0];
		$this->assertSame( 'Ada Visitor', $comment->comment_author );
		$this->assertSame( 'ada@example.com', $comment->comment_author_email );
		$this->assertSame( 'https://example.org', $comment->comment_author_url );
		$this->assertSame( 'Hello there', $comment->comment_content, 'kses applies as for any visitor' );
		$this->assertSame( '0', $comment->comment_approved );
		$this->assertSame( '0', $comment->user_id );
		$this->assertSame( '192.0.2.7', $comment->comment_author_IP );
		$this->assertSame( 'released', Log::get( $id )['status'] );
		$this->assertSame( get_current_user_id() > 0, true, 'the admin is still logged in' );
	}

	public function test_the_sites_own_moderation_setting_decides() {
		update_option( 'comment_moderation', '0' );
		update_option( 'comment_previously_approved', '0' );
		$post_id = self::factory()->post->create();
		$this->assertTrue( Release::release( $this->held( $post_id ) ) );
		$this->assertSame( '1', $this->comments( $post_id )[0]->comment_approved );
	}

	public function test_a_second_release_is_not_held() {
		$id = $this->held( self::factory()->post->create() );
		$this->assertTrue( Release::release( $id ) );
		$error = Release::release( $id );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'perfspam_not_held', $error->get_error_code() );
	}

	public function test_an_unknown_form_has_no_delivery() {
		$id    = $this->held( self::factory()->post->create(), 'x', 'gone-plugin' );
		$error = Release::release( $id );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'perfspam_no_delivery', $error->get_error_code() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_a_missing_or_deleted_row_is_not_found() {
		$this->assertSame( 'perfspam_not_found', Release::release( 999999 )->get_error_code() );
		$id = $this->held( self::factory()->post->create() );
		Log::delete( array( $id ) );
		$this->assertSame( 'perfspam_not_found', Release::release( $id )->get_error_code() );
	}

	public function test_a_deleted_or_trashed_post_is_an_error_and_the_row_stays_held() {
		$trashed = self::factory()->post->create();
		$gone    = self::factory()->post->create();
		wp_trash_post( $trashed );
		wp_delete_post( $gone, true );
		foreach ( array( $trashed, $gone ) as $post_id ) {
			$id    = $this->held( $post_id );
			$error = Release::release( $id );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 'The post this comment was for no longer exists.', $error->get_error_message() );
			$this->assertSame( 'held', Log::get( $id )['status'] );
			$this->assertSame( array(), $this->comments( $post_id ) );
		}
	}

	public function test_a_failed_delivery_leaves_the_row_held() {
		Release::register( 'failing', static fn() => new WP_Error( 'nope', 'Could not.' ) );
		$id    = $this->held( self::factory()->post->create(), 'x', 'failing' );
		$error = Release::release( $id );
		$this->assertSame( 'Could not.', $error->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_two_comments_from_one_sender_can_be_released_in_a_row() {
		$post_id = self::factory()->post->create();
		$this->assertTrue( Release::release( $this->held( $post_id, 'First' ) ) );
		$this->assertTrue( Release::release( $this->held( $post_id, 'Second' ) ) );
		$this->assertCount( 2, $this->comments( $post_id ) );
	}
}
