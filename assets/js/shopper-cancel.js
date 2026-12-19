/**
 * Shopper cancel confirmation on My Account order pages.
 *
 * Plain script, no build step. Attaches a submit confirmation dialog to any
 * form carrying a data-outlinepay-confirm attribute.
 */
( function () {
	'use strict';

	function init() {
		var forms = document.querySelectorAll( 'form[data-outlinepay-confirm]' );
		for ( var i = 0; i < forms.length; i++ ) {
			forms[ i ].addEventListener( 'submit', function ( event ) {
				var message = event.currentTarget.getAttribute( 'data-outlinepay-confirm' );
				if ( message && ! window.confirm( message ) ) {
					event.preventDefault();
				}
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
