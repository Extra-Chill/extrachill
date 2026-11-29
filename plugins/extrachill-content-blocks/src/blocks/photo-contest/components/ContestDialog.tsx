/**
 * WordPress dependencies
 */
import { useEffect, useRef } from '@wordpress/element';

/**
 * External dependencies
 */
import type { ReactNode } from 'react';

export function ContestDialog( {
	open,
	onClose,
	children,
}: {
	open: boolean;
	onClose: () => void;
	children: ReactNode;
} ) {
	const ref = useRef< HTMLDialogElement | null >( null );
	useEffect( () => {
		const dialog = ref.current;
		if ( open && dialog && ! dialog.open ) {
			dialog.showModal();
		} else if ( ! open && dialog?.open ) {
			dialog.close();
		}
	}, [ open ] );
	return (
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions -- Backdrop clicks are pointer-only; the native dialog supports Escape and a close button.
		<dialog
			ref={ ref }
			className="extrachill-blocks-photo-contest-dialog"
			aria-label="Photo contest"
			onClose={ onClose }
			onCancel={ ( event ) => {
				event.preventDefault();
				onClose();
			} }
			onClick={ ( event ) => {
				if ( event.target !== event.currentTarget ) {
					return;
				}
				const rect = event.currentTarget.getBoundingClientRect();
				if (
					event.clientX < rect.left ||
					event.clientX > rect.right ||
					event.clientY < rect.top ||
					event.clientY > rect.bottom
				) {
					onClose();
				}
			} }
		>
			<button
				type="button"
				className="button-tertiary button-small extrachill-blocks-photo-contest-dialog-close"
				aria-label="Close"
				onClick={ onClose }
			>
				×
			</button>
			{ children }
		</dialog>
	);
}
