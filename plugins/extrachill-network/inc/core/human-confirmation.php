<?php
/**
 * Request-scoped human confirmation and single-use continuation records.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/** Describe an operation that needs a human answer before it executes. */
function ec_human_confirmation_required( string $key, array $args ): WP_Error {
	return new WP_Error(
		'human_confirmation_required',
		$args['message'],
		array(
			'status'       => 409,
			'confirmation' => array(
				'key'  => $key,
				'blog' => (int) get_current_blog_id(),
			) + $args,
		)
	);
}

/** Hash the operation input, independent of object property order. */
function ec_human_confirmation_digest( array $input ): string {
	$json = wp_json_encode( ec_human_confirmation_canonical_input( $input ), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION );
	if ( false === $json ) {
		throw new JsonException( 'Could not encode human confirmation input.' );
	}
	return hash( 'sha256', $json );
}

/** Normalize keys recursively while preserving list order and scalar types. */
function ec_human_confirmation_canonical_input( array $input ): array {
	// array_keys() check instead of array_is_list(): the plugin supports PHP 8.0.
	if ( array() !== $input && array_keys( $input ) !== range( 0, count( $input ) - 1 ) ) {
		ksort( $input, SORT_STRING );
	}
	foreach ( $input as &$value ) {
		if ( is_array( $value ) ) {
			$value = ec_human_confirmation_canonical_input( $value );
		}
	}
	return $input;
}

/** Use the network's main site options table (unique option names and atomic deletion). */
function ec_human_confirmation_on_storage_site( callable $callback ) {
	$main     = is_multisite() ? (int) get_main_site_id() : (int) get_current_blog_id();
	$switched = (int) get_current_blog_id() !== $main;
	if ( $switched ) {
		switch_to_blog( $main );
	}
	try {
		return $callback();
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/** Store a private record for up to ten minutes and return its opaque handle. */
function ec_human_confirmation_store( string $kind, array $record ): ?string {
	if ( ! get_current_user_id() || ! in_array( $kind, array( 'context', 'pending', 'grant' ), true ) ) {
		return null;
	}
	$handle = bin2hex( random_bytes( 24 ) );
	$option = '_ec_confirmation_' . $handle;
	$record = array(
		'kind'    => $kind,
		'user_id' => get_current_user_id(),
		'expires' => time() + 600,
	) + $record;

	return ec_human_confirmation_on_storage_site(
		static function () use ( $handle, $option, $record ) {
			if ( ! add_option( $option, $record, '', false ) ) {
				return null;
			}
			if ( ! wp_schedule_single_event( $record['expires'], 'ec_human_confirmation_cleanup', array( $handle ) ) ) {
				delete_option( $option );
				return null;
			}
			return $handle;
		}
	);
}

/** Read only live records belonging to the authenticated user. */
function ec_human_confirmation_read( string $handle, string $kind ): ?array {
	if ( ! preg_match( '/\A[a-f0-9]{48}\z/', $handle ) || ! get_current_user_id() ) {
		return null;
	}
	$record = ec_human_confirmation_on_storage_site( static fn () => get_option( '_ec_confirmation_' . $handle ) );
	return is_array( $record )
		&& ( $record['kind'] ?? null ) === $kind
		&& get_current_user_id() === ( $record['user_id'] ?? null )
		&& time() < ( $record['expires'] ?? 0 ) ? $record : null;
}

/** Remove a record after validation. Only the caller that deletes it may proceed. */
function ec_human_confirmation_delete( string $handle ): bool {
	if ( ! preg_match( '/\A[a-f0-9]{48}\z/', $handle ) ) {
		return false;
	}
	return ec_human_confirmation_on_storage_site( static fn () => delete_option( '_ec_confirmation_' . $handle ) );
}
add_action( 'ec_human_confirmation_cleanup', 'ec_human_confirmation_delete' );

/** Open a context only for the lifetime of the given dispatch callback. */
function ec_human_confirmation_with_context( array $context, callable $dispatch ) {
	$previous                                 = $GLOBALS['ec_human_confirmation_context'] ?? null;
	$GLOBALS['ec_human_confirmation_context'] = $context;
	try {
		return $dispatch();
	} finally {
		$GLOBALS['ec_human_confirmation_context'] = $previous;
	}
}

/** Rehydrate a forwarded context or grant only for its original user. */
function ec_human_confirmation_rehydrate( string $handle ): array {
	$grant = ec_human_confirmation_read( $handle, 'grant' );
	if ( null !== $grant ) {
		return array(
			'channel'     => $grant['channel'],
			'grant'       => $handle,
			'can_confirm' => false,
		);
	}
	$context = ec_human_confirmation_read( $handle, 'context' );
	// A missing/invalid handle must not switch a forwarded call into the web path.
	return $context ?? array(
		'can_confirm'    => false,
		'invalid_handle' => 'unavailable' !== $handle,
	);
}

/** Read the transport context; via REST, this runs after authentication. */
function ec_human_confirmation_context(): array {
	if ( isset( $GLOBALS['ec_human_confirmation_context'] ) ) {
		return $GLOBALS['ec_human_confirmation_context'];
	}
	$request = function_exists( 'ec_cross_site_current_rest_request' ) ? ec_cross_site_current_rest_request() : null;
	$handle  = $request ? $request->get_header( 'X-EC-Human-Confirmation' ) : null;
	return null !== $handle && '' !== $handle ? ec_human_confirmation_rehydrate( $handle ) : array();
}

/** Whether the active transport can request human input. */
function ec_human_confirmation_available(): bool {
	return true === ( ec_human_confirmation_context()['can_confirm'] ?? false );
}

/** Read the current grant if its key and entire operation binding match. */
function ec_human_confirmation_get( string $key, array $binding ): ?array {
	return ec_human_confirmation_match_grant( ec_human_confirmation_context()['grant'] ?? '', $key, $binding );
}

/** Match a grant by handle without looking up the request context again. */
function ec_human_confirmation_match_grant( string $handle, string $key, array $binding ): ?array {
	$grant = ec_human_confirmation_read( $handle, 'grant' );
	if ( null === $grant || $key !== $grant['key'] || $binding !== $grant['binding'] ) {
		return null;
	}
	// The audit reference is not the bearer handle.
	return $grant + array( 'reference' => hash( 'sha256', $handle ) );
}

/** Claim the matching grant exactly once before performing the operation. */
function ec_human_confirmation_consume( string $key, array $binding ): ?array {
	$handle = ec_human_confirmation_context()['grant'] ?? '';
	$grant  = ec_human_confirmation_match_grant( $handle, $key, $binding );
	return null !== $grant && ec_human_confirmation_delete( $handle ) ? $grant : null;
}

/** Forward a private handle, including for transports that cannot ask. */
function ec_human_confirmation_forward_handle(): ?string {
	$context = ec_human_confirmation_context();
	if ( array() === $context ) {
		return null;
	}
	if ( isset( $context['grant'] ) ) {
		return $context['grant'];
	}
	if ( ! ( $context['can_confirm'] ?? false ) ) {
		return 'unavailable';
	}
	return ec_human_confirmation_store( 'context', $context ) ?? 'unavailable';
}
