/**
 * AttendanceButton — single-event attendance toggle.
 *
 * Headless React replacement for the old assets/js/concert-tracking.js IIFE.
 * Renders the "Going / Check In / I Was There" button in the Event Details
 * action row and toggles attendance via the shared useMarkAttendance hook.
 *
 * Initial state is server-rendered into the mount props (buttons.php) so the
 * first paint matches the prior server output (label, marked state, count).
 *
 * Theme button classes:
 *   - button-secondary (green accent) when marked
 *   - button-tertiary (neutral) or button-primary (primary) when unmarked
 *
 * @package
 */

/**
 * WordPress dependencies
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import useMarkAttendance from './useMarkAttendance';
import dispatchAttendanceChanged from './dispatchAttendanceChanged';
import dispatchLoginPrompted from './dispatchLoginPrompted';
import GuestAttendanceForm from './GuestAttendanceForm';
import recordGuestPrompt from './recordGuestPrompt';

/**
 * @param {Object}  props                  Component properties.
 * @param {number}  props.eventId          Event post ID.
 * @param {number}  props.blogId           Blog ID the event lives on.
 * @param {boolean} props.isLoggedIn       Whether a user is logged in.
 * @param {boolean} props.initialMarked    Server-rendered marked state.
 * @param {number}  props.initialCount     Server-rendered attendee count.
 * @param {string}  props.labelDefault     Label when unmarked.
 * @param {string}  props.labelActive      Label when marked.
 * @param {string}  props.loginUrl         Login URL for logged-out users.
 * @param {string}  props.redirectTo       Optional post-login URL; defaults to the current URL.
 * @param {boolean} props.pendingIntent    Whether a signed attendance continuation should resume.
 * @param {string}  props.intentToken      Signed continuation added before authentication.
 * @param {boolean} props.primary          Use primary styling when unmarked.
 * @param {boolean} props.focusOnMount     Focus the attendance button on arrival.
 * @param {string}  props.analyticsContext Optional path attribution.
 * @param {string}  props.timing           Event timing: upcoming|ongoing|past.
 * @param {string}  props.variant          Presentation variant (e.g. past-hero).
 * @param {Object}  props.guest            Logged-out email step config: endpoint, promptEndpoint, turnstileHtml, digestCity.
 */
