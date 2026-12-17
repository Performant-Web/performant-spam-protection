<?php
/**
 * The Settings tab's option (SPEC §6 F5, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Settings::register_setting();
	}

	public function tear_down() {
		global $wp_settings_errors;
		$wp_settings_errors = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset between tests.
		unregister_setting( Settings::OPTION, Settings::OPTION );
		delete_option( Settings::OPTION );
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * The codes of the settings errors added.
	 *
	 * @return string[]
	 */
	private function errors(): array {
		return array_column( get_settings_errors( Settings::OPTION ), 'message', 'code' );
	}

	public function test_saving_keeps_valid_lines_and_drops_blanks_and_duplicates() {
		$clean = Settings::sanitize(
			array(
				'allow_emails' => "Friend@Example.com\n\n  friend@example.com \r\nother@example.org",
				'allow_ips'    => "203.0.113.9\n\n203.0.113.9\n2001:db8::1",
			)
		);
		$this->assertSame( array( 'friend@example.com', 'other@example.org' ), $clean['allow_emails'] );
		$this->assertSame( array( '203.0.113.9', '2001:db8::1' ), $clean['allow_ips'] );
		$this->assertSame( array(), $this->errors() );
	}

	public function test_invalid_lines_are_rejected_with_an_error() {
		$clean  = Settings::sanitize(
			array(
				'allow_emails' => "friend@example.com\nnot-an-email",
				'allow_ips'    => "999.1.1.1\n203.0.113.9",
			)
		);
		$errors = $this->errors();
		$this->assertSame( array( 'friend@example.com' ), $clean['allow_emails'] );
		$this->assertSame( array( '203.0.113.9' ), $clean['allow_ips'] );
		$this->assertSame( 'Not saved, not an email address: not-an-email', $errors['perfspam_bad_email'] );
		$this->assertSame( 'Not saved, not an IP address: 999.1.1.1', $errors['perfspam_bad_ip'] );
	}

	public function test_the_deliver_without_js_switch_defaults_off_and_saves_as_a_checkbox() {
		$this->assertFalse( Settings::get( 'deliver_without_js' ) );
		$this->assertFalse( Settings::sanitize( array() )['deliver_without_js'] );
		$this->assertTrue( Settings::sanitize( array( 'deliver_without_js' => '1' ) )['deliver_without_js'] );
	}

	public function test_get_returns_the_default_until_saved() {
		$this->assertSame( array(), Settings::get( 'allow_emails' ) );
		update_option( Settings::OPTION, array( 'allow_ips' => array( '203.0.113.9' ) ) );
		$this->assertSame( array( '203.0.113.9' ), Settings::get( 'allow_ips' ) );
		$this->assertSame( array(), Settings::get( 'allow_emails' ) );
	}

	public function test_the_option_is_saved_with_autoload_off() {
		global $wpdb;
		update_option( Settings::OPTION, array( 'allow_emails' => 'friend@example.com' ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( $autoload, wp_autoload_values_to_autoload() );
		$this->assertSame( array( 'friend@example.com' ), Settings::get( 'allow_emails' ) );
	}

	public function test_keep_data_is_unticked_by_default_and_saved_from_the_checkbox() {
		$this->assertFalse( Settings::get( 'keep_data' ) );
		$this->assertFalse( Settings::sanitize( array() )['keep_data'], 'An unticked checkbox sends nothing.' );

		$clean = Settings::sanitize( array( 'keep_data' => '1' ) );
		$this->assertTrue( $clean['keep_data'] );
		update_option( Settings::OPTION, $clean );
		$this->assertTrue( Settings::get( 'keep_data' ) );

		$this->assertFalse( Settings::sanitize( array( 'allow_ips' => '' ) )['keep_data'], 'Unticking it saves false.' );
	}

	public function test_the_form_shows_the_keep_data_checkbox() {
		update_option( Settings::OPTION, array( 'keep_data' => true ) );
		ob_start();
		Settings::render_form();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="perfspam_settings[keep_data]"', $html );
		$this->assertStringContainsString( 'Keep the log and settings when the plugin is deleted', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*keep_data[^>]*checked/', $html );
	}

	public function test_a_user_without_the_capability_cannot_save() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$capability = apply_filters( 'option_page_capability_' . Settings::OPTION, 'manage_options' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, as options.php applies it.
		$this->assertFalse( current_user_can( $capability ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( $capability ) );
	}
}
