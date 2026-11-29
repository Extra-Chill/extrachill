/**
 * Handles Link Page subscribe forms (endpoint supplied by the host site).
 * Uses REST API for form submission.
 */

document.addEventListener( 'DOMContentLoaded', function () {
	const subscribeModal = document.getElementById( 'extrch-subscribe-modal' );
	const subscribeIconTrigger = document.querySelector(
		'.extrch-subscribe-icon-trigger'
	);
	const modalCloseButton = subscribeModal
		? subscribeModal.querySelector( '[data-modal-close]' )
		: null;
	const modalOverlay = subscribeModal
		? subscribeModal.querySelector( '.ec-modal__backdrop' )
		: null;
	const modalForm = subscribeModal
		? subscribeModal.querySelector( '#extrch-subscribe-form-modal' )
		: null;
	const subscribeForms = document.querySelectorAll(
		'.extrch-subscribe-form, [data-subscribe-form]'
	);

	let previousOverflow;
	let closeTimer;

	function closeSubscribeModal() {
		if ( ! subscribeModal || subscribeModal.hidden ) {
			return;
		}
		clearTimeout( closeTimer );
		subscribeModal.hidden = true;
		document.body.style.overflow = previousOverflow;
		if ( modalForm ) {
			modalForm.reset();
			const formMessage = modalForm.querySelector(
				'[data-subscribe-message]'
			);
			if ( formMessage ) {
				formMessage.textContent = '';
			}
		}
		subscribeIconTrigger?.focus();
	}

	if ( subscribeModal && subscribeIconTrigger ) {
		subscribeIconTrigger.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			if ( subscribeModal.hidden ) {
				previousOverflow = document.body.style.overflow;
			}
			subscribeModal.hidden = false;
			document.body.style.overflow = 'hidden';
			(
				modalForm?.querySelector( 'input[type="email"]' ) ||
				modalCloseButton
			)?.focus();
		} );
		modalCloseButton?.addEventListener( 'click', closeSubscribeModal );
		modalOverlay?.addEventListener( 'click', closeSubscribeModal );

		document.addEventListener( 'keydown', ( event ) => {
			if ( subscribeModal.hidden ) {
				return;
			}
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				closeSubscribeModal();
			} else if ( event.key === 'Tab' ) {
				const controls = [
					...subscribeModal.querySelectorAll(
						'button, a[href], input'
					),
				].filter(
					( control ) =>
						! control.disabled && ! control.closest( '[hidden]' )
				);
				const edge = event.shiftKey ? controls[ 0 ] : controls.at( -1 );
				if ( edge === subscribeModal.ownerDocument.activeElement ) {
					event.preventDefault();
					( event.shiftKey
						? controls.at( -1 )
						: controls[ 0 ]
					).focus();
				}
			}
		} );
	}

	function handleFormSubmission( event ) {
		event.preventDefault();

		const form = event.target;
		const formMessage = form.querySelector(
			'.extrch-form-message, [data-subscribe-message]'
		);
		const emailInput = form.querySelector( 'input[type="email"]' );

		if ( ! emailInput || ! emailInput.value ) {
			if ( formMessage ) {
				formMessage.textContent = 'Please enter your email address.';
				formMessage.style.color = 'red';
			}
			return;
		}

		const submitButton = form.querySelector( 'button[type="submit"]' );

		if ( submitButton ) {
			submitButton.disabled = true;
			submitButton.textContent = 'Subscribing...';
		}
		form.setAttribute( 'aria-busy', 'true' );
		if ( formMessage ) {
			formMessage.textContent = '';
			formMessage.style.color = '';
		}

		const subscribeApiUrl =
			form.dataset.subscribeApiUrl ||
			( document.body && document.body.dataset
				? document.body.dataset.extrchSubscribeApiUrl
				: '' );
		if ( ! subscribeApiUrl ) {
			if ( formMessage ) {
				formMessage.textContent =
					'Subscribing is temporarily unavailable.';
				formMessage.style.color = 'red';
			}
			if ( submitButton ) {
				submitButton.disabled = false;
				submitButton.textContent = 'Subscribe';
			}
			form.removeAttribute( 'aria-busy' );
			return;
		}

		fetch( subscribeApiUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
			},
			body: JSON.stringify( {
				email: emailInput.value,
			} ),
		} )
			.then( ( response ) => {
				if ( ! response.ok ) {
					return response
						.json()
						.then( ( err ) => Promise.reject( err ) );
				}
				return response.json();
			} )
			.then( ( data ) => {
				if ( formMessage ) {
					formMessage.textContent = data.message || 'Success!';
					formMessage.style.color = 'green';
				}
				form.reset();
				if (
					form === modalForm &&
					subscribeModal &&
					! subscribeModal.hidden
				) {
					clearTimeout( closeTimer );
					closeTimer = setTimeout( closeSubscribeModal, 2000 );
				}
			} )
			.catch( ( error ) => {
				if ( formMessage ) {
					formMessage.textContent =
						error.message || 'An unexpected error occurred.';
					formMessage.style.color = 'red';
				}
			} )
			.finally( () => {
				form.removeAttribute( 'aria-busy' );
				if ( submitButton ) {
					submitButton.disabled = false;
					submitButton.textContent = 'Subscribe';
				}
			} );
	}

	subscribeForms.forEach( function ( form ) {
		form.addEventListener( 'submit', handleFormSubmission );
	} );
} );
