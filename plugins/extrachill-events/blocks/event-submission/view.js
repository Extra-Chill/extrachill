( function () {
	const SELECTOR = '.ec-event-submission';
	// Track stable field names only; never include user-entered values.
	const fields = new Set( [
		'contact_name',
		'contact_email',
		'flyer',
		'event_title',
		'event_date',
		'event_time',
		'venue_name',
		'event_city',
		'event_lineup',
		'event_link',
		'notes',
	] );
	let started = false;

	const track = ( reason ) => {
		document.dispatchEvent(
			new CustomEvent( 'extrachill:event-submission-step', {
				detail: reason ? { reason } : {},
			} )
		);
	};

	const trackStart = () => {
		if ( ! started ) {
			started = true;
			track();
		}
	};

	const restNonceHeaders = ( nonce ) =>
		nonce ? { 'X-WP-Nonce': nonce } : {};

	const setStatus = ( el, message, isError = false ) => {
		if ( ! el ) {
			return;
		}
		el.textContent = message || '';
		el.classList.toggle( 'is-error', Boolean( isError ) );
	};

	const TURNSTILE_WAIT_MS = 15000;

	const initTurnstile = ( form ) => {
		const widget = form.querySelector( '[data-ec-event-turnstile]' );
		let widgetId;
		let token = '';
		let pending;

		const finish = ( response ) => {
			if ( ! pending ) {
				return false;
			}
			const { resolve, timer } = pending;
			pending = undefined;
			window.clearTimeout( timer );
			resolve( response );
			return true;
		};

		const fail = ( reason ) => {
			token = '';
			// Widget errors only block a submission if it was waiting for a token.
			if ( finish( '' ) ) {
				track( reason );
			}
		};

		const render = () => {
			if ( ! widget || ! window.turnstile || widgetId !== undefined ) {
				return;
			}
			try {
				widgetId = window.turnstile.render( widget, {
					sitekey: widget.dataset.sitekey,
					execution: 'render',
					appearance: widget.dataset.appearance,
					'refresh-expired': 'auto',
					'response-field': false,
					callback: ( response ) => {
						token = response;
						finish( response );
					},
					'expired-callback': () => {
						token = '';
					},
					'error-callback': ( code ) => {
						const value = String( code );
						fail(
							/^\d{6}$/.test( value )
								? `turnstile_error:${ value }`
								: 'turnstile_error:unknown'
						);
						return true;
					},
				} ) ?? undefined;
			} catch {
				fail( 'turnstile_refresh_failed' );
			}
		};

		const reset = () => {
			token = '';
			const field = form.querySelector(
				'input[name="cf-turnstile-response"]'
			);
			if ( field ) {
				field.value = '';
			}
			if ( widgetId === undefined ) {
				return;
			}
			try {
				// In render execution mode, reset starts a fresh challenge.
				window.turnstile.reset( widgetId );
			} catch {
				fail( 'turnstile_refresh_failed' );
			}
		};

		if ( widget ) {
			render();
			if ( widgetId === undefined && document.readyState !== 'complete' ) {
				// This view can run before the shared Cloudflare script loads.
				window.addEventListener(
					'load',
					() => {
						render();
						if ( pending && widgetId === undefined ) {
							fail( 'turnstile_missing' );
						}
					},
					{ once: true }
				);
			}
		}

		return {
			// Standard Turnstile response field: honoured when present (e.g. an
			// implicitly rendered widget or a solved token supplied by tooling).
			getToken: () =>
				token ||
				(
					form.querySelector( 'input[name="cf-turnstile-response"]' )
						?.value || ''
				).trim(),
			reset,
			scrollIntoView: () => {
				const target =
					widget || form.querySelector( '.ec-event-submission__turnstile' );
				target?.scrollIntoView?.( { block: 'center' } );
			},
			refresh: () =>
				new Promise( ( resolve ) => {
					pending = {
						resolve,
						timer: window.setTimeout(
							() => fail( 'turnstile_timeout' ),
							TURNSTILE_WAIT_MS
						),
					};
					if ( widgetId !== undefined ) {
						reset();
					} else {
						render();
						if (
							pending &&
							widgetId === undefined &&
							( ! widget || document.readyState === 'complete' )
						) {
							fail( 'turnstile_missing' );
						}
					}
				} ),
		};
	};

	const validateForm = ( form, isEmailFallback = false ) => {
		// A correction's fallback-only address must not block a normal retry.
		const contact = form.querySelector( '[data-ec-event-email-contact] input' );
		const wasDisabled = contact?.disabled;
		if ( contact ) {
			contact.disabled = ! isEmailFallback;
			contact.required = isEmailFallback;
		}
		// Keep native focus on the invalid field and track just the first blocker.
		const valid = form.reportValidity();
		const invalid = valid ? null : form.querySelector( ':invalid' );
		if ( contact ) {
			contact.disabled = wasDisabled;
			contact.required = false;
		}
		if ( valid ) {
			return true;
		}
		if ( fields.has( invalid?.name ) ) {
			track( `invalid_field:${ invalid.name }` );
		}
		return false;
	};

	const offerEmail = ( form ) => {
		const button = form.querySelector( '[data-ec-event-email]' );
		if ( button?.hidden ) {
			button.hidden = false;
			const contact = form.querySelector( '[data-ec-event-email-contact]' );
			if ( contact ) {
				contact.hidden = false;
				contact.querySelector( 'input' ).disabled = false;
			}
			track( 'email_fallback_offered' );
		}
	};

	// The server holds at most 2 MiB per flyer; phone photos are often larger.
	const HELD_FLYER_LIMIT = 2 * 1024 * 1024;
	const shrinkFlyer = async ( body ) => {
		const flyer = body.get( 'flyer' );
		if ( ! flyer?.type?.startsWith( 'image/' ) || flyer.size <= HELD_FLYER_LIMIT ) {
			return;
		}
		try {
			const image = await window.createImageBitmap( flyer );
			for ( const edge of [ 2400, 1600 ] ) {
				const scale = Math.min( 1, edge / Math.max( image.width, image.height ) );
				const canvas = document.createElement( 'canvas' );
				canvas.width = Math.round( image.width * scale );
				canvas.height = Math.round( image.height * scale );
				const context = canvas.getContext( '2d' );
				// JPEG has no transparency; use white instead of black behind it.
				context.fillStyle = '#fff';
				context.fillRect( 0, 0, canvas.width, canvas.height );
				context.drawImage( image, 0, 0, canvas.width, canvas.height );
				const blob = await new Promise( ( resolve ) => canvas.toBlob( resolve, 'image/jpeg', 0.85 ) );
				if ( blob && blob.size <= HELD_FLYER_LIMIT ) {
					body.set( 'flyer', blob, flyer.name.replace( /\.[^.]*$/, '' ) + '.jpg' );
					return;
				}
			}
		} catch {
			// Send the original; the server explains the size and type limits.
		}
	};

	const handleEmail = async ( form ) => {
		const endpoint = form.closest( SELECTOR )?.dataset.emailEndpoint;
		if ( ! endpoint || form.dataset.submitting === 'true' ) {
			return;
		}
		if ( ! validateForm( form, true ) ) {
			return;
		}
		const status = form.querySelector( '.ec-event-submission__status' );
		const button = form.querySelector( '[data-ec-event-email]' );
		const body = new FormData( form );
		body.delete( 'cf-turnstile-response' );
		form.dataset.submitting = 'true';
		button.disabled = true;
		setStatus( status, 'Sending your link…' );
		try {
			await shrinkFlyer( body );
			const response = await fetch( endpoint, { method: 'POST', credentials: 'same-origin', body } );
			const payload = await response.json().catch( () => ( {} ) );
			if ( ! response.ok || ! payload.sent ) {
				throw new Error( payload.message || 'Could not send your link. Please try again.' );
			}
			button.hidden = true;
			setStatus( status, form.querySelector( '[data-ec-event-email-contact]' )
				? 'Check your email. Open the link and press Confirm submission within one hour to send your correction for review.'
				: 'Check your email. Open the link and press Confirm submission within one hour to send your show for review.' );
		} catch ( error ) {
			setStatus( status, error.message, true );
		} finally {
			delete form.dataset.submitting;
			button.disabled = false;
		}
	};

	const handleSubmit = async ( event, turnstile ) => {
		event.preventDefault();

		const form = event.currentTarget;
		if ( form.dataset.submitting === 'true' ) {
			return;
		}

		const container = form.closest( SELECTOR );
		if ( ! container ) {
			return;
		}

		trackStart();
		if ( ! validateForm( form ) ) {
			return;
		}

		const statusEl = form.querySelector( '.ec-event-submission__status' );
		const endpoint = container.dataset.endpoint;
		const systemPrompt = container.dataset.systemPrompt;
		const successMessage =
			container.dataset.successMessage || 'Thanks for sending this in!';

		if ( ! endpoint ) {
			setStatus(
				statusEl,
				'Submission endpoint is not configured.',
				true
			);
			return;
		}

		form.dataset.submitting = 'true';
		let turnstileResponse = turnstile?.getToken();
		if ( turnstile && ! turnstileResponse ) {
			setStatus( statusEl, 'Verifying…' );
			turnstileResponse = await turnstile.refresh();
			if ( ! turnstileResponse ) {
				delete form.dataset.submitting;
				setStatus(
					statusEl,
					form.querySelector( '[data-ec-event-email]' )
						? 'The security check didn’t finish, but what you entered is still here. Submit again to retry, or request an email link to finish.'
						: 'The security check didn’t finish, but what you entered is still here. Submit again to retry, or sign in to skip the check.',
					true
				);
				offerEmail( form );
				turnstile.scrollIntoView();
				return;
			}
			// Details may have changed while the security check was running.
			if ( ! validateForm( form ) ) {
				delete form.dataset.submitting;
				setStatus( statusEl, '' );
				return;
			}
		}
		form.classList.add( 'is-loading' );
		setStatus( statusEl, 'Sending…' );

		const formData = new FormData( form );
		if ( form.querySelector( '[data-ec-event-email-contact]' ) ) {
			formData.delete( 'contact_email' );
		}
		if ( systemPrompt ) {
			formData.set( 'system_prompt', systemPrompt );
		}
		if ( turnstileResponse ) {
			formData.set( 'turnstile_response', turnstileResponse );
		}

		try {
			let nonce = container.dataset.restNonce;
			if ( container.dataset.member === '1' && ! nonce && container.dataset.nonceUrl ) {
				const refreshed = await fetch( container.dataset.nonceUrl, { credentials: 'same-origin', cache: 'no-store' } );
				const value = refreshed.ok ? ( await refreshed.text() ).trim() : '';
				nonce = /^[a-f0-9]{10}$/.test( value ) ? value : '';
			}
			const response = await fetch( endpoint, {
				method: 'POST',
				headers: restNonceHeaders( nonce ),
				credentials: 'same-origin',
				body: formData,
			} );

			const payload = await response.json().catch( () => ( {} ) );

			if ( ! response.ok ) {
				const verificationError = [ 'turnstile_missing', 'turnstile_missing_token', 'turnstile_failed' ].includes( payload?.code );
				if ( container.dataset.member === '1' && ( verificationError || [ 'rest_cookie_invalid_nonce', 'missing_contact' ].includes( payload?.code ) ) ) {
					delete container.dataset.restNonce;
					setStatus( statusEl, 'Your session expired. Your entries are still here. Sign in again, then press Send without reloading this form.', true );
					if ( statusEl && container.dataset.loginUrl ) {
						const link = document.createElement( 'a' );
						link.href = container.dataset.loginUrl;
						link.target = '_blank';
						link.rel = 'noopener noreferrer';
						link.textContent = 'Sign in (opens in a new tab)';
						statusEl.append( ' ', link );
					}
					return;
				}
				if ( verificationError ) {
					offerEmail( form );
				}
				const message =
					payload?.message ||
					'We could not process your submission. Please try again.';
				throw new Error( message );
			}

			form.reset();
			const emailButton = form.querySelector( '[data-ec-event-email]' );
			if ( emailButton ) {
				emailButton.hidden = true;
			}
			const contact = form.querySelector( '[data-ec-event-email-contact]' );
			if ( contact ) {
				contact.hidden = true;
				contact.querySelector( 'input' ).disabled = true;
			}
			setStatus( statusEl, successMessage, false );
			// Link the docs URL without rendering configurable messages as HTML.
			const docsUrl = 'https://docs.extrachill.com/selling-event-tickets/';
			if ( statusEl && successMessage.includes( docsUrl ) ) {
				const [ before, ...after ] = successMessage.split( docsUrl );
				const link = document.createElement( 'a' );
				link.href = docsUrl;
				link.textContent = docsUrl;
				statusEl.replaceChildren( before, link, after.join( docsUrl ) );
			}
		} catch ( error ) {
			setStatus(
				statusEl,
				error.message ||
					'Something went wrong. Please try again later.',
				true
			);
		} finally {
			turnstile?.reset();
			delete form.dataset.submitting;
			form.classList.remove( 'is-loading' );
		}
	};

	// ────────────────────────────────────────────────────────────────────
	// Qualified event-source import (extrachill-events#628)
	//
	// Sits on top of the manual form. When the user types a URL into the
	// import field, we probe it via `extrachill/v1/event-source/preview`
	// and, on success, swap the manual form for a confirmation panel
	// (events found + Submit for review). The manual form keeps working
	// independently when no URL is provided.
	// ────────────────────────────────────────────────────────────────────

	// Qualification may test a discovered calendar plus several bounded
	// candidates. Keep the request finite without racing the server's work.
	const urlImportTimeoutMs = 60000;

	const fetchJson = async ( url, body, nonce ) => {
		const controller = new AbortController();
		let result;
		const timer = setTimeout(
			() => controller.abort(),
			urlImportTimeoutMs
		);
		try {
			const response = await fetch( url, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Requested-With': 'XMLHttpRequest',
					...restNonceHeaders( nonce ),
				},
				credentials: 'same-origin',
				body: JSON.stringify( body || {} ),
				signal: controller.signal,
			} );
			const payload = await response.json().catch( ( err ) => {
				if ( controller.signal.aborted ) {
					throw err;
				}
				return {};
			} );
			result = { ok: response.ok, status: response.status, payload };
		} catch ( err ) {
			if ( ! controller.signal.aborted ) {
				throw err;
			}
			result = { ok: false, timedOut: true };
		} finally {
			clearTimeout( timer );
		}
		return result;
	};

	const renderConfirmationEvents = ( listEl, events ) => {
		listEl.innerHTML = '';
		( events || [] ).slice( 0, 5 ).forEach( ( evt ) => {
			const li = document.createElement( 'li' );
			const date = evt.startDate || '';
			const time = evt.startTime ? ` · ${ evt.startTime }` : '';
			const venue = evt.venue ? ` @ ${ evt.venue }` : '';
			li.textContent = `${ date }${ time }${ venue } — ${
				evt.title || ''
			}`.trim();
			listEl.appendChild( li );
		} );
	};

	const showManualForm = ( container ) => {
		const form = container.querySelector(
			'form.ec-event-submission__form'
		);
		if ( form ) {
			form.hidden = false;
		}
		return form;
	};

	const hideManualForm = ( container ) => {
		const form = container.querySelector(
			'form.ec-event-submission__form'
		);
		if ( form ) {
			form.hidden = true;
		}
	};

	const initUrlImport = ( container ) => {
		const wrap = container.querySelector(
			'.ec-event-submission__url-import'
		);
		if ( ! wrap ) {
			return;
		}
		const skipsReview = wrap.dataset.skipsReview === '1';

		const input = wrap.querySelector(
			'.ec-event-submission__url-import-input'
		);
		const confirmPanel = wrap.querySelector(
			'.ec-event-submission__url-import-confirm'
		);
		if ( ! input || ! confirmPanel ) {
			return; // Anonymous visitors see a join prompt, not import controls.
		}
		const tryBtn = wrap.querySelector(
			'.ec-event-submission__url-import-try'
		);
		const statusEl = wrap.querySelector(
			'.ec-event-submission__url-import-status'
		);
		const summaryEl = confirmPanel.querySelector(
			'.ec-event-submission__url-import-summary'
		);
		const eventsListEl = confirmPanel.querySelector(
			'.ec-event-submission__url-import-events'
		);
		const submitBtn = confirmPanel.querySelector(
			'.ec-event-submission__url-import-submit'
		);
		const cancelBtn = confirmPanel.querySelector(
			'.ec-event-submission__url-import-cancel'
		);

		const previewUrl = container.dataset.eventSourcePreview;
		const timeoutUrl = container.dataset.eventSourcePreviewTimeout;
		const submitUrl = container.dataset.eventSourceSubmit;
		const nonce = container.dataset.restNonce;

		const setState = ( state ) => {
			wrap.dataset.state = state;
		};

		const setUrlStatus = ( msg, isError = false ) => {
			statusEl.textContent = msg || '';
			statusEl.classList.toggle( 'is-error', Boolean( isError ) );
		};

		const resetConfirmation = () => {
			confirmPanel.hidden = true;
			summaryEl.textContent = '';
			eventsListEl.innerHTML = '';
		};

		let lastPrefilledLink = '';
		const handoffToManualForm = ( url, message ) => {
			const form = showManualForm( container );
			const link = form?.querySelector( '[name="event_link"]' );
			const addLink =
				link && ( ! link.value || link.value === lastPrefilledLink );
			if ( addLink ) {
				link.value = url;
				lastPrefilledLink = url;
			}
			setUrlStatus(
				`${ message }${ addLink ? " We've added the link below." : '' } Upload a flyer or enter the event details below.`,
				true
			);
			setState( 'error' );
			if ( form && ! form.contains( form.ownerDocument.activeElement ) ) {
				form.focus();
			}
		};

		const recordPreviewTimeout = async ( url, duration ) => {
			if ( ! timeoutUrl ) {
				return;
			}
			// Use a separate request: the aborted preview may still finish server-side.
			let source = '';
			try {
				const submitted = new URL( url );
				if ( [ 'http:', 'https:' ].includes( submitted.protocol ) ) {
					source = `${ submitted.origin }${ submitted.pathname }`;
				}
			} catch {
				// Still record the timeout if the input was not a parseable URL.
			}
			await fetch( timeoutUrl, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					...restNonceHeaders( nonce ),
				},
				credentials: 'same-origin',
				keepalive: true,
				body: JSON.stringify( {
					input: {
						url: source.length <= 4096 ? source : '',
						duration_ms: duration,
					},
				} ),
			} );
		};

		const runPreview = async () => {
			if ( tryBtn.disabled || submitBtn.disabled ) {
				return;
			}
			const url = ( input.value || '' ).trim();
			if ( ! url ) {
				setUrlStatus( 'Enter a URL to try.', true );
				return;
			}

			setState( 'loading' );
			setUrlStatus( 'Checking that page…' );
			resetConfirmation();
			tryBtn.disabled = true;

			const previewStartedAt = performance.now();
			try {
				const { ok, payload, status, timedOut } = await fetchJson(
					previewUrl,
					{ url },
					nonce
				);
				if ( timedOut || status === 504 ) {
					if ( timedOut ) {
						const duration = Math.round(
							performance.now() - previewStartedAt
						);
						recordPreviewTimeout( url, duration ).catch( () => {} );
					}
					handoffToManualForm(
						url,
						'Checking that page took too long.'
					);
					return;
				}
				if ( ! ok ) {
					const code = payload?.code || 'preview_failed';
					const message =
						payload?.message || 'We could not check that URL.';
					if ( code === 'url_already_tracked' ) {
						setUrlStatus(
							'This URL is already being tracked. Use the manual form below if you want to submit a single event.',
							true
						);
						setState( 'error' );
						showManualForm( container );
						return;
					}
					if ( code === 'no_events_found' ) {
						handoffToManualForm(
							url,
							"We couldn't read events from that page."
						);
						return;
					}
					setUrlStatus( message, true );
					setState( 'error' );
					showManualForm( container );
					return;
				}
				if ( payload?.existing_coverage?.covered ) {
					setUrlStatus(
						'This source is already covered by an existing import.',
						true
					);
					setState( 'error' );
					showManualForm( container );
					return;
				}
				if ( ! payload?.recurring_eligible ) {
					setUrlStatus(
						payload?.warnings?.[ 0 ] ||
							'This page is not eligible for a recurring import. Use the manual form below.',
						true
					);
					setState( 'error' );
					showManualForm( container );
					return;
				}

				const count = Number( payload?.events_found || 0 );
				const binding = payload?.recommended_binding || {};
				const sourceLabel =
					binding.name ||
					( payload?.source_kind === 'unknown'
						? 'an unclassified source'
						: `this ${ payload?.source_kind || 'source' }` );
				const nextStep = skipsReview
					? 'Add to the calendar?'
					: 'Submit for review?';
				summaryEl.textContent = payload?.handler_slug
					? `We can read posts from ${ sourceLabel } and will check them for shows on schedule. ${ nextStep }`
					: `Found ${ count } event${
							count === 1 ? '' : 's'
						} from ${ sourceLabel }. ${ nextStep }`;
				renderConfirmationEvents(
					eventsListEl,
					payload?.events_preview || []
				);
				confirmPanel.hidden = false;
				setUrlStatus( '' );
				setState( 'preview' );
				hideManualForm( container );
			} catch {
				setUrlStatus(
					'Something went wrong checking that URL. Try the manual form below.',
					true
				);
				setState( 'error' );
				showManualForm( container );
			} finally {
				tryBtn.disabled = false;
			}
		};

		const runSubmit = async () => {
			const url = ( input.value || '' ).trim();
			if ( ! url ) {
				return;
			}
			submitBtn.disabled = true;
			setUrlStatus( 'Submitting…' );

			try {
				const { ok, payload } = await fetchJson(
					submitUrl,
					{ url },
					nonce
				);
				if ( ! ok || ! payload?.success ) {
					const code = payload?.code || 'submit_failed';
					if ( code === 'url_already_tracked' ) {
						setUrlStatus(
							'This URL is already being tracked.',
							true
						);
					} else {
						setUrlStatus(
							payload?.message ||
								'Submission failed. Try the manual form below.',
							true
						);
					}
					setState( 'error' );
					showManualForm( container );
					return;
				}
				setUrlStatus(
					payload?.message ||
						"Submitted for review. We'll set up automatic imports if approved.",
					false
				);
				setState( 'submitted' );
				confirmPanel.hidden = true;
				input.disabled = true;
				tryBtn.disabled = true;
			} catch {
				setUrlStatus(
					'Something went wrong submitting that URL. Try the manual form below.',
					true
				);
				setState( 'error' );
				showManualForm( container );
			} finally {
				submitBtn.disabled = false;
			}
		};

		const cancelImport = () => {
			resetConfirmation();
			setState( 'idle' );
			setUrlStatus( '' );
			showManualForm( container );
		};

		tryBtn.addEventListener( 'click', runPreview );
		input.addEventListener( 'blur', () => {
			// Only auto-probe if there's a value and we haven't already
			// previewed/submitted.
			if ( wrap.dataset.state === 'idle' && input.value.trim() !== '' ) {
				runPreview();
			}
		} );
		input.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				runPreview();
			}
		} );
		submitBtn.addEventListener( 'click', runSubmit );
		cancelBtn.addEventListener( 'click', cancelImport );
	};

	// ────────────────────────────────────────────────────────────────────
	// Venue typeahead (extrachill-events#965)
	//
	// Suggests existing venues from the core `wp/v2/venue` term search as
	// the submitter types. Picking one records its term ID in the hidden
	// `venue_term_id` input, which the submission ability validates and the
	// upsert assigns directly, so a typo can't create a new venue term.
	// Editing the text after a pick clears the ID: free text still works
	// for venues we don't know yet.
	// ────────────────────────────────────────────────────────────────────
	const VENUE_MIN_CHARS = 2;
	const VENUE_DEBOUNCE_MS = 250;
	const VENUE_MAX_RESULTS = 8;

	const decodeEntities = ( value ) => {
		const el = document.createElement( 'textarea' );
		el.innerHTML = value || '';
		return el.value;
	};

	const venuePlace = ( venue ) =>
		[ venue?.meta?._venue_city, venue?.meta?._venue_state ]
			.filter( Boolean )
			.join( ', ' );

	// Venues in the city the submitter typed come first.
	const rankVenues = ( venues, city ) => {
		const wanted = ( city || '' ).trim().toLowerCase();
		if ( ! wanted ) {
			return venues;
		}
		const inCity = ( venue ) =>
			( venue?.meta?._venue_city || '' ).toLowerCase() === wanted;
		return [
			...venues.filter( inCity ),
			...venues.filter( ( venue ) => ! inCity( venue ) ),
		];
	};

	const initVenueTypeahead = ( container ) => {
		const searchUrl = container.dataset.venueSearch;
		const input = container.querySelector( 'input[name="venue_name"]' );
		const idInput = container.querySelector(
			'input[name="venue_term_id"]'
		);
		const list = container.querySelector(
			'.ec-event-submission__venue-suggestions'
		);
		if ( ! searchUrl || ! input || ! idInput || ! list ) {
			return;
		}
		const cityInput = container.querySelector( 'input[name="event_city"]' );

		let venues = [];
		let activeIndex = -1;
		let timer = null;
		let requestSeq = 0;

		const close = () => {
			list.hidden = true;
			list.innerHTML = '';
			venues = [];
			activeIndex = -1;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
		};

		const setActive = ( index ) => {
			const items = list.querySelectorAll( 'li' );
			items.forEach( ( item, i ) => {
				const active = i === index;
				item.classList.toggle( 'is-active', active );
				item.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			} );
			activeIndex = index;
			if ( index >= 0 && items[ index ] ) {
				input.setAttribute(
					'aria-activedescendant',
					items[ index ].id
				);
			} else {
				input.removeAttribute( 'aria-activedescendant' );
			}
		};

		const choose = ( venue ) => {
			input.value = decodeEntities( venue.name );
			idInput.value = String( venue.id );
			const city = venue?.meta?._venue_city;
			if ( cityInput && city && ! cityInput.value.trim() ) {
				cityInput.value = city;
			}
			close();
		};

		const render = () => {
			list.innerHTML = '';
			if ( ! venues.length ) {
				close();
				return;
			}
			venues.forEach( ( venue, index ) => {
				const item = document.createElement( 'li' );
				item.id = `${ list.id }-${ index }`;
				item.className = 'ec-event-submission__venue-suggestion';
				item.setAttribute( 'role', 'option' );
				item.setAttribute( 'aria-selected', 'false' );
				item.dataset.venueId = String( venue.id );

				const name = document.createElement( 'span' );
				name.textContent = decodeEntities( venue.name );
				item.appendChild( name );

				const place = venuePlace( venue );
				if ( place ) {
					const placeEl = document.createElement( 'span' );
					placeEl.className =
						'ec-event-submission__venue-suggestion-place';
					placeEl.textContent = place;
					item.appendChild( placeEl );
				}

				// mousedown fires before the input's blur closes the list.
				item.addEventListener( 'mousedown', ( e ) => {
					e.preventDefault();
					choose( venue );
				} );
				list.appendChild( item );
			} );
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			activeIndex = -1;
		};

		const search = async ( term ) => {
			const seq = ++requestSeq;
			const url = new URL( searchUrl, window.location.href );
			url.searchParams.set( 'search', term );
			url.searchParams.set( 'per_page', String( VENUE_MAX_RESULTS ) );
			url.searchParams.set( '_fields', 'id,name,meta' );
			try {
				const response = await fetch( url.toString(), {
					credentials: 'same-origin',
				} );
				const payload = response.ok ? await response.json() : [];
				if ( seq !== requestSeq ) {
					return;
				}
				venues = rankVenues(
					Array.isArray( payload ) ? payload : [],
					cityInput ? cityInput.value : ''
				);
				render();
			} catch {
				// Suggestions are a convenience; free text still submits.
				if ( seq === requestSeq ) {
					close();
				}
			}
		};

		input.addEventListener( 'input', () => {
			// Any edit after a pick means this is no longer that venue.
			idInput.value = '';
			window.clearTimeout( timer );
			const term = input.value.trim();
			if ( term.length < VENUE_MIN_CHARS ) {
				requestSeq++;
				close();
				return;
			}
			timer = window.setTimeout(
				() => search( term ),
				VENUE_DEBOUNCE_MS
			);
		} );

		input.addEventListener( 'keydown', ( e ) => {
			if ( list.hidden || ! venues.length ) {
				return;
			}
			if ( e.key === 'ArrowDown' ) {
				e.preventDefault();
				setActive( ( activeIndex + 1 ) % venues.length );
			} else if ( e.key === 'ArrowUp' ) {
				e.preventDefault();
				setActive(
					activeIndex <= 0 ? venues.length - 1 : activeIndex - 1
				);
			} else if ( e.key === 'Enter' && activeIndex >= 0 ) {
				e.preventDefault();
				choose( venues[ activeIndex ] );
			} else if ( e.key === 'Escape' ) {
				close();
			}
		} );

		input.addEventListener( 'blur', () => {
			window.clearTimeout( timer );
			requestSeq++;
			close();
		} );

		const form = input.closest( 'form' );
		if ( form ) {
			// A hidden input's value *is* its default, so form.reset() after
			// a successful submit would keep the last pick. Clear it here.
			form.addEventListener( 'reset', () => {
				idInput.value = '';
				close();
			} );
		}
	};

	const initForm = ( container ) => {
		const form = container.querySelector( 'form' );
		if ( ! form || form.dataset.ecSubmissionBound === 'true' ) {
			return;
		}

		form.dataset.ecSubmissionBound = 'true';
		form.noValidate = true;
		const turnstile = container.dataset.member === '1' ? null : initTurnstile( form );
		form.querySelector( '[data-ec-event-email]' )?.addEventListener( 'click', () => handleEmail( form ) );
		form.addEventListener( 'submit', ( event ) =>
			handleSubmit( event, turnstile )
		);
		const onEdit = ( event ) => {
			if ( fields.has( event.target.name ) ) {
				trackStart();
			}
		};
		form.addEventListener( 'input', onEdit );
		form.addEventListener( 'change', onEdit );
		initFlyerOptional( form );
	};

	/**
	 * A flyer alone is a valid submission (#986): while a file is selected,
	 * title and date stop being required; clearing it restores them.
	 *
	 * @param {HTMLFormElement} form Submission form.
	 */
	const initFlyerOptional = ( form ) => {
		const flyer = form.querySelector( 'input[type="file"][name="flyer"]' );
		if ( ! flyer ) {
			return;
		}
		const sync = () => {
			const hasFlyer = !! ( flyer.files && flyer.files.length );
			form.querySelectorAll( '[data-ec-flyer-optional]' ).forEach(
				( field ) => {
					field.required = ! hasFlyer;
				}
			);
			form.querySelectorAll( '[data-ec-flyer-optional-marker]' ).forEach(
				( marker ) => {
					marker.hidden = hasFlyer;
				}
			);
		};
		flyer.addEventListener( 'change', sync );
		sync();
	};

	/**
	 * Landing path cards (#987): after the in-page jump, put the cursor in
	 * the chosen form so the visitor can start typing straight away.
	 */
	const initLandingPaths = () => {
		document
			.querySelectorAll( '.ec-submit-landing__path[href^="#"]' )
			.forEach( ( link ) => {
				if ( link.dataset.ecLandingBound === 'true' ) {
					return;
				}
				link.dataset.ecLandingBound = 'true';
				link.addEventListener( 'click', () => {
					const target = document.getElementById(
						link.getAttribute( 'href' ).slice( 1 )
					);
					if ( ! target ) {
						return;
					}
					const field = target.querySelector(
						'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), a.button-primary'
					);
					if ( field ) {
						field.focus( { preventScroll: true } );
					}
				} );
			} );
	};

	const init = () => {
		initLandingPaths();
		document.querySelectorAll( SELECTOR ).forEach( ( container ) => {
			initForm( container );
			initUrlImport( container );
			initVenueTypeahead( container );
		} );
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
