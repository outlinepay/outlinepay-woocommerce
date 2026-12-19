/**
 * OutlinePay page and order screen: the Copy buttons for the diagnostic
 * code and the provider's order number, the shopper cancel switch, the
 * payment gateway choice under Payment methods, and dirty-state tracking
 * for settings forms.
 *
 * Plain script, no build step. Every button with data-outlinepay-copy copies
 * the text of its data-target element and writes the outcome into its
 * data-status element. Uses the Clipboard API where the browser allows it,
 * and otherwise selects the code so the merchant can copy it.
 */
( function () {
	'use strict';

	function attach( button ) {
		var code = document.getElementById( button.getAttribute( 'data-target' ) );
		var status = document.getElementById( button.getAttribute( 'data-status' ) );
		if ( ! code ) {
			return;
		}

		function say( text ) {
			if ( status ) {
				status.textContent = text;
			}
		}

		function selectCode() {
			var range = document.createRange();
			range.selectNodeContents( code );
			var selection = window.getSelection();
			selection.removeAllRanges();
			selection.addRange( range );
		}

		function fallback() {
			selectCode();
			var copied = false;
			try {
				copied = document.execCommand( 'copy' );
			} catch ( e ) {
				copied = false;
			}
			say( copied ? button.getAttribute( 'data-copied' ) : button.getAttribute( 'data-manual' ) );
		}

		button.addEventListener( 'click', function () {
			var text = code.textContent.trim();
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then(
					function () {
						say( button.getAttribute( 'data-copied' ) );
					},
					fallback
				);
				return;
			}
			fallback();
		} );
	}

	var buttons = document.querySelectorAll( '[data-outlinepay-copy]' );
	for ( var i = 0; i < buttons.length; i++ ) {
		attach( buttons[ i ] );
	}

	// Shopper cancel: the status chips belong to the switch above them, so
	// they are disabled while it is off.
	var cancelSwitch = document.getElementById( 'outlinepay-cancel-enabled' );
	var cancelStatuses = document.querySelector( '[data-outlinepay-cancel-statuses]' );
	if ( cancelSwitch && cancelStatuses ) {
		var cancelBoxes = cancelStatuses.querySelectorAll( 'input[type="checkbox"]' );
		var syncCancel = function () {
			var off = ! cancelSwitch.checked;
			for ( var j = 0; j < cancelBoxes.length; j++ ) {
				cancelBoxes[ j ].disabled = off;
			}
			cancelStatuses.classList.toggle( 'is-disabled', off );
		};
		cancelSwitch.addEventListener( 'change', syncCancel );
		syncCancel();
	}

	// Payment methods: choosing a contract's payment gateway shows that
	// gateway's method rows and hides the others. Hidden inputs are disabled,
	// so the form sends only what the merchant sees. The is-checked classes
	// mirror the ticks for browsers without CSS :has().
	var pgChoices = document.querySelectorAll( '[data-outlinepay-pg-choice]' );
	var pgRows = document.querySelectorAll( '[data-outlinepay-pg-rows]' );
	var markChecked = function ( input ) {
		var label = input.closest( 'label' );
		if ( label ) {
			label.classList.toggle( 'is-checked', input.checked );
		}
	};
	var showPg = function ( choice ) {
		var contract = choice.getAttribute( 'data-contract' );
		for ( var k = 0; k < pgRows.length; k++ ) {
			if ( pgRows[ k ].getAttribute( 'data-contract' ) !== contract ) {
				continue;
			}
			var on = pgRows[ k ].getAttribute( 'data-pg' ) === choice.value;
			pgRows[ k ].style.display = on ? '' : 'none';
			var boxes = pgRows[ k ].querySelectorAll( 'input' );
			for ( var m = 0; m < boxes.length; m++ ) {
				boxes[ m ].disabled = ! on;
			}
		}
		var group = document.querySelectorAll( '[data-outlinepay-pg-choice][data-contract="' + contract + '"]' );
		for ( var g = 0; g < group.length; g++ ) {
			markChecked( group[ g ] );
		}
	};
	for ( var n = 0; n < pgChoices.length; n++ ) {
		pgChoices[ n ].addEventListener( 'change', function ( event ) {
			if ( event.target.checked ) {
				showPg( event.target );
			}
		} );
	}

	// Keep .is-checked synced on method rows, switches, and status chips for
	// browsers without CSS :has().
	var checkLabels = document.querySelectorAll( '[data-outlinepay-check-label] input[type="checkbox"]' );
	for ( var b = 0; b < checkLabels.length; b++ ) {
		checkLabels[ b ].addEventListener( 'change', function ( event ) {
			markChecked( event.target );
		} );
	}

	// Sticky save bar dirty-state tracking and beforeunload guard.
	var saveNotes = document.querySelectorAll( '.outlinepay-save-note' );
	var dirtyForms = [];
	var snapshotForm = function ( form ) {
		var parts = [];
		var elements = form.elements;
		for ( var idx = 0; idx < elements.length; idx++ ) {
			var el = elements[ idx ];
			if ( ! el.name || el.disabled ) {
				continue;
			}
			var type = ( el.type || '' ).toLowerCase();
			if ( type === 'submit' || type === 'button' || type === 'reset' || type === 'file' ) {
				continue;
			}
			if ( ( type === 'checkbox' || type === 'radio' ) && ! el.checked ) {
				continue;
			}
			parts.push( encodeURIComponent( el.name ) + '=' + encodeURIComponent( el.value ) );
		}
		return parts.join( '&' );
	};
	var trackDirty = function ( note ) {
		var form = note.closest( 'form' );
		if ( ! form ) {
			return;
		}
		var state = { form: form, dirty: false };
		dirtyForms.push( state );
		var bar = note.closest( '.outlinepay-save-bar' );
		var cleanLabel = note.textContent;
		var baseline = snapshotForm( form );
		var syncDirty = function () {
			var dirty = snapshotForm( form ) !== baseline;
			state.dirty = dirty;
			var dirtyLabel = note.getAttribute( 'data-dirty-label' );
			note.textContent = dirty && dirtyLabel ? dirtyLabel : cleanLabel;
			note.classList.toggle( 'is-dirty', dirty );
			if ( bar ) {
				bar.classList.toggle( 'is-dirty', dirty );
			}
		};
		form.addEventListener( 'change', syncDirty );
		form.addEventListener( 'submit', function () {
			state.dirty = false;
		} );
	};
	for ( var s = 0; s < saveNotes.length; s++ ) {
		trackDirty( saveNotes[ s ] );
	}
	if ( dirtyForms.length > 0 ) {
		window.addEventListener( 'beforeunload', function ( event ) {
			for ( var d = 0; d < dirtyForms.length; d++ ) {
				if ( dirtyForms[ d ].dirty ) {
					event.preventDefault();
					event.returnValue = '';
					return;
				}
			}
		} );
	}

	var confirmForms = document.querySelectorAll( 'form[data-outlinepay-confirm]' );
	for ( var c = 0; c < confirmForms.length; c++ ) {
		confirmForms[ c ].addEventListener( 'submit', function ( event ) {
			var message = event.currentTarget.getAttribute( 'data-outlinepay-confirm' );
			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		} );
	}
} )();
