<?php
/**
 * The bbPress integration: protect the new-topic and new-reply forms, block and log what fails, and deliver one
 * marked Not spam as a topic or reply under bbPress's own moderation rules (SPEC §6 F1, F4).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Verdict;
use WP_Error;

/**
 * Loaded by Plugin::boot() only when bbPress is active. A post that passes goes on unchanged and
 * nothing is written (SPEC §8). One that fails gets a bbPress error, so bbPress saves nothing, and
 * it is stored in the log with its reason (SPEC §5 Must never 1). The edit forms are left alone.
 */
final class BbPress {

	public const TOPIC = 'bbp_topic';
	public const REPLY = 'bbp_reply';

	/**
	 * Hooks checked against bbPress 2.6.24: bbp_theme_before_{topic,reply}_form_submit_wrapper,
	 * fired inside form-topic.php and form-reply.php before the submit button; and
	 * bbp_new_topic_pre_extras ($forum_id) and bbp_new_reply_pre_extras ($topic_id, $forum_id),
	 * fired in the new-post handlers after bbPress's own checks and just before "bail if errors".
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_forms' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'bbp_theme_before_topic_form_submit_wrapper', array( self::class, 'render_topic' ) );
		add_action( 'bbp_theme_before_reply_form_submit_wrapper', array( self::class, 'render_reply' ) );
		add_action( 'bbp_new_topic_pre_extras', array( self::class, 'judge_topic' ) );
		add_action( 'bbp_new_reply_pre_extras', array( self::class, 'judge_reply' ) );
		Release::register( self::TOPIC, array( self::class, 'deliver_topic' ) );
		Release::register( self::REPLY, array( self::class, 'deliver_reply' ) );
	}

	/**
	 * Let the forms get a token.
	 *
	 * @param mixed $slugs Integration slugs.
	 * @return array<mixed>
	 */
	public static function add_forms( $slugs ): array {
		$slugs   = (array) $slugs;
		$slugs[] = self::TOPIC;
		$slugs[] = self::REPLY;
		return $slugs;
	}

