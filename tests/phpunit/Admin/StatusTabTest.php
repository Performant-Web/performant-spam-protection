<?php
/**
 * The Status tab (SPEC §6 F7).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Admin;

use Performant\SpamProtection\Admin\LogScreen;
use Performant\SpamProtection\Admin\StatusTab;
use Performant\SpamProtection\Log;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Admin\StatusTab and its tab on Admin\LogScreen.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.NonceVerification
 */
class StatusTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		Log::install();
		set_current_screen( 'settings_page_' . LogScreen::SLUG );
		$_GET['tab'] = 'status';
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_GET = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Log in as a new user with the role.
	 *
	 * @param string $role Role.
	 */
	private function login( string $role ): void {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	/**
	 * Insert rows of a form and reason, $days old.
	 *
	 * @param string $form   Form.
	 * @param string $reason Reason.
	 * @param int    $days   Age in days.
	 * @param int    $count  How many.
	 */
	private function add( string $form, string $reason, int $days, int $count = 1 ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$id = Log::insert(
				array(
					'form'   => $form,
					'reason' => $reason,
					'fields' => array( 'comment' => 'x' ),
				)
			);
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ts = %s WHERE id = %d', Log::table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), $id ) );
		}
	}

	/**
	 * Render the screen on the Status tab.
	 */
	private function render(): string {
		ob_start();
		try {
			LogScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function test_both_tables_show_labels_and_counts_sorted_by_30_days() {
		$this->login( 'administrator' );
		$this->add( 'comments', 'honeypot', 2, 1 );
		$this->add( 'mystery', 'too_fast', 10, 3 );
		$html = $this->render();
		$this->assertStringContainsString( 'aria-current="page">Status</a>', $html );
		$this->assertStringContainsString( 'By reason', $html );
		$this->assertStringContainsString( 'By form', $html );
		$this->assertStringContainsString( 'Last 7 days', $html );
		$this->assertStringContainsString( 'Last 30 days', $html );
		$this->assertStringContainsString( '<tr><th scope="row">Filled the hidden field</th><td>1</td><td>1</td></tr>', $html );
		$this->assertStringContainsString( '<tr><th scope="row">Sent in under 3 seconds</th><td>0</td><td>3</td></tr>', $html );
		$this->assertStringContainsString( '<tr><th scope="row">Comments</th><td>1</td><td>1</td></tr>', $html );
		$this->assertStringContainsString( '<tr><th scope="row">mystery</th><td>0</td><td>3</td></tr>', $html );
		$this->assertLessThan( strpos( $html, 'Filled the hidden field' ), strpos( $html, 'Sent in under 3 seconds' ), 'Highest 30-day count first.' );
		$this->assertStringContainsString( 'The log holds 4 of at most 1,000 submissions, each kept 30 days.', $html );
		$this->assertStringNotContainsString( 'The log is full', $html );
		$this->assertStringContainsString( 'id="perfspam-diagnostics"', $html );
		$this->assertStringContainsString( '### Performant Spam Protection', $html );
	}

	public function test_the_diagnostics_box_is_named_by_its_heading() {
		$this->login( 'administrator' );
		$html = $this->render();
		$this->assertStringContainsString( '<h2 id="perfspam-diagnostics-title">Copy diagnostics</h2>', $html );
		$this->assertStringContainsString( 'aria-labelledby="perfspam-diagnostics-title"', $html );
		$this->assertStringContainsString( 'aria-describedby="perfspam-diagnostics-help"', $html );
	}

	public function test_no_rows_shows_the_empty_text() {
		$this->login( 'administrator' );
		$this->add( 'comments', 'honeypot', 40 );
		$html = $this->render();
		$this->assertStringContainsString( 'Nothing blocked in the last 30 days.', $html );
		$this->assertStringNotContainsString( 'By reason', $html );
	}

	public function test_a_full_log_shows_the_note() {
		$this->login( 'administrator' );
		$this->add( 'comments', 'honeypot', 1, 2 );
		add_filter( 'perfspam_max_rows', static fn() => 2 );
		$this->assertStringContainsString( 'The log is full, so the oldest submissions are removed first', $this->render() );
	}

	public function test_a_missing_table_shows_repair_and_no_counts() {
		global $wpdb;
		$this->login( 'administrator' );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		$html = $this->render();
		$this->assertStringContainsString( 'The log table is missing', $html );
		$this->assertStringNotContainsString( 'The log holds', $html );
		$this->assertStringContainsString( 'use Repair on the Log tab', $html );
	}

	public function test_an_editor_gets_403() {
		$this->login( 'editor' );
		try {
			$this->render();
			$this->fail( 'An editor reached the Status tab.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
	}

	public function test_the_tab_makes_three_queries_or_fewer() {
		global $wpdb;
		$this->login( 'administrator' );
		$this->add( 'comments', 'honeypot', 2, 5 );
		get_option( 'date_format' );
		get_plugins();
		// An admin request has read these while loading plugins and the theme.
		get_site_option( 'active_sitewide_plugins' );
		wp_get_theme()->get( 'Name' );
		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 3, $wpdb->num_queries - $before );
	}

	public function test_the_copy_script_is_enqueued_on_the_status_tab_only() {
		$this->login( 'administrator' );
		LogScreen::load();
		do_action( 'admin_enqueue_scripts', 'settings_page_' . LogScreen::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's hook.
		$this->assertTrue( wp_script_is( StatusTab::SCRIPT, 'enqueued' ) );
	}
}
