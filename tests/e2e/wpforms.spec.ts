import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { request as playwrightRequest } from '@playwright/test';
import { wpCli } from './utils/debug-log';

// WPForms Lite's main flow (SPEC §6 F1, F2): a real visitor sends the form through WPForms' own AJAX
// submit and sees its confirmation; a robot posting the form with the hidden field filled is refused,
// and the log keeps the message with its reason. Skips when WPForms isn't active on the tests site
// (bin/dev up FORM_PLUGINS=on).

const LOGGED_OUT = { storageState: { cookies: [], origins: [] } };

/** The log rows whose fields contain the text, newest first (form, reason and fields only). */
function logRows( text: string ): { form: string; reason: string; fields: Record< string, { value: string } > }[] {
	const php = `echo wp_json_encode( \\Performant\\SpamProtection\\Log::query( array( "search" => "${ text }" ) )["rows"] );`;
	return JSON.parse( wpCli( `eval '${ php }'` ) || '[]' );
}

// A name, an email and a message field; AJAX submit on; WPForms' own anti-spam off, so the robot's
// POST reaches our check; no notification, as the test site sends no mail (mail is covered in PHPUnit).
const CREATE_FORM =
	'if ( ! function_exists( "wpforms" ) ) { echo 0; return; }' +
	' $id = wp_insert_post( array( "post_type" => "wpforms", "post_status" => "publish", "post_title" => "Contact e2e" ) );' +
	' $f = array( "id" => $id, "field_id" => 4, "fields" => array(' +
	' 1 => array( "id" => 1, "type" => "name", "label" => "Name", "format" => "simple" ),' +
	' 2 => array( "id" => 2, "type" => "email", "label" => "Email" ),' +
	' 3 => array( "id" => 3, "type" => "textarea", "label" => "Message" ) ),' +
	' "settings" => array( "form_title" => "Contact e2e", "submit_text" => "Send", "antispam" => "0", "antispam_v3" => "0",' +
	' "ajax_submit" => "1", "notification_enable" => "0",' +
	' "confirmations" => array( 1 => array( "type" => "message", "message" => "Thanks for contacting us!" ) ) ) );' +
	' wp_update_post( array( "ID" => $id, "post_content" => wpforms_encode( $f ) ) ); echo $id;';

test.describe( 'WPForms', () => {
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
			data: { title: 'WPForms e2e', content: `[wpforms id="${ formId }"]`, status: 'publish' },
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

	test( 'a visitor who types and sends sees the confirmation, and nothing is logged', async ( { browser } ) => {
		test.skip( ! formId, 'WPForms is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( { ...LOGGED_OUT, extraHTTPHeaders: { 'X-Perfspam-Min-Seconds': '0' } } );
		const page = await context.newPage();
		const text = `Visitor message ${ formId } ${ test.info().testId }`;
		await page.goto( pageUrl );

		const token = page.waitForResponse( ( response ) => response.url().includes( 'performant-spam/v1/token' ) );
		await page.locator( 'input[name="wpforms[fields][1]"]' ).click();
		expect( ( await token ).status() ).toBe( 200 );
		await page.locator( 'input[name="wpforms[fields][1]"]' ).pressSequentially( 'Ada Visitor' );
		await page.locator( 'input[name="wpforms[fields][2]"]' ).fill( 'ada@example.com' );
		await page.locator( 'textarea[name="wpforms[fields][3]"]' ).fill( text );
		await page.locator( 'button[type="submit"].wpforms-submit' ).click();

		await expect( page.locator( '.wpforms-confirmation-container-full' ) ).toContainText( 'Thanks for contacting us!' );
		expect( logRows( text ) ).toEqual( [] );
		await context.close();
	} );

	test( 'a robot posting with the hidden field filled is refused, and the log has it', async ( { browser } ) => {
		test.skip( ! formId, 'WPForms is not active: run bin/dev up FORM_PLUGINS=on.' );
		const context = await browser.newContext( LOGGED_OUT );
		const page = await context.newPage();
		await page.goto( pageUrl );
		const honeypot = await page.locator( '.perfspam-field input' ).getAttribute( 'name' );
		expect( honeypot ).toBeTruthy();
		await context.close();

		const text = `Robot message ${ formId } ${ test.info().testId }`;
		const origin = new URL( pageUrl ).origin;
		const robot = await playwrightRequest.newContext( { baseURL: origin, ...LOGGED_OUT } );
		const response = await robot.post( '/wp-admin/admin-ajax.php', {
			multipart: {
				action: 'wpforms_submit',
				'wpforms[id]': String( formId ),
				'wpforms[fields][1]': 'Robot',
				'wpforms[fields][2]': 'robot@example.com',
				'wpforms[fields][3]': text,
				[ honeypot as string ]: 'http://spam.example',
				perfspam_token: '',
			},
		} );
		const body = await response.json();
		expect( body.success ).toBe( false );
		expect( JSON.stringify( body.data ) ).toContain( 'Your message could not be sent. Please try again.' );
		await robot.dispose();

		const rows = logRows( text );
		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ].form ).toBe( 'wpforms' );
		expect( rows[ 0 ].reason ).toBe( 'honeypot' );
		expect( rows[ 0 ].fields[ '3' ].value ).toBe( text );
	} );
} );
