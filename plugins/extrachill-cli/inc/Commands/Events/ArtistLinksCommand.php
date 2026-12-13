<?php
/**
 * Read and update links on Events artist terms.
 *
 * @package ExtraChill\CLI\Commands\Events
 */

namespace ExtraChill\CLI\Commands\Events;

use DataMachineEvents\Core\InstagramHandle;
use DataMachineEvents\Core\TermLinks;
use ExtraChill\CLI\OwnerSiteAbility;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ArtistLinksCommand {

	private const PLATFORMS = array( 'website', 'spotify', 'apple_music', 'bandcamp', 'soundcloud', 'youtube', 'tiktok', 'facebook', 'x', 'instagram' );

	/**
	 * Read an artist's streaming and social links on Events.
	 *
	 * ## OPTIONS
	 *
	 * <term>
	 * : Artist term ID or slug.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill events artist-links get my-band --url=events.extrachill.com --format=json
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Command options.
	 * @subcommand get
	 * @when after_wp_load
	 */
	public function get( array $args, array $assoc_args ): void {
		OwnerSiteAbility::require_service( 'events', 'Events', TermLinks::class );
		if ( ! class_exists( TermLinks::class ) || ! class_exists( InstagramHandle::class ) ) {
			WP_CLI::error( 'Artist link readers are unavailable. Update data-machine-events on Events.' );
		}

		$term_id = self::resolve_term_id( $args[0] );
		$result  = array(
			'term_id'   => $term_id,
			'taxonomy'  => 'artist',
			'instagram' => InstagramHandle::read( $term_id, 'artist' ),
			'links'     => (object) TermLinks::readForTerm( $term_id, 'artist' ),
		);

		self::render( $result, $assoc_args['format'] ?? 'table' );
	}

	/**
	 * Update selected links on an Events artist term. Empty values clear links.
	 *
	 * ## OPTIONS
	 *
	 * <term>
	 * : Artist term ID or slug.
	 *
	 * [--website=<url>]
	 * : Artist website URL.
	 *
	 * [--spotify=<url>]
	 * : Spotify URL.
	 *
	 * [--apple_music=<url>]
	 * : Apple Music URL.
	 *
	 * [--bandcamp=<url>]
	 * : Bandcamp URL.
	 *
	 * [--soundcloud=<url>]
	 * : SoundCloud URL.
	 *
	 * [--youtube=<url>]
	 * : YouTube URL.
	 *
	 * [--tiktok=<url>]
	 * : TikTok URL.
	 *
	 * [--facebook=<url>]
	 * : Facebook URL.
	 *
	 * [--x=<url>]
	 * : X URL.
	 *
	 * [--instagram=<handle>]
	 * : Instagram username.
	 *
	 * [--links=<json>]
	 * : JSON object of platform values. Individual flags override matching keys.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill events artist-links set my-band --spotify=https://open.spotify.com/artist/example --url=events.extrachill.com --user=editor
	 *     wp extrachill events artist-links set 123 --spotify='' --url=events.extrachill.com --user=editor
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Command options.
	 * @subcommand set
	 * @when after_wp_load
	 */
	public function set( array $args, array $assoc_args ): void {
		$ability = OwnerSiteAbility::get( 'events', 'Events', 'data-machine-events/set-term-links' );
		if ( ! $ability ) {
			return;
		}

		$links = json_decode( $assoc_args['links'] ?? '{}' );
		if ( ! $links instanceof \stdClass ) {
			WP_CLI::error( '--links must be a JSON object.' );
		}

		foreach ( self::PLATFORMS as $platform ) {
			if ( array_key_exists( $platform, $assoc_args ) ) {
				$links->$platform = $assoc_args[ $platform ];
			}
		}
		if ( ! (array) $links ) {
			WP_CLI::error( 'Provide --links or at least one platform flag.' );
		}

		$result = $ability->execute(
			array(
				'taxonomy' => 'artist',
				'term_id'  => self::resolve_term_id( $args[0] ),
				'links'    => $links,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( ! is_array( $result ) ) {
			WP_CLI::error( 'Unexpected term links ability response.' );
		}

		self::render( $result, $assoc_args['format'] ?? 'table' );
	}

	/**
	 * Resolve a term on the already bootstrapped Events site.
	 *
	 * @param string $identifier Artist term ID or slug.
	 * @return int
	 */
	private static function resolve_term_id( string $identifier ): int {
		$term = ctype_digit( $identifier ) ? get_term( (int) $identifier, 'artist' ) : get_term_by( 'slug', $identifier, 'artist' );
		if ( ! $term instanceof \WP_Term ) {
			WP_CLI::error( sprintf( 'Artist term "%s" not found on Events.', $identifier ) );
			exit( 1 );
		}

		return (int) $term->term_id;
	}

	/**
	 * Display the canonical links returned by Data Machine Events.
	 *
	 * @param array  $result Artist term link data.
	 * @param string $format Table or JSON.
	 */
	private static function render( array $result, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$rows = array(
			array(
				'platform' => 'instagram',
				'value'    => $result['instagram'],
			),
		);
		foreach ( $result['links'] as $platform => $url ) {
			$rows[] = array(
				'platform' => $platform,
				'value'    => $url,
			);
		}
		Utils\format_items( 'table', $rows, array( 'platform', 'value' ) );
	}
}
