<?php
/**
 * Team-facing comment-to-DM campaign abilities.
 *
 * @package ExtraChillSocials
 */

defined( 'ABSPATH' ) || exit;

/** Define the only campaign inputs accepted by any transport. */
function ec_socials_campaign_schema( string $operation ): array {
	$fields = array(
		'team_type' => array( 'type' => 'string' ),
		'team_id'   => array( 'type' => 'integer', 'minimum' => 1 ),
	);
	if ( 'campaigns-list' !== $operation ) {
		$fields['account'] = array( 'type' => 'string' );
	}
	if ( in_array( $operation, array( 'campaigns-save', 'campaigns-disable' ), true ) ) {
		$fields['media_id'] = array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_]{1,64}$' );
	}
	$required = array_keys( $fields );
	if ( 'campaigns-disable' === $operation ) {
		$fields['blog_id'] = array( 'type' => 'integer', 'minimum' => 1 );
	}
	if ( 'campaigns-save' === $operation ) {
		$required = array_merge( $required, array( 'keywords', 'template' ) );
		$fields  += array(
			'keywords'         => array( 'type' => 'string', 'description' => 'Comma-separated comment keywords.' ),
			'template'         => array( 'type' => 'string' ),
			'title'            => array( 'type' => 'string' ),
			'destination_url'  => array( 'type' => 'string' ),
			'destination_mode' => array( 'type' => 'string', 'enum' => array( 'create', 'existing', 'direct' ) ),
			'short_link_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
		);
	}
	return array(
		'type'                 => 'object',
		'properties'           => $fields,
		'required'             => $required,
		'additionalProperties' => false,
	);
}

/** Register the Social Media ability category. */
function ec_socials_register_ability_category(): void {
	wp_register_ability_category(
		'extrachill-socials',
		array(
			'label'       => __( 'Social Media', 'extrachill-socials' ),
			'description' => __( 'Team social media tools.', 'extrachill-socials' ),
		)
	);
}

/** Register abilities used by the screen, REST and CLI. */
function ec_socials_register_campaign_abilities(): void {
	$labels = array(
		'campaigns-list'    => __( 'List team Instagram campaigns', 'extrachill-socials' ),
		'campaigns-save'    => __( 'Enable a comment-keyword campaign for a team Instagram post', 'extrachill-socials' ),
		'campaigns-disable' => __( 'Disable a team Instagram campaign', 'extrachill-socials' ),
		'recent-posts'      => __( 'List recent posts on a team Instagram account', 'extrachill-socials' ),
	);
	foreach ( $labels as $operation => $label ) {
		wp_register_ability(
			'extrachill/socials-' . $operation,
			array(
				'label'               => $label,
				'description'         => $label,
				'category'            => 'extrachill-socials',
				'input_schema'        => ec_socials_campaign_schema( $operation ),
				'permission_callback' => static fn( array $input ): bool => ec_socials_campaign_can_manage( $input ),
				'execute_callback'    => static fn( array $input ): array|WP_Error => ec_socials_campaign_execute( $operation, $input ),
				'meta'                => array( 'show_in_rest' => false ),
			)
		);
	}
}

/** Check the actor against the requested team tuple. */
function ec_socials_campaign_can_manage( array $input ): bool {
	return is_string( $input['team_type'] ?? null ) && is_int( $input['team_id'] ?? null )
		&& ec_socials_can_manage_team( $input['team_type'], $input['team_id'], get_current_user_id() );
}

/** Resolve an upstream ability only if it explicitly accepts an account. */
function ec_socials_account_ability( string $name ): ?WP_Ability {
	$id = 'datamachine/instagram-' . $name;
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $id ) ) {
		return null;
	}
	$ability = wp_get_ability( $id );
	return isset( $ability?->get_input_schema()['properties']['account'] ) ? $ability : null;
}

/** No operation is allowed to silently run against the site account. */
function ec_socials_campaigns_coming_soon(): WP_Error {
	return new WP_Error( 'ec_socials_campaigns_unavailable', __( 'Instagram campaigns for teams are coming soon.', 'extrachill-socials' ), array( 'status' => 501 ) );
}

/** Verify the specific write and its dependencies before any side effects. */
function ec_socials_campaigns_supported( string $operation = 'campaigns-save' ): bool {
	if ( ! ec_socials_account_ability( 'keyword-dm-enable' ) ) {
		return false;
	}
	return match ( $operation ) {
		'campaigns-disable' => null !== ec_socials_account_ability( 'keyword-dm-disable' ),
		'campaigns-save', 'recent-posts' => null !== ec_socials_account_ability( 'read' ),
		default => true,
	};
}

