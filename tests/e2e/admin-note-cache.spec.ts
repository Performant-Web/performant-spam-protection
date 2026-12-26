import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// The admin note stays out of a visitor's page when a page cache is on (SPEC §12.5 F10, "Must never" 3 and 4).
// On the dev stack this proves: an admin's fetch of a form page carries the note; then two logged-out
// fetches of the same URL, with LiteSpeed Cache active, keep the protection fields and no note.
// It does NOT prove a cache hit: the dev web server sends no x-litespeed-cache header, and LiteSpeed
// Cache skips logged-in users, so the admin fetch may never be stored. A real cache hit is checked by
// hand at the release gate (QUALITY §9). LiteSpeed Cache is the only page cache the dev stack installs
// (bin/dev ALONGSIDE_PLUGIN_SLUGS). Skips when LiteSpeed Cache isn't installed, as alongside.spec.ts does.
// The plugin's active state and litespeed.conf.cache are put back as they were, so later specs see the same site.

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };
const ADMIN = { storageState: process.env.STORAGE_STATE_PATH };

function installed( slug: string ): boolean {
	return wpCli( 'plugin list --field=name' ).split( /\s+/ ).includes( slug );
}

function active( slug: string ): boolean {
	return wpCli( 'plugin list --status=active --field=name' ).split( /\s+/ ).includes( slug );
}

/** The option's value, or null when the option doesn't exist. */
function optionValue( name: string ): string | null {
	const value = wpCli( `option get ${ name } 2>/dev/null` ).trim();
	return value === '' ? null : value;
}

function restoreOption( name: string, value: string | null ): void {
	if ( value === null ) {
		wpCli( `option delete ${ name }` );
		return;
	}
	wpCli( `option update ${ name } '${ value.replace( /'/g, `'\\''` ) }'` );
}

test.describe( 'Admin note with LiteSpeed page cache', () => {
	let postUrl = '';
	let postId = 0;
	let touched = false;
	let wasActive = false;
	let previousCache: string | null = null;

	test.beforeAll( async ( { requestUtils } ) => {
		if ( ! installed( 'litespeed-cache' ) ) {
			return;
		}
		touched = true;
		wasActive = active( 'litespeed-cache' );
		previousCache = optionValue( 'litespeed.conf.cache' );
		wpCli( 'plugin activate litespeed-cache' );
		wpCli( 'option update litespeed.conf.cache 1' );
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Visitor page after admin page with LiteSpeed Cache', content: 'Say something.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( postId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
		}
		if ( ! touched ) {
			return;
		}
		restoreOption( 'litespeed.conf.cache', previousCache );
		wpCli( wasActive ? 'plugin activate litespeed-cache' : 'plugin deactivate litespeed-cache' );
	} );

	test( "a visitor's page after an admin's has the form and no note (LiteSpeed Cache active)", async () => {
		test.skip( ! postId, 'LiteSpeed Cache is not installed: run bin/dev up FORM_PLUGINS=on.' );

		const admin = await playwrightRequest.newContext( ADMIN );
		const adminHtml = await ( await admin.get( postUrl ) ).text();
		await admin.dispose();
		expect( adminHtml ).toContain( 'perfspam-admin-note' );

		const visitor = await playwrightRequest.newContext( LOGGED_OUT );
		await visitor.get( postUrl );
		const response = await visitor.get( postUrl );
		const html = await response.text();
		await visitor.dispose();

		expect( html ).toContain( 'data-perfspam-form="comments"' );
		expect( html ).not.toContain( 'perfspam-admin-note' );
		// LiteSpeed marks a served cache hit. The dev web server isn't LiteSpeed, so there is no header
		// there and the assertions above are all this proves.
		if ( response.headers()[ 'x-litespeed-cache' ] ) {
			expect( response.headers()[ 'x-litespeed-cache' ] ).toBe( 'hit' );
		}
	} );
} );
