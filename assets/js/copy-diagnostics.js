/**
 * Copy diagnostics (SPEC §6 F7, CORE C8): shows the Copy button and copies the block.
 * Without this script the button stays hidden and the textarea can still be selected.
 */
( function () {
	const button = document.getElementById( 'perfspam-copy' );
	const text = document.getElementById( 'perfspam-diagnostics' );
	const status = document.getElementById( 'perfspam-copied' );
	if ( ! button || ! text || ! status ) {
		return;
	}
	button.hidden = false;
	button.addEventListener( 'click', function () {
		const done = function () {
			status.textContent = status.dataset.text;
		};
		text.select();
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard
				.writeText( text.value )
				.then( done, function () {
					document.execCommand( 'copy' );
					done();
				} );
			return;
		}
		document.execCommand( 'copy' );
		done();
	} );
} )();
