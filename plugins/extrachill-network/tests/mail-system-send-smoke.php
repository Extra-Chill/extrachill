<?php
/**
 * Standalone tests for the platform mail wrappers: every send runs inside
 * PermissionHelper::run_as_system() (data-machine#3572) and WP_Error results
 * are normalized into the documented array envelope. Also covers the site
 * sender identity filter, the default template filter, and minimal-context
 * branded rendering and caller-owned sign-offs in both templates.
 */

namespace DataMachine\Abilities {

	class PermissionHelper {
		public static bool $system = false;
		public static int $entered = 0;

		public static function run_as_system( callable $callback ) {
			++self::$entered;
			$previous     = self::$system;
			self::$system = true;
			try {
				return $callback();
			} finally {
				self::$system = $previous;
			}
		}
	}
}

namespace {

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'EXTRACHILL_NETWORK_PLUGIN_DIR', dirname( __DIR__ ) . '/' );

$GLOBALS['mail_direct_result']  = null;
$GLOBALS['mail_direct_args']    = null;
$GLOBALS['mail_queued_result']  = null;
$GLOBALS['mail_queued_args']    = null;
$GLOBALS['mail_log_file']       = tempnam( sys_get_temp_dir(), 'mail-smoke-log-' );
ini_set( 'error_log', $GLOBALS['mail_log_file'] );

class WP_Error {
	private string $code;
	private string $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function add_action() {}

function add_filter( $hook, $callback ) {
	$GLOBALS['mail_filters'][ $hook ][] = $callback;
}

function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['mail_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}

function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, (array) $args );
}

$GLOBALS['mail_current_blog'] = 1;
$GLOBALS['mail_blog_stack']   = array();
$GLOBALS['mail_smtp_options'] = array(
	1 => array(
		'mail' => array(
			'mailer'     => 'smtp',
			'from_name'  => 'Extra Chill',
			'from_email' => 'noreply@extrachill.com',
		),
		'smtp' => array( 'host' => 'smtp.test' ),
	),
);

function get_current_blog_id() {
	return $GLOBALS['mail_current_blog'];
}

function ec_get_blog_id( $slug ) {
	return 'main' === $slug ? 1 : 0;
}

function ec_get_site_url( $slug ) {
	return 'https://' . $slug . '.example.com';
}

function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $value ) {
	return esc_html( $value );
}

function switch_to_blog( $blog_id ) {
	$GLOBALS['mail_blog_stack'][] = get_current_blog_id();
	$GLOBALS['mail_current_blog'] = $blog_id;
}

function restore_current_blog() {
	$GLOBALS['mail_current_blog'] = array_pop( $GLOBALS['mail_blog_stack'] );
}

function get_site_transient( $key ) {
	unset( $key );
	return false;
}

function set_site_transient( $key, $value, $ttl = 0 ) {
	unset( $key, $value, $ttl );
	return true;
}

function get_option( $name ) {
	if ( 'easy_wp_smtp' !== $name ) {
		throw new \RuntimeException( 'Unexpected mail option read: ' . $name );
	}
	return $GLOBALS['mail_smtp_options'][ get_current_blog_id() ] ?? false;
}

function is_email( $value ) {
	return filter_var( $value, FILTER_VALIDATE_EMAIL );
}

class FakeSendEmailAbility {
	public function execute( array $args ) {
		$GLOBALS['mail_direct_args'] = $args;
		$GLOBALS['mail_seen_system'] = DataMachine\Abilities\PermissionHelper::$system;
		return $GLOBALS['mail_direct_result'];
	}
}

class FakeSendEmailQueuedAbility {
	public function execute( array $args ) {
		$GLOBALS['mail_queued_args'] = $args;
		$GLOBALS['mail_seen_system'] = DataMachine\Abilities\PermissionHelper::$system;
		return $GLOBALS['mail_queued_result'];
	}
}

function wp_get_ability( $slug ) {
	if ( 'datamachine/send-email' === $slug ) {
		return new FakeSendEmailAbility();
	}
	if ( 'datamachine/send-email-queued' === $slug ) {
		return new FakeSendEmailQueuedAbility();
	}
	return null;
}

