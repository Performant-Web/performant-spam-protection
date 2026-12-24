import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// Fluent Forms' main flow (SPEC §6 F1, F2): a real visitor sends the form through Fluent Forms' own
// AJAX submit and sees its success message; a robot posting the form with the hidden field filled is
// refused, and the log keeps the message with its reason. Skips when Fluent Forms isn't active on the
// tests site (bin/dev up FORM_PLUGINS=on).

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

/** The log rows whose fields contain the text, newest first (form, reason and fields only). */
function logRows( text: string ): { form: string; reason: string; fields: Record< string, string > }[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

/** The label the log screen shows for a reason. */
function reasonLabel( reason: string ): string {
	return wpCli( `eval 'echo \\Performant\\SpamProtection\\Verdict::label( "${ reason }" );'` ).trim();
}

// A name, an email and a message field, Fluent Forms' default settings (its success message on the
// same page) and no notification, as the test site sends no mail (mail is covered in PHPUnit).
const CREATE_FORM =
	'if ( ! defined( "FLUENTFORM" ) ) { echo 0; return; }' +
	' $field = function ( $el, $type, $name, $label ) { return array( "element" => $el, "uniqElKey" => "el_" . $name,' +
	' "attributes" => array( "type" => $type, "name" => $name, "value" => "", "class" => "" ),' +
	' "settings" => array( "label" => $label, "validation_rules" => array( "required" => array( "value" => false, "message" => "" ) ) ),' +
	' "editor_options" => array( "template" => "inputText" ) ); };' +
	' $fields = array( "fields" => array( $field( "input_text", "text", "full_name", "Name" ), $field( "input_email", "email", "email", "Email" ),' +
	' $field( "textarea", "", "message", "Message" ) ), "submitButton" => array( "uniqElKey" => "el_submit", "element" => "button",' +
	' "attributes" => array( "type" => "submit", "class" => "" ), "settings" => array( "align" => "left", "button_ui" => array( "type" => "default", "text" => "Send" ) ) ) );' +
	' $form = \\FluentForm\\App\\Models\\Form::create( array( "title" => "Contact e2e", "status" => "published", "type" => "form", "has_payment" => 0, "created_by" => 1, "form_fields" => wp_json_encode( $fields ) ) );' +
	' \\FluentForm\\App\\Models\\FormMeta::create( array( "form_id" => $form->id, "meta_key" => "formSettings", "value" => wp_json_encode( \\FluentForm\\App\\Models\\Form::getFormsDefaultSettings() ) ) );' +
	' echo $form->id;';

test.describe( 'Fluent Forms', () => {
	let formId = 0;
	let pageId = 0;
	let pageUrl = '';

	test.beforeAll( async ( { requestUtils } ) => {
		formId = Number( wpCli( `eval '${ CREATE_FORM }'` ).trim() ) || 0;
		if ( ! formId ) {
			return;
		}
		const page = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Fluent Forms e2e', content: `[fluentform id="${ formId }"]`, status: 'publish' },
		} );
		pageId = page.id;
		pageUrl = page.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( pageId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		}
		if ( formId ) {
			wpCli( `eval '\\FluentForm\\App\\Models\\Form::remove( ${ formId } );'` );
		}
	} );

	test( 'a visitor who types and sends sees the success message, and nothing is logged', async ( { browser } ) => {
		test.skip( ! formId, 'Fluent Forms is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: { 'X-Perfspam-Min-Seconds': '0' } } );
		const page = await context.newPage();
		const text = `Visitor message ${ formId } ${ test.info().testId }`;
		await page.goto( pageUrl );

		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( 'input[name="full_name"]' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( 'input[name="full_name"]' ).pressSequentially( 'Ada Visitor' );
		await page.locator( 'input[name="email"]' ).fill( 'ada@example.com' );
		await page.locator( 'textarea[name="message"]' ).fill( text );
		await page.locator( 'form.frm-fluent-form button[type="submit"]' ).click();

		await expect( page.locator( '.ff-message-success' ) ).toBeVisible();
		expect( logRows( text ) ).toEqual( [] );
		await context.close();
	} );

	test( 'a visitor whose hidden field is filled sees our message in the form, and no word spam', async ( { browser } ) => {
		test.skip( ! formId, 'Fluent Forms is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: { 'X-Perfspam-Min-Seconds': '0' } } );
		const page = await context.newPage();
		await page.goto( pageUrl );

		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( 'input[name="full_name"]' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( 'input[name="full_name"]' ).fill( 'Ada Visitor' );
		await page.locator( 'input[name="email"]' ).fill( 'ada@example.com' );
		await page.locator( 'textarea[name="message"]' ).fill( `Blocked visitor ${ formId } ${ test.info().testId }` );
		// The honeypot is hidden from a visitor, so it can't be typed into; setting it is what a robot does.
		await page.locator( 'form.frm-fluent-form .perfspam-field input' ).evaluate( ( el ) => {
			( el as HTMLInputElement ).value = 'http://spam.example';
		} );
		await page.locator( 'form.frm-fluent-form button[type="submit"]' ).click();

		// Fluent Forms shows an unknown error key in its alert box, not in a field's error text.
		const error = page.getByRole( 'alert' );
		await expect( error ).toContainText( 'Your message could not be sent. Please try again.' );
		await expect( error ).not.toContainText( /spam/i );
		await context.close();
	} );

	test( 'a robot posting with the hidden field filled is refused, and the log has it', async ( { browser } ) => {
		test.skip( ! formId, 'Fluent Forms is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( pageUrl );
		const honeypot = await page.locator( 'form.frm-fluent-form .perfspam-field input' ).getAttribute( 'name' );
		expect( honeypot ).toBeTruthy();
		await context.close();

		const text = `Robot message ${ formId } ${ test.info().testId }`;
		const data = new URLSearchParams( {
			full_name: 'Robot',
			email: 'robot@example.com',
			message: text,
			[ honeypot as string ]: 'http://spam.example',
			perfspam_token: '',
		} ).toString();
		const origin = new URL( pageUrl ).origin;
		const robot = await playwrightRequest.newContext( { baseURL: origin, ...LOGGED_OUT } );
		const response = await robot.post( '/wp-admin/admin-ajax.php', {
			form: { action: 'fluentform_submit', form_id: String( formId ), data },
		} );
		expect( response.ok() ).toBe( false );
		expect( await response.text() ).toContain( 'Your message could not be sent. Please try again.' );
		await robot.dispose();

		const rows = logRows( text );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].form ).toBe( 'fluentforms' );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
		expect( reasonLabel( rows[ 0 ].reason ) ).toBe( 'Filled the hidden field' );
		expect( rows[ 0 ].fields.message ).toBe( text );
	} );
} );
