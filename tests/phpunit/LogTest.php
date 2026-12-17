<?php
/**
 * The blocked-submissions log (SPEC §5 Must never 1, §7 Table, §8 one INSERT).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Log;
use Performant\SpamProtection\Settings;
use WP_UnitTestCase;

/**
 * Covers Log. The test suite turns CREATE TABLE into CREATE TEMPORARY TABLE, so each test starts
 * from a fresh table and leaves nothing behind.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class LogTest extends WP_UnitTestCase {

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
	 * Insert a row with defaults.
	 *
	 * @param array<string, mixed> $row Overrides.
	 */
	private function add( array $row = array() ): int {
		return Log::insert(
			$row + array(
				'form'     => 'comments',
				'form_ref' => '12',
				'reason'   => 'honeypot',
				'fields'   => array( 'comment' => 'Buy now' ),
				'ip'       => '192.0.2.1',
				'ua_short' => 'curl/8.0',
			)
		);
	}

	/**
	 * Set a row's timestamp.
	 *
	 * @param int    $id Row ID.
	 * @param string $ts UTC timestamp.
	 */
	private function set_ts( int $id, string $ts ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ts = %s WHERE id = %d', Log::table(), $ts, $id ) );
	}

	/**
	 * Index name => columns, from SHOW INDEX.
	 *
	 * @return array<string, string>
	 */
	private function indexes(): array {
		global $wpdb;
		$columns = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', Log::table() ) ) as $index ) {
			$columns[ $index->Key_name ][ (int) $index->Seq_in_index ] = $index->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		return array_map( static fn( $cols ) => implode( ',', $cols ), $columns );
	}

	public function test_install_creates_the_table_with_its_indexes_and_version() {
		$this->assertTrue( Log::exists() );
		$this->assertSame(
			array(
				'PRIMARY'   => 'id',
				'ts'        => 'ts',
				'form_ts'   => 'form,ts',
				'status_ts' => 'status,ts',
			),
			$this->indexes()
		);
		$this->assertSame( Log::DB_VERSION, get_option( Log::DB_VERSION_OPTION ) );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Log::DB_VERSION_OPTION ) );
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}

	public function test_install_twice_changes_nothing() {
		global $wpdb;
		$id     = $this->add();
		$before = $wpdb->get_results( $wpdb->prepare( 'SHOW CREATE TABLE %i', Log::table() ), ARRAY_N );
		Log::install();
		$this->assertSame( $before, $wpdb->get_results( $wpdb->prepare( 'SHOW CREATE TABLE %i', Log::table() ), ARRAY_N ) );
		$this->assertNotNull( Log::get( $id ) );
	}

	public function test_maybe_install_runs_only_when_the_version_differs() {
		global $wpdb;
		$before = $wpdb->num_queries;
		Log::maybe_install();
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $before, 'At most the option read when the version matches.' );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', Log::table() ) );
		update_option( Log::DB_VERSION_OPTION, '0', false );
		Log::maybe_install();
		$this->assertTrue( Log::exists() );
	}

	public function test_the_ip_is_stored_as_the_setting_says() {
		$ip = static fn( int $id ) => Log::get( $id )['ip'];
		$this->assertSame( '203.0.113.7', $ip( $this->add( array( 'ip' => '203.0.113.7' ) ) ) );
		update_option( Settings::OPTION, array( 'ip_storage' => 'short' ) );
		$short = $this->add( array( 'ip' => '203.0.113.7' ) );
		$this->assertSame( '203.0.113.0', $ip( $short ) );
		update_option( Settings::OPTION, array( 'ip_storage' => 'none' ) );
		$this->assertSame( '', $ip( $this->add( array( 'ip' => '203.0.113.7' ) ) ) );
		$this->assertSame( '203.0.113.0', $ip( $short ) );
		delete_option( Settings::OPTION );
	}

	public function test_insert_writes_one_row_with_one_query() {
		global $wpdb;
		Settings::get( 'ip_storage' ); // The allow-list has already loaded the option by the time a row is written.
		$before = $wpdb->num_queries;
		$id     = $this->add();
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertGreaterThan( 0, $id );

		$row = Log::get( $id );
		$this->assertSame( $id, $row['id'] );
		$this->assertSame( 'comments', $row['form'] );
		$this->assertSame( '12', $row['form_ref'] );
		$this->assertSame( 'honeypot', $row['reason'] );
		$this->assertSame( array( 'comment' => 'Buy now' ), $row['fields'] );
		$this->assertSame( '192.0.2.1', $row['ip'] );
		$this->assertSame( 'curl/8.0', $row['ua_short'] );
		$this->assertSame( 'held', $row['status'] );
		$this->assertEqualsWithDelta( time(), strtotime( $row['ts'] . ' UTC' ), 5 );
	}

	public function test_password_fields_are_never_stored() {
		$id = $this->add(
			array(
				'fields' => array(
					'user_login' => 'bob',
					'password'   => 'secret1',
					'user_Pass2' => 'secret2',
					'group'      => array( 'PassPhrase' => 'secret3' ),
				),
			)
		);
		$this->assertSame(
			array(
				'user_login' => 'bob',
				'group'      => array(),
			),
			Log::get( $id )['fields']
		);
	}

	public function test_a_long_value_is_cut_to_5000_characters() {
		$id = $this->add( array( 'fields' => array( 'message' => str_repeat( 'é', 6000 ) ) ) );
		$this->assertSame( str_repeat( 'é', 5000 ), Log::get( $id )['fields']['message'] );
	}

	public function test_a_100kb_submission_is_stored_under_64kb_with_truncated() {
		$fields = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$fields[ "field_{$i}" ] = str_repeat( 'x', 4000 );
		}
		$this->assertGreaterThan( 100000, strlen( (string) wp_json_encode( $fields ) ) );

		global $wpdb;
		$id     = $this->add( array( 'fields' => $fields ) );
		$stored = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT fields FROM %i WHERE id = %d', Log::table(), $id ) );
		$this->assertLessThanOrEqual( Log::MAX_JSON_BYTES, strlen( $stored ) );

		$decoded = Log::get( $id )['fields'];
		$this->assertTrue( $decoded['_truncated'] );
		$this->assertSame( $fields['field_0'], $decoded['field_0'], 'Fields are dropped from the end.' );
		$this->assertArrayNotHasKey( 'field_24', $decoded );
	}

	public function test_strings_longer_than_their_column_are_cut_to_fit() {
		$id  = $this->add(
			array(
				'form'     => str_repeat( 'f', 60 ),
				'ua_short' => str_repeat( 'u', 300 ),
			)
		);
		$row = Log::get( $id );
		$this->assertSame( str_repeat( 'f', 40 ), $row['form'] );
		$this->assertSame( str_repeat( 'u', 100 ), $row['ua_short'] );
	}

	public function test_insert_without_the_table_returns_0_quietly() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', Log::table() ) );
		$this->assertFalse( Log::exists() );

		$written = array();
		$track   = static function ( $name ) use ( &$written ) {
			$written[] = $name;
		};
		foreach ( array( 'added_option', 'updated_option', 'setted_transient', 'setted_site_transient' ) as $hook ) {
			add_action( $hook, $track );
		}
		$log = wp_tempnam( 'perfspam-error-log' );
		$old = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		ob_start();
		$id     = $this->add();
		$output = ob_get_clean();

		ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $log );

		$this->assertSame( 0, $id );
		$this->assertSame( '', $output );
		$this->assertSame( '', $logged );
		$this->assertSame( array(), $written );
	}

	public function test_query_defaults_to_held_newest_first() {
		$old    = $this->add();
		$new    = $this->add();
		$same_a = $this->add();
		$same_b = $this->add();
		$gone   = $this->add();
		$this->set_ts( $old, '2026-01-01 00:00:00' );
		$this->set_ts( $new, '2026-03-01 00:00:00' );
		$this->set_ts( $same_a, '2026-02-01 00:00:00' );
		$this->set_ts( $same_b, '2026-02-01 00:00:00' );
		Log::set_status( $gone, 'deleted' );

		$result = Log::query();
		$this->assertSame( 4, $result['total'] );
		$this->assertSame( array( $new, $same_b, $same_a, $old ), array_column( $result['rows'], 'id' ) );
		$this->assertSame( array( 'comment' => 'Buy now' ), $result['rows'][0]['fields'] );
		$this->assertSame( array( $gone ), array_column( Log::query( array( 'status' => 'deleted' ) )['rows'], 'id' ) );
	}

	public function test_query_filters_alone_and_together() {
		$cf7_fast  = $this->add(
			array(
				'form'   => 'cf7',
				'reason' => 'too_fast',
			)
		);
		$cf7_honey = $this->add( array( 'form' => 'cf7' ) );
		$comment   = $this->add( array( 'reason' => 'too_fast' ) );

		$ids = static fn( array $args ) => array_column( Log::query( $args )['rows'], 'id' );
		$this->assertSame( array( $cf7_honey, $cf7_fast ), $ids( array( 'form' => 'cf7' ) ) );
		$this->assertSame( array( $comment, $cf7_fast ), $ids( array( 'reason' => 'too_fast' ) ) );
		$this->assertSame(
			array( $cf7_fast ),
			$ids(
				array(
					'form'   => 'cf7',
					'reason' => 'too_fast',
				)
			)
		);
		$this->assertSame( 1, Log::query( array( 'form' => 'comments' ) )['total'] );
	}

	public function test_query_searches_the_fields() {
		$match = $this->add( array( 'fields' => array( 'email' => 'Zoë@example.com' ) ) );
		$this->add( array( 'fields' => array( 'email' => 'other@example.com' ) ) );
		$this->add( array( 'fields' => array( 'note' => '100% off' ) ) );

		$this->assertSame( array( $match ), array_column( Log::query( array( 'search' => 'Zoë' ) )['rows'], 'id' ) );
		$this->assertSame( 1, Log::query( array( 'search' => '0%' ) )['total'], 'LIKE wildcards are literal.' );
	}

	public function test_query_pages() {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->add();
		}
		$ids = array_reverse( $ids );

		$page = static fn( int $page, int $per_page ) => Log::query(
			array(
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
		$this->assertSame( array_slice( $ids, 0, 2 ), array_column( $page( 1, 2 )['rows'], 'id' ) );
		$this->assertSame( array_slice( $ids, 4, 1 ), array_column( $page( 3, 2 )['rows'], 'id' ) );
		$this->assertSame( 5, $page( 3, 2 )['total'] );
		$this->assertCount( 5, $page( 1, 1000 )['rows'], 'per_page is capped at 100, not ignored.' );
	}

	public function test_query_runs_two_queries() {
		global $wpdb;
		$this->add();
		$before = $wpdb->num_queries;
		Log::query( array( 'search' => 'Buy' ) );
		$this->assertSame( 2, $wpdb->num_queries - $before );
	}

	public function test_set_status() {
		$id = $this->add();
		$this->assertTrue( Log::set_status( $id, 'released' ) );
		$this->assertSame( 'released', Log::get( $id )['status'] );
		$this->assertFalse( Log::set_status( $id, 'spam' ), 'Unknown statuses are refused.' );
		$this->assertFalse( Log::set_status( $id + 1000, 'held' ), 'A missing row changes nothing.' );
		$this->assertNull( Log::get( $id + 1000 ) );
	}

	public function test_blocked_counts_sums_7_and_30_days_by_form_and_reason_in_every_status_in_one_query() {
		global $wpdb;
		$now  = time();
		$rows = array(
			// form, reason, days old, status.
			array( 'comments', 'honeypot', 2, 'held' ),
			array( 'comments', 'honeypot', 10, 'released' ),
			array( 'comments', 'too_fast', 2, 'deleted' ),
			array( 'cf7', 'honeypot', 10, 'held' ),
			array( 'cf7', 'no_token', 2, 'released' ),
			array( 'cf7', 'no_token', 10, 'deleted' ),
			array( 'cf7', 'no_token', 40, 'held' ),
		);
		foreach ( $rows as $row ) {
			$id = $this->add(
				array(
					'form'   => $row[0],
					'reason' => $row[1],
				)
			);
			$this->set_ts( $id, gmdate( 'Y-m-d H:i:s', $now - $row[2] * DAY_IN_SECONDS ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE id = %d', Log::table(), $row[3], $id ) );
		}

		$before = $wpdb->num_queries;
		$counts = Log::blocked_counts( $now );
		$this->assertSame( 1, $wpdb->num_queries - $before );

		$keyed = array();
		foreach ( $counts as $count ) {
			$keyed[ $count['form'] . '/' . $count['reason'] ] = array( $count['d7'], $count['d30'] );
		}
		ksort( $keyed );
		$this->assertSame(
			array(
				'cf7/honeypot'      => array( 0, 1 ),
				'cf7/no_token'      => array( 1, 2 ),
				'comments/honeypot' => array( 1, 2 ),
				'comments/too_fast' => array( 1, 1 ),
			),
			$keyed
		);
	}

	public function test_blocked_counts_is_null_when_the_table_is_missing() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		$this->assertNull( Log::blocked_counts( time() ) );
	}

	public function test_for_email_escapes_like_wildcards_and_leaves_out_deleted_rows() {
		$exact   = $this->add( array( 'fields' => array( 'email' => 'a_b%c@example.com' ) ) );
		$deleted = $this->add( array( 'fields' => array( 'email' => 'a_b%c@example.com' ) ) );
		$this->add( array( 'fields' => array( 'email' => 'axbyc@example.com' ) ) );
		$this->add( array( 'fields' => array( 'email' => 'a_bzzc@example.com' ) ) );
		Log::delete( array( $deleted ) );

		$rows = Log::for_email( 'A_B%C@example.com', 1, 50 );

		$this->assertSame( array( $exact ), array_column( $rows, 'id' ) );
		$this->assertSame( array( 'email' => 'a_b%c@example.com' ), $rows[0]['fields'] );
	}

	public function test_for_email_pages_oldest_first_and_is_empty_without_the_table() {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->add( array( 'fields' => array( 'email' => 'jane@example.com' ) ) );
		}
		$this->assertSame( array_slice( $ids, 0, 2 ), array_column( Log::for_email( 'jane@example.com', 1, 2 ), 'id' ) );
		$this->assertSame( array( $ids[2] ), array_column( Log::for_email( 'jane@example.com', 2, 2 ), 'id' ) );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		$this->assertSame( array(), Log::for_email( 'jane@example.com', 1, 50 ) );
	}
}
