<?php
/**
 * Team-owned Short Links (managed QR codes). Storage is confined to the link-pages site.
 *
 * @package ExtraChillLinkPages
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

defined( 'ABSPATH' ) || exit;

/** Register private storage only on its owning site. */
function ec_register_managed_qr_codes(): void {
	if ( ! function_exists( 'ec_get_blog_id' ) || (int) ec_get_blog_id( 'link_pages' ) !== get_current_blog_id() ) {
		return;
	}
	register_post_type(
		'ec_qr_code',
		array(
			'public'   => false,
			'show_ui'  => false,
			'supports' => array( 'title', 'author' ),
		)
	);
}

/**
 * Free managed QR codes per team.
 */
const EC_MANAGED_QR_FREE_QUOTA = 10;

/**
 * Whether any active member of a team is an Extra Chill supporter.
 *
 * @param string $type    Team type.
 * @param int    $team_id Team ID.
 */
function ec_managed_qr_team_has_supporter( string $type, int $team_id ): bool {
	if ( ! function_exists( 'ec_is_supporter' ) || ! class_exists( TeamMembershipRepository::class ) ) {
		return false;
	}
	$rows = ( new TeamMembershipRepository() )->select(
		$type,
		array(
			'term'   => $team_id,
			'status' => TeamMembershipRepository::STATUS_ACTIVE,
		),
		'id ASC'
	);
	foreach ( $rows as $row ) {
		if ( ec_is_supporter( (int) ( $row['user_id'] ?? 0 ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Managed QR code quota for a team. Zero means unlimited.
 *
 * Teams get EC_MANAGED_QR_FREE_QUOTA codes; a team with any active supporter
 * member is unlimited. The quota only limits creation, never editing.
 *
 * @param string $type    Team type.
 * @param int    $team_id Team ID.
 */
function ec_managed_qr_team_quota( string $type, int $team_id ): int {
	$quota = ec_managed_qr_team_has_supporter( $type, $team_id ) ? 0 : EC_MANAGED_QR_FREE_QUOTA;
	return max( 0, (int) apply_filters( 'ec_managed_qr_team_quota', $quota, $type, $team_id ) );
}

/**
 * Whether a team may pick a custom Short Link slug on create.
 *
 * Defaults to supporter teams, mirroring ec_managed_qr_team_quota().
 *
 * @param string $type    Team type.
 * @param int    $team_id Team ID.
 */
function ec_managed_qr_team_custom_slugs( string $type, int $team_id ): bool {
	return (bool) apply_filters( 'ec_managed_qr_team_custom_slugs', ec_managed_qr_team_has_supporter( $type, $team_id ), $type, $team_id );
}

/**
 * Words that can never be claimed as a custom Short Link slug.
 *
 * @return string[]
 */
function ec_managed_qr_reserved_slugs(): array {
	$reserved = array( 'q', 'admin', 'api', 'login', 'logout', 'join', 'edit', 'new', 'wp', 'wp-admin', 'wp-json', 'extrachill', 'extra-chill', 'support', 'help', 'settings', 'dashboard', 'qr', 'link', 'links' );
	return array_values( array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'ec_managed_qr_reserved_slugs', $reserved ) ) ) );
}

/**
 * Normalize (trim + lowercase) and validate a requested custom slug.
 *
 * @param mixed $slug Raw input.
 * @return string|WP_Error Normalized slug, or qr_invalid_slug (400).
 */
function ec_managed_qr_normalize_slug( $slug ) {
	if ( ! is_string( $slug ) ) {
		return new WP_Error( 'qr_invalid_slug', 'The custom link must be text.', array( 'status' => 400 ) );
	}
	$slug = strtolower( trim( $slug ) );
	if ( strlen( $slug ) < 3 || strlen( $slug ) > 40 ) {
		return new WP_Error( 'qr_invalid_slug', 'Custom links must be 3 to 40 characters long.', array( 'status' => 400 ) );
	}
	if ( ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
		return new WP_Error( 'qr_invalid_slug', 'Custom links may only use lowercase letters, numbers, and single hyphens between words.', array( 'status' => 400 ) );
	}
	if ( in_array( $slug, ec_managed_qr_reserved_slugs(), true ) ) {
		return new WP_Error( 'qr_invalid_slug', sprintf( '"%s" is reserved. Pick another custom link.', $slug ), array( 'status' => 400 ) );
	}
	return $slug;
}

/**
 * Whether any ec_qr_code post, in any status (trash included), holds a slug.
 *
 * Trashing appends "__trashed" to post_name and keeps the original in
 * _wp_desired_post_slug, so both forms are checked: a deleted link's printed
 * code can never be captured by another team.
 *
 * @param string $slug Normalized slug.
 */
function ec_managed_qr_slug_taken( string $slug ): bool {
	$statuses = function_exists( 'get_post_stati' ) ? array_values( get_post_stati() ) : array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit' );
	$base     = array(
		'post_type'        => 'ec_qr_code',
		'post_status'      => $statuses,
		'numberposts'      => 1,
		'fields'           => 'ids',
		'suppress_filters' => true,
	);
	if ( get_posts( array_merge( $base, array( 'post_name__in' => array( $slug, $slug . '__trashed' ) ) ) ) ) {
		return true;
	}
	return (bool) get_posts(
		array_merge(
			$base,
			array(
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Rare create-time collision check.
					array(
						'key'   => '_wp_desired_post_slug',
						'value' => $slug,
					),
				),
			)
		)
	);
}

/**
 * Quota summary for one team.
 *
 * @param string $type    Team type.
 * @param int    $team_id Team ID.
 * @return array{quota:int,used:int,unlimited:bool}
 */
function ec_managed_qr_team_usage( string $type, int $team_id ): array {
	$quota = ec_managed_qr_team_quota( $type, $team_id );
	return array(
		'quota'     => $quota,
		'used'      => count( ec_managed_qr_team_posts( $type, $team_id ) ),
		'unlimited' => 0 === $quota,
	);
}

/**
 * Check the authoritative, current team relationship (never post_author).
 *
 * @param string $type Team type.
 * @param int    $team_id Team identity.
 */
function ec_can_manage_qr_team( string $type, int $team_id ): bool {
	if ( ! get_current_user_id() || $team_id < 1 || ! class_exists( TeamMembershipRepository::class ) || ! in_array( $type, TeamMembershipRepository::TYPES, true ) ) {
		return false;
	}
	if ( is_super_admin() ) {
		return true;
	}
	$member = ( new TeamMembershipRepository() )->get( $type, $team_id, get_current_user_id() );
	return is_array( $member ) && TeamMembershipRepository::STATUS_ACTIVE === $member['status'];
}

/**
 * Strict validation before sanitization, including protocol-relative URLs.
 *
 * @param string $url Destination.
 */
function ec_managed_qr_valid_url( string $url ): bool {
	return false !== filter_var( $url, FILTER_VALIDATE_URL ) && in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true );
}

