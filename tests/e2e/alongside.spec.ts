import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// Alongside LiteSpeed Cache and Elementor (SPEC §9): a real visitor passes and a robot is blocked
// with each active. Both plugins are installed inactive by bin/dev (FORM_PLUGINS=on); each test
// activates what it needs and deactivates it after. Skips when a plugin isn't installed.

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

type Row = { form: string; reason: string; fields: Record< string, unknown > };

/** The log rows whose fields contain the text, newest first. */
function logRows( text: string ): Row[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

function installed( slug: string ): boolean {
	return wpCli( 'plugin list --field=name' ).split( /\s+/ ).includes( slug );
}

test.describe( 'LiteSpeed Cache active', () => {
	let postUrl = '';
	let postId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		if ( ! installed( 'litespeed-cache' ) ) {
			return;
		}
		wpCli( 'plugin activate litespeed-cache' );
		wpCli( 'option update litespeed.conf.cache 1' );
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'LiteSpeed e2e', content: 'Say something.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( postId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
		}
		if ( installed( 'litespeed-cache' ) ) {
			wpCli( 'plugin deactivate litespeed-cache' );
		}
	} );

	test( 'a cached page still lets a visitor through and blocks a robot', async ( { browser } ) => {
		test.skip( ! postId, 'LiteSpeed Cache is not installed: run bin/dev up FORM_PLUGINS=on.' );
		const fetcher = await playwrightRequest.newContext( LOGGED_OUT );
		const first = await fetcher.get( postUrl );
		const second = await fetcher.get( postUrl );
		const html = await second.text();
		if ( second.headers()[ 'x-litespeed-cache' ] ) {
			expect( second.headers()[ 'x-litespeed-cache' ] ).toBe( 'hit' );
		} else {
			// The dev web server isn't LiteSpeed, so no header: the page must at least not change between fetches.
			// Other plugins' own per-request values are the only thing allowed to differ: asset version stamps
			// (bbPress uses the clock) and Akismet's ak_js field (a random number on every render, Akismet in the dev stack since #95).
			const stable = ( h: string ) =>
				h
					.replace( /ver=\d{9,}/g, 'ver=x' )
					.replace( /\d+ (second|minute|hour)s? ago/g, 'ago' )
					.replace( /(name="ak_js" value=")\d+/g, '$1x' );
			expect( stable( html ) ).toBe( stable( await first.text() ) );
		}
		expect( html ).toContain( 'data-perfspam-form="comments"' );
		expect( html ).toMatch( /<script[^>]+perfspam/ );
		const token = await fetcher.post( '/?rest_route=/performant-spam/v1/token', { form: { form: 'comments' } } );
		expect( token.status() ).toBe( 200 );
		expect( token.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		await fetcher.dispose();

		// A real visitor: focus, type, wait over the 3-second minimum (a real wait: the server times from the token), send.
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( postUrl );
		const text = `LiteSpeed visitor ${ postId } ${ test.info().testId }`;
		const tokenResponse = page.waitForResponse( ( r ) => r.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( '#comment' ).click();
		expect( ( await tokenResponse ).status() ).toBe( 200 );
		await page.locator( '#comment' ).pressSequentially( text );
		await page.locator( '#author' ).fill( 'Ada Visitor' );
		await page.locator( '#email' ).fill( 'ada@example.com' );
		// The server times from the token's issue, so this wait is real.
		await page.waitForTimeout( 3500 );
		await page.locator( '#submit' ).click();
		await expect( page.getByText( 'Your comment is awaiting moderation' ) ).toBeVisible();
		expect( logRows( text ) ).toEqual( [] );
		const honeypot = await page.locator( '.perfspam-field input' ).getAttribute( 'name' );
		await context.close();

		// A robot: no script, the hidden field filled.
		const robotText = `LiteSpeed robot ${ postId } ${ test.info().testId }`;
		const robot = await playwrightRequest.newContext( { baseURL: new URL( postUrl ).origin, ...LOGGED_OUT } );
		const response = await robot.post( '/wp-comments-post.php', {
			form: {
				comment_post_ID: String( postId ),
				comment_parent: '0',
				author: 'Robot',
				email: 'robot@example.com',
				comment: robotText,
				[ honeypot ?? 'perfspam_website' ]: 'http://spam.example',
				perfspam_token: '',
			},
			maxRedirects: 0,
		} );
		expect( response.status() ).toBe( 403 );
		await robot.dispose();
		const rows = logRows( robotText );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
	} );
} );

test.describe( 'Elementor active', () => {
	let formId = 0;
	let pageId = 0;
	let pageUrl = '';

	test.beforeAll( async ( { requestUtils } ) => {
		if ( ! installed( 'elementor' ) || ! installed( 'contact-form-7' ) ) {
			return;
		}
		wpCli( 'plugin activate contact-form-7 elementor' );
		const php =
			' $f = WPCF7_ContactForm::get_template( array( "title" => "Elementor e2e" ) );' +
			' $f->set_properties( array( "additional_settings" => "skip_mail: on" ) ); $f->save(); echo $f->id();';
		formId = Number( wpCli( `eval '${ php }'` ).trim() ) || 0;
		const data = JSON.stringify( [
			{
				id: 'a1b2c3d',
				elType: 'container',
				settings: {},
				elements: [
					{
						id: 'e4f5a6b',
						elType: 'widget',
						widgetType: 'shortcode',
						settings: { shortcode: `[contact-form-7 id="${ formId }"]` },
						elements: [],
					},
				],
			},
		] );
		const page = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Elementor e2e', content: 'Built with Elementor.', status: 'publish' },
		} );
		pageId = page.id;
		pageUrl = page.link;
		wpCli( `post meta update ${ pageId } _elementor_edit_mode builder` );
		wpCli( `post meta update ${ pageId } _elementor_template_type wp-page` );
		// Through PHP and base64, so the JSON survives the shell untouched.
		const b64 = Buffer.from( data ).toString( 'base64' );
		wpCli( `eval 'update_post_meta( ${ pageId }, "_elementor_data", wp_slash( base64_decode( "${ b64 }" ) ) ); update_post_meta( ${ pageId }, "_elementor_version", "3.0.0" );'` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( pageId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		}
		if ( formId ) {
			wpCli( `post delete ${ formId } --force` );
		}
		if ( installed( 'elementor' ) ) {
			wpCli( 'plugin deactivate elementor' );
		}
	} );

	test( 'a Contact Form 7 shortcode widget passes a visitor and blocks a robot', async ( { browser } ) => {
		test.skip( ! formId, 'Elementor or Contact Form 7 is not installed: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( pageUrl );
		const text = `Elementor visitor ${ formId } ${ test.info().testId }`;
		const tokenResponse = page.waitForResponse( ( r ) => r.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( 'input[name="your-name"]' ).click();
		expect( ( await tokenResponse ).status() ).toBe( 200 );
		await page.locator( 'input[name="your-name"]' ).pressSequentially( 'Ada Visitor' );
		await page.locator( 'input[name="your-email"]' ).fill( 'ada@example.com' );
		await page.locator( 'input[name="your-subject"]' ).fill( 'Hello' );
		await page.locator( 'textarea[name="your-message"]' ).fill( text );
		// The server times from the token's issue, so this wait is real.
		await page.waitForTimeout( 3500 );
		await page.locator( 'input[type="submit"]' ).click();
		await expect( page.locator( '.wpcf7-response-output' ) ).toHaveText( 'Thank you for your message. It has been sent.' );
		expect( logRows( text ) ).toEqual( [] );
		await context.close();

		// A robot: posts to the form's endpoint without the page's script, so with no token.
		const robotText = `Elementor robot ${ formId } ${ test.info().testId }`;
		const robot = await playwrightRequest.newContext( { baseURL: new URL( pageUrl ).origin, ...LOGGED_OUT } );
		const response = await robot.post( `/?rest_route=/contact-form-7/v1/contact-forms/${ formId }/feedback`, {
			multipart: {
				_wpcf7: String( formId ),
				_wpcf7_unit_tag: `wpcf7-f${ formId }-o1`,
				'your-name': 'Robot',
				'your-email': 'robot@example.com',
				'your-subject': 'Buy',
				'your-message': robotText,
			},
		} );
		expect( ( await response.json() ).status ).toBe( 'spam' );
		await robot.dispose();
		const rows = logRows( robotText );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].reason ).toBe( 'no_token' );
	} );
} );
