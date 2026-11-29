document.addEventListener( 'DOMContentLoaded', () => {
	const modal = document.getElementById( 'extrch-share-modal' );
	if ( ! modal ) {
		return;
	}

	const closeButton = modal.querySelector( '[data-modal-close]' );
	const nativeShare = modal.querySelector( '[data-share-native]' );
	const fallback = modal.querySelector( '[data-share-fallback]' );
	const copyButton = modal.querySelector( '[data-share-copy]' );
	const copyLabel = copyButton.textContent;
	let trigger;
	let previousOverflow;
	let shareUrl;
	let shareTitle;

	function trackShare( destination ) {
		const { extrchTrackingClickUrl: endpoint, extrchLinkPageId } =
			document.body.dataset;
		if ( ! endpoint ) {
			return;
		}
		const body = JSON.stringify( {
			click_type: 'share',
			link_page_id: extrchLinkPageId,
			share_destination: destination,
			source_url: window.location.href,
			destination_url: shareUrl,
		} );
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon(
				endpoint,
				new Blob( [ body ], { type: 'application/json' } )
			);
		} else {
			fetch( endpoint, {
				method: 'POST',
				body,
				headers: { 'Content-Type': 'application/json' },
				keepalive: true,
			} ).catch( () => {} );
		}
	}

	function openModal( button ) {
		if ( modal.hidden ) {
			previousOverflow = document.body.style.overflow;
		}
		trigger = button;
		shareUrl = button.dataset.shareUrl || window.location.href;
		shareTitle = button.dataset.shareTitle || document.title;
		modal.querySelector( '#extrch-share-modal-title' ).textContent =
			shareTitle;
		modal.querySelector( '[data-share-url]' ).textContent =
			shareUrl.replace( /^https?:\/\//, '' );

		const image = modal.querySelector( '[data-share-image]' );
		const profileUrl = document.querySelector(
			'.extrch-link-page-profile-img img'
		)?.src;
		image.hidden =
			! profileUrl ||
			/\/default\.(png|jpg|jpeg|gif)$/i.test( profileUrl );
		if ( ! image.hidden ) {
			image.src = profileUrl;
		}

		const url = encodeURIComponent( shareUrl );
		const title = encodeURIComponent( shareTitle );
		const urls = {
			facebook: `https://www.facebook.com/sharer/sharer.php?u=${ url }`,
			twitter: `https://twitter.com/intent/tweet?url=${ url }&text=${ title }`,
			linkedin: `https://www.linkedin.com/shareArticle?mini=true&url=${ url }&title=${ title }`,
			email: `mailto:?subject=${ title }&body=${ url }`,
		};
		fallback
			.querySelectorAll( '[data-share-option]' )
			.forEach( ( link ) => {
				link.href = urls[ link.dataset.shareOption ];
			} );
		nativeShare.hidden = ! navigator.share;
		fallback.hidden = !! navigator.share;
		modal.hidden = false;
		document.body.style.overflow = 'hidden';
		closeButton.focus();
	}

	function closeModal() {
		if ( modal.hidden ) {
			return;
		}
		modal.hidden = true;
		document.body.style.overflow = previousOverflow;
		copyButton.textContent = copyLabel;
		trigger.focus();
	}

	// Delegate so share controls in a freshly swapped tab work immediately.
	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest(
			'.extrch-share-trigger:not(.extrch-bell-page-trigger)'
		);
		if ( button ) {
			event.preventDefault();
			openModal( button );
		}
	} );
	closeButton.addEventListener( 'click', closeModal );
	modal
		.querySelector( '.ec-modal__backdrop' )
		.addEventListener( 'click', closeModal );
	document.addEventListener( 'keydown', ( event ) => {
		if ( modal.hidden ) {
			return;
		}
		if ( event.key === 'Escape' ) {
			event.preventDefault();
			closeModal();
		} else if ( event.key === 'Tab' ) {
			const controls = [
				...modal.querySelectorAll( 'button, a[href], input' ),
			].filter(
				( control ) =>
					! control.disabled && ! control.closest( '[hidden]' )
			);
			const edge = event.shiftKey ? controls[ 0 ] : controls.at( -1 );
			if ( edge === modal.ownerDocument.activeElement ) {
				event.preventDefault();
				( event.shiftKey ? controls.at( -1 ) : controls[ 0 ] ).focus();
			}
		}
	} );

	copyButton.addEventListener( 'click', async () => {
		trackShare( 'copy_link' );
		try {
			await navigator.clipboard.writeText( shareUrl );
			copyButton.textContent = 'Copied!';
		} catch {
			copyButton.textContent = 'Error';
		}
		setTimeout( () => {
			copyButton.textContent = copyLabel;
		}, 2000 );
	} );
	nativeShare
		.querySelector( 'button' )
		.addEventListener( 'click', async () => {
			try {
				trackShare( 'native' );
				await navigator.share( { title: shareTitle, url: shareUrl } );
				closeModal();
			} catch {
				// Leave the dialog open when native share is dismissed or fails.
			}
		} );
	fallback.querySelectorAll( '[data-share-option]' ).forEach( ( link ) => {
		link.addEventListener( 'click', () =>
			trackShare( link.dataset.shareOption )
		);
	} );
} );
