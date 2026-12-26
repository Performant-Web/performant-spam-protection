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

	/** The integrations switched off on the Settings tab: a list of slugs, autoloaded (SPEC §6 F1). */
	public const FORMS_OFF = 'perfspam_forms_off';

	/**
	 * Each integration by its switch's slug: its class, and the forms it delivers on Not spam with
	 * the method that does it. A switched-off integration still delivers what it held (SPEC F4).
	 */
	private const INTEGRATIONS = array(
		'comments'         => array( Integrations\Comments::class, array( Integrations\Comments::FORM => 'deliver' ) ),
		'registration'     => array( Integrations\Registration::class, array() ),
		'woo_registration' => array( Integrations\WooRegistration::class, array() ),
		'cf7'              => array( Integrations\ContactForm7::class, array( Integrations\ContactForm7::FORM => 'deliver' ) ),
		'wpforms'          => array( Integrations\WPForms::class, array( Integrations\WPForms::FORM => 'deliver' ) ),
		'fluentforms'      => array( Integrations\FluentForms::class, array( Integrations\FluentForms::FORM => 'deliver' ) ),
		'formidable'       => array( Integrations\Formidable::class, array( Integrations\Formidable::FORM => 'deliver' ) ),
		'caldera'          => array( Integrations\CalderaForms::class, array( Integrations\CalderaForms::FORM => 'deliver' ) ),
		'toolset'          => array( Integrations\ToolsetForms::class, array( Integrations\ToolsetForms::FORM => 'deliver' ) ),
		'tml_registration' => array( Integrations\ThemeMyLogin::class, array( Integrations\ThemeMyLogin::FORM => 'deliver' ) ),
		'bbpress'          => array(
			Integrations\BbPress::class,
			array(
				Integrations\BbPress::TOPIC => 'deliver_topic',
				Integrations\BbPress::REPLY => 'deliver_reply',
			),
		),
	);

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
		self::register_integrations();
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

	/**
	 * Register each integration whose plugin is active. One switched off on the Settings tab gets
	 * only its name and its delivery: no field, no script, no check and nothing logged.
	 */
	public static function register_integrations(): void {
		$off = self::forms_off();
		foreach ( self::active_integrations() as $slug ) {
			list( $class, $deliveries ) = self::INTEGRATIONS[ $slug ];
			if ( ! in_array( $slug, $off, true ) ) {
				$class::register();
				continue;
			}
			add_filter( 'perfspam_form_name', array( $class, 'name_form' ), 10, 2 );
			foreach ( $deliveries as $form => $method ) {
				$deliver = array( $class, $method );
				if ( is_callable( $deliver ) ) {
					Release::register( $form, $deliver );
				}
			}
		}
	}

	/**
	 * The slugs of every integration we have, active or not.
	 *
	 * @return string[]
	 */
	public static function integrations(): array {
		return array_keys( self::INTEGRATIONS );
	}

	/**
	 * The slugs of the integrations whose plugin is active.
	 *
	 * @return string[]
	 */
	public static function active_integrations(): array {
		return array_values( array_filter( self::integrations(), array( self::class, 'is_active' ) ) );
	}

	/**
	 * Whether an integration's plugin is active, so it is loaded (SPEC §6 F1). Comments and
	 * WordPress registration always are.
	 *
	 * @param string $slug An integration slug.
	 */
	public static function is_active( string $slug ): bool {
		switch ( $slug ) {
			case 'woo_registration':
				return class_exists( 'WooCommerce', false );
			case 'cf7':
				return defined( 'WPCF7_VERSION' );
			case 'wpforms':
				return function_exists( 'wpforms' );
			case 'fluentforms':
				return defined( 'FLUENTFORM' );
			case 'formidable':
				return class_exists( 'FrmAppHelper' );
			case 'caldera':
				return defined( 'CFCORE_VER' );
			case 'toolset':
				return defined( 'CRED_FE_VERSION' );
			case 'tml_registration':
				return defined( 'THEME_MY_LOGIN_VERSION' );
			case 'bbpress':
				return function_exists( 'bbpress' );
			default:
				return isset( self::INTEGRATIONS[ $slug ] );
		}
	}

	/**
	 * The switched-off slugs. Read from the autoloaded options, not get_option(): while the option
	 * is absent, get_option() would query for it on every request (SPEC §8, +0 queries).
	 *
	 * @return string[]
	 */
	public static function forms_off(): array {
		$all = wp_load_alloptions();
		$off = isset( $all[ self::FORMS_OFF ] ) ? maybe_unserialize( $all[ self::FORMS_OFF ] ) : array();
		return is_array( $off ) ? array_values( array_filter( $off, 'is_string' ) ) : array();
	}
}
