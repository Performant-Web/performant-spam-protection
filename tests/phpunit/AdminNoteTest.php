<?php
/**
 * AdminNote: the admin-only "protection is active" line (SPEC §12.2 F10).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\AdminNote;
use Performant\SpamProtection\Assets;
use WP_UnitTestCase;

/**
 * Covers who gets the note and who does not.
 */
class AdminNoteTest extends WP_UnitTestCase {

	private const LINE = 'Spam Protection is active on this form.';

	public function tear_down() {
		delete_option( AdminNote::OPTION );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	public function test_administrator_gets_the_line(): void {
		$this->as_role( 'administrator' );
		$html = Assets::protect( 'comments' );
		$this->assertStringContainsString( self::LINE, $html );
		$this->assertStringContainsString( 'tab=settings', $html );
		$this->assertLessThan( 300, strlen( AdminNote::html( 'comments' ) ) );
	}

	public function test_subscriber_and_visitor_get_the_markup_without_it(): void {
		wp_set_current_user( 0 );
		$visitor = Assets::protect( 'comments' );
		$this->as_role( 'subscriber' );
		$this->assertSame( $visitor, Assets::protect( 'comments' ) );
		$this->assertStringNotContainsString( 'perfspam-admin-note', $visitor );
		$this->assertStringEndsWith( '<span hidden data-perfspam-form="comments"></span>', $visitor );
	}

	public function test_option_off_hides_it(): void {
		$this->as_role( 'administrator' );
		add_option( AdminNote::OPTION, '0', '', true );
		$this->assertSame( '', AdminNote::html( 'comments' ) );
	}

	public function test_filter_false_hides_it(): void {
		$this->as_role( 'administrator' );
		add_filter( 'perfspam_show_admin_note', '__return_false' );
		$this->assertSame( '', AdminNote::html( 'comments' ) );
		remove_filter( 'perfspam_show_admin_note', '__return_false' );
	}

	public function test_capability_filter_lets_an_editor_in(): void {
		$this->as_role( 'editor' );
		$this->assertSame( '', AdminNote::html( 'comments' ) );
		$cap = static fn() => 'edit_posts';
		add_filter( 'perfspam_capability', $cap );
		$this->assertStringContainsString( self::LINE, AdminNote::html( 'comments' ) );
		remove_filter( 'perfspam_capability', $cap );
	}

	public function test_no_line_in_feed_or_ajax(): void {
		$this->as_role( 'administrator' );
		$on = static fn() => true;
		add_filter( 'wp_doing_ajax', $on );
		$this->assertSame( '', AdminNote::html( 'comments' ) );
		remove_filter( 'wp_doing_ajax', $on );

		$this->go_to( get_feed_link() );
		$this->assertSame( '', AdminNote::html( 'comments' ) );
		$this->go_to( '/' );
	}

	public function test_no_line_in_cron(): void {
		$this->as_role( 'administrator' );
		$on = static fn() => true;
		add_filter( 'wp_doing_cron', $on );
		$this->assertSame( '', AdminNote::html( 'comments' ) );
		remove_filter( 'wp_doing_cron', $on );
	}
}
