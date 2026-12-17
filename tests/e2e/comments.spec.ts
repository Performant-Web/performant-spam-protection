import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// The comment form's main flow (SPEC §6 F1, F2): a real visitor gets their comment through, held for
// moderation as usual; a robot posting the form with no token and the hidden field filled gets a 403,
// and the log keeps the comment with its reason.

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

/** The log rows whose fields contain the text, newest first (form, reason and fields only). */
function logRows( text: string ): { form: string; reason: string; fields: Record< string, unknown > }[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

test.describe( 'Comments', () => {
	let postUrl: string;
	let postId: number;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Comments e2e', content: 'Say something.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'a visitor who types, waits and sends gets their comment, held for moderation', async ( { browser } ) => {
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		const text = `Visitor comment ${ Date.now() }`;
		await page.goto( postUrl );

		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( '#comment' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( '#comment' ).pressSequentially( text );
		await page.locator( '#author' ).fill( 'Ada Visitor' );
		await page.locator( '#email' ).fill( 'ada@example.com' );
		await page.waitForTimeout( 4000 );
		await page.locator( '#submit' ).click();

		await expect( page.getByText( 'Your comment is awaiting moderation' ) ).toBeVisible();
		expect( logRows( text ) ).toEqual( [] );
		await context.close();
	} );

	test( 'a robot posting with no token and the hidden field filled gets 403, and the log has it', async ( { browser } ) => {
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( postUrl );
		const honeypot = await page.locator( '.perfspam-field input' ).getAttribute( 'name' );
		expect( honeypot ).toBeTruthy();
		await context.close();

		const text = `Robot comment ${ Date.now() }`;
		const robot = await playwrightRequest.newContext( { baseURL: new URL( postUrl ).origin, ...LOGGED_OUT } );
		const response = await robot.post( '/wp-comments-post.php', {
			form: {
				comment_post_ID: String( postId ),
				comment_parent: '0',
				author: 'Robot',
				email: 'robot@example.com',
				comment: text,
				[ honeypot as string ]: 'http://spam.example',
				perfspam_token: '',
			},
			maxRedirects: 0,
		} );
		expect( response.status() ).toBe( 403 );
		expect( await response.text() ).toContain( 'Your comment could not be sent' );
		await robot.dispose();

		const rows = logRows( text );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].form ).toBe( 'comments' );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
		expect( rows[ 0 ].fields.comment ).toBe( text );
	} );
} );
