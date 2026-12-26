<?php
/**
 * The markup a protected form gets, and the one script that fills it in (SPEC §6 F2, §7 Script, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use Performant\SpamProtection\Rest\TokenRoute;

/**
 * An integration calls protect() while it renders its form. That adds the hidden fields and the
 * marker, and enqueues the script, which is printed only on pages that have a protected form
 * (SPEC §5 Must never 6). The script asks for a token the first time the visitor uses the form,
 * never when the page is built, so a cached page keeps working (SPEC §5 Must never 3).
 */
final class Assets {

	public const HANDLE = 'perfspam-protect';

	/**
	 * The markup an integration prints inside its <form>: the honeypot, the two hidden fields the
	 * script fills, and a marker naming the form. Nothing in it changes over time, so it is safe to
	 * cache. Calling it also enqueues the script.
	 *
	 * @param string $form The form, e.g. "cf7:12" or "comments".
	 */
	public static function protect( string $form ): string {
		self::enqueue_script();
		return Honeypot::field()
			. '<input type="hidden" name="perfspam_token" value="">'
			. '<input type="hidden" name="perfspam_started" value="">'
			. sprintf( '<span hidden data-perfspam-form="%s"></span>', esc_attr( $form ) )
			. AdminNote::html( $form );
	}

	/**
	 * Register and enqueue the script once, in the footer, deferred. The REST address is passed in
	 * as a variable, so the script needs no other localized data.
	 */
	private static function enqueue_script(): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_register_script(
			self::HANDLE,
			plugin_dir_url( PERFSPAM_FILE ) . 'assets/js/protect.js',
			array(),
			PERFSPAM_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.perfspamProtect = ' . (string) wp_json_encode(
				array( 'endpoint' => rest_url( TokenRoute::NAMESPACE . TokenRoute::ROUTE ) ),
				JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
		wp_enqueue_script( self::HANDLE );
	}
}
