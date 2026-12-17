<?php
/**
 * Fluent Forms: every form is protected, a submission that fails a check is logged and stores no
 * entry, and Not spam runs it through Fluent Forms' own submission handling (SPEC §6 F1, F4).
 * Skips without Fluent Forms (bin/dev up FORM_PLUGINS=on).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\FluentForms;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;

/**
 * Covers Integrations\FluentForms.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class FluentFormsTest extends WP_UnitTestCase {

	/**
	 * The test form's ID.
	 *
	 * @var int
	 */
	private int $form_id = 0;

	public function set_up() {
		parent::set_up();
		if ( ! defined( 'FLUENTFORM' ) ) {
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
		$this->fluentforms_only();
		$html = do_shortcode( sprintf( '[fluentform id="%d"]', $this->form_id ) );

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
		$this->assertStringContainsString( 'name="perfspam_token"', $html );
		$this->assertStringContainsString( 'name="perfspam_started"', $html );
		$this->assertStringContainsString( 'data-perfspam-form="fluentforms:' . $this->form_id . '"', $html );
		$marker = strpos( $html, 'data-perfspam-form' );
		$this->assertGreaterThan( strpos( $html, '<form' ), $marker );
		$this->assertLessThan( strpos( $html, 'type="submit"' ), $marker );
	}

	public function test_a_passing_submission_stores_its_entry_and_writes_no_row() {
		$this->fluentforms_only();
		$errors = $this->submit( $this->fields() );

		$this->assertNull( $errors );
		$this->assertSame( 1, $this->entries() );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A submission that fails gets Fluent Forms' error, no entry, no mail, and one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_submission_stores_no_entry_sends_no_mail_and_is_logged( string $reason, array $changes, int $age ) {
		$this->fluentforms_only();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$errors = $this->submit( $this->fields( $changes, $age ) );

		$this->assertSame( 'Your message could not be sent. Please try again.', $errors['perfspam']['perfspam'] ?? '' );
		$this->assertSame( 0, $this->entries() );
		$this->assertSame( '', $this->mail_body() );
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( 'fluentforms', $rows[0]['form'] );
		$this->assertSame( (string) $this->form_id, $rows[0]['form_ref'] );
		$this->assertSame( 'Ada', $rows[0]['fields']['full_name'] );
		$this->assertSame( 'ada@example.com', $rows[0]['fields']['email'] );
		$this->assertSame( 'Hello from Ada', $rows[0]['fields']['message'] );
		$this->assertArrayNotHasKey( 'perfspam_token', $rows[0]['fields'] );
		$this->assertArrayNotHasKey( '__fluent_form_embded_post_id', $rows[0]['fields'] );
		$this->assertArrayNotHasKey( '_fluentform_' . $this->form_id . '_fluentformnonce', $rows[0]['fields'] );
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
	}

	public function test_not_spam_stores_the_entry_sends_the_notification_and_marks_it_released() {
		$this->fluentforms_only();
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
		$this->fluentforms_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$id = (int) Log::query()['rows'][0]['id'];
		\FluentForm\App\Models\Form::remove( $this->form_id );

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The form this message was sent with no longer exists.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_without_fluent_forms_no_hooks_are_added() {
		if ( defined( 'FLUENTFORM' ) ) {
			$this->markTestSkipped( 'Fluent Forms is loaded on this stack.' );
		}

		$this->assertFalse( has_action( 'fluentform/render_item_submit_button' ) );
		$this->assertFalse( has_action( 'fluentform/render_item_step_end' ) );
		$this->assertFalse( has_filter( 'fluentform/validation_errors' ) );
		$this->assertNotContains( 'fluentforms', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_with_fluent_forms_its_hooks_are_added() {
		$this->fluentforms_only();

		$this->assertSame( 9, has_action( 'fluentform/render_item_submit_button', array( FluentForms::class, 'render' ) ) );
		$this->assertNotFalse( has_filter( 'fluentform/validation_errors', array( FluentForms::class, 'judge' ) ) );
		$this->assertContains( 'fluentforms', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_log_screen_names_the_form() {
		$this->fluentforms_only();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'Fluent Forms', LogTable::form_name( FluentForms::FORM ) );
	}

	/**
	 * A published form with a name, an email and a message field, and one enabled email
	 * notification to the site's admin.
	 */
	private static function create_form(): int {
		$fields = array(
			'fields'       => array(
				self::field( 'input_text', 'text', 'full_name', 'Name' ),
				self::field( 'input_email', 'email', 'email', 'Email' ),
				self::field( 'textarea', '', 'message', 'Message' ),
			),
			'submitButton' => array(
				'uniqElKey'  => 'el_submit',
				'element'    => 'button',
				'attributes' => array(
					'type'  => 'submit',
					'class' => '',
				),
				'settings'   => array(
					'align'     => 'left',
					'button_ui' => array(
						'type' => 'default',
						'text' => 'Send',
					),
				),
			),
		);
		$form   = \FluentForm\App\Models\Form::create(
			array(
				'title'       => 'Contact',
				'status'      => 'published',
				'type'        => 'form',
				'has_payment' => 0,
				'created_by'  => 1,
				'form_fields' => wp_json_encode( $fields ),
			)
		);
		$id     = (int) $form->id;
		self::meta( $id, 'formSettings', \FluentForm\App\Models\Form::getFormsDefaultSettings() );
		self::meta(
			$id,
			'notifications',
			array(
				'name'           => 'Admin Notification Email',
				'sendTo'         => array(
					'type'  => 'email',
					'email' => '{wp.admin_email}',
				),
				'subject'        => 'New Contact entry',
				'message'        => '<p>{all_data}</p>',
				'conditionals'   => array(
					'status'     => false,
					'type'       => 'all',
					'conditions' => array(),
				),
				'enabled'        => true,
				'email_template' => '',
			)
		);
		return $id;
	}

	/**
	 * Store one of the form's settings.
	 *
	 * @param int          $id    Form ID.
	 * @param string       $key   Meta key.
	 * @param array<mixed> $value Value.
	 */
	private static function meta( int $id, string $key, array $value ): void {
		\FluentForm\App\Models\FormMeta::create(
			array(
				'form_id'  => $id,
				'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Fluent Forms' own table.
				'value'    => wp_json_encode( $value ),
			)
		);
	}

	/**
	 * A field in Fluent Forms' form JSON.
	 *
	 * @param string $element Element, e.g. input_text.
	 * @param string $type    Input type.
	 * @param string $name    Input name.
	 * @param string $label   Label.
	 * @return array<string, mixed>
	 */
	private static function field( string $element, string $type, string $name, string $label ): array {
		return array(
			'element'        => $element,
			'uniqElKey'      => 'el_' . $name,
			'attributes'     => array(
				'type'  => $type,
				'name'  => $name,
				'value' => '',
				'class' => '',
			),
			'settings'       => array(
				'label'            => $label,
				'validation_rules' => array(
					'required' => array(
						'value'   => false,
						'message' => '',
					),
				),
			),
			'editor_options' => array( 'template' => 'textarea' === $element ? 'inputTextarea' : 'inputText' ),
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
				'__fluent_form_embded_post_id' => '0',
				'_wp_http_referer'             => '/contact/',
				'full_name'                    => 'Ada',
				'email'                        => 'ada@example.com',
				'message'                      => 'Hello from Ada',
				Honeypot::name()               => '',
				'perfspam_token'               => Token::issue( 'fluentforms:' . $this->form_id, time() - $age ),
				'perfspam_started'             => '1',
			),
			array( '_fluentform_' . $this->form_id . '_fluentformnonce' => wp_create_nonce( 'fluentform-submit-form' ) ),
			$changes
		);
	}

	/**
	 * Send the form as Fluent Forms' AJAX submit does: the serialised form in "data".
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return array<mixed>|null Fluent Forms' validation errors, or null when it took the entry.
	 */
	private function submit( array $fields ): ?array {
		$_POST = array(
			'action'  => 'fluentform_submit',
			'form_id' => (string) $this->form_id,
			'data'    => http_build_query( $fields ),
		);
		try {
			( new \FluentForm\App\Services\Form\SubmissionHandlerService() )->handleSubmission( $fields, $this->form_id );
		} catch ( \FluentForm\Framework\Validator\ValidationException $e ) {
			return (array) ( $e->errors()['errors'] ?? array() );
		}
		return null;
	}

	/**
	 * How many entries Fluent Forms stored for the form.
	 */
	private function entries(): int {
		return (int) \FluentForm\App\Models\Submission::where( 'form_id', $this->form_id )->count();
	}

	/**
	 * The body of the last mail sent, or '' when none was.
	 */
	private function mail_body(): string {
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		return $mail ? quoted_printable_decode( (string) $mail->body ) : '';
	}

	private function fluentforms_only(): void {
		if ( ! defined( 'FLUENTFORM' ) ) {
			$this->markTestSkipped( 'Fluent Forms is not loaded: run bin/dev up FORM_PLUGINS=on.' );
		}
	}
}
