<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- This CLI fixture defines multiple isolated WordPress doubles.
/**
 * Isolated ticket form POST/redirect/render fixture.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.Files.FileName.InvalidClassFileName, Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress doubles for one isolated request.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'MB_IN_BYTES', 1048576 );

class WP_Error {
	/** @var string Error code. */
	private $code;

	/** @var string Error message. */
	private $message;

	/**
	 * Error data.
	 *
	 * @var mixed
	 */
	private $data;

	public function __construct( $code, $message, $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_data() {
		return $this->data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
class Ticket_Setup_Redirect extends RuntimeException {}
class WP_Ability {
	public function execute( array $input ): WP_Error {
		$GLOBALS['ability_input'] = $input;

		$outstanding = array(
			'status'       => 409,
			'paid_tickets' => 2,
		);
		return new WP_Error( $GLOBALS['ticket_error'], 'The submitted ticket settings are invalid.', 'ticket_sales_outstanding' === $GLOBALS['ticket_error'] ? $outstanding : null );
	}
}

function wp_safe_redirect( $url, $status = 302 ) {
	throw new Ticket_Setup_Redirect( $url, $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Captures the raw redirect for assertions.
}
function get_current_user_id() {
	return $GLOBALS['ticket_user'];
}
function extrachill_events_user_can_set_up_event( $user, $event ) {
	return true;
}
function extrachill_events_user_can_set_up_tickets( $user, $event ) {
	return true;
}
function ec_get_artists_for_user( $user, $admin_override = false ) {
	return array( 52, 53 );
}
function ec_can_manage_artist( $user, $artist ) {
	return 7 === $user && 52 === $artist;
}
function ec_can_manage_artist_finances( $user, $artist ) {
	return ec_can_manage_artist( $user, $artist );
}
function ec_get_artist_identity( $by ) {
	return array( 'name' => 'Far Signal Tour' );
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['ticket_drafts'][ $key ] = $value;
}
function get_transient( $key ) {
	return $GLOBALS['ticket_drafts'][ $key ] ?? false;
}
function wp_unslash( $value ) {
	return $value;
}
function wp_parse_url( $url, $component ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Core shim.
}
function add_action( ...$args ) {}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}
function __( $text, $domain ) {
	return $text;
}
function _n( $single, $plural, $number, $domain ) {
	return 1 === $number ? $single : $plural;
}
function ec_events_get_venue_settings_url( $id ) {
	return 'https://events.extrachill.com/venue-settings?venue_id=' . $id;
}
function sanitize_text_field( $value ) {
	return trim( strip_tags( $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Core shim.
}
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) );
}
function add_query_arg( $args, $url ) {
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . implode( '&', array_map( static fn( $key, $value ) => $key . '=' . $value, array_keys( $args ), $args ) );
}
function extrachill_events_guest_list_url( $id ) {
	return 'https://events.extrachill.com/events/' . $id . '/guest-list';
}
function ec_get_shop_manager_url( $seller ) {
	return 'https://shop.extrachill.com/manage/?seller=' . $seller['type'] . ':' . $seller['id'];
}
function ec_feature_available( $feature, $user ) {
	return true;
}
function get_term( $id, $taxonomy ) {
	return (object) array(
		'term_id'  => $id,
		'taxonomy' => $taxonomy,
		'name'     => 'Venue ' . $id,
		'slug'     => 'venue-' . $id,
	);
}
function get_terms( $args ) {
	return 'venue' === $args['taxonomy'] ? array( get_term( 15, 'venue' ), get_term( 24, 'venue' ) ) : array();
}
function get_term_link( $term ) {
	return 'https://events.extrachill.com/venue/' . $term->slug;
}
function user_can( ...$args ) {
	return true;
}
function esc_url_raw( $url ) {
	return $url;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr( $value ) {
	return esc_html( $value );
}
function esc_url( $value ) {
	return esc_html( $value );
}
function esc_html_e( $text, $domain ) {
	echo esc_html( $text );
}
function checked( $actual, $expected = true ) {
	echo $actual === $expected ? 'checked' : '';
}
function selected( $actual, $expected ) {
	echo $actual === $expected ? 'selected' : '';
}
function admin_url( $path ) {
	return 'https://events.extrachill.com/wp-admin/' . $path;
}
function wp_nonce_field( $action ) {}
function get_post_meta( ...$args ) {
	return $GLOBALS['ticket_meta'];
}

$root = dirname( __DIR__, 2 );
require_once dirname( $root ) . '/extrachill-network/inc/commerce/currency.php';
require_once dirname( $root ) . '/extrachill-users/inc/teams/TeamMembershipRepository.php';
require_once $root . '/inc/core/PromoterAuthorityRepository.php';
require_once $root . '/inc/Abilities/CommerceSellerAbilities.php';
require_once $root . '/inc/Abilities/TicketAbilities.php';
require_once $root . '/inc/core/guest-list-host-screen.php';
require_once $root . '/inc/core/guest-list-management.php';

$event_id     = 31;
$ticket_user  = 7;
$ticket_error = $argv[1];
$currency     = $argv[2] ?? 'usd';
$confirmed    = 'confirm' === ( $argv[3] ?? '' );
$ticket_meta  = 'usd' === $currency ? '' : array( 'ticket_currency' => $currency );
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Simulate requests to the already nonce-checked handler.
$_POST = array(
	'tickets_enabled' => '1',
	'ticket_quantity' => '80',
	'ticket_seller'   => 'venue:24',
	'ticket_types'    => array(
		array(
			'name'  => 'Balcony',
			'price' => 'usd' === $currency ? '12.50' : '2000',
		),
	),
	'ticket_codes'    => array(
		array(
			'code'  => 'EARLY',
			'kind'  => 'percent',
			'value' => '10',
		),
	),
);
if ( 'ticket_sales_outstanding' === $ticket_error ) {
	unset( $_POST['tickets_enabled'] );
}
if ( 'zero' === ( $argv[3] ?? '' ) ) {
	$_POST['ticket_types'][0]['price'] = '0';
}
if ( $confirmed ) {
	$_POST['stop_sales_with_orders'] = '1';
}
try {
	extrachill_events_save_ticket_setup( new WP_Ability(), array( 'event' => (string) $event_id ) );
} catch ( Ticket_Setup_Redirect $redirect ) {
	parse_str( wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $_GET );
}
$settings = true;
$part     = 'tickets';
ob_start();
require $root . '/templates/guest-list-management.php';
$html        = ob_get_clean();
$ticket_user = 8;
$other_user  = extrachill_events_ticket_setup_feedback( $event_id );
$ticket_user = 7;
// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI fixture output for PHPUnit.
	array(
		'input'      => $GLOBALS['ability_input'],
		'url'        => $redirect->getMessage(),
		'status'     => $redirect->getCode(),
		'html'       => $html,
		'feedback'   => extrachill_events_ticket_setup_feedback( $event_id ),
		'other_user' => $other_user,
		'other_show' => extrachill_events_ticket_setup_feedback( 32 ),
	)
);
