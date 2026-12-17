<?php
/**
 * Plugin entry point.
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §7, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// The schema check reads an option, so it runs on the Plugins screen only: never on the
		// front end, and not on other admin screens, which SPEC §8 holds to +0 queries.
		add_action( 'load-plugins.php', array( Log::class, 'maybe_install' ) );
		add_action( 'wp_initialize_site', array( Lifecycle::class, 'initialize_site' ), 20 );
		add_action( Prune::HOOK, array( Prune::class, 'run' ) );
		add_action( 'admin_init', array( Lifecycle::class, 'ensure_prune_scheduled' ) );
		add_action( 'rest_api_init', array( Rest\TokenRoute::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\ReleaseRoute::class, 'register' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'register_eraser' ) );
		add_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) );
		AllowList::register();
		Settings::register();
		Integrations\Comments::register();
		Integrations\Registration::register();
		// Each form plugin's integration is loaded only when that plugin is active (SPEC §6 F1).
		if ( class_exists( 'WooCommerce', false ) ) {
			Integrations\WooRegistration::register();
		}
		if ( defined( 'WPCF7_VERSION' ) ) {
			Integrations\ContactForm7::register();
		}
		if ( function_exists( 'wpforms' ) ) {
			Integrations\WPForms::register();
		}
		if ( defined( 'FLUENTFORM' ) ) {
			Integrations\FluentForms::register();
		}
		if ( class_exists( 'FrmAppHelper' ) ) {
			Integrations\Formidable::register();
		}
		if ( function_exists( 'bbpress' ) ) {
			Integrations\BbPress::register();
		}
		if ( is_admin() ) {
			Admin\LogScreen::register();
			SiteHealth::register();
		}
		// Only under WP-CLI: web requests never load the command class (SPEC §6 F8).
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfspam_loaded' );
	}
}
