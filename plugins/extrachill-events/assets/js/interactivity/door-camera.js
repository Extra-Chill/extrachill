/**
 * `extrachill/events` piece: scan tickets with the phone camera at the door
 * (extrachill#2360).
 *
 * Server half: extrachill_events_door_camera_interactivity()
 * (inc/core/interactivity-rsvp-pass.php) seeds `state.doorCamera`
 * ({ decoderUrl, text }), and templates/guest-list-door.php prints the
 * Scan with camera / Stop camera buttons and the `<video>` inside the Scan a
 * ticket form (`[data-door-scan]`), whose context carries `cameraOn`,
 * `cameraError` and `cameraMessage` next to the rsvp-pass piece's
 * `scanBusy` / `scanMessage`.
 *
 * Scan with camera opens the rear camera inline and decodes each frame:
 * the native `BarcodeDetector` (QR plus Code 128, Code 39, EAN-13, UPC-A,
 * ITF and friends) where the browser has one; otherwise (iOS Safari) the
 * jsQR decoder bundled with the plugin (assets/js/lib/jsqr.min.js, QR
 * only), loaded from this site only the first time the camera starts. A
 * decoded code goes into the scan input and the form is submitted, so the
 * rsvp-pass piece's `actions.scanDoorTicket` checks it in and shows its
 * usual messages. Decoding pauses while that request is in flight, the same
 * code is not sent again while it stays in view (or within
 * CAMERA_TIMING.debounce of the last sighting), and the next ticket scans
 * with no extra tap. Stop camera (or leaving the page) stops every track.
 * The text field keeps working for wedge scanners and typing.
 *
 * The Scan button beside Find a name (extrachill#2409) opens and closes the
 * scan panel (`context.scanOpen`): opening starts the camera, with the
 * Ticket code field, Check in ticket and Stop camera in the panel; closing
 * stops the camera and clears the last result, so closed scanning takes no
 * room but that button.
 */
/**
 * WordPress dependencies
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

/** Native BarcodeDetector formats worth asking for, in preference order. */
export const BARCODE_FORMATS = [
	'qr_code',
	'code_128',
	'code_39',
	'ean_13',
	'upc_a',
	'itf',
	'ean_8',
	'upc_e',
	'codabar',
	'code_93',
	'pdf417',
	'aztec',
	'data_matrix',
];

/**
 * Loop timing in ms. `interval`: pause between decode attempts; `debounce`:
 * how long the same code must be out of view before it is sent again.
 */
export const CAMERA_TIMING = { interval: 250, debounce: 2500 };

/** Largest frame edge handed to the fallback decoder, in px. */
const FALLBACK_MAX_EDGE = 640;

/** Running camera per Scan a ticket form. */
const cameras = new WeakMap();

/** One fallback decoder load per page. */
let fallbackDecoder = null;

/**
 * Shared piece config (`state.doorCamera`), tolerant of a missing state.
 *
 * @return {Object} Config.
 */
function config() {
	return ( state && state.doorCamera ) || {};
}

/**
 * Translated copy with the English source as a fallback.
 *
 * @param {string} key      Text key under `state.doorCamera.text`.
 * @param {string} fallback English fallback.
 * @return {string} Copy.
 */
function text( key, fallback ) {
	const copy = config().text || {};
	return copy[ key ] || fallback;
}

/**
 * The Scan a ticket form an element belongs to.
 *
 * @param {Element|null} element Element inside (or the) form.
 * @return {HTMLFormElement|null} Form.
 */
function scanForm( element ) {
	return element && element.closest
		? element.closest( '[data-door-scan]' )
		: null;
}

/**
 * Door staff copy for a getUserMedia failure.
 *
 * @param {Error|null} error getUserMedia rejection, or null when the browser has no camera API.
 * @return {string} Message.
 */
export function cameraErrorMessage( error ) {
	const name = ( error && error.name ) || '';
	if ( ! error ) {
		return text(
			'unsupported',
			'This browser cannot open the camera. Type the code or use a scanner.'
		);
	}
	if ( 'NotAllowedError' === name || 'SecurityError' === name ) {
		return text(
			'denied',
			'Camera access was blocked. Allow the camera for this site in your browser settings, or type the code.'
		);
	}
	if (
		'NotFoundError' === name ||
		'OverconstrainedError' === name ||
		'DevicesNotFoundError' === name
	) {
		return text(
			'noCamera',
			'No camera found on this device. Type the code or use a scanner.'
		);
	}
	if ( 'NotReadableError' === name || 'TrackStartError' === name ) {
		return text(
			'busy',
			'The camera is in use by another app. Close it and try again.'
		);
	}
	return text(
		'failed',
		'Could not start the camera. Type the code or use a scanner.'
	);
}

