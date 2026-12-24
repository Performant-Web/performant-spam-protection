<?php
/**
 * The log screen with the log at its cap (SPEC §8, §9: large fixture).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Admin;

use Performant\SpamProtection\Admin\LogScreen;
use Performant\SpamProtection\Log;
use WP_UnitTestCase;

/**
 * Covers Admin\LogScreen and Admin\LogTable at 1,000 rows (the perfspam_max_rows default). The 300 ms
 * figure is measured at the release gate, not here.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class LogAtCapTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		Log::install();
		set_current_screen( 'settings_page_' . LogScreen::SLUG );
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_GET = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_log_tab_at_the_cap_runs_five_queries_or_fewer() {
		global $wpdb;
		$forms = array( 'comments', 'registration' );
		for ( $i = 0; $i < 1000; $i++ ) {
			Log::insert(
				array(
					'form'     => $forms[ $i % 2 ],
					'form_ref' => '1',
					'reason'   => 'honeypot',
					'fields'   => array(
						'author'  => 'Spammer ' . $i,
						'comment' => 'Buy now ' . $i,
					),
					'ip'       => '192.0.2.1',
					'ua_short' => 'curl/8.0',
				)
			);
		}
		$this->assertSame( 1000, Log::summary() ? array_sum( array_column( Log::summary(), 'n' ) ) : 0 );

		$before = $wpdb->num_queries;
		ob_start();
		LogScreen::render();
		$html = (string) ob_get_clean();
		$used = $wpdb->num_queries - $before;

		$this->assertStringContainsString( 'Buy now 999', $html );
		$this->assertLessThanOrEqual( 5, $used, "The log tab ran $used queries at the cap." );
	}
}
