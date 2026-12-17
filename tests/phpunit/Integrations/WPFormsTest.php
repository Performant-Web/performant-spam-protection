<?php
/**
 * WPForms Lite: every form is protected, a submission that fails a check is logged and sends no
 * notification, and Not spam sends it through WPForms' own notifications (SPEC §6 F1, F4). Skips
 * without WPForms (bin/dev up FORM_PLUGINS=on).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\WPForms;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;

/**
 * Covers Integrations\WPForms.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class WPFormsTest extends WP_UnitTestCase {

	/**
	 * The test form's ID.
	 *
	 * @var int
	 */
	private int $form_id = 0;

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wpforms' ) ) {
			return;
		}
		Log::install();
		wp_set_current_user( 0 );
		reset_phpmailer_instance();
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
		$this->form_id              = self::create_form();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_POST = array();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		parent::tear_down();
	}

	/**
	 * Each way a submission fails, and the reason it gets.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: int}>
	 */
	public static function failures(): array {
		return array(
			'honeypot filled' => array( 'honeypot', array( 'honeypot' => 'http://spam.example' ), 10 ),
			'too fast'        => array( 'too_fast', array(), 1 ),
			'no token'        => array( 'no_token', array( 'perfspam_token' => '' ), 10 ),
			'bad token'       => array( 'bad_token', array( 'perfspam_token' => 'forged.token' ), 10 ),
		);
	}

	public function test_the_rendered_form_has_the_honeypot_both_hidden_fields_and_the_marker() {
		$this->wpforms_only();
		$html = do_shortcode( sprintf( '[wpforms id="%d"]', $this->form_id ) );

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
		$this->assertStringContainsString( 'name="perfspam_token"', $html );
		$this->assertStringContainsString( 'name="perfspam_started"', $html );
		$this->assertStringContainsString( 'data-perfspam-form="wpforms:' . $this->form_id . '"', $html );
		$this->assertLessThan( strpos( $html, '</form>' ), strpos( $html, 'data-perfspam-form' ) );
	}

	public function test_a_passing_submission_sends_the_notification_and_writes_no_row() {
		$this->wpforms_only();
		$errors = $this->submit( $this->fields() );

		$this->assertSame( array(), $errors );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A submission that fails gets WPForms' form error, no notification, and one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_submission_sends_no_notification_and_is_logged( string $reason, array $changes, int $age ) {
		$this->wpforms_only();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$errors = $this->submit( $this->fields( $changes, $age ) );

		$this->assertSame( 'Your message could not be sent. Please try again.', $errors['header'] ?? '' );
		$this->assertSame( '', $this->mail_body() );
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( 'wpforms', $rows[0]['form'] );
		$this->assertSame( (string) $this->form_id, $rows[0]['form_ref'] );
		$this->assertSame( 'Name', $rows[0]['fields'][1]['name'] );
		$this->assertSame( 'Ada', $rows[0]['fields'][1]['value'] );
		$this->assertSame( 'email', $rows[0]['fields'][2]['type'] );
		$this->assertSame( 'ada@example.com', $rows[0]['fields'][2]['value'] );
		$this->assertSame( 'Hello from Ada', $rows[0]['fields'][3]['value'] );
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
	}

	public function test_not_spam_sends_the_notification_with_the_stored_values_and_marks_it_released() {
		$this->wpforms_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		reset_phpmailer_instance();
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( Release::release( $id ) );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_not_spam_after_the_form_is_deleted_returns_the_error_and_the_row_stays_held() {
		$this->wpforms_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$id = (int) Log::query()['rows'][0]['id'];
		wp_delete_post( $this->form_id, true );

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The form this message was sent with no longer exists.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_without_wpforms_no_hooks_are_added() {
		if ( function_exists( 'wpforms' ) ) {
			$this->markTestSkipped( 'WPForms is loaded on this stack.' );
		}

		$this->assertFalse( has_action( 'wpforms_display_submit_before' ) );
		$this->assertFalse( has_action( 'wpforms_process' ) );
		$this->assertNotContains( 'wpforms', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_with_wpforms_its_hooks_are_added() {
		$this->wpforms_only();

		$this->assertNotFalse( has_action( 'wpforms_display_submit_before', array( WPForms::class, 'render' ) ) );
		$this->assertNotFalse( has_action( 'wpforms_process', array( WPForms::class, 'judge' ) ) );
		$this->assertContains( 'wpforms', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_log_screen_names_the_form() {
		$this->wpforms_only();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'WPForms', LogTable::form_name( WPForms::FORM ) );
	}

	/**
	 * A published form with a name, an email and a message field, WPForms' own anti-spam off (so
	 * only ours judges), not AJAX, and one notification to the site's admin.
	 */
	private static function create_form(): int {
		$id   = (int) wp_insert_post(
			array(
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
				'post_title'  => 'Contact',
			)
		);
		$data = array(
			'id'       => $id,
			'field_id' => 4,
			'fields'   => array(
				1 => self::field( 1, 'name', 'Name' ) + array( 'format' => 'simple' ),
				2 => self::field( 2, 'email', 'Email' ),
				3 => self::field( 3, 'textarea', 'Message' ),
			),
			'settings' => array(
				'form_title'          => 'Contact',
				'submit_text'         => 'Send',
				'antispam'            => '0',
				'antispam_v3'         => '0',
				'ajax_submit'         => '0',
				'notification_enable' => '1',
				'notifications'       => array(
					1 => array(
						'email'   => '{admin_email}',
						'subject' => 'New Contact entry',
						'message' => '{all_fields}',
					),
				),
				'confirmations'       => array(
					1 => array(
						'type'    => 'message',
						'message' => 'Thanks for contacting us!',
					),
				),
			),
		);
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => wpforms_encode( $data ),
			)
		);
		return $id;
	}

	/**
	 * A field's settings in the form.
	 *
	 * @param int    $id    Field ID.
	 * @param string $type  Field type.
	 * @param string $label Label.
	 * @return array<string, mixed>
	 */
	private static function field( int $id, string $type, string $label ): array {
		return array(
			'id'    => $id,
			'type'  => $type,
			'label' => $label,
		);
	}

	/**
	 * The form's fields as a visitor's browser sends them: a token issued $age seconds ago.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function fields( array $changes = array(), int $age = 10 ): array {
		return array_merge(
			array(
				'wpforms'          => array(
					'id'     => (string) $this->form_id,
					'fields' => array(
						1 => 'Ada',
						2 => 'ada@example.com',
						3 => 'Hello from Ada',
					),
				),
				Honeypot::name()   => '',
				'perfspam_token'   => Token::issue( 'wpforms:' . $this->form_id, time() - $age ),
				'perfspam_started' => '1',
			),
			$changes
		);
	}

	/**
	 * Send the form as WPForms' own submit does.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return array<string, mixed> WPForms' errors for the form.
	 */
	private function submit( array $fields ): array {
		$_POST   = wp_slash( $fields );
		$process = wpforms()->obj( 'process' );
		$process->process( $fields['wpforms'] );
		return (array) ( $process->errors[ $this->form_id ] ?? array() );
	}

	/**
	 * The body of the last mail sent, decoded (WPForms sends quoted-printable HTML), or '' when none was.
	 */
	private function mail_body(): string {
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		return $mail ? quoted_printable_decode( (string) $mail->body ) : '';
	}

	private function wpforms_only(): void {
		if ( ! function_exists( 'wpforms' ) ) {
			$this->markTestSkipped( 'WPForms is not loaded: run bin/dev up FORM_PLUGINS=on.' );
		}
	}
}
