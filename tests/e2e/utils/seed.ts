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
