<?php
/**
 * The honeypot: a field people never see and robots fill in (SPEC §6 F2, §5 Must never 4 and 5).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * The field's markup and its check. The name is derived from the site's nonce salt, so it differs
 * per site and never says "spam" or "honeypot". The markup holds nothing that changes over time,
 * so it is safe in a cached page (Must never 3).
 */
final class Honeypot {

	/**
	 * The field's name on this site, e.g. "f3a9c01b2de".
	 */
	public static function name(): string {
		return 'f' . substr( hash_hmac( 'sha256', 'honeypot', wp_salt( 'nonce' ) ), 0, 10 );
	}

	/**
	 * The field's markup. Positioned off-screen rather than display:none, which some robots skip;
	 * out of the tab order and hidden from assistive technology. The input sits inside its label,
	 * so two forms on one page never share an id.
	 */
	public static function field(): string {
		return sprintf(
			'<div class="perfspam-field" aria-hidden="true" style="position:absolute;left:-9999px"><label>%1$s <input type="text" name="%2$s" value="" tabindex="-1" autocomplete="off"></label></div>',
			esc_html__( 'Leave this field empty', 'performant-spam-protection' ),
			esc_attr( self::name() )
		);
	}

	/**
	 * Whether a submission passes: the field is absent or empty. Absent means something else
	 * rendered the form; the token check catches that.
	 *
	 * @param array<string, mixed> $post The submitted fields.
	 */
	public static function passes( array $post ): bool {
		$name = self::name();
		return ! isset( $post[ $name ] ) || '' === $post[ $name ];
	}
}
