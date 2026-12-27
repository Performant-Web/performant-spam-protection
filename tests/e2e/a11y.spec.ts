import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { wpCli } from './utils/debug-log';
import { expectAccessible } from './utils/axe';

// The protected form's accessibility (SPEC §5 Must never 5, §9, #68): a keyboard user tabbing from the
// first field until focus leaves the form never lands on the honeypot, and axe finds no serious or
// critical violation inside the form. Both after the visitor has focused and typed, so the token has
// been fetched and the page's script has done everything it does. The honeypot is rendered after the
// submit button on the comment form, so the walk goes past the button, not only up to it.
// As the administrator, the admin note (F10) is on the form too, and the same checks run with it.
// The Contact Form 7 test skips when Contact Form 7 isn't active (bin/dev up FORM_PLUGINS=on).

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };
// Far more Tabs than either form has fields: a walk that never leaves the form fails instead of looping.
const MAX_TABS = 30;

/** Focus the first field and type, so the token request has answered. */
async function focusAndType( page: Page, field: string ): Promise< void > {
	const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
	await page.locator( field ).click();
	expect( ( await token ).status() ).toBe( 200 );
	await page.locator( field ).pressSequentially( 'Hello' );
}

/**
 * Press Tab from the focused field until focus leaves the form. Returns what was focused on the way,
 * and fails as soon as the honeypot's input is focused.
 */
async function tabThrough( page: Page, form: string ): Promise< string[] > {
	const visited: string[] = [];
	for ( let i = 0; i < MAX_TABS; i++ ) {
		await page.keyboard.press( 'Tab' );
		const focus = await page.evaluate( ( selector ) => {
			const el = document.activeElement as HTMLElement | null;
			return {
				inForm: !! el?.closest( selector ),
				honeypot: !! el?.closest( '.perfspam-field' ),
				name: el ? `${ el.tagName.toLowerCase() }${ el.id ? '#' + el.id : '' }[type=${ el.getAttribute( 'type' ) ?? '' }]` : '',
			};
		}, form );
		expect( focus.honeypot, `Tab ${ i + 1 } focused the honeypot (${ focus.name })` ).toBe( false );
		if ( ! focus.inForm ) {
			return visited;
		}
		visited.push( focus.name );
	}
	throw new Error( `focus did not leave ${ form } after ${ MAX_TABS } Tabs: ${ visited.join( ', ' ) }` );
}

test.describe( 'The protected form, accessibility', () => {
	let postId = 0;
	let postUrl = '';
	let formId = 0;
	let pageId = 0;
	let pageUrl = '';

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Accessibility e2e', content: 'Say something.', status: 'publish', comment_status: 'open' },
		} );
		postId = post.id;
		postUrl = post.link;

		const php =
			'if ( ! class_exists( "WPCF7_ContactForm" ) ) { echo 0; return; }' +
			' $f = WPCF7_ContactForm::get_template( array( "title" => "Accessibility e2e" ) ); $f->save(); echo $f->id();';
		formId = Number( wpCli( `eval '${ php }'` ).trim() ) || 0;
		if ( formId ) {
			const page = await requestUtils.rest< { id: number; link: string } >( {
				method: 'POST',
				path: '/wp/v2/pages',
				data: { title: 'Accessibility e2e', content: `[contact-form-7 id="${ formId }"]`, status: 'publish' },
			} );
			pageId = page.id;
			pageUrl = page.link;
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ postId }`, params: { force: true } } );
		if ( pageId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		}
		if ( formId ) {
			wpCli( `post delete ${ formId } --force` );
		}
	} );

	test( 'the comment form: Tab never focuses the honeypot, and axe finds nothing serious', async ( { browser } ) => {
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( postUrl );
		await expect( page.locator( '#commentform .perfspam-field input' ), 'the honeypot is on the form' ).toBeAttached();
		await focusAndType( page, '#comment' );

		const visited = await tabThrough( page, '#commentform' );
		expect( visited, 'the walk reached the submit button' ).toContain( 'input#submit[type=submit]' );

		await expectAccessible( page, 'comment-form', [ '#commentform' ] );
		await context.close();
	} );

	// SPEC §12.7 "keyboard and axe on the form with the note": the default page is logged in as the administrator.
	test( 'the comment form with the admin note: Tab never focuses the honeypot, and axe finds nothing serious', async ( { page } ) => {
		await page.goto( postUrl );
		await expect( page.locator( '#commentform .perfspam-admin-note' ), 'the admin note is on the form' ).toBeVisible();
		await expect( page.locator( '#commentform .perfspam-field input' ), 'the honeypot is on the form' ).toBeAttached();
		await focusAndType( page, '#comment' );

		const visited = await tabThrough( page, '#commentform' );
		expect( visited, 'the walk reached the submit button' ).toContain( 'input#submit[type=submit]' );

		await expectAccessible( page, 'comment-form-admin-note', [ '#commentform' ] );
	} );

	test( 'a Contact Form 7 form: Tab never focuses the honeypot, and axe finds nothing serious', async ( { browser } ) => {
		test.skip( ! formId, 'Contact Form 7 is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( pageUrl );
		await expect( page.locator( 'form.wpcf7-form .perfspam-field input' ), 'the honeypot is on the form' ).toBeAttached();
		await focusAndType( page, 'input[name="your-name"]' );

		const visited = await tabThrough( page, 'form.wpcf7-form' );
		expect( visited.some( ( name ) => name.endsWith( '[type=submit]' ) ), `the walk reached the submit button: ${ visited.join( ', ' ) }` ).toBe( true );

		await expectAccessible( page, 'contact-form-7', [ 'form.wpcf7-form' ] );
		await context.close();
	} );
} );
