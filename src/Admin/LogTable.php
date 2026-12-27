<?php
/**
 * The log screen's table of blocked submissions (SPEC §6 F3).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Admin;

use Performant\SpamProtection\Integrations\Comments;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Verdict;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

/**
 * Held or released rows, newest first, 20 a page, with search, the Form and Reason filters, Not spam
 * and Delete. The listing runs at most three queries: the rows, their count, and one to prime the
 * comment posts. The summary is read by LogScreen.
 */
final class LogTable extends \WP_List_Table {

	public const REASONS = array( 'honeypot', 'too_fast', 'no_token', 'bad_token' );
	public const VIEWS   = array( 'held', 'released' );
	public const PREVIEW = 200;

	/**
	 * Rows per form and status, from Log::summary().
	 *
	 * @var array<int, array{form: string, status: string, n: int}>
	 */
	private array $summary;

	/**
	 * The table, given the summary the screen already read.
	 *
	 * @param array<int, array{form: string, status: string, n: int}> $summary Log::summary().
	 */
	public function __construct( array $summary ) {
		parent::__construct(
			array(
				'singular' => 'submission',
				'plural'   => 'submissions',
				'screen'   => LogScreen::SLUG,
			)
		);
		$this->summary = $summary;
	}

	/**
	 * A filter from the URL, kept only when it is one of the allowed values.
	 *
	 * @param string   $key     Query parameter.
	 * @param string[] $allowed Allowed values; empty for any text.
	 */
	public static function param( string $key, array $allowed = array() ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters in a shareable URL.
		$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		return ( ! $allowed || in_array( $value, $allowed, true ) ) ? $value : '';
	}

	/** The current view: held or released. */
	public static function status(): string {
		$status = self::param( 'status', self::VIEWS );
		return '' === $status ? 'held' : $status;
	}

