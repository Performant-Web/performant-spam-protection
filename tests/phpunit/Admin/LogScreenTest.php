<?php
/**
 * The log screen (SPEC §6 F3, §8, §11 Decision 6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Admin;

use Performant\SpamProtection\Admin\LogScreen;
use Performant\SpamProtection\Log;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers Admin\LogScreen and Admin\LogTable.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.NonceVerification
 */
class LogScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		Log::install();
		set_current_screen( 'settings_page_' . LogScreen::SLUG );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Insert a row.
	 *
	 * @param string $text   The comment.
	 * @param string $reason The reason.
	 */
	private function add( string $text = 'Buy now', string $reason = 'honeypot' ): int {
		return Log::insert(
			array(
				'form'     => 'comments',
				'form_ref' => '1',
				'reason'   => $reason,
				'fields'   => array(
					'author'  => 'Spammer',
					'comment' => $text,
				),
				'ip'       => '192.0.2.1',
				'ua_short' => 'curl/8.0',
			)
		);
	}

	/**
	 * Log in as a new user with the role.
	 *
	 * @param string $role Role.
	 */
	private function login( string $role ): void {
		if ( is_multisite() && 'administrator' === $role ) {
			$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
			grant_super_admin( $id );
		} else {
			$id = self::factory()->user->create( array( 'role' => $role ) );
		}
		wp_set_current_user( $id );
	}

	/**
	 * Build the admin menu as the current user.
	 *
	 * @return array<int, array<int, string>> The Settings submenu.
	 */
	private function settings_submenu(): array {
		global $submenu, $menu, $_wp_submenu_nopriv;
		$submenu            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$menu               = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_wp_submenu_nopriv = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		LogScreen::add_menu();
		return $submenu['options-general.php'] ?? array();
	}

	/**
	 * Ask for a Delete of the rows.
	 *
	 * @param int[]       $ids   Row IDs.
	 * @param string|null $nonce Nonce, or null for a valid one.
	 */
	private function request_delete( array $ids, ?string $nonce = null ): void {
		$_REQUEST = array(
			'action'   => 'delete',
			'ids'      => array_map( 'strval', $ids ),
			'_wpnonce' => $nonce ?? wp_create_nonce( LogScreen::DELETE_NONCE ),
		);
		$_GET     = $_REQUEST;
	}

	/**
	 * Render the screen.
	 */
	private function render(): string {
		ob_start();
		LogScreen::render();
		return (string) ob_get_clean();
	}

	public function test_only_the_admin_gets_the_submenu_under_settings() {
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->login( $role );
			$this->assertSame( array(), wp_list_pluck( $this->settings_submenu(), 2 ), $role );
		}
		$this->login( 'administrator' );
		$this->assertContains( LogScreen::SLUG, wp_list_pluck( $this->settings_submenu(), 2 ) );
	}

	public function test_a_subscriber_and_an_editor_are_refused_the_page_and_the_actions() {
		$id = $this->add();
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->login( $role );
			foreach ( array( 'render', 'handle' ) as $method ) {
				$this->request_delete( array( $id ) );
				try {
					LogScreen::$method();
					$this->fail( "$role reached $method" );
				} catch ( WPDieException $e ) {
					$this->assertStringContainsString( 'not allowed', $e->getMessage() );
				}
			}
		}
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_not_spam_delivers_the_row_and_says_delivered() {
		$this->login( 'administrator' );
		$post_id = self::factory()->post->create();
		$id      = Log::insert(
			array(
				'form'     => 'comments',
				'form_ref' => (string) $post_id,
				'reason'   => 'too_fast',
				'fields'   => array(
					'author'  => 'Ada',
					'email'   => 'ada@example.com',
					'comment' => 'A real enquiry',
					'post_id' => $post_id,
				),
			)
		);
		$this->assertStringContainsString( 'Not spam', $this->render() );
		$this->request_delete( array( $id ) );
		$_REQUEST['action'] = 'release';
		$redirect           = (string) LogScreen::handle();
		$this->assertSame( 'released', Log::get( $id )['status'] );
		$this->assertStringContainsString( 'released=1', $redirect );
		$comments = get_comments(
			array(
				'post_id' => $post_id,
				'status'  => 'all',
			)
		);
		$this->assertCount( 1, $comments );

		$_GET = array( 'released' => '1' );
		$this->assertStringContainsString( 'Delivered.', $this->render() );
	}

	public function test_not_spam_that_fails_keeps_the_row_held_and_shows_why() {
		$this->login( 'administrator' );
		$id = $this->add();
		wp_delete_post( 1, true );
		$this->request_delete( array( $id ) );
		$_REQUEST['action'] = 'release';
		$redirect           = (string) LogScreen::handle();
		$this->assertSame( 'held', Log::get( $id )['status'] );
		$this->assertStringContainsString( 'release_failed=1', $redirect );

		$_GET = array(
			'released'       => '0',
			'release_failed' => '1',
		);
		$this->assertStringContainsString( 'The post this comment was for no longer exists.', $this->render() );
	}

	public function test_not_spam_without_a_valid_nonce_does_nothing() {
		$this->login( 'administrator' );
		$id = $this->add();
		$this->request_delete( array( $id ), 'wrong' );
		$_REQUEST['action'] = 'release';
		try {
			LogScreen::handle();
			$this->fail( 'Not spam ran without a valid nonce' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'held', Log::get( $id )['status'] );
		}
	}

	public function test_delete_without_a_valid_nonce_does_nothing() {
		$this->login( 'administrator' );
		$id = $this->add();
		$this->request_delete( array( $id ), 'wrong' );
		try {
			LogScreen::handle();
			$this->fail( 'Delete ran without a valid nonce' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'held', Log::get( $id )['status'] );
		}
	}

	public function test_delete_empties_the_row_and_keeps_it_counted() {
		$this->login( 'administrator' );
		$id = $this->add();
		$this->request_delete( array( $id ) );
		$redirect = (string) LogScreen::handle();
		$row      = Log::get( $id );
		$this->assertSame( 'deleted', $row['status'] );
		$this->assertSame( array(), $row['fields'] );
		$this->assertSame( '', $row['ip'] );
		$this->assertStringContainsString( 'deleted=1', $redirect );
		$this->assertSame( 1, array_sum( wp_list_pluck( Log::summary(), 'n' ) ) );
	}

	public function test_bulk_delete_of_three_rows_and_the_notice() {
		$this->login( 'administrator' );
		$ids  = array( $this->add( 'one' ), $this->add( 'two' ), $this->add( 'three' ) );
		$keep = $this->add( 'four' );
		$this->request_delete( $ids );
		$_REQUEST['action']  = '-1';
		$_REQUEST['action2'] = 'delete';
		$this->assertStringContainsString( 'deleted=3', (string) LogScreen::handle() );
		foreach ( $ids as $id ) {
			$this->assertSame( 'deleted', Log::get( $id )['status'] );
		}
		$this->assertSame( 'held', Log::get( $keep )['status'] );

		$_GET = array( 'deleted' => '3' );
		$html = $this->render();
		$this->assertStringContainsString( '3 submissions deleted.', $html );
		$this->assertStringContainsString( 'four', $html );
		$this->assertStringNotContainsString( 'three', $html );
	}

	public function test_each_row_checkbox_has_a_screen_reader_label() {
		$this->login( 'administrator' );
		$id   = $this->add( 'one' );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<label class="screen-reader-text" for="perfspam-cb-' . $id . '">Select the submission received [^<]+<\/label><input type="checkbox" name="ids\[\]" value="' . $id . '" id="perfspam-cb-' . $id . '" \/>/', $html );
	}

	public function test_no_rows_prints_nothing_blocked_yet() {
		$this->login( 'administrator' );
		$this->assertStringContainsString( 'Nothing blocked yet.', $this->render() );
	}

	public function test_filters_that_match_nothing_offer_to_clear_them() {
		$this->login( 'administrator' );
		$this->add();
		$_GET = array( 's' => 'nothing like this' );
		$html = $this->render();
		$this->assertStringContainsString( 'No blocked submissions match.', $html );
		$this->assertStringContainsString( 'Clear filters', $html );
	}

	public function test_the_list_shows_the_reason_in_plain_words_newest_first() {
		$this->login( 'administrator' );
		$this->add( 'older message' );
		$this->add( 'newer message', 'too_fast' );
		$post_id = self::factory()->post->create( array( 'post_title' => 'A titled post' ) );
		Log::insert(
			array(
				'form'     => 'comments',
				'form_ref' => (string) $post_id,
				'reason'   => 'bad_token',
				'fields'   => array( 'comment' => 'on a post' ),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'Comments on: A titled post', $html );
		$this->assertStringContainsString( 'Filled the hidden field', $html );
		$this->assertStringContainsString( 'Sent in under', $html );
		$this->assertLessThan( strpos( $html, 'older message' ), strpos( $html, 'newer message' ) );
	}

	public function test_a_bbpress_row_shows_its_content_under_the_sender() {
		$this->login( 'administrator' );
		Log::insert(
			array(
				'form'     => 'bbpress_reply',
				'form_ref' => '7',
				'reason'   => 'honeypot',
				'fields'   => array(
					'content'  => 'Cheap pills here',
					'topic_id' => 7,
					'reply_to' => 0,
					'user_id'  => 0,
					'name'     => 'Anon',
					'email'    => 'anon@example.com',
					'website'  => '',
				),
			)
		);
		$this->assertStringContainsString( '<strong>Anon · anon@example.com</strong><p>Cheap pills here</p>', $this->render() );
	}

	public function test_each_form_is_named_by_its_integration_and_an_unknown_one_shows_its_slug() {
		$this->login( 'administrator' );
		Log::insert(
			array(
				'form'     => 'registration',
				'form_ref' => '',
				'reason'   => 'honeypot',
				'fields'   => array( 'user_login' => 'bob' ),
			)
		);
		Log::insert(
			array(
				'form'     => 'mystery_form',
				'form_ref' => '',
				'reason'   => 'honeypot',
				'fields'   => array( 'comment' => 'hi' ),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '<option value="registration">Registration</option>', $html );
		$this->assertStringContainsString( '<option value="mystery_form">mystery_form</option>', $html );
	}

	public function test_a_filter_on_perfspam_form_name_renames_a_form() {
		$this->login( 'administrator' );
		add_filter(
			'perfspam_form_name',
			static fn( $name, $form ) => 'acme_contact' === $form ? 'Contact (Acme)' : $name,
			10,
			2
		);
		Log::insert(
			array(
				'form'     => 'acme_contact',
				'form_ref' => '',
				'reason'   => 'honeypot',
				'fields'   => array( 'comment' => 'hi' ),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '<option value="acme_contact">Contact (Acme)</option>', $html );
		$this->assertStringContainsString( 'Contact (Acme)</td>', $html );
	}

	public function test_a_missing_table_shows_repair_and_repair_recreates_it() {
		global $wpdb;
		$this->login( 'administrator' );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		$html = $this->render();
		$this->assertStringContainsString( 'The log table is missing', $html );
		$this->assertStringContainsString( 'Repair', $html );

		$_REQUEST = array(
			'action'   => 'perfspam_repair',
			'_wpnonce' => wp_create_nonce( LogScreen::REPAIR_NONCE ),
		);
		$this->assertSame( LogScreen::url(), LogScreen::handle() );
		$this->assertTrue( Log::exists() );
		$this->assertStringContainsString( 'Nothing blocked yet.', $this->render() );
	}

	public function test_the_listing_runs_at_most_five_queries_with_1000_rows() {
		global $wpdb;
		$this->login( 'administrator' );
		$values = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$values[] = $wpdb->prepare( "(UTC_TIMESTAMP(), 'comments', '1', 'honeypot', %s, '', '')", '{"comment":"row ' . $i . '"}' );
		}
		$wpdb->query( 'INSERT INTO ' . Log::table() . ' (ts, form, form_ref, reason, fields, ip, ua_short) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		get_option( 'date_format' );
		get_option( 'time_format' );
		$before = $wpdb->num_queries;
		$html   = $this->render();
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before );
		$this->assertStringContainsString( '1,000', $html );
	}
}