/**
 * Normalize an optional center logo for extrachill/generate-qr-code.
 *
 * Accepts the generator's `logo` forms: a media attachment ID, an HTTP(S)
 * URL, or true/"default" for the Extra Chill mark. The generator resolves
 * (and safely falls back from) the stored value at render time.
 *
 * @param mixed $logo Raw input.
 * @return string|null Stored value ('' clears), or null when invalid.
 */
function ec_managed_qr_sanitize_logo( $logo ): ?string {
	if ( null === $logo || false === $logo || ( is_string( $logo ) && '' === trim( $logo ) ) ) {
		return '';
	}
	if ( true === $logo || ( is_string( $logo ) && 'default' === strtolower( trim( $logo ) ) ) ) {
		return 'default';
	}
	if ( ( is_int( $logo ) && $logo > 0 ) || ( is_string( $logo ) && ctype_digit( trim( $logo ) ) && (int) $logo > 0 ) ) {
		return (string) (int) $logo;
	}
	if ( is_string( $logo ) && strlen( $logo ) <= 2000 && ec_managed_qr_valid_url( trim( $logo ) ) ) {
		return esc_url_raw( trim( $logo ) );
	}
	return null;
}

/**
 * Present a stored logo in generate-qr-code input form.
 *
 * @param string $stored Stored meta value.
 * @return int|string|null
 */
