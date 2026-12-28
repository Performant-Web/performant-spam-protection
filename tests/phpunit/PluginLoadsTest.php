<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Integrations\Comments;
use Performant\SpamProtection\Log;
use Performant\SpamProtection\Plugin;
use Performant\SpamProtection\Release;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	/**
	 * The PERFSPAM_FORM_PLUGINS value the process started with: a string, or false when unset.
	 *
	 * @var string|false
	 */
	private $form_plugins_env_at_start;

	public function set_up() {
		parent::set_up();
		$this->form_plugins_env_at_start = getenv( 'PERFSPAM_FORM_PLUGINS' );
	}

	public function tear_down() {
		global $wpdb;
		delete_option( Plugin::FORMS_OFF );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Log::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( Log::DB_VERSION_OPTION );
		$_POST = array();
		// Put back exactly what the process started with, so later test classes see the same switch.
		$this->set_form_plugins_env( $this->form_plugins_env_at_start );
		parent::tear_down();
	}

	/**
	 * Register the integrations again from a clean slate, as boot() does on the next request.
	 */
	private function boot_integrations(): void {
		foreach ( array( 'preprocess_comment', 'comment_form', 'pre_comment_on_post', 'perfspam_forms', 'perfspam_form_name' ) as $hook ) {
			remove_all_filters( $hook );
		}
		Plugin::register_integrations();
	}

	public function test_a_switched_off_form_is_left_alone_but_its_held_rows_still_deliver() {
		Log::install();
		$post_id = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		$held    = Log::insert(
			array(
				'form'     => Comments::FORM,
				'form_ref' => (string) $post_id,
				'reason'   => 'no_token',
				'fields'   => array(
					'author'  => 'Held',
					'email'   => 'held@example.com',
					'url'     => '',
					'comment' => 'Held before the switch was turned off',
					'post_id' => $post_id,
					'parent'  => 0,
				),
				'ip'       => '203.0.113.7',
				'ua_short' => 'Agent',
			)
		);

		update_option( Plugin::FORMS_OFF, array( Comments::FORM ) );
		$this->boot_integrations();

		$this->assertFalse( has_filter( 'preprocess_comment', array( Comments::class, 'judge' ) ) );
		$this->go_to( get_permalink( $post_id ) );
		ob_start();
		comment_form( array(), $post_id );
		$this->assertStringNotContainsString( 'perfspam_token', (string) ob_get_clean() );

		wp_set_current_user( 0 );
		$robot = array(
			'comment_post_ID' => $post_id,
			'author'          => 'Robot',
			'email'           => 'robot@example.com',
			'comment'         => 'No token at all',
		);
		$_POST = $robot;
		$this->assertInstanceOf( \WP_Comment::class, wp_handle_comment_submission( $robot ) );
		$this->assertSame( 1, $this->log_rows(), 'Only the row held earlier: nothing new is logged.' );
		$this->assertSame( 'Comments', apply_filters( 'perfspam_form_name', Comments::FORM, Comments::FORM ) );

		$this->assertTrue( Release::release( $held ) );
		$comments = get_comments(
			array(
				'post_id' => $post_id,
				'status'  => 'all',
			)
		);
		$this->assertCount( 2, $comments );
	}

	public function test_without_the_option_every_active_integration_is_registered() {
		$this->boot_integrations();
		$this->assertSame( 0, has_filter( 'preprocess_comment', array( Comments::class, 'judge' ) ) );
		$forms = (array) apply_filters( 'perfspam_forms', array() );
		$this->assertContains( 'comments', $forms );
		$this->assertContains( 'registration', $forms );
		foreach ( array( 'woo_registration', 'cf7', 'wpforms', 'fluentforms' ) as $slug ) {
			$this->assertSame( Plugin::is_active( $slug ), in_array( $slug, $forms, true ), $slug );
		}
		$this->assertSame( Plugin::is_active( 'bbpress' ), in_array( 'bbp_topic', $forms, true ) );
	}

	public function test_reading_the_switches_runs_no_query() {
		global $wpdb;
		update_option( Plugin::FORMS_OFF, array( 'cf7' ) );
		$before = $wpdb->num_queries;
		$this->assertSame( array( 'cf7' ), Plugin::forms_off() );
		$this->assertSame( $before, $wpdb->num_queries, 'Saved: read from the autoloaded options.' );

		delete_option( Plugin::FORMS_OFF );
		wp_cache_delete( 'notoptions', 'options' );
		$before = $wpdb->num_queries;
		$this->assertSame( array(), Plugin::forms_off() );
		$this->assertSame( $before, $wpdb->num_queries, 'Absent: no lookup for a missing option.' );
	}

	/**
	 * Rows in the log.
	 */
	private function log_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Log::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFSPAM_VERSION' ) );
		$this->assertTrue( defined( 'PERFSPAM_FILE' ) );
		$this->assertTrue( defined( 'PERFSPAM_DIR' ) );
		$this->assertFileExists( PERFSPAM_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFSPAM_FILE, false, false );
		$this->assertSame( $data['Version'], PERFSPAM_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFSPAM_VERSION . "\n", (string) file_get_contents( PERFSPAM_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfspam_loaded' ) );
	}

	/**
	 * The form plugins of SPEC §9 (bin/dev FORM_PLUGINS=on): each folder present is loaded by the
	 * bootstrap, so its integration's tests run against the real plugin.
	 *
	 * @dataProvider form_plugins
	 *
	 * @param string $file   The plugin's main file, relative to the plugins folder.
	 * @param string $symbol A class or constant the plugin defines when loaded.
	 */
	public function test_form_plugin_present_is_loaded( string $file, string $symbol ) {
		$folder = dirname( $file );
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $folder ) ) {
			// On a stack started with FORM_PLUGINS=on, a missing plugin is a failure: a skip here
			// hid Fluent Forms from CI (#46). Unknown or off: skip, as before.
			if ( 'on' === getenv( 'PERFSPAM_FORM_PLUGINS' ) ) {
				$this->fail( "{$folder} is missing though FORM_PLUGINS=on." );
			}
			$this->markTestSkipped( $folder . ' is not installed (bin/dev up FORM_PLUGINS=on).' );
		}
		$this->assertTrue( class_exists( $symbol ) || defined( $symbol ), "{$file} is present but {$symbol} isn't defined." );
	}

	/**
	 * With FORM_PLUGINS=on, a missing folder fails its row rather than skipping it (#46).
	 */
	public function test_a_missing_form_plugin_fails_when_forms_are_on() {
		$before = getenv( 'PERFSPAM_FORM_PLUGINS' );
		$this->set_form_plugins_env( 'on' );
		try {
			$this->test_form_plugin_present_is_loaded( 'perfspam-not-here/plugin.php', 'PERFSPAM_NOT_HERE' );
			$this->fail( 'A missing form plugin must fail its row when FORM_PLUGINS=on.' );
		} catch ( \PHPUnit\Framework\AssertionFailedError $e ) {
			$this->assertStringContainsString( 'perfspam-not-here is missing though FORM_PLUGINS=on.', $e->getMessage() );
		} finally {
			$this->set_form_plugins_env( $before );
		}
	}

	/**
	 * With FORM_PLUGINS=off, or unknown, a missing folder skips its row, as before (#46).
	 */
	public function test_a_missing_form_plugin_skips_when_forms_are_off() {
		$before = getenv( 'PERFSPAM_FORM_PLUGINS' );
		$this->set_form_plugins_env( 'off' );
		try {
			$this->test_form_plugin_present_is_loaded( 'perfspam-not-here/plugin.php', 'PERFSPAM_NOT_HERE' );
			$this->fail( 'A missing form plugin must skip its row when FORM_PLUGINS=off.' );
		} catch ( \PHPUnit\Framework\SkippedTest $e ) {
			$this->assertStringContainsString( 'perfspam-not-here is not installed', $e->getMessage() );
		} finally {
			$this->set_form_plugins_env( $before );
		}
	}

	/**
	 * A test that sets FORM_PLUGINS=on leaves it on for the tests after it.
	 */
	public function test_the_on_switch_is_left_on_after_the_missing_plugin_check() {
		$this->set_form_plugins_env( 'on' );
		$this->test_a_missing_form_plugin_fails_when_forms_are_on();
		$this->assertSame( 'on', getenv( 'PERFSPAM_FORM_PLUGINS' ) );
	}

	/**
	 * A test that starts with FORM_PLUGINS unset leaves it unset, whatever the checks above set.
	 */
	public function test_an_unset_switch_is_left_unset_after_the_missing_plugin_check() {
		$this->set_form_plugins_env( false );
		$this->test_a_missing_form_plugin_skips_when_forms_are_off();
		$this->assertFalse( getenv( 'PERFSPAM_FORM_PLUGINS' ) );
	}

	/**
	 * Set the FORM_PLUGINS value the bootstrap receives from compose.yaml; false unsets it.
	 *
	 * @param string|false $value 'on', 'off', any other string, or false for unknown.
	 */
	private function set_form_plugins_env( $value ): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Stands in for compose.yaml's PERFSPAM_FORM_PLUGINS, read at runtime.
		putenv( false === $value ? 'PERFSPAM_FORM_PLUGINS' : 'PERFSPAM_FORM_PLUGINS=' . $value );
	}

	/**
	 * The form plugins and what each defines.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function form_plugins(): array {
		return array(
			'Contact Form 7' => array( 'contact-form-7/wp-contact-form-7.php', 'WPCF7_VERSION' ),
			'WPForms Lite'   => array( 'wpforms-lite/wpforms.php', 'WPFORMS_VERSION' ),
			'Fluent Forms'   => array( 'fluentform/fluentform.php', 'FLUENTFORM_VERSION' ),
			'Formidable'     => array( 'formidable/formidable.php', 'FrmAppHelper' ),
			'bbPress'        => array( 'bbpress/bbpress.php', 'bbPress' ),
		);
	}
}