function wp_has_ability( $slug ) {
	return null !== wp_get_ability( $slug );
}

require_once dirname( __DIR__ ) . '/inc/core/mail.php';

function mail_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	echo "PASS: {$message}\n";
}

function mail_reset() {
	$GLOBALS['mail_direct_result']  = null;
	$GLOBALS['mail_direct_args']    = null;
	$GLOBALS['mail_queued_result']  = null;
	$GLOBALS['mail_queued_args']    = null;
	$GLOBALS['mail_seen_system']    = null;
	DataMachine\Abilities\PermissionHelper::$system  = false;
	DataMachine\Abilities\PermissionHelper::$entered = 0;
}

// --- Direct send runs as the system. ------------------------------------------

mail_reset();
$GLOBALS['mail_direct_result'] = array( 'success' => true, 'message' => 'sent' );
$result = ec_send_email( array( 'to' => 'fan@example.com', 'subject' => 'Hi' ) );

mail_assert( 1 === DataMachine\Abilities\PermissionHelper::$entered, 'ec_send_email() enters run_as_system once' );
mail_assert( true === $GLOBALS['mail_seen_system'], 'the direct ability executes inside the system context' );
mail_assert( false === DataMachine\Abilities\PermissionHelper::$system, 'the system context is left after the send' );
mail_assert( true === $result['success'], 'a successful direct send is returned untouched' );
mail_assert( ! array_key_exists( 'system', $GLOBALS['mail_direct_args'] ), 'no system input flag is sent to the ability' );
mail_assert( null === $GLOBALS['mail_queued_args'], 'a direct send never falls back to the queue' );

// --- Queued send runs as the system. ------------------------------------------

mail_reset();
$GLOBALS['mail_queued_result'] = array( 'success' => true, 'action_id' => 7 );
$result = ec_send_email_queued( array( 'to' => 'fan@example.com', 'subject' => 'Hi' ) );

mail_assert( 1 === DataMachine\Abilities\PermissionHelper::$entered && true === $GLOBALS['mail_seen_system'], 'ec_send_email_queued() executes inside the system context' );
mail_assert( 7 === $result['action_id'], 'a successful queued send is returned untouched' );
mail_assert( 1 === (int) $GLOBALS['mail_queued_args']['mail_site_id'] && 'extrachill/branded' === $GLOBALS['mail_queued_args']['template'], 'queued sends keep the resolved mail defaults' );

// --- WP_Error results are normalized, never returned raw. ---------------------

mail_reset();
$GLOBALS['mail_direct_result'] = new WP_Error( 'email_auth_ref_required', 'An authorized mailbox ref is required to send email.' );
$result = ec_send_email( array( 'to' => 'fan@example.com', 'subject' => 'Hi' ) );

mail_assert( is_array( $result ) && false === $result['success'], 'a refused direct send returns an array envelope with success => false' );
mail_assert( 'email_auth_ref_required' === $result['error_code'] && '' !== $result['error'], 'the envelope carries the error code and message' );

mail_reset();
$GLOBALS['mail_queued_result'] = new WP_Error( 'ability_invalid_permissions', 'Denied.' );
$result = ec_send_email_queued( array( 'to' => 'fan@example.com', 'subject' => 'Hi' ) );

mail_assert( is_array( $result ) && false === $result['success'] && 'ability_invalid_permissions' === $result['error_code'], 'a refused queued send is normalized too' );

// --- Data Machine site sender comes from the resolved SMTP site. -------------

$default = array( 'name' => 'Default sender', 'email' => 'wordpress@example.com' );
$main    = array( 'name' => 'Extra Chill', 'email' => 'noreply@extrachill.com' );
$studio  = array( 'name' => 'Studio sender', 'email' => 'studio@example.com' );
$hook    = 'datamachine_email_site_sender';

$GLOBALS['mail_smtp_options'][2] = array(
	'mail' => array( 'mailer' => 'smtp', 'from_name' => $studio['name'], 'from_email' => $studio['email'] ),
	'smtp' => array( 'host' => 'smtp.test' ),
);
$GLOBALS['mail_current_blog'] = 2;
mail_assert( $studio === apply_filters( $hook, $default ), 'a configured subsite uses its own sender identity' );

