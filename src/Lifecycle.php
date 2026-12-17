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
 * created later while the plugin is network-active. Deactivation keeps the data; uninstall removes
 * it from every site whose "Keep data" setting is off (SPEC §10).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall drops our table and finds our options by prefix.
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
	 * Uninstall (uninstall.php): on each site, unless it ticked "Keep data", drop the log table and
	 * remove every option, transient and cron event of ours. On a network, also our network options.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				self::uninstall_site();
			} finally {
				restore_current_blog();
			}
		}
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", self::prefixed( '' ) ) );
		array_map( 'delete_site_option', $names );
	}

	/**
	 * Uninstall on the current site, unless it keeps its data.
	 */
	private static function uninstall_site(): void {
		if ( true === Settings::get( 'keep_data' ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );

		// Found by prefix, so options added later are covered too. delete_option() keeps the
		// options cache right, which one DELETE … LIKE would leave stale for the rest of the request.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				self::prefixed( '' ),
				self::prefixed( '_transient_' ),
				self::prefixed( '_transient_timeout_' ),
				self::prefixed( '_site_transient_' ),
				self::prefixed( '_site_transient_timeout_' )
			)
		);
		array_map( 'delete_option', $names );

		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'perfspam_' ) ) {
					wp_unschedule_hook( (string) $hook ); // Every event of the hook, whatever its arguments.
				}
			}
		}
	}

	/**
	 * A LIKE pattern for names that start with $before followed by our prefix.
	 *
	 * @param string $before E.g. `_transient_`.
	 */
	private static function prefixed( string $before ): string {
		global $wpdb;
		return $wpdb->esc_like( $before . 'perfspam_' ) . '%';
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
