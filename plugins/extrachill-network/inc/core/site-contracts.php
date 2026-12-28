<?php
/**
 * Site contracts: owner-published helpers loaded on every blog (#2690, #2694).
 *
 * Domain plugins are site-active, so their helpers exist only on their home
 * blog. switch_to_blog() switches tables, not code, so cross-site callers used
 * to wrap owner helpers in function_exists() and silently skip the branch on
 * every other blog. A site contract is a small file that a domain plugin ships
 * (e.g. extrachill-events/contract.php) and that this loader requires on every
 * blog, so callers can call the owner's helpers in-process.
 *
 * Load order: wp-settings.php includes mu-plugins, fires `muplugins_loaded`,
 * then includes network-active plugins, then site-active plugins. This file
 * is included by extrachill-network (network-active), after
 * `muplugins_loaded`, so the loader runs right away: before any site-active
 * plugin, including the contract's owner on its home blog. When the network
 * plugin is included before `muplugins_loaded` (loaded as an mu-plugin, test
 * bootstraps) the loader waits for that hook. Paths go through realpath() and
 * require_once, so the owning plugin's own require_once of the same file on
 * its home blog is a no-op, including when plugin dirs are symlinks into
 * release dirs.
 *
 * Contract rules (enforced by review and tests, see docs/site-contracts.md):
 * pure functions and registrations only; no render hooks, admin, assets or
 * cron; no dependency outside core and network-active plugins; helpers that
 * read owner data switch to the owner blog internally (ec_with_blog()) and
 * return plain values.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Built-in contract registry, with optional helper files and route prefixes.
 *
 * @return array<string,array{plugin?:string,file?:string,routes:list<string>}>
 */
function ec_default_site_contracts(): array {
	return array(
		'artist'     => array(
			'plugin' => 'extrachill-artist-platform',
			'file'   => 'contract.php',
			'routes' => defined( 'EXTRACHILL_ARTIST_PLATFORM_CONTRACT_ROUTES' ) ? EXTRACHILL_ARTIST_PLATFORM_CONTRACT_ROUTES : array(),
		),
		'events'     => array(
			'plugin' => 'extrachill-events',
			'file'   => 'contract.php',
			'routes' => defined( 'EXTRACHILL_EVENTS_CONTRACT_ROUTES' ) ? EXTRACHILL_EVENTS_CONTRACT_ROUTES : array(),
		),
		'booking'    => array(
			'plugin' => 'extrachill-booking',
			'file'   => 'contract.php',
			'routes' => array(),
		),
		'main'       => array(
			'plugin' => 'extrachill-blog',
			'file'   => 'contract.php',
			'routes' => array( '/extrachill/v1/blog/' ),
		),
		'network'    => array(
			'plugin' => 'extrachill-network',
			'file'   => 'contract.php',
			'routes' => array(),
		),
		'link_pages' => array(
			'plugin' => 'extrachill-link-pages',
			'file'   => 'contract.php',
			'routes' => array(),
		),
		'community'  => array(
			'plugin' => 'extrachill-community',
			'file'   => 'contract.php',
			'routes' => array( '/extrachill/v1/community/' ),
		),
		'newsletter' => array(
			'plugin' => 'extrachill-newsletter',
			'file'   => 'contract.php',
			'routes' => array( '/extrachill/v1/newsletter/internal/delegated-campaign' ),
		),
		'shop'       => array(
			'plugin' => 'extrachill-shop',
			'file'   => 'contract.php',
			'routes' => array( '/extrachill/v1/shop/', '/extrachill/v1/events/tickets/checkout' ),
		),
		'wire'       => array(
			'plugin' => 'extrachill-news-wire',
			'file'   => 'contract.php',
			'routes' => array( '/extrachill/v1/wire/' ),
		),
		'docs'       => array( 'routes' => array( '/extrachill/v1/docs/' ) ),
		'studio'     => array( 'routes' => array( '/extrachill/v1/giveaway/', '/extrachill/v1/instagram/' ) ),
	);
}

/**
 * Registered site contracts, filterable through `ec_site_contracts`.
 *
 * Filters must be added before extrachill-network is included (from an
 * mu-plugin) to take effect for the current request; later additions apply
 * on the next ec_load_site_contracts() call.
 *
 * @return array<array-key,mixed> Filtered entries, validated by the loader.
 */
function ec_site_contracts(): array {
	$contracts = apply_filters( 'ec_site_contracts', ec_default_site_contracts() );

	return is_array( $contracts ) ? $contracts : array();
}

