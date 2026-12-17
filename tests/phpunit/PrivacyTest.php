<?php
/**
 * Export and erase a person's blocked submissions by email address (SPEC §10, CORE C13).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Log;
use Performant\SpamProtection\Privacy;
use WP_UnitTestCase;

/**
 * Covers Privacy.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hooks, applied as core does.
 */
class PrivacyTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * Insert a row holding these fields.
	 *
	 * @param array<mixed> $fields Submitted fields.
	 */
	private function add( array $fields ): int {
		return Log::insert(
			array(
				'form'     => 'cf7',
				'form_ref' => '7',
				'reason'   => 'honeypot',
				'fields'   => $fields,
				'ip'       => '192.0.2.1',
				'ua_short' => 'curl/8.0',
			)
		);
	}

	/**
	 * The row IDs in an exporter response.
	 *
	 * @param array{data: array<int, array<string, mixed>>, done: bool} $response Exporter response.
	 * @return string[]
	 */
	private function item_ids( array $response ): array {
		return array_column( $response['data'], 'item_id' );
	}

	public function test_the_exporter_and_eraser_are_registered() {
		$this->assertArrayHasKey( 'performant-spam-protection', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'performant-spam-protection', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	public function test_the_exporter_returns_rows_holding_the_address_and_not_a_longer_one() {
		$top    = $this->add(
			array(
				'your-email' => 'Jane@Example.com',
				'message'    => 'Hello',
			)
		);
		$nested = $this->add( array( 'contact' => array( 'emails' => array( ' jane@example.com ' ) ) ) );
		$this->add( array( 'your-email' => 'notjane@example.com' ) );

		$response = Privacy::export( 'jane@example.com', 1 );

		$this->assertTrue( $response['done'] );
		$this->assertSame( array( "perfspam-log-{$top}", "perfspam-log-{$nested}" ), $this->item_ids( $response ) );
		$item = $response['data'][0];
		$this->assertSame( 'perfspam-log', $item['group_id'] );
		$this->assertSame( 'Blocked form submissions', $item['group_label'] );
		$data = array_column( $item['data'], 'value', 'name' );
		$this->assertSame( 'Filled the hidden field', $data['Reason'] );
		$this->assertSame( 'held', $data['Status'] );
		$this->assertSame( '192.0.2.1', $data['IP address'] );
		$this->assertSame( 'Jane@Example.com', $data['your-email'] );
		$this->assertSame( 'Hello', $data['message'] );
		$this->assertArrayHasKey( 'Form', $data );
		$this->assertArrayHasKey( 'Time (UTC)', $data );
	}

	public function test_120_rows_are_exported_over_three_pages_oldest_first() {
		$ids = array();
		for ( $i = 0; $i < 120; $i++ ) {
			$ids[] = "perfspam-log-{$this->add( array( 'email' => 'jane@example.com' ) )}";
		}

		$pages = array( Privacy::export( 'jane@example.com', 1 ), Privacy::export( 'jane@example.com', 2 ), Privacy::export( 'jane@example.com', 3 ) );

		$this->assertSame( array( false, false, true ), array_column( $pages, 'done' ) );
		$this->assertSame( array( 50, 50, 20 ), array_map( static fn( $page ) => count( $page['data'] ), $pages ) );
		$this->assertSame( $ids, array_merge( ...array_map( array( $this, 'item_ids' ), $pages ) ) );
	}

	public function test_the_eraser_empties_matching_rows_and_leaves_the_rest() {
		$jane  = $this->add( array( 'email' => 'jane@example.com' ) );
		$other = $this->add( array( 'email' => 'notjane@example.com' ) );

		$first = Privacy::erase( 'jane@example.com', 1 );

		$this->assertTrue( $first['items_removed'] );
		$this->assertFalse( $first['items_retained'] );
		$this->assertSame( array(), $first['messages'] );
		$this->assertTrue( $first['done'] );
		$row = Log::get( $jane );
		$this->assertSame( 'deleted', $row['status'] );
		$this->assertSame( array(), $row['fields'] );
		$this->assertSame( '', $row['ip'] );
		$this->assertSame( 'honeypot', $row['reason'] );
		$kept = Log::get( $other );
		$this->assertSame( 'held', $kept['status'] );
		$this->assertSame( array( 'email' => 'notjane@example.com' ), $kept['fields'] );

		$second = Privacy::erase( 'jane@example.com', 1 );
		$this->assertFalse( $second['items_removed'] );
		$this->assertTrue( $second['done'] );
	}

	public function test_the_eraser_gets_past_a_full_page_of_near_misses() {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->add( array( 'email' => 'notjane@example.com' ) );
		}
		$ids = array();
		for ( $i = 0; $i < 70; $i++ ) {
			$ids[] = $this->add( array( 'email' => 'jane@example.com' ) );
		}

		$runs = 0;
		do {
			$response = Privacy::erase( 'jane@example.com', ++$runs );
		} while ( ! $response['done'] && $runs < 10 );

		$this->assertTrue( $response['done'] );
		foreach ( $ids as $id ) {
			$this->assertSame( 'deleted', Log::get( $id )['status'] );
		}
		$this->assertSame( 60, Log::query( array( 'per_page' => 100 ) )['total'] );
	}

	public function test_without_the_table_both_return_nothing_and_are_done() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );

		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			Privacy::export( 'jane@example.com', 1 )
		);
		$erased = Privacy::erase( 'jane@example.com', 1 );
		$this->assertFalse( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
	}

	public function test_the_policy_text_is_registered() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		// WordPress takes suggested text only during admin_init; run just ours (the hooks are restored after the test).
		remove_all_actions( 'admin_init' );
		add_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) );
		do_action( 'admin_init' );

		$names = array_column( \WP_Privacy_Policy_Content::get_suggested_policy_text(), 'plugin_name' );

		$this->assertContains( 'Performant Spam Protection', $names );
	}
}
