<?php
/**
 * Team Claims CLI Command
 *
 * Works the artist and venue claim review queue. Thin adapter over the
 * claim abilities owned by extrachill-artist-platform (artist claims) and
 * extrachill-events (venue claims); the shared claim lifecycle, its
 * notifications and the claimant decision email live in extrachill-users.
 *
 * @package ExtraChill\CLI\Commands\Users
 */

namespace ExtraChill\CLI\Commands\Users;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ClaimsCommand {

	/**
	 * Claim abilities per claim type.
	 *
	 * @var array<string, array{list:string, review:string, team_field:string, name_field:string}>
	 */
	private const TYPES = array(
		'artist' => array(
			'list'       => 'extrachill/list-artist-claims',
			'review'     => 'extrachill/review-artist-claim',
			'team_field' => 'artist_term_id',
			'name_field' => 'artist_name',
		),
		'venue'  => array(
			'list'       => 'extrachill/list-venue-claims',
			'review'     => 'extrachill/review-venue-claim',
			'team_field' => 'venue_term_id',
			'name_field' => 'venue_name',
		),
	);

	/** Table columns. */
	private const FIELDS = array( 'id', 'type', 'team_id', 'team_name', 'claimant_user_id', 'status', 'version', 'created_at', 'evidence_url' );

