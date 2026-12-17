import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// The Settings tab's main flow (SPEC §6 F5): open Settings → Spam Protection → Settings, add an
// email to the allow-list, save, and see WordPress's notice and the email still in the box.

const SCREEN = '/wp-admin/options-general.php?page=performant-spam-protection';

test.describe( 'Settings tab', () => {
	test.afterAll( () => {
		wpCli( 'option delete perfspam_settings' );
		wpCli( 'option delete perfspam_forms_off' );
	} );

	test( 'saves an allow-listed email', async ( { page } ) => {
		await page.goto( SCREEN );
		// The first admin page after a fresh stack can be slow; give it longer than one assertion.
		await expect( page.getByRole( 'heading', { name: 'Spam Protection', level: 1 } ) ).toBeVisible( { timeout: 30_000 } );
		await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Settings', exact: true } ).click();
		await expect( page ).toHaveURL( /tab=settings/ );

		const emails = page.getByLabel( 'Never check these email addresses' );
		await emails.fill( 'Friend@Example.com' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();

		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await expect( page.getByLabel( 'Never check these email addresses' ) ).toHaveValue( 'friend@example.com' );
	} );

	test( 'switches the comment form\'s protection off', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=settings` );
		await expect( page.getByRole( 'heading', { name: 'Spam Protection', level: 1 } ) ).toBeVisible( { timeout: 30_000 } );

		const comments = page.getByRole( 'group', { name: 'Protect these forms' } ).getByLabel( 'Comments', { exact: true } );
		await expect( comments ).toBeChecked();
		await comments.uncheck();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await page.reload();
		await expect( page.getByRole( 'group', { name: 'Protect these forms' } ).getByLabel( 'Comments', { exact: true } ) ).not.toBeChecked();
		await expect( page.getByRole( 'group', { name: 'Protect these forms' } ).getByLabel( 'Registration', { exact: true } ) ).toBeChecked();
	} );
} );