function ec_managed_qr_logo_value( string $stored ) {
	if ( '' === $stored ) {
		return null;
	}
	return ctype_digit( $stored ) ? (int) $stored : $stored;
}

/**
 * Normalize an optional art photo for extrachill/generate-qr-code's "art" style.
 *
 * Same forms as the logo (attachment ID or HTTP(S) image URL), minus the
 * brand-mark shortcut: the art style needs a real photo.
 *
 * @param mixed $image Raw input.
 * @return string|null Stored value ('' clears), or null when invalid.
 */
function ec_managed_qr_sanitize_art_image( $image ): ?string {
	if ( true === $image || ( is_string( $image ) && 'default' === strtolower( trim( $image ) ) ) ) {
		return null;
	}
	return ec_managed_qr_sanitize_logo( $image );
}

/**
 * Normalize an optional art tuning number (`dot` or `strength`).
 *
 * The generator clamps the value; storage only checks it is numeric.
 *
 * @param mixed $value Raw input.
 * @return string|null Stored value ('' clears), or null when invalid.
 */
function ec_managed_qr_sanitize_art_number( $value ): ?string {
	if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
		return '';
	}
	if ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( trim( $value ) ) ) ) {
		$number = (float) $value;
		return is_finite( $number ) ? (string) $number : null;
	}
	return null;
}

/**
 * Build the ready-made extrachill/generate-qr-code input for a code.
 *
 * An art photo selects the generator's "art" style (with optional dot and
 * strength) and replaces the logo, since the generator lets art win.
 *
 * @param string          $short_url Immutable short URL.
 * @param int|string|null $logo      Center logo, or null.
 * @param int|string|null $art_image Art photo, or null.
 * @param string          $dot       Stored art dot ('' for the generator default).
 * @param string          $strength  Stored art strength ('' for the generator default).
 * @return array<string, mixed>
 */
function ec_managed_qr_input( string $short_url, $logo, $art_image, string $dot = '', string $strength = '' ): array {
	$input = array( 'url' => $short_url );
	if ( null !== $art_image ) {
		$input['style'] = 'art';
		$input['image'] = $art_image;
		if ( '' !== $dot ) {
			$input['dot'] = (float) $dot;
		}
		if ( '' !== $strength ) {
			$input['strength'] = (float) $strength;
		}
		return $input;
	}
	if ( null !== $logo ) {
		$input['logo'] = $logo;
	}
	return $input;
}

/**
 * Query one team's published codes, on storage only.
 *
 * @param string $type Team type.
 * @param int    $team_id Team identity.
 * @return WP_Post[]
 */
function ec_managed_qr_team_posts( string $type, int $team_id ): array {
	return get_posts(
		array(
			'post_type'   => 'ec_qr_code',
			'post_status' => 'publish',
			'numberposts' => -1,
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, quota-bounded CPT collections.
				array(
		'key'   => 'team_type',
		'value' => $type,
			),
				array(
			'key'   => 'team_id',
			'value' => $team_id,
			),
			),
		)
	);
}

/**
 * Return the immutable URL, suitable for extrachill/generate-qr-code.
 *
 * @param string $code Immutable code.
 */
function ec_managed_qr_short_url( string $code ): string {
	return trailingslashit( ec_managed_qr_base_url() ) . 'q/' . rawurlencode( $code );
}

/**
 * Public extrachill.link base URL.
 */
