/**
 * New Topic Modal
 *
 * Handles modal open/close and accessibility.
 */
( function () {
	'use strict';

	const modal = document.getElementById( 'new-topic-modal' );
	if ( ! modal ) {
		return;
	}

	const modalTrigger = document.getElementById( 'new-topic-modal-trigger' );
	const closeButton = modal.querySelector( '[data-modal-close]' );
	const backdrop = modal.querySelector( '.ec-modal__backdrop' );

	let activeTrigger = null;

	function showModal( triggerEl ) {
		activeTrigger = triggerEl;

		modal.hidden = false;
		document.body.classList.add( 'new-topic-modal-open' );

		const firstInput = modal.querySelector(
			'input[type="text"]:not(:disabled), textarea:not(:disabled)'
		);
		( firstInput || closeButton )?.focus();

		document.addEventListener( 'keydown', trapFocus );
	}

	function openModal( e ) {
		e.preventDefault();
		showModal( e.currentTarget );
	}

	function closeModal() {
		modal.hidden = true;
		document.body.classList.remove( 'new-topic-modal-open' );
		document.removeEventListener( 'keydown', trapFocus );

		if ( activeTrigger ) {
			activeTrigger.focus();
		}

		activeTrigger = null;
	}

	function trapFocus( e ) {
		if ( e.key !== 'Tab' ) {
			if (
				e.key === 'Escape' &&
				! document.documentElement.classList.contains(
					'blocks-everywhere-editor-is-fullscreen'
				)
			) {
				closeModal();
			}
			return;
		}

		const focusableElements = Array.from(
			modal.querySelectorAll(
				'button, [href], input:not([type="hidden"]), select, textarea, [tabindex]'
			)
		).filter(
			( element ) =>
				element.tabIndex >= 0 &&
				! element.matches( ':disabled' ) &&
				element.getClientRects().length > 0
		);
		const firstElement = focusableElements[ 0 ];
		const lastElement = focusableElements[ focusableElements.length - 1 ];

		const { activeElement } = modal.ownerDocument;

		if ( e.shiftKey && activeElement === firstElement ) {
			lastElement.focus();
			e.preventDefault();
			return;
		}

		if ( ! e.shiftKey && activeElement === lastElement ) {
			firstElement.focus();
			e.preventDefault();
		}
	}

	if ( modalTrigger ) {
		modalTrigger.addEventListener( 'click', openModal );
	}

	if ( closeButton ) {
		closeButton.addEventListener( 'click', closeModal );
	}

	backdrop?.addEventListener( 'click', closeModal );

	if ( modal.dataset.autoOpen === 'true' ) {
		showModal( modalTrigger );
	}
} )();
