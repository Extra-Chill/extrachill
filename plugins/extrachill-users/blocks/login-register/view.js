/**
 * External dependencies
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
	BlockShell,
	BlockShellInner,
	Panel,
	ResponsiveTabs,
} from '@extrachill/components';
import '@extrachill/components/styles/components.scss';

export function GoogleButtons( { redirectUrl, registration = false, googleEnabled = true, githubUrl, appleUrl } ) {
	if ( ! googleEnabled && ! githubUrl && ! appleUrl ) {
		return null;
	}
	const buttonLabel = registration ? 'Sign up with Google' : 'Continue with Google';
	const googleText = registration ? 'signup_with' : 'continue_with';

	// When redirectUrl is set, this subsite is NOT the canonical Google
	// origin — render a styled link that sends the user to the canonical
	// login page instead of trying to render the GIS button here (which
	// would silently fail because GIS rejects origins not registered in
	// GCP). When redirectUrl is null, we're on the canonical origin and
	// the GIS button container is populated by google-signin.js.
	return (
		<>
			<div className="social-login-divider">
				<span>or</span>
			</div>
			<div className="social-login-buttons">
				{ googleEnabled && redirectUrl && (
					<a
						href={ redirectUrl }
						className="google-signin-button google-signin-button--redirect"
						role="button"
					>
						<span className="google-signin-button__icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 18 18" xmlns="http://www.w3.org/2000/svg">
								<path d="M17.64 9.205c0-.639-.057-1.252-.164-1.841H9v3.481h4.844a4.14 4.14 0 01-1.796 2.716v2.259h2.908c1.702-1.567 2.684-3.875 2.684-6.615z" fill="#4285F4"/>
								<path d="M9 18c2.43 0 4.467-.806 5.956-2.18l-2.908-2.259c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332A8.997 8.997 0 009 18z" fill="#34A853"/>
								<path d="M3.964 10.71A5.41 5.41 0 013.682 9c0-.593.102-1.17.282-1.71V4.958H.957A8.996 8.996 0 000 9c0 1.452.348 2.827.957 4.042l3.007-2.332z" fill="#FBBC05"/>
								<path d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0A8.997 8.997 0 00.957 4.958L3.964 7.29C4.672 5.163 6.656 3.58 9 3.58z" fill="#EA4335"/>
							</svg>
						</span>
						<span className="google-signin-button__label">{ buttonLabel }</span>
					</a>
				) }
				{ googleEnabled && ! redirectUrl && (
					<div className="google-signin-button" data-google-text={ googleText }></div>
				) }
				{ appleUrl && (
					<a href={ appleUrl } className="button-secondary button-medium apple-signin-button">
						<svg width="14" height="17" viewBox="0 0 14 17" aria-hidden="true" focusable="false">
							<path fill="currentColor" d="M11.6 9c0-2 1.7-3 1.8-3.1-1-1.4-2.5-1.6-3-1.6-1.3-.1-2.5.8-3.2.8-.7 0-1.7-.8-2.8-.7C3 4.4 1.7 5.2 1 6.5c-1.5 2.6-.4 6.4 1.1 8.5.7 1 1.5 2.2 2.6 2.1 1-.1 1.5-.7 2.7-.7s1.6.7 2.7.6c1.1 0 1.8-1 2.5-2 .8-1.1 1.1-2.3 1.1-2.3s-2.1-.8-2.1-3.7zM9.5 2.9C10.1 2.2 10.5 1.2 10.4.2c-.9 0-1.9.6-2.5 1.3-.5.6-1 1.6-.9 2.6 1 .1 1.9-.5 2.5-1.2z" />
						</svg>
						<span>{ registration ? 'Sign up with Apple' : 'Continue with Apple' }</span>
					</a>
				) }
				{ githubUrl && (
					<a href={ githubUrl } className="button-secondary button-medium">
						{ registration ? 'Sign up with GitHub' : 'Continue with GitHub' }
					</a>
				) }
			</div>
		</>
	);
}

/**
 * Capture last-touch source attribution from the browser at registration time.
 *
 * Reads the external referrer (document.referrer, only available client-side)
 * and any utm_* query parameters from the current URL. The referrer is omitted
 * when it points back to the same host (internal navigation) so we only attribute
 * genuine external sources. Returns an object that is safe to spread into the
 * registration request body — both fields are optional downstream.
 *
 * @return {{referrer: string, utm: Object}} Attribution payload (referrer may be
 *   empty; utm may be an empty object).
 */
