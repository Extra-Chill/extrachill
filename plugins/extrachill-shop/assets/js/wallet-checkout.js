/* global Stripe, turnstile */
( function () {
	'use strict';

	for ( const root of document.querySelectorAll( '[data-ec-wallet]' ) ) {
		const config = JSON.parse( root.dataset.ecWallet );
		const form = root.previousElementSibling?.matches( 'form.cart' )
			? root.previousElementSibling
			: root.parentElement.querySelector( 'form.cart' );
		if ( ! form || typeof Stripe !== 'function' || typeof turnstile === 'undefined' ) {
			continue;
		}

		const mount = root.querySelector( '[data-ec-wallet-element]' );
		const verification = root.querySelector( '[data-ec-wallet-verification]' );
		const terms = root.querySelector( '[data-ec-wallet-terms]' );
		const status = root.querySelector( '[data-ec-wallet-status]' );
		const stripe = Stripe( config.key, { stripeAccount: config.account } );
		const shippingRates = [ { id: 'artist-shipping', amount: config.shipping, displayName: config.shippingText } ];
		let widget;
		let element;
		let mountedQuote;
		let token;
		let submitting = false;
		let stopped = false;

		function selection() {
			const item = config.variable ? Number( form.querySelector( '[name=variation_id]' )?.value ) : config.product;
			const quantity = Number( form.querySelector( '[name=quantity]' )?.value ?? 1 );
			if ( ! Object.prototype.hasOwnProperty.call( config.prices, item ) || ! Number.isInteger( quantity ) || quantity < 1 || quantity > 10 ) {
				return null;
			}
			const subtotal = Math.round( Number( config.prices[ item ] ) * quantity * 100 );
			return { item, quantity, subtotal, amount: subtotal + config.shipping };
		}

		function refresh() {
			if ( submitting || stopped ) {
				return;
			}
			const quote = selection();
			const signature = quote && `${ quote.item }:${ quote.quantity }:${ quote.amount }`;
			if ( signature === mountedQuote ) {
				return;
			}
			mountedQuote = signature;
			if ( element ) {
				element.destroy();
				element = undefined;
			}
			root.hidden = true;
			if ( ! quote || quote.amount < 50 ) {
				return;
			}
			const elements = stripe.elements( {
				mode: 'payment',
				currency: 'usd',
				amount: quote.amount,
				allowedPaymentMethodTypes: [ 'card', 'link' ],
			} );
			const express = elements.create( 'expressCheckout', {
				shippingAddressRequired: true,
				emailRequired: true,
				allowedShippingCountries: config.countries,
				shippingRates,
				lineItems: [
					{ name: config.productName, amount: quote.subtotal },
					{ name: config.shippingText, amount: config.shipping },
				],
			} );
			element = express;
			const showWallet = ( methods ) => {
				if ( element !== express ) {
					return;
				}
				const available = Object.values( methods ?? {} ).some( ( method ) => method === true || method?.available === true );
				mount.style.visibility = available ? '' : 'hidden';
				terms.hidden = verification.hidden = ! available;
				if ( ! available ) {
					return;
				}
				if ( widget === undefined ) {
					widget = turnstile.render( verification, {
						sitekey: config.siteKey,
						appearance: 'interaction-only',
						callback: ( value ) => { token = value; },
						'expired-callback': () => { token = undefined; },
						'error-callback': () => { token = undefined; },
					} );
				}
			};
			express.on( 'ready', ( { availablePaymentMethods } ) => showWallet( availablePaymentMethods ) );
			express.on( 'availablepaymentmethodschange', ( { paymentMethods } ) => showWallet( paymentMethods ) );
			express.on( 'click', ( event ) => {
				if ( element !== express || ! token || submitting || stopped ) {
					event.reject();
					if ( ! token && ! submitting && ! stopped ) {
						status.textContent = config.verifyText;
						status.hidden = false;
					}
					return;
				}
				status.hidden = true;
				event.resolve();
			} );
			// The existing rule is a single flat (or free) rate for the whole US.
			// The partial address is enough to validate serviceability, not to ship.
			express.on( 'shippingaddresschange', ( event ) => {
				if ( ! config.countries.includes( event.address.country ) ) {
					event.reject();
					return;
				}
				event.resolve( { shippingRates } );
			} );
			express.on( 'shippingratechange', ( event ) => {
				if ( event.shippingRate.id !== shippingRates[ 0 ].id ) {
					event.reject();
					return;
				}
				event.resolve();
			} );
			express.on( 'confirm', async ( event ) => {
				if ( element !== express || submitting || stopped || ! token ) {
					event.paymentFailed();
					return;
				}
				submitting = true;
				let confirming = false;
				try {
					const { error: submitError } = await elements.submit();
					if ( submitError ) {
						throw new Error();
					}
					const address = event.shippingAddress?.address;
					const payload = {
						product: config.product,
						variation: config.variable ? quote.item : undefined,
						quantity: quote.quantity,
						amount: quote.amount,
						account: config.account,
						email: event.billingDetails?.email,
						name: event.shippingAddress?.name,
						address: address && {
							line1: address.line1,
							line2: address.line2 ?? '',
							city: address.city,
							state: address.state,
							postal_code: address.postal_code,
							country: address.country,
						},
						terms_version: config.termsVersion,
						turnstile_response: token,
					};
					token = undefined;
					const response = await fetch( config.endpoint, {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify( payload ),
					} );
					if ( ! response.ok ) {
						throw new Error();
					}
					const order = await response.json();
					confirming = true;
					const { error } = await stripe.confirmPayment( {
						elements,
						clientSecret: order.client_secret,
						confirmParams: { return_url: order.return_url },
						redirect: 'if_required',
					} );
					if ( error ) {
						throw new Error();
					}
					window.location.assign( order.return_url );
				} catch {
					event.paymentFailed();
					status.textContent = config.errorText;
					status.hidden = false;
					// After entering confirmation, the payment outcome can be ambiguous.
					// Do not create another intent from this mount.
					if ( confirming ) {
						stopped = true;
						mount.hidden = true;
						verification.hidden = true;
					} else if ( widget !== undefined ) {
						turnstile.reset( widget );
					}
					submitting = false;
				}
			} );
			// Preserve layout while Stripe measures the mount and checks availability.
			mount.style.visibility = 'hidden';
			terms.hidden = verification.hidden = true;
			root.hidden = false;
			express.mount( mount );
		}

		form.addEventListener( 'input', refresh );
		jQuery( form ).on( 'show_variation hide_variation', refresh );
		refresh();
	}
}() );
