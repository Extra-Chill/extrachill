<?php
/**
 * Claim-this-artist adapter for the network team claim lifecycle.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform;

use ExtraChill\Users\Teams\TeamClaimMessages;
use ExtraChill\Users\Teams\TeamClaimResolver;
use ExtraChill\Users\Teams\TeamOnboardingAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Claims on Events artist terms, resolved to `artist_profile` teams on approval.
 *
 * The claim anchor (`events_artist`, an Events artist term ID) is not a
 * membership team: the team a claimant joins is the artist profile the term
 * is bound to, which may only exist after approval. So this adapter supports
 * claims only, and implements TeamClaimResolver so approval verifies the
 * binding instead of writing an `events_artist` membership row. Invitations
 * stay on the `artist` adapter (ArtistOnboardingAdapter).
 *
 * Deliberately not registered in TeamOnboardingAdapters: that registry maps
 * membership team types, and `events_artist` is not one. This keeps the
 * #1258 Phase B move of artists to a full team type a separate change.
 */
class ArtistClaimAdapter implements TeamOnboardingAdapter, TeamClaimResolver, TeamClaimMessages {

	/** Claim anchor type stored on the claim row. */
	public function team_type(): string {
		return EC_ARTIST_CLAIM_TEAM_TYPE;
	}

	/** Only claims; no invitations or member management. */
	public function operations(): array {
		return array( 'claims' );
	}

	/**
	 * Domain-named error code.
	 *
	 * @param string $code Generic team error code.
	 */
	public function error_code( string $code ): string {
		return str_replace( 'team', 'artist', $code );
	}

	/**
	 * Expose the anchor under its domain name.
	 *
	 * @param array $record Hydrated claim.
	 */
	public function public_record( array $record ): array {
		if ( isset( $record['team_id'] ) ) {
			$record['artist_term_id'] = (int) $record['team_id'];
		}
		return $record;
	}

	/** Registration source label. */
	public function registration_source(): string {
		return 'artist_claim';
	}

	/**
	 * Validate the Events artist term, locking its row inside a transaction.
	 *
	 * @param int  $team_id Events artist term ID.
	 * @param bool $lock    Whether to take the anchor row lock.
	 */
	public function check_team( int $team_id, bool $lock ) {
		global $wpdb;
		$blog_id = (int) ec_get_blog_id( 'events' );
		$valid   = $blog_id > 0 && $team_id > 0;
		if ( $valid && $lock ) {
			$table = $wpdb->get_blog_prefix( $blog_id ) . 'terms';
			$id    = $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_id = %d FOR UPDATE', $table, $team_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim anchor lock inside the claim transaction.
			$valid = (int) $id === $team_id && '' === (string) $wpdb->last_error;
		}
		if ( $valid ) {
			$valid = ! empty( ec_artist_claim_read_events_term( $team_id ) );
		}
		return $valid ? true : ec_artist_claim_invalid_term_error();
	}

	/**
	 * Nobody manages members of a claim anchor; claims are reviewed by operators.
	 *
	 * @param int $actor_user_id Actor.
	 * @param int $team_id       Events artist term ID.
	 */
	public function authorize( int $actor_user_id, int $team_id ) {
		return $this->denied();
	}

	/**
	 * Nobody manages members of a claim anchor; claims are reviewed by operators.
	 *
	 * @param int   $actor_user_id Actor.
	 * @param int   $team_id       Events artist term ID.
	 * @param array $members       Locked member rows.
	 */
	public function authorize_locked( int $actor_user_id, int $team_id, array $members ) {
		return $this->denied();
	}

	/**
	 * Members of the profile the term is already bound to.
	 *
	 * A claimant who is already one of them is told so instead of filing a claim.
	 *
	 * @param int $team_id Events artist term ID.
	 */
	public function claim_members( int $team_id ) {
		$state = ec_artist_claim_term_state( $team_id );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( $state['artist_id'] < 1 ) {
			return array();
		}
		return ( new \ExtraChill\Users\Teams\TeamMembershipRepository() )->select(
			'artist',
			array(
				'term'   => $state['artist_id'],
				'status' => 'active',
			),
			'id ASC'
		);
	}

	/**
	 * Approval requires the binding to be in place already.
	 *
	 * The binding lock cannot be taken inside the review transaction, so the
	 * review ability binds first (ec_artist_claim_bind) and this only verifies.
	 *
	 * @param array $claim         Locked claim.
	 * @param int   $actor_user_id Reviewer.
	 */
	public function approve_claim( array $claim, int $actor_user_id ) {
		return ec_artist_claim_verify_binding( $claim );
	}

	/**
	 * Where a resolved claim points: the Events artist page.
	 *
	 * @param int  $team_id  Events artist term ID.
	 * @param bool $accepted Unused.
	 */
	public function accepted_url( int $team_id, bool $accepted ): string {
		return ec_artist_claim_term_url( $team_id );
	}

	/**
	 * Artist claims never send invitations.
	 *
	 * @param array  $invitation Invitation.
	 * @param string $token      Token.
	 */
	public function invitation_email( array $invitation, string $token ) {
		return new \WP_Error( 'artist_claim_invitations_unsupported', __( 'Artist claims do not send invitations.', 'extrachill-artist-platform' ) );
	}

	/** Claim type label shown to reviewers and in email. */
	public function claim_label(): string {
		return __( 'artist', 'extrachill-artist-platform' );
	}