function captureAttribution() {
	let referrer = '';
	try {
		const raw = document.referrer || '';
		if ( raw ) {
			const referrerHost = new URL( raw ).host;
			if ( referrerHost && referrerHost !== window.location.host ) {
				referrer = raw;
			}
		}
	} catch {
		referrer = '';
	}

	const utm = {};
	try {
		const params = new URLSearchParams( window.location.search );
		[ 'source', 'medium', 'campaign', 'term', 'content' ].forEach( ( key ) => {
			const value = params.get( `utm_${ key }` );
			if ( value ) {
				utm[ key ] = value;
			}
		} );
	} catch {
		// Leave utm empty on any parsing failure.
	}

	return { referrer, utm };
}

function renderTurnstile( container ) {
	if ( ! container || ! window.turnstile ) {
		return;
	}

	const widget = container.querySelector( '.cf-turnstile' );
	if ( ! widget ) {
		return;
	}

	if ( widget.dataset.ecTurnstileRendered === '1' ) {
		return;
	}

	// Prefer the network boot renderer: it maps the widget's data-* options
	// (appearance, theme, callbacks) and isolates failures per widget.
	if ( typeof window.ecTurnstileBoot === 'function' ) {
		window.ecTurnstileBoot();
		return;
	}

	if ( typeof window.turnstile.render === 'function' ) {
		window.turnstile.render( widget );
		widget.dataset.ecTurnstileRendered = '1';
	}
}

export const TURNSTILE_TOKEN_TIMEOUT_MS = 15000;
const TURNSTILE_TOKEN_POLL_MS = 150;

export const TURNSTILE_TIMEOUT_MESSAGE =
	'The security check did not finish. If a challenge appears below, complete it; otherwise refresh the page and try again.';

function readTurnstileToken( form ) {
	const field = form.querySelector( '[name="cf-turnstile-response"]' );
	return field ? String( field.value || '' ) : '';
}

/**
 * Resolve the form's Turnstile token, waiting for it if needed.
 *
 * The widget renders with appearance "interaction-only", so it is invisible
 * and mints its token in the background a few seconds after page load.
 * Autofilled credentials let people submit before that token exists. Rather
 * than rejecting the submit with a "complete the challenge" error for a
 * challenge they cannot see, wait for the token to arrive.
 *
 * @param {HTMLFormElement} form      Form containing the .cf-turnstile widget.
 * @param {number}          timeoutMs Maximum wait before giving up.
 * @return {Promise<string>} Token, or empty string when no widget / timeout.
 */
export function waitForTurnstileToken( form, timeoutMs = TURNSTILE_TOKEN_TIMEOUT_MS ) {
	return new Promise( ( resolve ) => {
		if ( ! form.querySelector( '.cf-turnstile' ) ) {
			resolve( '' );
			return;
		}

		const initial = readTurnstileToken( form );
		if ( initial ) {
			resolve( initial );
			return;
		}

		let elapsed = 0;
		const interval = window.setInterval( () => {
			// api.js may have finished loading after mount; make sure the
			// widget has actually been rendered so it can mint a token.
			renderTurnstile( form );

			const token = readTurnstileToken( form );
			elapsed += TURNSTILE_TOKEN_POLL_MS;
			if ( token || elapsed >= timeoutMs ) {
				window.clearInterval( interval );
				resolve( token );
			}
		}, TURNSTILE_TOKEN_POLL_MS );
	} );
}