/**
 * Load the bundled jsQR decoder once, from this plugin (never a CDN).
 *
 * @return {Promise<function(Uint8ClampedArray, number, number, Object): ?Object>} jsQR.
 */
export function loadFallbackDecoder() {
	if ( window.jsQR ) {
		return Promise.resolve( window.jsQR );
	}
	if ( fallbackDecoder ) {
		return fallbackDecoder;
	}
	const url = config().decoderUrl;
	if ( ! url ) {
		return Promise.reject( new Error( 'No decoder URL' ) );
	}
	fallbackDecoder = new Promise( ( resolve, reject ) => {
		const script = document.createElement( 'script' );
		script.src = url;
		script.async = true;
		script.onload = () =>
			window.jsQR
				? resolve( window.jsQR )
				: reject( new Error( 'Decoder did not load' ) );
		script.onerror = () => reject( new Error( 'Decoder did not load' ) );
		document.head.appendChild( script );
	} ).catch( ( error ) => {
		fallbackDecoder = null;
		throw error;
	} );
	return fallbackDecoder;
}

/**
 * A frame decoder for this browser: native BarcodeDetector when it can
 * read at least QR codes, else the bundled jsQR (QR only).
 *
 * @return {Promise<function(HTMLVideoElement): Promise<string>>} Resolves '' when a frame holds no code.
 */
export async function createDecoder() {
	const Detector = window.BarcodeDetector;
	if ( Detector ) {
		try {
			let formats = BARCODE_FORMATS;
			if ( 'function' === typeof Detector.getSupportedFormats ) {
				const supported = await Detector.getSupportedFormats();
				formats = BARCODE_FORMATS.filter( ( format ) =>
					supported.includes( format )
				);
			}
			if ( formats.length ) {
				const detector = new Detector( { formats } );
				return async ( video ) => {
					const found = await detector.detect( video );
					const first = ( found || [] ).find(
						( result ) => result && result.rawValue
					);
					return first ? String( first.rawValue ) : '';
				};
			}
		} catch {
			// Fall through to the bundled decoder.
		}
	}

	const jsQR = await loadFallbackDecoder();
	const canvas = document.createElement( 'canvas' );
	const context2d = canvas.getContext( '2d', { willReadFrequently: true } );
	return async ( video ) => {
		const width = video.videoWidth;
		const height = video.videoHeight;
		if ( ! context2d || ! width || ! height ) {
			return '';
		}
		const scale = Math.min(
			1,
			FALLBACK_MAX_EDGE / Math.max( width, height )
		);
		canvas.width = Math.round( width * scale );
		canvas.height = Math.round( height * scale );
		context2d.drawImage( video, 0, 0, canvas.width, canvas.height );
		const image = context2d.getImageData(
			0,
			0,
			canvas.width,
			canvas.height
		);
		const result = jsQR( image.data, image.width, image.height, {
			inversionAttempts: 'attemptBoth',
		} );
		return result && result.data ? String( result.data ) : '';
	};
}

/**
 * Stop a form's camera: every track, the loop, and the video.
 *
 * @param {HTMLFormElement} form Scan a ticket form.
 */
export function stopCamera( form ) {
	const camera = form ? cameras.get( form ) : null;
	if ( ! camera ) {
		return;
	}
	cameras.delete( form );
	camera.running = false;
	clearTimeout( camera.timer );
	if ( camera.stream ) {
		camera.stream.getTracks().forEach( ( track ) => track.stop() );
	}
	if ( camera.video ) {
		camera.video.srcObject = null;
	}
	window.removeEventListener( 'pagehide', camera.onPageHide );
	camera.context.cameraOn = false;
}

/**
 * Send a decoded code through the Scan a ticket form (and so
 * `actions.scanDoorTicket`), unless it is the code just sent and it has
 * not left view for CAMERA_TIMING.debounce.
 *
 * @param {Object} camera Running camera.
 * @param {string} code   Decoded text.
 * @return {boolean} Whether the code was sent.
 */
function submitCode( camera, code ) {
	const now = Date.now();
	const repeat =
		code === camera.lastCode &&
		now - camera.lastAt < CAMERA_TIMING.debounce;
	camera.lastAt = now;
	if ( repeat ) {
		return false;
	}
	camera.lastCode = code;

	const input = camera.form.querySelector( 'input[name="scan_code"]' );
	if ( ! input ) {
		return false;
	}
	input.value = code;
	if ( 'function' === typeof camera.form.requestSubmit ) {
		camera.form.requestSubmit();
	} else {
		camera.form.dispatchEvent(
			new window.Event( 'submit', { bubbles: true, cancelable: true } )
		);
	}
	return true;
}

/**
 * Decode one frame and send what it holds. Skipped while a scan request is
 * in flight.
 *
 * @param {HTMLFormElement} form Scan a ticket form.
 * @return {Promise<boolean>} Whether a code was sent.
 */
