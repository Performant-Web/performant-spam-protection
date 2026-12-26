<?php
/**
 * The plugin's settings: one option, read only when a submission is judged (SPEC §6 F5, §8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use Performant\SpamProtection\Admin\LogScreen;

/**
 * Holds `perfspam_settings` (never autoloaded, so pages keep +0 queries), registers it with the
 * Settings API for the Settings tab, and cleans what the tab saves.
 */
final class Settings {

	public const OPTION = 'perfspam_settings';

	/** What the log may keep of an IP address. */
	private const IP_STORAGE = array( 'full', 'short', 'none' );

	/** Each key and its default. */
	private const DEFAULTS = array(
		'allow_emails'       => array(),
		'allow_ips'          => array(),
		'ip_storage'         => 'full',
		'keep_data'          => false,
		'deliver_without_js' => false,
	);

	/**
	 * Hook in, from Plugin::boot().
	 */
	public static function register(): void {
		add_filter( 'wp_default_autoload_value', array( self::class, 'autoload' ), 10, 2 );
		add_action( 'admin_init', array( self::class, 'register_setting' ) );
		add_filter( 'option_page_capability_' . self::OPTION, array( LogScreen::class, 'capability' ) );
	}

	/**
	 * One setting, with its default.
	 *
	 * @param string $key E.g. allow_emails.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return $saved[ $key ] ?? ( self::DEFAULTS[ $key ] ?? null );
	}

	/**
	 * Keep the settings out of autoload and the form switches in it, whoever adds them first: the
	 * settings are read only when a submission is judged, the switches on every request.
	 *
	 * @param bool|null $autoload What WordPress would decide.
	 * @param string    $option   The option's name.
	 * @return bool|null
	 */
	public static function autoload( $autoload, $option ) {
		if ( in_array( $option, array( Plugin::FORMS_OFF, AdminNote::OPTION ), true ) ) {
			return true;
		}
		return self::OPTION === $option ? false : $autoload;
	}

