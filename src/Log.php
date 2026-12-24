<?php
/**
 * The blocked-submissions log: one table per site (SPEC §7, Table).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection;

/**
 * Creates the table, writes one blocked submission with one INSERT (SPEC §8), reads rows with
 * filters and changes a row's status. Every block is stored with its reason (SPEC §5, Must never 1).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- our own table; nothing to cache.
 */
final class Log {

	public const DB_VERSION        = '1';
	public const DB_VERSION_OPTION = 'perfspam_db_version';
	public const STATUSES          = array( 'held', 'released', 'deleted' );

	/** Each stored value is cut to this many characters. */
	public const MAX_VALUE_CHARS = 5000;

	/** The stored JSON is at most this many bytes; fields are dropped from the end to fit. */
	public const MAX_JSON_BYTES = 65536;

	private const MAX_PER_PAGE = 100;
	private const JSON_FLAGS   = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

	/** Column widths (characters) of the string columns insert() fills. */
	private const WIDTHS = array(
		'form'     => 40,
		'form_ref' => 100,
		'reason'   => 20,
		'ip'       => 45,
		'ua_short' => 100,
	);

	/**
	 * The table name for the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfspam_log';
	}

	/**
	 * Create or update the table, then record the schema version (autoload off).
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ts DATETIME NOT NULL,
  form VARCHAR(40) NOT NULL,
  form_ref VARCHAR(100) NOT NULL DEFAULT '',
  reason VARCHAR(20) NOT NULL,
  fields LONGTEXT NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  ua_short VARCHAR(100) NOT NULL DEFAULT '',
  status VARCHAR(10) NOT NULL DEFAULT 'held',
  PRIMARY KEY  (id),
  KEY ts (ts),
  KEY form_ts (form,ts),
  KEY status_ts (status,ts)
) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Install when the stored schema version differs from the code's. Hooked to admin screens only,
	 * never the front end, so the option read costs nothing where SPEC §8 allows nothing.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Whether the table exists on the current site (the log screen's missing-table state).
	 */
	public static function exists(): bool {
		global $wpdb;
		return false !== self::quietly( static fn() => $wpdb->query( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', self::table() ) ) );
	}

	/**
	 * Store one blocked submission with one INSERT.
	 *
	 * @param array<string, mixed> $row Keys: form, form_ref, reason, fields (array), ip, ua_short.
	 * @return int The new row's ID, or 0 when it could not be written (the table is missing).
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		$values = array();
		foreach ( self::WIDTHS as $column => $width ) {
			$values[ $column ] = self::fit( (string) ( $row[ $column ] ?? '' ), $width );
		}
		$values['ip'] = IpStorage::for_log( $values['ip'] );

		$fields = is_array( $row['fields'] ?? null ) ? $row['fields'] : array();
		$sql    = $wpdb->prepare(
			'INSERT INTO %i (ts, form, form_ref, reason, fields, ip, ua_short) VALUES (%s, %s, %s, %s, %s, %s, %s)',
			self::table(),
			gmdate( 'Y-m-d H:i:s' ),
			$values['form'],
			$values['form_ref'],
			$values['reason'],
			self::encode_fields( $fields ),
			$values['ip'],
			$values['ua_short']
		);
		$result = self::quietly( static fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Rows newest first, with the total for paging. Two queries: the rows and the count.
	 *
	 * @param array<string, mixed> $args status (default held), form, reason, search, per_page (default 20, at most 100), page.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		$per_page = max( 1, min( self::MAX_PER_PAGE, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$form     = (string) ( $args['form'] ?? '' );
		$reason   = (string) ( $args['reason'] ?? '' );
		$search   = (string) ( $args['search'] ?? '' );
		$like     = '%' . $wpdb->esc_like( $search ) . '%';
		$status   = (string) ( $args['status'] ?? 'held' );
		$table    = self::table();
		$offset   = ( $page - 1 ) * $per_page;

		// One fixed statement: an empty filter becomes `'' = ''`, which MySQL folds away before choosing an index.
		$rows  = self::quietly(
			static fn() => $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE status = %s AND ( %s = '' OR form = %s ) AND ( %s = '' OR reason = %s ) AND ( %s = '' OR fields LIKE %s ) ORDER BY ts DESC, id DESC LIMIT %d OFFSET %d",
					$table,
					$status,
					$form,
					$form,
					$reason,
					$reason,
					$search,
					$like,
					$per_page,
					$offset
				),
				ARRAY_A
			)
		);
		$total = self::quietly(
			static fn() => $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE status = %s AND ( %s = '' OR form = %s ) AND ( %s = '' OR reason = %s ) AND ( %s = '' OR fields LIKE %s )",
					$table,
					$status,
					$form,
					$form,
					$reason,
					$reason,
					$search,
					$like
				)
			)
		);

		return array(
			'rows'  => array_map( array( self::class, 'decode' ), is_array( $rows ) ? $rows : array() ),
			'total' => (int) $total,
		);
	}

	/**
	 * One row by ID.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = self::quietly( static fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ) );
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * Change a row's status.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status One of STATUSES.
	 * @return bool True when the row's status changed.
	 */
	public static function set_status( int $id, string $status ): bool {
		global $wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return false;
		}
		$result = self::quietly( static fn() => $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE id = %d', self::table(), $status, $id ) ) );
		return is_int( $result ) && $result > 0;
	}

	/**
	 * Rows not deleted whose stored fields contain an email address, oldest first: the privacy
	 * exporter's and eraser's candidates (CORE C13). The caller keeps only exact matches.
	 *
	 * @param string $email    Email address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Rows per page.
	 * @return array<int, array<string, mixed>> Decoded rows; empty when the table is missing.
	 */
	public static function for_email( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$per_page = max( 1, $per_page );
		$rows     = self::quietly(
			static fn() => $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE status <> 'deleted' AND LOWER( fields ) LIKE %s ORDER BY id ASC LIMIT %d OFFSET %d",
					self::table(),
					'%' . $wpdb->esc_like( mb_strtolower( $email, 'UTF-8' ) ) . '%',
					$per_page,
					( max( 1, $page ) - 1 ) * $per_page
				),
				ARRAY_A
			)
		);
		return array_map( array( self::class, 'decode' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Rows per form and status, in one query: the log screen's views, its Form filter and its
	 * missing-table check.
	 *
	 * @return array<int, array{form: string, status: string, n: int}>|null Null when the table is missing.
	 */
	public static function summary(): ?array {
		global $wpdb;
		$rows = self::quietly( static fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT form, status, COUNT(*) AS n FROM %i GROUP BY form, status', self::table() ), ARRAY_A ) );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}
		return array_map(
			static fn( $row ) => array(
				'form'   => (string) $row['form'],
				'status' => (string) $row['status'],
				'n'      => (int) $row['n'],
			),
			$rows
		);
	}

	/**
	 * Blocked in the last 7 and 30 days per form and reason, in one query (F7). Every status counts:
	 * a row released or deleted later was still blocked.
	 *
	 * @param int $now Unix time to count back from.
	 * @return array<int, array{form: string, reason: string, d7: int, d30: int}>|null Null when the table is missing.
	 */
	public static function blocked_counts( int $now ): ?array {
		global $wpdb;
		$rows = self::quietly(
			static fn() => $wpdb->get_results(
				$wpdb->prepare(
					'SELECT form, reason, SUM( ts >= %s ) AS d7, COUNT(*) AS d30 FROM %i WHERE ts >= %s GROUP BY form, reason',
					gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS ),
					self::table(),
					gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}
		return array_map(
			static fn( $row ) => array(
				'form'   => (string) $row['form'],
				'reason' => (string) $row['reason'],
				'd7'     => (int) $row['d7'],
				'd30'    => (int) $row['d30'],
			),
			$rows
		);
	}

	/**
	 * Delete rows: the message and IP are emptied and the status set to deleted, so the counts stay.
	 *
	 * @param int[] $ids Row IDs.
	 * @return int How many rows were deleted.
	 */
	public static function delete( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$result = self::quietly(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is only %d placeholders.
			static fn() => $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'deleted', fields = '{}', ip = '' WHERE status <> 'deleted' AND id IN ({$in})", self::table(), ...$ids ) )
		);
		return is_int( $result ) ? $result : 0;
	}

	/**
	 * The submitted fields as JSON: no password, each value capped, the whole capped (SPEC §7, §10).
	 *
	 * @param array<mixed> $fields Submitted fields, name => value.
	 */
	public static function encode_fields( array $fields ): string {
		$fields = self::clean( $fields );
		$json   = (string) wp_json_encode( (object) $fields, self::JSON_FLAGS );
		if ( strlen( $json ) <= self::MAX_JSON_BYTES ) {
			return $json;
		}
		$kept  = array();
		$bytes = strlen( '{"_truncated":true}' );
		foreach ( $fields as $name => $value ) {
			$pair = strlen( (string) wp_json_encode( (string) $name ) ) + 2 + strlen( (string) wp_json_encode( $value, self::JSON_FLAGS ) );
			if ( $bytes + $pair > self::MAX_JSON_BYTES ) {
				break;
			}
			$kept[ $name ] = $value;
			$bytes        += $pair;
		}
		$kept['_truncated'] = true;
		return (string) wp_json_encode( (object) $kept, self::JSON_FLAGS );
	}

	/**
	 * Drop password fields and cut long values, at every depth.
	 *
	 * @param array<mixed> $fields Fields.
	 * @return array<mixed>
	 */
	private static function clean( array $fields ): array {
		$clean = array();
		foreach ( $fields as $name => $value ) {
			if ( false !== stripos( (string) $name, 'pass' ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$clean[ $name ] = self::clean( $value );
			} elseif ( is_scalar( $value ) || null === $value ) {
				$clean[ $name ] = is_string( $value ) ? self::fit( $value, self::MAX_VALUE_CHARS ) : $value;
			}
		}
		return $clean;
	}

	/**
	 * A database row with its types restored and its fields decoded.
	 *
	 * @param array<string, mixed> $row Row from the database.
	 * @return array<string, mixed>
	 */
	private static function decode( array $row ): array {
		$fields        = json_decode( (string) $row['fields'], true );
		$row['id']     = (int) $row['id'];
		$row['fields'] = is_array( $fields ) ? $fields : array();
		return $row;
	}

	/**
	 * Valid UTF-8 of at most $chars characters.
	 *
	 * @param string $value Value.
	 * @param int    $chars Maximum length in characters.
	 */
	private static function fit( string $value, int $chars ): string {
		return mb_substr( wp_check_invalid_utf8( $value, true ), 0, $chars, 'UTF-8' );
	}

	/**
	 * Run a query with wpdb's error output off, so a missing table prints and logs nothing.
	 *
	 * @param callable $query The query.
	 * @return mixed What the query returned.
	 */
	public static function quietly( callable $query ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $query();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}
}
