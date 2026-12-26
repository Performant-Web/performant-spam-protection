<?php
/**
 * Activation creates the log table; deactivation keeps it; on a network, every site gets one.
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\AdminNote;
use Performant\SpamProtection\Lifecycle;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Prune;
use Performant\SpamProtection\Settings;
use WP_UnitTestCase;

/**
 * Covers Lifecycle.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class LifecycleTest extends WP_UnitTestCase {

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( Settings::OPTION );
		delete_option( AdminNote::OPTION );
		delete_option( 'perfspam_later_option' );
		delete_transient( 'perfspam_later' );
		wp_clear_scheduled_hook( Prune::HOOK );
		wp_clear_scheduled_hook( 'perfspam_later_event' );
		parent::tear_down();
	}

	public function test_activation_creates_the_table_and_deactivation_keeps_it() {
		$this->assertFalse( Log::exists() );
		Lifecycle::activate( false );
		$this->assertTrue( Log::exists() );

		$id = Log::insert(
			array(
				'form'   => 'comments',
				'reason' => 'honeypot',
				'fields' => array( 'comment' => 'x' ),
			)
		);
		Lifecycle::deactivate();
		$this->assertTrue( Log::exists() );
		$this->assertNotNull( Log::get( $id ) );
		$this->assertSame( Log::DB_VERSION, get_option( Log::DB_VERSION_OPTION ) );
	}

	public function test_uninstall_removes_the_table_options_transients_and_events() {
		$this->store_everything( false );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->stored() );
	}

	public function test_uninstall_removes_the_admin_note_switch() {
		update_option( AdminNote::OPTION, '0' );

		Lifecycle::uninstall();

		$this->assertFalse( get_option( AdminNote::OPTION, false ) );
	}

	public function test_uninstall_keeps_everything_when_keep_data_is_ticked() {
		$this->store_everything( true );
		$before = $this->stored();

		Lifecycle::uninstall();

		$this->assertSame( $before, $this->stored() );
		$this->assertTrue( Log::exists() );
		$this->assertSame( array( 'keep_data' => true ), get_option( Settings::OPTION ) );
	}

	/**
	 * Each site of a network decides for itself.
	 *
	 * @group multisite
	 */
	public function test_uninstall_on_a_network_follows_each_sites_keep_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: a single site has no other site to keep or clear.' );
		}
		$keeps     = self::factory()->blog->create();
		$clears    = self::factory()->blog->create();
		$keep_data = array(
			$keeps  => true,
			$clears => false,
		);
		foreach ( $keep_data as $site => $keep ) {
			switch_to_blog( $site );
			$this->store_everything( $keep );
			restore_current_blog();
		}
		update_site_option( 'perfspam_later_network_option', 1 );

		Lifecycle::uninstall();

		switch_to_blog( $keeps );
		$kept = $this->stored();
		restore_current_blog();
		switch_to_blog( $clears );
		$cleared = $this->stored();
		restore_current_blog();

		$this->assertContains( 'table', $kept );
		$this->assertContains( 'option:' . Settings::OPTION, $kept );
		$this->assertSame( array(), $cleared );
		$this->assertFalse( get_site_option( 'perfspam_later_network_option' ) );
		$this->drop_on( array( $keeps ) );
	}

	public function test_hooks_are_registered() {
		$this->assertNotFalse( has_action( 'load-plugins.php', array( Log::class, 'maybe_install' ) ) );
		$this->assertSame( 20, has_action( 'wp_initialize_site', array( Lifecycle::class, 'initialize_site' ) ) );
	}

	/**
	 * Network activation: every existing site.
	 *
	 * @group multisite
	 */
	public function test_network_activation_creates_a_table_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$sites = array( get_current_blog_id(), self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $site ) {
			$this->assertFalse( $this->exists_on( $site ), "No table on site {$site} before activation." );
		}

		Lifecycle::activate( true );

		foreach ( $sites as $site ) {
			$this->assertTrue( $this->exists_on( $site ), "Table on site {$site}." );
		}
		$this->drop_on( $sites );
	}

	/**
	 * A site created later, only while network-active.
	 *
	 * @group multisite
	 */
	public function test_a_new_site_gets_a_table_while_network_active() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$plugin = plugin_basename( PERFSPAM_FILE );
		update_site_option( 'active_sitewide_plugins', array( $plugin => time() ) );
		$active = self::factory()->blog->create();

		update_site_option( 'active_sitewide_plugins', array() );
		$inactive = self::factory()->blog->create();

		$this->assertTrue( $this->exists_on( $active ) );
		$this->assertFalse( $this->exists_on( $inactive ), 'Not network-active: no table.' );
		$this->drop_on( array( $active ) );
	}

	/**
	 * On the current site: the table, a row, settings, a later option, a transient and two events.
	 *
	 * @param bool $keep_data The "Keep data" setting.
	 */
	private function store_everything( bool $keep_data ): void {
		Lifecycle::activate( false );
		Log::insert(
			array(
				'form'   => 'comments',
				'reason' => 'honeypot',
				'fields' => array( 'comment' => 'x' ),
			)
		);
		update_option( Settings::OPTION, array( 'keep_data' => $keep_data ) );
		update_option( 'perfspam_later_option', 1, false );
		set_transient( 'perfspam_later', 1, HOUR_IN_SECONDS );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfspam_later_event' );
	}

	/**
	 * What of ours the current site holds: the table, options (transients included) and events.
	 *
	 * @return string[]
	 */
	private function stored(): array {
		global $wpdb;
		$found = Log::exists() ? array( 'table' ) : array();
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", '%' . $wpdb->esc_like( 'perfspam_' ) . '%' ) );
		foreach ( $names as $name ) {
			$found[] = 'option:' . $name;
		}
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'perfspam_' ) ) {
					$found[] = 'cron:' . $hook;
				}
			}
		}
		return $found;
	}

	/**
	 * Whether the log table exists on a site.
	 *
	 * @param int $site Site ID.
	 */
	private function exists_on( int $site ): bool {
		switch_to_blog( $site );
		$exists = Log::exists();
		restore_current_blog();
		return $exists;
	}

	/**
	 * Drop the log table on each site.
	 *
	 * @param int[] $sites Site IDs.
	 */
	private function drop_on( array $sites ): void {
		global $wpdb;
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
			delete_option( Log::DB_VERSION_OPTION );
			restore_current_blog();
		}
	}
}
