<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\SpamProtection
 */

$perfspam_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perfspam_tests_dir ) {
	$perfspam_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perfspam_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perfspam_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perfspam_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/accessible.php';

// WooCommerce and the form plugins of SPEC §9, each when the site has it (both on by default in
// .dev.env: WOOCOMMERCE=on, FORM_PLUGINS=on); each integration's tests skip without its plugin.
$perfspam_plugins_dir   = dirname( __DIR__, 3 );
$perfspam_other_plugins = array(
	'woocommerce/woocommerce.php',
	'contact-form-7/wp-contact-form-7.php',
	'wpforms-lite/wpforms.php',
	'fluentform/fluentform.php',
	'formidable/formidable.php',
	'bbpress/bbpress.php',
	'akismet/akismet.php',
);

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $perfspam_plugins_dir, $perfspam_other_plugins ) {
		foreach ( $perfspam_other_plugins as $perfspam_plugin ) {
			if ( file_exists( $perfspam_plugins_dir . '/' . $perfspam_plugin ) ) {
				require $perfspam_plugins_dir . '/' . $perfspam_plugin;
			}
		}
		require dirname( __DIR__, 2 ) . '/performant-spam-protection.php';
	}
);

// The plugins' tables in the test database, as activation creates them on a real site.
tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			// Headers are already sent in a test run: no session cookie at logout.
			add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		}
		// WPForms Lite and Fluent Forms create their tables in their activation hooks.
		foreach ( array( 'wpforms-lite/wpforms.php', 'fluentform/fluentform.php' ) as $perfspam_plugin ) {
			if ( has_action( 'activate_' . $perfspam_plugin ) ) {
				do_action( 'activate_' . $perfspam_plugin, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's activation hook for that plugin.
			}
		}
		// Formidable creates its tables in its upgrade routine, not on activation.
		if ( class_exists( 'FrmAppController' ) ) {
			FrmAppController::install();
		}
	}
);

require $perfspam_tests_dir . '/includes/bootstrap.php';

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
