( function () {
	const config = window.ecOutboundTracking;
	if ( ! config ) {
		return;
	}

	// Hosts that belong to the Extra Chill network — a click to any of these is
	// an INTERNAL hop (attributed by network_click for plain links), never an
	// outbound exit. Lower-cased for case-insensitive comparison.
	const networkHosts = ( config.networkHosts || [] ).map( function ( h ) {
		return String( h ).toLowerCase();
	} );

	function isNetworkHost( host ) {
		host = String( host ).toLowerCase();
		for ( let i = 0; i < networkHosts.length; i++ ) {
			const nh = networkHosts[ i ];
			// Exact match or a subdomain of a network host.
			if ( host === nh || host.endsWith( '.' + nh ) ) {
				return true;
			}
		}
		return false;
	}

	function sendOutboundClick( destUrl, destHost ) {
		const payload = {
			click_type: 'outbound',
			source_url: window.location.origin + window.location.pathname,
			destination_url: destUrl,
			dest_host: destHost,
		};

		const data = JSON.stringify( payload );

		if ( navigator.sendBeacon ) {
			navigator.sendBeacon(
				config.endpoint,
				new Blob( [ data ], { type: 'application/json' } )
			);
		} else {
			fetch( config.endpoint, {
				method: 'POST',
				body: data,
				headers: { 'Content-Type': 'application/json' },
				keepalive: true,
			} );
		}
	}

	// Sends {"input": {...}} to a wp-abilities/v1 .../run endpoint — the same
	// shape view-tracking.js uses for extrachill/track-page-view. cta_click and
	// form_submit are REST-visible abilities (extrachill/track-cta-click,
	// extrachill/track-form-submit), not the extrachill-api /analytics/click
	// route the outbound click above uses.
	function sendAbility( endpoint, input ) {
		if ( ! endpoint ) {
			return;
		}

		const data = JSON.stringify( { input } );

		if ( navigator.sendBeacon ) {
			navigator.sendBeacon(
				endpoint,
				new Blob( [ data ], { type: 'application/json' } )
			);
		} else {
			fetch( endpoint, {
				method: 'POST',
				body: data,
				headers: { 'Content-Type': 'application/json' },
				keepalive: true,
			} );
		}
	}

	document.addEventListener(
		'extrachill:event-submission-step',
		( event ) => {
			const input = {
				source_url: window.location.origin + window.location.pathname,
			};
			if ( typeof event.detail?.reason === 'string' ) {
				input.reason = event.detail.reason;
			}
			sendAbility( config.submissionStepEndpoint, input );
		}
	);

	// The logged-out attendance UI (extrachill-users) announces that it showed
	// its login/signup gate. Only the closed attendance_login_prompted fields
	// are forwarded; the server rejects anything else.
	document.addEventListener(
		'extrachill:attendance-login-prompted',
		( event ) => {
			const detail = event.detail || {};
			const input = {
				event_id: detail.event_id,
				blog_id: detail.blog_id,
				timing: detail.timing,
				action: detail.action,
				source_url: window.location.origin + window.location.pathname,
			};
			if ( typeof detail.context === 'string' && detail.context ) {
				input.context = detail.context;
			}
			sendAbility( config.attendancePromptEndpoint, input );
		}
	);

	// Any design-system button class, an explicitly-tracked element, or a
	// submit control — the last covers forms whose "button" has no design-
	// system class at all (still a real call to action). See RULES.md for the
	// canonical button classes.
	const CTA_SELECTOR =
		'.button-primary, .button-secondary, .button-tertiary, .button-danger, [data-ec-track], button[type="submit"], input[type="submit"]';
	const LANDMARK_TAGS = [ 'HEADER', 'MAIN', 'FOOTER', 'NAV', 'ASIDE' ];

	// wp-admin (including the block editor, which renders inside wp-admin) is
	// never a public CTA surface.
	function isExcludedContext() {
		return window.location.pathname.indexOf( '/wp-admin' ) === 0;
	}

	// A click/submit inside an editable region (post content editor, inline
	// rich-text field) is authoring activity, not a reader's call-to-action
	// click. Checks the `contenteditable` attribute directly rather than the
	// `isContentEditable` IDL property, which real browsers compute from it
	// but some DOM test environments do not.
	function isContentEditableContext( el ) {
		return !! (
			el.closest &&
			el.closest( '[contenteditable]:not([contenteditable="false"])' )
		);
	}

	// The nearest ancestor's explicit data-ec-track-placement wins over the
	// nearest HTML5 landmark tag.
	function resolvePlacement( el ) {
		let node = el;
		while ( node ) {
			if (
				node.hasAttribute &&
				node.hasAttribute( 'data-ec-track-placement' )
			) {
				const explicitPlacement = node
					.getAttribute( 'data-ec-track-placement' )
					.trim();
				if ( explicitPlacement ) {
					return explicitPlacement.slice( 0, 40 );
				}
			}
			node = node.parentElement;
		}

		node = el;
		while ( node ) {
			if ( LANDMARK_TAGS.indexOf( node.nodeName ) !== -1 ) {
				return node.nodeName.toLowerCase();
			}
			node = node.parentElement;
		}

		return 'other';
	}

	// Controls whose own text is a meaningful CTA label. Text-entry inputs are
	// deliberately absent: their value is user-typed (an email address, a
	// name) and must never become a label.
	const CONTROL_SELECTOR =
		'a[href], button, input[type="submit"], input[type="button"], input[type="reset"], input[type="image"], [role="button"]';

	// Live-region / status copy ("Subscribing...", validation errors) is UI
	// feedback, not part of a control's name.
	const STATUS_SELECTOR = '[aria-live], [role="status"], [role="alert"]';

	const HEADING_SELECTOR = 'h1, h2, h3, h4, h5, h6';

	function normalizeLabel( text ) {
		return String( text || '' )
			.replace( /\s+/g, ' ' )
			.trim()
			.slice( 0, 80 );
	}

	function isControl( el ) {
		return !! ( el && el.matches && el.matches( CONTROL_SELECTOR ) );
	}

	// Text content with live-region/status descendants removed.
	function visibleText( el ) {
		if ( ! el.querySelector || ! el.querySelector( STATUS_SELECTOR ) ) {
			return el.textContent || '';
		}
		const clone = el.cloneNode( true );
		clone.querySelectorAll( STATUS_SELECTOR ).forEach( ( node ) => {
			node.remove();
		} );
		return clone.textContent || '';
	}

	// Explicit naming attributes: data-ec-track-label, then aria-label.
	function explicitLabel( el ) {
		if ( ! el.getAttribute ) {
			return '';
		}
		return normalizeLabel(
			el.getAttribute( 'data-ec-track-label' ) ||
				el.getAttribute( 'aria-label' ) ||
				''
		);
	}

	function headingLabel( el ) {
		const heading =
			el.querySelector && el.querySelector( HEADING_SELECTOR );
		return heading ? normalizeLabel( visibleText( heading ) ) : '';
	}

	// The label of a single control: explicit attributes, then a heading
	// inside it (card links wrap a title plus description copy), then its own
	// text minus any status copy.
	function resolveLabel( el ) {
		const explicit = explicitLabel( el );
		if ( explicit ) {
			return explicit;
		}
		if ( el.tagName === 'INPUT' ) {
			return normalizeLabel( el.value || el.getAttribute( 'value' ) );
		}
		return headingLabel( el ) || normalizeLabel( visibleText( el ) );
	}

	// A non-control container (form, card wrapper, aside) never contributes
	// its full text: only an explicit label or a heading inside it.
	function resolveContainerLabel( el ) {
		return explicitLabel( el ) || headingLabel( el );
	}

	// host+path only — query string and fragment stripped. Falls back to the
	// current page when the element has no usable href (a <button> that
	// triggers JS, or a submit control with no separate destination).
	function resolveDest( el ) {
		const href = el.getAttribute && el.getAttribute( 'href' );
		if ( href ) {
			try {
				const url = new URL( href, window.location.href );
				if ( url.protocol === 'http:' || url.protocol === 'https:' ) {
					return ( url.host + url.pathname ).slice( 0, 512 );
				}
			} catch {
				// Fall through to the current-page destination below.
			}
		}
		return ( window.location.host + window.location.pathname ).slice(
			0,
			512
		);
	}

	function trackCtaClick( target ) {
		if ( ! config.ctaEndpoint || isExcludedContext() ) {
			return;
		}

		const el = target.closest ? target.closest( CTA_SELECTOR ) : null;
		if ( ! el || isContentEditableContext( el ) ) {
			return;
		}

		let trackAttr = el.getAttribute && el.getAttribute( 'data-ec-track' );
		if ( 'off' === trackAttr ) {
			return;
		}

		// The element the label and destination come from. When the match is
		// a container (data-ec-track on a form/card/wrapper), use the nearest
		// control between the click target and that container.
		let control = el;
		let label = '';
		if ( isControl( el ) ) {
			label = resolveLabel( el );
			// A control without its own id inherits a tracked container's id,
			// so clicks on a form's submit button keep the form's CTA id.
			if ( ! trackAttr && el.parentElement ) {
				const container = el.parentElement.closest( '[data-ec-track]' );
				const containerAttr =
					container && container.getAttribute( 'data-ec-track' );
				if ( containerAttr && 'off' !== containerAttr ) {
					trackAttr = containerAttr;
				}
			}
		} else {
			const inner = target.closest( CONTROL_SELECTOR );
			if ( inner && inner !== el && el.contains( inner ) ) {
				control = inner;
				label = resolveLabel( inner );
			} else {
				label = resolveContainerLabel( el );
			}
		}

		// No short, attributable label (e.g. a click on a form's email field
		// with no named container) — skip rather than leak container text.
		if ( ! label ) {
			return;
		}

		const input = {
			label,
			dest: resolveDest( control ),
			placement: resolvePlacement( el ),
			route: config.route || 'other',
			source_url: window.location.origin + window.location.pathname,
		};
		if ( trackAttr ) {
			input.cta_override = trackAttr.trim().slice( 0, 80 );
		}

		sendAbility( config.ctaEndpoint, input );
	}

	function trackFormSubmit( form ) {
		if ( ! config.formEndpoint || isExcludedContext() ) {
			return;
		}
		if ( ! form || form.nodeName !== 'FORM' ) {
			return;
		}
		if ( isContentEditableContext( form ) ) {
			return;
		}

		const trackAttr =
			form.getAttribute && form.getAttribute( 'data-ec-track' );
		if ( 'off' === trackAttr ) {
			return;
		}

		// Priority: explicit data-ec-track, then id, then name. A form with
		// none of the three has no stable identity worth reporting on — skip
		// it rather than write an anonymous, indistinguishable form_submit row.
		const name = (
			trackAttr ||
			form.id ||
			form.getAttribute( 'name' ) ||
			''
		).trim();
		if ( ! name ) {
			return;
		}

		sendAbility( config.formEndpoint, {
			form: name.slice( 0, 80 ),
			placement: resolvePlacement( form ),
			route: config.route || 'other',
			source_url: window.location.origin + window.location.pathname,
		} );
	}

	// The post body. Links here are crosslinks we place on purpose, so a click
	// on one is the crosslink-density signal (#1436).
	const CONTENT_SELECTOR = '.entry-content';

	function isRestDestination( url ) {
		const prefix = config.restPrefix || '/wp-json/';
		return (
			url.pathname.indexOf( prefix ) === 0 ||
			( url.searchParams && url.searchParams.has( 'rest_route' ) )
		);
	}

	function trackContentLinkClick( anchorEl, url ) {
		if (
			! config.contentEndpoint ||
			! config.postId ||
			! config.proof ||
			isExcludedContext() ||
			isContentEditableContext( anchorEl ) ||
			! anchorEl.closest ||
			! anchorEl.closest( CONTENT_SELECTOR ) ||
			'off' === anchorEl.getAttribute( 'data-ec-track' )
		) {
			return;
		}

		// Same-page fragment jumps (table of contents, footnotes) are not links
		// to other content.
		if (
			url.host === window.location.host &&
			url.pathname === window.location.pathname
		) {
			return;
		}

		// REST endpoints (e.g. ticket redirects) are actions, not content.
		if ( isRestDestination( url ) ) {
			return;
		}

		sendAbility( config.contentEndpoint, {
			post_id: config.postId,
			proof: config.proof,
			dest_host: url.hostname,
			dest_path: url.pathname.slice( 0, 512 ),
			label: resolveLabel( anchorEl ),
			source_url: window.location.origin + window.location.pathname,
		} );
	}

	// Delegated capture: one listener on the document catches clicks on any
	// element, including ones added after load. Capture phase so we record the
	// intent before any navigation handler can swallow it. Outbound-click
	// detection (anchor to an off-network host) and cta_click detection (any
	// design-system button / explicitly-tracked element) run independently in
	// the SAME listener — an off-network design-system button can fire both
	// events, which is intended.
	document.addEventListener(
		'click',
		function ( event ) {
			if (
				config.endpoint ||
				config.networkEndpoint ||
				config.contentEndpoint
			) {
				// Resolve the anchor the click landed on (could be a child element).
				let anchorEl = event.target;
				while ( anchorEl && anchorEl.nodeName !== 'A' ) {
					anchorEl = anchorEl.parentElement;
				}
				if ( anchorEl && anchorEl.href ) {
					// Only http(s) links resolve to a destination host worth tracking.
					let url;
					try {
						url = new URL( anchorEl.href, window.location.href );
					} catch {
						url = null;
					}
					if (
						url &&
						( url.protocol === 'http:' ||
							url.protocol === 'https:' )
					) {
						const host = url.hostname;
						if ( host && isNetworkHost( host ) ) {
							trackContentLinkClick( anchorEl, url );
						}
						if (
							host &&
							! isNetworkHost( host ) &&
							config.endpoint
						) {
							sendOutboundClick(
								url.origin + url.pathname,
								host
							);
						} else if (
							isNetworkHost( host ) &&
							url.host !== window.location.host &&
							! isExcludedContext() &&
							! isContentEditableContext( anchorEl ) &&
							! event.target.closest( CTA_SELECTOR ) &&
							! anchorEl.closest( '.ec-cross-site-link' )
						) {
							sendAbility( config.networkEndpoint, {
								dest_host: host,
								dest_path: url.pathname.slice( 0, 512 ),
								label: resolveLabel( anchorEl ),
								placement: resolvePlacement( anchorEl ),
								route: config.route || 'other',
								source_url:
									window.location.origin +
									window.location.pathname,
							} );
						}
					}
				}
			}

			trackCtaClick( event.target );
		},
		true
	);

	// A second delegated listener, but for a DIFFERENT event type (submit, not
	// click) — form_submit has no click-based equivalent, so this cannot be
	// folded into the click listener above.
	document.addEventListener(
		'submit',
		function ( event ) {
			trackFormSubmit( event.target );
		},
		true
	);
} )();
