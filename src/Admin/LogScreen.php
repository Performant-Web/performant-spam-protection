<?php
/**
 * The log screen: Settings → Spam Protection (SPEC §6 F3, §11 Decision 6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Admin;

use Performant\SpamProtection\Log;

/**
 * One submenu under Settings and nothing elsewhere. Lists held submissions (LogTable), deletes them
 * (single and bulk), and repairs a missing table. Loaded in admin only; adds nothing to other screens.
 */
final class LogScreen {

	public const SLUG = 'performant-spam-protection';

	/** The nonce action for Delete: WP_List_Table's bulk nonce, so the row link and the bulk form share it. */
	public const DELETE_NONCE = 'bulk-submissions';
	public const REPAIR_NONCE = 'perfspam_repair';

	/**
	 * Why Repair failed, for this request's render.
	 *
	 * @var string|null
	 */
	private static ?string $repair_error = null;

	/**
	 * Hook in, from Plugin::boot(), in admin only.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
	}

	/**
	 * The capability the screen and its actions need.
	 */
	public static function capability(): string {
		/**
		 * Filters the capability that sees the log and acts on it. Default manage_options.
		 *
		 * @param string $capability Capability.
		 */
		return (string) apply_filters( 'perfspam_capability', 'manage_options' );
	}

	/**
	 * The screen's URL.
	 */
	public static function url(): string {
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	/**
	 * Add Settings → Spam Protection, and handle its actions before any output.
	 */
	public static function add_menu(): void {
		$hook = add_options_page(
			__( 'Spam Protection', 'performant-spam-protection' ),
			__( 'Spam Protection', 'performant-spam-protection' ),
			self::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * On the screen's load: run the requested action, then redirect back.
	 */
	public static function load(): void {
		$redirect = self::handle();
		if ( null !== $redirect && wp_safe_redirect( $redirect ) ) {
			exit;
		}
	}

	/**
	 * Run Delete or Repair when asked for, after the capability and nonce checks.
	 *
	 * @return string|null Where to go next, or null to show the screen.
	 */
	public static function handle(): ?string {
		self::authorize();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked below, before anything changes.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : '';
		if ( '' === $action || '-1' === $action ) {
			$action = isset( $_REQUEST['action2'] ) && is_string( $_REQUEST['action2'] ) ? sanitize_key( $_REQUEST['action2'] ) : '';
		}
		if ( 'delete' === $action ) {
			check_admin_referer( self::DELETE_NONCE );
			$ids     = isset( $_REQUEST['ids'] ) ? array_map( 'intval', (array) wp_unslash( $_REQUEST['ids'] ) ) : array();
			$deleted = Log::delete( $ids );
			return add_query_arg(
				array(
					'status'  => LogTable::status(),
					'deleted' => $deleted,
				),
				self::url()
			);
		}
		// phpcs:enable
		if ( 'perfspam_repair' === $action ) {
			check_admin_referer( self::REPAIR_NONCE );
			return self::repair();
		}
		return null;
	}

	/**
	 * Recreate the table; on failure, keep the database's error for the screen.
	 *
	 * @return string|null The screen's URL, or null to show the error.
	 */
	private static function repair(): ?string {
		global $wpdb;
		Log::install();
		if ( Log::exists() ) {
			return self::url();
		}
		self::$repair_error = (string) $wpdb->last_error;
		return null;
	}

	/**
	 * Stop anyone without the capability.
	 */
	private static function authorize(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-spam-protection' ), 403 );
		}
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		self::authorize();
		echo '<div class="wrap"><h1>' . esc_html__( 'Spam Protection', 'performant-spam-protection' ) . '</h1>';
		$summary = Log::summary();
		if ( null === $summary ) {
			self::render_missing();
			echo '</div>';
			return;
		}
		self::render_notice();
		$table = new LogTable( $summary );
		$table->prepare_items();
		$table->views();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="status" value="' . esc_attr( LogTable::status() ) . '" />';
		$table->search_box( __( 'Search', 'performant-spam-protection' ), 'perfspam-search' );
		$table->display();
		echo '</form></div>';
	}

	/**
	 * "N submissions deleted.", after a Delete.
	 */
	private static function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a count to show, nothing changes.
		if ( ! isset( $_GET['deleted'] ) ) {
			return;
		}
		$count = absint( $_GET['deleted'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		/* translators: %s: number of submissions. */
		$text = sprintf( _n( '%s submission deleted.', '%s submissions deleted.', $count, 'performant-spam-protection' ), number_format_i18n( $count ) );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The missing-table state, with Repair.
	 */
	private static function render_missing(): void {
		if ( null !== self::$repair_error ) {
			/* translators: %s: the database's error message. */
			$text = sprintf( __( 'Repair failed: %s', 'performant-spam-protection' ), self::$repair_error );
			echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p></div>';
		}
		echo '<p>' . esc_html__( "The log table is missing, so blocked submissions can't be kept.", 'performant-spam-protection' ) . '</p>';
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( self::REPAIR_NONCE );
		echo '<input type="hidden" name="action" value="perfspam_repair" />';
		submit_button( __( 'Repair', 'performant-spam-protection' ), 'primary', 'submit', false );
		echo '</form>';
	}
}
