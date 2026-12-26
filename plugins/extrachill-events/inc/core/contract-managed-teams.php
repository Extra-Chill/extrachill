<?php
/**
 * Venues and promoters one user represents, readable from any blog through the Events contract.
 *
 * Loaded lazily by contract.php and run on the Events blog. The abilities
 * `extrachill/get-managed-venue-voices`, `extrachill/list-commerce-sellers` and
 * `extrachill/get-commerce-seller` use the same functions, so both give one
 * answer. Every function takes an explicit user ID: callers pass a user they
 * have already authenticated.
 *
 * @package ExtraChillEvents\Core
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/contract-seller-finances.php';
require_once __DIR__ . '/venue-settings.php';

if ( ! function_exists( 'extrachill_events_read_team_terms' ) ) {
	/**
	 * Read venue or promoter terms, preserving database failures.
	 *
	 * Uses SQL because the promoter taxonomy is registered only on Events, and
	 * because get_term() reports a failed read as a missing term.
	 *
	 * @param string $taxonomy Taxonomy: venue or promoter.
	 * @param int[]  $term_ids Term IDs.
	 * @return array<int,array{id:int,name:string,slug:string,description:string}>|WP_Error Terms keyed by ID.
	 */
	function extrachill_events_read_team_terms( string $taxonomy, array $term_ids ) {
		global $wpdb;

		$term_ids = array_values( array_unique( array_map( 'intval', $term_ids ) ) );
		if ( array() === $term_ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Generated placeholders; live identity read on the owner's tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.description FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.term_id IN ( {$placeholders} )",
				...array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, $taxonomy ), $term_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' !== (string) $wpdb->last_error ) {
			return new WP_Error( 'events_team_terms_read_failed', __( 'Venues and promoters could not be read.', 'extrachill-events' ), array( 'status' => 503 ) );
		}

		$terms = array();
		foreach ( (array) $rows as $row ) {
			$terms[ (int) $row['term_id'] ] = array(
				'id'          => (int) $row['term_id'],
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'description' => (string) $row['description'],
			);
		}
		return $terms;
	}
}

if ( ! function_exists( 'extrachill_events_read_managed_venue_voices' ) ) {
	/**
	 * Public identities of the venues a user actively represents.
	 *
	 * @param int $user_id Network user ID.
	 * @return list<array{reference:string,term_id:int,name:string,slug:string,url:string,description:string}>|WP_Error
	 */
	function extrachill_events_read_managed_venue_voices( int $user_id ) {
		$venue_ids = ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->list_active_venue_ids_for_user( $user_id );
		if ( is_wp_error( $venue_ids ) ) {
			return $venue_ids;
		}
		$terms = extrachill_events_read_team_terms( 'venue', $venue_ids );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$voices = array();
		foreach ( $venue_ids as $venue_id ) {
			if ( ! isset( $terms[ $venue_id ] ) ) {
				continue;
			}
			$term     = $terms[ $venue_id ];
			$voices[] = array(
				'reference'   => 'venue:' . $term['id'],
				'term_id'     => $term['id'],
				'name'        => sanitize_text_field( $term['name'] ),
				'slug'        => sanitize_title( $term['slug'] ),
				'url'         => esc_url_raw( extrachill_events_contract_venue_url( $term['slug'] ) ),
				'description' => wp_strip_all_tags( $term['description'] ),
			);
		}
		return $voices;
	}
}

if ( ! function_exists( 'extrachill_events_read_seller' ) ) {
	/**
	 * One venue or promoter as a seller, with the user's finance authority.
	 *
	 * @param string $type    Seller type: venue or promoter.
	 * @param int    $id      Seller term ID.
	 * @param int    $user_id Network user ID; 0 for an anonymous visitor.
	 * @return array{type:string,id:int,name:string,slug:string,manage_url:string,can_manage_finances:bool}|WP_Error
	 */
	function extrachill_events_read_seller( string $type, int $id, int $user_id ) {
		$terms = extrachill_events_read_team_terms( $type, array( $id ) );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$can = null;
		if ( isset( $terms[ $id ] ) ) {
			$can = 'venue' === $type
				? extrachill_events_read_seller_finance_authority( $type, $id, $user_id )
				: ( new \ExtraChillEvents\Core\PromoterAuthorityRepository() )->is_active_organization_owner( $id, $user_id );
		}
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		if ( null === $can ) {
			return new WP_Error( 'commerce_seller_not_found', __( 'Seller not found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		return array(
			'type'                => $type,
			'id'                  => $id,
			'name'                => sanitize_text_field( $terms[ $id ]['name'] ),
			'slug'                => $terms[ $id ]['slug'],
			'manage_url'          => esc_url_raw( 'venue' === $type ? ec_events_get_venue_settings_url( $id ) : ec_events_get_promoter_settings_url( $id ) ),
			'can_manage_finances' => $can,
		);
	}
}

if ( ! function_exists( 'extrachill_events_read_managed_sellers' ) ) {
	/**
	 * Venues and promoters whose finances a user may manage, sorted by name.
	 *
	 * @param int $user_id Network user ID.
	 * @return list<array{type:string,id:int,name:string,slug:string,manage_url:string,can_manage_finances:bool}>|WP_Error
	 */
	function extrachill_events_read_managed_sellers( int $user_id ) {
		$venue_ids = ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->list_active_venue_ids_for_user( $user_id );
		if ( is_wp_error( $venue_ids ) ) {
			return $venue_ids;
		}
		$memberships = ( new \ExtraChillEvents\Core\PromoterAuthorityRepository() )->list_active_memberships_for_user( $user_id );
		if ( is_wp_error( $memberships ) ) {
			return $memberships;
		}

		$candidates = array(
			'venue'    => $venue_ids,
			'promoter' => array_column( $memberships, 'promoter_term_id' ),
		);
		$sellers    = array();
		foreach ( $candidates as $type => $ids ) {
			foreach ( array_unique( $ids ) as $id ) {
				$seller = extrachill_events_read_seller( $type, (int) $id, $user_id );
				if ( is_wp_error( $seller ) ) {
					if ( 'commerce_seller_not_found' === $seller->get_error_code() ) {
						continue;
					}
					return $seller;
				}
				if ( $seller['can_manage_finances'] ) {
					$sellers[] = $seller;
				}
			}
		}
		usort(
			$sellers,
			static fn( array $a, array $b ): int => array( strtolower( $a['name'] ), $a['type'], $a['id'] ) <=> array( strtolower( $b['name'] ), $b['type'], $b['id'] )
		);
		return $sellers;
	}
}
