<?php
/**
 * Activation, deactivation and new sites on a network.
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use WP_Site;

/**
 * Creates the log table on activation, on every site for a network activation, and on a site
 * created later while the plugin is network-active. Deactivation keeps the data (SPEC §10).
 */
final class Lifecycle {

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Whether the plugin is being activated for the whole network.
	 */
	public static function activate( $network_wide = false ): void {
		self::ensure_prune_scheduled();
		if ( ! $network_wide || ! is_multisite() ) {
			Log::install();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			self::install_on( (int) $site_id );
		}
	}

	/**
	 * Deactivation hook. The table and its version option are kept (SPEC §10): forms go back to
	 * working unprotected and nothing is lost. Only the prune schedule stops.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Prune::HOOK );
	}

	/**
	 * Schedule the daily prune if nothing is scheduled. Also run on admin_init, so a schedule lost
	 * to a cron reset comes back.
	 */
	public static function ensure_prune_scheduled(): void {
		if ( ! wp_next_scheduled( Prune::HOOK ) ) {
			wp_schedule_event( time(), 'daily', Prune::HOOK );
		}
	}

	/**
	 * A site was created (wp_initialize_site, after WordPress made its tables): give it a table
	 * when the plugin is network-active. A site that activates the plugin itself gets one then.
	 *
	 * @param WP_Site $site The new site.
	 */
	public static function initialize_site( WP_Site $site ): void {
		$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( isset( $network_plugins[ plugin_basename( PERFSPAM_FILE ) ] ) ) {
			self::install_on( (int) $site->blog_id );
		}
	}

	/**
	 * Install the table on one site.
	 *
	 * @param int $site_id Site ID.
	 */
	private static function install_on( int $site_id ): void {
		switch_to_blog( $site_id );
		try {
			Log::install();
		} finally {
			restore_current_blog();
		}
	}
}
