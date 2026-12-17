<?php
/**
 * WordPress's privacy tools for the log: export and erase by email address (SPEC §10, CORE C13).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * The personal-data exporter and eraser for blocked submissions, and the suggested privacy-policy
 * text. A row belongs to a person when any submitted value, at any depth, is their address: each
 * form names its email field differently (the same rule as the allow-list).
 */
final class Privacy {

	public const ID       = 'performant-spam-protection';
	private const GROUP   = 'perfspam-log';
	private const PER_RUN = 50;

	/**
	 * Add the exporter and eraser to Tools → Export and Erase Personal Data.
	 *
	 * @param array<string, array<string, mixed>> $exporters Registered exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Performant Spam Protection', 'performant-spam-protection' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Performant Spam Protection', 'performant-spam-protection' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of a person's blocked submissions, oldest first.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$rows = Log::for_email( $email, $page, self::PER_RUN );
		$data = array();
		foreach ( self::matching( $rows, $email ) as $row ) {
			$data[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __( 'Blocked form submissions', 'performant-spam-protection' ),
				'item_id'     => self::GROUP . '-' . $row['id'],
				'data'        => self::item_data( $row ),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_RUN,
		);
	}

	/**
	 * Empty a person's blocked submissions, as Delete on the log screen does: the form, reason and
	 * time stay, so the counts stay true. Each run starts at the first page, since erased rows drop
	 * out of the search, and steps past pages that only hold near misses (a longer address).
	 *
	 * @param string $email Email address.
	 * @param int    $page  WordPress's page number; unused, see above.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes it.
		$removed = false;
		$done    = false;
		for ( $sql_page = 1; ! $removed && ! $done; $sql_page++ ) {
			$rows    = Log::for_email( $email, $sql_page, self::PER_RUN );
			$removed = Log::delete( array_column( self::matching( $rows, $email ), 'id' ) ) > 0;
			$done    = count( $rows ) < self::PER_RUN;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $done,
		);
	}

	/**
	 * Suggest the privacy-policy text to the site owner (Settings → Privacy). Not published.
	 */
	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Performant Spam Protection', 'performant-spam-protection' ),
			wp_kses_post(
				wpautop(
					__( "When a form submission on this site is blocked as spam, what was typed in the form, the time, and the sender's IP address and browser name are kept in a log for up to 30 days (or until the log holds 1,000 submissions), so that a real message blocked by mistake can still be delivered. Nothing is sent to any outside service.", 'performant-spam-protection' ),
					false
				)
			)
		);
	}

	/**
	 * The rows where some submitted value is the address.
	 *
	 * @param array<int, array<string, mixed>> $rows  Decoded rows.
	 * @param string                           $email Email address.
	 * @return array<int, array<string, mixed>>
	 */
	private static function matching( array $rows, string $email ): array {
		$email = mb_strtolower( trim( $email ), 'UTF-8' );
		if ( '' === $email ) {
			return array();
		}
		return array_values( array_filter( $rows, static fn( $row ) => self::holds( (array) $row['fields'], $email ) ) );
	}

	/**
	 * Whether any string value, at any depth, trimmed and lower-cased, is the address.
	 *
	 * @param array<mixed> $fields Submitted fields.
	 * @param string       $email  Lower-cased address.
	 */
	private static function holds( array $fields, string $email ): bool {
		foreach ( $fields as $value ) {
			if ( is_array( $value ) ? self::holds( $value, $email ) : ( is_string( $value ) && mb_strtolower( trim( $value ), 'UTF-8' ) === $email ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One row as name/value pairs for the export.
	 *
	 * @param array<string, mixed> $row Decoded row.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function item_data( array $row ): array {
		$pairs = array();

		$pairs[ __( 'Form', 'performant-spam-protection' ) ]       = Admin\LogTable::form_name( (string) $row['form'] );
		$pairs[ __( 'Time (UTC)', 'performant-spam-protection' ) ] = (string) $row['ts'];
		$pairs[ __( 'Reason', 'performant-spam-protection' ) ]     = Verdict::label( (string) $row['reason'] );
		$pairs[ __( 'Status', 'performant-spam-protection' ) ]     = (string) $row['status'];
		if ( '' !== (string) $row['ip'] ) {
			$pairs[ __( 'IP address', 'performant-spam-protection' ) ] = (string) $row['ip'];
		}
		$data = array();
		foreach ( array( $pairs, self::flatten( (array) $row['fields'] ) ) as $group ) {
			foreach ( $group as $name => $value ) {
				$data[] = array(
					'name'  => (string) $name,
					'value' => $value,
				);
			}
		}
		return $data;
	}

	/**
	 * Submitted fields as one name per value; nested names as `name[key]`.
	 *
	 * @param array<mixed> $fields Submitted fields.
	 * @param string       $prefix Name of the parent field.
	 * @return array<string, string>
	 */
	private static function flatten( array $fields, string $prefix = '' ): array {
		$flat = array();
		foreach ( $fields as $name => $value ) {
			if ( '' === $prefix && '_truncated' === $name ) {
				continue;
			}
			$key = '' === $prefix ? (string) $name : "{$prefix}[{$name}]";
			if ( is_array( $value ) ) {
				$flat += self::flatten( $value, $key );
			} else {
				$flat[ $key ] = is_string( $value ) ? $value : (string) wp_json_encode( $value );
			}
		}
		return $flat;
	}
}
