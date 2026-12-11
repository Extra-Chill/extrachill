<?php
/**
 * CLI adapters for team comment-to-DM campaigns.
 *
 * @package ExtraChill\CLI\Commands\Socials
 */

namespace ExtraChill\CLI\Commands\Socials;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

class CampaignsCommand {
	/**
	 * List a team's Instagram campaigns. Use --user for the acting team member.
	 *
	 * ## OPTIONS
	 *
	 * --team_type=<type>
	 * : Team type.
	 *
	 * --team_id=<id>
	 * : Team ID.
	 *
	 * @subcommand list
	 */
	public function list_campaigns( $args, $assoc_args ): void {
		$this->execute( 'list', $assoc_args );
	}

	/**
	 * Enable a campaign for a recent post. Use --user for the acting team member.
	 *
	 * ## OPTIONS
	 *
	 * --team_type=<type>
	 * : Team type.
	 *
	 * --team_id=<id>
	 * : Team ID.
	 *
	 * --account=<ref>
	 * : Team account reference.
	 *
	 * --media_id=<id>
	 * : Recent Instagram media ID.
	 *
	 * --keywords=<keywords>
	 * : Comma-separated keywords.
	 *
	 * --template=<message>
	 * : DM template with optional {url} and {title} placeholders.
	 *
	 * [--destination_url=<url>]
	 * : Destination for a new Short Link or a direct URL.
	 *
	 * [--destination_mode=<mode>]
	 * : create, existing, or direct. Defaults to create unless a Short Link ID is supplied.
	 *
	 * [--short_link_id=<id>]
	 * : Existing Short Link owned by this team.
	 *
	 * [--title=<title>]
	 * : Value for {title}.
	 */
	public function enable( $args, $assoc_args ): void {
		$this->execute( 'save', $assoc_args );
	}

	/**
	 * Disable a team campaign. Use --user for the acting team member.
	 *
	 * ## OPTIONS
	 *
	 * --team_type=<type>
	 * : Team type.
	 *
	 * --team_id=<id>
	 * : Team ID.
	 *
	 * --account=<ref>
	 * : Team account reference.
	 *
	 * --media_id=<id>
	 * : Instagram media ID.
	 *
	 * [--blog_id=<id>]
	 * : Campaign storage site returned by list; defaults to the main site.
	 */
	public function disable( $args, $assoc_args ): void {
		$this->execute( 'disable', $assoc_args );
	}

	/** Delegate to the owning ability without dropping unknown parameters. */
	private function execute( string $operation, array $input ): void {
		$name = 'extrachill/socials-campaigns-' . $operation;
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
			WP_CLI::error( 'Social Media abilities are not available.' );
		}
		$ability = wp_get_ability( $name );
		foreach ( array( 'team_id', 'short_link_id', 'blog_id' ) as $field ) {
			if ( isset( $input[ $field ] ) && ctype_digit( (string) $input[ $field ] ) ) {
				$input[ $field ] = (int) $input[ $field ];
			}
		}
		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
	}
}
