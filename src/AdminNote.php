<?php
/**
 * The one-line "Protection is active" note under a protected form, for admins only (SPEC §12.2 F10).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use Performant\SpamProtection\Admin\LogScreen;

/**
 * Decides whether the note is printed for the current user and builds it. Assets::protect() appends
 * it to the markup it returns. A visitor gets nothing, so a cached page for visitors is unchanged.
 */
final class AdminNote {

	/** The option the Settings checkbox writes: absent means on, '0' means off. Autoloaded. */
	public const OPTION = 'perfspam_admin_note';

	/**
	 * The note for a form, or an empty string when this request should not show it.
	 *
	 * @param string $form The form, e.g. "comments".
	 */
	public static function html( string $form ): string {
		if ( ! self::shows( $form ) ) {
			return '';
		}
		return sprintf(
			'<p class="perfspam-admin-note">%s <a href="%s">%s</a></p>',
			esc_html__( 'Spam Protection is active on this form.', 'performant-spam-protection' ),
			esc_url( LogScreen::url() . '&tab=settings' ),
			esc_html__( 'Settings → Spam Protection', 'performant-spam-protection' )
		);
	}

	/**
	 * Whether every condition holds. The cheap ones run first; no query for a visitor.
	 *
	 * @param string $form The form id.
	 */
	private static function shows( string $form ): bool {
		if ( ! did_action( 'set_current_user' ) || self::is_off() || self::not_a_page() ) {
			return false;
		}
		if ( ! current_user_can( LogScreen::capability() ) ) {
			return false;
		}
		/**
		 * Filters whether the "Spam Protection is active" note is printed with a protected form.
		 *
		 * @param bool   $show Default true.
		 * @param string $form The form id.
		 */
		return (bool) apply_filters( 'perfspam_show_admin_note', true, $form );
	}

	/**
	 * What the Settings checkbox saves: '1' or '0' only. Anything but a ticked box (or the value 1)
	 * saves '0', so a stored value never means "on" by accident.
	 *
	 * @param mixed $input The submitted value.
	 */
	public static function sanitize( $input ): string {
		return ( true === $input || '1' === $input || 1 === $input ) ? '1' : '0';
	}

	/**
	 * The option is off. Read from the autoloaded options, so it costs no query.
	 */
	private static function is_off(): bool {
		$all = wp_load_alloptions();
		return isset( $all[ self::OPTION ] ) && '0' === (string) $all[ self::OPTION ];
	}

	/**
	 * A feed, a REST request, an AJAX call or cron: not a page a person looks at.
	 */
	private static function not_a_page(): bool {
		$rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() );
		return $rest || wp_doing_ajax() || wp_doing_cron() || is_feed();
	}
}
