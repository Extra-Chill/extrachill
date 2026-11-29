/**
 * Behavioral browser contracts for resolved authentication continuations.
 */

import { act } from 'react';
import { createRoot } from 'react-dom/client';
import {
	GoogleButtons,
	LoginPanel,
	LoginRegisterApp,
	RegisterPanel,
} from '../../blocks/login-register/view';

jest.mock( '@extrachill/components', () => {
	const React = require( 'react' );
	return {
		BlockShell: ( { children } ) =>
			React.createElement( 'div', null, children ),
		BlockShellInner: ( { children } ) =>
			React.createElement( 'div', null, children ),
		Panel: ( { children } ) => React.createElement( 'div', null, children ),
		ResponsiveTabs: ( { tabs, active, onChange, renderPanel } ) =>
			React.createElement(
				'div',
				null,
				tabs.map( ( tab ) =>
					React.createElement(
						'button',
						{ key: tab.id, role: 'tab', onClick: () => onChange( tab.id ) },
						tab.label
					)
				),
				renderPanel( active )
			),
	};
} );

const continuation = 'https://community.extrachill.com/?compose=discussion&entity_taxonomy=artist&entity_slug=kid-lake';

function authConfig() {
	return {
		loginRedirectUrl: continuation,
		successRedirectUrl: continuation,
		resetPasswordUrl: 'https://community.extrachill.com/reset-password/',
		turnstileHtml: '',
		googleOAuthEnabled: true,
		googleSignInRedirectUrl: null,
	};
}

function renderLoginPanel() {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );

	act( () => {
		root.render( <LoginPanel config={ authConfig() } googleReady={ true } notice={ null } setNotice={ jest.fn() } /> );
	} );

	return { container, root };
}

function flushPromises() {
	return act( async () => {
		await Promise.resolve();
		await Promise.resolve();
	} );
}

describe( 'login continuation requests', () => {
	let credentialCallback;
	let originalGlobals;

	function restoreProperty( target, property, original ) {
		if ( original.exists ) {
			target[ property ] = original.value;
		} else {
			delete target[ property ];
		}
	}

	beforeEach( () => {
		originalGlobals = {
			actEnvironment: {
				exists: Object.prototype.hasOwnProperty.call( global, 'IS_REACT_ACT_ENVIRONMENT' ),
				value: global.IS_REACT_ACT_ENVIRONMENT,
			},
			authUtils: {
				exists: Object.prototype.hasOwnProperty.call( window, 'ECAuthUtils' ),
				value: window.ECAuthUtils,
			},
			googleSignIn: {
				exists: Object.prototype.hasOwnProperty.call( window, 'ECGoogleSignIn' ),
				value: window.ECGoogleSignIn,
			},
			google: {
				exists: Object.prototype.hasOwnProperty.call( global, 'google' ),
				value: global.google,
			},
			fetch: {
				exists: Object.prototype.hasOwnProperty.call( global, 'fetch' ),
				value: global.fetch,
			},
		};
		global.IS_REACT_ACT_ENVIRONMENT = true;
		document.body.innerHTML = '';
		window.ECAuthUtils = {
			getDeviceId: jest.fn( () => '550e8400-e29b-41d4-a716-446655440000' ),
			getRestRoot: jest.fn( () => 'https://community.extrachill.com/wp-json/' ),
			setSubmitting: jest.fn( () => jest.fn() ),
			renderNotice: jest.fn(),
		};
		global.google = {
			accounts: {
				id: {
					initialize: jest.fn( ( config ) => {
						credentialCallback = config.callback;
					} ),
					renderButton: jest.fn(),
				},
			},
		};
		global.fetch = jest.fn();
		jest.resetModules();
	} );

	afterEach( () => {
		restoreProperty( global, 'IS_REACT_ACT_ENVIRONMENT', originalGlobals.actEnvironment );
		restoreProperty( window, 'ECGoogleSignIn', originalGlobals.googleSignIn );
		restoreProperty( window, 'ECAuthUtils', originalGlobals.authUtils );
		restoreProperty( global, 'google', originalGlobals.google );
		restoreProperty( global, 'fetch', originalGlobals.fetch );
	} );

	test( 'default Login tab exposes one resolved continuation to password and Google flows', () => {
		const { container, root } = renderLoginPanel();

		expect( container.querySelector( 'input[name="redirect_to"]' ).value ).toBe( continuation );
		expect( container.querySelector( 'input[name="success_redirect_url"]' ).value ).toBe( continuation );

		act( () => root.unmount() );
	} );

	test( 'canonical Google request reads the resolved continuation from the default Login DOM', async () => {
		const { root } = renderLoginPanel();
		fetch.mockResolvedValue( {
			ok: false,
			json: async () => ( { message: 'Expected test stop.' } ),
		} );
		require( '../../assets/js/google-signin.js' );
		window.ECGoogleSignIn.init( {
			clientId: 'client-id',
			restUrl: 'https://community.extrachill.com/wp-json/extrachill/v1/',
		} );

		credentialCallback( { credential: 'google-id-token' } );
		await flushPromises();

		const request = JSON.parse( fetch.mock.calls[0][1].body );
		expect( request.success_redirect_url ).toBe( continuation );

		act( () => root.unmount() );
	} );

	test( 'password request submits the continuation used by the 2FA challenge', async () => {
		const { container, root } = renderLoginPanel();
		container.querySelector( 'input[name="log"]' ).value = 'chubes';
		container.querySelector( 'input[name="pwd"]' ).value = 'password';
		fetch.mockResolvedValue( {
			ok: false,
			json: async () => ( { message: 'Expected test stop.' } ),
		} );

		await act( async () => {
			container.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		} );
		await flushPromises();

		const request = JSON.parse( fetch.mock.calls[0][1].body );
		expect( request.redirect_to ).toBe( continuation );

		act( () => root.unmount() );
	} );
} );

