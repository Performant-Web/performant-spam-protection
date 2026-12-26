<?php
/**
 * AdminNote: no line in a REST request (SPEC §12.2 F10).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\AdminNote;
use WP_UnitTestCase;

/**
 * Own class and process: REST_REQUEST is a constant, so it can't be undone for later tests.
 */
class AdminNoteRestTest extends WP_UnitTestCase {

	/**
	 * A REST request gets no line, even for an administrator.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_line_in_a_rest_request(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		define( 'REST_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's own constant.
		$this->assertSame( '', AdminNote::html( 'comments' ) );
	}
}
