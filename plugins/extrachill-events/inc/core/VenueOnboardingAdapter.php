<?php
/**
 * Venue and promoter adapter for the network team onboarding lifecycle.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

use ExtraChill\Users\Teams\TeamClaimMessages;
use ExtraChill\Users\Teams\TeamOnboardingAdapter;
use ExtraChill\Users\Teams\TeamOnboardingRepository;
use ExtraChill\Users\Teams\TeamMembershipRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Taxonomy anchor, Events authorization and invitation copy for team onboarding. */
require_once dirname( __DIR__, 2 ) . '/contract.php';

class VenueOnboardingAdapter implements TeamOnboardingAdapter, TeamClaimMessages {

	/** @var array<string, mixed>|\WP_Error|null Organization read under the anchor lock. */
	private $locked_organization;

	/** Team types this adapter serves, with their supported operations. */
	public const SUPPORT = array(
		'venue'    => array( 'invitations', 'claims' ),
		'promoter' => array( 'invitations' ),
	);

	/** Accept-route action shared by venue and promoter invitations. */
	public const ACCEPT_ACTION = 'ec_accept_team_invitation';

	/** @var string Team type. */
	private $type;

	/** @var TeamAuthorization Events authorization. */
	private $authorization;

	public function __construct( string $type = 'venue', ?TeamAuthorization $authorization = null ) {
		if ( ! isset( self::SUPPORT[ $type ] ) ) {
			throw new \InvalidArgumentException( 'Unsupported onboarding team type.' );
		}
		$this->type          = $type;
		$this->authorization = $authorization ? $authorization : new TeamAuthorization();
	}

	/** Register both Events adapters with the users onboarding registry. */
	public static function register( array $adapters ): array {
		foreach ( array_keys( self::SUPPORT ) as $type ) {
			$adapters[ $type ] = new self( $type );
		}
		return $adapters;
	}

	public function team_type(): string {
		return $this->type;
	}

	public function operations(): array {
		return self::SUPPORT[ $this->type ];
	}

	/** Preserve the adapter's team type in public error codes. */
	public function error_code( string $code ): string {
		if ( 'team_membership_limit_reached' === $code ) {
			return $this->type . '_membership_limit_exceeded';
		}
		if ( 'promoter' === $this->type && in_array( $code, array( 'team_membership_transaction_failed', 'team_membership_commit_uncertain' ), true ) ) {
			return str_replace( 'team_membership', 'promoter_authority', $code );
		}
		return str_replace( 'team', $this->type, $code );
	}

	public function public_record( array $record ): array {
		if ( 'venue' === $this->type && isset( $record['team_id'] ) ) {
			$record['venue_term_id'] = (int) $record['team_id'];
		}
		return $record;
	}

	public function registration_source(): string {
		return 'venue_invitation';
	}

	public function authorize( int $actor_user_id, int $team_id ) {
		return $this->authorization->authorize( $actor_user_id, $this->type, $team_id, TeamAuthorization::ACTION_MANAGE_MEMBERS );
	}

	public function authorize_locked( int $actor_user_id, int $team_id, array $members ) {
		if ( 'promoter' === $this->type ) {
			$organization = $this->locked_organization ?? ( new PromoterAuthorityRepository() )->get_organization( $team_id );
			if ( is_wp_error( $organization ) ) {
				return $organization;
			}
			if ( is_array( $organization ) && TeamMembershipRepository::STATUS_ACTIVE === $organization['status'] ) {
				if ( TeamAuthorization::is_site_admin( $actor_user_id ) ) {
					return true;
				}
				if ( TeamAuthorization::principal_allows( $actor_user_id, TeamAuthorization::ACCESS_CAPABILITY ) ) {
					foreach ( $members as $member ) {
						if ( $actor_user_id === $member['user_id'] && $member['is_owner'] && TeamMembershipRepository::STATUS_ACTIVE === $member['status'] ) {
							return true;
						}
					}
				}
			}
			return new \WP_Error( 'promoter_authority_forbidden', __( 'You are not authorized to perform this promoter action.', 'extrachill-events' ), array( 'status' => 403 ) );
		}
		return $this->authorization->authorize_locked( $actor_user_id, $this->type, $team_id, TeamAuthorization::ACTION_MANAGE_MEMBERS, $members );
	}

