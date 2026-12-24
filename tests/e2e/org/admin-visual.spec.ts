import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { testsCli } from '../utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';
import { openScreen, removeLogRow, seedLogRow } from '../utils/seed';

// Org pain suite, admin visual (QUALITY §3, #68, adapted from Activity Log's): screenshots of the Log,
// Settings and Status tabs, left-to-right and right-to-left, with a row in the log. They are attached
// to the run for a person to look at: no committed baseline, no pixel assertion. What the spec does
// assert is that the direction took: `<html dir>` and our tabs laid out from the other side.
//
// Right-to-left without a language pack: tests/e2e/fixtures/rtl.php, copied into mu-plugins, turns the
// locale rtl while the option perfspam_e2e_rtl is 1.
const SCREEN = OUR_SCREEN as string;
const TABS = [
	[ 'log', SCREEN ],
	[ 'settings', `${ SCREEN }&tab=settings` ],
	[ 'status', `${ SCREEN }&tab=status` ],
] as const;
const MU_PLUGIN = 'wp-content/mu-plugins/perfspam-e2e-rtl.php';
const FIXTURE = 'wp-content/plugins/performant-spam-protection/tests/e2e/fixtures/rtl.php';

function rtl( on: boolean ): void {
	testsCli( on ? 'wp option update perfspam_e2e_rtl 1 --autoload=no >/dev/null' : 'wp option delete perfspam_e2e_rtl >/dev/null 2>&1 || true' );
}

async function shoot( page: Page, name: string ): Promise< void > {
	// The admin bar's empty middle, and nothing focused: a hover or focus ring is not the screen.
	await page.mouse.move( ( page.viewportSize()?.width ?? 1280 ) / 2, 4 );
	await page.evaluate( () => ( document.activeElement as HTMLElement | null )?.blur() );
	await page.evaluate( () => document.fonts.ready );
	const body = await page.locator( '#wpbody-content .wrap' ).first().screenshot( { animations: 'disabled' } );
	await test.info().attach( `${ name }.png`, { body, contentType: 'image/png' } );
}

test.describe( 'Org pain suite: admin screens, left-to-right and right-to-left', () => {
	let rowId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		rowId = seedLogRow( `visual seed ${ Date.now() }` );
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ FIXTURE } ${ MU_PLUGIN }` );
	} );

	test.afterEach( () => {
		rtl( false );
	} );

	test.afterAll( () => {
		rtl( false );
		testsCli( `rm -f ${ MU_PLUGIN }` );
		removeLogRow( rowId );

		// Nothing of the spec stays behind.
		expect( testsCli( 'wp option get perfspam_e2e_rtl 2>/dev/null || true' ).trim() ).toBe( '' );
		expect( testsCli( `test -e ${ MU_PLUGIN } && echo yes || echo no` ).trim() ).toBe( 'no' );
	} );

	for ( const [ tab, url ] of TABS ) {
		test( `the ${ tab } tab, left-to-right`, async ( { page } ) => {
			await openScreen( page, url );
			await expect( page.getByRole( 'heading', { name: 'Spam Protection', level: 1 } ) ).toBeVisible( { timeout: 30_000 } );
			await expect( page.locator( 'html' ) ).not.toHaveAttribute( 'dir', 'rtl' );
			await shoot( page, `${ tab }-ltr` );
		} );

		test( `the ${ tab } tab, right-to-left`, async ( { page } ) => {
			rtl( true );
			await openScreen( page, url );
			await expect( page.getByRole( 'heading', { name: 'Spam Protection', level: 1 } ) ).toBeVisible( { timeout: 30_000 } );
			await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
			// The tabs start from the right: the first tab sits right of the last.
			const tabs = page.locator( '.nav-tab-wrapper .nav-tab' );
			const first = await tabs.first().boundingBox();
			const last = await tabs.last().boundingBox();
			expect( first && last && first.x > last.x, 'the tabs run right to left' ).toBe( true );
			await shoot( page, `${ tab }-rtl` );
		} );
	}
} );