function ec_managed_qr_base_url(): string {
	return function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'link_pages' ) : home_url( '/' );
}

/**
 * Whether a code carries `?src=qr` source attribution.
 *
 * Codes created before attribution existed were printed without `?src`, so
 * they have no `src_attribution` meta and keep counting every hit as a scan.
 *
 * @param WP_Post $post QR record.
 */
function ec_managed_qr_has_src_attribution( WP_Post $post ): bool {
	return '1' === (string) get_post_meta( $post->ID, 'src_attribution', true );
}

/**
 * Analytics label for one hit: `QR scan` for `?src=qr` (or any legacy code), else `Link click`.
 *
 * @param WP_Post $post QR record.
 * @param string  $src  Sanitized `src` query value.
 */
function ec_managed_qr_hit_label( WP_Post $post, string $src ): string {
	if ( ! ec_managed_qr_has_src_attribution( $post ) || 'qr' === $src ) {
		return 'QR scan';
	}
	return 'Link click';
}

/**
 * Retained hit counts split by source. `scans` is the total of all rows.
 *
 * @param int $post_id QR post ID.
 * @return array{scans: int, qr_scans: int, link_clicks: int}
 */
function ec_managed_qr_stats( int $post_id ): array {
	global $wpdb;
	$stats = array(
		'scans'       => 0,
		'qr_scans'    => 0,
		'link_clicks' => 0,
	);
	if ( ! function_exists( 'extrachill_analytics_link_page_storage_clicks_table' ) ) {
		return $stats;
	}
	$table = extrachill_analytics_link_page_storage_clicks_table();
	$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT link_text, COALESCE(SUM(click_count), 0) AS total FROM %i WHERE link_page_id = %d GROUP BY link_text', $table, $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Analytics aggregate, deliberately fresh.
	foreach ( (array) $rows as $row ) {
		$count           = (int) ( $row['total'] ?? 0 );
		$stats['scans'] += $count;
		if ( 'QR scan' === ( $row['link_text'] ?? '' ) ) {
			$stats['qr_scans'] += $count;
		} elseif ( 'Link click' === ( $row['link_text'] ?? '' ) ) {
			$stats['link_clicks'] += $count;
		}
	}
	return $stats;
}

/**
 * Serialize a previously authorized code. Scan counts share analytics' 90-day retention.
 *
 * @param WP_Post $post QR record.
 * @return array<string, mixed>
 */
function ec_managed_qr_present( WP_Post $post ): array {
	$stats     = ec_managed_qr_stats( (int) $post->ID );
	$short_url = ec_managed_qr_short_url( $post->post_name );
	// Attributed codes encode ?src=qr so scans and shared-link clicks separate; legacy codes keep the clean URL.
	$qr_url    = ec_managed_qr_has_src_attribution( $post ) ? $short_url . '?src=qr' : $short_url;
	$logo      = ec_managed_qr_logo_value( (string) get_post_meta( $post->ID, 'logo', true ) );
	$art_image = ec_managed_qr_logo_value( (string) get_post_meta( $post->ID, 'art_image', true ) );
	$dot       = (string) get_post_meta( $post->ID, 'art_dot', true );
	$strength  = (string) get_post_meta( $post->ID, 'art_strength', true );
	return array(
		'id'          => $post->ID,
		'label'       => $post->post_title,
		'code'        => $post->post_name,
		'short_url'   => $short_url,
		'destination' => (string) get_post_meta( $post->ID, 'destination', true ),
		'logo'        => $logo,
		'art'         => null === $art_image ? null : array(
			'image'    => $art_image,
			'dot'      => '' === $dot ? null : (float) $dot,
			'strength' => '' === $strength ? null : (float) $strength,
		),
		// Ready-made input for extrachill/generate-qr-code: optional center logo or art style.
		'qr_input'    => ec_managed_qr_input( $qr_url, $logo, $art_image, $dot, $strength ),
		'team_type'   => (string) get_post_meta( $post->ID, 'team_type', true ),
		'team_id'     => (int) get_post_meta( $post->ID, 'team_id', true ),
		'scans'       => $stats['scans'],
		'qr_scans'    => $stats['qr_scans'],
		'link_clicks' => $stats['link_clicks'],
	);
}

