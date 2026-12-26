/**
 * GuestAttendanceForm — logged-out inline email step (extrachill#2293).
 *
 * Opens under the attendance button when a logged-out visitor taps Going /
 * I Was There / Check in. Posts to the extrachill-api guest attendance
 * adapter, which records the mark as pending until the confirm email is
 * opened. Turnstile markup is server-rendered by ec_render_turnstile_widget()
 * and rendered client-side through the network's explicit-render boot.
 *
 * The weekly digest checkbox is unchecked by default and only shown when the
 * event has a digest city.
 *
 * Uses theme classes only: button-primary, button-tertiary, button-medium,
 * notice, notice-success, notice-error, card.
 *
 * @package
 */

/**
 * WordPress dependencies
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

const noop = () => {};

/**
 * @param {Object}                 props                  Component properties.
 * @param {number}                 props.eventId          Event post ID.
 * @param {number}                 props.blogId           Events blog ID.
 * @param {string}                 props.endpoint         Guest attendance REST URL.
 * @param {string}                 props.turnstileHtml    Server-rendered Turnstile widget.
 * @param {string}                 props.digestCity       City name for the digest opt-in, or ''.
 * @param {string}                 props.analyticsContext Optional path attribution.
 * @param {boolean}                props.autoFocusEmail   Focus the email input when the form opens.
 * @param {string}                 props.label            Optional email label when the offer supplies its own copy.
 * @param {string}                 props.submitLabel      Optional submit button copy.
 * @param {() => void}             props.onLogin          Fallback to the login continuation.
 * @param {(step: string) => void} props.onStep           Told each step reached: viewed|started|failed. Keep it stable.
 */
const GuestAttendanceForm = ( {
	eventId,
	blogId,
	endpoint,
	turnstileHtml,
	digestCity,
	analyticsContext,
	autoFocusEmail = true,
	label,
	submitLabel,
	onLogin,
	onStep = noop,
} ) => {
	const formRef = useRef( null );
	const emailRef = useRef( null );
	const [ email, setEmail ] = useState( '' );
	const [ digest, setDigest ] = useState( false );
	const [ sending, setSending ] = useState( false );
	const [ done, setDone ] = useState( false );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( autoFocusEmail ) {
			emailRef.current?.focus();
		}
	}, [ autoFocusEmail ] );

	useEffect( () => {
		if ( turnstileHtml && typeof window.ecTurnstileBoot === 'function' ) {
			window.ecTurnstileBoot();
		}
	}, [ turnstileHtml ] );

	// Viewed: the email field is at least half on screen in a visible tab. A
	// ticket click usually hides this tab, so wait for the visitor's return.
	useEffect( () => {
		if ( done || typeof window.IntersectionObserver !== 'function' ) {
			return;
		}
		let onScreen = false;
		const check = () => {
			if ( onScreen && document.visibilityState === 'visible' ) {
				onStep( 'viewed' );
			}
		};
		const observer = new window.IntersectionObserver(
			( entries ) => {
				onScreen =
					entries[ entries.length - 1 ].intersectionRatio >= 0.5;
				check();
			},
			{ threshold: 0.5 }
		);
		observer.observe( emailRef.current );
		document.addEventListener( 'visibilitychange', check );
		return () => {
			observer.disconnect();
			document.removeEventListener( 'visibilitychange', check );
		};
	}, [ done, onStep ] );

	const handleSubmit = ( event ) => {
		event.preventDefault();
		if ( sending || done ) {
			return;
		}

		const tokenField = formRef.current?.querySelector(
			'[name="cf-turnstile-response"]'
		);
		const data = {
			email,
			digest_opt_in: digest,
			turnstile_response: tokenField ? tokenField.value : '',
		};
		if ( blogId ) {
			data.blog_id = blogId;
		}
		if ( analyticsContext ) {
			data.analytics_context = analyticsContext;
		}

		setSending( true );
		setError( '' );
		apiFetch( { url: endpoint, method: 'POST', data } )
			.then( () => {
				setSending( false );
				setDone( true );
			} )
			.catch( ( err ) => {
				onStep( 'failed' );
				setSending( false );
				setError(
					( err && err.message ) ||
						__(
							'Something went wrong. Check your email address and try again.',
							'extrachill-users'
						)
				);
				if ( window.turnstile && tokenField ) {
					window.turnstile.reset?.();
				}
			} );
	};

	if ( done ) {
		return (
			<div className="notice notice-success" role="status">
				{ __(
					'Check your inbox for the show details. Tap Count me in to save the show.',
					'extrachill-users'
				) }
			</div>
		);
	}

	const emailId = `ec-attendance-guest-email-${ eventId }`;
	const digestId = `ec-attendance-guest-digest-${ eventId }`;

	return (
		<form
			ref={ formRef }
			className="card"
			onSubmit={ handleSubmit }
			noValidate
		>
			<label htmlFor={ emailId }>
				{ label ||
					__(
						'Enter your email and we will remind you before the show.',
						'extrachill-users'
					) }
			</label>
			<input
				ref={ emailRef }
				id={ emailId }
				type="email"
				name="email"
				autoComplete="email"
				data-ec-email-typo=""
				placeholder={ __( 'you@example.com', 'extrachill-users' ) }
				required
				value={ email }
				onChange={ ( e ) => {
					setEmail( e.target.value );
					onStep( 'started' );
				} }
			/>
			<span aria-live="polite" data-ec-email-typo-hint="" />
			{ digestCity && (
				<label htmlFor={ digestId }>
					<input
						id={ digestId }
						type="checkbox"
						name="digest_opt_in"
						checked={ digest }
						onChange={ ( e ) => setDigest( e.target.checked ) }
					/>{ ' ' }
					{ sprintf(
						/* translators: %s: City name. */
						__(
							'Also email me upcoming shows in %s once a week',
							'extrachill-users'
						),
						digestCity
					) }
				</label>
			) }
			{ turnstileHtml && (
				<div dangerouslySetInnerHTML={ { __html: turnstileHtml } } />
			) }
			<button
				type="submit"
				className="button-primary button-medium"
				disabled={ sending }
			>
				{ sending
					? __( 'Sending…', 'extrachill-users' )
					: submitLabel || __( 'Remind me', 'extrachill-users' ) }
			</button>{ ' ' }
			<button
				type="button"
				className="button-tertiary button-medium"
				onClick={ onLogin }
			>
				{ __( 'Log in instead', 'extrachill-users' ) }
			</button>
			{ error && (
				<div className="notice notice-error" role="alert">
					{ error }
				</div>
			) }
		</form>
	);
};

export default GuestAttendanceForm;
