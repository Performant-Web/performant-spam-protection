<?php
/**
 * WordPress comments: protect the comment form, judge each new comment, block and log what fails
 * (SPEC §6 F1, F2, F6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Integrations;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Log;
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
		add_action( 'comment_form', array( self::class, 'render' ) );
		add_action( 'pre_comment_on_post', array( self::class, 'mark_from_form' ) );
		// Priority 1: before Akismet and anything else that looks at the comment.
		add_filter( 'preprocess_comment', array( self::class, 'judge' ), 1 );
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
	 * A request header or server value, as plain text.
	 *
	 * @param string $key E.g. REMOTE_ADDR.
	 */
	private static function server( string $key ): string {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';
	}
}
