<?php
/**
 * Comments: the form is protected, and a comment that fails a check is logged and stopped (SPEC §6 F1, F2, F6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\Comments;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Integrations\Comments.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class CommentsTest extends WP_UnitTestCase {

	/**
	 * The post the comments are sent to.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up() {
		parent::set_up();
		Log::install();
		$this->post_id = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		wp_set_current_user( 0 );
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = str_repeat( 'Agent ', 40 );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_POST = array();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		parent::tear_down();
	}

	/**
	 * The comment form's fields as a visitor's browser sends them: a token issued $age seconds ago.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function form( array $changes = array(), int $age = 10 ): array {
		return array_merge(
			array(
				'comment_post_ID' => $this->post_id,
				'comment_parent'  => 0,
				'author'          => 'Ada',
				'email'           => 'ada@example.com',
				'url'             => 'https://example.com',
				'comment'         => 'A comment ' . wp_generate_password( 8, false ),
				'pass_hint'       => 'never stored',
				Honeypot::name()  => '',
				'perfspam_token'  => Token::issue( Comments::FORM, time() - $age ),
			),
			$changes
		);
	}

	/**
	 * Send the form as wp-comments-post.php does.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return mixed What wp_handle_comment_submission() returned, or the WPDieException.
	 */
	private function send( array $fields ) {
		$_POST = wp_slash( $fields );
		try {
			return wp_handle_comment_submission( $fields );
		} catch ( WPDieException $die ) {
			return $die;
		}
	}

	/**
	 * The comments stored on the test post.
	 */
	private function comment_count(): int {
		return count(
			get_comments(
				array(
					'post_id' => $this->post_id,
					'status'  => 'all',
				)
			)
		);
	}

	public function test_the_comment_form_has_the_honeypot_both_hidden_fields_and_the_marker() {
		ob_start();
		comment_form( array(), $this->post_id );
		$markup = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $markup );
		$this->assertStringContainsString( 'name="perfspam_token"', $markup );
		$this->assertStringContainsString( 'name="perfspam_started"', $markup );
		$this->assertStringContainsString( 'data-perfspam-form="comments"', $markup );
		$this->assertMatchesRegularExpression( '#<form[^>]*>.*data-perfspam-form="comments".*</form>#s', $markup );
	}

	public function test_the_comment_form_can_get_a_token() {
		$this->assertContains( 'comments', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_a_valid_token_after_three_seconds_passes_and_writes_no_row() {
		$result = $this->send( $this->form( array(), 4 ) );

		$this->assertInstanceOf( \WP_Comment::class, $result );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * Each way a comment fails, and the reason it gets.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: int}>
	 */
	public static function failures(): array {
		return array(
			'honeypot'  => array( 'honeypot', array( 'HONEYPOT' => 'filled' ), 10 ),
			'no token'  => array( 'no_token', array( 'perfspam_token' => '' ), 10 ),
			'bad token' => array( 'bad_token', array( 'perfspam_token' => 'not.a-token' ), 10 ),
			'too fast'  => array( 'too_fast', array(), 1 ),
		);
	}

	/**
	 * A comment that fails is stored with its reason and never inserted.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_comment_is_logged_with_its_reason_and_not_inserted( string $reason, array $changes, int $age ) {
		if ( isset( $changes['HONEYPOT'] ) ) {
			$changes = array( Honeypot::name() => $changes['HONEYPOT'] );
		}
		$fields = $this->form( $changes, $age );

		$result = $this->send( $fields );

		$this->assertInstanceOf( WPDieException::class, $result );
		$this->assertSame( 0, $this->comment_count() );
		$log = Log::query();
		$this->assertSame( 1, $log['total'] );
		$row = $log['rows'][0];
		$this->assertSame( $reason, $row['reason'] );
		$this->assertSame( 'comments', $row['form'] );
		$this->assertSame( (string) $this->post_id, $row['form_ref'] );
		$this->assertSame( '203.0.113.7', $row['ip'] );
		$this->assertSame( 100, mb_strlen( $row['ua_short'] ) );
		$this->assertSame(
			array(
				'author'  => 'Ada',
				'email'   => 'ada@example.com',
				'url'     => 'https://example.com',
				'comment' => $fields['comment'],
				'post_id' => $this->post_id,
				'parent'  => 0,
			),
			$row['fields']
		);
		$this->assertStringNotContainsStringIgnoringCase( 'pass', (string) wp_json_encode( $row['fields'] ) );
	}

	public function test_the_visitor_gets_a_403_that_does_not_say_spam() {
		$result = $this->send( $this->form( array( 'perfspam_token' => '' ) ) );

		$this->assertInstanceOf( WPDieException::class, $result );
		$this->assertStringContainsString( 'Your comment could not be sent. Please go back and try again.', $result->getMessage() );
		$this->assertStringNotContainsStringIgnoringCase( 'spam', $result->getMessage() );
	}

	public function test_trackbacks_and_pingbacks_are_not_judged() {
		$_POST = array();
		// Two linkbacks a moment apart would trip WordPress's own flood check.
		remove_all_actions( 'check_comment_flood' );
		foreach ( array( 'trackback', 'pingback' ) as $type ) {
			do_action( 'pre_comment_on_post', $this->post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, fired as wp_handle_comment_submission() does.
			$id = wp_new_comment(
				array(
					'comment_post_ID'      => $this->post_id,
					'comment_author'       => 'Other blog',
					'comment_author_email' => '',
					'comment_author_url'   => 'https://example.org/' . $type,
					'comment_content'      => 'Linked to you: ' . $type,
					'comment_type'         => $type,
				)
			);
			$this->assertIsInt( $id );
		}
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_admin_replies_and_other_direct_inserts_are_not_judged() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST = array( 'action' => 'replyto-comment' );

		$id = wp_new_comment(
			array(
				'comment_post_ID'      => $this->post_id,
				'comment_author'       => 'Admin',
				'comment_author_email' => 'admin@example.com',
				'comment_author_url'   => '',
				'comment_content'      => 'A reply from the Comments screen.',
				'user_id'              => get_current_user_id(),
			)
		);

		$this->assertIsInt( $id );
		$this->assertSame( 0, Log::query()['total'] );
	}
}
