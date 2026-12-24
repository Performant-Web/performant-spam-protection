<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\SpamProtection
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfspam_like  = '%' . $wpdb->esc_like( 'perfspam' ) . '%';
$perfspam_found = array();
$perfspam_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfspam_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfspam_found[] = $where . ':' . $name;
	}
};

$perfspam_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfspam_sites as $perfspam_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfspam_site );
	}
	$perfspam_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfspam_like ) );
	$perfspam_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfspam_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfspam_hooks ) {
		foreach ( array_keys( (array) $perfspam_hooks ) as $perfspam_hook ) {
			if ( false !== strpos( (string) $perfspam_hook, 'perfspam' ) ) {
				$perfspam_found[] = 'cron:' . $perfspam_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfspam_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfspam' ) . '%' ) );
	$perfspam_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfspam_groups ) ) ) ) {
		$perfspam_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfspam_groups} WHERE slug LIKE %s", $perfspam_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfspam_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfspam_like ) );
}
$perfspam_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfspam_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfspam*' ) as $perfspam_path ) {
	$perfspam_found[] = 'uploads:' . basename( (string) $perfspam_path );
}

$perfspam_found = array_values( array_unique( $perfspam_found ) );
sort( $perfspam_found );
echo wp_json_encode( $perfspam_found );