function LoggedInCard( { config } ) {
	return (
		<BlockShell>
			<BlockShellInner maxWidth="narrow">
				<Panel>
					<div className="logged-in-avatar" dangerouslySetInnerHTML={ { __html: config.avatarHtml } } />
					<h3>{ config.displayName }</h3>
					<p className="logged-in-status">You are logged in</p>
					<div className="logged-in-actions">
						<a href={ config.profileUrl } className="button-primary button-medium">View Profile</a>
						<a href={ config.homeUrl } className="button-secondary button-medium">Go to Homepage</a>
						<a href={ config.logoutUrl } className="button-tertiary button-medium">Log Out</a>
					</div>
				</Panel>
			</BlockShellInner>
		</BlockShell>
	);
}

export const AUTH_CHALLENGE_EVENT = 'extrachill:auth-challenge';

// Errors after which the pending sign-in cannot be finished: start over.
const TERMINAL_CHALLENGE_ERRORS = [
	'continuation_expired',
	'continuation_rate_limited',
	'invalid_continuation',
	'challenge_policy_unavailable',
	'two_factor_password_reset_required',
];

export function isTwoFactorChallenge( data ) {
	return Boolean( data?.challenge_required && data?.continuation_token && data?.challenge?.type === 'two_factor' );
}

function providerPrompt( provider ) {
	if ( provider?.resend ) {
		return 'Enter the code we emailed you.';
	}
	if ( /backup|recovery/i.test( provider?.key || '' ) ) {
		return 'Enter one of your backup codes.';
	}
	return 'Enter the code from your authenticator app.';
}

/**
 * Inline second step of a login paused by two-factor authentication.
 *
 * Posts { provider, code } or { provider, resend: true } to the login
 * continuation route until the server returns a session or a terminal error.
 *
 * @param {Object}                    props
 * @param {Object}                    props.challenge           challenge_required response from a login route.
 * @param {string}                    props.deviceId            Device UUID used for the login.
 * @param {string}                    props.continueUrl         extrachill/v1/auth/login/continue URL on the same site.
 * @param {string}                    props.fallbackRedirectUrl Destination when the response carries none.
 * @param {string}                    props.resetPasswordUrl    Password reset page.
 * @param {(notice: ?Object) => void} props.onCancel            Return to the login form, with an optional notice.
 * @param {(url: string) => void}     [props.navigate]          Leave the page once signed in.
 */
