<?php
/**
 * The daily prune: retention, the row cap, batches, filters, and the schedule (SPEC §5 Must never 7).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Lifecycle;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Prune;
use WP_UnitTestCase;

/**
 * Covers Prune and its schedule. The test suite turns CREATE TABLE into CREATE TEMPORARY TABLE, so
 * each test starts from a fresh table and leaves nothing behind.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class PruneTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Log::install();
	}

	public function tear_down() {
		global $wpdb;
		remove_all_filters( 'query' );
		remove_all_filters( 'perfspam_retention_days' );
		remove_all_filters( 'perfspam_max_rows' );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		wp_clear_scheduled_hook( Prune::HOOK );
		parent::tear_down();
	}

	/**
	 * Insert a row with a given age, in seconds, straight into the table.
	 *
	 * @param int $age_seconds How old the row is.
	 */
	private function add_row( int $age_seconds ): void {
		global $wpdb;
		$wpdb->insert(
			Log::table(),
			array(
				'ts'     => gmdate( 'Y-m-d H:i:s', time() - $age_seconds ),
				'form'   => 'comments',
				'reason' => 'honeypot',
				'fields' => '{}',
				'status' => 'held',
			)
		);
	}

	/**
	 * Insert $count rows, one per second of age, oldest first, and return their IDs in order.
	 *
	 * @param int $count       How many rows.
	 * @param int $age_seconds Age of the newest row, so every row is recent unless asked otherwise.
	 * @return int[] IDs, oldest first.
	 */
	private function add_rows( int $count, int $age_seconds = 3600 ): array {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$this->add_row( $age_seconds + ( $count - $i ) );
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	/**
	 * Every DELETE the run sends to the database.
	 *
	 * @return string[]
	 */
	private function run_and_record_deletes(): array {
		$deletes = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$deletes ) {
				if ( str_starts_with( $sql, 'DELETE' ) ) {
					$deletes[] = $sql;
				}
				return $sql;
			}
		);
		Prune::run();
		return $deletes;
	}

	public function test_rows_older_than_the_retention_go_and_newer_rows_stay() {
		global $wpdb;
		$this->add_row( 31 * DAY_IN_SECONDS );
		$this->add_row( 29 * DAY_IN_SECONDS );

		Prune::run();

		$ages = $wpdb->get_col( $wpdb->prepare( 'SELECT ts FROM %i', Log::table() ) );
		$this->assertCount( 1, $ages );
		$this->assertGreaterThan( gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), $ages[0] );
	}

	public function test_the_cap_keeps_the_newest_thousand_by_ts_then_id() {
		global $wpdb;
		$ids = $this->add_rows( 1200 );

		Prune::run();

		$kept = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY ts ASC, id ASC', Log::table() ) ) );
		$this->assertCount( 1000, $kept );
		$this->assertSame( array_slice( $ids, 200 ), $kept );
	}

	public function test_deletes_run_in_batches_of_500_with_a_limit() {
		global $wpdb;
		$this->add_rows( 1700, 31 * DAY_IN_SECONDS );

		$deletes = $this->run_and_record_deletes();

		$this->assertCount( 4, $deletes );
		foreach ( $deletes as $sql ) {
			$this->assertStringContainsString( 'LIMIT 500', $sql );
		}
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ) );
	}

	public function test_the_retention_filter_changes_how_long_rows_are_kept() {
		global $wpdb;
		add_filter(
			'perfspam_retention_days',
			static function () {
				return 1;
			}
		);
		$this->add_row( 2 * DAY_IN_SECONDS );
		$this->add_row( HOUR_IN_SECONDS );

		Prune::run();

		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ) );
	}

	public function test_the_cap_filter_changes_the_row_limit_and_zero_falls_back_to_the_default() {
		global $wpdb;
		add_filter(
			'perfspam_max_rows',
			static function () {
				return 5;
			}
		);
		$this->add_rows( 8 );
		Prune::run();
		$this->assertSame( '5', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ) );

		remove_all_filters( 'perfspam_max_rows' );
		add_filter(
			'perfspam_max_rows',
			static function () {
				return 0;
			}
		);
		$this->add_rows( 1200 );
		Prune::run();
		$this->assertSame( '1000', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ) );
	}

	public function test_a_missing_table_gets_no_delete_and_no_notice() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );

		$deletes = $this->run_and_record_deletes();

		$this->assertSame( array(), $deletes );
	}

	public function test_activation_schedules_a_daily_prune_and_deactivation_clears_it() {
		Lifecycle::activate( false );

		$this->assertNotFalse( wp_next_scheduled( Prune::HOOK ) );
		$this->assertSame( 'daily', wp_get_schedule( Prune::HOOK ) );

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( Prune::HOOK ) );
	}

	public function test_the_schedule_is_restored_on_admin_init_when_missing() {
		$this->assertFalse( wp_next_scheduled( Prune::HOOK ) );

		Lifecycle::ensure_prune_scheduled();

		$this->assertNotFalse( wp_next_scheduled( Prune::HOOK ) );
	}

	public function test_status_reports_rows_cap_and_retention() {
		$this->add_rows( 3 );

		$this->assertSame(
			array(
				'rows'           => 3,
				'cap'            => 1000,
				'retention_days' => 30,
			),
			Prune::status()
		);
	}
}
