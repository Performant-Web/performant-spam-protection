import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { mailCalls, mailLogger, runDueCron, wpCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, DECISIONS rows 113 and 116 "The only alerts are ones you switch
// on", #67, from Activity Log's): activating the plugin, the main flow, a robot comment that is
// blocked and logged, a save on the Settings tab, Delete on that log row and the due cron events
// (Prune) make no wp_mail() call. Not spam is left out: SPEC F4 names its mail, the form's own. The
// test-only mu-plugin tests/e2e/fixtures/mail-logger.php short-circuits every wp_mail() on
// pre_wp_mail, so nothing is sent, and notes each call with its call stack. None of these flows
// makes core send mail either, so the whole log must stay empty: a mail core sends because of us is
// caught too.
const OURS = 'plugins/performant-spam-protection/';
const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

/** The ids of the log rows whose fields contain the text. */
function logRowIds( text: string ): number[] {
	const php = `echo wp_json_encode( wp_list_pluck( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"], "id" ) );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	let postId: number;
	let postUrl: string;

	test.beforeAll( async ( { requestUtils } ) => {
		wpCli( 'option delete perfspam_settings' );
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'No email e2e', content: 'Say something.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
		mailLogger( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		mailLogger( 'off' );
		wpCli( 'option delete perfspam_settings' );
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
		await requestUtils.deleteAllPages();
	} );

	test( 'activation, the main flow, a blocked comment, a settings save, Delete and cron send no email', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		// A robot comment, as comments.spec.ts: the hidden field filled and no token.
		const visitor = await browser.newContext( LOGGED_OUT );
		const visitorPage = await visitor.newPage();
		await visitorPage.goto( postUrl );
		const honeypot = await visitorPage.locator( '.perfspam-field input' ).getAttribute( 'name' );
		expect( honeypot ).toBeTruthy();
		await visitor.close();

		const text = `noemail${ Date.now() }`;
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
		expect( response.status(), 'the robot comment is blocked' ).toBe( 403 );
		await robot.dispose();
		expect( logRowIds( text ), 'the robot comment is logged' ).toHaveLength( 1 );

		await page.goto( `${ OUR_SCREEN }&tab=settings` );
		await page.getByLabel( 'Never check these email addresses' ).fill( 'friend@example.com' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await page.goto( `${ OUR_SCREEN }&s=${ text }` );
		const row = page.locator( '#the-list tr' ).filter( { hasText: text } );
		await row.hover();
		await row.getByRole( 'link', { name: 'Delete' } ).click();
		await expect( page.getByText( '1 submission deleted.' ) ).toBeVisible();
		expect( logRowIds( text ), 'the row is out of Held' ).toEqual( [] );

		runDueCron();
		wpCli( 'cron event run perfspam_prune' );

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, recipients: call.recipients } ) ) );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls made from our files' ).toEqual( [] );
		expect( calls, 'wp_mail() calls during flows where core sends none either' ).toEqual( [] );
	} );
} );
