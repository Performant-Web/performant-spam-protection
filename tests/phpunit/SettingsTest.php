<?php
/**
 * The Settings tab's option (SPEC §6 F5, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\AdminNote;
use Performant\SpamProtection\Plugin;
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
		unregister_setting( Settings::OPTION, Plugin::FORMS_OFF );
		unregister_setting( Settings::OPTION, AdminNote::OPTION );
		delete_option( Settings::OPTION );
		delete_option( Plugin::FORMS_OFF );
		delete_option( AdminNote::OPTION );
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

	public function test_ip_storage_defaults_to_full_and_an_unknown_value_stores_full() {
		$this->assertSame( 'full', Settings::get( 'ip_storage' ) );
		$this->assertSame( 'full', Settings::sanitize( array( 'ip_storage' => 'bogus' ) )['ip_storage'] );
		$this->assertSame( 'short', Settings::sanitize( array( 'ip_storage' => 'short' ) )['ip_storage'] );
		$this->assertSame( 'none', Settings::sanitize( array( 'ip_storage' => 'none' ) )['ip_storage'] );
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

	/**
	 * The fieldset as the Settings tab posts it.
	 *
	 * @param string[] $ticked The ticked slugs.
	 * @return array<string, mixed>
	 */
	private function posted( array $ticked ): array {
		return array(
			'form' => '1',
			'on'   => $ticked,
		);
	}

	public function test_saving_with_comments_unticked_stores_it_autoloaded() {
		global $wpdb;
		$ticked = array_values( array_diff( Plugin::active_integrations(), array( 'comments' ) ) );
		update_option( Plugin::FORMS_OFF, $this->posted( $ticked ) );
		$this->assertSame( array( 'comments' ), get_option( Plugin::FORMS_OFF ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Plugin::FORMS_OFF ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, wp_autoload_values_to_autoload() );

		update_option( Plugin::FORMS_OFF, $this->posted( Plugin::active_integrations() ) );
		$this->assertSame( array(), get_option( Plugin::FORMS_OFF ), 'Ticking it again switches it back on.' );
	}

	public function test_an_unknown_slug_is_dropped() {
		$this->assertSame( array( 'comments' ), Settings::sanitize_forms_off( array( 'comments', 'not-a-form', 42 ) ) );
		$this->assertSame( array( 'registration' ), Settings::forms_off_from( array( 'comments', 'nope' ), array( 'comments', 'registration' ), array() ) );
	}

	public function test_an_inactive_integrations_stored_slug_is_kept() {
		$listed = array( 'comments', 'registration' );
		$this->assertSame( array( 'comments', 'cf7' ), Settings::forms_off_from( array( 'registration' ), $listed, array( 'cf7' ) ) );
		$this->assertSame( array( 'cf7' ), Settings::forms_off_from( $listed, $listed, array( 'cf7', 'comments' ) ) );
	}

	public function test_a_save_without_the_fieldset_keeps_what_is_stored() {
		update_option( Plugin::FORMS_OFF, array( 'comments' ) );
		$this->assertSame( array( 'comments' ), Settings::sanitize_forms_off( null ) );
	}

	public function test_the_form_lists_each_active_integration_ticked_unless_switched_off() {
		update_option( Plugin::FORMS_OFF, array( 'comments' ) );
		ob_start();
		Settings::render_form();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Protect these forms', $html );
		$this->assertStringContainsString( 'Unticked forms are not checked, and nothing from them is logged.', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*value="comments"(?![^>]*checked)[^>]*>\s*Comments/', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*value="registration"[^>]*checked[^>]*>\s*Registration/', $html );
	}

	/**
	 * The form's HTML, as the Settings tab renders it.
	 */
	private function rendered_form(): string {
		ob_start();
		Settings::render_form();
		return (string) ob_get_clean();
	}

	public function test_the_admin_note_switch_is_ticked_until_it_is_saved_off() {
		$this->assertMatchesRegularExpression( '/<input type="checkbox"[^>]*name="perfspam_admin_note"[^>]*checked/', $this->rendered_form(), 'Absent means on.' );

		update_option( AdminNote::OPTION, '1' );
		$this->assertMatchesRegularExpression( '/<input type="checkbox"[^>]*name="perfspam_admin_note"[^>]*checked/', $this->rendered_form() );

		update_option( AdminNote::OPTION, '0' );
		$html = $this->rendered_form();
		$this->assertDoesNotMatchRegularExpression( '/<input type="checkbox"[^>]*name="perfspam_admin_note"[^>]*checked/', $html );
		$this->assertStringContainsString( 'Show the note to admins', $html );
		$this->assertStringContainsString( 'Admins see one line under each protected form. Visitors never see it.', $html );
	}

	public function test_the_admin_note_switch_saves_one_or_zero() {
		$this->assertSame( '1', AdminNote::sanitize( '1' ) );
		$this->assertSame( '0', AdminNote::sanitize( '0' ), 'The hidden field sends 0 when the box is unticked.' );
		$this->assertSame( '1', AdminNote::sanitize( true ) );
		$this->assertSame( '0', AdminNote::sanitize( null ) );
		$this->assertSame( '0', AdminNote::sanitize( 'yes' ) );
		$this->assertSame( '0', AdminNote::sanitize( array( '1' ) ) );
	}

	public function test_the_admin_note_switch_is_saved_autoloaded() {
		global $wpdb;
		delete_option( AdminNote::OPTION );
		update_option( AdminNote::OPTION, '0' );
		$this->assertSame( '0', get_option( AdminNote::OPTION ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", AdminNote::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, wp_autoload_values_to_autoload() );
	}

	public function test_the_admin_note_switch_is_saved_by_the_settings_group() {
		// options.php checks the capability of the group a setting is registered under.
		$this->assertContains( AdminNote::OPTION, $GLOBALS['new_whitelist_options'][ Settings::OPTION ] );
	}
}