export function TwoFactorStep( {
	challenge,
	deviceId,
	continueUrl,
	fallbackRedirectUrl,
	resetPasswordUrl,
	onCancel,
	navigate = ( url ) => window.location.assign( url ),
} ) {
	const providers = Array.isArray( challenge?.challenge?.providers ) ? challenge.challenge.providers : [];
	const [ token, setToken ] = useState( challenge.continuation_token );
	const [ providerKey, setProviderKey ] = useState( challenge?.challenge?.provider || providers[ 0 ]?.key || '' );
	const [ code, setCode ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ retryAfter, setRetryAfter ] = useState( 0 );
	const [ notice, setNotice ] = useState(
		challenge?.challenge?.status === 'code_sent' ? { type: 'info', message: 'We sent a code to your email.' } : null
	);
	const inputRef = useRef( null );

	const provider = providers.find( ( item ) => item.key === providerKey ) || { key: providerKey };
	const otherProviders = providers.filter( ( item ) => item.key !== providerKey );

	useEffect( () => {
		if ( inputRef.current ) {
			inputRef.current.focus();
		}
	}, [ providerKey ] );

	useEffect( () => {
		if ( retryAfter <= 0 ) {
			return undefined;
		}
		const timer = window.setTimeout( () => setRetryAfter( ( seconds ) => Math.max( 0, seconds - 1 ) ), 1000 );
		return () => window.clearTimeout( timer );
	}, [ retryAfter ] );

	const send = async ( challengeResponse ) => {
		setBusy( true );
		setNotice( null );

		try {
			const response = await fetch( continueUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					continuation_token: token,
					device_id: deviceId,
					challenge_response: challengeResponse,
				} ),
			} );
			const data = await response.json();

			if ( ! response.ok ) {
				const errorCode = data?.code || '';
				if ( TERMINAL_CHALLENGE_ERRORS.includes( errorCode ) ) {
					if ( errorCode === 'two_factor_password_reset_required' ) {
						const message = 'For your security, your password was reset after too many failed codes. Check your email to set a new one.';
						onCancel( {
							type: 'error',
							message,
							html: ` ${ message } <a href="${ resetPasswordUrl }">Reset your password</a>`,
						} );
						return;
					}
					onCancel( { type: 'error', message: 'Your sign-in timed out. Please log in again.' } );
					return;
				}

				if ( errorCode === 'two_factor_too_fast' ) {
					const seconds = Math.max( 1, parseInt( data?.data?.retry_after, 10 ) || 30 );
					setRetryAfter( seconds );
					setNotice( { type: 'error', message: 'Too many attempts. Wait a moment, then try again.' } );
				} else if ( errorCode === 'two_factor_invalid' ) {
					setNotice( { type: 'error', message: 'That code did not work. Check it and try again.' } );
				} else {
					setNotice( { type: 'error', message: data?.message || 'Verification failed. Please try again.' } );
				}
				setCode( '' );
				setBusy( false );
				return;
			}

			if ( data?.challenge_required ) {
				setToken( data.continuation_token || token );
				if ( data?.challenge?.status === 'code_sent' ) {
					setNotice( { type: 'success', message: 'We sent a new code to your email.' } );
				}
				setBusy( false );
				return;
			}

			navigate( data?.redirect_url || fallbackRedirectUrl );
		} catch {
			setNotice( { type: 'error', message: 'Verification failed. Please try again.' } );
			setBusy( false );
		}
	};

	const handleSubmit = ( event ) => {
		event.preventDefault();
		const trimmed = code.trim();
		if ( ! trimmed ) {
			setNotice( { type: 'error', message: 'Enter your verification code.' } );
			return;
		}
		send( { provider: providerKey, code: trimmed } );
	};

	const switchProvider = ( next ) => {
		setProviderKey( next.key );
		setCode( '' );
		setNotice( null );
		if ( next.resend ) {
			send( { provider: next.key, resend: true } );
		}
	};

	const locked = busy || retryAfter > 0;

	return (
		<div className="login-two-factor">
			<h3>Two-factor verification</h3>
			{ notice && (
				<div className={ `notice notice-${ notice.type }` } role={ notice.type === 'error' ? 'alert' : 'status' }>
					<p>{ notice.message }</p>
				</div>
			) }
			<form onSubmit={ handleSubmit }>
				<label htmlFor="two_factor_code">{ providerPrompt( provider ) }</label>
				<input
					ref={ inputRef }
					type="text"
					name="two_factor_code"
					id="two_factor_code"
					className="input"
					inputMode={ /backup|recovery/i.test( providerKey ) ? 'text' : 'numeric' }
					autoComplete="one-time-code"
					value={ code }
					onChange={ ( event ) => setCode( event.target.value ) }
					required
				/>
				<button type="submit" className="button-secondary button-medium" disabled={ locked }>
					{ retryAfter > 0 ? `Try again in ${ retryAfter }s` : 'Verify' }
				</button>
			</form>
			<div className="login-two-factor-actions">
				{ provider.resend && (
					<button
						type="button"
						className="button-tertiary button-small"
						disabled={ locked }
						onClick={ () => send( { provider: providerKey, resend: true } ) }
					>
						Resend code
					</button>
				) }
				{ otherProviders.map( ( item ) => (
					<button
						type="button"
						key={ item.key }
						className="button-tertiary button-small"
						disabled={ busy }
						onClick={ () => switchProvider( item ) }
					>
						{ `Use ${ item.label || item.key }` }
					</button>
				) ) }
				<button type="button" className="button-tertiary button-small" disabled={ busy } onClick={ () => onCancel( null ) }>
					Back to login
				</button>
			</div>
		</div>
	);
}

