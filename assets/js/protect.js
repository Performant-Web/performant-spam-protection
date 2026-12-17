/**
 * Fills a protected form's hidden fields the first time the visitor uses it (SPEC §6 F2, §7 Script).
 *
 * The token is requested on first use, not when the page is built, so a cached page still works
 * (SPEC §5 Must never 3). If the request fails, the form tries once more on submit; if that fails
 * too, the form is sent without a token and the server holds it in the log (SPEC §6 F6).
 */
( function () {
	'use strict';

	const config = window.perfspamProtect;
	if ( ! config || ! window.fetch ) {
		return;
	}

	/**
	 * Ask the site for a token for one form.
	 *
	 * @param {string} formName The form, e.g. "cf7:12".
	 * @return {Promise<string>} The token, or '' when there isn't one.
	 */
	function requestToken( formName ) {
		return fetch( config.endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { form: formName } ),
		} )
			.then( ( response ) => ( response.ok ? response.json() : null ) )
			.then( ( data ) => ( data && data.token ? data.token : '' ) )
			.catch( () => '' );
	}

	/**
	 * Wire one protected form: on first focus or input, start the clock and fetch the token.
	 *
	 * @param {Element} marker The element that names the form.
	 */
	function protect( marker ) {
		const form = marker.closest( 'form' );
		if ( ! form || form.getAttribute( 'data-perfspam-bound' ) ) {
			return;
		}
		form.setAttribute( 'data-perfspam-bound', '1' );

		const tokenField = form.querySelector( 'input[name="perfspam_token"]' );
		const startedField = form.querySelector(
			'input[name="perfspam_started"]'
		);
		if ( ! tokenField || ! startedField ) {
			return;
		}
		const formName = marker.getAttribute( 'data-perfspam-form' );

		let retried = false;

		function ensureToken() {
			if ( tokenField.value ) {
				return Promise.resolve();
			}
			return requestToken( formName ).then( ( token ) => {
				if ( token ) {
					tokenField.value = token;
				}
			} );
		}

		function firstUse() {
			if ( startedField.value ) {
				return;
			}
			startedField.value = String( Date.now() );
			ensureToken();
		}

		form.addEventListener( 'focusin', firstUse );
		form.addEventListener( 'input', firstUse );
		form.addEventListener( 'submit', ( event ) => {
			if ( tokenField.value || retried ) {
				return;
			}
			retried = true;
			event.preventDefault();
			const submitter = event.submitter;
			ensureToken().then( () => {
				form.requestSubmit( submitter || undefined );
			} );
		} );
	}

	function init() {
		document.querySelectorAll( '[data-perfspam-form]' ).forEach( protect );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
