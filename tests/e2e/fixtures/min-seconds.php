<?php
/**
 * Test-only: the time-to-submit minimum for one request (fixes #22: no sleep in e2e specs).
 * tests/ never ships (.distignore).
 *
 * tests/e2e/global-setup.ts copies this file into the tests site's wp-content/mu-plugins. It is
 * inert unless a request carries the header `X-Perfspam-Min-Seconds: <n>`; then it filters
 * `perfspam_min_seconds` to <n> for that request only. The minimum is measured on the server from
 * the token's issue time, so a fake clock in the browser can't stand in for this.
 *
 * @package Performant\SpamProtection
 */

// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only digits pass the check below.
$perfspam_min_seconds_header = isset( $_SERVER['HTTP_X_PERFSPAM_MIN_SECONDS'] ) ? (string) wp_unslash( $_SERVER['HTTP_X_PERFSPAM_MIN_SECONDS'] ) : '';

if ( 1 === preg_match( '/^\d{1,3}$/', $perfspam_min_seconds_header ) ) {
	$perfspam_min_seconds = (int) $perfspam_min_seconds_header;
	add_filter(
		'perfspam_min_seconds',
		static function () use ( $perfspam_min_seconds ) {
			return $perfspam_min_seconds;
		}
	);
}
