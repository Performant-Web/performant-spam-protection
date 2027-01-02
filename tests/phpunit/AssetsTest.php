<?php
/**
 * Assets: the markup a protected form gets and the script that fills it (SPEC §6 F2, §7 Script, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Assets;
use Performant\SpamProtection\Honeypot;
use WP_UnitTestCase;

/**
 * Covers Assets::protect() and the script it enqueues.
 */
class AssetsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->forget_scripts();
	}

	public function tear_down() {
		$this->forget_scripts();
		parent::tear_down();
	}

	/**
	 * Clear our script and the queue, so each test starts as a page with no protected form.
	 */
	private function forget_scripts(): void {
		$scripts = wp_scripts();
		wp_dequeue_script( Assets::HANDLE );
		wp_deregister_script( Assets::HANDLE );
		$scripts->done  = array();
		$scripts->to_do = array();
		$scripts->queue = array();
	}

	/**
	 * What wp_print_footer_scripts() prints.
	 */
	private function footer_output(): string {
		ob_start();
		wp_print_footer_scripts();
		return (string) ob_get_clean();
	}

	public function test_a_page_without_a_protected_form_gets_no_script() {
		$output = $this->footer_output();
		$this->assertStringNotContainsString( 'protect.js', $output );
		$this->assertStringNotContainsString( 'perfspamProtect', $output );
	}

	public function test_protect_enqueues_the_script_once_however_many_forms_the_page_has() {
		Assets::protect( 'comments' );
		Assets::protect( 'cf7:12' );

		$output = $this->footer_output();
		$this->assertSame( 1, substr_count( $output, 'protect.js' ) );
		$this->assertStringContainsString( 'performant-spam/v1/token', $output );
	}

	public function test_the_script_is_deferred_and_printed_in_the_footer() {
		Assets::protect( 'comments' );

		$this->assertSame( 'defer', wp_scripts()->get_data( Assets::HANDLE, 'strategy' ) );
		$this->assertSame( 1, wp_scripts()->registered[ Assets::HANDLE ]->extra['group'] ?? null );
	}

	public function test_protect_markup_holds_the_honeypot_both_hidden_fields_and_the_marker() {
		$markup = Assets::protect( 'cf7:12' );

		$this->assertStringContainsString( Honeypot::name(), $markup );
		$this->assertStringContainsString( 'name="perfspam_token"', $markup );
		$this->assertStringContainsString( 'name="perfspam_started"', $markup );
		$this->assertStringContainsString( 'data-perfspam-form="cf7:12"', $markup );
	}

	public function test_protect_markup_has_no_time_dependent_value() {
		$first  = Assets::protect( 'comments' );
		$second = Assets::protect( 'comments' );

		$this->assertSame( $first, $second );
		// The honeypot's name is 10 hex characters from a hash: on about 1 site in 100 all of them are digits.
		$this->assertDoesNotMatchRegularExpression( '/\d{10}/', str_replace( Honeypot::name(), '', $first ) );
	}

	public function test_a_honeypot_name_of_ten_digits_is_not_taken_for_a_timestamp() {
		$salt = '';
		add_filter(
			'salt',
			static function ( $cached ) use ( &$salt ) {
				return '' === $salt ? $cached : $salt;
			}
		);
		for ( $i = 0; $i < 5000; $i++ ) {
			$salt = 'try-' . $i;
			if ( preg_match( '/^f\d{10}$/', Honeypot::name() ) ) {
				break;
			}
		}
		$this->assertMatchesRegularExpression( '/^f\d{10}$/', Honeypot::name(), 'No salt found that makes an all-digit name.' );

		$markup = Assets::protect( 'comments' );

		$this->assertStringContainsString( Honeypot::name(), $markup );
		$this->assertDoesNotMatchRegularExpression( '/\d{10}/', str_replace( Honeypot::name(), '', $markup ) );
	}

	public function test_the_script_is_small_enough_for_the_front_end_budget() {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/protect.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsString( $source );
		$this->assertLessThanOrEqual( 2048, strlen( gzencode( $source, 9 ) ) );
	}

	public function test_protect_for_a_visitor_adds_no_query(): void {
		global $wpdb;
		wp_set_current_user( 0 );
		Assets::protect( 'comments' ); // Warm the honeypot's name.
		$before = $wpdb->num_queries;
		Assets::protect( 'comments' );
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