describe( 'authentication page hierarchy', () => {
	test( 'leaves the page title authoritative while retaining labeled auth controls', () => {
		const previousActEnvironment = global.IS_REACT_ACT_ENVIRONMENT;
		global.IS_REACT_ACT_ENVIRONMENT = true;
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render( <LoginRegisterApp config={ authConfig() } /> );
		} );

		expect( container.textContent ).not.toContain( 'Login or Register' );
		expect(
			Array.from(
				container.querySelectorAll( '[role="tab"]' ),
				( tab ) => tab.textContent
			)
		).toEqual( [ 'Login', 'Register' ] );

		act( () => root.unmount() );
		global.IS_REACT_ACT_ENVIRONMENT = previousActEnvironment;
	} );
} );

describe( 'Google authentication intent', () => {
	test( 'uses sign-up language only for the registration control', () => {
		const previousActEnvironment = global.IS_REACT_ACT_ENVIRONMENT;
		global.IS_REACT_ACT_ENVIRONMENT = true;
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render( <GoogleButtons redirectUrl="https://extrachill.com/login/" registration={ true } /> );
		} );
		expect( container.textContent ).toContain( 'Sign up with Google' );

		act( () => {
			root.render( <GoogleButtons redirectUrl={ null } registration={ true } /> );
		} );
		expect( container.querySelector( '.google-signin-button' ).dataset.googleText ).toBe( 'signup_with' );

		act( () => root.unmount() );
		global.IS_REACT_ACT_ENVIRONMENT = previousActEnvironment;
	} );
} );

describe( 'GitHub sign-in', () => {
	test( 'hides GitHub without a configured URL and labels both tabs', () => {
		const previousActEnvironment = global.IS_REACT_ACT_ENVIRONMENT;
		global.IS_REACT_ACT_ENVIRONMENT = true;
		const container = document.createElement( 'div' );
		const root = createRoot( container );
		const githubUrl = 'https://community.extrachill.com/wp-json/extrachill/v1/auth/github/start';

		try {
			act( () => root.render( <GoogleButtons githubUrl="" /> ) );
			expect( container.textContent ).not.toContain( 'GitHub' );
			act( () => root.render( <GoogleButtons githubUrl={ githubUrl } /> ) );
			expect( container.querySelector( '.google-signin-button' ) ).not.toBeNull();
			expect( container.querySelector( 'a' ).href ).toBe( githubUrl );
			expect( container.querySelector( 'a' ).textContent ).toBe( 'Continue with GitHub' );
			act( () => root.render( <GoogleButtons googleEnabled={ false } githubUrl={ githubUrl } registration /> ) );
			expect( container.querySelector( 'a' ).textContent ).toBe( 'Sign up with GitHub' );
			const appleUrl = 'https://community.extrachill.com/wp-json/extrachill/v1/auth/apple/web/start';
			act( () => root.render( <GoogleButtons googleEnabled={ false } appleUrl={ appleUrl } /> ) );
			expect( container.querySelector( 'a' ).href ).toBe( appleUrl );
			expect( container.querySelector( 'a' ).textContent ).toBe( 'Continue with Apple' );
			act( () => root.render( <GoogleButtons googleEnabled={ false } appleUrl={ appleUrl } registration /> ) );
			expect( container.querySelector( 'a' ).textContent ).toBe( 'Sign up with Apple' );
			act( () => root.render( <GoogleButtons googleEnabled={ false } /> ) );
			expect( container.textContent ).not.toContain( 'Apple' );
		} finally {
			act( () => root.unmount() );
			global.IS_REACT_ACT_ENVIRONMENT = previousActEnvironment;
		}
	} );
} );

