import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// The cache test (SPEC §9, "Must never" 3): a form page's HTML stored once and served to a real visitor a
// week later still works, because the token is fetched at first use and nothing in the HTML expires.

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };
const WEEK_MS = 7 * 24 * 60 * 60 * 1000;

/** The number of log rows whose fields contain the text. */
function logTotal( text: string ): number {
	const php = `echo (int) \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["total"];`;
	return Number( wpCli( `eval '${ php }'` ) || '0' );
}

test.describe( 'Cached form page', () => {
	let postUrl: string;
	let postId: number;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Cache e2e', content: 'Say something.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'the same stored HTML, submitted a week later by a real visitor, passes', async ( { browser } ) => {
		// The page's HTML, fetched once and kept: this is what a page cache serves.
		const fetcher = await browser.newContext( LOGGED_OUT );
		const stored = await ( await fetcher.request.get( postUrl ) ).text();
		await fetcher.close();
		expect( stored ).toContain( 'data-perfspam-form="comments"' );

		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: { 'X-Perfspam-Min-Seconds': '0' } } );
		const page = await context.newPage();
		await page.route( postUrl, ( route ) => route.fulfill( { status: 200, contentType: 'text/html; charset=UTF-8', body: stored } ) );
		await page.clock.install();
		await page.goto( postUrl );
		await page.clock.setFixedTime( Date.now() + WEEK_MS );

		const text = `Cached visitor comment ${ postId } ${ test.info().testId }`;
		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( '#comment' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( '#comment' ).pressSequentially( text );
		await page.locator( '#author' ).fill( 'Ada Visitor' );
		await page.locator( '#email' ).fill( 'ada@example.com' );
		await page.locator( '#submit' ).click();

		await expect( page.getByText( 'Your comment is awaiting moderation' ) ).toBeVisible();
		expect( logTotal( text ) ).toBe( 0 );
		expect( wpCli( `comment list --post_id=${ postId } --status=hold --format=count` ).trim() ).toBe( '1' );
		await context.close();
	} );
} );