	/**
	 * List team claims.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Only one claim type.
	 * ---
	 * options:
	 *   - artist
	 *   - venue
	 * ---
	 *
	 * [--status=<status>]
	 * : Claim status.
	 * ---
	 * default: pending
	 * options:
	 *   - pending
	 *   - approved
	 *   - rejected
	 *   - cancelled
	 * ---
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
	 *     wp extrachill users claims list
	 *     wp extrachill users claims list --type=venue --format=json
	 *
	 * @when after_wp_load
	 * @subcommand list
	 */
	public function list_( $args, $assoc_args ) {
		$this->ensure_cli_actor();
		$status = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : 'pending';
		$rows   = $this->collect( $this->types( $assoc_args ), $status );

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $rows ) );
			return;
		}
		if ( empty( $rows ) ) {
			WP_CLI::success( sprintf( 'No %s claims.', $status ) );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, self::FIELDS );
	}

	/**
	 * Approve a pending claim.
	 *
	 * ## OPTIONS
	 *
	 * <claim_id>
	 * : Claim ID.
	 *
	 * [--type=<type>]
	 * : Claim type. Looked up from the pending queue when omitted.
	 * ---
	 * options:
	 *   - artist
	 *   - venue
	 * ---
	 *
	 * [--expected-version=<version>]
	 * : Claim version you reviewed. Read from the claim when omitted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill users claims approve 12
	 *
	 * @when after_wp_load
	 */
	public function approve( $args, $assoc_args ) {
		$this->review( (int) ( $args[0] ?? 0 ), 'approved', $assoc_args );
	}

	/**
	 * Reject a pending claim, optionally telling the claimant why.
	 *
	 * ## OPTIONS
	 *
	 * <claim_id>
	 * : Claim ID.
	 *
	 * [--reason=<text>]
	 * : Short reason included in the claimant's email.
	 *
	 * [--type=<type>]
	 * : Claim type. Looked up from the pending queue when omitted.
	 * ---
	 * options:
	 *   - artist
	 *   - venue
	 * ---
	 *
	 * [--expected-version=<version>]
	 * : Claim version you reviewed. Read from the claim when omitted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill users claims reject 12 --reason="We could not verify you manage this artist."
	 *
	 * @when after_wp_load
	 */
	public function reject( $args, $assoc_args ) {
		$this->review( (int) ( $args[0] ?? 0 ), 'rejected', $assoc_args );
	}

	/**
	 * Resolve the claim's type and version, then call the review ability.
	 *
	 * @param int    $claim_id   Claim ID.
	 * @param string $decision   `approved` or `rejected`.
	 * @param array  $assoc_args CLI flags.
	 */
	private function review( int $claim_id, string $decision, array $assoc_args ): void {
		if ( $claim_id < 1 ) {
			WP_CLI::error( 'A claim ID is required.' );
			return;
		}
		$this->ensure_cli_actor();
		$type    = isset( $assoc_args['type'] ) ? (string) $assoc_args['type'] : '';
		$version = isset( $assoc_args['expected-version'] ) ? (int) $assoc_args['expected-version'] : 0;
		if ( '' === $type || $version < 1 ) {
			$claim = $this->find_pending( $claim_id, '' !== $type ? array( $type ) : $this->types( array() ) );
			if ( null === $claim ) {
				WP_CLI::error( sprintf( 'Claim #%d is not in the pending queue. Pass --type and --expected-version to review it directly.', $claim_id ) );
				return;
			}
			$type    = $claim['type'];
			$version = $version > 0 ? $version : (int) $claim['version'];
		}

		$input = array(
			'claim_id'         => $claim_id,
			'decision'         => $decision,
			'expected_version' => $version,
		);
		if ( 'rejected' === $decision && isset( $assoc_args['reason'] ) && '' !== trim( (string) $assoc_args['reason'] ) ) {
			$input['reason'] = trim( (string) $assoc_args['reason'] );
		}
		$result = $this->ability( self::TYPES[ $type ]['review'] )->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::success( sprintf( '%s claim #%d %s. The claimant has been emailed.', ucfirst( $type ), $claim_id, $decision ) );
	}

	/**
	 * Find one pending claim across types.
	 *
	 * @param int      $claim_id Claim ID.
	 * @param string[] $types    Claim types to search.
	 * @return array|null Normalized row.
	 */
	private function find_pending( int $claim_id, array $types ): ?array {
		foreach ( $this->collect( $types, 'pending' ) as $row ) {
			if ( $claim_id === $row['id'] ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * List and normalize claims of the given types.
	 *
	 * @param string[] $types  Claim types.
	 * @param string   $status Claim status.
	 * @return array<int, array<string, mixed>>
	 */
	private function collect( array $types, string $status ): array {
		$rows = array();
		foreach ( $types as $type ) {
			$result = $this->ability( self::TYPES[ $type ]['list'] )->execute( array( 'status' => $status ) );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
				return array();
			}
			foreach ( (array) $result as $claim ) {
				$claim  = (array) $claim;
				$rows[] = array(
					'id'               => (int) ( $claim['id'] ?? 0 ),
					'type'             => $type,
					'team_id'          => (int) ( $claim[ self::TYPES[ $type ]['team_field'] ] ?? $claim['team_id'] ?? 0 ),
					'team_name'        => (string) ( $claim[ self::TYPES[ $type ]['name_field'] ] ?? '' ),
					'claimant_user_id' => (int) ( $claim['claimant_user_id'] ?? 0 ),
					'status'           => (string) ( $claim['status'] ?? '' ),
					'version'          => (int) ( $claim['version'] ?? 0 ),
					'created_at'       => (string) ( $claim['created_at'] ?? '' ),
					'evidence_url'     => (string) ( $claim['evidence_url'] ?? '' ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Claim types to work: the requested one, or every type whose list ability is registered.
	 *
	 * @param array $assoc_args CLI flags.
	 * @return string[]
	 */
	private function types( array $assoc_args ): array {
		if ( ! empty( $assoc_args['type'] ) ) {
			$type = (string) $assoc_args['type'];
			if ( ! isset( self::TYPES[ $type ] ) ) {
				WP_CLI::error( sprintf( 'Unknown claim type "%s". Use artist or venue.', $type ) );
				return array();
			}
			return array( $type );
		}
		$types = array();
		foreach ( self::TYPES as $type => $abilities ) {
			if ( wp_get_ability( $abilities['list'] ) ) {
				$types[] = $type;
			}
		}
		if ( empty( $types ) ) {
			WP_CLI::error( 'No claim abilities are registered on this site. Run on the events site (--url) with extrachill-events and extrachill-artist-platform active.' );
		}
		return $types;
	}

	/**
	 * Resolve a required ability.
	 *
	 * @param string $name Ability name.
	 * @return \WP_Ability
	 */
	private function ability( string $name ) {
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			WP_CLI::error( sprintf( 'Ability %s is not registered on this site.', $name ) );
		}
		return $ability;
	}

	/**
	 * Give the operator-only claim abilities a reviewer in bare WP-CLI runs.
	 *
	 * Prefers --user; otherwise the first network super admin.
	 */
	private function ensure_cli_actor(): void {
		if ( get_current_user_id() < 1 ) {
			foreach ( get_super_admins() as $login ) {
				$user = get_user_by( 'login', $login );
				if ( $user && $user->ID ) {
					wp_set_current_user( (int) $user->ID );
					break;
				}
			}
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Reviewing claims requires an administrator. Pass --user=<admin>.' );
		}
	}
}
