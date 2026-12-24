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
 * Open one of our screen's tabs. A plugin on the dev stack may redirect the first admin visit to its
 * own setup screen (WPForms' wizard does): if that happened, open the tab again.
 */
export async function openScreen( page: Page, url: string ): Promise< void > {
	await page.goto( url );
	if ( ! page.url().includes( 'page=performant-spam-protection' ) ) {
		await page.goto( url );
	}
}