describe( 'Google sign-in availability', () => {
	let container;
	let root;
	let previousActEnvironment;

	beforeEach( () => {
		previousActEnvironment = global.IS_REACT_ACT_ENVIRONMENT;
		global.IS_REACT_ACT_ENVIRONMENT = true;
		jest.useFakeTimers();
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		jest.useRealTimers();
		global.IS_REACT_ACT_ENVIRONMENT = previousActEnvironment;
	} );

	test( 'keeps the Google controls out of both forms when GIS times out', async () => {
		act( () => root.render( <LoginRegisterApp config={ authConfig() } /> ) );

		const googleControls = '.social-login-divider, .social-login-buttons, .google-signin-button';
		expect( container.querySelector( googleControls ) ).toBeNull();

		await act( async () => {
			jest.advanceTimersByTime( 5000 );
		} );

		expect( container.querySelector( '#loginform' ) ).not.toBeNull();
		expect( container.querySelector( googleControls ) ).toBeNull();

		act( () => container.querySelectorAll( '[role="tab"]' )[ 1 ].click() );

		expect( container.querySelector( '#extrachill_email' ) ).not.toBeNull();
		expect( container.querySelector( googleControls ) ).toBeNull();
	} );

	test( 'initializes GIS before rendering a late-loading Google button', async () => {
		const previousGoogle = window.google;
		const previousSignIn = window.ECGoogleSignIn;
		const previousConfig = window.ecGoogleConfig;
		const init = jest.fn();
		const renderAllButtons = jest.fn( () => container.querySelector( '.google-signin-button' ) );
		window.ECGoogleSignIn = { init, renderAllButtons };
		window.ecGoogleConfig = { clientId: 'client-id' };

		try {
			act( () => root.render( <LoginRegisterApp config={ authConfig() } /> ) );
			expect( init ).not.toHaveBeenCalled();

			await act( async () => {
				window.google = { accounts: { id: {} } };
				jest.advanceTimersByTime( 100 );
			} );

			expect( init ).toHaveBeenCalledWith( window.ecGoogleConfig );
			expect( renderAllButtons.mock.invocationCallOrder[ 0 ] ).toBeGreaterThan( init.mock.invocationCallOrder[ 0 ] );
			expect( renderAllButtons.mock.results[ 0 ].value.dataset.googleText ).toBe( 'continue_with' );
		} finally {
			window.google = previousGoogle;
			window.ECGoogleSignIn = previousSignIn;
			window.ecGoogleConfig = previousConfig;
		}
	} );

	test( 'shows the cross-site redirect immediately without GIS', () => {
		const redirectUrl = 'https://community.extrachill.com/login/';
		act( () => {
			root.render( <LoginRegisterApp config={ { ...authConfig(), googleSignInRedirectUrl: redirectUrl } } /> );
		} );

		expect( container.querySelector( '.social-login-divider' ) ).not.toBeNull();
		expect( container.querySelector( 'a.google-signin-button' ).href ).toBe( redirectUrl );
	} );
} );

describe( 'registration newsletter consent', () => {
	let root;
	let container;
	let googleCredentialCallback;

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		window.ECAuthUtils = {
			getDeviceId: jest.fn( () => '550e8400-e29b-41d4-a716-446655440000' ),
			getRestRoot: jest.fn( () => 'https://community.extrachill.com/wp-json/' ),
			setSubmitting: jest.fn( () => jest.fn() ),
			renderNotice: jest.fn(),
		};
		global.fetch = jest.fn( () => Promise.resolve( {
			ok: false,
			json: async () => ( { message: 'Expected test stop.' } ),
		} ) );
		global.google = {
			accounts: {
				id: {
					initialize: jest.fn( ( config ) => {
						googleCredentialCallback = config.callback;
					} ),
					renderButton: jest.fn(),
				},
			},
		};
		jest.resetModules();
		act( () => {
			root.render( <RegisterPanel config={ authConfig() } googleReady={ true } notice={ null } setNotice={ jest.fn() } /> );
		} );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.innerHTML = '';
	} );

	test.each( [ false, true ] )( 'submits explicit consent value %s', async ( consented ) => {
		container.querySelector( '#extrachill_email' ).value = 'person@example.com';
		container.querySelector( '#extrachill_password' ).value = 'password123';
		container.querySelector( '#extrachill_password_confirm' ).value = 'password123';
		container.querySelector( '#newsletter_consent' ).checked = consented;

		await act( async () => {
			container.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		} );
		await flushPromises();

		const request = JSON.parse( fetch.mock.calls[0][1].body );
		expect( request.newsletter_consent ).toBe( consented );
	} );

	test( 'renders an unchecked checkbox with an associated plain-language label', () => {
		const checkbox = container.querySelector( '#newsletter_consent' );
		const label = container.querySelector( 'label[for="newsletter_consent"]' );

		expect( checkbox.checked ).toBe( false );
		expect( label.textContent ).toBe( 'Email me the Extra Chill newsletter' );
	} );

	test( 'shares the checked choice with Google registration', async () => {
		container.querySelector( '#newsletter_consent' ).checked = true;
		require( '../../assets/js/google-signin.js' );
		window.ECGoogleSignIn.init( {
			clientId: 'client-id',
			restUrl: 'https://community.extrachill.com/wp-json/extrachill/v1/',
		} );

		googleCredentialCallback( { credential: 'google-id-token' } );
		await flushPromises();

		const request = JSON.parse( fetch.mock.calls[0][1].body );
		expect( request.newsletter_consent ).toBe( true );
	} );
} );
