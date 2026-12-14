/* global ecUsersEmailTypo */
/**
 * Advisory hint for opt-in guest email inputs. Use the server's exact domain
 * map locally; no extra request, no email disclosure, and no submit gate.
 */
( function () {
	'use strict';

	const selector = 'input[type="email"][data-ec-email-typo]';
	const { domains, label } = ecUsersEmailTypo;
	const hintedValues = new WeakMap();

	function getHint( input ) {
		const sibling = input?.nextElementSibling;
		return sibling?.matches( '[data-ec-email-typo-hint]' ) ? sibling : null;
	}

	function update( event ) {
		const input = event.target;
		if ( ! input.matches?.( selector ) ) {
			return;
		}

		const hint = getHint( input );
		if ( ! hint ) {
			return;
		}

		const email = input.value.trim();
		const at = email.lastIndexOf( '@' );
		const domain = email.slice( at + 1 ).toLowerCase();
		if (
			input.disabled ||
			! input.validity.valid ||
			at < 1 ||
			! Object.prototype.hasOwnProperty.call( domains, domain )
		) {
			hint.replaceChildren();
			return;
		}

		const suggestion = email.slice( 0, at + 1 ) + domains[ domain ];
		if ( hintedValues.get( input ) === email && hint.firstChild ) {
			return;
		}

		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button-tertiary button-small';
		button.textContent = label.replace( '%s', () => suggestion );
		button.addEventListener( 'click', () => {
			if ( input.disabled || input.value.trim() !== email ) {
				return;
			}
			// Use the native setter so React observes the input event too.
			Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set.call( input, suggestion );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.focus();
		} );
		hintedValues.set( input, email );
		hint.replaceChildren( button );
	}

	document.addEventListener( 'input', update );
	document.addEventListener( 'focusin', update );
	document.addEventListener( 'focusout', update );
	document.addEventListener(
		'submit',
		( event ) => {
			getHint(
				event.target.querySelector( selector )
			)?.replaceChildren();
		},
		true
	);
} )();