/** Call a single upstream Instagram ability, with no unscoped path. */
function ec_socials_call_instagram( string $name, string $account, array $input = array() ): array|WP_Error {
	$ability = ec_socials_account_ability( $name );
	if ( ! $ability || ! ec_socials_parse_account_ref( $account ) ) {
		return ec_socials_campaigns_coming_soon();
	}
	$result = $ability->execute( array( 'account' => $account ) + $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_array( $result ) || true !== ( $result['success'] ?? null ) || ! is_array( $result['data'] ?? null ) ) {
		return new WP_Error( 'ec_socials_instagram_failed', __( 'Instagram did not complete the request.', 'extrachill-socials' ), array( 'status' => 502 ) );
	}
	return $result['data'];
}

/** Run with the site-local campaign store in scope and always restore the caller. */
function ec_socials_on_blog( int $blog_id, callable $callback ): array|WP_Error {
	if ( get_current_blog_id() === $blog_id ) {
		return $callback();
	}
	switch_to_blog( $blog_id );
	try {
		return $callback();
	} finally {
		restore_current_blog();
	}
}

/** Use one canonical store for new campaigns, independent of the manager's site. */
function ec_socials_campaign_blog_id(): int {
	return ( function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0 ) ?: get_current_blog_id();
}

/** List only indexed team campaigns; enrich only from the matching account and media row. */
function ec_socials_list_campaigns( string $type, int $id ): array {
	$items = array();
	foreach ( ec_socials_team_campaigns( $type, $id ) as $blog_id => $rows ) {
		$details = array();
		foreach ( $rows as $row ) {
			$account = ec_socials_parse_account_ref( $row['account_ref'] );
			if ( ! $account || $type !== $account['team_type'] || $id !== $account['team_id'] ) {
				continue;
			}
			$ref = $row['account_ref'];
			if ( ! isset( $details[ $ref ] ) ) {
				$result = ec_socials_campaigns_supported( 'campaigns-list' )
					? ec_socials_on_blog( (int) $blog_id, static fn() => ec_socials_call_instagram( 'keyword-dm-list', $ref ) )
					: array();
				$details[ $ref ] = array();
				foreach ( is_wp_error( $result ) ? array() : ( $result['media'] ?? array() ) as $config ) {
					if ( $ref === ( $config['account'] ?? null ) && is_string( $config['media_id'] ?? null ) ) {
						$details[ $ref ][ $config['media_id'] ] = $config;
					}
				}
			}
			$config  = $details[ $ref ][ $row['media_id'] ] ?? array();
			$items[] = $row + array(
				'blog_id'  => (int) $blog_id,
				'sent'     => is_int( $config['sent'] ?? null ) ? $config['sent'] : null,
				'skipped'  => is_int( $config['skipped'] ?? null ) ? $config['skipped'] : null,
				'last_run' => is_scalar( $config['last_run'] ?? null ) ? $config['last_run'] : null,
			);
		}
	}
	return array( 'items' => $items );
}

