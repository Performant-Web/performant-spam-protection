<?php
/**
 * Time to submit (SPEC §6 F2, §11 Decision 1).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests;

use Performant\SpamProtection\Timing;
use WP_UnitTestCase;

/**
 * Covers Timing::passes() and Timing::min_seconds().
 */
class TimingTest extends WP_UnitTestCase {

	private const NOW = 1800000000;

	public function tear_down() {
		remove_all_filters( 'perfspam_min_seconds' );
		parent::tear_down();
	}

	public function test_two_seconds_fails() {
		$this->assertFalse( Timing::passes( self::NOW - 2, self::NOW ) );
	}

	public function test_three_seconds_passes() {
		$this->assertSame( 3, Timing::min_seconds() );
		$this->assertTrue( Timing::passes( self::NOW - 3, self::NOW ) );
	}

	public function test_the_filter_changes_the_minimum() {
		add_filter(
			'perfspam_min_seconds',
			static function () {
				return 10;
			}
		);
		$this->assertSame( 10, Timing::min_seconds() );
		$this->assertFalse( Timing::passes( self::NOW - 9, self::NOW ) );
		$this->assertTrue( Timing::passes( self::NOW - 10, self::NOW ) );
	}
}
