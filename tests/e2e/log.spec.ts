import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// The log screen's main flow (SPEC §6 F3): three seeded blocked comments, newest first, with the
// reason in plain words; search and the Reason filter narrow the list; Delete takes a row out of Held.
// Not spam (SPEC §6 F4) moves a held comment to Released and the comment appears under Comments.

const TAG = `logspec${ Date.now() }`;
const SCREEN = '/wp-admin/options-general.php?page=performant-spam-protection';

/** Seed three rows an hour apart: alpha oldest, gamma newest. */
function seed(): void {
	const rows = [
		[ `${ TAG } alpha`, 'honeypot', '-3 hours' ],
		[ `${ TAG } beta`, 'no_token', '-2 hours' ],
		[ `${ TAG } gamma`, 'too_fast', '-1 hour' ],
	]
		.map( ( [ text, reason, when ] ) => `array("${ text }","${ reason }","${ when }")` )
		.join( ',' );
	const php =
		'global $wpdb; $log = "\\Performant\\SpamProtection\\Log";' +
		`foreach ( array( ${ rows } ) as $r ) {` +
		' $id = $log::insert( array( "form" => "comments", "form_ref" => "0", "reason" => $r[1], "fields" => array( "author" => "Seed", "comment" => $r[0] ) ) );' +
		' $wpdb->query( $wpdb->prepare( "UPDATE %i SET ts = %s WHERE id = %d", $log::table(), gmdate( "Y-m-d H:i:s", strtotime( $r[2] ) ), $id ) ); }';
	wpCli( `eval '${ php }'` );
}

test.describe( 'Log screen', () => {
	test.beforeAll( () => seed() );

	test( 'lists, searches, filters and deletes held submissions', async ( { page } ) => {
		await page.goto( `${ SCREEN }&s=${ TAG }` );
		await expect( page.getByRole( 'heading', { name: 'Spam Protection', level: 1 } ) ).toBeVisible();
		const rows = page.locator( '#the-list tr' );
		await expect( rows ).toHaveCount( 3 );
		await expect( rows.first() ).toContainText( `${ TAG } gamma` );
		await expect( rows.last() ).toContainText( `${ TAG } alpha` );
		await expect( rows.last() ).toContainText( 'Filled the hidden field' );

		await page.locator( '#perfspam-search-search-input' ).fill( `${ TAG } beta` );
		await page.locator( '#search-submit' ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( "No token: sent without the page's script" );

		await page.locator( '#perfspam-search-search-input' ).fill( TAG );
		await page.locator( '#perfspam-filter-reason' ).selectOption( 'too_fast' );
		await page.locator( '#post-query-submit, [name="filter_action"]' ).first().click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( `${ TAG } gamma` );

		await page.goto( `${ SCREEN }&s=${ TAG }` );
		const alpha = rows.filter( { hasText: `${ TAG } alpha` } );
		await alpha.hover();
		await alpha.getByRole( 'link', { name: 'Delete' } ).click();
		await expect( page.getByText( '1 submission deleted.' ) ).toBeVisible();
		await page.goto( `${ SCREEN }&s=${ TAG }` );
		await expect( rows ).toHaveCount( 2 );
		await expect( page.getByText( `${ TAG } alpha` ) ).toHaveCount( 0 );
	} );

	test( 'Not spam delivers a held comment and moves it to Released', async ( { page, requestUtils } ) => {
		const post = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Not spam e2e', content: 'Hi.', status: 'publish', comment_status: 'open' },
		} );
		const text = `notspam${ Date.now() }`;
		const php =
			'echo \\Performant\\SpamProtection\\Log::insert( array( "form" => "comments", "form_ref" => "' + post.id + '", "reason" => "too_fast",' +
			` "fields" => array( "author" => "Ada Visitor", "email" => "ada@example.com", "comment" => "${ text }", "post_id" => ${ post.id }, "parent" => 0 ) ) );`;
		wpCli( `eval '${ php }'` );

		await page.goto( `${ SCREEN }&s=${ encodeURIComponent( text ) }` );
		const row = page.locator( '#the-list tr' ).filter( { hasText: text } );
		await row.hover();
		await row.getByRole( 'link', { name: 'Not spam' } ).click();
		await expect( page.getByText( 'Delivered.' ) ).toBeVisible();

		await page.goto( `${ SCREEN }&s=${ encodeURIComponent( text ) }` );
		await expect( page.locator( '#the-list tr' ).filter( { hasText: text } ) ).toHaveCount( 0 );
		await page.goto( `${ SCREEN }&status=released&s=${ encodeURIComponent( text ) }` );
		await expect( page.locator( '#the-list tr' ).filter( { hasText: text } ) ).toHaveCount( 1 );

		await page.goto( `/wp-admin/edit-comments.php?p=${ post.id }&comment_status=all` );
		await expect( page.locator( '#the-comment-list' ) ).toContainText( text );
		await expect( page.locator( '#the-comment-list' ) ).toContainText( 'Ada Visitor' );

		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/posts/${ post.id }`, params: { force: true } } );
	} );
} );