export async function scanFrame( form ) {
	const camera = cameras.get( form );
	if ( ! camera || ! camera.running || camera.context.scanBusy ) {
		return false;
	}
	let code = '';
	try {
		code = ( await camera.decode( camera.video ) ).trim();
	} catch {
		code = '';
	}
	if ( ! code || ! camera.running || camera.context.scanBusy ) {
		return false;
	}
	return submitCode( camera, code );
}

/**
 * Decode, wait, repeat until the camera stops.
 *
 * @param {Object} camera Running camera.
 */
function loop( camera ) {
	if ( ! camera.running ) {
		return;
	}
	scanFrame( camera.form ).then( () => {
		if ( camera.running ) {
			camera.timer = setTimeout(
				() => loop( camera ),
				CAMERA_TIMING.interval
			);
		}
	} );
}

/**
 * Open the rear camera in a form's video and start scanning.
 *
 * @param {HTMLFormElement} form    Scan a ticket form.
 * @param {Object}          context The form's Interactivity context.
 * @return {Promise<boolean>} Whether the camera started.
 */
export async function startCamera( form, context ) {
	if ( ! form || cameras.has( form ) || context.cameraStarting ) {
		return false;
	}
	context.cameraError = false;
	context.cameraMessage = '';

	const media = window.navigator && window.navigator.mediaDevices;
	if ( ! media || 'function' !== typeof media.getUserMedia ) {
		context.cameraError = true;
		context.cameraMessage = cameraErrorMessage( null );
		return false;
	}

	context.cameraStarting = true;
	let stream = null;
	try {
		stream = await media.getUserMedia( {
			audio: false,
			video: { facingMode: 'environment' },
		} );
		const decode = await createDecoder();
		const video = form.querySelector( 'video[data-door-camera-video]' );
		if ( ! video ) {
			throw new Error( 'No video element' );
		}
		video.setAttribute( 'playsinline', '' );
		video.muted = true;
		video.srcObject = stream;

		const camera = {
			form,
			context,
			stream,
			video,
			decode,
			running: true,
			timer: null,
			lastCode: '',
			lastAt: 0,
		};
		camera.onPageHide = () => stopCamera( form );
		cameras.set( form, camera );
		window.addEventListener( 'pagehide', camera.onPageHide );
		context.cameraOn = true;

		try {
			const playing = video.play();
			if ( playing && playing.catch ) {
				playing.catch( () => {} );
			}
		} catch {
			// Autoplay of a muted inline video is allowed; nothing to do.
		}
		loop( camera );
		return true;
	} catch ( error ) {
		if ( stream ) {
			stream.getTracks().forEach( ( track ) => track.stop() );
		}
		context.cameraError = true;
		context.cameraMessage =
			error && error.name
				? cameraErrorMessage( error )
				: text(
						'failed',
						'Could not start the camera. Type the code or use a scanner.'
					);
		return false;
	} finally {
		context.cameraStarting = false;
	}
}

/**
 * Open or close the scan panel. Opening starts the camera; if the camera
 * cannot start, the Ticket code field gets focus for typing or a scanner.
 * Closing stops the camera and clears the last result.
 *
 * @param {HTMLFormElement|null} form    Scan a ticket form.
 * @param {Object}               context The form's Interactivity context.
 * @return {Promise<boolean>} Whether the panel is open.
 */
export async function toggleScan( form, context ) {
	if ( context.scanOpen ) {
		stopCamera( form );
		context.scanOpen = false;
		context.scanError = false;
		context.scanSuccess = false;
		context.scanMessage = '';
		context.cameraError = false;
		context.cameraMessage = '';
		return false;
	}
	context.scanOpen = true;
	const started = await startCamera( form, context );
	if ( ! started && form && context.scanOpen ) {
		const input = form.querySelector( 'input[name="scan_code"]' );
		if ( input ) {
			setTimeout( () => input.focus(), 0 );
		}
	}
	return true;
}

export const { state, actions } = store( 'extrachill/events', {
	state: {},
	actions: {
		/**
		 * The Scan button beside Find a name: open (camera on) or close.
		 *
		 * @return {Promise<boolean>} Whether the panel is open.
		 */
		toggleDoorScan() {
			return toggleScan( scanForm( getElement().ref ), getContext() );
		},

		/**
		 * Scan with camera.
		 *
		 * @return {Promise<boolean>} Whether the camera started.
		 */
		startDoorCamera() {
			return startCamera( scanForm( getElement().ref ), getContext() );
		},

		/**
		 * Stop camera: stops every track.
		 */
		stopDoorCamera() {
			stopCamera( scanForm( getElement().ref ) );
		},
	},
} );