	/**
	 * Register the option with the Settings API, so options.php saves it.
	 */
	public static function register_setting(): void {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => self::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
		// Saved by the same form, so the same capability and the same "Settings saved." notice.
		register_setting(
			self::OPTION,
			Plugin::FORMS_OFF,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize_forms_off' ),
				'show_in_rest'      => false,
			)
		);
		register_setting(
			self::OPTION,
			AdminNote::OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( AdminNote::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Clean the form switches. From the tab: the ticked boxes, with a marker so that all unticked
	 * still counts. From code: a list of switched-off slugs. Anything else keeps what is stored.
	 *
	 * @param mixed $input The submitted value.
	 * @return string[] The switched-off slugs, known ones only.
	 */
	public static function sanitize_forms_off( $input ): array {
		$stored = get_option( Plugin::FORMS_OFF, array() );
		$stored = is_array( $stored ) ? $stored : array();
		if ( is_array( $input ) && isset( $input['form'] ) ) {
			return self::forms_off_from( (array) ( $input['on'] ?? array() ), Plugin::active_integrations(), $stored );
		}
		$off = is_array( $input ) ? $input : $stored;
		return array_values( array_intersect( Plugin::integrations(), array_filter( $off, 'is_string' ) ) );
	}

	/**
	 * The switched-off slugs after a save: each listed one is off unless ticked; one not listed (its
	 * plugin is inactive) keeps its stored state; unknown slugs are dropped.
	 *
	 * @param array<mixed> $ticked The ticked slugs.
	 * @param string[]     $listed The slugs the form showed.
	 * @param array<mixed> $stored The switched-off slugs before this save.
	 * @return string[]
	 */
	public static function forms_off_from( array $ticked, array $listed, array $stored ): array {
		$ticked = array_map( 'strval', $ticked );
		$kept   = array_diff( array_filter( $stored, 'is_string' ), $listed );
		$off    = array_diff( $listed, $ticked );
		return array_values( array_intersect( Plugin::integrations(), array_merge( $kept, $off ) ) );
	}

	/**
	 * Clean what the tab sent: one entry per line, no blanks or duplicates, valid ones only.
	 * Invalid lines are named in a settings error and not saved.
	 *
	 * @param mixed $input The submitted value.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$clean = array_merge( self::DEFAULTS, self::stored() );

		$emails                = self::lines( $input['allow_emails'] ?? array(), 'strtolower' );
		$clean['allow_emails'] = array_values( array_filter( $emails, static fn( $email ) => false !== is_email( $email ) ) );
		/* translators: %s: the lines that are not email addresses. */
		self::reject( array_diff( $emails, $clean['allow_emails'] ), __( 'Not saved, not an email address: %s', 'performant-spam-protection' ), 'perfspam_bad_email' );

		$ips                = self::lines( $input['allow_ips'] ?? array(), 'strval' );
		$clean['allow_ips'] = array_values( array_filter( $ips, static fn( $ip ) => false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) );
		/* translators: %s: the lines that are not IP addresses. */
		self::reject( array_diff( $ips, $clean['allow_ips'] ), __( 'Not saved, not an IP address: %s', 'performant-spam-protection' ), 'perfspam_bad_ip' );

		$clean['ip_storage'] = in_array( $input['ip_storage'] ?? null, self::IP_STORAGE, true ) ? $input['ip_storage'] : 'full';

		// An unticked checkbox sends nothing, so its absence means false.
		$clean['keep_data'] = ! empty( $input['keep_data'] );

		// The same for the switch: unticked, it is absent, so false.
		$clean['deliver_without_js'] = ! empty( $input['deliver_without_js'] );

		return $clean;
	}

	/**
	 * The option as saved, before this save.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * A textarea's (or a list's) entries: trimmed, normalised, without blanks or duplicates.
	 *
	 * @param mixed    $value     A string with one entry per line, or a list.
	 * @param callable $normalise Applied to each entry.
	 * @return string[]
	 */
	private static function lines( $value, callable $normalise ): array {
		$lines = is_array( $value ) ? $value : preg_split( '/\R/', is_string( $value ) ? $value : '' );
		$lines = array_map( static fn( $line ) => $normalise( trim( sanitize_text_field( (string) $line ) ) ), (array) $lines );
		return array_values( array_unique( array_filter( $lines, static fn( $line ) => '' !== $line ) ) );
	}

	/**
	 * Name the lines that weren't saved.
	 *
	 * @param string[] $invalid The lines.
	 * @param string   $message With %s for the lines.
	 * @param string   $code    The error's code.
	 */
	private static function reject( array $invalid, string $message, string $code ): void {
		if ( ! $invalid ) {
			return;
		}
		add_settings_error( self::OPTION, $code, sprintf( $message, implode( ', ', $invalid ) ) );
	}

	/**
	 * The Settings tab's form (Settings → Spam Protection → Settings).
	 */
	public static function render_form(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( self::OPTION );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::render_forms();
		self::render_admin_note();
		self::render_list(
			'allow_emails',
			__( 'Never check these email addresses', 'performant-spam-protection' ),
			__( 'One per line. A submission that contains one of these addresses in any field is never checked.', 'performant-spam-protection' )
		);
		self::render_list(
			'allow_ips',
			__( 'Never check these IP addresses', 'performant-spam-protection' ),
			__( 'One per line, IPv4 or IPv6. Submissions sent from these addresses are never checked.', 'performant-spam-protection' )
		);
		self::render_ip_storage();
		self::render_keep_data();
		self::render_deliver_without_js();
		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * "Protect these forms": one box per integration whose plugin is active, ticked unless switched off.
	 */
	private static function render_forms(): void {
		$off   = Plugin::forms_off();
		$label = __( 'Protect these forms', 'performant-spam-protection' );
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><fieldset aria-describedby="perfspam-forms-help"><legend class="screen-reader-text">' . esc_html( $label ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( Plugin::FORMS_OFF . '[form]' ) . '" value="1">';
		foreach ( Plugin::active_integrations() as $slug ) {
			$id = 'perfspam-form-' . str_replace( '_', '-', $slug );
			echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( Plugin::FORMS_OFF . '[on][]' ) . '" value="' . esc_attr( $slug ) . '"' . checked( in_array( $slug, $off, true ), false, false ) . '> ';
			echo esc_html( (string) apply_filters( 'perfspam_form_name', $slug, $slug ) ) . '</label><br>';
		}
		echo '</fieldset><p class="description" id="perfspam-forms-help">' . esc_html__( 'Unticked forms are not checked, and nothing from them is logged.', 'performant-spam-protection' ) . '</p></td></tr>';
	}

	/**
	 * The "Show the note to admins" switch (SPEC §12.2 F10): on until saved off. The hidden 0 comes
	 * first, so a ticked box (sent after it) wins, and an unticked one still saves 0.
	 */
	private static function render_admin_note(): void {
		$id = 'perfspam-admin-note';
		$on = '0' !== (string) get_option( AdminNote::OPTION, '1' );
		echo '<tr><th scope="row">' . esc_html__( 'Protection note', 'performant-spam-protection' ) . '</th><td>';
		echo '<input type="hidden" name="' . esc_attr( AdminNote::OPTION ) . '" value="0">';
		echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( AdminNote::OPTION ) . '" value="1" aria-describedby="' . esc_attr( $id ) . '-help"' . checked( $on, true, false ) . '> ';
		echo esc_html__( 'Show the note to admins', 'performant-spam-protection' ) . '</label>';
		echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html__( 'Admins see one line under each protected form. Visitors never see it.', 'performant-spam-protection' ) . '</p></td></tr>';
	}

	/**
	 * One textarea row.
	 *
	 * @param string $key   The setting.
	 * @param string $label Its label.
	 * @param string $help  One line of help.
	 */
	private static function render_list( string $key, string $label, string $help ): void {
		$id = 'perfspam-' . str_replace( '_', '-', $key );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '" rows="5" cols="50" class="large-text code" aria-describedby="' . esc_attr( $id ) . '-help">';
		echo esc_textarea( implode( "\n", array_map( 'strval', (array) self::get( $key ) ) ) );
		echo '</textarea><p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * The no-JavaScript switch (SPEC Decision 4): off by default, so nothing changes unless the owner turns it on.
	 */
	private static function render_deliver_without_js(): void {
		$name = self::OPTION . '[deliver_without_js]';
		echo '<tr><th scope="row">' . esc_html__( 'Visitors without JavaScript', 'performant-spam-protection' ) . '</th><td>';
		echo '<label for="perfspam-deliver-without-js"><input type="checkbox" id="perfspam-deliver-without-js" name="' . esc_attr( $name ) . '" value="1" aria-describedby="perfspam-deliver-without-js-help"' . checked( true === self::get( 'deliver_without_js' ), true, false ) . '> ';
		echo esc_html__( 'Deliver messages sent without JavaScript when the hidden field is empty', 'performant-spam-protection' ) . '</label>';
		echo '<p class="description" id="perfspam-deliver-without-js-help">' . esc_html__( 'A message sent with the page’s script turned off has no time to check, so only the hidden field is checked. Unticked, such messages are held in the log, with the reason “No token”.', 'performant-spam-protection' ) . '</p></td></tr>';
	}

	/**
	 * The "Keep data" row (SPEC §10): whether uninstall leaves this site's log and settings.
	 */
	private static function render_keep_data(): void {
		$name = self::OPTION . '[keep_data]';
		echo '<tr><th scope="row">' . esc_html__( 'When the plugin is deleted', 'performant-spam-protection' ) . '</th><td>';
		echo '<label for="perfspam-keep-data"><input type="checkbox" id="perfspam-keep-data" name="' . esc_attr( $name ) . '" value="1" aria-describedby="perfspam-keep-data-help"' . checked( true === self::get( 'keep_data' ), true, false ) . '> ';
		echo esc_html__( 'Keep the log and settings when the plugin is deleted', 'performant-spam-protection' ) . '</label>';
		echo '<p class="description" id="perfspam-keep-data-help">' . esc_html__( 'Unticked, deleting the plugin removes its log of blocked submissions and its settings from this site. Deactivating it never does.', 'performant-spam-protection' ) . '</p></td></tr>';
	}

	/**
	 * The "IP addresses in the log" row (SPEC §10): applies to submissions blocked from now on.
	 */
	private static function render_ip_storage(): void {
		$label   = __( 'IP addresses in the log', 'performant-spam-protection' );
		$choices = array(
			'full'  => __( 'Keep the full address', 'performant-spam-protection' ),
			'short' => __( 'Shorten it (the last part removed)', 'performant-spam-protection' ),
			'none'  => __( 'Don’t keep it', 'performant-spam-protection' ),
		);
		$current = self::get( 'ip_storage' );
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><fieldset aria-describedby="perfspam-ip-storage-help"><legend class="screen-reader-text">' . esc_html( $label ) . '</legend>';
		foreach ( $choices as $value => $text ) {
			echo '<label><input type="radio" name="' . esc_attr( self::OPTION . '[ip_storage]' ) . '" value="' . esc_attr( $value ) . '"' . checked( $current, $value, false ) . '> ' . esc_html( $text ) . '</label><br>';
		}
		echo '</fieldset><p class="description" id="perfspam-ip-storage-help">' . esc_html__( 'Applies to submissions blocked from now on.', 'performant-spam-protection' ) . '</p></td></tr>';
	}
}
