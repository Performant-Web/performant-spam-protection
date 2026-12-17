<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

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
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . dirname( $file ) ) ) {
			$this->markTestSkipped( dirname( $file ) . ' is not installed (bin/dev up FORM_PLUGINS=on).' );
		}
		$this->assertTrue( class_exists( $symbol ) || defined( $symbol ), "{$file} is present but {$symbol} isn't defined." );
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
