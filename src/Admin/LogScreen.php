<?php
/**
 * The log screen: Settings → Spam Protection (SPEC §6 F3, §11 Decision 6).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Admin;

use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Settings;

/**
 * One submenu under Settings and nothing elsewhere. Lists held submissions (LogTable), delivers them
 * (Not spam) and deletes them (single and bulk), and repairs a missing table. The Settings and Status tabs live here too. Loaded in admin only; adds nothing to other screens.
 */
final class LogScreen {

	public const SLUG = 'performant-spam-protection';

	/** The nonce action for Delete: WP_List_Table's bulk nonce, so the row link and the bulk form share it. */
	public const DELETE_NONCE = 'bulk-submissions';
	public const REPAIR_NONCE = 'perfspam_repair';

	/** Where a Not spam that failed leaves its message for the next page load, per user. */
	private const RELEASE_ERROR = 'perfspam_release_error_';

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
		if ( 'status' === self::tab() ) {
			add_action( 'admin_enqueue_scripts', array( StatusTab::class, 'enqueue' ) );
		}
	}

	/**
	 * Run Not spam, Delete or Repair when asked for, after the capability and nonce checks.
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
		if ( 'release' === $action ) {
			check_admin_referer( self::DELETE_NONCE );
			return self::release( isset( $_REQUEST['ids'] ) ? array_map( 'intval', (array) wp_unslash( $_REQUEST['ids'] ) ) : array() );
		}
		// phpcs:enable
		if ( 'perfspam_repair' === $action ) {
			check_admin_referer( self::REPAIR_NONCE );
			return self::repair();
		}
		return null;
	}

	/**
	 * Not spam: deliver each row. A failure's message is kept for the notice; the row stays held.
	 *
	 * @param int[] $ids Row IDs.
	 * @return string Back to the Held view.
	 */
	private static function release( array $ids ): string {
		$released = 0;
		$errors   = array();
		foreach ( $ids as $id ) {
			$result = Release::release( $id );
			if ( true === $result ) {
				++$released;
			} else {
				$errors[] = $result->get_error_message();
			}
		}
		if ( $errors ) {
			set_transient( self::RELEASE_ERROR . get_current_user_id(), implode( ' ', array_unique( $errors ) ), MINUTE_IN_SECONDS );
		}
		return add_query_arg(
			array(
				'status'         => 'held',
				'released'       => $released,
				'release_failed' => $errors ? 1 : null,
			),
			self::url()
		);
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
		$tab = self::render_tabs();
		if ( 'settings' === $tab ) {
			Settings::render_form();
			echo '</div>';
			return;
		}
		if ( 'status' === $tab ) {
			StatusTab::render();
			echo '</div>';
			return;
		}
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
	 * The open tab: log, settings or status.
	 */
	private static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show, nothing changes.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		return in_array( $tab, array( 'settings', 'status' ), true ) ? $tab : 'log';
	}

	/**
	 * The Log, Settings and Status tabs.
	 *
	 * @return string The open tab.
	 */
	private static function render_tabs(): string {
		$open = self::tab();
		$tabs = array(
			array( __( 'Log', 'performant-spam-protection' ), self::url(), 'log' === $open ),
			array( __( 'Settings', 'performant-spam-protection' ), add_query_arg( 'tab', 'settings', self::url() ), 'settings' === $open ),
			array( __( 'Status', 'performant-spam-protection' ), add_query_arg( 'tab', 'status', self::url() ), 'status' === $open ),
		);
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Spam Protection', 'performant-spam-protection' ) . '">';
		foreach ( $tabs as $tab ) {
			$current = $tab[2] ? ' nav-tab-active' : '';
			$aria    = $tab[2] ? ' aria-current="page"' : '';
			echo '<a href="' . esc_url( $tab[1] ) . '" class="nav-tab' . esc_attr( $current ) . '"' . $aria . '>' . esc_html( $tab[0] ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $aria is a fixed string.
		}
		echo '</nav>';
		return $open;
	}

	/**
	 * "N submissions deleted.", "Delivered." or why a Not spam failed, after the action.
	 */
	private static function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- counts to show, nothing changes.
		if ( isset( $_GET['deleted'] ) ) {
			$count = absint( $_GET['deleted'] );
			/* translators: %s: number of submissions. */
			self::notice( sprintf( _n( '%s submission deleted.', '%s submissions deleted.', $count, 'performant-spam-protection' ), number_format_i18n( $count ) ) );
		}
		$released = isset( $_GET['released'] ) ? absint( $_GET['released'] ) : 0;
		if ( 1 === $released ) {
			self::notice( __( 'Delivered.', 'performant-spam-protection' ) );
		} elseif ( $released > 1 ) {
			/* translators: %s: number of submissions. */
			self::notice( sprintf( _n( '%s submission delivered.', '%s submissions delivered.', $released, 'performant-spam-protection' ), number_format_i18n( $released ) ) );
		}
		if ( isset( $_GET['release_failed'] ) ) {
			$key   = self::RELEASE_ERROR . get_current_user_id();
			$error = (string) get_transient( $key );
			delete_transient( $key );
			self::notice( '' !== $error ? $error : __( 'It could not be delivered.', 'performant-spam-protection' ), 'error' );
		}
		// phpcs:enable
	}

	/**
	 * One notice.
	 *
	 * @param string $text Plain text.
	 * @param string $type success or error.
	 */
	private static function notice( string $text, string $type = 'success' ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The missing-table state, with Repair. The Status tab shows it too.
	 */
	public static function render_missing(): void {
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