/**
 * Execute through the storage boundary, restoring the caller's blog on every path.
 *
 * @param string               $operation Operation name.
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function ec_managed_qr_execute( string $operation, array $input ) {
	if ( ! get_current_user_id() ) {
		return new WP_Error( 'qr_forbidden', 'Sign in to manage team short links.', array( 'status' => 403 ) );
	}
	$blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'link_pages' ) : 0;
	if ( ! $blog_id ) {
		return new WP_Error( 'qr_storage_unavailable', 'Short link storage is unavailable.' );
	}
	switch_to_blog( $blog_id );
	try {
		ec_register_managed_qr_codes();
		return ec_managed_qr_execute_local( $operation, $input );
	} finally {
		restore_current_blog();
	}
}

/**
 * Storage-local implementation. Authorization is repeated on every operation.
 *
 * @param string               $operation Operation name.
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function ec_managed_qr_execute_local( string $operation, array $input ) {
	if ( 'list' === $operation ) {
		$items = array();
		$teams = array();
		if ( ! class_exists( TeamMembershipRepository::class ) ) {
			return new WP_Error( 'qr_teams_unavailable', 'Team membership is unavailable.' );
		}
		$repository = new TeamMembershipRepository();
		foreach ( TeamMembershipRepository::TYPES as $type ) {
			$ids = $repository->term_ids(
				$type,
				array(
					'user_id' => get_current_user_id(),
					'status'  => TeamMembershipRepository::STATUS_ACTIVE,
				)
			);
			foreach ( $ids as $team_id ) {
				if ( ec_can_manage_qr_team( $type, (int) $team_id ) ) {
					foreach ( ec_managed_qr_team_posts( $type, (int) $team_id ) as $post ) {
						$items[] = ec_managed_qr_present( $post );
					}
					$teams[] = array_merge(
						array(
							'team_type' => $type,
							'team_id'   => (int) $team_id,
						),
						ec_managed_qr_team_usage( $type, (int) $team_id ),
						array( 'custom_slugs' => ec_managed_qr_team_custom_slugs( $type, (int) $team_id ) )
					);
				}
			}
		}
		return array(
			'items' => $items,
			'teams' => $teams,
		);
	}
	$post = null;
	$type = (string) ( $input['team_type'] ?? '' );
	$team = (int) ( $input['team_id'] ?? 0 );
	if ( 'create' !== $operation ) {
		$post = get_post( (int) ( $input['id'] ?? 0 ) );
		if ( ! $post instanceof WP_Post || 'ec_qr_code' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'qr_not_found', 'Short link unavailable.', array( 'status' => 404 ) );
		}
		$type = (string) get_post_meta( $post->ID, 'team_type', true );
		$team = (int) get_post_meta( $post->ID, 'team_id', true );
	}
	if ( ! ec_can_manage_qr_team( $type, $team ) ) {
		return new WP_Error( 'qr_forbidden', 'An active membership on the owning team is required.', array( 'status' => 403 ) );
	}
	if ( 'create' === $operation || isset( $input['destination'] ) ) {
		if ( ! ec_managed_qr_valid_url( (string) ( $input['destination'] ?? '' ) ) ) {
			return new WP_Error( 'qr_invalid_url', 'Use a complete HTTP or HTTPS URL.', array( 'status' => 400 ) );
		}
	}
	$logo = in_array( $operation, array( 'create', 'update' ), true ) && array_key_exists( 'logo', $input ) ? ec_managed_qr_sanitize_logo( $input['logo'] ) : '';
	if ( null === $logo ) {
		return new WP_Error( 'qr_invalid_logo', 'Use a media attachment ID, an image URL, or "default" for the logo.', array( 'status' => 400 ) );
	}
	$writes = in_array( $operation, array( 'create', 'update' ), true );
	$art    = array(
		'art_image'    => $writes && array_key_exists( 'art_image', $input ) ? ec_managed_qr_sanitize_art_image( $input['art_image'] ) : '',
		'art_dot'      => $writes && array_key_exists( 'art_dot', $input ) ? ec_managed_qr_sanitize_art_number( $input['art_dot'] ) : '',
		'art_strength' => $writes && array_key_exists( 'art_strength', $input ) ? ec_managed_qr_sanitize_art_number( $input['art_strength'] ) : '',
	);
	if ( in_array( null, $art, true ) ) {
		return new WP_Error( 'qr_invalid_art', 'Use a media attachment ID or image URL for the art photo, and numbers for art_dot and art_strength.', array( 'status' => 400 ) );
	}
	$slug = '';
	if ( 'create' === $operation && isset( $input['slug'] ) && '' !== $input['slug'] ) {
		$slug = ec_managed_qr_normalize_slug( $input['slug'] );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		if ( ! ec_managed_qr_team_custom_slugs( $type, $team ) ) {
			return new WP_Error( 'qr_custom_slug_supporters', 'Custom short links are a supporter perk. Become an Extra Chill supporter to pick your own link.', array( 'status' => 403 ) );
		}
	}
	if ( 'update' === $operation && $post && array_key_exists( 'slug', $input ) ) {
		$requested = is_string( $input['slug'] ) ? strtolower( trim( $input['slug'] ) ) : null;
		if ( $requested !== $post->post_name ) {
			return new WP_Error( 'qr_slug_immutable', 'Short links cannot be changed after creation, so printed codes keep working.', array( 'status' => 400 ) );
		}
	}
	if ( 'create' === $operation ) {
		// Reuse the runtime's advisory lock so parallel creates cannot exceed quota.
		return ec_with_link_page_lock_scope(
			$team,
			static function () use ( $input, $type, $team, $logo, $art, $slug ) {
				$usage = ec_managed_qr_team_usage( $type, $team );
				if ( ! $usage['unlimited'] && $usage['used'] >= $usage['quota'] ) {
					return new WP_Error(
						'qr_quota',
						sprintf( "You've used %1\$d/%2\$d free short links. Supporters get unlimited short links and no ads.", $usage['used'], $usage['quota'] ),
						array_merge( array( 'status' => 409 ), $usage )
					);
				}
				if ( '' !== $slug ) {
					if ( ec_managed_qr_slug_taken( $slug ) ) {
						return new WP_Error( 'qr_slug_taken', sprintf( 'The short link "%s" is already taken. Pick another.', $slug ), array( 'status' => 409 ) );
					}
					$code = $slug;
				} else {
					$code = '';
					for ( $attempt = 0; $attempt < 5 && '' === $code; ++$attempt ) {
						$candidate = bin2hex( random_bytes( 6 ) );
						$code      = ec_managed_qr_slug_taken( $candidate ) ? '' : $candidate;
					}
					if ( '' === $code ) {
						return new WP_Error( 'qr_create_failed', 'Could not allocate a short link. Try again.' );
					}
				}
				$id = wp_insert_post(
					array(
						'post_type'   => 'ec_qr_code',
						'post_status' => 'publish',
						'post_author' => get_current_user_id(),
						'post_title'  => sanitize_text_field( (string) ( $input['label'] ?? '' ) ),
						'post_name'   => $code,
						'meta_input'  => array_merge(
							array(
								'team_type'       => $type,
								'team_id'         => $team,
								'destination'     => esc_url_raw( (string) $input['destination'] ),
								'logo'            => $logo,
								// Printed QRs carry ?src=qr; marks the code so hits split into scans/clicks.
								'src_attribution' => '1',
							),
							$art
						),
					),
					true
				);
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$created = get_post( $id );
				if ( ! $created instanceof WP_Post ) {
					return new WP_Error( 'qr_create_failed', 'Could not read created short link.' );
				}
				// Never hand back a different URL than requested (e.g. a silently suffixed "-2").
				if ( $created->post_name !== $code ) {
					wp_delete_post( $created->ID, true );
					return '' !== $slug
						? new WP_Error( 'qr_slug_taken', sprintf( 'The short link "%s" is already taken. Pick another.', $slug ), array( 'status' => 409 ) )
						: new WP_Error( 'qr_create_failed', 'Could not allocate a short link. Try again.' );
				}
				return ec_managed_qr_present( $created );
			}
		);
	}
	if ( 'delete' === $operation && $post ) {
		return wp_trash_post( $post->ID ) ? array( 'deleted' => true ) : new WP_Error( 'qr_delete_failed', 'Could not trash short link.' );
	}
	if ( 'update' === $operation && $post ) {
		if ( isset( $input['label'] ) ) {
			$result = wp_update_post(
				array(
					'ID'         => $post->ID,
					'post_title' => sanitize_text_field( (string) $input['label'] ),
				),
				true
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( isset( $input['destination'] ) ) {
			$destination = esc_url_raw( (string) $input['destination'] );
			if ( false === update_post_meta( $post->ID, 'destination', $destination ) && get_post_meta( $post->ID, 'destination', true ) !== $destination ) {
				return new WP_Error( 'qr_update_failed', 'Could not update destination.' );
			}
		}
		if ( array_key_exists( 'logo', $input ) && false === update_post_meta( $post->ID, 'logo', $logo ) && get_post_meta( $post->ID, 'logo', true ) !== $logo ) {
			return new WP_Error( 'qr_update_failed', 'Could not update logo.' );
		}
		foreach ( $art as $key => $value ) {
			if ( array_key_exists( $key, $input ) && false === update_post_meta( $post->ID, $key, $value ) && get_post_meta( $post->ID, $key, true ) !== $value ) {
				return new WP_Error( 'qr_update_failed', 'Could not update art settings.' );
			}
		}
	}
	$current = $post instanceof WP_Post ? get_post( $post->ID ) : null;
	return $current instanceof WP_Post ? ec_managed_qr_present( $current ) : new WP_Error( 'qr_invalid_operation', 'Invalid short link operation.' );
}

/**
 * Resolve /q only through the existing public runtime; no management UI here.
 *
 * @param mixed  $route Existing special route.
 * @param string $path Requested path.
 * @return mixed
 */
