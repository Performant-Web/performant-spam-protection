import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// Formidable Forms' main flow (SPEC §6 F1, F2): a real visitor sends the form and sees its success
// message; a robot posting the form with the hidden field filled is refused, and the log keeps the
// message with its reason. Skips when Formidable isn't active on the tests site
// (bin/dev up FORM_PLUGINS=on).

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

type Row = { form: string; reason: string; fields: Record< string, { name: string; value: string } > };

/** The log rows whose fields contain the text, newest first (form, reason and fields only). */
function logRows( text: string ): Row[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

/** The label the log screen shows for a reason. */
function reasonLabel( reason: string ): string {
	return wpCli( `eval 'echo \\Performant\\SpamProtection\\Verdict::label( "${ reason }" );'` ).trim();
}

// A name, an email and a message field, Formidable's default settings (its success message on the
// same page) and no email action, as the test site sends no mail (mail is covered in PHPUnit).
const CREATE_FORM =
	'if ( ! class_exists( "FrmAppHelper" ) ) { echo "{}"; return; }' +
	' $id = FrmForm::create( array( "name" => "Contact e2e", "form_key" => "perfspam-e2e", "description" => "", "status" => "published" ) );' +
	' $ids = array( "id" => $id );' +
	' foreach ( array( "name" => "text", "email" => "email", "message" => "textarea" ) as $key => $type ) {' +
	' $field = FrmFieldsHelper::setup_new_vars( $type, $id ); $field["name"] = ucfirst( $key ); $ids[ $key ] = FrmField::create( $field ); }' +
	' echo wp_json_encode( $ids );';

test.describe( 'Formidable Forms', () => {
	let form: { id?: number; name?: number; email?: number; message?: number } = {};
	let pageId = 0;
	let pageUrl = '';

	test.beforeAll( async ( { requestUtils } ) => {
		form = JSON.parse( wpCli( `eval '${ CREATE_FORM }'` ).trim() || '{}' );
		if ( ! form.id ) {
			return;
		}
		const page = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Formidable e2e', content: `[formidable id="${ form.id }"]`, status: 'publish' },
		} );
		pageId = page.id;
		pageUrl = page.link;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( pageId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		}
		if ( form.id ) {
			wpCli( `eval 'FrmForm::destroy( ${ form.id } );'` );
		}
	} );

	test( 'a visitor who types and sends sees the success message, and nothing is logged', async ( { browser } ) => {
		test.skip( ! form.id, 'Formidable is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: { 'X-Perfspam-Min-Seconds': '0' } } );
		const page = await context.newPage();
		const text = `Visitor message ${ form.id } ${ test.info().testId }`;
		await page.goto( pageUrl );

		const name = page.locator( `[name="item_meta[${ form.name }]"]` );
		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await name.click();
		expect( ( await token ).status() ).toBe( 200 );
		await name.pressSequentially( 'Ada Visitor' );
		await page.locator( `[name="item_meta[${ form.email }]"]` ).fill( 'ada@example.com' );
		await page.locator( `[name="item_meta[${ form.message }]"]` ).fill( text );
		await page.locator( 'form .frm_button_submit' ).click();

		await expect( page.locator( '.frm_message' ) ).toBeVisible();
		expect( logRows( text ) ).toEqual( [] );
		await context.close();
	} );

	test( 'a robot posting with the hidden field filled is refused, and the log has it', async ( { browser } ) => {
		test.skip( ! form.id, 'Formidable is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( pageUrl );
		const honeypot = await page.locator( 'form .perfspam-field input' ).getAttribute( 'name' );
		expect( honeypot ).toBeTruthy();
		await context.close();

		const text = `Robot message ${ form.id } ${ test.info().testId }`;
		const robot = await playwrightRequest.newContext( LOGGED_OUT );
		const response = await robot.post( pageUrl, {
			form: {
				frm_action: 'create',
				form_id: String( form.id ),
				item_key: '',
				[ `item_meta[${ form.name }]` ]: 'Robot',
				[ `item_meta[${ form.email }]` ]: 'robot@example.com',
				[ `item_meta[${ form.message }]` ]: text,
				[ honeypot as string ]: 'http://spam.example',
				perfspam_token: '',
			},
		} );
		expect( await response.text() ).toContain( 'Your message could not be sent. Please try again.' );
		await robot.dispose();

		const rows = logRows( text );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].form ).toBe( 'formidable' );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
		expect( reasonLabel( rows[ 0 ].reason ) ).toBe( 'Filled the hidden field' );
		expect( rows[ 0 ].fields[ String( form.message ) ].value ).toBe( text );
	} );
} );
