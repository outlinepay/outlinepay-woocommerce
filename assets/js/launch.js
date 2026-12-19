/**
 * Standalone payment launch page: opens the provider window and posts the
 * payment form into it. Plain script, no build step.
 */
( function () {
	'use strict';

	function init() {
		var form = document.getElementById( 'outlinepay-launch' );
		var button = document.getElementById( 'outlinepay-pay' );
		var closed = document.getElementById( 'outlinepay-closed' );
		if ( ! form || ! button || ! closed ) {
			return;
		}
		var targetName = form.getAttribute( 'target' ) || 'outlinepay_pay';
		var label = button.textContent;
		var timer = null;
		var isMobile = window.matchMedia && window.matchMedia( '(max-width: 767px), (pointer: coarse)' ).matches;

		// The size the store asks for, no larger than the screen.
		function fit( size, available ) {
			size = parseInt( size, 10 );
			return available > 0 ? Math.min( size, available ) : size;
		}

		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				button.disabled = false;
				button.textContent = label;
			}
		} );

		form.addEventListener( 'submit', function () {
			if ( isMobile ) {
				form.setAttribute( 'target', '_self' );
				setTimeout( function () {
					button.disabled = true;
					button.textContent = button.getAttribute( 'data-opening' );
				}, 0 );
				return;
			}
			var display = window.screen || {};
			var features = 'width=' + fit( form.getAttribute( 'data-width' ), display.availWidth ) + ',height=' + fit( form.getAttribute( 'data-height' ), display.availHeight );
			var popup = window.open( '', targetName, features );
			if ( ! popup ) {
				form.setAttribute( 'target', '_self' );
				return;
			}
			form.setAttribute( 'target', targetName );
			closed.hidden = true;
			if ( timer ) {
				clearInterval( timer );
			}
			// After the submit: a button disabled during it would not post the form.
			setTimeout( function () {
				button.disabled = true;
				button.textContent = button.getAttribute( 'data-busy' );
			}, 0 );
			timer = setInterval( function () {
				if ( popup.closed ) {
					clearInterval( timer );
					timer = null;
					button.disabled = false;
					button.textContent = label;
					closed.hidden = false;
				}
			}, 1000 );
		} );

		if ( isMobile ) {
			var paymentId = form.getAttribute( 'data-payment-id' ) || '';
			var storageKey = paymentId ? 'outlinepay_launched_' + paymentId : '';
			var canAutoSubmit = false;
			if ( storageKey ) {
				try {
					if ( window.sessionStorage.getItem( storageKey ) !== '1' ) {
						window.sessionStorage.setItem( storageKey, '1' );
						canAutoSubmit = true;
					}
				} catch ( e ) {
					canAutoSubmit = false;
				}
			}
			if ( canAutoSubmit ) {
				form.setAttribute( 'target', '_self' );
				button.disabled = true;
				button.textContent = button.getAttribute( 'data-opening' );
				HTMLFormElement.prototype.submit.call( form );
			}
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
