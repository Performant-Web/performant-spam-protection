import { request as playwrightRequest, type APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §10): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [ '/performant-spam/v1', '/performant-spam/v1/token', '/performant-spam/v1/log/(?P<id>\\d+)/release' ];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

// Plain permalinks work on every test site, so the routes are addressed through rest_route.
const RELEASE = ( id: number ) => `/index.php?rest_route=/performant-spam/v1/log/${ id }/release`;
const TOKEN = '/index.php?rest_route=/performant-spam/v1/token';
const SUBSCRIBER = `perfsub${ Date.now() }`;
const SUBSCRIBER_PASSWORD = 'subscriber-e2e-pass';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

/** A held submission, as a visitor's comment leaves it (SPEC §6 F3). Returns its id. */
function seedHeld(): number {
	const php =
		'echo \\Performant\\SpamProtection\\Log::insert( array( "form" => "comments", "form_ref" => "0", "reason" => "too_fast",' +
		' "fields" => array( "author" => "Seed", "comment" => "security e2e" ) ) );';
	return Number( wpCli( `eval '${ php }'` ).trim() );
}

/** The row's status, read back from the log table with WP-CLI. */
function statusOf( id: number ): string {
	const php =
		'global $wpdb; echo $wpdb->get_var( $wpdb->prepare( "SELECT status FROM " . \\Performant\\SpamProtection\\Log::table() .' +
		` " WHERE id = %d", ${ id } ) );`;
	return wpCli( `eval '${ php }'` ).trim();
}

/** A request context with no cookies: a visitor who isn't logged in. */
async function loggedOut( baseURL?: string ): Promise< APIRequestContext > {
	return playwrightRequest.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
}

/** A subscriber's own context, logged in through wp-login.php, and their valid REST nonce. */
async function subscriber( baseURL?: string ) {
	const context = await loggedOut( baseURL );
	await context.post( '/wp-login.php', {
		form: { log: SUBSCRIBER, pwd: SUBSCRIBER_PASSWORD, 'wp-submit': 'Log In', testcookie: '1' },
	} );
	const probe = ( await ( await context.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' ) ).json() ) as Probe;
	return { context, nonce: probe.nonce };
}

test.describe( 'Org pain suite: our entry points', () => {
	let held = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		wpCli( `user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.test --role=subscriber --user_pass=${ SUBSCRIBER_PASSWORD }` );
		held = seedHeld();
	} );

	test.afterAll( () => {
		wpCli( `eval '\\Performant\\SpamProtection\\Log::delete( array( ${ held } ) );'` );
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		securityProbe( 'off' );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'release refuses anonymous visitors with 401, and the row stays held', async ( { baseURL } ) => {
		const context = await loggedOut( baseURL );
		const response = await context.post( RELEASE( held ) );
		expect( response.status() ).toBe( 401 );
		expect( statusOf( held ) ).toBe( 'held' );
	} );

	test( 'release refuses a subscriber with their own valid nonce with 403, and the row stays held', async ( { baseURL } ) => {
		const { context, nonce } = await subscriber( baseURL );
		const response = await context.post( RELEASE( held ), { headers: { 'X-WP-Nonce': nonce } } );
		expect( response.status() ).toBe( 403 );
		expect( statusOf( held ) ).toBe( 'held' );
	} );

	test( 'release refuses the administrator with no nonce with 401, and the row stays held', async ( { page } ) => {
		const response = await page.request.post( RELEASE( held ) );
		expect( response.status() ).toBe( 401 );
		expect( statusOf( held ) ).toBe( 'held' );
	} );

	test( 'release refuses the administrator with a wrong nonce with 403, and the row stays held', async ( { page } ) => {
		const response = await page.request.post( RELEASE( held ), { headers: { 'X-WP-Nonce': 'not-a-valid-nonce' } } );
		expect( response.status() ).toBe( 403 );
		expect( statusOf( held ) ).toBe( 'held' );
	} );

	test( 'token issues a token to an anonymous POST for a registered form, uncached', async ( { baseURL } ) => {
		const context = await loggedOut( baseURL );
		const response = await context.post( TOKEN, { form: { form: 'comments' } } );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'cache-control' ] ).toBe( 'no-store' );
	} );

	test( 'token refuses an unregistered form with 400 perfspam_unknown_form', async ( { baseURL } ) => {
		const context = await loggedOut( baseURL );
		const response = await context.post( TOKEN, { form: { form: 'nope' } } );
		expect( response.status() ).toBe( 400 );
		expect( ( await response.json() ).code ).toBe( 'perfspam_unknown_form' );
	} );
} );