/** Return the safe recent media fields used by the post picker. */
function ec_socials_recent_posts( string $account ): array|WP_Error {
	$result = ec_socials_call_instagram( 'read', $account, array( 'action' => 'list' ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$items = array();
	foreach ( $result['media'] ?? array() as $media ) {
		if ( is_string( $media['id'] ?? null ) && preg_match( '/\A[A-Za-z0-9_]{1,64}\z/', $media['id'] ) ) {
			$items[] = array(
				'id'        => $media['id'],
				'caption'   => (string) ( $media['caption'] ?? '' ),
				'timestamp' => (string) ( $media['timestamp'] ?? '' ),
			);
		}
	}
	return array( 'items' => $items );
}

/** Validate all commands, including direct PHP callers. */
function ec_socials_campaign_execute( string $operation, array $input ): array|WP_Error {
	if ( ! ec_socials_campaign_can_manage( $input ) ) {
		return ec_socials_invalid_team_error();
	}
	$valid = rest_validate_value_from_schema( $input, ec_socials_campaign_schema( $operation ), 'input' );
	if ( is_wp_error( $valid ) ) {
		return new WP_Error( $valid->get_error_code(), $valid->get_error_message(), array( 'status' => 400 ) );
	}
	$type = $input['team_type'];
	$id   = $input['team_id'];
	if ( 'campaigns-list' === $operation ) {
		return ec_socials_list_campaigns( $type, $id );
	}
	if ( ! ec_socials_campaigns_supported( $operation ) ) {
		return ec_socials_campaigns_coming_soon();
	}
	$ref     = $input['account'];
	$account = ec_socials_parse_account_ref( $ref );
	if ( ! $account || $type !== $account['team_type'] || $id !== $account['team_id'] ) {
		return ec_socials_invalid_team_error();
	}
	$blog_id = ec_socials_campaign_blog_id();
	if ( 'campaigns-disable' === $operation ) {
		$blog_id = (int) ( $input['blog_id'] ?? $blog_id );
		$key     = $ref . ':' . $input['media_id'];
		if ( ! isset( ec_socials_team_campaigns( $type, $id )[ $blog_id ][ $key ] ) ) {
			return new WP_Error( 'ec_socials_campaign_not_found', __( 'This campaign was not found for the team.', 'extrachill-socials' ), array( 'status' => 404 ) );
		}
		return ec_socials_on_blog( $blog_id, static fn() => ec_socials_change_campaign( 'disable', $ref, array( 'media_id' => $input['media_id'] ) ) );
	}
	return ec_socials_on_blog(
		$blog_id,
		static function () use ( $operation, $input, $type, $id, $ref ) {
			if ( ! in_array( $ref, array_column( ec_socials_team_accounts( $type, $id ), 'account_ref' ), true ) ) {
				return ec_socials_invalid_team_error();
			}
			return 'recent-posts' === $operation ? ec_socials_recent_posts( $ref ) : ec_socials_save_campaign( $input );
		}
	);
}

/** Enable a post-specific reply; never accept recipients, reply modes or upstream defaults. */
function ec_socials_save_campaign( array $input ): array|WP_Error {
	$keywords = array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', $input['keywords'] ) ), static fn( $word ): bool => '' !== $word ) );
	$template = sanitize_textarea_field( $input['template'] );
	if ( ! $keywords || '' === $template || strpbrk( str_replace( array( '{url}', '{title}' ), '', $template ), '{}' ) !== false ) {
		return new WP_Error( 'ec_socials_invalid_message', __( 'Enter at least one keyword and a message. Only {url} and {title} are supported placeholders.', 'extrachill-socials' ), array( 'status' => 400 ) );
	}
	$mode = ec_socials_campaign_destination_mode( $input );
	if ( 'existing' !== $mode && ! ec_socials_valid_destination( trim( $input['destination_url'] ?? '' ) ) ) {
		return new WP_Error( 'ec_socials_invalid_destination', __( 'Enter a complete HTTP or HTTPS destination URL.', 'extrachill-socials' ), array( 'status' => 400 ) );
	}
	$ref   = $input['account'];
	$media = $input['media_id'];
	$quota = ec_socials_team_can_enable_campaign( $input['team_type'], $input['team_id'], $ref, $media );
	if ( is_wp_error( $quota ) ) {
		return $quota;
	}
	$posts = ec_socials_recent_posts( $ref );
	if ( is_wp_error( $posts ) ) {
		return $posts;
	}
	if ( ! in_array( $media, array_column( $posts['items'], 'id' ), true ) ) {
		return new WP_Error( 'ec_socials_invalid_media', __( 'Choose a recent post from this team account.', 'extrachill-socials' ), array( 'status' => 400 ) );
	}
	$payload = array(
		'media_id'     => $media,
		'keywords'     => $keywords,
		'template'     => $template,
		'title'        => sanitize_text_field( $input['title'] ?? '' ),
		'public_reply' => false,
	);
	// Avoid consuming a Short Link slot when upstream won't let the actor enable a campaign.
	$permission = ec_socials_account_ability( 'keyword-dm-enable' )?->check_permissions( array( 'account' => $ref ) + $payload );
	if ( true !== $permission ) {
		return is_wp_error( $permission ) ? $permission : ec_socials_invalid_team_error();
	}
	$url = ec_socials_campaign_destination( $input );
	return is_wp_error( $url ) ? $url : ec_socials_change_campaign( 'enable', $ref, $payload + array( 'destination_url' => $url ) );
}

/** Keep write responses shaped like the team index, without exposing upstream config. */
function ec_socials_change_campaign( string $action, string $account, array $input ): array|WP_Error {
	$result = ec_socials_call_instagram( 'keyword-dm-' . $action, $account, $input );
	return is_wp_error( $result ) ? $result : array(
		'account_ref' => $account,
		'media_id'    => $input['media_id'],
		'blog_id'     => get_current_blog_id(),
		'enabled'     => 'enable' === $action,
	);
}
