import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { expectAccessible } from '../utils/axe';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';
import { openScreen, removeLogRow, seedLogRow } from '../utils/seed';

// Org pain suite, accessibility (QUALITY §3, SPEC §9, #68, from Activity Log's): axe-core on each tab
// of Settings → Spam Protection, with a row in the log, failing on any violation of impact serious or
// critical. Moderate and minor ones are attached to the test's report, not failed on.
//
// Only our part of the page is checked: #wpbody-content, without WordPress core's chrome around it
// (admin bar, admin menu, footer), which isn't ours to fix.
const SCREEN = OUR_SCREEN as string;
const WRAPPER = [ '#wpbody-content' ];
const TEXT = `a11y seed ${ Date.now() }`;

test.describe( 'Org pain suite: accessibility', () => {
	let rowId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		rowId = seedLogRow( TEXT );
	} );

	test.afterAll( () => {
		removeLogRow( rowId );
	} );

	test( 'the Log tab', async ( { page } ) => {
		await openScreen( page, SCREEN );
		await expect( page.getByRole( 'heading', { name: 'Spam Protection', level: 1 } ) ).toBeVisible( { timeout: 30_000 } );
		await expect( page.locator( '#the-list tr' ).filter( { hasText: TEXT } ) ).toHaveCount( 1 );
		await expectAccessible( page, 'log', WRAPPER );
	} );

	test( 'the Settings tab', async ( { page } ) => {
		await openScreen( page, `${ SCREEN }&tab=settings` );
		await expect( page.getByRole( 'button', { name: 'Save Changes' } ) ).toBeVisible( { timeout: 30_000 } );
		await expectAccessible( page, 'settings', WRAPPER );
	} );

	test( 'the Status tab', async ( { page } ) => {
		await openScreen( page, `${ SCREEN }&tab=status` );
		await expect( page.locator( '.nav-tab-active' ) ).toHaveText( 'Status', { timeout: 30_000 } );
		await expect( page.locator( '#perfspam-diagnostics' ) ).toBeVisible();
		await expectAccessible( page, 'status', WRAPPER );
	} );
} );
