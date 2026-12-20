<?php
/**
 * Focused smoke coverage for News Wire publication notifications.
 *
 * Run with: php tests/smoke-entity-notifications.php
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Post {
	public $ID = 14;
	public $post_author = 1;
	public $post_type = 'news_wire';
}

class WP_Error {}

$hooks = array();
$meta = array();
$notifications = array();
$resolved_entities = array();
$failed = 0;
$terms = array();

function add_filter( $name, $callback, $priority = 10, $accepted_args = 1 ) {
	global $hooks;
	$hooks[ $name ][ $priority ][] = array( $callback, $accepted_args );
}

function add_action( ...$args ) { add_filter( ...$args ); }

function apply_filters( $name, $value, ...$args ) {
	global $hooks;
	$priorities = $hooks[ $name ] ?? array();
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as list( $callback, $accepted_args ) ) {
			$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
		}
	}
	return $value;
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( (string) $value ); }
function sanitize_title( $value ) { return strtolower( $value ); }
function metadata_exists( $type, $post_id, $key ) { global $meta; return isset( $meta[ $post_id ][ $key ] ); }
function add_post_meta( $post_id, $key, $value, $unique ) { global $meta; if ( $unique && isset( $meta[ $post_id ][ $key ] ) ) { return false; } $meta[ $post_id ][ $key ] = $value; return true; }
function delete_post_meta( $post_id, $key ) { global $meta; unset( $meta[ $post_id ][ $key ] ); return true; }
function wp_get_post_terms( $post_id, $taxonomy, $args ) { global $terms; return $terms[ $taxonomy ] ?? array(); }
function absint( $value ) { return abs( (int) $value ); }
function __( $text ) { return $text; }
function get_the_title() { return 'The Festival Update'; }
function get_permalink() { return 'https://wire.extrachill.com/news/the-festival-update/'; }

// Use the Users resolver with a fake database to verify the real identity and authorization filters.
$wpdb = new class() {
	public $base_prefix = 'wp_';

	public function prepare( $query, ...$args ) { return $args; }

	public function get_col( $entity ) {
		global $resolved_entities;
		$resolved_entities[] = $entity;
		return 'big-fest' === $entity[2] ? array( 7, 8 ) : array( 8, 9 );
	}
};

function ec_users_notify_with_receipts( $recipients, $payload ) {
	global $notifications, $failed;
	$notifications[] = array( $recipients, $payload );
	return array( 'failed' => $failed );
}

$users_path = getenv( 'EXTRACHILL_USERS_PATH' ) ?: dirname( __DIR__, 2 ) . '/extrachill-users';
require rtrim( $users_path, '/' ) . '/inc/entity-subscriptions/service.php';
require dirname( __DIR__ ) . '/includes/entity-notifications.php';

function expect( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }

$post = new WP_Post();
$producer_filter = 'extrachill_users_entity_subscription_producer_authorized';
expect( apply_filters( $producer_filter, false, 'festival_wire' ), 'The existing receipt producer must be authorized.' );
expect( ! apply_filters( $producer_filter, false, 'other-producer' ), 'Other producers must not be authorized.' );

$terms = array( 'festival' => array( 'big-fest', 'small-fest' ) );
apply_filters( 'transition_post_status', 'pending', 'draft', $post );
expect( ! $notifications && ! $meta, 'Pending review must not deliver or claim a notification.' );

apply_filters( 'transition_post_status', 'publish', 'pending', $post );
expect( array( array( 'festival', 'festival', 'big-fest' ), array( 'festival', 'festival', 'small-fest' ) ) === $resolved_entities, 'Every attached festival slug must resolve via its registered identity.' );
expect( 1 === count( $notifications ), 'Pending-to-published News Wire posts must deliver one notification batch.' );
expect( array( 7, 8, 9 ) === $notifications[0][0], 'Recipients across festival terms must be deduplicated.' );
expect( 'news_wire_update' === $notifications[0][1]['type'], 'Delivery must use the News Wire payload type.' );
expect( 14 === $notifications[0][1]['item_id'], 'Delivery must reference the published post.' );
expect( 'festival_wire' === $notifications[0][1]['producer'], 'Delivery must keep the existing producer namespace.' );
expect( 'post:14' === $notifications[0][1]['idempotency_key'], 'Delivery must use an immutable post idempotency key.' );
expect( metadata_exists( 'post', 14, '_ec_news_wire_notification_sent' ), 'A successful delivery must set the new claim.' );

apply_filters( 'transition_post_status', 'publish', 'publish', $post );
apply_filters( 'transition_post_status', 'publish', 'pending', $post );
expect( 1 === count( $notifications ), 'Published edits and republication must not resend.' );

$post->ID = 15;
$meta[15]['_ec_news_wire_festival_notification_sent'] = '1';
apply_filters( 'transition_post_status', 'publish', 'pending', $post );
expect( 1 === count( $notifications ) && 2 === count( $resolved_entities ), 'A migrated post with a legacy claim must skip recipient resolution and delivery.' );

$post->ID = 16;
$terms = array( 'artist' => array( 'an-artist' ) );
apply_filters( 'transition_post_status', 'publish', 'draft', $post );
expect( 1 === count( $notifications ) && ! isset( $meta[16] ), 'Artist-only posts must not deliver or claim until artist subscriptions are supported.' );

$terms['festival'] = array( 'big-fest' );
$post->ID = 17;
apply_filters( 'transition_post_status', 'publish', 'draft', $post );
expect( 2 === count( $notifications ) && 3 === count( $resolved_entities ), 'Mixed posts must deliver using festival terms only.' );
expect( array( 7, 8 ) === $notifications[1][0], 'Mixed posts must deliver to the festival audience.' );

$post->ID = 18;
$post->post_type = 'post';
apply_filters( 'transition_post_status', 'publish', 'draft', $post );
expect( 2 === count( $notifications ) && ! isset( $meta[18] ), 'Unrelated post types must not notify.' );

$post->ID = 19;
$post->post_type = 'festival_wire';
$failed = 1;
apply_filters( 'transition_post_status', 'publish', 'draft', $post );
expect( 3 === count( $notifications ) && ! metadata_exists( 'post', 19, '_ec_news_wire_notification_sent' ), 'Legacy Wire posts must also deliver, and receipt failures must release the claim.' );

$failed = 0;
apply_filters( 'transition_post_status', 'publish', 'draft', $post );
expect( 4 === count( $notifications ) && metadata_exists( 'post', 19, '_ec_news_wire_notification_sent' ), 'A successful retry must keep the claim.' );
expect( $notifications[2][1]['idempotency_key'] === $notifications[3][1]['idempotency_key'], 'Retries must keep the receipt key.' );

print "News Wire entity notification smoke test passed.\n";
