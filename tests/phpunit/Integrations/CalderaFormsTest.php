<?php
/**
 * Caldera Forms: every form is protected, a submission that fails a check is logged and saves no
 * entry, and Not spam saves it and sends its mail through Caldera Forms (SPEC §12.2 F9, §6 F4).
 * Caldera Forms can't be installed (closed on WordPress.org), so this runs against a fake of its
 * entry points (tests/phpunit/fakes/caldera-forms.php, SPEC §12.9).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\CalderaForms;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Plugin;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Settings;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fakes/caldera-forms.php';

/**
 * Covers Integrations\CalderaForms.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class CalderaFormsTest extends WP_UnitTestCase {

	private const FORM_ID = 'CF5f1e2d3c4b5a6';

	public function set_up() {
		parent::set_up();
		Log::install();
		wp_set_current_user( 0 );
		reset_phpmailer_instance();
		$_SERVER['REMOTE_ADDR']             = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT']         = 'Mozilla/5.0 Test';
		\Caldera_Forms_Save_Final::$entries = array();
		\Caldera_Forms_Forms::$forms        = array( self::FORM_ID => self::form() );
	}

	public function tear_down() {
		global $wpdb;
		remove_filter( 'perfspam_forms', array( CalderaForms::class, 'add_form' ) );
		remove_filter( 'perfspam_form_name', array( CalderaForms::class, 'name_form' ) );
		remove_filter( 'caldera_forms_render_form', array( CalderaForms::class, 'render' ) );
		remove_action( 'caldera_forms_submit_start', array( CalderaForms::class, 'judge' ) );
		remove_filter( 'caldera_forms_submit_transient_setup', array( CalderaForms::class, 'stop' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( Settings::OPTION );
		delete_option( Plugin::FORMS_OFF );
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

	public function test_without_caldera_forms_it_is_not_active_and_none_of_our_hooks_are_on_its_hooks() {
		$this->assertFalse( defined( 'CFCORE_VER' ) );
		$this->assertNotContains( 'caldera', Plugin::active_integrations() );
		$this->assertContains( 'caldera', Plugin::integrations() );
		$this->assertFalse( has_filter( 'caldera_forms_render_form', array( CalderaForms::class, 'render' ) ) );
		$this->assertFalse( has_action( 'caldera_forms_submit_start', array( CalderaForms::class, 'judge' ) ) );
		$this->assertFalse( has_filter( 'caldera_forms_submit_transient_setup', array( CalderaForms::class, 'stop' ) ) );
	}

	public function test_the_rendered_form_has_the_honeypot_both_hidden_fields_and_the_marker() {
		CalderaForms::register();
		$html = \Caldera_Forms::render_form( self::FORM_ID );

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
		$this->assertStringContainsString( 'name="perfspam_token"', $html );
		$this->assertStringContainsString( 'name="perfspam_started"', $html );
		$this->assertStringContainsString( 'data-perfspam-form="caldera:' . self::FORM_ID . '"', $html );
		$marker = strpos( $html, 'data-perfspam-form' );
		$this->assertGreaterThan( strpos( $html, '<form' ), $marker );
		$this->assertLessThan( strpos( $html, '<button type="submit"' ), $marker );
	}

	public function test_a_passing_submission_saves_its_entry_and_writes_no_row() {
		CalderaForms::register();
		$transdata = $this->submit( $this->fields() );

		$this->assertArrayNotHasKey( 'error', $transdata );
		$this->assertCount( 1, \Caldera_Forms_Save_Final::$entries );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A submission that fails gets Caldera Forms' error, no entry, no mail, and one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_submission_saves_no_entry_sends_no_mail_and_is_logged( string $reason, array $changes, int $age ) {
		CalderaForms::register();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$transdata = $this->submit( $this->fields( $changes, $age ) );

		$this->assertTrue( $transdata['error'] ?? false );
		$this->assertSame( 'Your message could not be sent. Please try again.', $transdata['note'] ?? '' );
		$this->assertSame( array(), \Caldera_Forms_Save_Final::$entries );
		$this->assertSame( '', $this->mail_body() );
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( 'caldera', $rows[0]['form'] );
		$this->assertSame( self::FORM_ID, $rows[0]['form_ref'] );
		$fields = $rows[0]['fields'];
		$this->assertSame( array( 'name', 'email', 'message', 'resume' ), array_keys( $fields ) );
		$this->assertSame( 'Ada', $fields['name']['value'] );
		$this->assertSame( 'Your name', $fields['name']['name'] );
		$this->assertSame( 'ada@example.com', $fields['email']['value'] );
		$this->assertSame( 'Hello from Ada', $fields['message']['value'] );
		$this->assertSame( 'cv.pdf', $fields['resume']['value'] );
		$json = (string) wp_json_encode( $fields );
		$this->assertStringNotContainsString( 'perfspam_token', $json );
		$this->assertStringNotContainsString( 'hunter2', $json );
		$this->assertStringNotContainsString( '_cf_verify', $json );
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
		$this->assertSame( 'Mozilla/5.0 Test', $rows[0]['ua_short'] );
	}

	public function test_a_passing_submission_after_a_blocked_one_is_not_stopped() {
		CalderaForms::register();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$transdata = $this->submit( $this->fields() );

		$this->assertArrayNotHasKey( 'error', $transdata );
		$this->assertCount( 1, \Caldera_Forms_Save_Final::$entries );
	}

	public function test_an_allow_listed_email_passes_unchecked() {
		update_option( Settings::OPTION, array( 'allow_emails' => array( 'ada@example.com' ) ) );
		CalderaForms::register();
		$transdata = $this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );

		$this->assertArrayNotHasKey( 'error', $transdata );
		$this->assertCount( 1, \Caldera_Forms_Save_Final::$entries );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_switched_off_nothing_is_checked_or_logged_and_it_still_delivers() {
		update_option( Plugin::FORMS_OFF, array( 'caldera' ) );
		add_filter( 'perfspam_form_name', array( CalderaForms::class, 'name_form' ), 10, 2 );
		Release::register( CalderaForms::FORM, array( CalderaForms::class, 'deliver' ) );
		$transdata = $this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );

		$this->assertArrayNotHasKey( 'error', $transdata );
		$this->assertSame( 0, Log::query()['total'] );
		$this->assertFalse( has_filter( 'caldera_forms_render_form', array( CalderaForms::class, 'render' ) ) );
	}

	public function test_not_spam_saves_the_entry_sends_the_mail_and_marks_it_released() {
		CalderaForms::register();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		reset_phpmailer_instance();
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( Release::release( $id ) );
		$this->assertCount( 1, \Caldera_Forms_Save_Final::$entries );
		$entry = \Caldera_Forms_Save_Final::$entries[0]['fields'];
		$this->assertSame( 'Hello from Ada', $entry['fld_message'] );
		$this->assertArrayNotHasKey( 'fld_resume', $entry, 'The file was not kept.' );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_not_spam_after_the_form_is_deleted_returns_the_error_and_the_row_stays_held() {
		CalderaForms::register();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$id                          = (int) Log::query()['rows'][0]['id'];
		\Caldera_Forms_Forms::$forms = array();

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The form this message was sent with no longer exists.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
		$this->assertSame( array(), \Caldera_Forms_Save_Final::$entries );
	}

	public function test_the_log_screen_names_the_form() {
		CalderaForms::register();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'Caldera Forms', LogTable::form_name( CalderaForms::FORM ) );
	}

	/**
	 * A form with a name, an email, a message, a file and a password field, and its mailer.
	 *
	 * @return array<string, mixed>
	 */
	private static function form(): array {
		$fields = array();
		foreach ( array(
			'name'     => array( 'text', 'Your name' ),
			'email'    => array( 'email', 'Email' ),
			'message'  => array( 'paragraph', 'Message' ),
			'resume'   => array( 'file', 'Résumé' ),
			'password' => array( 'password', 'Password' ),
			'send'     => array( 'button', 'Send' ),
		) as $slug => list( $type, $label ) ) {
			$fields[ 'fld_' . $slug ] = array(
				'ID'    => 'fld_' . $slug,
				'slug'  => $slug,
				'type'  => $type,
				'label' => $label,
			);
		}
		return array(
			'ID'     => self::FORM_ID,
			'name'   => 'Contact',
			'fields' => $fields,
			'mailer' => array(
				'recipients'    => 'admin@example.org',
				'email_subject' => 'Contact',
			),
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
				'_cf_verify'       => 'abc123',
				'_cf_frm_id'       => self::FORM_ID,
				'_cf_frm_ct'       => '1',
				'fld_name'         => 'Ada',
				'fld_email'        => 'ada@example.com',
				'fld_message'      => 'Hello from Ada',
				'fld_resume'       => '/tmp/uploads/cv.pdf',
				'fld_password'     => 'hunter2',
				Honeypot::name()   => '',
				'perfspam_token'   => Token::issue( 'caldera:' . self::FORM_ID, time() - $age ),
				'perfspam_started' => '1',
			),
			$changes
		);
	}

	/**
	 * Send the form as Caldera Forms' process_submission() does.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return array<string, mixed> Caldera Forms' transient data.
	 */
	private function submit( array $fields ): array {
		$_POST = wp_slash( $fields );
		return \Caldera_Forms::process_submission();
	}

	/**
	 * The body of the last mail sent, or '' when none was.
	 */
	private function mail_body(): string {
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		return $mail ? quoted_printable_decode( (string) $mail->body ) : '';
	}
}
