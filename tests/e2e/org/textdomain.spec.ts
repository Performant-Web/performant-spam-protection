import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, siteLanguage } from '../utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, textdomain (QUALITY §3, #67, from Activity Log's): in German, the admin, our screen
// and a front-end page with the comment form log no "translation loading … triggered too early"
// notice for our domain: we translate nothing before `init`. WordPress loads a domain just in time
// only when a translation file exists, so the spec brings a test-only one
// (tests/e2e/fixtures/performant-spam-protection-de_DE.l10n.php); our screen's heading in German shows
// it was used. The visitor focuses the comment form, so the token request and the honeypot's label
// run in German too. Untranslatable strings are PHPCS's i18n sniffs' job.
const DOMAIN = 'performant-spam-protection';

test.describe( 'Org pain suite: text domain', () => {
	let postId: number;
	let postUrl: string;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Textdomain e2e', content: 'Sag etwas.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;
		siteLanguage( 'de_DE' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		siteLanguage( 'en_US' );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
	} );

	test( 'no early text-domain loading of ours in a non-English locale', async ( { browser, page } ) => {
		clearDebugLog();

		await page.goto( '/wp-admin/index.php' );
		await page.goto( OUR_SCREEN as string );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Spam-Schutz' } ), 'our strings are translated' ).toBeVisible( { timeout: 30_000 } );

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitorPage = await visitor.newPage();
		await visitorPage.goto( postUrl );
		await expect( visitorPage.locator( '.perfspam-field input' ), 'the honeypot is on the form' ).toBeAttached();
		const token = visitorPage.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await visitorPage.locator( '#comment' ).click();
		expect( ( await token ).status(), 'the token request answers' ).toBe( 200 );
		await visitor.close();

		const early = readDebugLog()
			.split( '\n' )
			.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( `<code>${ DOMAIN }</code>` ) );
		expect( early, 'translations of ours loaded before init' ).toEqual( [] );
	} );
} );