function ec_managed_qr_public_route( $route, string $path ) {
	if ( ! preg_match( '#^q/([^/]+)/?$#', $path, $matches ) ) {
		return $route;
	}
	// Never let a CDN/browser retain an old destination or skip scan recording.
	nocache_headers();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only attribution flag.
	$src    = isset( $_GET['src'] ) && is_string( $_GET['src'] ) ? sanitize_key( wp_unslash( $_GET['src'] ) ) : '';
	$result = ec_with_link_page_storage_blog(
		static function () use ( $matches, $src ) {
			$posts = get_posts(
				array(
					'post_type'   => 'ec_qr_code',
					'post_status' => 'publish',
					// Codes are stored lowercase; hand-typed "Gardner2027" still resolves.
					'name'        => strtolower( $matches[1] ),
					'numberposts' => 1,
				)
			);
			if ( ! $posts ) {
				return '';
			}
			$post = $posts[0];
			$url  = (string) get_post_meta( $post->ID, 'destination', true );
			if ( ! ec_managed_qr_valid_url( $url ) ) {
				return '';
			}
			if ( function_exists( 'extrachill_analytics_handle_link_click_db_write' ) ) {
				// Use the QR post ID and immutable short URL: renames/edits retain counts.
				extrachill_analytics_handle_link_click_db_write( $post->ID, ec_managed_qr_short_url( $post->post_name ), ec_managed_qr_hit_label( $post, $src ) );
			}
			return $url;
		}
	);
	return array(
		'url'    => is_string( $result ) && '' !== $result ? $result : ec_managed_qr_base_url(),
		'status' => 302,
	);
}