	public function check_team( int $team_id, bool $lock ) {
		global $wpdb;
		if ( $lock && 'promoter' === $this->type ) {
			$id                        = $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_id = %d FOR UPDATE', $wpdb->terms, $team_id ) ); // phpcs:ignore WordPress.DB -- Serialize the promoter organization before its members.
			$this->locked_organization = null;
			if ( (int) $id !== $team_id || '' !== (string) $wpdb->last_error ) {
				return new \WP_Error( 'promoter_membership_read_failed', __( 'Promoter authority could not be locked.', 'extrachill-events' ), array( 'status' => 500 ) );
			}
			wp_cache_delete( $team_id, 'term_meta' );
			$this->locked_organization = ( new PromoterAuthorityRepository() )->get_organization( $team_id );
			return is_wp_error( $this->locked_organization ) ? $this->locked_organization : true;
		}
		if ( $lock ) {
			$id    = $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->terms} WHERE term_id = %d FOR UPDATE", $team_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction anchor lock.
			$valid = (int) $id === $team_id && '' === (string) $wpdb->last_error;
		} else {
			$term  = get_term( $team_id, $this->type );
			$valid = $team_id > 0 && $term && ! is_wp_error( $term ) && $this->type === $term->taxonomy;
		}
		return $valid ? true : new \WP_Error( 'invalid_venue_membership_venue', __( 'A valid Events venue term is required.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	public function invitation_email( array $invitation, string $token ) {
		$team_id = (int) ( $invitation['team_id'] ?? $invitation['team_term_id'] ?? 0 );
		$term    = get_term( $team_id, $this->type );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'venue_invitation_team_missing', __( 'The invited venue no longer exists.', 'extrachill-events' ) );
		}
		return array(
			/* translators: %s: Venue or promoter name. */
			'subject'      => sprintf( __( 'Invitation to manage %s', 'extrachill-events' ), $term->name ),
			/* translators: %s: Venue or promoter name. */
			'intro'        => sprintf( __( 'You have been invited to help manage %s on Extra Chill.', 'extrachill-events' ), $term->name ),
			'accept_label' => __( 'Accept venue invitation', 'extrachill-events' ),
			'from_name'    => 'Extra Chill Events',
			'accept_url'   => self::accept_url( $this->type, $invitation, $token ),
		);
	}

	public function accepted_url( int $team_id, bool $accepted ): string {
		$term   = get_term( $team_id, $this->type );
		$target = $term && ! is_wp_error( $term ) ? get_term_link( $term ) : home_url( '/' );
		if ( is_wp_error( $target ) ) {
			$target = home_url( '/' );
		}
		return add_query_arg( 'venue_invitation', $accepted ? 'accepted' : 'failed', $target );
	}

	/** Claim type label shown to reviewers and in email. */
	public function claim_label(): string {
		return 'promoter' === $this->type ? __( 'promoter', 'extrachill-events' ) : __( 'venue', 'extrachill-events' );
	}

	/**
	 * The claimed venue's name and public page.
	 *
	 * @param array $claim Hydrated claim.
	 * @return array{name: string, url: string}
	 */
	public function claim_subject( array $claim ): array {
		$team_id = (int) ( $claim['team_id'] ?? $claim['team_term_id'] ?? 0 );
		return extrachill_events_claim_subject( $this->type, $team_id );
	}

	/**
	 * Claimant decision email. Approval links the venue workspace.
	 *
	 * @param array  $claim  Reviewed claim.
	 * @param string $reason Reviewer reason (rendered by the notifier).
	 * @return array {subject, intro, cta_url, cta_label, from_name}, plus sections on approval.
	 */
	public function claim_decision_email( array $claim, string $reason ) {
		unset( $reason );
		$subject = $this->claim_subject( $claim );
		$name    = '' !== $subject['name'] ? $subject['name'] : __( 'your venue', 'extrachill-events' );
		if ( TeamOnboardingRepository::CLAIM_APPROVED !== ( $claim['status'] ?? '' ) ) {
			return array(
				/* translators: %s: Venue name. */
				'subject'   => sprintf( __( 'Your claim on %s was not approved', 'extrachill-events' ), $name ),
				/* translators: %s: Venue name. */
				'intro'     => sprintf( __( 'We reviewed your claim on %s and could not approve it.', 'extrachill-events' ), $name ),
				'cta_url'   => '',
				'cta_label' => '',
				'from_name' => 'Extra Chill Events',
			);
		}
		$team_id = (int) ( $claim['team_id'] ?? $claim['team_term_id'] ?? 0 );
		return array(
			/* translators: %s: Venue name. */
			'subject'   => sprintf( __( 'Your claim on %s was approved', 'extrachill-events' ), $name ),
			/* translators: %s: Venue name. */
			'intro'     => sprintf( __( 'Good news: you now manage %s on Extra Chill. Here is what you can do, all in one place.', 'extrachill-events' ), $name ),
			'sections'  => $this->approval_sections( $subject['url'] ),
			'cta_url'   => function_exists( 'ec_events_get_venue_settings_url' ) ? ec_events_get_venue_settings_url( $team_id ) : $subject['url'],
			'cta_label' => __( 'Manage your venue', 'extrachill-events' ),
			'from_name' => 'Extra Chill Events',
		);
	}

	/**
	 * The venue tools listed in the approval email.
	 *
	 * @param string $venue_url The venue's public Events page.
	 * @return array[]
	 */
	private function approval_sections( string $venue_url ): array {
		return array(
			$this->section(
				'events',
				__( 'List and manage your events', 'extrachill-events' ),
				__( 'Connect your venue calendar or submit shows one at a time. Each show gets a full listing on your venue page.', 'extrachill-events' ),
				$venue_url,
				__( 'Your venue page:', 'extrachill-events' )
			),
			$this->section(
				'booking',
				__( 'Booking portal', 'extrachill-events' ),
				__( 'Take show requests through your own booking form and answer artists in one place.', 'extrachill-events' )
			),
			$this->section(
				'door',
				__( 'Door check-in', 'extrachill-events' ),
				__( 'Check in guests and ticket buyers from your phone.', 'extrachill-events' )
			),
			$this->section(
				'tickets',
				__( 'Ticketing', 'extrachill-events' ),
				__( 'Sell tickets on your event pages and track sales by show.', 'extrachill-events' )
			),
		);
	}

	/**
	 * One tool in the approval email, with its example link when there is one.
	 *
	 * @param string $tool      Tool key in the `extrachill_team_claim_example_links` filter.
	 * @param string $heading   Tool name.
	 * @param string $text      One line on what it does.
	 * @param string $own_url   The claimant's own page, linked when the tool has no example.
	 * @param string $own_label Text before the own-page link.
	 * @return array{heading: string, text: string, link_url?: string, link_label?: string}
	 */
	private function section( string $tool, string $heading, string $text, string $own_url = '', string $own_label = '' ): array {
		$section = array(
			'heading' => $heading,
			'text'    => $text,
		);
		$example = function_exists( 'ec_users_team_claim_example_url' ) ? ec_users_team_claim_example_url( $tool ) : '';
		if ( '' !== $example ) {
			$section['link_url'] = $example;
		} elseif ( '' !== $own_url ) {
			$section['link_url']   = $own_url;
			$section['link_label'] = $own_label;
		}
		return $section;
	}

	/** Build the signed accept-route URL for one invitation. */
	public static function accept_url( string $type, array $invitation, string $token ): string {
		return add_query_arg(
			array(
				'action'        => self::ACCEPT_ACTION,
				'invitation_id' => $invitation['public_id'],
				'token'         => $token,
				'team_id'       => (int) ( $invitation['team_id'] ?? $invitation['team_term_id'] ?? 0 ),
				'team_type'     => $type,
				'is_owner'      => ! empty( $invitation['is_owner'] ) ? 1 : 0,
				'version'       => (int) $invitation['version'],
			),
			admin_url( 'admin-post.php' )
		);
	}
}