	/**
	 * The claimed Events artist's name and public page.
	 *
	 * @param array $claim Hydrated claim.
	 * @return array{name: string, url: string}
	 */
	public function claim_subject( array $claim ): array {
		$term_id = (int) ( $claim['team_id'] ?? 0 );
		$events  = ec_artist_claim_read_events_term( $term_id );
		return array(
			'name' => (string) ( $events['name'] ?? '' ),
			'url'  => empty( $events ) ? '' : ec_artist_claim_term_url( $term_id ),
		);
	}

	/**
	 * Claimant decision email. Approval links the artist manager with the
	 * profile bound to the claimed term selected, else the bare manager.
	 *
	 * @param array  $claim  Reviewed claim.
	 * @param string $reason Reviewer reason.
	 * @return array {subject, intro, cta_url, cta_label, from_name}, plus sections, secondary_url and secondary_label on approval.
	 */
	public function claim_decision_email( array $claim, string $reason ) {
		unset( $reason );
		$subject = $this->claim_subject( $claim );
		$name    = '' !== $subject['name'] ? $subject['name'] : __( 'your artist', 'extrachill-artist-platform' );
		if ( \ExtraChill\Users\Teams\TeamOnboardingRepository::CLAIM_APPROVED !== ( $claim['status'] ?? '' ) ) {
			return array(
				/* translators: %s: artist name. */
				'subject'   => sprintf( __( 'Your claim on %s was not approved', 'extrachill-artist-platform' ), $name ),
				/* translators: %s: artist name. */
				'intro'     => sprintf( __( 'We reviewed your claim on %s and could not approve it.', 'extrachill-artist-platform' ), $name ),
				'cta_url'   => '',
				'cta_label' => '',
				'from_name' => 'Extra Chill Community',
			);
		}
		// Deep-link the manager with the claimed profile selected (extrachill#2336).
		$manage_url = function_exists( 'extrachill_artist_platform_manager_url_for_events_term' )
			? extrachill_artist_platform_manager_url_for_events_term( (int) ( $claim['team_id'] ?? 0 ) )
			: '';
		if ( '' === $manage_url ) {
			$artist_url = (string) ec_get_site_url( 'artist' );
			$manage_url = '' !== $artist_url ? trailingslashit( $artist_url ) . 'manage-artist/' : '';
		}
		$artist_site = (string) ec_get_site_url( 'artist' );
		return array(
			/* translators: %s: artist name. */
			'subject'         => sprintf( __( 'Your claim on %s was approved', 'extrachill-artist-platform' ), $name ),
			/* translators: %s: artist name. */
			'intro'           => sprintf( __( 'Good news: you now manage %s on Extra Chill. Here is what you can do, all in one place.', 'extrachill-artist-platform' ), $name ),
			'sections'        => $this->approval_sections( (int) ( $claim['team_id'] ?? 0 ), $subject['url'] ),
			'secondary_url'   => '' !== $artist_site ? untrailingslashit( $artist_site ) . '/tour' : '',
			'secondary_label' => __( 'See how it all works', 'extrachill-artist-platform' ),
			'cta_url'         => '' !== $manage_url ? $manage_url : $subject['url'],
			'cta_label'       => __( 'Manage your artist profile', 'extrachill-artist-platform' ),
			'from_name'       => 'Extra Chill Community',
		);
	}

	/**
	 * The artist tools listed in the approval email.
	 *
	 * @param int    $events_term_id Claimed Events artist term.
	 * @param string $artist_url     The artist's public Events page.
	 * @return array[]
	 */
	private function approval_sections( int $events_term_id, string $artist_url ): array {
		$sections = array(
			$this->section(
				'shows',
				__( 'List your shows on Extra Chill', 'extrachill-artist-platform' ),
				__( 'Each show gets a full listing with a ticket link, Going/RSVP, invite a friend and add to calendar. Or choose Import a show source in the Shows tab of your artist manager and give us your tour-dates page URL. Once we review it, new shows import automatically.', 'extrachill-artist-platform' ),
				$artist_url,
				__( 'Your shows page:', 'extrachill-artist-platform' )
			),
		);
		$city     = function_exists( 'extrachill_events_artist_top_show_city' ) ? extrachill_events_artist_top_show_city( $events_term_id ) : '';
		if ( '' !== $city ) {
			$sections[] = $this->section(
				'discovery',
				/* translators: %s: city, e.g. "Charleston, SC". */
				sprintf( __( 'Get found by people searching for live music in %s', 'extrachill-artist-platform' ), $city ),
				__( 'Your shows appear on the city calendar next to everything else happening there.', 'extrachill-artist-platform' )
			);
		}
		$sections[] = $this->section(
			'link_page',
			__( 'Link page with fan email signups', 'extrachill-artist-platform' ),
			__( 'One page for all your links, where fans can also join your email list.', 'extrachill-artist-platform' )
		);
		$sections[] = $this->section(
			'merch',
			__( 'Merch shop', 'extrachill-artist-platform' ),
			__( 'Sell shirts, stickers and posters. Connect Stripe and payouts go straight to you.', 'extrachill-artist-platform' )
		);
		$sections[] = $this->section(
			'profile',
			__( 'Artist profile', 'extrachill-artist-platform' ),
			__( 'Your bio, photos, links and upcoming shows on one public page.', 'extrachill-artist-platform' )
		);
		return $sections;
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

	/** The forbidden error for member management. */
	private function denied(): \WP_Error {
		return new \WP_Error( 'artist_action_forbidden', __( 'You are not authorized to perform this artist action.', 'extrachill-artist-platform' ), array( 'status' => 403 ) );
	}
}
