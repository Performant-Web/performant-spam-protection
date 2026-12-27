<?php
/**
 * The Status tab: blocked counts, the log's size and Copy diagnostics (SPEC §6 F7, CORE C8).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Admin;

use Performant\SpamProtection\Diagnostics;
use Performant\SpamProtection\Verdict;

/**
 * Settings → Spam Protection → Status. Counts come from the log (a stored counter would add a
 * write to every block, SPEC §8), so a full log can undercount; the note says so. Three queries.
 */
final class StatusTab {

	public const SCRIPT = 'perfspam-copy-diagnostics';

	/**
	 * Enqueue the Copy button's script, on this tab only.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/copy-diagnostics.js', PERFSPAM_FILE ), array(), PERFSPAM_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * Print the tab, inside LogScreen's wrap.
	 */
	public static function render(): void {
		$collected = Diagnostics::collect();
		if ( null === $collected['counts'] ) {
			LogScreen::render_missing();
		} else {
			self::render_counts( $collected['counts'] );
			self::render_size( $collected['status'] );
		}
		self::render_diagnostics( Diagnostics::text( $collected ) );
	}

	/**
	 * The two tables, or the empty text.
	 *
	 * @param array<int, array{form: string, reason: string, d7: int, d30: int}> $counts Blocked counts.
	 */
	private static function render_counts( array $counts ): void {
		echo '<h2>' . esc_html__( 'Blocked', 'performant-spam-protection' ) . '</h2>';
		if ( ! $counts ) {
			echo '<p>' . esc_html__( 'Nothing blocked in the last 30 days.', 'performant-spam-protection' ) . '</p>';
			return;
		}
		self::render_table( __( 'By reason', 'performant-spam-protection' ), __( 'Reason', 'performant-spam-protection' ), self::labelled( Diagnostics::totals( $counts, 'reason' ), array( Verdict::class, 'label' ) ) );
		self::render_table( __( 'By form', 'performant-spam-protection' ), __( 'Form', 'performant-spam-protection' ), self::labelled( Diagnostics::totals( $counts, 'form' ), array( LogTable::class, 'form_name' ) ) );
	}

	/**
	 * Totals keyed by their label, sorted by the 30-day count, descending, then by label.
	 *
	 * @param array<int|string, array{d7: int, d30: int}> $totals Totals by slug.
	 * @param callable                                    $label  Slug to label.
	 * @return array<int, array{0: string, 1: int, 2: int}>
	 */
	private static function labelled( array $totals, callable $label ): array {
		$rows = array();
		foreach ( $totals as $slug => $sums ) {
			$rows[] = array( (string) $label( (string) $slug ), $sums['d7'], $sums['d30'] );
		}
		usort( $rows, static fn( $a, $b ) => array( $b[2], $a[0] ) <=> array( $a[2], $b[0] ) );
		return $rows;
	}

	/**
	 * One table.
	 *
	 * @param string                                       $caption The table's heading.
	 * @param string                                       $column  The first column's heading.
	 * @param array<int, array{0: string, 1: int, 2: int}> $rows    Label, 7-day and 30-day counts.
	 */
	private static function render_table( string $caption, string $column, array $rows ): void {
		echo '<table class="widefat striped" style="max-width:40em;margin-bottom:1.5em"><caption style="text-align:start;font-weight:600;padding:.5em 0">' . esc_html( $caption ) . '</caption>';
		echo '<thead><tr><th scope="col">' . esc_html( $column ) . '</th><th scope="col">' . esc_html__( 'Last 7 days', 'performant-spam-protection' ) . '</th><th scope="col">' . esc_html__( 'Last 30 days', 'performant-spam-protection' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . esc_html( number_format_i18n( $row[1] ) ) . '</td><td>' . esc_html( number_format_i18n( $row[2] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The log's size, and the note when it is full.
	 *
	 * @param array{rows: int, cap: int, retention_days: int} $status The log's size.
	 */
	private static function render_size( array $status ): void {
		echo '<h2>' . esc_html__( 'The log', 'performant-spam-protection' ) . '</h2><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: rows in the log, 2: the most it keeps, 3: days each is kept. */
				_n( 'The log holds %1$s of at most %2$s submissions, each kept %3$s day.', 'The log holds %1$s of at most %2$s submissions, each kept %3$s days.', $status['retention_days'], 'performant-spam-protection' ),
				number_format_i18n( $status['rows'] ),
				number_format_i18n( $status['cap'] ),
				number_format_i18n( $status['retention_days'] )
			)
		);
		echo '</p>';
		if ( $status['rows'] >= $status['cap'] ) {
			echo '<p>' . esc_html__( 'The log is full, so the oldest submissions are removed first and the 30-day counts above may be lower than what was blocked.', 'performant-spam-protection' ) . '</p>';
		}
	}

	/**
	 * The read-only block and its Copy button (shown by the script, so hidden without JS).
	 *
	 * @param string $text The block.
	 */
	private static function render_diagnostics( string $text ): void {
		echo '<h2 id="perfspam-diagnostics-title">' . esc_html__( 'Copy diagnostics', 'performant-spam-protection' ) . '</h2>';
		echo '<p id="perfspam-diagnostics-help">' . esc_html__( 'Paste this into a support request. It holds versions, counts and settings, nothing anyone typed.', 'performant-spam-protection' ) . '</p>';
		echo '<textarea id="perfspam-diagnostics" class="large-text code" rows="16" readonly aria-labelledby="perfspam-diagnostics-title" aria-describedby="perfspam-diagnostics-help">' . esc_textarea( $text ) . '</textarea>';
		echo '<p><button type="button" class="button" id="perfspam-copy" hidden>' . esc_html__( 'Copy', 'performant-spam-protection' ) . '</button> ';
		echo '<span id="perfspam-copied" aria-live="polite" data-text="' . esc_attr__( 'Copied.', 'performant-spam-protection' ) . '"></span></p>';
	}
}
