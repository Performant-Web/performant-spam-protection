<?php
/**
 * WP-CLI: wp performant-spam list and release (SPEC §6 F8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

use WP_CLI;
use WP_Error;

/**
 * The commands are thin wrappers: the logic (which rows, their shape, the messages) lives in the
 * static methods that return data, so it can be tested without WP-CLI's output. Loaded only under
 * WP-CLI (Plugin::boot), so web requests never load it.
 */
final class Cli {

	public const REASONS = array( 'honeypot', 'no_token', 'bad_token', 'too_fast' );
	public const FORMATS = array( 'table', 'json', 'csv' );

	/** Rows read per Log::query() page; the log is capped, so this only bounds each query. */
	private const PAGE = 100;

	private const SUMMARY_CHARS = 80;
	private const NONE_HELD     = 'No held submissions.';

	/**
	 * Register the commands. Called from Plugin::boot() only when WP-CLI is running.
	 */
	public static function register(): void {
		WP_CLI::add_command( 'performant-spam list', static fn( array $args, array $assoc ) => self::list_held( $args, $assoc ) );
		WP_CLI::add_command( 'performant-spam release', static fn( array $args ) => self::release( $args ) );
	}

	/**
	 * Command: wp performant-spam list [--form=<slug>] [--reason=<reason>] [--format=<format>]
	 *
	 * @param array<int, string>    $args  Unused.
	 * @param array<string, string> $assoc Flags.
	 */
	public static function list_held( array $args, array $assoc ): void {
		unset( $args );
		$format = (string) ( $assoc['format'] ?? 'table' );
		$valid  = self::check_format( $format );
		if ( is_wp_error( $valid ) ) {
			WP_CLI::error( $valid->get_error_message() );
		}
		$rows = self::held( (string) ( $assoc['form'] ?? '' ), (string) ( $assoc['reason'] ?? '' ) );
		if ( is_wp_error( $rows ) ) {
			WP_CLI::error( $rows->get_error_message() );
			return;
		}
		if ( array() === $rows && 'table' === $format ) {
			WP_CLI::log( self::NONE_HELD );
			return;
		}
		$shaped = self::format( $rows, $format );
		$fields = 'json' === $format ? array( 'id', 'time', 'form', 'reason', 'fields' ) : array( 'id', 'time', 'form', 'reason', 'summary' );
		\WP_CLI\Utils\format_items( $format, $shaped, $fields );
	}

	/**
	 * Command: wp performant-spam release <id>
	 *
	 * @param array<int, string> $args Positional: the row's id.
	 */
	public static function release( array $args ): void {
		$id = self::parse_id( (string) ( $args[0] ?? '' ) );
		if ( 0 === $id ) {
			WP_CLI::error( "Give the submission's id, a number." );
		}
		$result = self::release_row( $id );
		if ( ! $result['ok'] ) {
			WP_CLI::error( $result['message'] );
		}
		WP_CLI::success( $result['message'] );
	}

	/**
	 * Every held row, newest first, optionally filtered. Pages through Log::query() so none is missed.
	 *
	 * @param string $form   Form slug; empty for all forms.
	 * @param string $reason One of REASONS; empty for all reasons.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function held( string $form = '', string $reason = '' ) {
		if ( '' !== $reason && ! in_array( $reason, self::REASONS, true ) ) {
			return new WP_Error(
				'perfspam_bad_reason',
				sprintf( 'Unknown reason "%s". Use one of: %s.', $reason, implode( ', ', self::REASONS ) )
			);
		}
		if ( ! Log::exists() ) {
			return new WP_Error(
				'perfspam_no_table',
				'The log table is missing. Run `wp plugin deactivate performant-spam-protection && wp plugin activate performant-spam-protection`, or use Repair on the log screen.'
			);
		}
		$rows  = array();
		$page  = 1;
		$total = 0;
		do {
			$result = Log::query(
				array(
					'status'   => 'held',
					'form'     => $form,
					'reason'   => $reason,
					'per_page' => self::PAGE,
					'page'     => $page,
				)
			);
			$rows   = array_merge( $rows, $result['rows'] );
			$total  = $result['total'];
			$read   = count( $rows );
			++$page;
		} while ( array() !== $result['rows'] && $read < $total );

		return $rows;
	}

	/**
	 * The columns for one output format. Table and CSV show a short summary; JSON the whole stored fields.
	 *
	 * @param array<int, array<string, mixed>> $rows   Rows from held().
	 * @param string                           $format One of FORMATS.
	 * @return array<int, array<string, mixed>>
	 */
	public static function format( array $rows, string $format ): array {
		return array_map(
			static function ( array $row ) use ( $format ): array {
				$shaped = array(
					'id'     => $row['id'],
					'time'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['ts'] . ' UTC' ) ),
					'form'   => $row['form'],
					'reason' => $row['reason'],
				);
				if ( 'json' === $format ) {
					$shaped['fields'] = (object) $row['fields'];
				} else {
					$shaped['summary'] = self::summary( $row['fields'] );
				}
				return $shaped;
			},
			$rows
		);
	}

	/**
	 * Whether --format names one we print.
	 *
	 * @param string $format What the user typed.
	 * @return true|WP_Error
	 */
	public static function check_format( string $format ) {
		if ( in_array( $format, self::FORMATS, true ) ) {
			return true;
		}
		return new WP_Error( 'perfspam_bad_format', sprintf( 'Unknown format "%s". Use one of: %s.', $format, implode( ', ', self::FORMATS ) ) );
	}

	/**
	 * The submitted values joined with a space, on one line and cut to 80 characters.
	 *
	 * @param array<mixed> $fields Stored fields.
	 */
	public static function summary( array $fields ): string {
		$values = array();
		array_walk_recursive(
			$fields,
			static function ( $value ) use ( &$values ): void {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$values[] = (string) $value;
				}
			}
		);
		// Newlines in a message would break the table's rows.
		$text = trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $values ) ) );
		return mb_substr( $text, 0, self::SUMMARY_CHARS, 'UTF-8' );
	}

	/**
	 * A row ID from the command line: a positive whole number, or 0 when it is not one.
	 *
	 * @param string $value What the user typed.
	 */
	public static function parse_id( string $value ): int {
		return ctype_digit( $value ) && (int) $value > 0 ? (int) $value : 0;
	}

	/**
	 * Release a held row and say what happened, in the words the command prints.
	 *
	 * @param int $id Row ID.
	 * @return array{ok: bool, message: string}
	 */
	public static function release_row( int $id ): array {
		$result = Release::release( $id );
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				'message' => $result->get_error_message(),
			);
		}
		return array(
			'ok'      => true,
			'message' => sprintf( 'Delivered submission %d.', $id ),
		);
	}
}
