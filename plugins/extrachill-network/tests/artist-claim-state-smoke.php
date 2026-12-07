<?php
/**
 * Standalone checks for the shared read-only artist claim state (extrachill#2346).
 *
 * Covers inc/core/artist-claim-state.php: the Events term -> canonical main
 * term -> bound artist_profile chain that extrachill-events resolves
 * in-process and extrachill-artist-platform reuses. Multisite storage is an
 * in-memory store per blog; the real blog-ID contract is loaded.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone WordPress multisite mocks intentionally share one file.

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_data() {
		return $this->data;
	}
}

class WP_Term {
	public int $term_id    = 0;
	public string $name    = '';
	public string $slug    = '';
	public string $taxonomy = '';
	public int $count      = 0;
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

require_once __DIR__ . '/support/network-contract.php';

function get_current_blog_id(): int {
	return $GLOBALS['ec_test']['blog'];
}

function switch_to_blog( int $blog_id ): bool {
	$GLOBALS['ec_test']['stack'][] = $GLOBALS['ec_test']['blog'];
	$GLOBALS['ec_test']['blog']    = $blog_id;
	$GLOBALS['ec_test']['switches']++;
	return true;
}

function restore_current_blog(): bool {
	$GLOBALS['ec_test']['blog'] = array_pop( $GLOBALS['ec_test']['stack'] );
	return true;
}

function ec_test_store( string $table ): array {
	return $GLOBALS['ec_test']['blogs'][ get_current_blog_id() ][ $table ] ?? array();
}

function get_term( $term_id, string $taxonomy = '' ) {
	$term = ec_test_store( 'terms' )[ (int) $term_id ] ?? null;
	return $term && $taxonomy === $term->taxonomy ? $term : null;
}

function get_term_by( string $field, $value, string $taxonomy ) {
	foreach ( ec_test_store( 'terms' ) as $term ) {
		if ( $taxonomy === $term->taxonomy && (string) $value === (string) $term->$field ) {
			return $term;
		}
	}
	return false;
}

function get_term_meta( int $term_id, string $key, bool $single = false ) {
	return ec_test_store( 'term_meta' )[ $term_id ][ $key ] ?? '';
}

function get_terms( array $args ) {
	if ( ! empty( $GLOBALS['ec_test']['get_terms_error'] ) ) {
		return new WP_Error( 'db_error', 'Database error.' );
	}
	$ids = array();
	foreach ( ec_test_store( 'terms' ) as $id => $term ) {
		if ( $args['taxonomy'] === $term->taxonomy && (string) get_term_meta( $id, $args['meta_key'], true ) === (string) $args['meta_value'] ) {
			$ids[] = (int) $id;
		}
	}
	return array_slice( $ids, 0, (int) $args['number'] );
}

function get_post( int $post_id ) {
	return ec_test_store( 'posts' )[ $post_id ] ?? null;
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	return ec_test_store( 'post_meta' )[ $post_id ][ $key ] ?? '';
}

require_once dirname( __DIR__ ) . '/inc/core/artist-claim-state.php';

const ECT_MAIN   = EC_BLOG_ID_MAIN;
const ECT_ARTIST = EC_BLOG_ID_ARTIST;
const ECT_EVENTS = EC_BLOG_ID_EVENTS;

function ec_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function ec_test_reset(): void {
	$GLOBALS['ec_test'] = array(
		'blog'     => ECT_EVENTS,
		'stack'    => array(),
		'switches' => 0,
		'blogs'    => array(),
	);
}

function ec_test_term( int $blog, int $id, string $name, string $slug ): void {
	$term           = new WP_Term();
	$term->term_id  = $id;
	$term->name     = $name;
	$term->slug     = $slug;
	$term->taxonomy = 'artist';
	$term->count    = 3;
	$GLOBALS['ec_test']['blogs'][ $blog ]['terms'][ $id ] = $term;
}

function ec_test_profile( int $profile_id, int $term_id, string $status = 'publish', string $type = 'artist_profile' ): void {
	$GLOBALS['ec_test']['blogs'][ ECT_ARTIST ]['posts'][ $profile_id ]                     = (object) array(
		'ID'          => $profile_id,
		'post_type'   => $type,
		'post_name'   => 'profile-' . $profile_id,
		'post_title'  => 'Profile ' . $profile_id,
		'post_status' => $status,
	);
	$GLOBALS['ec_test']['blogs'][ ECT_ARTIST ]['post_meta'][ $profile_id ]['_artist_term_id'] = $term_id;
	$GLOBALS['ec_test']['blogs'][ ECT_MAIN ]['term_meta'][ $term_id ]['_artist_profile_id']   = $profile_id;
}

function ec_test_balanced( string $context ): void {
	ec_test_assert( array() === $GLOBALS['ec_test']['stack'], "{$context}: every switch_to_blog() is restored." );
	ec_test_assert( ECT_EVENTS === get_current_blog_id(), "{$context}: the caller blog is restored." );
}

// Blog IDs come from the network contract.
ec_test_reset();
ec_test_assert( array( 'artist' => ECT_ARTIST, 'main' => ECT_MAIN ) === ec_artist_binding_blog_ids(), 'Binding blog IDs resolve from the network contract.' );
ec_test_assert( '_extrachill_events_artist_term_id' === EC_ARTIST_CLAIM_EVENTS_MAPPING_META, 'The Events mapping meta key is stable.' );

// Events term reads.
ec_test_reset();
ec_test_term( ECT_EVENTS, 314, 'Susto &amp; Friends', 'susto' );
ec_test_assert( array( 'id' => 314, 'name' => 'Susto & Friends', 'slug' => 'susto' ) === ec_artist_claim_read_events_term( 314 ), 'Events terms are read from the Events blog with decoded names.' );
ec_test_assert( array() === ec_artist_claim_read_events_term( 999 ), 'Missing Events terms read as empty.' );
ec_test_assert( array() === ec_artist_claim_read_events_term( 0 ), 'Invalid term IDs read as empty.' );
ec_test_balanced( 'read_events_term' );

// Unknown Events term is an invalid anchor.
ec_test_reset();
$state = ec_artist_claim_term_state( 999 );
ec_test_assert( is_wp_error( $state ) && 'invalid_artist_claim_term' === $state->get_error_code(), 'An unknown Events term is an invalid claim anchor.' );

// No canonical term yet: unclaimed.
ec_test_reset();
ec_test_term( ECT_EVENTS, 314, 'Susto', 'susto' );
ec_test_assert( array( 'canonical_term_id' => 0, 'artist_id' => 0 ) === ec_artist_claim_term_state( 314 ), 'No canonical term means unclaimed.' );
ec_test_balanced( 'no canonical' );

// Exact slug match, unbound.
ec_test_reset();
ec_test_term( ECT_EVENTS, 314, 'Susto', 'susto' );
ec_test_term( ECT_MAIN, 12, 'Susto', 'susto' );
ec_test_assert( array( 'canonical_term_id' => 12, 'artist_id' => 0 ) === ec_artist_claim_term_state( 314 ), 'A same-slug main term is canonical; unbound means unclaimed.' );

// Explicit mapping wins over slug, and a reciprocal live profile is claimed.
ec_test_reset();
ec_test_term( ECT_EVENTS, 314, 'Susto', 'susto' );
ec_test_term( ECT_MAIN, 12, 'Susto', 'susto' );
ec_test_term( ECT_MAIN, 40, 'Susto (band)', 'susto-band' );
$GLOBALS['ec_test']['blogs'][ ECT_MAIN ]['term_meta'][40][ EC_ARTIST_CLAIM_EVENTS_MAPPING_META ] = 314;
ec_test_profile( 77, 40 );
ec_test_assert( 40 === ec_artist_claim_canonical_term_id( 314 ), 'An explicit Events mapping wins over the slug match.' );
ec_test_assert( array( 'canonical_term_id' => 40, 'artist_id' => 77 ) === ec_artist_claim_term_state( 314 ), 'A reciprocally bound live profile claims the term.' );
ec_test_assert( array( 'id' => 40, 'profile_id' => 77, 'slug' => 'susto-band', 'count' => 3 ) === ec_artist_binding_read_term( 40, ECT_MAIN ), 'Main terms read with their bound profile.' );
ec_test_assert( array( 'id' => 77, 'term_id' => 40, 'slug' => 'profile-77', 'title' => 'Profile 77', 'status' => 'publish' ) === ec_artist_binding_read_profile( 77, ECT_ARTIST ), 'Profiles read from the artist blog.' );
ec_test_balanced( 'mapped' );

// Two main terms mapped to one Events term is a conflict.
$GLOBALS['ec_test']['blogs'][ ECT_MAIN ]['term_meta'][12][ EC_ARTIST_CLAIM_EVENTS_MAPPING_META ] = 314;
$state = ec_artist_claim_term_state( 314 );
ec_test_assert( is_wp_error( $state ) && 'artist_claim_mapping_conflict' === $state->get_error_code(), 'Duplicate mappings are a conflict.' );
ec_test_balanced( 'duplicate mapping' );

// A same-slug term mapped to another Events term is a conflict.
ec_test_reset();
ec_test_term( ECT_EVENTS, 314, 'Susto', 'susto' );
ec_test_term( ECT_MAIN, 12, 'Susto', 'susto' );
$GLOBALS['ec_test']['blogs'][ ECT_MAIN ]['term_meta'][12][ EC_ARTIST_CLAIM_EVENTS_MAPPING_META ] = 999;
$state = ec_artist_claim_term_state( 314 );
ec_test_assert( is_wp_error( $state ) && 'artist_claim_mapping_conflict' === $state->get_error_code(), 'A slug match mapped elsewhere is a conflict.' );

// A get_terms() failure surfaces as an error.
ec_test_reset();
ec_test_term( ECT_EVENTS, 314, 'Susto', 'susto' );
$GLOBALS['ec_test']['get_terms_error'] = true;
ec_test_assert( is_wp_error( ec_artist_claim_term_state( 314 ) ), 'A mapping query failure is an error, not unclaimed.' );
ec_test_balanced( 'get_terms error' );

// Bound profile must be live, the right type, and reciprocal.
foreach (
	array(
		'trash'      => array( 'trash', 'artist_profile', 12 ),
		'auto-draft' => array( 'auto-draft', 'artist_profile', 12 ),
		'wrong type' => array( 'publish', 'post', 12 ),
		'one-sided'  => array( 'publish', 'artist_profile', 99 ),
	) as $label => $case
) {
	ec_test_reset();
	ec_test_term( ECT_MAIN, 12, 'Susto', 'susto' );
	ec_test_profile( 77, 12, $case[0], $case[1] );
	$GLOBALS['ec_test']['blogs'][ ECT_ARTIST ]['post_meta'][77]['_artist_term_id'] = $case[2];
	ec_test_assert( 0 === ec_artist_claim_bound_profile_id( 12 ), "A {$label} profile does not claim the term." );
}
ec_test_reset();
ec_test_term( ECT_MAIN, 12, 'Susto', 'susto' );
ec_test_profile( 77, 12, 'draft' );
ec_test_assert( 77 === ec_artist_claim_bound_profile_id( 12 ), 'A draft reciprocal profile still claims the term.' );
ec_test_assert( 0 === ec_artist_claim_bound_profile_id( 0 ), 'No canonical term means no profile.' );
ec_test_assert( 0 === ec_artist_claim_bound_profile_id( 55 ), 'A missing canonical term means no profile.' );
ec_test_balanced( 'bound profile' );

ec_test_assert( empty( $GLOBALS['ec_test']['invalidated'] ), 'Without artist-platform the read helpers skip cache invalidation.' );

// Locked reads invalidate through artist-platform when it is loaded. Declared
// conditionally so they are not hoisted above the checks before this point.
if ( ! function_exists( 'ec_artist_binding_invalidate_term_cache' ) ) {
	function ec_artist_binding_invalidate_term_cache( $term_id, $main_blog_id ): void {
		$GLOBALS['ec_test']['invalidated'][] = array( 'term', $term_id, $main_blog_id );
	}
	function ec_artist_binding_invalidate_profile_cache( $profile_id, $artist_blog_id ): void {
		$GLOBALS['ec_test']['invalidated'][] = array( 'profile', $profile_id, $artist_blog_id );
	}
}
ec_artist_claim_bound_profile_id( 12 );
ec_test_assert(
	array( array( 'term', 12, ECT_MAIN ), array( 'profile', 77, ECT_ARTIST ) ) === $GLOBALS['ec_test']['invalidated'],
	'Read helpers defer to artist-platform cache invalidation when it is loaded.'
);

fwrite( STDOUT, "ArtistClaimStateTest passed.\n" );