export function LoginPanel( { config, googleReady, notice, setNotice, setChallenge = () => {} } ) {
	const panelRef = useRef( null );

	useEffect( () => {
		renderTurnstile( panelRef.current );
	} );

	const handleSubmit = async ( event ) => {
		event.preventDefault();
		setNotice( null );

		const form = event.currentTarget;
		const formData = new window.FormData( form );
		const identifier = String( formData.get( 'log' ) || '' ).trim();
		const password = String( formData.get( 'pwd' ) || '' );

		if ( ! identifier || ! password ) {
			setNotice( { type: 'error', message: 'Username and password are required.' } );
			return;
		}

		const utils = window.ECAuthUtils;
		const deviceId = utils?.getDeviceId ? utils.getDeviceId() : '';
		if ( ! deviceId ) {
			setNotice( { type: 'error', message: 'Unable to generate a device ID.' } );
			return;
		}

		const submitButton = form.querySelector( 'input[type="submit"], button[type="submit"]' );
		const restore = utils?.setSubmitting ? utils.setSubmitting( submitButton, 'Logging in…' ) : () => {};

		const turnstileResponse = await waitForTurnstileToken( form );
		const turnstileWidget = form.querySelector( '.cf-turnstile' );
		if ( turnstileWidget && ! turnstileResponse ) {
			setNotice( { type: 'error', message: TURNSTILE_TIMEOUT_MESSAGE } );
			restore();
			return;
		}

		const remember = formData.get( 'rememberme' ) === 'forever';
		const redirectTo = String( formData.get( 'redirect_to' ) || window.location.href );

		try {
			const url = new URL( 'extrachill/v1/auth/login', utils.getRestRoot() );
			const response = await fetch( url.toString(), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					identifier,
					password,
					turnstile_response: turnstileResponse,
					device_id: deviceId,
					remember,
					set_cookie: true,
					device_name: 'Web',
					redirect_to: redirectTo,
				} ),
			} );

			const data = await response.json();
			if ( ! response.ok ) {
				throw new Error( data?.message || 'Login failed. Please try again.' );
			}

			// Two-factor: ask for the code right here.
			if ( data?.challenge_required ) {
				if ( ! isTwoFactorChallenge( data ) ) {
					throw new Error( 'This sign-in needs a step this page cannot complete. Please try again later.' );
				}
				restore();
				setChallenge( {
					challenge: data,
					deviceId,
					continueUrl: new URL( 'extrachill/v1/auth/login/continue', utils.getRestRoot() ).toString(),
				} );
				return;
			}

			// Fallback while in-app 2FA is unavailable: the 2FA challenge page.
			if ( data?.requires_2fa && data?.redirect_url ) {
				window.location.assign( data.redirect_url );
				return;
			}

			window.location.assign( data?.redirect_url || config.loginRedirectUrl );
		} catch ( error ) {
			const message = error instanceof Error ? error.message : 'Login failed. Please try again.';
			setNotice( {
				type: 'error',
				message,
				html: ` ${ message } <a href="${ config.resetPasswordUrl }">Forgot your password?</a>`,
			} );
			restore();

			if ( turnstileWidget && window.turnstile ) {
				window.turnstile.reset( turnstileWidget );
			}
		}
	};

	return (
		<Panel>
			<div className="login-register-form" ref={ panelRef }>
				{ notice && (
					<div className={ `ec-auth-notice ec-auth-notice--${ notice.type }` }>
						<p dangerouslySetInnerHTML={ notice.html ? { __html: notice.html } : undefined }>
							{ notice.html ? undefined : notice.message }
						</p>
					</div>
				) }
				<form id="loginform" onSubmit={ handleSubmit }>
					<input type="hidden" name="redirect_to" value={ config.loginRedirectUrl } />
					<input type="hidden" name="success_redirect_url" value={ config.successRedirectUrl } />
					<label htmlFor="user_login">Username</label>
					<input type="text" name="log" id="user_login" className="input" placeholder="Your username" required />
					<label htmlFor="user_pass">Password</label>
					<input type="password" name="pwd" id="user_pass" className="input" placeholder="Your password" required />
					<div className="login-remember-me">
						<label htmlFor="rememberme">
							<input type="checkbox" id="rememberme" name="rememberme" value="forever" defaultChecked />
							Remember me
						</label>
					</div>
					<input type="submit" className="button-secondary button-medium" value="Log In" />
					<div className="login-register-turnstile" dangerouslySetInnerHTML={ { __html: config.turnstileHtml } } />
					<div className="login-forgot-password">
						<a href={ config.resetPasswordUrl }>Forgot your password?</a>
					</div>
				</form>
				<GoogleButtons
					googleEnabled={ Boolean( config.googleOAuthEnabled && ( config.googleSignInRedirectUrl || googleReady ) ) }
					redirectUrl={ config.googleSignInRedirectUrl }
					githubUrl={ config.githubSignInUrl }
					appleUrl={ config.appleSignInUrl }
				/>
				<p className="login-register-prompt">
					Don&apos;t have an account? <a href="#tab-register">Register here</a>
				</p>
			</div>
		</Panel>
	);
}