	/** Read the page of rows. */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$result                = Log::query(
			array(
				'status'   => self::status(),
				'form'     => self::param( 'form', $this->forms() ),
				'reason'   => self::param( 'reason', self::REASONS ),
				'search'   => self::param( 's' ),
				'per_page' => 20,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items           = $result['rows'];
		$post_ids              = array();
		foreach ( $this->items as $row ) {
			if ( Comments::FORM === $row['form'] && (int) $row['form_ref'] > 0 ) {
				$post_ids[] = (int) $row['form_ref'];
			}
		}
		// One query for every post; a post that's gone stays out of the cache and isn't asked for again.
		_prime_post_caches( array_unique( $post_ids ), false, false );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => 20,
			)
		);
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox" />',
			'received' => __( 'Received', 'performant-spam-protection' ),
			'form'     => __( 'Form', 'performant-spam-protection' ),
			'reason'   => __( 'Reason', 'performant-spam-protection' ),
			'message'  => __( 'Message', 'performant-spam-protection' ),
		);
	}

	/**
	 * Held and Released, with counts.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$labels = array(
			/* translators: %s: number of submissions. */
			'held'     => _n_noop( 'Held <span class="count">(%s)</span>', 'Held <span class="count">(%s)</span>', 'performant-spam-protection' ),
			/* translators: %s: number of submissions. */
			'released' => _n_noop( 'Released <span class="count">(%s)</span>', 'Released <span class="count">(%s)</span>', 'performant-spam-protection' ),
		);
		$views  = array();
		foreach ( $labels as $status => $label ) {
			$count            = array_sum( array_column( wp_list_filter( $this->summary, array( 'status' => $status ) ), 'n' ) );
			$current          = self::status() === $status ? ' class="current" aria-current="page"' : '';
			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( add_query_arg( 'status', $status, LogScreen::url() ) ),
				$current,
				sprintf( translate_nooped_plural( $label, $count, 'performant-spam-protection' ), number_format_i18n( $count ) )
			);
		}
		return $views;
	}

	/**
	 * Not spam (Held only) and Delete.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		$actions = 'held' === self::status() ? array( 'release' => __( 'Not spam', 'performant-spam-protection' ) ) : array();
		return $actions + array( 'delete' => __( 'Delete', 'performant-spam-protection' ) );
	}

	/**
	 * The forms that have rows, slug => label.
	 *
	 * @return string[]
	 */
	private function forms(): array {
		$live = array_filter( $this->summary, static fn( $row ) => 'deleted' !== $row['status'] );
		return array_values( array_unique( array_column( $live, 'form' ) ) );
	}

	/**
	 * The Form and Reason filters, beside the bulk actions (top only).
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		$forms   = $this->forms();
		$reasons = self::REASONS;
		$this->dropdown( 'form', __( 'All forms', 'performant-spam-protection' ), array_combine( $forms, array_map( array( self::class, 'form_name' ), $forms ) ) );
		$this->dropdown( 'reason', __( 'All reasons', 'performant-spam-protection' ), array_combine( $reasons, array_map( array( Verdict::class, 'label' ), $reasons ) ) );
		submit_button( __( 'Filter', 'performant-spam-protection' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * One filter dropdown.
	 *
	 * @param string                $name    Query parameter.
	 * @param string                $all     The label for no filter.
	 * @param array<string, string> $options value => label.
	 */
	private function dropdown( string $name, string $all, array $options ): void {
		printf( '<label class="screen-reader-text" for="perfspam-filter-%1$s">%2$s</label><select name="%1$s" id="perfspam-filter-%1$s">', esc_attr( $name ), esc_html( $all ) );
		printf( '<option value="">%s</option>', esc_html( $all ) );
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( self::param( $name, array_keys( $options ) ), $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/** What to show when there are no rows. */
	public function no_items(): void {
		if ( '' === self::param( 's' ) . self::param( 'form' ) . self::param( 'reason' ) ) {
			esc_html_e( 'Nothing blocked yet.', 'performant-spam-protection' );
			return;
		}
		esc_html_e( 'No blocked submissions match.', 'performant-spam-protection' );
		printf( ' <a href="%s">%s</a>', esc_url( add_query_arg( 'status', self::status(), LogScreen::url() ) ), esc_html__( 'Clear filters', 'performant-spam-protection' ) );
	}

	/**
	 * The checkbox.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		$id   = (int) $item['id'];
		$time = get_date_from_gmt( (string) $item['ts'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		return sprintf(
			'<label class="screen-reader-text" for="perfspam-cb-%1$d">%2$s</label><input type="checkbox" name="ids[]" value="%1$d" id="perfspam-cb-%1$d" />',
			$id,
			/* translators: %s: the date and time the submission was received. */
			esc_html( sprintf( __( 'Select the submission received %s', 'performant-spam-protection' ), $time ) )
		);
	}

	/**
	 * When it was received, in site time, with the Not spam (held rows) and Delete actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_received( $item ): string {
		$actions = array();
		if ( 'held' === $item['status'] ) {
			$actions['release'] = sprintf( '<a href="%s">%s</a>', esc_url( $this->action_url( 'release', (int) $item['id'] ) ), esc_html__( 'Not spam', 'performant-spam-protection' ) );
		}
		$actions['delete'] = sprintf( '<a href="%s" class="submitdelete">%s</a>', esc_url( $this->action_url( 'delete', (int) $item['id'] ) ), esc_html__( 'Delete', 'performant-spam-protection' ) );
		return esc_html( get_date_from_gmt( (string) $item['ts'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . $this->row_actions( $actions );
	}

	/**
	 * A row action's link, with the bulk nonce.
	 *
	 * @param string $action release or delete.
	 * @param int    $id     Row ID.
	 */
	private function action_url( string $action, int $id ): string {
		$args = array(
			'action'   => $action,
			'ids[]'    => $id,
			'status'   => self::status(),
			'_wpnonce' => wp_create_nonce( LogScreen::DELETE_NONCE ),
		);
		return add_query_arg( $args, LogScreen::url() );
	}

	/**
	 * The integration and what it was sent on.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_form( $item ): string {
		$name = self::form_name( (string) $item['form'] );
		$ref  = (int) $item['form_ref'];
		$post = $ref > 0 ? wp_cache_get( $ref, 'posts' ) : false;
		if ( Comments::FORM === $item['form'] && is_object( $post ) ) {
			/* translators: %s: post title. */
			$name = sprintf( __( 'Comments on: %s', 'performant-spam-protection' ), get_the_title( new \WP_Post( $post ) ) );
		}
		return esc_html( $name );
	}

	/**
	 * The reason in plain words.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_reason( $item ): string {
		return esc_html( Verdict::label( (string) $item['reason'] ) );
	}

	/**
	 * Who sent it and the start of the text, with every field below.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_message( $item ): string {
		$fields  = (array) $item['fields'];
		$preview = LogPreview::of( $fields );
		$html    = '<strong>' . esc_html( $preview['who'] ) . '</strong><p>' . esc_html( $preview['text'] ) . '</p>';
		$html   .= '<details><summary>' . esc_html__( 'All fields', 'performant-spam-protection' ) . '</summary><dl>';
		foreach ( $fields as $name => $value ) {
			$html .= '<dt>' . esc_html( (string) $name ) . '</dt><dd>' . esc_html( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) ) . '</dd>';
		}
		return $html . '</dl></details>';
	}

	/**
	 * An integration's name in the log. Each integration names its own form on perfspam_form_name,
	 * so the slug is the default when nobody does.
	 *
	 * @param string $form Integration slug.
	 */
	public static function form_name( string $form ): string {
		return (string) apply_filters( 'perfspam_form_name', $form, $form );
	}
}
