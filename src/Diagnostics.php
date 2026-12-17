<?php
/**
 * The facts support needs, and the Copy diagnostics block (SPEC §6 F7, CORE C8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use Performant\SpamProtection\Admin\LogScreen;

/**
 * Collects versions, the log's state, the settings in effect and the problems found, as plain
 * `Key: value` facts. Nothing personal: no submitted field, IP, user agent, email or allow-list
 * entry, only counts (CORE C8). Three queries: the counts, the row count and the two options.
 */
final class Diagnostics {

	/**
	 * Every fact, by section. Each value is plain text.
	 *
	 * @param int|null $now Unix time to count back from; defaults to now.
	 * @return array{facts: array<string, array<string, string>>, counts: array<int, array{form: string, reason: string, d7: int, d30: int}>|null, status: array{rows: int, cap: int, retention_days: int}, problems: string[]}
	 */
	public static function collect( ?int $now = null ): array {
		wp_prime_option_caches( array( Log::DB_VERSION_OPTION, Settings::OPTION ) );
		$counts = Log::blocked_counts( $now ?? time() );
		$status = Prune::status();
		$next   = wp_next_scheduled( Prune::HOOK );
		return array(
			'facts'    => array(
				'WordPress'                  => self::wordpress(),
				'Performant Spam Protection' => self::plugin( $counts, $status, $next ),
				'Plugins'                    => self::plugins(),
			),
			'counts'   => $counts,
			'status'   => $status,
			'problems' => self::problems( $counts, $status, $next ),
		);
	}

	/**
	 * The Copy diagnostics block: English, `Key: value` under four headings.
	 *
	 * @param array<string, mixed>|null $collected What collect() returned; collected now when null.
	 */
	public static function text( ?array $collected = null ): string {
		$collected = $collected ?? self::collect();
		$lines     = array();
		foreach ( $collected['facts'] as $section => $facts ) {
			$lines[] = '### ' . $section;
			foreach ( $facts as $key => $value ) {
				$lines[] = $key . ': ' . $value;
			}
			$lines[] = '';
		}
		$lines[] = '### Problems';
		$lines   = array_merge( $lines, $collected['problems'] ? $collected['problems'] : array( 'None found.' ) );
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * WordPress, PHP, database and server.
	 *
	 * @return array<string, string>
	 */
	private static function wordpress(): array {
		global $wpdb;
		$home = (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return array(
			'WordPress'            => get_bloginfo( 'version' ),
			'PHP'                  => PHP_VERSION,
			'Database'             => (string) $wpdb->db_server_info(),
			'Web server'           => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown',
			'Multisite'            => self::yes( is_multisite() ),
			'Object cache drop-in' => self::yes( file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ),
			'Home'                 => $home,
		);
	}

	/**
	 * This plugin: versions, the log, the 7- and 30-day totals, integrations and the settings in effect.
	 *
	 * @param array<int, array{form: string, reason: string, d7: int, d30: int}>|null $counts Blocked counts.
	 * @param array{rows: int, cap: int, retention_days: int}                         $status The log's size.
	 * @param int|false                                                               $next   Next prune.
	 * @return array<string, string>
	 */
	private static function plugin( ?array $counts, array $status, $next ): array {
		$facts = array(
			'Version'             => PERFSPAM_VERSION,
			'Database version'    => (string) get_option( Log::DB_VERSION_OPTION, 'none' ),
			'Log table present'   => self::yes( null !== $counts ),
			'Log rows'            => (string) $status['rows'],
			'Log cap'             => (string) $status['cap'],
			'Retention days'      => (string) $status['retention_days'],
			'Integrations loaded' => implode( ', ', self::integrations() ),
		);
		foreach ( array( 'reason', 'form' ) as $by ) {
			foreach ( self::totals( $counts ?? array(), $by ) as $key => $sums ) {
				$facts[ 'Blocked by ' . $by . ' ' . $key ] = $sums['d7'] . ' (7 days), ' . $sums['d30'] . ' (30 days)';
			}
		}
		return $facts + array(
			'perfspam_min_seconds'        => (string) Timing::min_seconds(),
			'perfspam_retention_days'     => (string) $status['retention_days'],
			'perfspam_max_rows'           => (string) $status['cap'],
			'perfspam_capability'         => LogScreen::capability(),
			'perfspam_trusted_capability' => (string) apply_filters( 'perfspam_trusted_capability', 'edit_posts' ),
			'Allow-listed emails'         => (string) count( (array) Settings::get( 'allow_emails' ) ),
			'Allow-listed IPs'            => (string) count( (array) Settings::get( 'allow_ips' ) ),
			'Next prune'                  => false === $next ? 'not scheduled' : gmdate( 'Y-m-d H:i:s', (int) $next ) . ' UTC',
		);
	}

	/**
	 * The counts summed by reason or by form, highest 30-day count first, then by key.
	 *
	 * @param array<int, array{form: string, reason: string, d7: int, d30: int}> $counts Blocked counts.
	 * @param string                                                             $by     reason or form.
	 * @return array<int|string, array{d7: int, d30: int}> Keys are slugs; PHP makes a numeric one an int.
	 */
	public static function totals( array $counts, string $by ): array {
		$totals = array();
		foreach ( $counts as $row ) {
			$key                    = $row[ $by ];
			$totals[ $key ]         = $totals[ $key ] ?? array(
				'd7'  => 0,
				'd30' => 0,
			);
			$totals[ $key ]['d7']  += $row['d7'];
			$totals[ $key ]['d30'] += $row['d30'];
		}
		uksort( $totals, static fn( $a, $b ) => array( $totals[ $b ]['d30'], (string) $a ) <=> array( $totals[ $a ]['d30'], (string) $b ) );
		return $totals;
	}

	/**
	 * The integrations loaded, by form slug: each registers its form on perfspam_forms.
	 *
	 * @return string[]
	 */
	public static function integrations(): array {
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'perfspam_forms', array() ) ) ) );
	}

	/**
	 * Active theme and plugins, names and versions only.
	 *
	 * @return array<string, string>
	 */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$theme = wp_get_theme();
		$facts = array( 'Theme' => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) );
		foreach ( get_plugins() as $file => $data ) {
			if ( is_plugin_active( $file ) ) {
				$facts[ $data['Name'] ] = $data['Version'];
			}
		}
		return $facts;
	}

	/**
	 * The problems found, one line each with its fix.
	 *
	 * @param array<int, mixed>|null                          $counts Blocked counts; null when the table is missing.
	 * @param array{rows: int, cap: int, retention_days: int} $status The log's size.
	 * @param int|false                                       $next   Next prune.
	 * @return string[]
	 */
	private static function problems( ?array $counts, array $status, $next ): array {
		$problems = array();
		if ( null === $counts ) {
			$problems[] = 'The log table is missing: use Repair on the Log tab.';
		}
		if ( false === $next ) {
			$problems[] = 'The daily prune is not scheduled: open any admin screen to schedule it again.';
		}
		if ( null !== $counts && $status['rows'] >= $status['cap'] ) {
			$problems[] = 'The log is full: the oldest submissions are removed first. Raise perfspam_max_rows to keep more.';
		}
		return $problems;
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $value The fact.
	 */
	private static function yes( bool $value ): string {
		return $value ? 'yes' : 'no';
	}
}
