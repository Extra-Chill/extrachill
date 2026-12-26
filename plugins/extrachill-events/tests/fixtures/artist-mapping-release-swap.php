<?php
/**
 * One request that spans two extrachill-events release directories (extrachill#2908).
 *
 * Release one is this checkout; the plugin body's ArtistMappingLock is loaded
 * from it. Release two is a copy at another real path. The
 * plugin path is a symlink, as in production.
 *
 * Modes:
 * - swap:           contract from release one, then the plugin path moves to release two.
 * - mixed:          body files from release one, contract from release two.
 * - older-contract: the loaded Events contract has no mapping helpers.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Standalone fixture with in-memory WordPress query doubles.

define( 'ABSPATH', __DIR__ . '/' );

$mode        = $argv[1];
$release_one = dirname( __DIR__, 2 );
$plugin_dir  = $argv[2];
$release_two = $plugin_dir . '/release-two';
$plugin_path = $plugin_dir . '/extrachill-events';
define( 'WP_PLUGIN_DIR', $plugin_dir );

final class WP_Term {
	public function __construct( public int $term_id, public string $slug, public string $taxonomy = 'artist' ) {}
}

/** Answers from the current blog's in-memory terms and records which blog was read. */
final class WP_Term_Query {
	public static array $reads = array();

	public function query( array $args ): array {
		$blog  = get_current_blog_id();
		$state = $GLOBALS['ec_artist_test'];
		$kind  = isset( $args['meta_key'] ) ? 'claims' : ( isset( $args['slug'] ) ? 'slug' : 'term' );

		self::$reads[] = $kind . ':' . $blog;
		$terms         = array_filter(
			$state['terms'][ $blog ],
			static fn( WP_Term $term ): bool => $args['taxonomy'] === $term->taxonomy
				&& ( ! isset( $args['slug'] ) || $args['slug'] === $term->slug )
				&& ( ! isset( $args['include'] ) || in_array( $term->term_id, $args['include'], true ) )
				&& ( ! isset( $args['meta_key'] ) || (int) ( $state['meta'][ $blog ][ $term->term_id ][ $args['meta_key'] ] ?? 0 ) === $args['meta_value'] )
		);
		return 'ids' === ( $args['fields'] ?? '' ) ? array_keys( $terms ) : array_values( $terms );
	}
}

/** Carries a stable failure code and its data. */
final class WP_Error {
	public function __construct( private string $code, private string $message = '', private $data = null ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_data() {
		return $this->data;
	}
}

/** Grants every advisory lock and records the order they were taken and released. */
final class Mapping_Lock_Database {
	public array $lock_names  = array();
	public string $last_error = '';

	public function flush(): void {}

	public function prepare( string $query, ...$args ): string {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}

	public function get_var( string $query ): int {
		preg_match( "/^SELECT (GET|RELEASE)_LOCK\('([^']+)'/", $query, $match );
		$this->lock_names[] = array( strtolower( $match[1] ), $match[2] );
		return 1;
	}
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function __( $text ) {
	return $text;
}

function absint( $value ) {
	return abs( (int) $value );
}

function ec_get_blog_id( $site ) {
	return array( 'main' => 1, 'artist' => 4, 'events' => 7 )[ $site ] ?? 0;
}

function get_current_blog_id() {
	return $GLOBALS['ec_artist_test']['blog_id'];
}

function ec_with_blog( int $blog_id, callable $callback ) {
	$caller = $GLOBALS['ec_artist_test']['blog_id'];
	$GLOBALS['ec_artist_test']['blog_id'] = $blog_id;
	try {
		return $callback();
	} finally {
		$GLOBALS['ec_artist_test']['blog_id'] = $caller;
	}
}

function get_term_meta( $term_id, $key, $single = false ) {
	return $GLOBALS['ec_artist_test']['meta'][ get_current_blog_id() ][ $term_id ][ $key ] ?? '';
}

function update_term_meta( $term_id, $key, $value ) {
	$GLOBALS['ec_artist_test']['meta'][ get_current_blog_id() ][ $term_id ][ $key ] = $value;
	return true;
}

require dirname( __DIR__, 3 ) . '/extrachill-artist-platform/contract.php';
require $release_one . '/inc/core/ArtistMappingLock.php';

$GLOBALS['wpdb']           = new Mapping_Lock_Database();
$GLOBALS['ec_artist_test'] = array(
	'blog_id' => 4,
	'terms'   => array(
		1 => array( 10 => new WP_Term( 10, 'swap-band' ) ),
		7 => array( 70 => new WP_Term( 70, 'swap-band' ) ),
	),
	'meta'    => array( 1 => array( 10 => array( '_artist_profile_id' => 20 ) ) ),
);

if ( 'swap' === $mode ) {
	symlink( $release_one, $plugin_path );
	require_once $plugin_path . '/contract.php';
	// Load release one's term queries before the deploy.
	extrachill_events_contract_artist_term( 70 );
	unlink( $plugin_path );
} elseif ( 'mixed' === $mode ) {
	require_once $release_one . '/inc/core/contract-artist-terms.php';
} else {
	define( 'EXTRACHILL_EVENTS_CONTRACT_FILE', $release_two . '/contract.php' );
}

symlink( $release_two, $plugin_path );
clearstatcache( true );
if ( realpath( $plugin_path . '/contract.php' ) !== realpath( $release_two ) . '/contract.php' ) {
	fwrite( STDERR, "The plugin path did not move to release two.\n" );
	exit( 1 );
}
require_once $plugin_path . '/contract.php';

WP_Term_Query::$reads = array();

$plain   = static fn( $value ) => is_wp_error( $value ) ? array(
	'error' => $value->get_error_code(),
	'data'  => $value->get_error_data(),
) : $value;
$mapped  = $plain( ec_artist_resolve_events_term( 10, true ) );
$reads   = WP_Term_Query::$reads;
$matches = $plain( ec_artist_canonical_slug_matches( 'swap-band' ) );

echo json_encode(
	array(
		'contract'      => dirname( realpath( EXTRACHILL_EVENTS_CONTRACT_FILE ) ) === realpath( $release_two ) ? 'two' : 'one',
		'mapped'        => $mapped,
		'reads'         => $reads,
		'matches'       => $matches,
		'match_reads'   => array_slice( WP_Term_Query::$reads, count( $reads ) ),
		'mapping'       => $GLOBALS['ec_artist_test']['meta'][1][10][ EC_ARTIST_CLAIM_EVENTS_MAPPING_META ] ?? null,
		'locks'         => $GLOBALS['wpdb']->lock_names,
		'caller_blog'   => get_current_blog_id(),
	)
);
