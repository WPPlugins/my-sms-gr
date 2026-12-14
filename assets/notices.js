/**
 * Persists the dismissal of a my-sms notice when the core X button is clicked.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.notice-dismiss' ) : null;
		var notice = button ? button.closest( '.notice[data-my-sms-code]' ) : null;
		if ( ! notice || ! window.ajaxurl ) {
			return;
		}
		var body = new URLSearchParams();
		body.set( 'action', notice.getAttribute( 'data-my-sms-action' ) );
		body.set( 'code', notice.getAttribute( 'data-my-sms-code' ) );
		body.set( 'nonce', notice.getAttribute( 'data-my-sms-nonce' ) );
		window.fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} );
	} );
}() );