export function RegisterPanel( { config, googleReady, notice, setNotice } ) {
	const panelRef = useRef( null );

	useEffect( () => {
		renderTurnstile( panelRef.current );
	} );

	const handleSubmit = async ( event ) => {
		event.preventDefault();
		setNotice( null );

		const form = event.currentTarget;
		const formData = new window.FormData( form );
		const email = String( formData.get( 'extrachill_email' ) || '' ).trim();
		const password = String( formData.get( 'extrachill_password' ) || '' );
		const passwordConfirm = String( formData.get( 'extrachill_password_confirm' ) || '' );
		const newsletterConsent = formData.get( 'newsletter_consent' ) === '1';

		if ( ! email || ! password || ! passwordConfirm ) {
			setNotice( { type: 'error', message: 'All fields are required.' } );
			return;
		}

		const utils = window.ECAuthUtils;
		const deviceId = utils?.getDeviceId ? utils.getDeviceId() : '';
		if ( ! deviceId ) {
			setNotice( { type: 'error', message: 'Unable to generate a device ID.' } );
			return;
		}

		const submitButton = form.querySelector( 'input[type="submit"], button[type="submit"]' );
		const restore = utils?.setSubmitting ? utils.setSubmitting( submitButton, 'Creating account…' ) : () => {};

		const turnstileResponse = await waitForTurnstileToken( form );
		const turnstileWidget = form.querySelector( '.cf-turnstile' );
		if ( turnstileWidget && ! turnstileResponse ) {
			setNotice( { type: 'error', message: TURNSTILE_TIMEOUT_MESSAGE } );
			restore();
			return;
		}

		const fromJoin = Boolean( config.fromJoin );
		const { referrer, utm } = captureAttribution();

		try {
			const url = new URL( 'extrachill/v1/auth/register', utils.getRestRoot() );
			const response = await fetch( url.toString(), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					email,
					password,
					password_confirm: passwordConfirm,
					turnstile_response: turnstileResponse,
					device_id: deviceId,
					device_name: 'Web',
					set_cookie: true,
					remember: true,
					registration_page: config.currentUrl,
					registration_source: 'web',
					registration_method: 'standard',
					newsletter_consent: newsletterConsent,
					success_redirect_url: config.successRedirectUrl,
					from_join: fromJoin,
					referrer,
					utm,
				} ),
			} );

			const data = await response.json();
			if ( ! response.ok ) {
				throw new Error( data?.message || 'Registration failed. Please try again.' );
			}

			window.location.assign( data?.redirect_url || config.successRedirectUrl || window.location.href );
		} catch ( error ) {
			setNotice( {
				type: 'error',
				message: error instanceof Error ? error.message : 'Registration failed. Please try again.',
			} );
			restore();

			if ( turnstileWidget && window.turnstile ) {
				window.turnstile.reset( turnstileWidget );
			}
		}
	};

	return (
		<Panel>
			<div className="login-register-form" ref={ panelRef }>
				{ notice && (
					<div className={ `ec-auth-notice ec-auth-notice--${ notice.type }` }>
						<p>{ notice.message }</p>
					</div>
				) }
				<form onSubmit={ handleSubmit }>
					<input type="hidden" name="success_redirect_url" value={ config.successRedirectUrl } />
					<label htmlFor="extrachill_email">Email</label>
					<input type="email" name="extrachill_email" id="extrachill_email" placeholder="you@example.com" required />
					<label htmlFor="extrachill_password">Password</label>
					<input type="password" name="extrachill_password" id="extrachill_password" placeholder="Create a password" required minLength={ 8 } />
					<label htmlFor="extrachill_password_confirm">Confirm Password</label>
					<input type="password" name="extrachill_password_confirm" id="extrachill_password_confirm" placeholder="Repeat your password" required minLength={ 8 } />
					<div className="registration-newsletter-consent">
						<input type="checkbox" name="newsletter_consent" id="newsletter_consent" value="1" />
						<label htmlFor="newsletter_consent">Email me the Extra Chill newsletter</label>
					</div>
					<div className="registration-submit-section">
						<input type="submit" name="extrachill_register" className="button-primary button-medium" value="Join Now" />
					</div>
					<div className="login-register-turnstile" dangerouslySetInnerHTML={ { __html: config.turnstileHtml } } />
				</form>
				<GoogleButtons
					googleEnabled={ Boolean( config.googleOAuthEnabled && ( config.googleSignInRedirectUrl || googleReady ) ) }
					redirectUrl={ config.googleSignInRedirectUrl }
					githubUrl={ config.githubSignInUrl }
					appleUrl={ config.appleSignInUrl }
					registration={ true }
				/>
			</div>
		</Panel>
	);
}