$GLOBALS['mail_current_blog'] = 3;
$GLOBALS['mail_smtp_options'][3] = array(
	'mail' => array( 'mailer' => 'mail', 'from_name' => 'Unconfigured subsite', 'from_email' => 'subsite@example.com' ),
);
mail_assert( $main === apply_filters( $hook, $default ), 'an unconfigured subsite uses the main SMTP sender' );
mail_assert( 3 === get_current_blog_id() && array() === $GLOBALS['mail_blog_stack'], 'cross-site sender lookup restores the caller blog' );

unset( $GLOBALS['mail_smtp_options'][1] );
mail_assert( $default === apply_filters( $hook, $default ), 'a missing SMTP option leaves the default unchanged' );
mail_assert( 3 === get_current_blog_id() && array() === $GLOBALS['mail_blog_stack'], 'a missing option still restores the caller blog' );

$invalid_senders = array(
	'missing name'   => array( 'from_email' => $main['email'] ),
	'missing email'  => array( 'from_name' => $main['name'] ),
	'blank name'     => array( 'from_name' => ' ', 'from_email' => $main['email'] ),
	'multiline name' => array( 'from_name' => "Extra\nChill", 'from_email' => $main['email'] ),
	'invalid email'  => array( 'from_name' => $main['name'], 'from_email' => 'not-an-email' ),
);
foreach ( $invalid_senders as $case => $mail ) {
	$GLOBALS['mail_smtp_options'][1] = array( 'mail' => $mail );
	mail_assert( $default === apply_filters( $hook, $default ), "a sender with {$case} leaves the default unchanged" );
}

// --- Data Machine defaults eligible site mail to the branded template. --------

$hook        = 'datamachine_email_default_template';
$template_id = apply_filters( $hook, '' );
mail_assert( 'extrachill/branded' === $template_id, 'an empty default selects the Extra Chill branded template' );
mail_assert( 'another/template' === apply_filters( $hook, 'another/template' ), 'a previously selected default is preserved' );

$templates = apply_filters( 'datamachine_email_templates', array() );
mail_assert( is_callable( $templates[ $template_id ] ?? null ), 'the default template is registered' );

$body    = '<p>Bot &amp; agent message</p>';
$subject = 'Updates &amp; news';
set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		throw new \ErrorException( $message, 0, $severity, $file, $line );
	},
	E_ALL
);
try {
	$html = $templates[ $template_id ]( array( 'body_html' => $body, 'subject_html' => $subject ) );
} finally {
	restore_error_handler();
}

mail_assert( str_contains( $html, '<title>' . $subject . '</title>' ), 'the branded wrapper uses the pre-escaped subject' );
$body_start = strpos( $html, '<body ' );
$body_end   = strpos( $html, '</body>' );
$message_at = strpos( $html, $body );
mail_assert( false !== $body_start && false !== $body_end && false !== $message_at && $body_start < $message_at && $message_at < $body_end && str_contains( $html, 'Explore the Platform' ), 'the message renders inside the branded wrapper without PHP diagnostics' );
mail_assert( ! str_contains( $html, '>Hey ' ) && ! str_contains( $html, 'margin:24px 0;' ) && ! str_contains( $html, 'mso-hide:all' ), 'missing greeting, CTA and preheader do not render empty elements' );

// --- Email templates leave the sign-off to the message body. -----------------

$sign_off = '<p>Much love,<br>Extra Chill</p>';
foreach ( array( 'extrachill/branded', 'extrachill/minimal' ) as $id ) {
	mail_assert( is_callable( $templates[ $id ] ?? null ), "{$id} is registered" );

	$unsigned_html = $templates[ $id ]( array( 'body_html' => $body ) );
	mail_assert( str_contains( $unsigned_html, $body ), "{$id} renders the message body" );
	mail_assert( 0 === substr_count( $unsigned_html, 'Much love' ), "{$id} does not add a sign-off" );

	$signed_html = $templates[ $id ]( array( 'body_html' => $body . $sign_off ) );
	mail_assert( 1 === substr_count( $signed_html, 'Much love' ), "{$id} renders exactly one caller-supplied sign-off" );
}

echo "mail-system-send-smoke: ok\n";
}
