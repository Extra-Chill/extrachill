<?php
/**
 * Team Claims CLI Command
 *
 * Operator surface for the artist and venue claim queue (extrachill#2291).
 * Artist claims are owned by the artist site and venue claims by the events
 * site, so every call runs the owner site's claim ability through
 * `/wp-abilities/v1` via `ec_cross_site_rest_request()`. The abilities stay
 * authoritative: they require `review_team_claims` and the claim's current
 * version, and they send the claimant decision email.
 *
 * @package ExtraChill\CLI\Commands\Users
 */

namespace ExtraChill\CLI\Commands\Users;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List, approve, reject, and recheck artist and venue claims.
 */
class TeamClaimsCommand {

	/**
	 * Owner site and abilities for each claim type.
	 *
	 * @var array<string, array{site: string, list: string, review: string, recheck?: string}>
	 */
	const TYPES = array(
		'artist' => array(
			'site'    => 'artist',
			'list'    => 'extrachill/list-artist-claims',
			'review'  => 'extrachill/review-artist-claim',
			'recheck' => 'extrachill/recheck-artist-claim-evidence',
		),
		'venue'  => array(
			'site'   => 'events',
			'list'   => 'extrachill/list-venue-claims',
			'review' => 'extrachill/review-venue-claim',
		),
	);

	/**
	 * Reviewer-facing label for each artist claim signal.
	 *
	 * @var array<string, string>
	 */
	const SIGNAL_LABELS = array(
		'email_domain_matches_url' => 'Email domain matches URL',
		'url_matches_known_link'   => 'URL matches a known link',
		'slug_in_url'              => 'Name appears in URL',
		'email_on_evidence_page'   => 'Claimant email appears on evidence page',
	);

	/** Shown for an artist claim when no signal matched or no link was given. */
	const UNVERIFIED_TEXT = "Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.";

