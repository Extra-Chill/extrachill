<?php
/**
 * Artist CLI Commands
 *
 * Delegates to artist platform abilities for profile and link page management.
 *
 * @package ExtraChill\CLI\Commands\Artists
 */

namespace ExtraChill\CLI\Commands\Artists;

use ExtraChill\CLI\OwnerSiteAbility;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ArtistCommand {

	/**
	 * Backfill artist hometown scenes from legacy city labels (dry run by default).
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Persist resolved scenes. Existing scenes are never overwritten.
	 *
	 * @subcommand backfill-local-scenes
	 */
	public function backfill_local_scenes( $args, $assoc_args ) {
		$this->ensure_artist_site_context();
		$ability = $this->get_artist_ability( 'extrachill/artist-backfill-local-scenes' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/artist-backfill-local-scenes ability not available.' );
		}
		$rows = $ability->execute( array( 'apply' => isset( $assoc_args['apply'] ) ) );
		if ( is_wp_error( $rows ) ) {
			WP_CLI::error( $rows->get_error_message() );
		}
		Utils\format_items( 'table', $rows, array( 'artist_id', 'local_city', 'local_scene', 'status' ) );
		WP_CLI::success( isset( $assoc_args['apply'] ) ? 'Backfill applied.' : 'Dry run: no scenes changed. Use --apply to write.' );
	}

	/**
	 * Require the native Artist Platform WP-CLI bootstrap.
	 *
	 * @return void
	 */
	private function ensure_artist_site_context() {
		if ( get_current_blog_id() !== (int) ec_get_blog_id( 'artist' ) ) {
			$url = ec_get_site_url( 'artist' );
			WP_CLI::error( sprintf( 'Artist commands must run on the Artist Platform site. Use --url=%s.', $url ) );
		}
	}

	/**
	 * Resolve an Artist Platform-owned ability from its WP-CLI runtime.
	 *
	 * @param string $ability_name Ability name.
	 * @return \WP_Ability|null Ability instance. Errors when unavailable.
	 */
	private function get_artist_ability( $ability_name ) {
		return OwnerSiteAbility::get( 'artist', 'Artist Platform', $ability_name );
	}

	/**
	 * Count published artist profiles.
	 *
	 * Thin wrapper over the extrachill/artists-list ability, which already
	 * returns the published-profile total. No business logic lives here.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: count
	 * options:
	 *   - count
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists count
	 *     wp extrachill artists count --format=json
	 *
	 * @subcommand count
	 * @when after_wp_load
	 */
	public function count( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$ability = $this->get_artist_ability( 'extrachill/artists-list' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/artists-list ability not available.' );
		}

		// Ask for a single row — we only need the `total`, not the page body.
		$result = $ability->execute(
			array(
				'page'     => 1,
				'per_page' => 1,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$total = isset( $result['total'] ) ? (int) $result['total'] : 0;

		$format = $assoc_args['format'] ?? 'count';

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( array( 'total' => $total ), JSON_PRETTY_PRINT ) );
			return;
		}

		WP_CLI::log( (string) $total );
	}

	/**
	 * Get artist profile data.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists get 13610
	 *     wp extrachill artists get 13610 --format=json
	 *
	 * @subcommand get
	 * @when after_wp_load
	 */
	public function get( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id = absint( $args[0] );

		$ability = $this->get_artist_ability( 'extrachill/get-artist-data' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/get-artist-data ability not available.' );
		}

		$result = $ability->execute( array( 'artist_id' => $artist_id ) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = $assoc_args['format'] ?? 'table';

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		} else {
			$display = array();
			foreach ( $result as $key => $value ) {
				$display[] = array(
					'Field' => $key,
					'Value' => is_null( $value ) ? '(null)' : (string) $value,
				);
			}
			Utils\format_items( 'table', $display, array( 'Field', 'Value' ) );
		}
	}

	/**
	 * Create a new artist profile.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Artist name.
	 *
	 * [--bio=<bio>]
	 * : Artist bio (HTML allowed).
	 *
	 * [--local-city=<city>]
	 * : Optional legacy display label.
	 *
	 * [--local-scene=<slug>]
	 * : Canonical hometown Local Scene slug.
	 *
	 * [--genre=<genre>]
	 * : Genre.
	 *
	 * [--user-id=<user_id>]
	 * : User ID to link. Defaults to current user (1 in CLI).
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
	 *     wp extrachill artists create "The Grateful Dead" --genre=Rock --local-city="San Francisco"
	 *
	 * @subcommand create
	 * @when after_wp_load
	 */
	public function create( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$input = array( 'name' => $args[0] );

		if ( isset( $assoc_args['bio'] ) ) {
			$input['bio'] = $assoc_args['bio'];
		}
		if ( isset( $assoc_args['local-scene'] ) ) {
			$input['local_scene'] = $assoc_args['local-scene'];
		}
		if ( isset( $assoc_args['local-city'] ) ) {
			$input['local_city'] = $assoc_args['local-city'];
		}
		if ( isset( $assoc_args['genre'] ) ) {
			$input['genre'] = $assoc_args['genre'];
		}
		if ( isset( $assoc_args['user-id'] ) ) {
			$input['user_id'] = absint( $assoc_args['user-id'] );
		}

		$ability = $this->get_artist_ability( 'extrachill/create-artist' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/create-artist ability not available.' );
		}

		$result = $ability->execute( $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Artist created: %s (ID: %d)', $result['name'], $result['id'] ) );

		$format = $assoc_args['format'] ?? 'table';
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		}
	}

	/**
	 * Update an existing artist profile.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * [--name=<name>]
	 * : New artist name.
	 *
	 * [--bio=<bio>]
	 * : New artist bio.
	 *
	 * [--local-city=<city>]
	 * : Optional legacy display label. Empty string to clear.
	 *
	 * [--local-scene=<slug>]
	 * : Canonical hometown Local Scene slug.
	 *
	 * [--genre=<genre>]
	 * : Genre. Empty string to clear.
	 *
	 * [--profile-image-id=<id>]
	 * : Profile image attachment ID. 0 to remove.
	 *
	 * [--header-image-id=<id>]
	 * : Header image attachment ID. 0 to remove.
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
	 *     wp extrachill artists update 13610 --name="New Name" --genre=Jazz
	 *     wp extrachill artists update 13610 --local-city="" --format=json
	 *
	 * @subcommand update
	 * @when after_wp_load
	 */
	public function update( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$input = array( 'artist_id' => absint( $args[0] ) );

		$field_map = array(
			'name'             => 'name',
			'bio'              => 'bio',
			'local-city'       => 'local_city',
			'local-scene'      => 'local_scene',
			'genre'            => 'genre',
			'profile-image-id' => 'profile_image_id',
			'header-image-id'  => 'header_image_id',
		);

		foreach ( $field_map as $cli_key => $input_key ) {
			if ( isset( $assoc_args[ $cli_key ] ) ) {
				$input[ $input_key ] = $assoc_args[ $cli_key ];
			}
		}

		if ( count( $input ) < 2 ) {
			WP_CLI::error( 'At least one field to update is required.' );
		}

		$ability = $this->get_artist_ability( 'extrachill/update-artist' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/update-artist ability not available.' );
		}

		$result = $ability->execute( $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Artist updated: %s (ID: %d)', $result['name'], $result['id'] ) );

		$format = $assoc_args['format'] ?? 'table';
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		}
	}

	/**
	 * Get link page data for an artist.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists link-page 13610
	 *     wp extrachill artists link-page 13610 --format=yaml
	 *
	 * @subcommand link-page
	 * @when after_wp_load
	 */
	public function link_page( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id = absint( $args[0] );

		$ability = $this->get_artist_ability( 'extrachill/get-link-page-data' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/get-link-page-data ability not available.' );
		}

		$result = $ability->execute( array( 'artist_id' => $artist_id ) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = $assoc_args['format'] ?? 'json';

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		} elseif ( 'yaml' === $format ) {
			$yaml_dump = array( 'Spyc', 'YAMLDump' );
			if ( ! is_callable( $yaml_dump ) ) {
				WP_CLI::error( 'YAML formatter not available.' );
				return;
			}
			WP_CLI::log( (string) $yaml_dump( $result, false, false, true ) );
		}
	}

	/**
	 * Save social links for an artist.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * <json>
	 * : JSON array of social link objects, each with "type" and "url".
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists save-socials 13610 '[{"type":"instagram","url":"https://instagram.com/moosch"}]'
	 *
	 * @subcommand save-socials
	 * @when after_wp_load
	 */
	public function save_socials( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id    = absint( $args[0] );
		$social_links = json_decode( $args[1], true );

		if ( ! is_array( $social_links ) ) {
			WP_CLI::error( 'Second argument must be a valid JSON array of social link objects.' );
		}

		$ability = $this->get_artist_ability( 'extrachill/save-social-links' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/save-social-links ability not available.' );
		}

		$result = $ability->execute(
			array(
				'artist_id'    => $artist_id,
				'social_links' => $social_links,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$count = count( $result['social_links'] ?? array() );
		WP_CLI::success( sprintf( 'Saved %d social link(s) for artist %d.', $count, $artist_id ) );

		$format = $assoc_args['format'] ?? 'json';
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		}
	}

	/**
	 * Save link page links (full replacement).
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * <json>
	 * : JSON array of link sections. Each section: { section_title, links: [{ link_text, link_url }] }.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists save-links 12180 '[{"section_title":"","links":[{"link_text":"Home","link_url":"https://example.com"}]}]'
	 *
	 * @subcommand save-links
	 * @when after_wp_load
	 */
	public function save_links( $args, $assoc_args ) {
		$this->ensure_artist_site_context();
		unset( $assoc_args );

		$artist_id = absint( $args[0] );
		$links     = json_decode( $args[1], true );

		if ( ! is_array( $links ) ) {
			WP_CLI::error( 'Second argument must be a valid JSON array of link sections.' );
		}

		$ability = $this->get_artist_ability( 'extrachill/save-link-page-links' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/save-link-page-links ability not available.' );
		}

		$result = $ability->execute(
			array(
				'artist_id' => $artist_id,
				'links'     => $links,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$total_links = 0;
		foreach ( $result['links'] ?? array() as $section ) {
			$total_links += count( $section['links'] ?? array() );
		}

		WP_CLI::success( sprintf( 'Saved %d link(s) for artist %d.', $total_links, $artist_id ) );
		WP_CLI::log( (string) wp_json_encode( $result['links'], JSON_PRETTY_PRINT ) );
	}

	/**
	 * Add a single link to an artist's link page.
	 *
	 * Reads existing links, appends the new one to the specified section
	 * (default: first section), and saves.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * <url>
	 * : Link URL.
	 *
	 * <text>
	 * : Link display text.
	 *
	 * [--section=<index>]
	 * : Section index to add to (0-based). Default: 0.
	 *
	 * [--section-title=<title>]
	 * : If section doesn't exist, create it with this title.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists add-link 12180 "https://extrachill.com/grateful-dead-trivia" "Grateful Dead Trivia"
	 *     wp extrachill artists add-link 12180 "https://extrachill.com/page" "Page Title" --section=1 --section-title="More Reading"
	 *
	 * @subcommand add-link
	 * @when after_wp_load
	 */
	public function add_link( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id = absint( $args[0] );
		$url       = $args[1];
		$text      = $args[2];
		$section   = absint( $assoc_args['section'] ?? 0 );

		// Read current links.
		$read_ability = $this->get_artist_ability( 'extrachill/get-link-page-data' );
		if ( ! $read_ability ) {
			WP_CLI::error( 'extrachill/get-link-page-data ability not available.' );
		}
		$current = $read_ability->execute( array( 'artist_id' => $artist_id ) );

		if ( is_wp_error( $current ) ) {
			WP_CLI::error( $current->get_error_message() );
		}

		$links = $current['links'] ?? array();

		// Ensure the target section exists.
		$link_count = count( $links );
		while ( $link_count <= $section ) {
			$links[]    = array(
				'section_title' => $assoc_args['section-title'] ?? '',
				'links'         => array(),
			);
			$link_count = count( $links );
		}

		// Check for duplicate URL in the target section.
		foreach ( $links[ $section ]['links'] as $existing ) {
			if ( $existing['link_url'] === $url ) {
				WP_CLI::warning( sprintf( 'Link already exists in section %d: %s', $section, $url ) );
				return;
			}
		}

		// Append the new link.
		$links[ $section ]['links'][] = array(
			'link_text' => $text,
			'link_url'  => $url,
		);

		// Save.
		$save_ability = $this->get_artist_ability( 'extrachill/save-link-page-links' );
		if ( ! $save_ability ) {
			WP_CLI::error( 'extrachill/save-link-page-links ability not available.' );
		}

		$result = $save_ability->execute(
			array(
				'artist_id' => $artist_id,
				'links'     => $links,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$total_links = 0;
		foreach ( $result['links'] ?? array() as $s ) {
			$total_links += count( $s['links'] ?? array() );
		}

		WP_CLI::success( sprintf( 'Added "%s" → %s (section %d, %d total links).', $text, $url, $section, $total_links ) );
	}

	/**
	 * Remove a link from an artist's link page by link ID or URL.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * <identifier>
	 * : Link ID (e.g. "link_123_abc") or URL to remove.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists remove-link 12180 "link_1756700193_EoSCFg6vB"
	 *     wp extrachill artists remove-link 12180 "https://extrachill.com/some-page/"
	 *
	 * @subcommand remove-link
	 * @when after_wp_load
	 */
	public function remove_link( $args, $assoc_args ) {
		$this->ensure_artist_site_context();
		unset( $assoc_args );

		$artist_id  = absint( $args[0] );
		$identifier = $args[1];

		// Read current links.
		$read_ability = $this->get_artist_ability( 'extrachill/get-link-page-data' );
		if ( ! $read_ability ) {
			WP_CLI::error( 'extrachill/get-link-page-data ability not available.' );
		}
		$current = $read_ability->execute( array( 'artist_id' => $artist_id ) );

		if ( is_wp_error( $current ) ) {
			WP_CLI::error( $current->get_error_message() );
		}

		$links        = $current['links'] ?? array();
		$found        = false;
		$removed_text = '';

		foreach ( $links as $si => $section ) {
			foreach ( $section['links'] as $li => $link ) {
				$match = ( isset( $link['id'] ) && $link['id'] === $identifier )
					|| $link['link_url'] === $identifier;

				if ( $match ) {
					$removed_text = $link['link_text'];
					array_splice( $links[ $si ]['links'], $li, 1 );
					$found = true;
					break 2;
				}
			}
		}

		if ( ! $found ) {
			WP_CLI::error( sprintf( 'No link found matching "%s".', $identifier ) );
		}

		// Save.
		$save_ability = $this->get_artist_ability( 'extrachill/save-link-page-links' );
		if ( ! $save_ability ) {
			WP_CLI::error( 'extrachill/save-link-page-links ability not available.' );
		}

		$result = $save_ability->execute(
			array(
				'artist_id' => $artist_id,
				'links'     => $links,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Removed link: "%s".', $removed_text ) );
	}

	/**
	 * Move a link to a different position within or across sections.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * <identifier>
	 * : Link ID (e.g. "link_123_abc") or URL to move.
	 *
	 * [--to-section=<index>]
	 * : Target section index (0-based). Default: same section.
	 *
	 * [--to-position=<index>]
	 * : Target position within section (0-based). Default: end.
	 *
	 * ## EXAMPLES
	 *
	 *     # Move a link to the top of its section
	 *     wp extrachill artists move-link 12180 "https://extrachill.com/page/" --to-position=0
	 *
	 *     # Move a link to a different section
	 *     wp extrachill artists move-link 12180 "link_123_abc" --to-section=1 --to-position=0
	 *
	 * @subcommand move-link
	 * @when after_wp_load
	 */
	public function move_link( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id  = absint( $args[0] );
		$identifier = $args[1];

		// Read current links.
		$read_ability = $this->get_artist_ability( 'extrachill/get-link-page-data' );
		if ( ! $read_ability ) {
			WP_CLI::error( 'extrachill/get-link-page-data ability not available.' );
		}
		$current = $read_ability->execute( array( 'artist_id' => $artist_id ) );

		if ( is_wp_error( $current ) ) {
			WP_CLI::error( $current->get_error_message() );
		}

		$links      = $current['links'] ?? array();
		$found      = false;
		$found_link = array( 'link_text' => '' );
		$from_si    = 0;

		// Find and remove the link from its current position.
		foreach ( $links as $si => $section ) {
			foreach ( $section['links'] as $li => $link ) {
				$match = ( isset( $link['id'] ) && $link['id'] === $identifier )
					|| $link['link_url'] === $identifier;

				if ( $match ) {
					$found_link = $link;
					$from_si    = $si;
					array_splice( $links[ $si ]['links'], $li, 1 );
					$found = true;
					break 2;
				}
			}
		}

		if ( ! $found ) {
			WP_CLI::error( sprintf( 'No link found matching "%s".', $identifier ) );
		}

		$to_section = isset( $assoc_args['to-section'] ) ? absint( $assoc_args['to-section'] ) : $from_si;

		// Ensure target section exists.
		$target_count = count( $links );
		while ( $target_count <= $to_section ) {
			$links[]      = array(
				'section_title' => '',
				'links'         => array(),
			);
			$target_count = count( $links );
		}

		$target_links = &$links[ $to_section ]['links'];

		if ( isset( $assoc_args['to-position'] ) ) {
			$to_pos = absint( $assoc_args['to-position'] );
			$to_pos = min( $to_pos, count( $target_links ) );
			array_splice( $target_links, $to_pos, 0, array( $found_link ) );
		} else {
			$target_links[] = $found_link;
			$to_pos         = count( $target_links ) - 1;
		}

		// Save.
		$save_ability = $this->get_artist_ability( 'extrachill/save-link-page-links' );
		if ( ! $save_ability ) {
			WP_CLI::error( 'extrachill/save-link-page-links ability not available.' );
		}

		$result = $save_ability->execute(
			array(
				'artist_id' => $artist_id,
				'links'     => $links,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf(
			'Moved "%s" to section %d, position %d.',
			$found_link['link_text'],
			$to_section,
			$to_pos
		) );
	}

	/**
	 * Save link page styles (CSS variables).
	 *
	 * Pass individual CSS variables as flags. Use --list to see all current values.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * [--list]
	 * : Show current CSS variables instead of saving.
	 *
	 * [--button-bg=<color>]
	 * : Button background color.
	 *
	 * [--button-hover-bg=<color>]
	 * : Button hover background color.
	 *
	 * [--button-text=<color>]
	 * : Button text color (--link-page-link-text-color).
	 *
	 * [--button-hover-text=<color>]
	 * : Button hover text color.
	 *
	 * [--button-border=<color>]
	 * : Button border color.
	 *
	 * [--button-radius=<value>]
	 * : Button border radius (e.g. "8px").
	 *
	 * [--bg-color=<color>]
	 * : Page background color.
	 *
	 * [--text-color=<color>]
	 * : Page text color.
	 *
	 * [--css-var=<value>]
	 * : Set any CSS variable directly (key=value format, repeatable). E.g. --css-var="--link-page-accent=#ff0000"
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists save-styles 12180 --list
	 *     wp extrachill artists save-styles 12180 --button-bg="#0044cc" --button-hover-bg="#0033aa"
	 *     wp extrachill artists save-styles 12180 --css-var="--link-page-overlay-color=rgba(0,0,0,0.7)"
	 *
	 * @subcommand save-styles
	 * @when after_wp_load
	 */
	public function save_styles( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id = absint( $args[0] );

		// --list mode: show current CSS vars.
		if ( isset( $assoc_args['list'] ) ) {
			$read_ability = $this->get_artist_ability( 'extrachill/get-link-page-data' );
			if ( ! $read_ability ) {
				WP_CLI::error( 'extrachill/get-link-page-data ability not available.' );
			}
			$current = $read_ability->execute( array( 'artist_id' => $artist_id ) );

			if ( is_wp_error( $current ) ) {
				WP_CLI::error( $current->get_error_message() );
			}

			$display = array();
			foreach ( $current['css_vars'] ?? array() as $key => $value ) {
				$display[] = array(
					'Variable' => $key,
					'Value'    => $value,
				);
			}
			Utils\format_items( 'table', $display, array( 'Variable', 'Value' ) );
			return;
		}

		// Map friendly flags to CSS variable names.
		$flag_map = array(
			'button-bg'         => '--link-page-button-bg-color',
			'button-hover-bg'   => '--link-page-button-hover-bg-color',
			'button-text'       => '--link-page-link-text-color',
			'button-hover-text' => '--link-page-button-hover-text-color',
			'button-border'     => '--link-page-button-border-color',
			'button-radius'     => '--link-page-button-radius',
			'bg-color'          => '--link-page-background-color',
			'text-color'        => '--link-page-text-color',
		);

		$css_vars = array();

		foreach ( $flag_map as $flag => $var_name ) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$css_vars[ $var_name ] = $assoc_args[ $flag ];
			}
		}

		// Handle raw --css-var flags.
		if ( isset( $assoc_args['css-var'] ) ) {
			$raw_vars = is_array( $assoc_args['css-var'] ) ? $assoc_args['css-var'] : array( $assoc_args['css-var'] );
			foreach ( $raw_vars as $pair ) {
				$eq_pos = strpos( $pair, '=' );
				if ( false !== $eq_pos ) {
					$key              = substr( $pair, 0, $eq_pos );
					$value            = substr( $pair, $eq_pos + 1 );
					$css_vars[ $key ] = $value;
				}
			}
		}

		if ( empty( $css_vars ) ) {
			WP_CLI::error( 'No style changes specified. Use --list to see current values, or pass flags like --button-bg="#0044cc".' );
		}

		$ability = $this->get_artist_ability( 'extrachill/save-link-page-styles' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/save-link-page-styles ability not available.' );
		}

		$result = $ability->execute(
			array(
				'artist_id' => $artist_id,
				'css_vars'  => $css_vars,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		foreach ( $css_vars as $var => $val ) {
			WP_CLI::log( sprintf( '  %s: %s', $var, $val ) );
		}
		WP_CLI::success( sprintf( 'Updated %d style(s) for artist %d.', count( $css_vars ), $artist_id ) );
	}

	/**
	 * Save link page settings.
	 *
	 * ## OPTIONS
	 *
	 * <artist_id>
	 * : Artist profile post ID.
	 *
	 * [--list]
	 * : Show current settings instead of saving.
	 *
	 * [--<field>=<value>]
	 * : Any settings field (e.g. --redirect_enabled=1, --subscribe_display_mode=icon_modal).
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists save-settings 12180 --list
	 *     wp extrachill artists save-settings 12180 --subscribe_display_mode=button
	 *
	 * @subcommand save-settings
	 * @when after_wp_load
	 */
	public function save_settings( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$artist_id = absint( $args[0] );

		// --list mode.
		if ( isset( $assoc_args['list'] ) ) {
			$read_ability = $this->get_artist_ability( 'extrachill/get-link-page-data' );
			if ( ! $read_ability ) {
				WP_CLI::error( 'extrachill/get-link-page-data ability not available.' );
			}
			$current = $read_ability->execute( array( 'artist_id' => $artist_id ) );

			if ( is_wp_error( $current ) ) {
				WP_CLI::error( $current->get_error_message() );
			}

			$display = array();
			foreach ( $current['settings'] ?? array() as $key => $value ) {
				$display[] = array(
					'Setting' => $key,
					'Value'   => is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value,
				);
			}
			Utils\format_items( 'table', $display, array( 'Setting', 'Value' ) );
			return;
		}

		// Strip WP-CLI meta flags.
		$skip_keys = array( 'path', 'url', 'user', 'format', 'list', 'allow-root', 'skip-plugins', 'skip-themes', 'require', 'exec', 'color', 'no-color', 'debug', 'quiet', 'prompt', 'context', 'ssh', 'http', 'skip-packages' );
		$settings  = array();

		foreach ( $assoc_args as $key => $value ) {
			if ( ! in_array( $key, $skip_keys, true ) ) {
				$settings[ $key ] = $value;
			}
		}

		if ( empty( $settings ) ) {
			WP_CLI::error( 'No settings specified. Use --list to see current values.' );
		}

		$ability = $this->get_artist_ability( 'extrachill/save-link-page-settings' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/save-link-page-settings ability not available.' );
		}

		$result = $ability->execute(
			array(
				'artist_id' => $artist_id,
				'settings'  => $settings,
			)
		);

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		foreach ( $settings as $key => $val ) {
			WP_CLI::log( sprintf( '  %s: %s', $key, $val ) );
		}
		WP_CLI::success( sprintf( 'Updated %d setting(s) for artist %d.', count( $settings ), $artist_id ) );
	}

	/**
	 * Resolve one public artist URL. Prints suggestions as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : A supported artist or channel URL.
	 *
	 * [--artist=<id>]
	 * : Target artist profile ID (required with --apply).
	 *
	 * [--apply]
	 * : Fill only empty profile links and save matching public stats.
	 *
	 * @subcommand resolve
	 */
	public function resolve( $args, $assoc_args ) {
		$this->ensure_artist_site_context();
		$artist_id = filter_var( $assoc_args['artist'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$apply     = isset( $assoc_args['apply'] );
		if ( $apply && false === $artist_id ) {
			WP_CLI::error( '--apply requires a valid --artist=<id>.' );
		}

		$ability = $this->get_artist_ability( 'extrachill/resolve-artist-platforms' );
		if ( ! $ability || ( $apply && ! function_exists( 'extrachill_artist_platform_apply_resolved_platforms' ) ) ) {
			WP_CLI::error( 'Artist platform resolver not available.' );
		}
		$result = $ability->execute( array( 'url' => $args[0] ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( $apply && false !== $artist_id ) {
			$applied = extrachill_artist_platform_apply_resolved_platforms( $artist_id, $result );
			if ( is_wp_error( $applied ) ) {
				WP_CLI::error( $applied->get_error_message() );
			}
		}
		$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			WP_CLI::error( 'Could not encode the resolver result as JSON.' );
			return;
		}
		WP_CLI::line( $json );
	}

	/**
	 * Show point-in-time artist platform stats.
	 *
	 * Thin wrapper over the extrachill/get-artist-platform-stats ability:
	 * total published artist profiles, total published link pages, profiles
	 * created in the last N days, and link pages with at least one view or
	 * click in the last N days.
	 *
	 * Funnel conversion-over-time (created / requested / approved counts) is
	 * read separately via `wp extrachill analytics summary --days=N`, which
	 * aggregates the analytics events emitted at the funnel's lifecycle points.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Window in days for the recent aggregates. 0 disables the recent window.
	 * ---
	 * default: 28
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists stats
	 *     wp extrachill artists stats --days=90 --format=json
	 *
	 * @subcommand stats
	 * @when after_wp_load
	 */
	public function stats( $args, $assoc_args ) {
		$this->ensure_artist_site_context();

		$days = isset( $assoc_args['days'] ) ? max( 0, (int) $assoc_args['days'] ) : 28;

		$ability = $this->get_artist_ability( 'extrachill/get-artist-platform-stats' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/get-artist-platform-stats ability not available.' );
		}

		$result = $ability->execute( array( 'days' => $days ) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = $assoc_args['format'] ?? 'table';

		if ( 'json' === $format || 'yaml' === $format ) {
			Utils\format_items(
				$format,
				array( $result ),
				array_map( 'strval', array_keys( $result ) )
			);
			return;
		}

		$display = array(
			array(
				'Metric' => 'Total published artist profiles',
				'Value'  => (string) $result['total_artist_profiles'],
			),
			array(
				'Metric' => 'Total published link pages',
				'Value'  => (string) $result['total_link_pages'],
			),
			array(
				'Metric' => sprintf( 'Profiles created (last %d days)', $result['days'] ),
				'Value'  => (string) $result['profiles_created_recent'],
			),
			array(
				'Metric' => sprintf( 'Active link pages (last %d days)', $result['days'] ),
				'Value'  => (string) $result['active_link_pages_recent'],
			),
		);
		Utils\format_items( 'table', $display, array( 'Metric', 'Value' ) );
	}
}
