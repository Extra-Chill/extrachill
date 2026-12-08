/**
 * `extrachill/events` door-camera piece: Scan with camera on the door
 * screen (extrachill#2360).
 */
/* global afterEach, beforeEach, describe, expect, it, jest */

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: ( namespace, definition ) => {
			global.__ecStores = global.__ecStores || {};
			global.__ecStores[ namespace ] = definition;
			return definition;
		},
		getContext: () => global.__ecContext,
		getElement: () => ( { ref: global.__ecElement } ),
		withScope: ( callback ) => callback,
	} ),
	{ virtual: true }
);

/**
 * Internal dependencies
 */
const rsvpPass = require( './rsvp-pass' );
const camera = require( './door-camera' );

const REDEEM_URL =
	'https://events.extrachill.com/wp-json/wp-abilities/v1/abilities/extrachill/redeem-event-pass/run';

/** Let pending promise callbacks (not timers) run. */
async function settle() {
	for ( let i = 0; i < 10; i++ ) {
		await Promise.resolve();
	}
}

describe( 'Scan with camera (extrachill#2360)', () => {
	let form;
	let input;
	let startButton;
	let stopButton;
	let toggleButton;
	let context;
	let track;
	let submits;
	let detected;

	beforeEach( () => {
		jest.useFakeTimers();
		document.body.innerHTML = `
			<form data-door-scan>
				<button type="button" data-door-scan-toggle>Scan</button>
				<input type="text" name="scan_code">
				<button type="submit">Check in ticket</button>
				<button type="button" data-door-camera-start>Scan with camera</button>
				<div data-door-camera hidden>
					<video data-door-camera-video></video>
					<button type="button" data-door-camera-stop>Stop camera</button>
				</div>
			</form>`;
		form = document.querySelector( 'form' );
		input = form.querySelector( 'input' );
		startButton = form.querySelector( '[data-door-camera-start]' );
		stopButton = form.querySelector( '[data-door-camera-stop]' );
		toggleButton = form.querySelector( '[data-door-scan-toggle]' );
		context = {
			eventId: 414996,
			scanBusy: false,
			scanMessage: '',
			scanError: false,
			scanSuccess: false,
			scanOpen: false,
			cameraOn: false,
			cameraStarting: false,
			cameraError: false,
			cameraMessage: '',
		};
		global.__ecContext = context;

		rsvpPass.state.rsvpPass = {
			restRoot: 'https://events.extrachill.com/wp-json/',
			nonce: 'rest-nonce',
			text: { scanCheckedIn: 'Checked in: %s' },
		};
		camera.state.doorCamera = {
			decoderUrl:
				'/wp-content/plugins/extrachill-events/assets/js/lib/jsqr.min.js',
			text: {},
		};

		// The Interactivity runtime routes the form's submit to
		// actions.scanDoorTicket with the form as the element.
		submits = jest.fn();
		form.addEventListener( 'submit', ( event ) => {
			submits( input.value );
			global.__ecElement = form;
			rsvpPass.actions.scanDoorTicket( event );
		} );

		track = { stop: jest.fn() };
		window.navigator.mediaDevices = {
			getUserMedia: jest.fn( () =>
				Promise.resolve( { getTracks: () => [ track ] } )
			),
		};
		detected = 'https://whollyticket.com/t/ABC123';
		window.BarcodeDetector = class {
			static getSupportedFormats() {
				return Promise.resolve( [ 'qr_code', 'code_128', 'ean_13' ] );
			}
			constructor( options ) {
				window.BarcodeDetector.lastOptions = options;
			}
			detect() {
				return Promise.resolve(
					detected ? [ { rawValue: detected } ] : []
				);
			}
		};
		jest.spyOn(
			window.HTMLMediaElement.prototype,
			'play'
		).mockImplementation( () => Promise.resolve() );
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				json: () =>
					Promise.resolve( {
						already_redeemed: false,
						name: 'Jo March',
						code: 'ZZZZ-1111',
					} ),
			} )
		);
		window.fetch = global.fetch;
	} );

	afterEach( () => {
		global.__ecElement = startButton;
		camera.actions.stopDoorCamera();
		jest.useRealTimers();
		jest.restoreAllMocks();
		delete window.BarcodeDetector;
		delete window.navigator.mediaDevices;
	} );

	async function start() {
		global.__ecElement = startButton;
		const started = await camera.actions.startDoorCamera();
		await settle();
		return started;
	}

	it( 'opens the rear camera, fills the input and checks the ticket in once', async () => {
		expect( await start() ).toBe( true );

		expect(
			window.navigator.mediaDevices.getUserMedia
		).toHaveBeenCalledWith( {
			audio: false,
			video: { facingMode: 'environment' },
		} );
		expect( window.BarcodeDetector.lastOptions.formats ).toEqual( [
			'qr_code',
			'code_128',
			'ean_13',
		] );
		expect( context.cameraOn ).toBe( true );
		expect( form.querySelector( 'video' ).srcObject ).toBeTruthy();

		expect( submits ).toHaveBeenCalledTimes( 1 );
		expect( submits ).toHaveBeenCalledWith(
			'https://whollyticket.com/t/ABC123'
		);
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( REDEEM_URL );
		expect( JSON.parse( fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( {
			input: {
				event_id: 414996,
				code: 'https://whollyticket.com/t/ABC123',
			},
		} );
		expect( context.scanMessage ).toBe( 'Checked in: Jo March' );
		expect( context.scanBusy ).toBe( false );
	} );

	it( 'does not send the same code twice inside the debounce window, then scans the next ticket', async () => {
		await start();
		expect( submits ).toHaveBeenCalledTimes( 1 );

		// The ticket stays in view: frames keep reading it, nothing is sent.
		await jest.advanceTimersByTimeAsync(
			camera.CAMERA_TIMING.interval * 4
		);
		expect( submits ).toHaveBeenCalledTimes( 1 );

		// The next ticket goes through with no tap.
		detected = 'WT-0002-CD';
		await jest.advanceTimersByTimeAsync(
			camera.CAMERA_TIMING.interval * 2
		);
		expect( submits ).toHaveBeenCalledTimes( 2 );
		expect( submits ).toHaveBeenLastCalledWith( 'WT-0002-CD' );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'pauses decoding while a scan request is in flight', async () => {
		let release;
		global.fetch = jest.fn(
			() =>
				new Promise( ( resolve ) => {
					release = () =>
						resolve( {
							ok: true,
							json: () => Promise.resolve( { name: 'Jo March' } ),
						} );
				} )
		);
		window.fetch = global.fetch;
		await start();
		expect( context.scanBusy ).toBe( true );

		detected = 'WT-0002-CD';
		await jest.advanceTimersByTimeAsync(
			camera.CAMERA_TIMING.interval * 4
		);
		expect( submits ).toHaveBeenCalledTimes( 1 );

		release();
		await settle();
		expect( context.scanBusy ).toBe( false );
		await jest.advanceTimersByTimeAsync(
			camera.CAMERA_TIMING.interval * 2
		);
		expect( submits ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'shows a clear error when camera permission is denied', async () => {
		const denied = new Error( 'Permission denied' );
		denied.name = 'NotAllowedError';
		window.navigator.mediaDevices.getUserMedia = jest.fn( () =>
			Promise.reject( denied )
		);

		expect( await start() ).toBe( false );

		expect( context.cameraOn ).toBe( false );
		expect( context.cameraError ).toBe( true );
		expect( context.cameraMessage ).toBe(
			'Camera access was blocked. Allow the camera for this site in your browser settings, or type the code.'
		);
		expect( submits ).not.toHaveBeenCalled();
	} );

	it( 'says so when there is no camera or no camera API', async () => {
		const missing = new Error( 'Requested device not found' );
		missing.name = 'NotFoundError';
		window.navigator.mediaDevices.getUserMedia = jest.fn( () =>
			Promise.reject( missing )
		);
		await start();
		expect( context.cameraMessage ).toBe(
			'No camera found on this device. Type the code or use a scanner.'
		);

		delete window.navigator.mediaDevices;
		await start();
		expect( context.cameraError ).toBe( true );
		expect( context.cameraMessage ).toBe(
			'This browser cannot open the camera. Type the code or use a scanner.'
		);
	} );

	it( 'Stop camera stops every track and the scanning', async () => {
		await start();
		expect( submits ).toHaveBeenCalledTimes( 1 );

		global.__ecElement = stopButton;
		camera.actions.stopDoorCamera();

		expect( track.stop ).toHaveBeenCalledTimes( 1 );
		expect( context.cameraOn ).toBe( false );
		expect( form.querySelector( 'video' ).srcObject ).toBeNull();

		detected = 'WT-0002-CD';
		await jest.advanceTimersByTimeAsync(
			camera.CAMERA_TIMING.interval * 4
		);
		expect( submits ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads the bundled decoder from this site when there is no BarcodeDetector', async () => {
		delete window.BarcodeDetector;
		window.jsQR = jest.fn( () => ( { data: 'TICKET:777' } ) );
		jest.spyOn(
			window.HTMLCanvasElement.prototype,
			'getContext'
		).mockImplementation( () => ( {
			drawImage: jest.fn(),
			getImageData: ( x, y, w, h ) => ( {
				data: new Uint8ClampedArray( w * h * 4 ),
				width: w,
				height: h,
			} ),
		} ) );
		const video = form.querySelector( 'video' );
		Object.defineProperty( video, 'videoWidth', { value: 1280 } );
		Object.defineProperty( video, 'videoHeight', { value: 720 } );

		await start();

		expect( window.jsQR ).toHaveBeenCalled();
		expect( window.jsQR.mock.calls[ 0 ][ 1 ] ).toBe( 640 );
		expect( submits ).toHaveBeenCalledWith( 'TICKET:777' );
		delete window.jsQR;
	} );

	it( 'injects the local decoder script once, never a remote one', async () => {
		delete window.jsQR;
		const loading = camera.loadFallbackDecoder();
		const again = camera.loadFallbackDecoder();
		expect( again ).toBe( loading );
		const scripts = document.head.querySelectorAll( 'script' );
		const script = scripts[ scripts.length - 1 ];
		expect( script.getAttribute( 'src' ) ).toBe(
			'/wp-content/plugins/extrachill-events/assets/js/lib/jsqr.min.js'
		);
		window.jsQR = jest.fn();
		script.onload();
		await expect( loading ).resolves.toBe( window.jsQR );
		delete window.jsQR;
	} );

	describe( 'Scan button beside Find a name (extrachill#2409)', () => {
		async function toggle() {
			global.__ecElement = toggleButton;
			const open = await camera.actions.toggleDoorScan();
			await settle();
			return open;
		}

		it( 'opens the panel with the camera on, then closes it and stops the camera', async () => {
			expect( await toggle() ).toBe( true );
			expect( context.scanOpen ).toBe( true );
			expect( context.cameraOn ).toBe( true );
			expect(
				window.navigator.mediaDevices.getUserMedia
			).toHaveBeenCalledTimes( 1 );
			expect( context.scanMessage ).toBe( 'Checked in: Jo March' );

			expect( await toggle() ).toBe( false );
			expect( context.scanOpen ).toBe( false );
			expect( context.cameraOn ).toBe( false );
			expect( track.stop ).toHaveBeenCalledTimes( 1 );
			expect( context.scanSuccess ).toBe( false );
			expect( context.scanError ).toBe( false );
			expect( context.scanMessage ).toBe( '' );

			detected = 'WT-0002-CD';
			await jest.advanceTimersByTimeAsync(
				camera.CAMERA_TIMING.interval * 4
			);
			expect( submits ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'stays open with the code field focused when the camera cannot start', async () => {
			const denied = new Error( 'Permission denied' );
			denied.name = 'NotAllowedError';
			window.navigator.mediaDevices.getUserMedia = jest.fn( () =>
				Promise.reject( denied )
			);

			expect( await toggle() ).toBe( true );
			expect( context.scanOpen ).toBe( true );
			expect( context.cameraOn ).toBe( false );
			expect( context.cameraError ).toBe( true );
			jest.runOnlyPendingTimers();
			expect( document.activeElement ).toBe( input );

			// Closing clears the camera error, so reopening starts clean.
			await toggle();
			expect( context.cameraError ).toBe( false );
			expect( context.cameraMessage ).toBe( '' );
		} );

		it( 'Stop camera keeps the panel open for typed codes', async () => {
			await toggle();
			global.__ecElement = stopButton;
			camera.actions.stopDoorCamera();
			expect( context.cameraOn ).toBe( false );
			expect( context.scanOpen ).toBe( true );
		} );
	} );
} );
