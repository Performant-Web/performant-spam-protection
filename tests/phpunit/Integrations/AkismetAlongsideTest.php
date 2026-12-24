<?php
/**
 * Akismet active alongside us: no double block, no fatal error (SPEC §9, plugin conflict). Skips
 * without Akismet in the plugins folder.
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
 * Covers Integrations\Comments with Akismet's own check running, its HTTP call stubbed.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class AkismetAlongsideTest extends WP_UnitTestCase {

	/**
	 * The Akismet comment-check requests seen.
	 *
	 * @var int
	 */
	private int $checks = 0;

	/**
	 * Akismet requests of any kind seen.
	 *
	 * @var int
	 */
	private int $requests = 0;

	/**
	 * The test post's ID.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'Akismet' ) ) {
			return;
		}
		Log::install();
		$this->post_id = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		wp_set_current_user( 0 );
		update_option( 'wordpress_api_key', 'test' );
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
		add_filter( 'pre_http_request', array( $this, 'stub' ), 10, 3 );
	}

	public function tear_down() {
		global $wpdb;
		remove_filter( 'pre_http_request', array( $this, 'stub' ), 10 );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( 'wordpress_api_key' );
		$_POST = array();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		parent::tear_down();
	}

	/**
	 * Answer Akismet's calls: "not spam", and count its comment checks.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function stub( $pre, $args, $url ) {
		if ( ! str_contains( (string) $url, 'akismet.com' ) ) {
			return $pre;
		}
		++$this->requests;
		if ( str_contains( (string) $url, 'comment-check' ) ) {
			++$this->checks;
		}
		return array(
			'headers'  => array(),
			'body'     => 'false',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Send the form as wp-comments-post.php does.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @return mixed The comment, or the WPDieException.
	 */
	private function send( array $changes = array() ) {
		$fields = array_merge(
			array(
				'comment_post_ID' => $this->post_id,
				'comment_parent'  => 0,
				'author'          => 'Ada',
				'email'           => 'ada@example.com',
				'url'             => '',
				'comment'         => 'A comment ' . wp_generate_password( 8, false ),
				Honeypot::name()  => '',
				'perfspam_token'  => Token::issue( Comments::FORM, time() - 10 ),
			),
			$changes
		);
		$_POST  = wp_slash( $fields );
		try {
			return wp_handle_comment_submission( $fields );
		} catch ( WPDieException $die ) {
			return $die;
		}
	}

	public function test_a_robot_comment_gives_one_log_row_and_is_not_also_marked_spam() {
		$this->akismet_only();
		$result = $this->send( array( Honeypot::name() => 'http://spam.example' ) );

		$this->assertInstanceOf( WPDieException::class, $result );
		$this->assertSame( 1, Log::query()['total'] );
		// We judge before Akismet's own hook (priority 1), so it is never asked about a comment we block.
		$this->assertSame( 0, $this->requests );
		$this->assertSame( 0, (int) wp_count_comments( $this->post_id )->spam );
		$this->assertSame( 0, (int) wp_count_comments( $this->post_id )->total_comments );
	}

	public function test_a_real_visitors_comment_reaches_akismets_own_check_unchanged() {
		$this->akismet_only();
		$result = $this->send();

		$this->assertInstanceOf( \WP_Comment::class, $result );
		$this->assertSame( 1, $this->checks );
		$this->assertSame( 0, Log::query()['total'] );
		$this->assertNotSame( 'spam', wp_get_comment_status( $result ) );
	}

	private function akismet_only(): void {
		if ( ! class_exists( 'Akismet' ) ) {
			$this->markTestSkipped( 'Akismet is not loaded: put akismet/akismet.php in the plugins folder.' );
		}
	}
}
