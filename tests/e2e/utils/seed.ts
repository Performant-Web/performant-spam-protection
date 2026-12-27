import type { Page } from '@playwright/test';
import { wpCli } from './debug-log';

/** One held comment in the log, so each tab of our screen has a row to show. Returns its id. */
export function seedLogRow( text: string ): number {
	const php =
		'echo \\Performant\\SpamProtection\\Log::insert( array( "form" => "comments", "form_ref" => "0", "reason" => "honeypot",' +
		` "fields" => array( "author" => "Seed", "email" => "seed@example.com", "comment" => "${ text }" ) ) );`;
	return Number( wpCli( `eval '${ php }'` ).trim() ) || 0;
}

/** Remove the seeded row again. */
export function removeLogRow( id: number ): void {
	if ( id ) {
		wpCli( `eval 'global $wpdb; $wpdb->delete( \\Performant\\SpamProtection\\Log::table(), array( "id" => ${ id } ) );'` );
	}
}

/**
 * Open one of our screen's tabs. A plugin on the dev stack may send the first admin visit to its own
 * setup screen (WPForms' wizard does), on the server or from a script after the page has loaded: until
 * our heading is there and stays there, open the tab again.
 */
export async function openScreen( page: Page, url: string ): Promise< void > {
	const heading = page.locator( '#wpbody-content .wrap > h1', { hasText: 'Spam Protection' } );
	for ( let attempt = 0; attempt < 3; attempt++ ) {
		await page.goto( url );
		try {
			await heading.waitFor( { timeout: 10_000 } );
			await page.waitForLoadState( 'load' );
			if ( page.url().includes( 'page=performant-spam-protection' ) && ( await heading.isVisible() ) ) {
				return;
			}
		} catch {
			// Somewhere else: open the tab again.
		}
	}
	throw new Error( `our screen did not open at ${ url }; the page is ${ page.url() }` );
}
