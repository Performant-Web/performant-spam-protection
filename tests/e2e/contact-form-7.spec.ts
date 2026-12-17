import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// Contact Form 7's main flow (SPEC §6 F1, F2): a real visitor sends the form through Contact Form 7's
// own JavaScript submit and sees its success message; a robot posting the form with the hidden field
// filled is refused as spam, and the log keeps the message with its reason. Skips when Contact Form 7
// isn't active on the tests site (bin/dev up FORM_PLUGINS=on).

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

/** The log rows whose fields contain the text, newest first (form, reason and fields only). */
function logRows( text: string ): { form: string; reason: string; fields: Record< string, unknown > }[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

test.describe( 'Contact Form 7', () => {
	let formId = 0;
	let pageId = 0;
	let pageUrl = '';

	test.beforeAll( async ( { requestUtils } ) => {
		// The test site sends no mail, so the form skips it (Contact Form 7's skip_mail setting):
		// its result is still mail_sent and its success message. Mail itself is covered in PHPUnit.
		const php =
			'if ( ! class_exists( "WPCF7_ContactForm" ) ) { echo 0; return; }' +
			' $f = WPCF7_ContactForm::get_template( array( "title" => "Contact e2e" ) );' +
			' $f->set_properties( array( "additional_settings" => "skip_mail: on" ) ); $f->save(); echo $f->id();';
		formId = Number( wpCli( `eval '${ php }'` ).trim() ) || 0;
		if ( ! formId ) {
			return;
		}
		const page = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Contact e2e', content: `[contact-form-7 id="${ formId }"]`, status: 'publish' },
		} );
		pageId = page.id;
		pageUrl = page.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( pageId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		}
		if ( formId ) {
			wpCli( `post delete ${ formId } --force` );
		}
	} );

	test( 'a visitor who types and sends sees the success message, and nothing is logged', async ( { browser } ) => {
		test.skip( ! formId, 'Contact Form 7 is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: { 'X-Perfspam-Min-Seconds': '0' } } );
		const page = await context.newPage();
		const text = `Visitor message ${ formId } ${ test.info().testId }`;
		await page.goto( pageUrl );

		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( 'input[name="your-name"]' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( 'input[name="your-name"]' ).pressSequentially( 'Ada Visitor' );
		await page.locator( 'input[name="your-email"]' ).fill( 'ada@example.com' );
		await page.locator( 'input[name="your-subject"]' ).fill( 'Hello' );
		await page.locator( 'textarea[name="your-message"]' ).fill( text );
		await page.locator( 'input[type="submit"]' ).click();

		await expect( page.locator( '.wpcf7-response-output' ) ).toHaveText( 'Thank you for your message. It has been sent.' );
		expect( logRows( text ) ).toEqual( [] );
		await context.close();
	} );

	test( 'a robot posting with the hidden field filled is refused, and the log has it', async ( { browser } ) => {
		test.skip( ! formId, 'Contact Form 7 is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( pageUrl );
		const honeypot = await page.locator( '.perfspam-field input' ).getAttribute( 'name' );
		expect( honeypot ).toBeTruthy();
		await context.close();

		const text = `Robot message ${ formId } ${ test.info().testId }`;
		const origin = new URL( pageUrl ).origin;
		const robot = await playwrightRequest.newContext( { baseURL: origin, ...LOGGED_OUT } );
		const response = await robot.post( `/?rest_route=/contact-form-7/v1/contact-forms/${ formId }/feedback`, {
			multipart: {
				_wpcf7: String( formId ),
				_wpcf7_unit_tag: `wpcf7-f${ formId }-o1`,
				'your-name': 'Robot',
				'your-email': 'robot@example.com',
				'your-subject': 'Buy',
				'your-message': text,
				[ honeypot as string ]: 'http://spam.example',
				perfspam_token: '',
			},
		} );
		expect( response.status() ).toBe( 200 );
		expect( ( await response.json() ).status ).toBe( 'spam' );
		await robot.dispose();

		const rows = logRows( text );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].form ).toBe( 'cf7' );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
		expect( rows[ 0 ].fields[ 'your-message' ] ).toBe( text );
	} );
} );
