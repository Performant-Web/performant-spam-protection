import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// bbPress's main flow (SPEC §6 F1, F2): a logged-in subscriber (bbPress lets only logged-in users post
// by default) replies to a topic and the reply appears; a robot sending the same form with the hidden
// field filled is refused with bbPress's error, and the log keeps the reply with its reason. Skips when
// bbPress isn't active on the tests site (bin/dev up FORM_PLUGINS=on).

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };
const USER = 'perfspam-bbp-e2e';
const PASSWORD = 'perfspam-bbp-e2e-password';

/** The log rows whose fields contain the text, newest first (form, reason and fields only). */
function logRows( text: string ): { form: string; reason: string; fields: Record< string, unknown > }[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

// A forum with one topic; bbPress's 10-second flood limit off, so the two tests can post in a row.
const CREATE_TOPIC =
	'if ( ! function_exists( "bbpress" ) ) { echo 0; return; }' +
	' update_option( "_bbp_throttle_time", 0 );' +
	' $f = bbp_insert_forum( array( "post_title" => "Forum e2e" ) );' +
	' $t = bbp_insert_topic( array( "post_parent" => $f, "post_title" => "Topic e2e", "post_content" => "Say something." ), array( "forum_id" => $f ) );' +
	' echo $f . " " . $t . " " . bbp_get_topic_permalink( $t );';

test.describe( 'bbPress', () => {
	let forumId = 0;
	let topicId = 0;
	let topicUrl = '';

	test.beforeAll( () => {
		const [ forum, topic, url ] = wpCli( `eval '${ CREATE_TOPIC }'` ).trim().split( ' ' );
		forumId = Number( forum ) || 0;
		topicId = Number( topic ) || 0;
		topicUrl = url || '';
		if ( topicId ) {
			wpCli( `user create ${ USER } ${ USER }@example.com --role=subscriber --user_pass=${ PASSWORD }` );
		}
	} );

	test.afterAll( () => {
		if ( topicId ) {
			wpCli( `eval 'wp_delete_post( ${ topicId }, true ); wp_delete_post( ${ forumId }, true ); delete_option( "_bbp_throttle_time" );'` );
			wpCli( `user delete ${ USER } --yes` );
		}
	} );

	/** A browser logged in as the subscriber, on the topic. */
	async function asSubscriber( browser: import('@playwright/test').Browser, headers: Record< string, string > = {} ) {
		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: headers } );
		const page = await context.newPage();
		// Straight back to the topic: the wp-admin landing page's load event once hung (bin/check, 2026-12-17).
		const login = new URL( '/wp-login.php', topicUrl );
		login.searchParams.set( 'redirect_to', topicUrl );
		await page.goto( login.href );
		await page.locator( '#user_login' ).fill( USER );
		await page.locator( '#user_pass' ).fill( PASSWORD );
		await Promise.all( [
			page.waitForURL( ( url ) => ! url.pathname.endsWith( 'wp-login.php' ), { waitUntil: 'domcontentloaded' } ),
			page.locator( '#wp-submit' ).click(),
		] );
		await expect( page.locator( '#bbp_reply_content' ) ).toBeVisible();
		return { context, page };
	}

	test( 'a subscriber who types and sends sees the reply in the topic, and nothing is logged', async ( { browser } ) => {
		test.skip( ! topicId, 'bbPress is not active: run bin/dev up FORM_PLUGINS=on.' );
		const { context, page } = await asSubscriber( browser, { 'X-Perfspam-Min-Seconds': '0' } );
		const text = `Subscriber reply ${ topicId } ${ test.info().testId }`;

		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( '#bbp_reply_content' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( '#bbp_reply_content' ).pressSequentially( text );
		await page.locator( '#bbp_reply_submit' ).click();

		await expect( page.locator( '.bbp-reply-content' ).getByText( text ) ).toBeVisible();
		expect( logRows( text ) ).toEqual( [] );
		await context.close();
	} );

	test( 'a robot sending the form with the hidden field filled is refused, and the log has it', async ( { browser, page: admin } ) => {
		test.skip( ! topicId, 'bbPress is not active: run bin/dev up FORM_PLUGINS=on.' );
		const { context, page } = await asSubscriber( browser );
		const text = `Robot reply ${ topicId } ${ test.info().testId }`;

		// A robot fills every field it finds, the hidden one too, and sends at once, without the script.
		await page.locator( '.perfspam-field input' ).evaluate( ( input: HTMLInputElement ) => {
			input.value = 'http://spam.example';
		} );
		await page.locator( '#bbp_reply_content' ).fill( text );
		await page.locator( '#bbp_reply_submit' ).click();

		await expect( page.locator( '.bbp-template-notice.error' ) ).toContainText( 'Your post could not be sent. Please try again.' );
		await context.close();

		const rows = logRows( text );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].form ).toBe( 'bbp_reply' );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
		expect( rows[ 0 ].fields.content ).toBe( text );

		// The log screen as the admin sees it. One reload allowed: the first admin load on a cold
		// stack was once refused a connection (bin/check, 2026-12-17).
		const row = admin.locator( '#the-list tr' ).filter( { hasText: text } );
		await expect( async () => {
			await admin.goto( `/wp-admin/options-general.php?page=performant-spam-protection&s=${ encodeURIComponent( text ) }` );
			await expect( row ).toContainText( 'Filled the hidden field', { timeout: 3000 } );
		} ).toPass( { intervals: [ 1000 ], timeout: 15000 } );
		await expect( row ).toContainText( 'bbPress replies' );
	} );
} );