	/**
	 * The names in the log's Form column and filter.
	 *
	 * @param mixed $name The name so far.
	 * @param mixed $form Integration slug.
	 */
	public static function name_form( $name, $form ): string {
		if ( self::TOPIC === $form ) {
			return __( 'bbPress topics', 'performant-spam-protection' );
		}
		if ( 'bbpress' === $form ) { // Its switch on the Settings tab, for both forms.
			return __( 'bbPress', 'performant-spam-protection' );
		}
		return self::REPLY === $form ? __( 'bbPress replies', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Protect the new-topic form, never the edit form. A form with no forum yet (the forum is picked
	 * in a dropdown) is protected as forum 0.
	 */
	public static function render_topic(): void {
		if ( ! bbp_is_topic_edit() ) {
			echo Assets::protect( self::TOPIC . ':' . (int) bbp_get_forum_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assets::protect() escapes its markup.
		}
	}

	/**
	 * Protect the new-reply form, never the edit form.
	 */
	public static function render_reply(): void {
		if ( ! bbp_is_reply_edit() ) {
			echo Assets::protect( self::REPLY . ':' . (int) bbp_get_topic_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assets::protect() escapes its markup.
		}
	}

	/**
	 * Judge a new topic before bbPress inserts it.
	 *
	 * @param mixed $forum_id The forum it is for.
	 */
	public static function judge_topic( $forum_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- bbPress checked its nonce; the token is our check.
		$post   = wp_unslash( $_POST );
		$fields = array(
			'title'    => (string) ( $post['bbp_topic_title'] ?? '' ),
			'content'  => (string) ( $post['bbp_topic_content'] ?? '' ),
			'tags'     => (string) ( $post['bbp_topic_tags'] ?? '' ),
			'forum_id' => (int) $forum_id,
		);
		self::judge( self::TOPIC, (int) $forum_id, $fields, $post );
	}

	/**
	 * Judge a new reply before bbPress inserts it.
	 *
	 * @param mixed $topic_id The topic it is for.
	 */
	public static function judge_reply( $topic_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- bbPress checked its nonce; the token is our check.
		$post   = wp_unslash( $_POST );
		$fields = array(
			'content'  => (string) ( $post['bbp_reply_content'] ?? '' ),
			'topic_id' => (int) $topic_id,
			'reply_to' => (int) ( $post['bbp_reply_to'] ?? 0 ),
		);
		self::judge( self::REPLY, (int) $topic_id, $fields, $post );
	}

	/**
	 * Judge a post; on a fail, log it and add a bbPress error so the handler stops before saving.
	 * A post bbPress has already refused (its nonce, flood or blocklist checks) is left to it.
	 *
	 * @param string               $slug   self::TOPIC or self::REPLY.
	 * @param int                  $ref    The forum or topic ID.
	 * @param array<string, mixed> $fields What to store.
	 * @param mixed                $post   The request, unslashed.
	 */
	private static function judge( string $slug, int $ref, array $fields, $post ): void {
		$post = is_array( $post ) ? $post : array();
		if ( bbp_has_errors() ) {
			return;
		}
		$verdict = Verdict::judge( $slug . ':' . $ref, $post );
		// The topic form without a fixed forum was given its token as forum 0 (see render_topic()).
		if ( ! $verdict['pass'] && 'bad_token' === $verdict['reason'] && self::TOPIC === $slug ) {
			$fallback = Verdict::judge( $slug . ':0', $post );
			$verdict  = $fallback['pass'] || 'bad_token' !== $fallback['reason'] ? $fallback : $verdict;
		}
		if ( $verdict['pass'] ) {
			return;
		}
		Log::insert(
			array(
				'form'     => $slug,
				'form_ref' => (string) $ref,
				'reason'   => (string) $verdict['reason'],
				'fields'   => $fields + self::author( $post ),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		bbp_add_error( 'perfspam_blocked', __( '<strong>Error</strong>: Your post could not be sent. Please try again.', 'performant-spam-protection' ) );
	}

	/**
	 * Who sent it: the user ID when logged in, otherwise the name, email and website they gave.
	 *
	 * @param array<mixed> $post The request, unslashed.
	 * @return array<string, mixed>
	 */
	private static function author( array $post ): array {
		$user_id = get_current_user_id();
		if ( $user_id ) {
			return array( 'user_id' => $user_id );
		}
		return array(
			'user_id' => 0,
			'name'    => (string) ( $post['bbp_anonymous_name'] ?? '' ),
			'email'   => (string) ( $post['bbp_anonymous_email'] ?? '' ),
			'website' => (string) ( $post['bbp_anonymous_website'] ?? '' ),
		);
	}

	/**
	 * Not spam for a topic: insert it with bbp_insert_topic(), pending or public as bbPress's own
	 * moderation check decides for a passing post (SPEC §6 F4).
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver_topic( array $row ) {
		$fields   = (array) $row['fields'];
		$forum_id = (int) ( $fields['forum_id'] ?? $row['form_ref'] );
		$forum    = $forum_id > 0 ? bbp_get_forum( $forum_id ) : null;
		if ( ! $forum || 'trash' === $forum->post_status || bbp_is_forum_closed( $forum_id ) ) {
			return self::gone();
		}
		return self::as_poster(
			$row,
			static function ( int $author, array $anonymous ) use ( $fields, $forum_id ) {
				$title   = (string) apply_filters( 'bbp_new_topic_pre_title', wp_slash( (string) ( $fields['title'] ?? '' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- bbPress's own filter, for its kses.
				$content = (string) apply_filters( 'bbp_new_topic_pre_content', wp_slash( (string) ( $fields['content'] ?? '' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- bbPress's own filter, for its kses.
				$status  = bbp_check_for_moderation( $anonymous, $author, $title, $content ) ? bbp_get_public_status_id() : bbp_get_pending_status_id();
				$data    = compact( 'title', 'content', 'status' ) + array( 'parent' => $forum_id );
				$id      = bbp_insert_topic( self::post_data( $data, $author ), array( 'forum_id' => $forum_id ) );
				if ( $id && bbp_allow_topic_tags() && '' !== (string) ( $fields['tags'] ?? '' ) ) {
					wp_set_post_terms( (int) $id, (string) $fields['tags'], bbp_get_topic_tag_tax_id() );
				}
				return $id;
			}
		);
	}

	/**
	 * Not spam for a reply: insert it with bbp_insert_reply(), pending when the topic is pending or
	 * bbPress's own moderation check says so, as for a passing post (SPEC §6 F4).
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|WP_Error
	 */
	public static function deliver_reply( array $row ) {
		$fields   = (array) $row['fields'];
		$topic_id = (int) ( $fields['topic_id'] ?? $row['form_ref'] );
		$topic    = $topic_id > 0 ? bbp_get_topic( $topic_id ) : null;
		if ( ! $topic || 'trash' === $topic->post_status || bbp_is_topic_closed( $topic_id ) ) {
			return self::gone();
		}
		return self::as_poster(
			$row,
			static function ( int $author, array $anonymous ) use ( $fields, $topic_id ) {
				$content = (string) apply_filters( 'bbp_new_reply_pre_content', wp_slash( (string) ( $fields['content'] ?? '' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- bbPress's own filter, for its kses.
				$pending = bbp_is_topic_pending( $topic_id ) || ! bbp_check_for_moderation( $anonymous, $author, '', $content );
				$status  = $pending ? bbp_get_pending_status_id() : bbp_get_public_status_id();
				$data    = array(
					'title'   => '',
					'content' => $content,
					'status'  => $status,
					'parent'  => $topic_id,
				);
				$meta    = array(
					'topic_id' => $topic_id,
					'forum_id' => (int) bbp_get_topic_forum_id( $topic_id ),
					'reply_to' => (int) ( $fields['reply_to'] ?? 0 ),
				);
				return bbp_insert_reply( self::post_data( $data, $author ), $meta );
			}
		);
	}

	/**
	 * Run an insert as the poster, not the admin, so bbPress's kses and moderation treat the post as
	 * theirs; then put the admin back. Title and content go in slashed, as bbPress's handlers pass
	 * them from $_POST to its filters and wp_insert_post(). bbPress records the current request's IP on insert, so the
	 * poster's IP and, when anonymous, who they said they are, are written afterwards.
	 *
	 * @param array<string, mixed> $row    The log row.
	 * @param callable             $insert Gets the author ID and anonymous data; returns the new post ID.
	 * @return true|WP_Error
	 */
	private static function as_poster( array $row, callable $insert ) {
		$fields    = (array) $row['fields'];
		$author    = (int) ( $fields['user_id'] ?? 0 );
		$author    = $author && get_userdata( $author ) ? $author : 0;
		$anonymous = $author ? array() : array(
			'bbp_anonymous_name'    => (string) ( $fields['name'] ?? '' ),
			'bbp_anonymous_email'   => (string) ( $fields['email'] ?? '' ),
			'bbp_anonymous_website' => (string) ( $fields['website'] ?? '' ),
		);
		$admin     = get_current_user_id();
		wp_set_current_user( $author );
		try {
			$id = (int) $insert( $author, $anonymous );
		} finally {
			wp_set_current_user( $admin );
		}
		if ( ! $id ) {
			return new WP_Error( 'perfspam_bbpress_failed', __( 'bbPress could not save the post.', 'performant-spam-protection' ) );
		}
		update_post_meta( $id, '_bbp_author_ip', (string) $row['ip'] );
		if ( $anonymous ) {
			bbp_update_anonymous_post_author( $id, $anonymous, (string) get_post_type( $id ) );
		}
		return true;
	}

	/**
	 * The post's data for bbp_insert_topic() or bbp_insert_reply().
	 *
	 * @param array<string, mixed> $data   Title, content, status and parent.
	 * @param int                  $author The poster's user ID, 0 when anonymous.
	 * @return array<string, mixed>
	 */
	private static function post_data( array $data, int $author ): array {
		return array(
			'post_author'  => $author,
			'post_title'   => $data['title'],
			'post_content' => $data['content'],
			'post_status'  => $data['status'],
			'post_parent'  => $data['parent'],
		);
	}

	/**
	 * The error when the forum or topic is gone or closed; the row stays held.
	 */
	private static function gone(): WP_Error {
		return new WP_Error( 'perfspam_bbpress_gone', __( 'The forum or topic this post was for no longer exists or is closed.', 'performant-spam-protection' ) );
	}

	/**
	 * A request header or server value, as plain text.
	 *
	 * @param string $key E.g. REMOTE_ADDR.
	 */
	private static function server( string $key ): string {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';
	}
}
