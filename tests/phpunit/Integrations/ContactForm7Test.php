<?php
/**
 * Contact Form 7: every form is protected, a submission that fails a check is logged and gets no
 * mail, and Not spam sends it through Contact Form 7's own mail (SPEC §6 F1, F4). Skips without
 * Contact Form 7 (bin/dev up FORM_PLUGINS=on).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\ContactForm7;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;

/**
 * Covers Integrations\ContactForm7.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class ContactForm7Test extends WP_UnitTestCase {

	/**
	 * The test form.
	 *
	 * @var \WPCF7_ContactForm|null
	 */
	private $form = null;

	public function set_up() {
		parent::set_up();
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			return;
		}
		Log::install();
		wp_set_current_user( 0 );
		reset_phpmailer_instance();
		// Contact Form 7 prepares its upload folder through WP_Filesystem on a send; the test
		// container's files aren't owned by the test user, so WordPress would ask for FTP details.
		add_filter( 'filesystem_method', static fn () => 'direct' );
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';

		$this->form = \WPCF7_ContactForm::get_template( array( 'title' => 'Contact' ) );
		$this->form->save();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		$_POST  = array();
		$_FILES = array();
		unset( $_SERVER['HTTP_USER_AGENT'] );
		$this->reset_submission();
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
		$this->cf7_only();
		$html = do_shortcode( sprintf( '[contact-form-7 id="%d"]', $this->form->id() ) );

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
		$this->assertStringContainsString( 'name="perfspam_token"', $html );
		$this->assertStringContainsString( 'name="perfspam_started"', $html );
		$this->assertStringContainsString( 'data-perfspam-form="cf7:' . $this->form->id() . '"', $html );
		$this->assertLessThan( strpos( $html, '</form>' ), strpos( $html, 'data-perfspam-form' ) );
	}

	public function test_a_passing_submission_sends_the_mail_and_writes_no_row() {
		$this->cf7_only();
		$result = $this->submit( $this->fields() );

		$this->assertSame( 'mail_sent', $result['status'] );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A submission that fails gets Contact Form 7's spam answer, no mail, and one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_submission_sends_no_mail_and_is_logged( string $reason, array $changes, int $age ) {
		$this->cf7_only();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$result = $this->submit( $this->fields( $changes, $age ) );

		$this->assertSame( 'spam', $result['status'] );
		$this->assertSame( '', $this->mail_body() );
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( 'cf7', $rows[0]['form'] );
		$this->assertSame( (string) $this->form->id(), $rows[0]['form_ref'] );
		$this->assertSame( 'Ada', $rows[0]['fields']['your-name'] );
		$this->assertSame( 'ada@example.com', $rows[0]['fields']['your-email'] );
		$this->assertSame( 'Hello from Ada', $rows[0]['fields']['your-message'] );
		foreach ( array_keys( $rows[0]['fields'] ) as $key ) {
			$this->assertStringStartsNotWith( '_wpcf7', (string) $key );
			$this->assertStringStartsNotWith( 'perfspam_', (string) $key );
			$this->assertNotSame( Honeypot::name(), $key );
		}
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
	}

	public function test_a_file_field_stores_the_file_name_only() {
		$this->cf7_only();
		$this->form->set_properties( array( 'form' => $this->form->prop( 'form' ) . "\n[file your-file]" ) );
		$this->form->save();
		$_FILES = array(
			'your-file' => array(
				'name'     => 'photo.jpg',
				'type'     => 'image/jpeg',
				'tmp_name' => '/nonexistent/phpTEST',
				'error'    => UPLOAD_ERR_OK,
				'size'     => 10,
			),
		);
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );

		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( 'photo.jpg', $rows[0]['fields']['your-file'] );
	}

	public function test_not_spam_sends_the_mail_with_the_stored_values_and_marks_it_released() {
		$this->cf7_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$this->reset_submission();
		reset_phpmailer_instance();
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( Release::release( $id ) );
		$this->assertStringContainsString( 'Hello from Ada', $this->mail_body() );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_bulk_not_spam_delivers_each_row_in_one_request() {
		$this->cf7_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$this->reset_submission();
		$_POST = array();
		$ids   = wp_list_pluck( Log::query()['rows'], 'id' );
		$this->assertCount( 2, $ids );

		foreach ( $ids as $id ) {
			$this->assertTrue( Release::release( (int) $id ) );
			$this->assertSame( 'released', Log::get( (int) $id )['status'] );
		}
	}

	public function test_not_spam_after_the_form_is_deleted_returns_the_error_and_the_row_stays_held() {
		$this->cf7_only();
		$this->submit( $this->fields( array( 'perfspam_token' => '' ) ) );
		$this->reset_submission();
		$id = (int) Log::query()['rows'][0]['id'];
		$this->form->delete();

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The form this message was sent with no longer exists.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
	}

	public function test_without_contact_form_7_no_hooks_are_added() {
		if ( defined( 'WPCF7_VERSION' ) ) {
			$this->markTestSkipped( 'Contact Form 7 is loaded on this stack.' );
		}

		$this->assertFalse( has_filter( 'wpcf7_form_elements' ) );
		$this->assertFalse( has_filter( 'wpcf7_spam' ) );
		$this->assertNotContains( 'cf7', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_with_contact_form_7_its_hooks_are_added() {
		$this->cf7_only();

		$this->assertNotFalse( has_filter( 'wpcf7_form_elements', array( ContactForm7::class, 'render' ) ) );
		$this->assertNotFalse( has_filter( 'wpcf7_spam', array( ContactForm7::class, 'judge' ) ) );
		$this->assertContains( 'cf7', apply_filters( 'perfspam_forms', array() ) );
	}

	public function test_the_log_screen_names_the_form() {
		$this->cf7_only();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'Contact Form 7', LogTable::form_name( ContactForm7::FORM ) );
	}

	/**
	 * The default form's fields as a visitor's browser sends them: a token issued $age seconds ago.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function fields( array $changes = array(), int $age = 10 ): array {
		$id = $this->form->id();
		return array_merge(
			array(
				'_wpcf7'           => (string) $id,
				'_wpcf7_version'   => WPCF7_VERSION,
				'_wpcf7_unit_tag'  => 'wpcf7-f' . $id . '-o1',
				'your-name'        => 'Ada',
				'your-email'       => 'ada@example.com',
				'your-subject'     => 'Hi',
				'your-message'     => 'Hello from Ada',
				Honeypot::name()   => '',
				'perfspam_token'   => Token::issue( 'cf7:' . $id, time() - $age ),
				'perfspam_started' => '1',
			),
			$changes
		);
	}

	/**
	 * Send the form as Contact Form 7's REST feedback route does.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @return array<string, mixed> Contact Form 7's result.
	 */
	private function submit( array $fields ): array {
		$this->reset_submission();
		$_POST = wp_slash( $fields );
		return $this->form->submit();
	}

	/**
	 * Contact Form 7 keeps one submission per request; a test sends several.
	 */
	private function reset_submission(): void {
		if ( class_exists( 'WPCF7_Submission' ) ) {
			$instance = new \ReflectionProperty( \WPCF7_Submission::class, 'instance' );
			$instance->setAccessible( true );
			$instance->setValue( null, null );
		}
	}

	/**
	 * The body of the last mail sent, or '' when none was.
	 */
	private function mail_body(): string {
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		return $mail ? (string) $mail->body : '';
	}

	private function cf7_only(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			$this->markTestSkipped( 'Contact Form 7 is not loaded: run bin/dev up FORM_PLUGINS=on.' );
		}
	}
}