/** Register deliberate core abilities transport, with team checks inside callbacks. */
function ec_register_managed_qr_abilities(): void {
	$labels = array(
		'create'    => 'Create short link',
		'list'      => 'List short links',
		'update'    => 'Update short link',
		'delete'    => 'Delete short link',
		'get-stats' => 'Get short link stats',
	);
	foreach ( $labels as $operation => $label ) {
		// abilities-docs: extrachill/create-managed-qr-code, extrachill/list-managed-qr-code, extrachill/update-managed-qr-code.
		// abilities-docs: extrachill/delete-managed-qr-code, extrachill/get-stats-managed-qr-code.
		wp_register_ability(
			'extrachill/' . $operation . '-managed-qr-code',
			array(
				'label'               => $label,
				'description'         => 'Manage team-owned short links: extrachill.link short URLs whose destination stays editable after sharing. Every short link has a QR version: pass the returned qr_input (url carries ?src=qr for attributed links, plus the optional center logo, or style "art" with image/dot/strength when an art photo is set) to extrachill/generate-qr-code for a PNG; short URLs make clean, low-density art QRs. Hit counts represent fan reach over the analytics retention window (90 days): scans is the total, split into qr_scans (QR scans, ?src=qr) and link_clicks (shared short-link clicks); short links created before attribution count every hit as a QR scan.',
				'category'            => 'site',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'id'           => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'team_type'    => array(
							'type' => 'string',
							'enum' => array( 'artist', 'venue', 'promoter' ),
						),
						'team_id'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'label'        => array(
							'type'      => 'string',
							'maxLength' => 200,
						),
						'destination'  => array(
							'type'      => 'string',
							'maxLength' => 2000,
						),
						'logo'         => array(
							'type'        => array( 'integer', 'string', 'boolean', 'null' ),
							'description' => 'Optional center logo for the generated PNG (e.g. a partner logo): media attachment ID, image URL, or "default" for the Extra Chill mark; empty clears it. Replaced by the art style when art_image is set.',
						),
						'art_image'    => array(
							'type'        => array( 'integer', 'string', 'null' ),
							'description' => 'Optional photo for a halftone "art" QR: media attachment ID or image URL; empty clears it. Forwarded as qr_input style/image.',
						),
						'art_dot'      => array(
							'type'        => array( 'number', 'string', 'null' ),
							'description' => 'Optional art data-dot size share (generator default 0.33, clamped 0.2-0.6); empty clears it.',
						),
						'art_strength' => array(
							'type'        => array( 'number', 'string', 'null' ),
							'description' => 'Optional art module lean toward its bit color (generator default 0.2, clamped 0-0.8); empty clears it.',
						),
						'slug'         => array(
							'type'        => array( 'string', 'null' ),
							'maxLength'   => 40,
							'description' => 'Create only, supporter teams: optional custom short link slug (extrachill.link/q/<slug>). Lowercase a-z, 0-9 and single inner hyphens, 3-40 chars, not reserved; trimmed and lowercased. Defaults to a random 12-character hex code. Immutable: update rejects any change.',
						),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'permission_callback' => 'is_user_logged_in',
				'execute_callback'    => static function ( $input ) use ( $operation ) {
					return ec_managed_qr_execute( $operation, $input );
				},
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}
}

add_action( 'init', 'ec_register_managed_qr_codes', 6 );
add_action( 'wp_abilities_api_init', 'ec_register_managed_qr_abilities' );
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'ec_link_page_public_special_route', 'ec_managed_qr_public_route', 10, 2 );
}