	/**
	 * List artist and venue claims.
	 *
	 * For artist claims, `signals` lists only the signals that matched and
	 * `known_instagram` is the Instagram profile we already hold from a source
	 * other than the claimant. Both are empty for venue claims.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Only list one claim type.
	 * ---
	 * options:
	 *   - artist
	 *   - venue
	 * ---
	 *
	 * [--status=<status>]
	 * : Claim status to list.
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
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill users claims list --user=chubes
	 *     wp extrachill users claims list --type=venue --status=rejected --user=chubes
	 *
	 * @when after_wp_load
	 * @subcommand list
	 */
	public function list_( $args, $assoc_args ) {
		$type   = isset( $assoc_args['type'] ) ? (string) $assoc_args['type'] : '';
		$status = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : 'pending';
		if ( '' !== $type && ! isset( self::TYPES[ $type ] ) ) {
			WP_CLI::error( 'Unknown --type. Use artist or venue.' );
		}

		$rows = array();
		foreach ( $this->claims( $type, $status ) as $claim ) {
			$rows[] = array(
				'id'              => (int) $claim['id'],
				'type'            => (string) ( $claim['claim_type'] ?? $claim['type'] ),
				'name'            => (string) ( $claim['team_name'] ?? '' ),
				'claimant'        => (string) ( $claim['claimant_name'] ?? '' ),
				'claimant_email'  => (string) ( $claim['claimant_email'] ?? '' ),
				'evidence_url'    => (string) ( $claim['evidence_url'] ?? '' ),
				'signals'         => 'artist' === $claim['type'] ? $this->signal_text( (array) ( $claim['evidence_signals'] ?? array() ) ) : '',
				'known_instagram' => 'artist' === $claim['type'] ? (string) ( $claim['known_instagram_url'] ?? '' ) : '',
				'status'          => (string) ( $claim['status'] ?? '' ),
				'version'         => (int) ( $claim['version'] ?? 0 ),
				'created_at'      => (string) ( $claim['created_at'] ?? '' ),
				'review_reason'   => (string) ( $claim['review_reason'] ?? '' ),
			);
		}

		$format = $assoc_args['format'] ?? 'table';
		if ( empty( $rows ) && 'table' === $format ) {
			WP_CLI::log( 'No claims found.' );
			return;
		}
		WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'type', 'name', 'claimant', 'claimant_email', 'evidence_url', 'signals', 'known_instagram', 'status', 'version', 'created_at', 'review_reason' ) );
	}

	/**
	 * Approve a pending claim.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Claim ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill users claims approve 42 --user=chubes
	 *
	 * @when after_wp_load
	 * @subcommand approve
	 */
	public function approve( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both arguments.
		$this->decide( (int) ( $args[0] ?? 0 ), 'approved', '' );
	}

	/**
	 * Reject a pending claim.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Claim ID.
	 *
	 * [--reason=<reason>]
	 * : Reason stored on the claim and emailed to the claimant.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill users claims reject 42 --reason="No proof of ownership." --user=chubes
	 *
	 * @when after_wp_load
	 * @subcommand reject
	 */
	public function reject( $args, $assoc_args ) {
		$this->decide( (int) ( $args[0] ?? 0 ), 'rejected', (string) ( $assoc_args['reason'] ?? '' ) );
	}

	/**
	 * Fetch a pending artist claim's evidence page again.
	 *
	 * Stores whether the claimant's email appears on the page. Advisory only:
	 * the claim stays pending. Venue claims carry no evidence link.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Artist claim ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill users claims recheck 42 --user=chubes
	 *
	 * @when after_wp_load
	 * @subcommand recheck
	 */
	public function recheck( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both arguments.
		$claim_id = (int) ( $args[0] ?? 0 );
		if ( $claim_id <= 0 ) {
			WP_CLI::error( 'A positive claim ID is required.' );
		}
		$result = $this->run( 'artist', 'recheck', array( 'claim_id' => $claim_id ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		$error = (string) ( $result['evidence_check_error'] ?? '' );
		if ( '' !== $error ) {
			WP_CLI::error( sprintf( 'Claim %1$d: %2$s could not be checked (%3$s).', $claim_id, (string) ( $result['evidence_url'] ?? '' ), $error ) );
		}
		WP_CLI::success( sprintf( 'Claim %1$d: claimant email on %2$s: %3$s.', $claim_id, (string) ( $result['evidence_url'] ?? '' ), ! empty( $result['evidence_signals']['email_on_evidence_page'] ) ? 'yes' : 'no' ) );
	}

	/**
	 * The signals that matched, or how to verify the artist when none did.
	 *
	 * @param array<string, bool> $signals Signal key => whether it matched.
	 */
	private function signal_text( array $signals ): string {
		$matched = array();
		foreach ( array_keys( array_filter( $signals ) ) as $key ) {
			$matched[] = self::SIGNAL_LABELS[ $key ] ?? (string) $key;
		}
		return empty( $matched ) ? self::UNVERIFIED_TEXT : implode( ' · ', $matched );
	}

	/**
	 * Review one claim at its current version.
	 *
	 * @param int    $claim_id Claim ID.
	 * @param string $decision approved or rejected.
	 * @param string $reason   Optional reason.
	 */
	private function decide( int $claim_id, string $decision, string $reason ): void {
		if ( $claim_id <= 0 ) {
			WP_CLI::error( 'A positive claim ID is required.' );
		}

		// The pending list supplies the claim's type and the version to review at.
		$claim = null;
		foreach ( $this->claims( '', 'pending' ) as $candidate ) {
			if ( (int) $candidate['id'] === $claim_id ) {
				$claim = $candidate;
				break;
			}
		}
		if ( null === $claim ) {
			WP_CLI::error( sprintf( 'Claim %d is not pending (or does not exist). Check: wp extrachill users claims list', $claim_id ) );
		}

		$input  = array(
			'claim_id'         => $claim_id,
			'decision'         => $decision,
			'expected_version' => (int) $claim['version'],
		);
		$reason = trim( $reason );
		if ( '' !== $reason ) {
			$input['reason'] = $reason;
		}

		$result = $this->run( $claim['type'], 'review', $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Claim %1$d %2$s (%3$s: %4$s).', $claim_id, $decision, $claim['type'], (string) ( $claim['team_name'] ?? '' ) ) );
	}

	/**
	 * Fetch claims of one or every type.
	 *
	 * @param string $type   Claim type, or '' for every type.
	 * @param string $status Status filter, or '' for every status.
	 * @return array<int, array<string, mixed>> Claims tagged with their `type`.
	 */
	private function claims( string $type, string $status ): array {
		$claims = array();
		foreach ( '' === $type ? array_keys( self::TYPES ) : array( $type ) as $claim_type ) {
			$rows = $this->run( $claim_type, 'list', '' === $status ? array() : array( 'status' => $status ) );
			if ( is_wp_error( $rows ) ) {
				WP_CLI::error( sprintf( '%1$s claims: %2$s', $claim_type, $rows->get_error_message() ) );
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( is_array( $row ) ) {
					$claims[] = array( 'type' => $claim_type ) + $row;
				}
			}
		}
		return $claims;
	}

	/**
	 * Run one claim ability on its owner site.
	 *
	 * @param string $type   Claim type.
	 * @param string $action list, review or recheck.
	 * @param array<string, mixed> $input Ability input.
	 * @return mixed|\WP_Error
	 */
	private function run( string $type, string $action, array $input ) {
		if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
			WP_CLI::error( 'extrachill-network is required (ec_cross_site_rest_request not found).' );
		}
		if ( get_current_user_id() <= 0 ) {
			WP_CLI::error( 'Claim review runs as a user holding review_team_claims. Pass --user=<reviewer>.' );
		}
		$target = self::TYPES[ $type ];
		// Readonly list abilities run over GET, the destructive review over DELETE,
		// and the evidence recheck, which only writes, over POST.
		$method = array(
			'list'    => 'GET',
			'review'  => 'DELETE',
			'recheck' => 'POST',
		)[ $action ];
		$args   = empty( $input ) ? array() : array( 'POST' === $method ? 'body' : 'query' => array( 'input' => $input ) );

		return ec_cross_site_rest_request( $target['site'], $method, '/wp-abilities/v1/abilities/' . $target[ $action ] . '/run', $args );
	}
}
