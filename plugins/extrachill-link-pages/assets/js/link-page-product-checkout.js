/**
 * Inline product checkout for source-managed product links.
 *
 * Progressive enhancement over the product page link: a buy button reveals a
 * short form that runs the WooCommerce Store API flow against the snapshot's
 * Store API base (fresh cart via Cart-Token, add-item, checkout) and follows
 * payment_result.redirect_url to the hosted payment page. Any Store API
 * failure (including CORS) falls back to the product page link.
 */
( function () {
	'use strict';

	function request( api, path, token, body ) {
		const headers = { 'Content-Type': 'application/json' };
		if ( token ) {
			headers[ 'Cart-Token' ] = token;
		}
		return fetch( api + path, {
			method: body ? 'POST' : 'GET',
			headers,
			credentials: 'omit',
			body: body ? JSON.stringify( body ) : undefined,
		} ).then( function ( response ) {
			return response.json().then( function ( data ) {
				if ( ! response.ok ) {
					throw new Error(
						data && data.message
							? data.message
							: 'Store API request failed.'
					);
				}
				return {
					data,
					token: response.headers.get( 'Cart-Token' ) || token,
				};
			} );
		} );
	}

	function checkout( form ) {
		const api = form.dataset.storeApi.replace( /\/$/, '' );
		const fields = new FormData( form );
		const id = parseInt(
			fields.get( 'product_id' ) || form.dataset.productId,
			10
		);
		const address = {
			first_name: fields.get( 'first_name' ),
			last_name: fields.get( 'last_name' ),
			address_1: fields.get( 'address_1' ),
			city: fields.get( 'city' ),
			state: fields.get( 'state' ),
			postcode: fields.get( 'postcode' ),
			country: 'US',
		};
		return request( api, '/cart', '' )
			.then( function ( cart ) {
				return request( api, '/cart/add-item', cart.token, {
					id,
					quantity: 1,
				} );
			} )
			.then( function ( cart ) {
				return request( api, '/checkout', cart.token, {
					billing_address: Object.assign( {}, address, {
						email: fields.get( 'email' ),
					} ),
					shipping_address: address,
					payment_method: form.dataset.paymentMethod,
				} );
			} )
			.then( function ( result ) {
				const redirect =
					result.data &&
					result.data.payment_result &&
					result.data.payment_result.redirect_url;
				if ( ! redirect || ! /^https:\/\//.test( redirect ) ) {
					throw new Error( 'No payment redirect.' );
				}
				return redirect;
			} );
	}

	function init() {
		if (
			typeof window.fetch !== 'function' ||
			typeof window.FormData !== 'function'
		) {
			return;
		}
		document
			.querySelectorAll( '[data-link-page-buy]' )
			.forEach( function ( button ) {
				const panel = document.getElementById(
					button.getAttribute( 'aria-controls' )
				);
				if ( ! panel ) {
					return;
				}
				button.hidden = false;
				button.addEventListener( 'click', function () {
					panel.hidden = ! panel.hidden;
					button.setAttribute(
						'aria-expanded',
						panel.hidden ? 'false' : 'true'
					);
					if ( ! panel.hidden ) {
						panel.querySelector( 'select, input' )?.focus();
					}
				} );
			} );
		document
			.querySelectorAll( 'form[data-link-page-checkout]' )
			.forEach( function ( form ) {
				form.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					const submit = form.querySelector( '[type="submit"]' );
					const message = form.querySelector(
						'.extrch-form-message'
					);
					submit.disabled = true;
					message.textContent = 'Starting checkout…';
					checkout( form )
						.then( function ( redirect ) {
							window.location.assign( redirect );
						} )
						.catch( function () {
							// Store API unavailable (e.g. no CORS yet): use the product page.
							message.textContent = 'Opening the product page…';
							window.location.assign( form.dataset.productUrl );
						} );
				} );
			} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
