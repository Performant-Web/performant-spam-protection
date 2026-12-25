<?php
/**
 * Formidable Forms: every form is protected, a submission that fails a check is logged and
 * creates no entry, and Not spam creates it through Formidable's own entry creation (SPEC §6 F1,
 * F4). Skips without Formidable (bin/dev up FORM_PLUGINS=on).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\Formidable;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;

/**
 * Covers Integrations\Formidable.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class FormidableTest extends WP_UnitTestCase {

	/**
	 * The test form's ID.
	 *
	 * @var int
	 */
	private int $form_id = 0;

	/**
	 * Field IDs by name: name, email, message.
	 *
	 * @var array<string, int>
	 */
	private array $field_ids = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'FrmAppHelper' ) ) {
			return;
		}
		Log::install();
		self::reset_form_state();
		wp_set_current_user( 0 );
		reset_phpmailer_instance();
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
		$this->form_id              = $this->create_form();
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
		$this->formidable_only();
		$html = do_shortcode( sprintf( '[formidable id="%d"]', $this->form_id ) );

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
		$this->assertStringContainsString( 'name="perfspam_token"', $html );
		$this->assertStringContainsString( 'name="perfspam_started"', $html );
		$this->assertStringContainsString( 'data-perfspam-form="formidable:' . $this->form_id . '"', $html );
		$marker = strpos( $html, 'data-perfspam-form' );
		$this->assertGreaterThan( strpos( $html, '<form' ), $marker );
		$this->assertLessThan( strpos( $html, '</form>' ), $marker );
	}

	public function test_a_passing_submission_creates_its_entry_and_writes_no_row() {
		$this->formidable_only();
		$triggered = 0;
		$failed    = '';
		add_action(
			'frm_trigger_email_action',
			static function () use ( &$triggered ) {
				++$triggered;
			},
			1
		);
		add_action(
			'wp_mail_failed',
			static function ( $error ) use ( &$failed ) {
				$failed = $error->get_error_message();
			}
		);
		$errors = $this->submit( $this->fields() );

		$this->assertSame( array(), $errors );
		// TEMPORARY diagnosis (#31), removed in the next commit.
		$diag = 'WP_IMPORTING=' . var_export( defined( 'WP_IMPORTING' ) ? WP_IMPORTING : null, true );
		foreach ( array( array( 'FrmFormActionsController', 'trigger_actions' ), array( 'FrmFormActionsController', 'trigger_create_actions' ) ) as $m ) {
			if ( method_exists( $m[0], $m[1] ) ) {
				$r     = new \ReflectionMethod( $m[0], $m[1] );
				$lines = file( $r->getFileName() );
				$diag .= "\n" . implode( '', array_slice( $lines, $r->getStartLine() - 1, min( 110, $r->getEndLine() - $r->getStartLine() + 1 ) ) );
			}
		}
		foreach ( array( 'frm_after_create_entry', 'frm_trigger_email_action', 'frm_after_entry_processed', 'frm_skip_form_action' ) as $h ) {
			$cb = array();
			foreach ( ( $GLOBALS['wp_filter'][ $h ]->callbacks ?? array() ) as $prio => $list ) {
				foreach ( $list as $one ) {
					$f    = $one['function'];
					$cb[] = $prio . ':' . ( is_array( $f ) ? ( is_object( $f[0] ) ? get_class( $f[0] ) : $f[0] ) . '::' . $f[1] : ( is_string( $f ) ? $f : 'closure' ) );
				}
			}
			$diag .= "\n" . $h . ' [' . did_action( $h ) . ']: ' . implode( ', ', $cb );
		}
		$diag .= "\naction: " . wp_json_encode( \FrmFormAction::get_action_for_form( $this->form_id, 'email' ) );
		$this->assertSame( 1, $triggered, $diag );
		$this->assertSame( 1, $this->entries() );
		$this->assertSame( 1, count( \FrmFormAction::get_action_for_form( $this->form_id, 'email' ) ), 'The form has its email action.' );
		$this->assertSame( 1, $triggered, 'Formidable ran the email action.' );
		$this->assertSame( '', $failed, 'wp_mail did not fail.' );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A submission that fails gets Formidable's error, no entry, no mail, and one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_submission_creates_no_entry_sends_no_mail_and_is_logged( string $reason, array $changes, int $age ) {
		$this->formidable_only();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$errors = $this->submit( $this->fields( $changes, $age ) );

		$this->assertSame( 'Your message could not be sent. Please try again.', $errors['spam'] ?? '' );
		$this->assertSame( 0, $this->entries() );
		$this->assertSame( '', $this->mail_body() );
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( 'formidable', $rows[0]['form'] );
		$this->assertSame( (string) $this->form_id, $rows[0]['form_ref'] );
		$fields = $rows[0]['fields'];
		$this->assertSame( 'Ada', $fields[ $this->field_ids['name'] ]['value'] );
		$this->assertSame( 'Name', $fields[ $this->field_ids['name'] ]['name'] );
		$this->assertSame( 'ada@example.com', $fields[ $this->field_ids['email'] ]['value'] );
		$this->assertSame( 'Hello from Ada', $fields[ $this->field_ids['message'] ]['value'] );
		$this->assertSame( 'Message', $fields[ $this->field_ids['message'] ]['name'] );
		$this->assertStringNotContainsString( 'perfspam_token', (string) wp_json_encode( $fields ) );
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
	}

	public function test_not_spam_creates_the_entry_sends_the_email_action_and_marks_it_released() {
		$this->formidable_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		reset_phpmailer_instance();
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( Release::release( $id ) );
		$this->assertSame( 1, $this->entries() );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_not_spam_after_the_form_is_deleted_returns_the_error_and_the_row_stays_held() {
		$this->formidable_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$id = (int) Log::query()['rows'][0]['id'];
		\FrmForm::destroy( $this->form_id );

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The form this message was sent with no longer exists.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
		$this->assertSame( 0, $this->entries() );
	}

	public function test_without_formidable_no_hooks_are_added() {
		if ( class_exists( 'FrmAppHelper' ) ) {
			$this->markTestSkipped( 'Formidable is loaded on this stack.' );
		}

		$this->assertFalse( has_action( 'frm_entry_form', array( Formidable::class, 'render' ) ) );
		$this->assertFalse( has_filter( 'frm_validate_entry', array( Formidable::class, 'judge' ) ) );
		$this->assertNotContains( 'formidable', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_with_formidable_its_hooks_are_added() {
		$this->formidable_only();

		$this->assertSame( 10, has_action( 'frm_entry_form', array( Formidable::class, 'render' ) ) );
		$this->assertSame( 10, has_filter( 'frm_validate_entry', array( Formidable::class, 'judge' ) ) );
		$this->assertContains( 'formidable', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_log_screen_names_the_form() {
		$this->formidable_only();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'Formidable Forms', LogTable::form_name( Formidable::FORM ) );
	}

	/**
	 * Formidable keeps the rendered form's state (its own honeypot field's ID among it) for the
	 * rest of the request; a test that renders a form must not leave it to the next one.
	 */
	private static function reset_form_state(): void {
		$state = new \ReflectionProperty( 'FrmFormState', 'instance' );
		$state->setAccessible( true );
		$state->setValue( null, null );
	}

	/**
	 * A published form with a name, an email and a message field, and Formidable's default email
	 * action (all fields, to the site's admin).
	 */
	private function create_form(): int {
		$form_id = (int) \FrmForm::create(
			array(
				'name'        => 'Contact',
				'form_key'    => 'perfspam-contact',
				'description' => '',
				'status'      => 'published',
			)
		);
		foreach ( array(
			'name'    => array( 'text', 'Name' ),
			'email'   => array( 'email', 'Email' ),
			'message' => array( 'textarea', 'Message' ),
		) as $key => list( $type, $label ) ) {
			$field                   = \FrmFieldsHelper::setup_new_vars( $type, $form_id );
			$field['name']           = $label;
			$this->field_ids[ $key ] = (int) \FrmField::create( $field );
		}
		\FrmFormActionsController::get_form_actions( 'email' )->create( $form_id );
		return $form_id;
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
				'frm_action'       => 'create',
				'form_id'          => (string) $this->form_id,
				'form_key'         => 'perfspam-contact',
				'item_key'         => '',
				'item_meta'        => array(
					0                           => '',
					$this->field_ids['name']    => 'Ada',
					$this->field_ids['email']   => 'ada@example.com',
					$this->field_ids['message'] => 'Hello from Ada',
				),
				Honeypot::name()   => '',
				'perfspam_token'   => Token::issue( 'formidable:' . $this->form_id, time() - $age ),
				'perfspam_started' => '1',
			),
			$changes
		);
	}

	/**
	 * Send the form as FrmEntriesController::process_entry() does: validate, and create the entry
	 * when there is no error.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return array<mixed> Formidable's errors.
	 */
	private function submit( array $fields ): array {
		$_POST  = wp_slash( $fields );
		$errors = \FrmEntryValidate::validate( $fields );
		if ( ! $errors ) {
			\FrmEntry::create( wp_slash( $fields ) );
		}
		return $errors;
	}

	/**
	 * How many entries Formidable stored for the form.
	 */
	private function entries(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_id = %d', $wpdb->prefix . 'frm_items', $this->form_id ) );
	}

	/**
	 * The body of the last mail sent, or '' when none was.
	 */
	private function mail_body(): string {
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		return $mail ? quoted_printable_decode( (string) $mail->body ) : '';
	}

	private function formidable_only(): void {
		if ( ! class_exists( 'FrmAppHelper' ) ) {
			$this->markTestSkipped( 'Formidable is not loaded: run bin/dev up FORM_PLUGINS=on.' );
		}
	}
}
