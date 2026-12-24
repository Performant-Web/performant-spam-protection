<?php
/**
 * WordPress comments: protect the comment form, judge each new comment, block and log what fails
 * and deliver one marked Not spam (SPEC §6 F1, F2, F4, F6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Verdict;

/**
 * Only comments sent through the comment form (wp-comments-post.php) are judged: not REST, not
 * replies from the admin screens, not pingbacks or trackbacks. A comment that passes goes on
 * unchanged, to Akismet too, and nothing is written (SPEC §8). One that fails is stored in the
 * log with its reason, never dropped (SPEC §5 Must never 1), and the visitor is stopped.
 */
final class Comments {

	public const FORM = 'comments';

	/**
	 * Whether the comment being processed came from the comment form, set on pre_comment_on_post,
	 * which only wp_handle_comment_submission() fires.
	 *
	 * @var bool
	 */
	private static bool $from_form = false;

	/**
	 * Hook in, from Plugin::boot().
	 */
	public static function register(): void {
		add_filter( 'perfspam_forms', array( self::class, 'add_form' ) );
		add_filter( 'perfspam_form_name', array( self::class, 'name_form' ), 10, 2 );
		add_action( 'comment_form', array( self::class, 'render' ) );
		add_action( 'pre_comment_on_post', array( self::class, 'mark_from_form' ) );
		// Priority 0: Akismet hooks priority 1 and loads first, so 1 would let it see a comment we block.
		add_filter( 'preprocess_comment', array( self::class, 'judge' ), 0 );
		Release::register( self::FORM, array( self::class, 'deliver' ) );
	}

	/**
	 * Let the comment form get a token.
	 *
	 * @param mixed $slugs Integration slugs.
	 * @return array<mixed>
	 */
	public static function add_form( $slugs ): array {
		$slugs   = (array) $slugs;
		$slugs[] = self::FORM;
		return $slugs;
	}

	/**
	 * The name in the log's Form column and filter.
	 *
	 * @param mixed $name The name so far.
	 * @param mixed $form Integration slug.
	 */
	public static function name_form( $name, $form ): string {
		return self::FORM === $form ? __( 'Comments', 'performant-spam-protection' ) : (string) $name;
	}

	/**
	 * Print the honeypot, the hidden fields and the marker inside the comment <form>.
	 */
	public static function render(): void {
		echo Assets::protect( self::FORM ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in Assets and Honeypot.
	}

	/**
	 * Note that the comment on its way is from the comment form.
	 */
	public static function mark_from_form(): void {
		self::$from_form = true;
	}

	/**
	 * Judge a new comment from the comment form; block and log it when it fails.
	 *
	 * @param mixed $commentdata The comment, slashed, as wp_new_comment() passes it.
	 * @return mixed The comment, unchanged.
	 */
	public static function judge( $commentdata ) {
		if ( ! self::$from_form || ! is_array( $commentdata ) ) {
			return $commentdata;
		}
		self::$from_form = false;
		$type            = $commentdata['comment_type'] ?? '';
		if ( '' !== $type && 'comment' !== $type ) {
			return $commentdata;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a public form; the token is the check.
		$verdict = Verdict::judge( self::FORM, wp_unslash( $_POST ) );
		if ( $verdict['pass'] ) {
			return $commentdata;
		}
		self::block( (string) $verdict['reason'], wp_unslash( $commentdata ) );
	}

	/**
	 * Store the comment with its reason, then stop with a 403 that doesn't say why.
	 *
	 * @param string               $reason      Why it was blocked.
	 * @param array<string, mixed> $commentdata The comment, unslashed.
	 * @return never
	 */
	private static function block( string $reason, array $commentdata ) {
		$post_id = (int) ( $commentdata['comment_post_ID'] ?? 0 );
		Log::insert(
			array(
				'form'     => self::FORM,
				'form_ref' => (string) $post_id,
				'reason'   => $reason,
				'fields'   => array(
					'author'  => (string) ( $commentdata['comment_author'] ?? '' ),
					'email'   => (string) ( $commentdata['comment_author_email'] ?? '' ),
					'url'     => (string) ( $commentdata['comment_author_url'] ?? '' ),
					'comment' => (string) ( $commentdata['comment_content'] ?? '' ),
					'post_id' => $post_id,
					'parent'  => (int) ( $commentdata['comment_parent'] ?? 0 ),
				),
				'ip'       => self::server( 'REMOTE_ADDR' ),
				'ua_short' => mb_substr( self::server( 'HTTP_USER_AGENT' ), 0, 100 ),
			)
		);
		wp_die(
			esc_html__( 'Your comment could not be sent. Please go back and try again.', 'performant-spam-protection' ),
			esc_html__( 'Comment not sent', 'performant-spam-protection' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}

	/**
	 * Not spam: insert the stored comment through wp_new_comment(), as the anonymous visitor who sent
	 * it, so kses, duplicate checks and the site's own moderation settings apply as usual (SPEC §6 F4).
	 *
	 * @param array<string, mixed> $row The log row.
	 * @return true|\WP_Error
	 */
	public static function deliver( array $row ) {
		$fields  = (array) $row['fields'];
		$post_id = (int) ( $fields['post_id'] ?? $row['form_ref'] );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return new \WP_Error( 'perfspam_post_gone', __( 'The post this comment was for no longer exists.', 'performant-spam-protection' ) );
		}
		$commentdata = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => (string) ( $fields['author'] ?? '' ),
			'comment_author_email' => (string) ( $fields['email'] ?? '' ),
			'comment_author_url'   => (string) ( $fields['url'] ?? '' ),
			'comment_content'      => (string) ( $fields['comment'] ?? '' ),
			'comment_parent'       => (int) ( $fields['parent'] ?? 0 ),
			'comment_type'         => 'comment',
			'comment_author_IP'    => (string) $row['ip'],
			'comment_agent'        => (string) $row['ua_short'],
			'user_id'              => 0,
		);
		// As the visitor, not the admin: kses filters the content and moderation treats it as theirs.
		$user_id         = get_current_user_id();
		self::$from_form = false; // Our judgement stays off: this comment was already judged.
		wp_set_current_user( 0 );
		// No flood check: releasing two comments from one sender in a row is the admin's doing.
		add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
		try {
			$result = wp_new_comment( wp_slash( $commentdata ), true );
		} finally {
			remove_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
			wp_set_current_user( $user_id );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $result ? true : new \WP_Error( 'perfspam_comment_failed', __( 'The comment could not be saved.', 'performant-spam-protection' ) );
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
