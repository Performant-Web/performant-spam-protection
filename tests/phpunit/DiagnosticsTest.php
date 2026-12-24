<?php
/**
 * Copy diagnostics and Site Health → Info (SPEC §6 F7, CORE C8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Diagnostics;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Prune;
use Performant\SpamProtection\Settings;
use Performant\SpamProtection\SiteHealth;
use WP_UnitTestCase;

/**
 * Covers Diagnostics and SiteHealth.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( Settings::OPTION );
		wp_clear_scheduled_hook( Prune::HOOK );
		parent::tear_down();
	}

	public function test_the_block_has_four_sections_and_the_version_table_and_prune_facts() {
		wp_schedule_event( 1893456000, 'daily', Prune::HOOK );
		Log::insert(
			array(
				'form'   => 'comments',
				'reason' => 'honeypot',
				'fields' => array( 'comment' => 'Buy now' ),
			)
		);
		$text = Diagnostics::text();
		foreach ( array( '### WordPress', '### Performant Spam Protection', '### Plugins', '### Problems' ) as $heading ) {
			$this->assertStringContainsString( $heading . "\n", $text );
		}
		$this->assertStringContainsString( 'Version: ' . PERFSPAM_VERSION, $text );
		$this->assertStringContainsString( 'Database version: ' . Log::DB_VERSION, $text );
		$this->assertStringContainsString( 'Log table present: yes', $text );
		$this->assertStringContainsString( 'Log rows: 1', $text );
		$this->assertStringContainsString( 'Log cap: 1000', $text );
		$this->assertStringContainsString( 'Blocked by reason honeypot: 1 (7 days), 1 (30 days)', $text );
		$this->assertStringContainsString( 'Blocked by form comments: 1 (7 days), 1 (30 days)', $text );
		$this->assertStringContainsString( 'Next prune: 2030-01-01 00:00:00 UTC', $text );
		$this->assertStringContainsString( 'perfspam_min_seconds: 3', $text );
		$this->assertStringContainsString( "### Problems\nNone found.", $text );
	}

	public function test_nothing_personal_is_in_the_block() {
		update_option(
			Settings::OPTION,
			array(
				'allow_emails' => array( 'jane@example.com' ),
				'allow_ips'    => array( '203.0.113.9' ),
			)
		);
		Log::insert(
			array(
				'form'     => 'comments',
				'reason'   => 'honeypot',
				'fields'   => array(
					'email'   => 'jane@example.com',
					'comment' => 'From 203.0.113.9',
				),
				'ip'       => '203.0.113.9',
				'ua_short' => 'SecretAgent/1.0',
			)
		);
		$text = Diagnostics::text();
		$this->assertStringNotContainsString( 'jane@example.com', $text );
		$this->assertStringNotContainsString( '203.0.113.9', $text );
		$this->assertStringNotContainsString( 'SecretAgent', $text );
		$this->assertStringContainsString( 'Allow-listed emails: 1', $text );
		$this->assertStringContainsString( 'Allow-listed IPs: 1', $text );
	}

	public function test_problems_names_a_missing_table_and_an_unscheduled_prune() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		wp_clear_scheduled_hook( Prune::HOOK );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Log table present: no', $text );
		$this->assertStringContainsString( 'The log table is missing: use Repair on the Log tab.', $text );
		$this->assertStringContainsString( 'Next prune: not scheduled', $text );
		$this->assertStringContainsString( 'The daily prune is not scheduled', $text );
	}

	public function test_a_full_log_is_a_problem() {
		Log::insert(
			array(
				'form'   => 'comments',
				'reason' => 'honeypot',
				'fields' => array(),
			)
		);
		add_filter( 'perfspam_max_rows', static fn() => 1 );
		$this->assertStringContainsString( 'The log is full', Diagnostics::text() );
	}

	public function test_collecting_makes_three_queries_or_fewer() {
		global $wpdb;
		// An admin request has read these while loading plugins and the theme.
		get_site_option( 'active_sitewide_plugins' );
		wp_get_theme()->get( 'Name' );
		$before = $wpdb->num_queries;
		Diagnostics::collect();
		$this->assertLessThanOrEqual( 3, $wpdb->num_queries - $before );
	}

	public function test_site_health_info_has_the_section_with_the_same_facts() {
		wp_schedule_event( 1893456000, 'daily', Prune::HOOK );
		$info = SiteHealth::add_section( array( 'wp-core' => array() ) );
		$this->assertArrayHasKey( 'wp-core', $info );
		$this->assertSame( 'Performant Spam Protection', $info[ SiteHealth::SECTION ]['label'] );
		$fields = wp_list_pluck( $info[ SiteHealth::SECTION ]['fields'], 'value', 'label' );
		$facts  = Diagnostics::collect()['facts']['Performant Spam Protection'];
		foreach ( $facts as $label => $value ) {
			$this->assertSame( $value, $fields[ $label ], $label );
		}
		$this->assertSame( 'None found.', $fields['Problems'] );
	}

	public function test_site_health_asks_for_the_section_through_debug_information() {
		SiteHealth::register();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's hook.
		$this->assertArrayHasKey( SiteHealth::SECTION, $info );
	}
}
