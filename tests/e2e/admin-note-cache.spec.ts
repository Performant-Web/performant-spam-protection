import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// The admin note never reaches a visitor through a page cache (SPEC §12.5 F10, "Must never" 3 and 4).
// An admin's fetch of a form page carries the note; a logged-out fetch of the same URL, with LiteSpeed
// Cache's page cache on, must keep the protection fields and no note. LiteSpeed Cache is the only page
// cache the dev stack installs (bin/dev ALONGSIDE_PLUGIN_SLUGS), and the org pain suite names none, so no
// second cache is covered here. Skips when LiteSpeed Cache isn't installed, as alongside.spec.ts does.

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };
const ADMIN = { storageState: process.env.STORAGE_STATE_PATH };

function installed( slug: string ): boolean {
	return wpCli( 'plugin list --field=name' ).split( /\s+/ ).includes( slug );
}

test.describe( 'Admin note with LiteSpeed page cache', () => {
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
			data: { title: 'Admin note cache e2e', content: 'Say something.', status: 'publish', comment_status: 'open' },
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

	test( 'an admin sees the note, a cached page still shows a visitor the form and no note', async () => {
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