/**
 * Resolve ownership by the longest matching prefix declared in the contracts.
 *
 * @param string $route REST path, including the namespace and leading slash.
 * @return string|null Owning site key, or null for a route without affinity.
 */
function ec_get_route_site_affinity( string $route ): ?string {
	static $map = null;
	if ( null === $map ) {
		$map = array();
		foreach ( ec_site_contracts() as $site_key => $contract ) {
			$routes = is_array( $contract ) ? ( $contract['routes'] ?? null ) : null;
			if ( ! is_string( $site_key ) || ! is_array( $routes ) ) {
				continue;
			}
			foreach ( $routes as $prefix ) {
				if ( is_string( $prefix ) && str_starts_with( $prefix, '/' ) ) {
					$map[ $prefix ] = $site_key;
				}
			}
		}
		uksort( $map, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
	}

	foreach ( $map as $prefix => $site_key ) {
		if ( str_starts_with( $route, $prefix ) ) {
			return $site_key;
		}
	}
	return null;
}

/**
 * Resolve a registry entry to the contract's real path.
 *
 * The plugin must be a single directory name and the file a relative path
 * without `..`, so a filter cannot point the loader outside WP_PLUGIN_DIR by
 * accident. The resolved target may still live outside it when plugin dirs are
 * symlinks into release dirs.
 *
 * @param mixed $contract Registry entry.
 * @return string Real path, or '' when invalid or not installed.
 */
function ec_site_contract_path( $contract ): string {
	if ( ! is_array( $contract ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
		return '';
	}

	$plugin = isset( $contract['plugin'] ) && is_string( $contract['plugin'] ) ? $contract['plugin'] : '';
	$file   = isset( $contract['file'] ) && is_string( $contract['file'] ) ? $contract['file'] : '';
	if ( ! preg_match( '/^[A-Za-z0-9._-]+$/', $plugin ) || '..' === $plugin || '' === $file || str_contains( $file, '..' ) || str_starts_with( $file, '/' ) ) {
		return '';
	}

	$path = realpath( WP_PLUGIN_DIR . '/' . $plugin . '/' . $file );

	return false !== $path && is_file( $path ) ? $path : '';
}

/**
 * Require every registered contract that is installed. Idempotent.
 *
 * @return array<string,string> Loaded site key => real contract path.
 */
function ec_load_site_contracts(): array {
	foreach ( ec_site_contracts() as $site_key => $contract ) {
		if ( ! is_string( $site_key ) || isset( $GLOBALS['ec_site_contracts_loaded'][ $site_key ] ) ) {
			continue;
		}

		$path = ec_site_contract_path( $contract );
		if ( '' === $path ) {
			continue;
		}

		require_once $path;
		$GLOBALS['ec_site_contracts_loaded'][ $site_key ] = $path;
	}

	return ec_loaded_site_contracts();
}

/**
 * Dispatch deletion checks to their owners without booting site-only plugins.
 *
 * @param array   $blockers Existing merge blockers.
 * @param WP_Term $source Term about to be deleted.
 * @return array Merge blockers.
 */
function ec_apply_site_contract_term_merge_blockers( array $blockers, WP_Term $source ): array {
	if ( function_exists( 'ec_artist_term_merge_blockers' ) ) {
		$blockers = ec_artist_term_merge_blockers( $blockers, $source );
	}
	if ( function_exists( '\\ExtraChillEvents\\Core\\booking_artist_term_merge_blockers' ) ) {
		$blockers = \ExtraChillEvents\Core\booking_artist_term_merge_blockers( $blockers, $source );
	}
	return $blockers;
}

/**
 * Contracts loaded in this request.
 *
 * @return array<string,string> Site key => real contract path.
 */
function ec_loaded_site_contracts(): array {
	$loaded = $GLOBALS['ec_site_contracts_loaded'] ?? array();

	return is_array( $loaded ) ? $loaded : array();
}

/**
 * Whether a site's contract is loaded in this request.
 *
 * @param string $site_key Site key, e.g. 'events'.
 */
function ec_site_contract_loaded( string $site_key ): bool {
	return isset( ec_loaded_site_contracts()[ $site_key ] );
}

/**
 * Run the loader now, or on `muplugins_loaded` when that has not fired yet.
 *
 * Either way it runs before site-active plugins are included.
 *
 * @return void
 */
function ec_boot_site_contracts(): void {
	if ( did_action( 'muplugins_loaded' ) ) {
		ec_load_site_contracts();
		return;
	}

	add_action( 'muplugins_loaded', 'ec_load_site_contracts', 0 );
}
