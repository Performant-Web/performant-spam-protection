import { request, type FullConfig } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// Log in once as the administrator (wp-stack's account in CI, see playwright.config.ts;
// admin / password in plain wp-env) and save the session for every test. Then put the test-only
// min-seconds switch (tests/e2e/fixtures/min-seconds.php) in the site's mu-plugins: a spec that
// sends `X-Perfspam-Min-Seconds: 0` gets past the 3-second minimum without a sleep (#22); every
// other request is untouched.
export default async function globalSetup( config: FullConfig ) {
	testsCli(
		'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-spam-protection/tests/e2e/fixtures/min-seconds.php wp-content/mu-plugins/perfspam-min-seconds.php'
	);
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: typeof storageState === 'string' ? storageState : undefined,
	} );
	await requestUtils.setupRest();
	await requestContext.dispose();
}
