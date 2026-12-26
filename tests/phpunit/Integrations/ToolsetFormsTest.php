<?php
/**
 * Toolset Forms: its new-post and new-user forms are protected, a submission that fails a check is
 * logged and saves nothing, and Not spam creates the post or user (SPEC §12.2 F9, §6 F4). Toolset
 * Forms can't be installed (sold under a licence, not on WordPress.org), so this runs against a fake
 * of its entry points (tests/phpunit/fakes/toolset-forms.php, SPEC §12.9).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Integrations;

use Performant\SpamProtection\Admin\LogTable;
use Performant\SpamProtection\Honeypot;
use Performant\SpamProtection\Integrations\ToolsetForms;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Plugin;
use Performant\SpamProtection\Release;
use Performant\SpamProtection\Settings;
use Performant\SpamProtection\Token;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fakes/toolset-forms.php';

/**
 * Covers Integrations\ToolsetForms.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
class ToolsetFormsTest extends WP_UnitTestCase {

	/**
	 * A new-post form's ID.
	 *
	 * @var int
	 */
	private int $post_form;

	/**
	 * A new-user form's ID.
	 *
	 * @var int
	 */
	private int $user_form;

	/**
	 * An edit-post form's ID.
	 *
	 * @var int
	 */
	private int $edit_form;

	public function set_up() {
		parent::set_up();
		Log::install();
		wp_set_current_user( 0 );
		reset_phpmailer_instance();
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test';
		\Perfspam_Fake_Toolset_Forms::register();
		$this->post_form = \Perfspam_Fake_Toolset_Forms::create_form( 'cred-form', 'New story', self::settings( 'new', 'pending' ) );
		$this->user_form = \Perfspam_Fake_Toolset_Forms::create_form(
			'cred-user-form',
			'Join',
			array(
				'form' => array(
					'type'      => 'new',
					'user_role' => 'subscriber',
				),
			)
		);
		$this->edit_form = \Perfspam_Fake_Toolset_Forms::create_form( 'cred-form', 'Edit story', self::settings( 'edit', 'publish' ) );
	}

	public function tear_down() {
		global $wpdb;
		remove_filter( 'perfspam_forms', array( ToolsetForms::class, 'add_form' ) );
		remove_filter( 'perfspam_form_name', array( ToolsetForms::class, 'name_form' ) );
		remove_filter( 'do_shortcode_tag', array( ToolsetForms::class, 'render' ) );
		remove_filter( 'cred_form_validate', array( ToolsetForms::class, 'judge' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) );
		delete_option( Log::DB_VERSION_OPTION );
		delete_option( Settings::OPTION );
		delete_option( Plugin::FORMS_OFF );
		$_POST  = array();
		$_FILES = array();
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

	public function test_without_toolset_forms_it_is_not_active_and_none_of_our_hooks_are_on_its_hooks() {
		$this->assertFalse( defined( 'CRED_FE_VERSION' ) );
		$this->assertNotContains( 'toolset', Plugin::active_integrations() );
		$this->assertContains( 'toolset', Plugin::integrations() );
		$this->assertFalse( has_filter( 'cred_form_validate', array( ToolsetForms::class, 'judge' ) ) );
		$this->assertFalse( has_filter( 'do_shortcode_tag', array( ToolsetForms::class, 'render' ) ) );
	}

	public function test_the_new_post_form_has_the_honeypot_both_hidden_fields_and_the_marker() {
		ToolsetForms::register();
		$html = do_shortcode( '[cred_form form="' . $this->post_form . '"]' );

		$this->assertStringContainsString( 'name="' . Honeypot::name() . '"', $html );
		$this->assertStringContainsString( 'name="perfspam_token"', $html );
		$this->assertStringContainsString( 'name="perfspam_started"', $html );
		$this->assertStringContainsString( 'data-perfspam-form="toolset:' . $this->post_form . '"', $html );
		$marker = strpos( $html, 'data-perfspam-form' );
		$this->assertGreaterThan( strpos( $html, '<form' ), $marker );
		$this->assertLessThan( strpos( $html, '<button type="submit"' ), $marker );
	}

	public function test_a_form_named_by_its_title_and_the_user_form_are_protected_too() {
		ToolsetForms::register();

		$this->assertStringContainsString( 'toolset:' . $this->post_form, do_shortcode( '[cred_form form="New story"]' ) );
		$this->assertStringContainsString( 'toolset:' . $this->user_form, do_shortcode( '[cred_user_form form="' . $this->user_form . '"]' ) );
	}

	public function test_an_edit_form_has_none_of_our_fields_and_is_not_checked() {
		ToolsetForms::register();
		$this->assertStringNotContainsString( 'perfspam', do_shortcode( '[cred_form form="' . $this->edit_form . '"]' ) );

		$result = $this->submit( $this->edit_form, $this->post_fields( $this->edit_form, array( 'perfspam_token' => '' ) ) );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_a_passing_submission_creates_the_post_and_writes_no_row() {
		ToolsetForms::register();
		$result = $this->submit( $this->post_form, $this->post_fields( $this->post_form ) );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 'Hello from Ada', get_post( $result['saved'] )->post_title );
		$this->assertSame( 0, Log::query()['total'] );
	}

	/**
	 * A submission that fails gets the form's error, creates no post, and writes one row.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_post_submission_creates_no_post_and_is_logged( string $reason, array $changes, int $age ) {
		ToolsetForms::register();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$_FILES = array(
			'wpcf-photo' => array(
				'name'     => 'me.jpg',
				'tmp_name' => '/tmp/php123',
			),
		);
		$result = $this->submit( $this->post_form, $this->post_fields( $this->post_form, $changes, $age ) );

		$this->assertSame( 'Your message could not be sent. Please try again.', $result['errors']['perfspam'] ?? '' );
		$this->assertSame( 0, $result['saved'] );
		$this->assertSame( array(), get_posts( self::by_title() ) );
		$rows = Log::query()['rows'];
		$this->assertCount( 1, $rows );
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame( 'toolset', $rows[0]['form'] );
		$this->assertSame( (string) $this->post_form, $rows[0]['form_ref'] );
		$this->assertSame(
			array(
				'post_title'   => 'Hello from Ada',
				'post_content' => 'A story.',
				'wpcf-city'    => 'London',
				'wpcf-photo'   => 'me.jpg',
			),
			$rows[0]['fields']
		);
		$this->assertSame( '203.0.113.7', $rows[0]['ip'] );
		$this->assertSame( 'Mozilla/5.0 Test', $rows[0]['ua_short'] );
	}

	/**
	 * A failing user-form submission creates no user, and so each reason is covered there too.
	 *
	 * @dataProvider failures
	 *
	 * @param string               $reason  The expected reason.
	 * @param array<string, mixed> $changes Fields to change ("honeypot" means the honeypot's name).
	 * @param int                  $age     Seconds since the token was issued.
	 */
	public function test_a_failing_user_submission_creates_no_user_and_stores_no_password( string $reason, array $changes, int $age ) {
		ToolsetForms::register();
		if ( isset( $changes['honeypot'] ) ) {
			$changes[ Honeypot::name() ] = $changes['honeypot'];
			unset( $changes['honeypot'] );
		}
		$result = $this->submit( $this->user_form, $this->user_fields( $changes, $age ) );

		$this->assertNotEmpty( $result['errors'] );
		$this->assertFalse( get_user_by( 'email', 'ada@example.com' ) );
		$rows = Log::query()['rows'];
		$this->assertSame( $reason, $rows[0]['reason'] );
		$this->assertSame(
			array(
				'user_login' => 'ada',
				'user_email' => 'ada@example.com',
			),
			$rows[0]['fields']
		);
	}

	public function test_an_allow_listed_email_passes_unchecked() {
		update_option( Settings::OPTION, array( 'allow_emails' => array( 'ada@example.com' ) ) );
		ToolsetForms::register();
		$result = $this->submit( $this->user_form, $this->user_fields( array( 'perfspam_token' => '' ) ) );

		$this->assertSame( array(), $result['errors'] );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'email', 'ada@example.com' ) );
		$this->assertSame( 0, Log::query()['total'] );
	}

	public function test_switched_off_nothing_is_checked_or_logged() {
		update_option( Plugin::FORMS_OFF, array( 'toolset' ) );
		add_filter( 'perfspam_form_name', array( ToolsetForms::class, 'name_form' ), 10, 2 );
		Release::register( ToolsetForms::FORM, array( ToolsetForms::class, 'deliver' ) );
		$result = $this->submit( $this->post_form, $this->post_fields( $this->post_form, array( 'perfspam_token' => '' ) ) );

		$this->assertSame( array(), $result['errors'] );
		$this->assertGreaterThan( 0, $result['saved'], 'The submission is delivered: the form saved the post.' );
		$this->assertSame( 'Hello from Ada', get_post( $result['saved'] )->post_title );
		$this->assertSame( 0, Log::query()['total'] );
		$this->assertStringNotContainsString( 'perfspam', do_shortcode( '[cred_form form="' . $this->post_form . '"]' ) );
	}

	public function test_not_spam_on_a_post_form_row_creates_the_post_and_marks_it_released() {
		ToolsetForms::register();
		$this->submit( $this->post_form, $this->post_fields( $this->post_form, array( 'perfspam_token' => '' ) ) );
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];
		$saved = array();
		add_action(
			'cred_save_data',
			static function ( $post_id ) use ( &$saved ) {
				$saved[] = $post_id;
			}
		);

		$this->assertTrue( Release::release( $id ) );
		$posts = get_posts( self::by_title() );
		$this->assertCount( 1, $posts );
		$this->assertSame( 'pending', $posts[0]->post_status );
		$this->assertSame( 'A story.', $posts[0]->post_content );
		$this->assertSame( 'London', get_post_meta( $posts[0]->ID, 'wpcf-city', true ) );
		$this->assertSame( array( $posts[0]->ID ), $saved );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_not_spam_on_a_user_form_row_creates_the_user_and_sends_the_set_password_mail() {
		ToolsetForms::register();
		$this->submit( $this->user_form, $this->user_fields( array( 'perfspam_token' => '' ) ) );
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];
		reset_phpmailer_instance();

		$this->assertTrue( Release::release( $id ) );
		$user = get_user_by( 'email', 'ada@example.com' );
		$this->assertInstanceOf( \WP_User::class, $user );
		$this->assertSame( 'ada', $user->user_login );
		$this->assertSame( array( 'subscriber' ), $user->roles );
		$this->assertFalse( wp_check_password( 'hunter2', $user->user_pass, $user->ID ) );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'ada@example.com', $mailer->get_recipient( 'to', 1 )->address, 'The set-password mail goes to the new user.' );
		$this->assertSame( 'released', Log::get( $id )['status'] );
	}

	public function test_not_spam_on_a_user_form_row_keeps_backslashes_and_quotes_byte_for_byte() {
		ToolsetForms::register();
		$fields = array(
			'perfspam_token' => '',
			'first_name'     => "O'Brien \\ Jr",
			'wpcf-note'      => 'C:\\path',
		);
		$this->submit( $this->user_form, $this->user_fields( $fields ) );
		$_POST = array();
		$id    = (int) Log::query()['rows'][0]['id'];

		$this->assertTrue( Release::release( $id ) );
		$user = get_user_by( 'email', 'ada@example.com' );
		$this->assertInstanceOf( \WP_User::class, $user );
		$this->assertSame( "O'Brien \\ Jr", get_user_meta( $user->ID, 'first_name', true ) );
		$this->assertSame( 'C:\\path', get_user_meta( $user->ID, 'wpcf-note', true ) );
	}

	public function test_not_spam_after_the_form_is_deleted_returns_the_error_and_the_row_stays_held() {
		ToolsetForms::register();
		$this->submit( $this->post_form, $this->post_fields( $this->post_form, array( 'perfspam_token' => '' ) ) );
		$id = (int) Log::query()['rows'][0]['id'];
		wp_delete_post( $this->post_form, true );

		$result = Release::release( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'The form this message was sent with no longer exists.', $result->get_error_message() );
		$this->assertSame( 'held', Log::get( $id )['status'] );
		$this->assertSame( array(), get_posts( self::by_title() ) );
	}

	public function test_the_log_screen_names_the_form() {
		ToolsetForms::register();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$this->assertSame( 'Toolset Forms', LogTable::form_name( ToolsetForms::FORM ) );
	}

	/**
	 * A post form's settings as Toolset Forms stores them.
	 *
	 * @param string $type   new or edit.
	 * @param string $status The status it gives a post.
	 * @return array<string, array<string, string>>
	 */
	private static function settings( string $type, string $status ): array {
		return array(
			'form' => array( 'type' => $type ),
			'post' => array(
				'post_type'   => 'post',
				'post_status' => $status,
			),
		);
	}

	/**
	 * The get_posts() arguments for the post the tests send, in any status.
	 *
	 * @return array<string, string>
	 */
	private static function by_title(): array {
		return array(
			'title'       => 'Hello from Ada',
			'post_status' => 'any',
		);
	}

	/**
	 * A new-post form's fields as a visitor's browser sends them.
	 *
	 * @param int                  $form    The form's ID.
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function post_fields( int $form, array $changes = array(), int $age = 10 ): array {
		return array_merge(
			array(
				'_cred_cred_wpnonce_cred_form_1' => 'abc123',
				'_cred_cred_prefix_form_id'      => (string) $form,
				'post_title'                     => 'Hello from Ada',
				'post_content'                   => 'A story.',
				'wpcf-city'                      => 'London',
				'form_submit_1'                  => 'Submit',
			),
			$this->ours( $form, $age ),
			$changes
		);
	}

	/**
	 * A new-user form's fields as a visitor's browser sends them.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @param int                  $age     Seconds since the token was issued.
	 * @return array<string, mixed>
	 */
	private function user_fields( array $changes = array(), int $age = 10 ): array {
		return array_merge(
			array(
				'_cred_cred_wpnonce_cred_user_form_1' => 'abc123',
				'user_login'                          => 'ada',
				'user_email'                          => 'ada@example.com',
				'user_pass'                           => 'hunter2',
				'user_pass2'                          => 'hunter2',
			),
			$this->ours( $this->user_form, $age ),
			$changes
		);
	}

	/**
	 * Our three fields, with a token issued $age seconds ago.
	 *
	 * @param int $form The form's ID.
	 * @param int $age  Seconds since the token was issued.
	 * @return array<string, string>
	 */
	private function ours( int $form, int $age ): array {
		return array(
			Honeypot::name()   => '',
			'perfspam_token'   => Token::issue( 'toolset:' . $form, time() - $age ),
			'perfspam_started' => '1',
		);
	}

	/**
	 * Send the form as Toolset Forms' submit does.
	 *
	 * @param int                  $form   The form's ID.
	 * @param array<string, mixed> $fields The fields.
	 * @return array{errors: array<string, string>, saved: int}
	 */
	private function submit( int $form, array $fields ): array {
		$_POST = wp_slash( $fields );
		return \Perfspam_Fake_Toolset_Forms::submit( $form );
	}
}
