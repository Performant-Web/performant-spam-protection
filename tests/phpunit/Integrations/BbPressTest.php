<?php
/**
 * The bbPress integration: the new-topic and new-reply forms are protected, a post that fails a check is logged and
 * not saved, and Not spam inserts it under bbPress's own moderation (SPEC §6 F1, F4). Skips without
 * bbPress (bin/dev up FORM_PLUGINS=on).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\BbPress;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Token;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers Integrations\BbPress.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class BbPressTest extends WP_UnitTestCase {

	/**
	 * The test forum's ID.
	 *
	 * @var int
	 */
	private int $forum_id = 0;

	/**
	 * The test topic's ID.
	 *
	 * @var int
	 */
	private int $topic_id = 0;

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'bbpress' ) ) {
			return;
		}
		Log::install();
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
		$user                       = self::factory()->user->create();
		bbp_set_user_role( $user, bbp_get_keymaster_role() );
		wp_set_current_user( $user );
		$this->forum_id = (int) bbp_insert_forum( array( 'post_title' => 'Forum' ) );
		$this->topic_id = (int) bbp_insert_topic(
			array(
				'post_parent'  => $this->forum_id,
				'post_title'   => 'Topic',
				'post_content' => 'First post',
			),
			array( 'forum_id' => $this->forum_id )
		);
		// bbPress's nonce check compares the requested URL with the home URL.
		add_filter( 'bbp_verify_nonce_request_url', static fn() => home_url( '/' ) );
		bbpress()->errors = new \WP_Error();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( 'moderation_keys' );
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['HTTP_USER_AGENT'], $GLOBALS['wp_query']->bbp_is_topic_edit, $GLOBALS['wp_query']->bbp_is_reply_edit );
		parent::tear_down();
	}

	/**
	 * Each way a post fails, and the reason it gets.
	 *
	 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: int}>
	 */
	public static function failures(): array {
		$cases = array();
		foreach ( array( BbPress::TOPIC, BbPress::REPLY ) as $slug ) {
			$cases[ "$slug honeypot filled" ] = array( $slug, 'honeypot', array( 'honeypot' => 'http://spam.example' ), 10 );
			$cases[ "$slug too fast" ]        = array( $slug, 'too_fast', array(), 1 );
			$cases[ "$slug no token" ]        = array( $slug, 'no_token', array( 'perfspam_token' => '' ), 10 );
			$cases[ "$slug bad token" ]       = array( $slug, 'bad_token', array( 'perfspam_token' => 'forged.token' ), 10 );
		}
		return $cases;
	}

	public function test_the_new_topic_and_reply_forms_have_the_honeypot_both_hidden_fields_and_the_marker() {
		$this->bbpress_only();
		$topic = $this->render( 'bbp_theme_before_topic_form_submit_wrapper', $this->forum_id );
		$reply = $this->render( 'bbp_theme_before_reply_form_submit_wrapper', $this->topic_id );

		foreach ( array( $topic, $reply ) as $html ) {
			$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
			$this->assertStringContainsString( 'name="perfspam_token"', $html );
			$this->assertStringContainsString( 'name="perfspam_started"', $html );
		}
		$this->assertStringContainsString( 'data-perfspam-form="bbp_topic:' . $this->forum_id . '"', $topic );
		$this->assertStringContainsString( 'data-perfspam-form="bbp_reply:' . $this->topic_id . '"', $reply );
	}

	public function test_the_edit_forms_are_not_protected() {
		$this->bbpress_only();
		$this->assertSame( '', $this->render( 'bbp_theme_before_topic_form_submit_wrapper', $this->forum_id, true ) );
		$this->assertSame( '', $this->render( 'bbp_theme_before_reply_form_submit_wrapper', $this->topic_id, true ) );
	}

	public function test_a_passing_topic_and_reply_are_inserted_and_write_no_row() {
		$this->bbpress_only();
		$topic = $this->submit( BbPress::TOPIC, $this->post( BbPress::TOPIC ) );
		$reply = $this->submit( BbPress::REPLY, $this->post( BbPress::REPLY ) );

		$this->assertGreaterThan( 0, $topic );
		$this->assertSame( 'Hello from Ada bbp_topic', get_post_field( 'post_content', $topic ) );
		$this->assertGreaterThan( 0, $reply );
		$this->assertSame( $this->topic_id, (int) get_post_field( 'post_parent', $reply ) );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A post that fails gets bbPress's error, is not inserted, and writes one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $slug    bbp_topic or bbp_reply.
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_post_is_not_inserted_and_is_logged( string $slug, string $reason, array $changes, int $age ) {
		$this->bbpress_only();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$this->assertSame( 0, $this->submit( $slug, $this->post( $slug, $changes, $age ) ) );

		$this->assertSame(
			'<strong>Error</strong>: Your post could not be sent. Please try again.',
			bbpress()->errors->get_error_message( 'perfspam_blocked' )
		);
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( $slug, $rows[0]['form'] );
		$ref = BbPress::TOPIC === $slug ? $this->forum_id : $this->topic_id;
		$this->assertSame( (string) $ref, $rows[0]['form_ref'] );
		$this->assertSame( 'Hello from Ada ' . $slug, $rows[0]['fields']['content'] );
		$this->assertSame( get_current_user_id(), (int) $rows[0]['fields']['user_id'] );
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
	}

	public function test_not_spam_on_a_held_topic_inserts_it_with_bbpress_moderation_status() {
		$this->bbpress_only();
		update_option( 'moderation_keys', 'cheap pills' );
		$held = $this->held( BbPress::TOPIC, 'Buy cheap pills here' );
		$open = $this->held( BbPress::TOPIC, 'Ada\'s ordinary question \o/' );

		$this->assertTrue( Release::release( $held ) );
		$this->assertTrue( Release::release( $open ) );
		$this->assertSame( 'released', Log::get( $held )['status'] );
		$this->assertSame( bbp_get_pending_status_id(), $this->status_of( 'Buy cheap pills here', bbp_get_topic_post_type() ) );
		$this->assertSame( bbp_get_public_status_id(), $this->status_of( 'Ada\'s ordinary question \o/', bbp_get_topic_post_type() ) );
	}

	public function test_not_spam_on_a_held_reply_inserts_it_with_bbpress_moderation_status() {
		$this->bbpress_only();
		update_option( 'moderation_keys', 'cheap pills' );
		$held = $this->held( BbPress::REPLY, 'Buy cheap pills here' );
		$open = $this->held( BbPress::REPLY, 'Ada\'s ordinary answer \o/' );

		$this->assertTrue( Release::release( $held ) );
		$this->assertTrue( Release::release( $open ) );
		$this->assertSame( 'released', Log::get( $open )['status'] );
		$this->assertSame( bbp_get_pending_status_id(), $this->status_of( 'Buy cheap pills here', bbp_get_reply_post_type() ) );
		$this->assertSame( bbp_get_public_status_id(), $this->status_of( 'Ada\'s ordinary answer \o/', bbp_get_reply_post_type() ) );
		$reply = $this->id_of( 'Ada\'s ordinary answer \o/', bbp_get_reply_post_type() );
		$this->assertSame( 'Ada', get_post_meta( $reply, '_bbp_anonymous_name', true ) );
		$this->assertSame( '203.0.113.7', get_post_meta( $reply, '_bbp_author_ip', true ) );
	}

	public function test_not_spam_for_a_deleted_topic_returns_the_error_and_the_row_stays_held() {
		$this->bbpress_only();
		$id = $this->held( BbPress::REPLY, 'Too late' );
		wp_delete_post( $this->topic_id, true );

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The forum or topic this post was for no longer exists or is closed.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_without_bbpress_no_hooks_are_added() {
		if ( function_exists( 'bbpress' ) ) {
			$this->markTestSkipped( 'bbPress is loaded on this stack.' );
		}
		$this->assertFalse( has_action( 'bbp_new_topic_pre_extras' ) );
		$this->assertFalse( has_action( 'bbp_new_reply_pre_extras' ) );
		$this->assertFalse( has_action( 'bbp_theme_before_topic_form_submit_wrapper' ) );
		$this->assertFalse( has_action( 'bbp_theme_before_reply_form_submit_wrapper' ) );
		$this->assertNotContains( BbPress::TOPIC, apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_log_screen_names_the_forms() {
		$this->bbpress_only();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'bbPress topics', LogTable::form_name( BbPress::TOPIC ) );
		$this->assertSame( 'bbPress replies', LogTable::form_name( BbPress::REPLY ) );
	}

	/**
	 * What a form hook prints, in the context of the forum or topic.
	 *
	 * @param string $hook The form hook.
	 * @param int    $id   The forum or topic ID.
	 * @param bool   $edit Whether it is the edit form.
	 */
	private function render( string $hook, int $id, bool $edit = false ): string {
		$this->go_to( get_permalink( $id ) );
		$GLOBALS['wp_query']->bbp_is_topic_edit = $edit;
		$GLOBALS['wp_query']->bbp_is_reply_edit = $edit;
		ob_start();
		do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- bbPress's hook.
		return (string) ob_get_clean();
	}

	/**
	 * The form as a browser sends it: a token issued $age seconds ago.
	 *
	 * @param string               $slug    bbp_topic or bbp_reply.
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function post( string $slug, array $changes = array(), int $age = 10 ): array {
		$topic = BbPress::TOPIC === $slug;
		$ref   = $topic ? $this->forum_id : $this->topic_id;
		$base  = $topic
			? array(
				'bbp_topic_title'   => 'A topic',
				'bbp_topic_content' => 'Hello from Ada bbp_topic',
				'bbp_forum_id'      => (string) $this->forum_id,
			)
			: array(
				'bbp_reply_content' => 'Hello from Ada bbp_reply',
				'bbp_topic_id'      => (string) $this->topic_id,
			);
		$base += array(
			Honeypot::name()   => '',
			'perfspam_token'   => Token::issue( $slug . ':' . $ref, time() - $age ),
			'perfspam_started' => '1',
		);
		return array_merge( $base, $changes );
	}

	/**
	 * Run bbPress's new-topic or new-reply handler; stop it before its redirect (which exits).
	 *
	 * @param string               $slug   bbp_topic or bbp_reply.
	 * @param array<string, mixed> $fields The form's fields.
	 * @return int The new post's ID, 0 when none was inserted.
	 */
	private function submit( string $slug, array $fields ): int {
		$kind     = BbPress::TOPIC === $slug ? 'topic' : 'reply';
		$_POST    = wp_slash( $fields + array( '_wpnonce' => wp_create_nonce( "bbp-new-{$kind}" ) ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is in it, for bbPress to check.
		$stop     = static function ( $id ) {
			throw new RuntimeException( esc_html( (string) $id ) );
		};
		add_action( "bbp_new_{$kind}_post_extras", $stop );
		try {
			call_user_func( "bbp_new_{$kind}_handler", "bbp-new-{$kind}" );
		} catch ( RuntimeException $inserted ) {
			return (int) $inserted->getMessage();
		} finally {
			remove_action( "bbp_new_{$kind}_post_extras", $stop );
		}
		return 0;
	}

	/**
	 * A held row from an anonymous poster, as judge() stores it.
	 *
	 * @param string $slug    bbp_topic or bbp_reply.
	 * @param string $content The post's content.
	 * @return int The row's ID.
	 */
	private function held( string $slug, string $content ): int {
		$author = array(
			'user_id' => 0,
			'name'    => 'Ada',
			'email'   => 'ada@example.com',
			'website' => '',
		);
		$fields = BbPress::TOPIC === $slug
			? array(
				'title'    => $content,
				'content'  => $content,
				'tags'     => '',
				'forum_id' => $this->forum_id,
			)
			: array(
				'content'  => $content,
				'topic_id' => $this->topic_id,
				'reply_to' => 0,
			);
		return (int) Log::insert(
			array(
				'form'     => $slug,
				'form_ref' => (string) ( $fields['forum_id'] ?? $fields['topic_id'] ),
				'reason'   => 'no_token',
				'fields'   => $fields + $author,
				'ip'       => '203.0.113.7',
				'ua_short' => 'Mozilla/5.0 Test',
			)
		);
	}

	/**
	 * The status of the post of this type whose content is exactly the text.
	 *
	 * @param string $content The content.
	 * @param string $type    The post type.
	 */
	private function status_of( string $content, string $type ): string {
		return (string) get_post_status( $this->id_of( $content, $type ) );
	}

	/**
	 * The ID of the post of this type whose content is exactly the text.
	 *
	 * @param string $content The content.
	 * @param string $type    The post type.
	 */
	private function id_of( string $content, string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_content = %s", $type, $content ) );
	}

	private function bbpress_only(): void {
		if ( ! function_exists( 'bbpress' ) ) {
			$this->markTestSkipped( 'bbPress is not loaded: run bin/dev up FORM_PLUGINS=on.' );
		}
	}
}
