/**
 * OutlinePay methods for the WooCommerce Checkout block.
 *
 * Plain script, no build step. Registers every method the server side made
 * active (each has its own settings entry, outlinepay_<method>_data).
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	var element = window.wp && window.wp.element;
	if ( ! registry || ! settings || ! element ) {
		return;
	}

	var methods = [
		'card',
		'foreign_card_krw',
		'bank_transfer',
		'virtual_account',
		'kakaopay',
		'naverpay',
		'carrier_billing',
	];

	methods.forEach( function ( method ) {
		var name = 'outlinepay_' + method;
		var data = settings.getSetting( name + '_data', null );
		if ( ! data ) {
			return;
		}

		var title = data.title || method;
		var description = data.description || '';
		var icon = data.icon || '';

		var Content = function () {
			if ( ! description ) {
				return null;
			}
			return element.createElement( 'p', { className: 'outlinepay-method-description' }, description );
		};
		var Label = function () {
			var children = [];
			if ( icon ) {
				children.push(
					element.createElement( 'img', {
						key: 'icon',
						src: icon,
						alt: '',
						className: 'outlinepay-method-icon',
						width: 24,
						height: 24,
						'aria-hidden': 'true',
					} )
				);
			}
			children.push( element.createElement( 'span', { key: 'title' }, title ) );
			return element.createElement( 'span', { className: 'outlinepay-label' }, children );
		};

		registry.registerPaymentMethod( {
			name: name,
			label: element.createElement( Label ),
			ariaLabel: title,
			content: element.createElement( Content ),
			edit: element.createElement( Content ),
			canMakePayment: function () {
				return true;
			},
			supports: { features: data.supports || [ 'products' ] },
		} );
	} );
} )();
