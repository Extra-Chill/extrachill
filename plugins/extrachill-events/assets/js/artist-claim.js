/**
 * "Claim this artist" form on Events artist pages (extrachill#2232).
 *
 * The CTA itself is a plain POST form handled on the server, which decides
 * login vs claim. This script only runs the second step: when the visitor
 * returns with ?artist_claim=1 it reveals the claim form, then submits it to
 * POST /extrachill/v1/artist-claims, which forwards it to the artist site's
 * extrachill/submit-artist-claim ability (extrachill#2334). The REST nonce is
 * fetched at submit time so the cached page carries none. After a submitted
 * claim it shows the claim number and reveals the hidden "find rooms" next-step link; for an approved
 * claim, or a viewer who already manages the profile, it reveals the hidden
 * "Manage your profile" link to the artist manager instead.
 *
 * Several roots can share a page (single event pages, extrachill#2497); a
 * return opens only the root for the artist being claimed.
 */
( function () {
	'use strict';

	const config = window.ecArtistClaim || {};
	const messages = config.messages || {};
	const STATUS_CLASSES = [ 'notice-info', 'notice-success', 'notice-error' ];

	function setStatus( status, text, tone ) {
		STATUS_CLASSES.forEach( function ( name ) {
			status.classList.remove( name );
		} );
		status.classList.add( 'notice-' + tone );
		status.textContent = text;
		status.hidden = false;
	}

	function fetchNonce( url ) {
		return fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.ok ? response.text() : '';
			} )
			.then( function ( nonce ) {
				nonce = String( nonce || '' ).trim();
				return /^[a-f0-9]{10}$/.test( nonce ) ? nonce : '';
			} );
	}

	function revealManage( root, status ) {
		setStatus( status, messages.approved || '', 'success' );
		const manage = root.querySelector( '[data-artist-claim-manage]' );
		if ( manage ) {
			manage.hidden = false;
		}
	}

	function submitClaim( root, form, status ) {
		const input = form.querySelector( '[name="evidence_url"]' );
		const button = form.querySelector( 'button[type="submit"]' );
		const payload = {
			artist_term_id: parseInt(
				root.getAttribute( 'data-artist-term-id' ),
				10
			),
		};
		if ( input && input.value.trim() ) {
			payload.evidence_url = input.value.trim();
		}
		button.disabled = true;
		setStatus( status, messages.sending || '', 'info' );

		fetchNonce( root.getAttribute( 'data-nonce-url' ) )
			.then( function ( nonce ) {
				if ( ! nonce ) {
					const error = new Error( messages.login || '' );
					error.code = 'login';
					throw error;
				}
				return fetch( root.getAttribute( 'data-submit-url' ), {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( payload ),
				} );
			} )
			.then( function ( response ) {
				return response.json().then( function ( body ) {
					if ( ! response.ok ) {
						const error = new Error(
							( body && body.message ) || messages.failed || ''
						);
						error.code = body && body.code;
						throw error;
					}
					return body;
				} );
			} )
			.then( function ( body ) {
				form.hidden = true;
				// An approved claim (extrachill#2336): next step is the artist manager.
				if ( body && 'approved' === body.status ) {
					revealManage( root, status );
					return;
				}
				// The claim number lets the reviewer match an Instagram DM to the claim.
				setStatus(
					status,
					( messages.submitted || '' ).replace(
						'%d',
						String( ( body && body.id ) || '' )
					),
					'success'
				);
				// Next step: the server-rendered where-to-play link (extrachill#2332).
				const next = root.querySelector( '[data-artist-claim-next]' );
				if ( next ) {
					next.hidden = false;
				}
			} )
			.catch( function ( error ) {
				// Already a manager of the bound profile: send them to the manager.
				if ( error && 'artist_claim_membership_exists' === error.code ) {
					form.hidden = true;
					revealManage( root, status );
					return;
				}
				button.disabled = false;
				setStatus(
					status,
					( error && error.message ) || messages.failed || '',
					'error'
				);
			} );
	}

	/**
	 * The one root a claim return opens (extrachill#2497).
	 *
	 * A page can carry several CTAs (an event page lists each claimable
	 * artist). The flag may name a term ID; `1` means the page's own artist,
	 * the root with the `artist-claim` return anchor, or the only root.
	 *
	 * @param {Element[]} roots Every [data-artist-claim] root on the page.
	 * @param {string}    flag  Value of the claim query flag.
	 * @return {Element|null} The root to open.
	 */
	function targetRoot( roots, flag ) {
		if ( /^[1-9][0-9]*$/.test( flag ) ) {
			const match = roots.filter( function ( root ) {
				return root.getAttribute( 'data-artist-term-id' ) === flag;
			} );
			if ( match.length ) {
				return match[ 0 ];
			}
		}
		if ( '1' !== flag ) {
			return null;
		}
		const anchored = roots.filter( function ( root ) {
			return 'artist-claim' === root.id;
		} );
		if ( anchored.length ) {
			return anchored[ 0 ];
		}
		return 1 === roots.length ? roots[ 0 ] : null;
	}

	function openForm( root ) {
		const form = root.querySelector( '[data-artist-claim-form]' );
		const status = root.querySelector( '[data-artist-claim-status]' );
		if ( ! form || ! status ) {
			return;
		}
		const start = root.querySelector( '[data-artist-claim-start]' );
		if ( start ) {
			start.hidden = true;
		}
		form.hidden = false;
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			submitClaim( root, form, status );
		} );
		const field = form.querySelector( 'input' );
		if ( field ) {
			field.focus();
		}
	}

	function init() {
		const roots = Array.prototype.slice.call(
			document.querySelectorAll( '[data-artist-claim]' )
		);
		if ( ! roots.length ) {
			return;
		}
		const params = new URLSearchParams( window.location.search );
		// Only a logged-in return opens the form; a logged-out page keeps the CTA.
		if ( ! document.body.classList.contains( 'logged-in' ) ) {
			return;
		}
		const root = targetRoot(
			roots,
			String( params.get( config.flag || 'artist_claim' ) || '' )
		);
		if ( root ) {
			openForm( root );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
