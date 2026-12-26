import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// The admin note (SPEC §12.2 F10): an admin sees the line under the comment form, a visitor does not.

test.describe( 'Admin note', () => {
	let postUrl: string;
	let postId: number;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Admin note e2e', content: 'Hello.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'an admin sees the note and its link opens the settings', async ( { page } ) => {
		await page.goto( postUrl );
		const note = page.locator( 'form#commentform .perfspam-admin-note' );
		await expect( note ).toContainText( 'Spam Protection is active on this form.' );
		await note.getByRole( 'link' ).click();
		await expect( page ).toHaveURL( /page=performant-spam-protection/ );
		// The admin title is server-rendered; the h1 waits on the React app's first load, which is not what this test is about.
		await expect( page ).toHaveTitle( /Spam Protection/ );
	} );

	test( 'the honeypot is never focused by Tab', async ( { page } ) => {
		await page.goto( postUrl );
		await page.locator( '#comment' ).focus();
		await page.keyboard.press( 'Tab' );
		const name = await page.evaluate( () => ( document.activeElement as HTMLInputElement )?.name );
		expect( name ).not.toMatch( /perfspam|website_url|honeypot/i );
	} );

	test( 'a visitor gets no note', async ( { browser } ) => {
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		const response = await page.goto( postUrl );
		expect( await response!.text() ).not.toContain( 'perfspam-admin-note' );
		await expect( page.locator( 'form#commentform' ) ).toBeVisible();
		await context.close();
	} );
} );