function isGoogleIdentityReady() {
	return Boolean( window.google && window.google.accounts && window.google.accounts.id );
}

/**
 * Wait for Google Identity Services library to load.
 *
 * The gsi/client script is enqueued in the footer alongside our view.js, and on
 * cold loads it may still be in-flight when LoginRegisterApp mounts. Without
 * waiting, ECGoogleSignIn.init() can bail early. Resolves immediately when
 * ready, listens for the script's load event when possible, and falls back to
 * short polling.
 *
 * @param {number} timeoutMs Maximum wait time before giving up.
 * @return {Promise<boolean>} Resolves true if ready, false on timeout.
 */
function waitForGoogleIdentity( timeoutMs = 5000 ) {
	return new Promise( ( resolve ) => {
		if ( isGoogleIdentityReady() ) {
			resolve( true );
			return;
		}

		let settled = false;
		const finish = ( ok ) => {
			if ( settled ) {
				return;
			}
			settled = true;
			resolve( ok );
		};

		const scriptEl = document.querySelector( 'script[src*="accounts.google.com/gsi/client"]' );
		if ( scriptEl ) {
			scriptEl.addEventListener( 'load', () => finish( isGoogleIdentityReady() ), { once: true } );
			scriptEl.addEventListener( 'error', () => finish( false ), { once: true } );
		}

		const pollMs = 100;
		let elapsed = 0;
		const interval = window.setInterval( () => {
			if ( isGoogleIdentityReady() ) {
				window.clearInterval( interval );
				finish( true );
				return;
			}
			elapsed += pollMs;
			if ( elapsed >= timeoutMs ) {
				window.clearInterval( interval );
				finish( false );
			}
		}, pollMs );
	} );
}