const AttendanceButton = ( {
	eventId,
	blogId,
	isLoggedIn,
	initialMarked,
	initialCount,
	labelDefault,
	labelActive,
	loginUrl,
	redirectTo,
	pendingIntent,
	intentToken,
	primary,
	focusOnMount,
	analyticsContext,
	timing,
	variant,
	guest,
} ) => {
	const [ marked, setMarked ] = useState( !! initialMarked );
	const [ countLabel, setCountLabel ] = useState(
		initialCount && initialCount.label ? initialCount.label : ''
	);
	const { mark, isMarking, error } = useMarkAttendance();
	const buttonRef = useRef( null );
	const attemptedIntent = useRef( false );
	const [ status, setStatus ] = useState( '' );
	const [ guestOpen, setGuestOpen ] = useState( false );
	const promptRecorded = useRef( false );
	const recordedSteps = useRef( new Set() );
	const guestEndpoint = guest?.endpoint;
	const promptEndpoint = guest?.promptEndpoint;

	// Like the prompt event, each step counts once per page load.
	const recordStep = useCallback(
		( step ) => {
			if ( recordedSteps.current.has( step ) ) {
				return;
			}
			recordedSteps.current.add( step );
			recordGuestPrompt( promptEndpoint, {
				blogId,
				analyticsContext,
				step,
			} );
		},
		[ analyticsContext, blogId, promptEndpoint ]
	);

	useEffect( () => {
		if ( focusOnMount ) {
			buttonRef.current?.focus();
		}
	}, [ focusOnMount ] );

	const completeIntent = useCallback(
		( response = null ) => {
			const resolvedMarked = response ? !! response.marked : true;
			setMarked( resolvedMarked );
			if ( response ) {
				setCountLabel(
					response.count > 0 ? response.count_label || '' : ''
				);
			}
			setStatus( 'Attendance saved.' );
			const url = new URL( window.location.href );
			url.searchParams.delete( 'ec_attendance_intent' );
			window.history.replaceState( {}, '', url.toString() );
			buttonRef.current?.focus();
			dispatchAttendanceChanged( {
				eventId,
				blogId,
				marked: resolvedMarked,
				firstMark: !! ( response && response.first_mark ),
			} );
		},
		[ blogId, eventId ]
	);

	useEffect( () => {
		if (
			! isLoggedIn ||
			! pendingIntent ||
			attemptedIntent.current ||
			isMarking
		) {
			return;
		}
		attemptedIntent.current = true;
		if ( marked ) {
			completeIntent();
			return;
		}
		mark( {
			eventId,
			blogId,
			marked: true,
			source: 'intent',
			...( analyticsContext && { analyticsContext } ),
		} )
			.then( ( response ) => response && completeIntent( response ) )
			.catch( () => {
				attemptedIntent.current = false;
				setStatus( '' );
			} );
	}, [
		analyticsContext,
		blogId,
		completeIntent,
		eventId,
		isLoggedIn,
		isMarking,
		mark,
		marked,
		pendingIntent,
	] );

	// The single place the logged-out login/signup gate is shown. Announces
	// attendance_login_prompted (once per page load per event) as the gate
	// appears, then hands the visitor to it.
	const showLoginGate = () => {
		dispatchLoginPrompted( {
			eventId,
			blogId,
			timing,
			context:
				analyticsContext ||
				( variant === 'past-hero' ? 'past_hero' : '' ),
		} );
		// Composition can pass an explicit redirectTo (e.g. deep-link into the
		// archive/import flow); otherwise fall back to the current request URL.
		const target = loginUrl || '/login';
		// Keep the landing URL (including its RSVP marker) on the round trip.
		const returnTo = redirectTo || window.location.href;
		const continuation = new URL( returnTo, window.location.href );
		if ( intentToken ) {
			continuation.searchParams.set( 'ec_attendance_intent', intentToken );
		}
		const login = new URL( target, window.location.href );
		login.searchParams.set( 'redirect_to', continuation.toString() );
		window.location.href = login.toString();
	};

	const handleClick = () => {
		// Logged-out with the email step available: open it inline instead
		// of the login wall, and record the prompt once.
		if ( ! isLoggedIn && guestEndpoint ) {
			setGuestOpen( ! guestOpen );
			if ( ! guestOpen && ! promptRecorded.current ) {
				promptRecorded.current = true;
				recordGuestPrompt( promptEndpoint, {
					blogId,
					analyticsContext,
				} );
			}
			return;
		}

		if ( ! isLoggedIn ) {
			showLoginGate();
			return;
		}

		if ( isMarking ) {
			return;
		}

		// Optimistic flip.
		const previous = marked;
		setMarked( ! previous );

		mark( {
			eventId,
			blogId,
			marked: ! previous,
			...( analyticsContext && { analyticsContext } ),
		} )
			.then( ( response ) => {
				if ( ! response ) {
					return;
				}
				// Reconcile with server truth.
				setMarked( !! response.marked );
				setStatus(
					response.marked
						? 'Attendance saved.'
						: 'Attendance removed.'
				);
				setCountLabel(
					response.count > 0 ? response.count_label || '' : ''
				);
				// The request has resolved — the server-side mark/unmark
				// write (and anything hooked to it, e.g. an RSVP perk pass)
				// has already happened. Announce the public contract.
				dispatchAttendanceChanged( {
					eventId,
					blogId,
					marked: !! response.marked,
					firstMark: !! response.first_mark,
				} );
			} )
			.catch( () => {
				// Revert; the hook exposes the error message.
				setMarked( previous );
				setStatus( '' );
			} );
	};

	const label = marked ? labelActive : labelDefault;
	const unmarkedClass = primary ? 'button-primary' : 'button-tertiary';
	const buttonClass = marked ? 'button-secondary' : unmarkedClass;

	return (
		<>
			<button
				ref={ buttonRef }
				type="button"
				className={ `ec-attendance__button ${ buttonClass } button-medium` }
				data-ec-track={
					isLoggedIn ? 'attendance-member' : 'attendance-anonymous'
				}
				onClick={ handleClick }
				disabled={ isMarking }
				aria-pressed={ marked }
				aria-busy={ isMarking }
				{ ...( ! isLoggedIn &&
					guestEndpoint && { 'aria-expanded': guestOpen } ) }
			>
				{ marked && (
					<span className="ec-attendance__check" aria-hidden="true">
						{ '\u2713' }
					</span>
				) }
				<span className="ec-attendance__label">{ label }</span>
			</button>
			{ countLabel && (
				<span className="ec-attendance__count">{ countLabel }</span>
			) }
			{ error && (
				<span className="ec-attendance__error" role="alert">
					{ error }
				</span>
			) }
			{ guestOpen && (
				<div className="ec-attendance__prompt">
					<GuestAttendanceForm
						eventId={ eventId }
						blogId={ blogId }
						endpoint={ guestEndpoint }
						turnstileHtml={ guest.turnstileHtml || '' }
						digestCity={ guest.digestCity || '' }
						analyticsContext={ analyticsContext }
						onLogin={ showLoginGate }
						onStep={ recordStep }
					/>
				</div>
			) }
			<span
				className="ec-attendance__status"
				role="status"
				aria-live="polite"
				aria-atomic="true"
			>
				{ status }
			</span>
		</>
	);
};

export default AttendanceButton;