export function LoginRegisterApp( { config, navigate } ) {
	const [ activeTab, setActiveTab ] = useState( 'login' );
	const [ loginNotice, setLoginNotice ] = useState(
		config.oauthError ? { type: 'error', message: config.oauthError } : null
	);
	const [ registerNotice, setRegisterNotice ] = useState(
		config.initialNotice ? { type: config.initialNotice.type, message: config.initialNotice.message } : null
	);
	const [ googleReady, setGoogleReady ] = useState( false );
	const [ challenge, setChallenge ] = useState( null );

	// Google sign-in runs outside React (google-signin.js) and hands a 2FA
	// challenge over with this event, from either tab.
	useEffect( () => {
		const onChallenge = ( event ) => {
			const detail = event.detail || {};
			if ( ! isTwoFactorChallenge( detail.challenge ) ) {
				return;
			}
			event.preventDefault();
			setLoginNotice( null );
			setChallenge( detail );
		};

		window.addEventListener( AUTH_CHALLENGE_EVENT, onChallenge );
		return () => window.removeEventListener( AUTH_CHALLENGE_EVENT, onChallenge );
	}, [] );

	useEffect( () => {
		if ( config.loggedIn || ! config.oauthChallengeUrl ) {
			return;
		}

		let cancelled = false;
		async function resumeOAuthLogin() {
			try {
				const response = await fetch( config.oauthChallengeUrl, {
					method: 'POST',
					credentials: 'same-origin',
				} );
				const detail = response.ok ? await response.json() : null;
				if ( ! isTwoFactorChallenge( detail?.challenge ) ) {
					throw new Error( 'Sign-in challenge unavailable' );
				}
				if ( ! cancelled ) {
					setChallenge( detail );
				}
			} catch {
				if ( ! cancelled ) {
					setLoginNotice( { type: 'error', message: 'Your sign-in could not be resumed. Please try again.' } );
				}
			}
		}

		resumeOAuthLogin();
		return () => { cancelled = true; };
	}, [ config.oauthChallengeUrl, config.loggedIn ] );

	useEffect( () => {
		if ( ! config.googleOAuthEnabled || config.googleSignInRedirectUrl ) {
			return;
		}

		let cancelled = false;
		const initWhenReady = async () => {
			const ready = await waitForGoogleIdentity();
			if ( cancelled ) {
				return;
			}
			if ( ! ready ) {
				return;
			}
			// Initialize before flipping googleReady: renderAllButtons() must
			// never run before google.accounts.id.initialize(), or GSI refuses
			// to render the button (issue #463).
			if ( window.ECGoogleSignIn && window.ecGoogleConfig ) {
				window.ECGoogleSignIn.init( window.ecGoogleConfig );
			}
			setGoogleReady( true );
		};

		initWhenReady();

		return () => {
			cancelled = true;
		};
	}, [ config.googleOAuthEnabled, config.googleSignInRedirectUrl ] );

	useEffect( () => {
		if ( ! googleReady ) {
			return;
		}
		if ( window.ECGoogleSignIn && typeof window.ECGoogleSignIn.renderAllButtons === 'function' ) {
			window.ECGoogleSignIn.renderAllButtons();
		}
	}, [ activeTab, googleReady ] );

	const tabs = useMemo(
		() => [
			{ id: 'login', label: 'Login' },
			{ id: 'register', label: 'Register' },
		],
		[]
	);

	if ( config.loggedIn ) {
		return <LoggedInCard config={ config } />;
	}

	if ( challenge ) {
		return (
			<BlockShell>
				<BlockShellInner maxWidth="narrow">
					<Panel>
						<div className="login-register-form">
							<TwoFactorStep
								challenge={ challenge.challenge }
								deviceId={ challenge.deviceId }
								continueUrl={ challenge.continueUrl }
								fallbackRedirectUrl={ config.loginRedirectUrl }
								resetPasswordUrl={ config.resetPasswordUrl }
								navigate={ navigate }
								onCancel={ ( cancelNotice ) => {
									setChallenge( null );
									setLoginNotice( cancelNotice || null );
									setActiveTab( 'login' );
								} }
							/>
						</div>
					</Panel>
				</BlockShellInner>
			</BlockShell>
		);
	}

	return (
		<BlockShell>
			<BlockShellInner maxWidth="narrow">
				<ResponsiveTabs
					tabs={ tabs }
					active={ activeTab }
					onChange={ setActiveTab }
					renderPanel={ ( id ) =>
						id === 'login' ? (
							<LoginPanel config={ config } googleReady={ googleReady } notice={ loginNotice } setNotice={ setLoginNotice } setChallenge={ setChallenge } />
						) : (
							<RegisterPanel config={ config } googleReady={ googleReady } notice={ registerNotice } setNotice={ setRegisterNotice } />
						)
					}
					showDesktopTabs={ true }
					syncWithHash={ true }
				/>
			</BlockShellInner>
		</BlockShell>
	);
}

function init() {
	const container = document.querySelector( '[data-ec-login-register-root]' );
	if ( ! container ) {
		return;
	}

	const config = JSON.parse( container.dataset.ecLoginRegisterConfig || '{}' );
	createRoot( container ).render( <LoginRegisterApp config={ config } /> );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
