<?php
/**
 * Generic Link Page persistence and creation.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Return the generic Link Page defaults. */
function ec_link_page_defaults() {
	$defaults = array(
		'styles'   => array(
			'--link-page-background-color'              => '#121212',
			'--link-page-card-bg-color'                 => 'rgba(0, 0, 0, 0.4)',
			'--link-page-text-color'                    => '#e5e5e5',
			'--link-page-link-text-color'               => '#ffffff',
			'--link-page-icon-color'                    => '#e5e5e5',
			'--link-page-button-bg-color'               => '#0b5394',
			'--link-page-button-border-color'           => '#0b5394',
			'--link-page-button-hover-bg-color'         => '#53940b',
			'--link-page-button-hover-text-color'       => '#ffffff',
			'--link-page-muted-text-color'              => '#aaa',
			'--link-page-overlay-color'                 => 'rgba(0, 0, 0, 0.5)',
			'--link-page-input-bg'                      => '#181818',
			'--link-page-accent'                        => '#888',
			'--link-page-accent-hover'                  => '#222',
			'--link-page-background-type'               => 'color',
			'--link-page-background-gradient-start'     => '#0b5394',
			'--link-page-background-gradient-end'       => '#53940b',
			'--link-page-background-gradient-middle'    => '',
			'--link-page-background-gradient-direction' => 'to right',
			'--link-page-background-image-url'          => '',
			'--link-page-image-size'                    => 'cover',
			'--link-page-image-position'                => 'center center',
			'--link-page-image-blur'                    => '0px',
			'--link-page-image-brightness'              => '100%',
			'--link-page-image-repeat'                  => 'no-repeat',
			'overlay'                                   => '1',
			'--link-page-title-font-family'             => 'Loft Sans',
			'--link-page-title-font-size'               => '2.1em',
			'--link-page-body-font-family'              => 'Helvetica',
			'--link-page-button-fill'                   => 'solid',
			'--link-page-button-shadow'                 => 'none',
			'--link-page-button-radius'                 => '8px',
			'--link-page-button-finish'                 => 'flat',
			'--link-page-button-border-width'           => '0px',
			'--link-page-profile-img-size'              => '30%',
			'_link_page_profile_img_shape'              => 'circle',
		),
		'settings' => array(
			'link_expiration_enabled' => false,
			'redirect_enabled'        => false,
			'redirect_target_url'     => '',
			'youtube_embed_enabled'   => true,
			'meta_pixel_id'           => '',
			'google_tag_id'           => '',
			'google_tag_manager_id'   => '',
			'social_icons_position'   => 'above',
			'profile_image_shape'     => 'circle',
			'overlay_enabled'         => true,
			'background_image_id'     => '',
			'subscribe_display_mode'  => 'icon_modal',
			'subscribe_description'   => '',
		),
	);

	return apply_filters( 'ec_link_page_defaults', $defaults );
}

/** Return one defaults category. */
function ec_link_page_defaults_for( $category ) {
	$defaults = ec_link_page_defaults();
	return isset( $defaults[ $category ] ) && is_array( $defaults[ $category ] ) ? $defaults[ $category ] : array();
}

/** Return one default value. */
function ec_link_page_default( $category, $key, $fallback = null ) {
	$defaults = ec_link_page_defaults_for( $category );
	return array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $fallback;
}

/** Return the persistent ID counter meta keys. */
function ec_link_page_id_meta_keys() {
	return array(
		'section' => '_ec_link_page_next_section_id',
		'link'    => '_ec_link_page_next_link_id',
	);
}

/** Whether an element needs a persistent ID. */
function ec_link_page_needs_id_assignment( $id ) {
	return ! is_string( $id ) || '' === trim( $id ) || 1 === preg_match( '/^(?:new|temp|tmp)(?:[-_]|$)/i', $id );
}

/** Execute a complete mutation while holding the exact per-page advisory lock. */
function ec_with_link_page_lock_scope( $link_page_id, $callback, $scope_type = 'generic' ) {
	global $wpdb;
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ! is_callable( $callback ) ) {
		return new WP_Error( 'invalid_link_page_lock_scope', 'The Link Page lock scope is invalid.' );
	}
	$blog_id    = get_current_blog_id();
	$scope_type = in_array( $scope_type, array( 'generic', 'combined', 'separate' ), true ) ? $scope_type : 'generic';
	$scope      = $GLOBALS['ec_link_page_lock_scope'] ?? null;
	if ( is_array( $scope ) ) {
		if ( $scope['blog_id'] !== $blog_id || $scope['link_page_id'] !== $link_page_id ) {
			return new WP_Error( 'link_page_lock_scope_conflict', 'A different Link Page lock scope is already active.' );
		}
		if ( ( 'separate' === $scope['type'] ) !== ( 'separate' === $scope_type ) ) {
			return new WP_Error( 'link_page_lock_scope_conflict', 'A separate Link Page mutation cannot compose with the active save.' );
		}
		++$GLOBALS['ec_link_page_lock_scope']['depth'];
		try {
			return call_user_func( $callback );
		} catch ( Throwable $throwable ) {
			return new WP_Error( 'link_page_lock_scope_callback_failed', 'The Link Page lock scope callback failed.' );
		} finally {
			--$GLOBALS['ec_link_page_lock_scope']['depth'];
		}
	}
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return new WP_Error( 'link_page_id_lock_unsupported', 'Persistent Link Page IDs require advisory lock support.' );
	}
	$lock_name = 'ec_link_page_ids:' . $blog_id . ':' . $link_page_id;
	$acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks are the serialization primitive.
	if ( '1' !== (string) $acquired ) {
		return new WP_Error( 'link_page_id_lock_failed', 'The Link Page ID allocation lock could not be acquired.' );
	}
	$GLOBALS['ec_link_page_lock_scope'] = array(
		'blog_id'      => $blog_id,
		'link_page_id' => $link_page_id,
		'depth'        => 1,
		'type'         => $scope_type,
	);
	$result                             = null;
	try {
		$result = call_user_func( $callback );
	} catch ( Throwable $throwable ) {
		$result = new WP_Error( 'link_page_lock_scope_callback_failed', 'The Link Page lock scope callback failed.' );
	} finally {
		$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks must be explicitly released.
		unset( $GLOBALS['ec_link_page_lock_scope'] );
	}
	return '1' === (string) $released ? $result : new WP_Error( 'link_page_id_lock_release_failed', 'The Link Page advisory lock could not be released.' );
}

/** Compatibility alias for callers that allocate persistent element IDs. */
function ec_with_link_page_id_lock( $link_page_id, $callback ) {
	return ec_with_link_page_lock_scope( $link_page_id, $callback );
}

/** Allocate the next persistent element ID. */
function ec_link_page_next_element_id( $link_page_id, $type ) {
	$keys = ec_link_page_id_meta_keys();
	if ( ! isset( $keys[ $type ] ) ) {
		return new WP_Error( 'invalid_link_page_element_type', 'The Link Page element type is invalid.' );
	}
	$next   = max( 1, (int) get_post_meta( $link_page_id, $keys[ $type ], true ) + 1 );
	$stored = update_post_meta( $link_page_id, $keys[ $type ], $next );
	if ( false === $stored && (int) get_post_meta( $link_page_id, $keys[ $type ], true ) !== $next ) {
		return new WP_Error( 'link_page_id_counter_failed', 'The persistent Link Page ID counter could not be updated.' );
	}
	return (int) $link_page_id . '-' . $type . '-' . $next;
}

/** Advance a counter when a persisted ID is supplied. */
function ec_link_page_sync_element_counter( $link_page_id, $type, $id ) {
	$keys = ec_link_page_id_meta_keys();
	if ( ! isset( $keys[ $type ] ) || 1 !== preg_match( '/^' . preg_quote( (string) (int) $link_page_id, '/' ) . '-' . preg_quote( $type, '/' ) . '-(\d+)$/', (string) $id, $matches ) ) {
		return new WP_Error( 'invalid_link_page_element_id', 'The persistent Link Page element ID is invalid.' );
	}
	if ( (int) $matches[1] > (int) get_post_meta( $link_page_id, $keys[ $type ], true ) ) {
		$updated = update_post_meta( $link_page_id, $keys[ $type ], (int) $matches[1] );
		if ( false === $updated && (int) get_post_meta( $link_page_id, $keys[ $type ], true ) !== (int) $matches[1] ) {
			return new WP_Error( 'link_page_id_counter_failed', 'The persistent Link Page ID counter could not be synchronized.' );
		}
	}
	return true;
}

/** Sanitize sections and links while retaining stable IDs. */
function ec_sanitize_link_page_links( $links, $link_page_id = 0 ) {
	if ( ! is_array( $links ) ) {
		return new WP_Error( 'invalid_link_page_links', 'Link Page links must be an array.' );
	}
	if ( $link_page_id ) {
		return ec_with_link_page_lock_scope(
			$link_page_id,
			static function () use ( $links, $link_page_id ) {
				$stored = get_post_meta( $link_page_id, '_link_page_links', true );
				$stored = is_array( $stored ) ? $stored : array();
				return ec_sanitize_link_page_links_locked( $links, $link_page_id, ec_collect_link_page_element_ids( $stored ), ec_link_page_existing_sections( $stored ) );
			}
		);
	}
	return ec_sanitize_link_page_links_locked( $links, 0 );
}

/** Normalize stored links into a sections list, or an empty list for legacy flat storage. */
function ec_link_page_existing_sections( $stored ) {
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return array();
	}
	$flat = isset( $stored[0]['link_text'] ) && ! isset( $stored[0]['links'] );
	return $flat ? array() : $stored;
}

/** Collect existing element IDs and their exact persisted types. */
function ec_collect_link_page_element_ids( $links ) {
	$ids  = array();
	$flat = ! empty( $links ) && isset( $links[0]['link_text'] ) && ! isset( $links[0]['links'] );
	if ( $flat ) {
		foreach ( $links as $link ) {
			if ( ! empty( $link['id'] ) && is_string( $link['id'] ) ) {
				$ids[ $link['id'] ] = 'link';
			}
		}
		return $ids;
	}
	foreach ( $links as $section ) {
		if ( ! is_array( $section ) ) {
			continue;
		}
		if ( ! empty( $section['id'] ) && is_string( $section['id'] ) ) {
			$ids[ $section['id'] ] = 'section';
		}
		foreach ( $section['links'] ?? array() as $link ) {
			if ( ! empty( $link['id'] ) && is_string( $link['id'] ) ) {
				$ids[ $link['id'] ] = 'link';
			}
		}
	}
	return $ids;
}

/** Validate and allocate persistent IDs while the page lock is held. */
function ec_sanitize_link_page_links_locked( $links, $link_page_id, $existing_ids = array(), $existing_sections = array() ) {
	return ec_normalize_link_page_links( $links, $link_page_id, $existing_ids, $existing_sections );
}

/**
 * Resolve a link's expires_at value to the instant it names.
 *
 * A value without an offset is read in the site's time zone. Only a complete,
 * valid calendar date counts: relative or partial input ("now", "20:00") would
 * otherwise resolve against the current time and expire the link.
 *
 * @param mixed $value Stored or submitted expires_at value.
 * @return DateTimeImmutable|null Instant, or null when there is no usable date.
 */
function ec_link_page_expiration_datetime( $value ) {
	if ( ! is_string( $value ) || '' === trim( $value ) ) {
		return null;
	}
	$parts = date_parse( $value );
	if ( $parts['error_count'] || $parts['warning_count'] || isset( $parts['relative'] ) || false === $parts['year'] || false === $parts['month'] || false === $parts['day'] ) {
		return null;
	}
	try {
		return new DateTimeImmutable( $value, wp_timezone() );
	} catch ( Exception $exception ) {
		return null;
	}
}

/** Give an expires_at value an explicit offset; unparseable text is returned unchanged. */
function ec_normalize_link_page_expiration( $value ) {
	$expires = ec_link_page_expiration_datetime( $value );
	return $expires ? $expires->format( DATE_ATOM ) : (string) $value;
}

/** Give every expires_at in stored links (sectioned or legacy flat) an explicit offset. */
function ec_normalize_link_page_link_expirations( $links ) {
	foreach ( $links as &$item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		if ( isset( $item['links'] ) && is_array( $item['links'] ) ) {
			$item['links'] = ec_normalize_link_page_link_expirations( $item['links'] );
		} elseif ( ! empty( $item['expires_at'] ) && is_string( $item['expires_at'] ) ) {
			$item['expires_at'] = ec_normalize_link_page_expiration( $item['expires_at'] );
		}
	}
	unset( $item );
	return $links;
}

/** Normalize draft links without allocating IDs when no page ID is supplied. */
function ec_normalize_link_page_links( $links, $link_page_id, $existing_ids, $existing_sections, $preview = false ) {
	$legacy_flat = ! empty( $links ) && isset( $links[0]['link_text'] ) && ! isset( $links[0]['links'] );
	if ( $legacy_flat ) {
		$links = array(
			array(
				'id'            => $link_page_id ? $link_page_id . '-section-1' : '',
				'section_title' => '',
				'links'         => $links,
			),
		);
	}
	$existing_sections_by_id = array();
	foreach ( is_array( $existing_sections ) ? $existing_sections : array() as $existing_section ) {
		if ( is_array( $existing_section ) && ! empty( $existing_section['id'] ) && is_string( $existing_section['id'] ) ) {
			$existing_sections_by_id[ $existing_section['id'] ] = $existing_section;
		}
	}
	$sanitized = array();
	$seen      = array();
	foreach ( $links as $section ) {
		if ( ! is_array( $section ) ) {
			return new WP_Error( 'invalid_link_page_links', 'A Link Page section is malformed.' );
		}
		$section_id = isset( $section['id'] ) ? sanitize_text_field( (string) $section['id'] ) : '';
		if ( $link_page_id && ec_link_page_needs_id_assignment( $section_id ) ) {
			$section_id = ec_link_page_next_element_id( $link_page_id, 'section' );
			if ( is_wp_error( $section_id ) ) {
				return $section_id;
			}
		} elseif ( $link_page_id && 1 === preg_match( '/^' . preg_quote( (string) $link_page_id, '/' ) . '-section-[1-9]\d*$/', $section_id ) ) {
			$synced = ec_link_page_sync_element_counter( $link_page_id, 'section', $section_id );
			if ( is_wp_error( $synced ) ) {
				return $synced;
			}
		} elseif ( $link_page_id && ( ! isset( $existing_ids[ $section_id ] ) || 'section' !== $existing_ids[ $section_id ] ) ) {
			return new WP_Error( 'invalid_link_page_element_id', 'A Link Page section ID does not belong to this page.' );
		}
		if ( '' !== $section_id && isset( $seen[ $section_id ] ) ) {
			return new WP_Error( 'duplicate_link_page_element_id', 'Link Page element IDs must be unique.' );
		}
		$seen[ $section_id ] = true;

		/*
		 * Absent type = manual (back-compat): every existing all-manual
		 * page keeps its exact historical section shape. The only other
		 * type is `feed`, whose items are read from its sources at render
		 * time and are never stored as links.
		 */
		$type = isset( $section['type'] ) && is_string( $section['type'] ) ? sanitize_key( $section['type'] ) : '';
		if ( '' === $type ) {
			$type = 'manual';
		}
		if ( ! in_array( $type, array( 'manual', 'feed' ), true ) ) {
			return new WP_Error( 'invalid_link_page_section_type', 'A Link Page section type is invalid.' );
		}

		$existing_section = $existing_sections_by_id[ $section_id ] ?? null;
		$incoming_links   = isset( $section['links'] ) && is_array( $section['links'] ) ? $section['links'] : array();

		$clean = array(
			'id'            => $section_id,
			'section_title' => isset( $section['section_title'] ) ? sanitize_text_field( wp_unslash( (string) $section['section_title'] ) ) : '',
			'links'         => array(),
		);

		if ( 'feed' === $type ) {
			$source_config = is_array( $existing_section['source_config'] ?? null ) ? $existing_section['source_config'] : array();
			if ( ! $preview && array_key_exists( 'source_config', $section ) && ( $existing_section['source_config'] ?? null ) !== $section['source_config'] ) {
				$source_config = ec_sanitize_link_page_feed_config( $section['source_config'] );
				if ( is_wp_error( $source_config ) ) {
					return $source_config;
				}
			}
			$clean['type']          = $type;
			$clean['source_config'] = $source_config;
			if ( ! empty( $incoming_links ) ) {
				return new WP_Error( 'link_page_feed_section_links_readonly', 'A feed section lists items from its sources; it cannot hold typed links.' );
			}
		} else {
			if ( isset( $section['type'] ) ) {
				$clean['type'] = 'manual';
			}
			foreach ( $incoming_links as $link ) {
				if ( ! is_array( $link ) ) {
					return new WP_Error( 'invalid_link_page_links', 'A Link Page link is malformed.' );
				}
				$link_id = isset( $link['id'] ) ? sanitize_text_field( (string) $link['id'] ) : '';
				if ( $link_page_id && ec_link_page_needs_id_assignment( $link_id ) ) {
					$link_id = ec_link_page_next_element_id( $link_page_id, 'link' );
					if ( is_wp_error( $link_id ) ) {
						return $link_id;
					}
				} elseif ( $link_page_id && 1 === preg_match( '/^' . preg_quote( (string) $link_page_id, '/' ) . '-link-[1-9]\d*$/', $link_id ) ) {
					$synced = ec_link_page_sync_element_counter( $link_page_id, 'link', $link_id );
					if ( is_wp_error( $synced ) ) {
						return $synced;
					}
				} elseif ( $link_page_id && ( ! isset( $existing_ids[ $link_id ] ) || 'link' !== $existing_ids[ $link_id ] ) ) {
					return new WP_Error( 'invalid_link_page_element_id', 'A Link Page link ID does not belong to this page.' );
				}
				if ( '' !== $link_id && isset( $seen[ $link_id ] ) ) {
					return new WP_Error( 'duplicate_link_page_element_id', 'Link Page element IDs must be unique.' );
				}
				$seen[ $link_id ] = true;
				$item             = array(
					'id'        => $link_id,
					'link_text' => isset( $link['link_text'] ) ? sanitize_text_field( wp_unslash( (string) $link['link_text'] ) ) : '',
					'link_url'  => isset( $link['link_url'] ) ? esc_url_raw( wp_unslash( (string) $link['link_url'] ) ) : '',
				);
				if ( array_key_exists( 'featured', $link ) ) {
					$item['featured'] = filter_var( $link['featured'], FILTER_VALIDATE_BOOLEAN );
				}
				if ( isset( $link['thumbnail_url'] ) ) {
					$item['thumbnail_url'] = ec_link_page_thumbnail_url( $link['thumbnail_url'] );
				}
				if ( ! empty( $link['expires_at'] ) ) {
					$item['expires_at'] = ec_normalize_link_page_expiration( sanitize_text_field( wp_unslash( (string) $link['expires_at'] ) ) );
				}
				$clean['links'][] = $item;
			}
		}
		$sanitized[] = $clean;
	}
	$featured_seen = false;
	foreach ( $sanitized as &$section ) {
		foreach ( $section['links'] as &$item ) {
			if ( ! empty( $item['featured'] ) ) {
				$item['featured'] = ! $featured_seen;
				$featured_seen    = true;
			}
		}
		unset( $item );
	}
	unset( $section );
	return $legacy_flat ? $sanitized[0]['links'] : $sanitized;
}

/** Build gradient color stops, preserving the historical two-stop output. */
function ec_link_page_gradient_colors( $vars ) {
	$colors = array( $vars['--link-page-background-gradient-start'] ?? '#0b5394' );
	if ( ! empty( $vars['--link-page-background-gradient-middle'] ) ) {
		$colors[] = $vars['--link-page-background-gradient-middle'];
	}
	$colors[] = $vars['--link-page-background-gradient-end'] ?? '#53940b';
	return implode( ', ', $colors );
}

/** Only absolute HTTP(S) URLs may be used as link thumbnails. */
function ec_link_page_thumbnail_url( $url ) {
	if ( ! is_string( $url ) || ! preg_match( '#^https?://#i', trim( $url ) ) ) {
		return '';
	}
	return esc_url_raw( wp_unslash( trim( $url ) ), array( 'http', 'https' ) );
}

/** Sanitize supported CSS custom properties. */
function ec_sanitize_link_page_css_vars( $vars, $existing_vars = array() ) {
	if ( ! is_array( $vars ) ) {
		return new WP_Error( 'invalid_link_page_css_vars', 'Link Page styles must be an array.' );
	}
	$colors    = array( '--link-page-background-color', '--link-page-card-bg-color', '--link-page-text-color', '--link-page-link-text-color', '--link-page-icon-color', '--link-page-button-bg-color', '--link-page-button-border-color', '--link-page-button-hover-bg-color', '--link-page-button-hover-text-color', '--link-page-muted-text-color', '--link-page-overlay-color', '--link-page-input-bg', '--link-page-accent', '--link-page-accent-hover', '--link-page-background-gradient-start', '--link-page-background-gradient-end', '--link-page-background-gradient-middle' );
	$enums     = array(
		'--link-page-button-finish'                 => array( 'flat', 'gloss' ),
		'--link-page-button-fill'                   => array( 'solid', 'gradient' ),
		'--link-page-button-shadow'                 => array( 'none', 'soft', 'glow' ),
		'--link-page-background-type'               => array( 'color', 'gradient', 'image' ),
		'--link-page-background-gradient-direction' => array( 'to right', 'to bottom', '135deg' ),
		'--link-page-image-size'                    => array( 'cover', 'contain', 'auto' ),
		'--link-page-image-repeat'                  => array( 'no-repeat', 'repeat', 'repeat-x', 'repeat-y' ),
		'_link_page_profile_img_shape'              => array( 'circle', 'square', 'rectangle' ),
		'--link-page-profile-img-shape'             => array( 'circle', 'square', 'rectangle' ),
		'overlay'                                   => array( '0', '1' ),
	);
	$sanitized = array();
	foreach ( $vars as $key => $value ) {
		if ( ! is_string( $key ) || ! is_scalar( $value ) ) {
			return new WP_Error( 'invalid_link_page_css_var', 'A Link Page style is malformed.' );
		}
		$value = trim( (string) $value );
		if ( array_key_exists( $key, $existing_vars ) && (string) $existing_vars[ $key ] === (string) $value ) {
			$sanitized[ $key ] = $existing_vars[ $key ];
			continue;
		}
		if ( preg_match( '/[;{}\x00-\x1F]|\/\*|\*\/|url\s*\(|@import/i', $value ) ) {
			return new WP_Error( 'invalid_link_page_css_value', 'A Link Page style contains unsafe CSS.' );
		}
		if ( '--link-page-background-gradient-middle' === $key && '' === $value ) {
			$sanitized[ $key ] = '';
		} elseif ( '--link-page-background-gradient-direction' === $key && preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)deg$/', $value ) && (float) $value <= 360 ) {
			$sanitized[ $key ] = $value;
		} elseif ( in_array( $key, $colors, true ) ) {
			/* CSS backgrounds use transparent for the editor's "none" option. */
			if ( '--link-page-card-bg-color' === $key && in_array( strtolower( $value ), array( 'none', 'transparent' ), true ) ) {
				$sanitized[ $key ] = 'transparent';
				continue;
			}
			if ( '--link-page-card-bg-color' === $key && preg_match( '/^rgba?\(/i', $value ) ) {
				/* Require valid channels and an alpha between zero and one. */
				$channel = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[0-9]{1,2})';
				$rgb     = $channel . '\s*,\s*' . $channel . '\s*,\s*' . $channel;
				if ( ! preg_match( '/^(?:rgb\(\s*' . $rgb . '\s*\)|rgba\(\s*' . $rgb . '\s*,\s*(?:0|1|0?\.\d+|1\.0+)\s*\))$/i', $value ) ) {
					return new WP_Error( 'invalid_link_page_css_value', 'A Link Page color is invalid.' );
				}
				$sanitized[ $key ] = $value;
				continue;
			}
			$hex = sanitize_hex_color( $value );
			if ( $hex ) {
				$sanitized[ $key ] = $hex;
			} elseif ( 1 === preg_match( '/^rgba?\(\s*(?:\d{1,3}\s*,\s*){2}\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/', $value ) ) {
				$sanitized[ $key ] = $value;
			} else {
				return new WP_Error( 'invalid_link_page_css_value', 'A Link Page color is invalid.' );
			}
		} elseif ( isset( $enums[ $key ] ) && in_array( $value, $enums[ $key ], true ) ) {
			$sanitized[ $key ] = $value;
		} elseif ( in_array( $key, array( '--link-page-title-font-size', '--link-page-button-radius', '--link-page-button-border-width' ), true ) && preg_match( '/^(?:0|\d+(?:\.\d+)?)(?:px|em|rem)$/', $value ) ) {
			$sanitized[ $key ] = $value;
		} elseif ( '--link-page-profile-img-size' === $key && preg_match( '/^(?:100|[1-9]?\d)%$/', $value ) ) {
			$sanitized[ $key ] = $value;
		} elseif ( in_array( $key, array( '--link-page-title-font-family', '--link-page-body-font-family' ), true ) && preg_match( '/^[a-z0-9 ,\'"-]+$/i', $value ) ) {
			$sanitized[ $key ] = $value;
		} elseif ( '--link-page-image-blur' === $key && preg_match( '/^(?:\d+(?:\.\d+)?)px$/', $value ) && (float) $value <= 20 ) {
			$sanitized[ $key ] = $value;
		} elseif ( '--link-page-image-brightness' === $key && preg_match( '/^\d+(?:\.\d+)?%$/', $value ) && (float) $value >= 50 && (float) $value <= 150 ) {
			$sanitized[ $key ] = $value;
		} elseif ( '--link-page-image-position' === $key && ( preg_match( '/^(?:left|center|right)(?:\s+(?:top|center|bottom))?$/', $value ) || preg_match( '/^(?:100(?:\.0+)?|\d{1,2}(?:\.\d+)?)%\s+(?:100(?:\.0+)?|\d{1,2}(?:\.\d+)?)%$/', $value ) ) ) {
			$sanitized[ $key ] = $value;
		} elseif ( '--link-page-background-image-url' === $key && '' === $value ) {
			$sanitized[ $key ] = '';
		} else {
			return new WP_Error( 'unsupported_link_page_css_var', 'A Link Page style property or value is unsupported.' );
		}
	}
	return $sanitized;
}

/**
 * Validate an ad tracking (pixel) ID.
 *
 * Pixel IDs are numeric. Current IDs are 15 or 16 digits; older pixels still in
 * use on stored Link Pages have 13, so 13 to 16 digits are accepted. An empty
 * value is valid and disables tracking.
 *
 * @param mixed $id Candidate ID.
 * @return true|WP_Error
 */
function ec_validate_link_page_ad_tracking_id( $id ) {
	if ( '' === $id ) {
		return true;
	}
	if ( is_string( $id ) && preg_match( '/^[0-9]{13,16}$/D', $id ) ) {
		return true;
	}
	return new WP_Error( 'invalid_link_page_ad_tracking_id', 'The ad tracking ID must be 13 to 16 digits with no letters, spaces, or symbols.', array( 'field' => 'meta_pixel_id' ) );
}

/**
 * Validate an analytics tag ID.
 *
 * Accepts the tag formats the standard gtag.js snippet loads: G- (analytics
 * measurement), AW- (ads conversion), GT- (combined tag), and DC- (floodlight),
 * followed by uppercase letters and digits. An empty value is valid and
 * disables tracking.
 *
 * @param mixed $id Candidate ID.
 * @return true|WP_Error
 */
function ec_validate_link_page_analytics_tag_id( $id ) {
	if ( '' === $id ) {
		return true;
	}
	if ( is_string( $id ) && preg_match( '/^(?:G|AW|GT|DC)-[A-Z0-9]{4,20}$/D', $id ) ) {
		return true;
	}
	return new WP_Error( 'invalid_link_page_analytics_tag_id', 'The analytics tag ID must start with G-, AW-, GT-, or DC- followed by uppercase letters and digits, for example G-ABC123XYZ.', array( 'field' => 'google_tag_id' ) );
}

/** Sanitize generic settings into save keys. */
function ec_sanitize_link_page_settings( $settings ) {
	if ( ! is_array( $settings ) ) {
		return new WP_Error( 'invalid_link_page_settings', 'Link Page settings must be an array.' );
	}
	$sanitized = array();
	foreach ( array( 'link_expiration_enabled', 'redirect_enabled', 'youtube_embed_enabled' ) as $field ) {
		if ( array_key_exists( $field, $settings ) ) {
			$sanitized[ $field ] = $settings[ $field ] ? '1' : '0';
		}
	}
	foreach ( array( 'redirect_target_url', 'meta_pixel_id', 'google_tag_id', 'google_tag_manager_id', 'social_icons_position', 'profile_image_shape' ) as $field ) {
		if ( array_key_exists( $field, $settings ) ) {
			$value = wp_unslash( (string) $settings[ $field ] );
			if ( 'redirect_target_url' === $field ) {
				$url = esc_url_raw( $value, array( 'http', 'https' ) );
				if ( '' !== $value && ( ! $url || ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) ) {
					return new WP_Error( 'invalid_link_page_redirect_url', 'The Link Page redirect target must use HTTP or HTTPS.' );
				}
				$sanitized[ $field ] = $url;
			} elseif ( 'meta_pixel_id' === $field || 'google_tag_id' === $field ) {
				$id    = trim( sanitize_text_field( $value ) );
				$valid = 'meta_pixel_id' === $field ? ec_validate_link_page_ad_tracking_id( $id ) : ec_validate_link_page_analytics_tag_id( $id );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				$sanitized[ $field ] = $id;
			} else {
				$sanitized[ $field ] = sanitize_text_field( $value );
			}
		}
	}
	return $sanitized;
}

/** Return the restore point companion meta keys. */
function ec_link_page_previous_links_meta_keys() {
	return array(
		'links'     => '_link_page_links_previous',
		'stored_at' => '_link_page_links_previous_stored_at',
	);
}

/** Count links in either the sectioned or legacy flat storage shape. */
function ec_link_page_links_count( $links ) {
	if ( ! is_array( $links ) || empty( $links ) ) {
		return 0;
	}
	if ( isset( $links[0]['link_text'] ) && ! isset( $links[0]['links'] ) ) {
		return count( $links );
	}
	$count = 0;
	foreach ( $links as $section ) {
		if ( is_array( $section ) && isset( $section['links'] ) && is_array( $section['links'] ) ) {
			$count += count( $section['links'] );
		}
	}
	return $count;
}

/**
 * Count links only inside `manual` sections (absent type = manual).
 *
 * Feed sections hold no typed links, so the silent-empty guard only ever
 * protects the owner's hand-typed manual links (extrachill-link-pages#37).
 */
function ec_link_page_manual_links_count( $links ) {
	if ( ! is_array( $links ) || empty( $links ) ) {
		return 0;
	}
	if ( isset( $links[0]['link_text'] ) && ! isset( $links[0]['links'] ) ) {
		return count( $links );
	}
	$count = 0;
	foreach ( $links as $section ) {
		if ( ! is_array( $section ) || ! isset( $section['links'] ) || ! is_array( $section['links'] ) ) {
			continue;
		}
		$type = isset( $section['type'] ) && '' !== $section['type'] ? (string) $section['type'] : 'manual';
		if ( 'manual' !== $type ) {
			continue;
		}
		$count += count( $section['links'] );
	}
	return $count;
}

/** Return the current UTC timestamp recorded with each restore point. */
function ec_link_page_restore_point_timestamp() {
	return current_datetime()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

/** Refuse a save that would take a populated page to zero links without explicit intent. */
function ec_refuse_link_page_silent_empty( $stored_links, $incoming_links, $allow_empty ) {
	if ( ! ec_link_page_manual_links_count( $stored_links ) || ec_link_page_manual_links_count( $incoming_links ) || true === $allow_empty ) {
		return true;
	}
	return new WP_Error( 'link_page_refuses_silent_empty', 'Refusing to empty a populated Link Page without explicit intent.', array( 'allow_empty' => true ) );
}

/** Stash exactly one restore point before an overwrite of populated links. */
function ec_write_link_page_restore_point( $link_page_id, $stored_links ) {
	$keys = ec_link_page_previous_links_meta_keys();
	if ( ! ec_write_link_page_meta( $link_page_id, $keys['links'], $stored_links ) || ! ec_write_link_page_meta( $link_page_id, $keys['stored_at'], ec_link_page_restore_point_timestamp() ) ) {
		return new WP_Error( 'link_page_restore_point_failed', 'The Link Page restore point could not be written, so the overwrite was refused.' );
	}
	return true;
}

/** Return the stored restore point for a Link Page, or null when none exists. */
function ec_get_link_page_previous_links( $link_page_id ) {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id ) {
				return ec_get_link_page_previous_links( $link_page_id );
			}
		);
	}
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ec_link_page_post_type() !== get_post_type( $link_page_id ) ) {
		return new WP_Error( 'invalid_link_page', 'Invalid Link Page ID.' );
	}
	if ( ! metadata_exists( 'post', $link_page_id, '_link_page_links_previous' ) ) {
		return null;
	}
	$keys = ec_link_page_previous_links_meta_keys();
	return array(
		'links'     => get_post_meta( $link_page_id, $keys['links'], true ),
		'stored_at' => (string) get_post_meta( $link_page_id, $keys['stored_at'], true ),
	);
}

/** These second segments belong to private owner tools, not tabs. */
function ec_is_link_page_tool( $segment ) {
	return in_array( $segment, array( 'edit', 'analytics' ), true );
}

/** Return groups from the same post-meta store as the page's sections. */
function ec_read_link_page_tabs( $link_page_id ) {
	$read = static fn() => get_post_meta( $link_page_id, '_link_page_tabs', true );
	$tabs = get_current_blog_id() === ec_get_link_page_storage_blog_id() ? $read() : ec_with_link_page_storage_blog( $read );
	return is_array( $tabs ) ? array_values( array_filter( $tabs, static fn( $tab ) => ! ec_is_link_page_tool( $tab['slug'] ?? '' ) ) ) : array();
}

/** Resolve the landing tab without changing navigation order or section ownership. */
function ec_link_page_default_tab( $link_page_id, array $tabs ) {
	if ( ! $tabs ) {
		return null;
	}
	$read = static fn() => get_post_meta( $link_page_id, '_link_page_default_tab_id', true );
	$id   = get_current_blog_id() === ec_get_link_page_storage_blog_id() ? $read() : ec_with_link_page_storage_blog( $read );
	foreach ( $tabs as $tab ) {
		if ( ( $tab['id'] ?? null ) === $id ) {
			return $tab;
		}
	}
	return $tabs[0];
}

/** Read owner-neutral persisted data without writing defaults. */
function ec_read_link_page_persistence( $link_page_id, $overrides = array() ) {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id, $overrides ) {
				return ec_read_link_page_persistence( $link_page_id, $overrides );
			}
		);
	}
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ec_link_page_post_type() !== get_post_type( $link_page_id ) ) {
		return new WP_Error( 'invalid_link_page', 'Invalid Link Page ID.' );
	}
	$styles        = get_post_meta( $link_page_id, '_link_page_custom_css_vars', true );
	$links         = get_post_meta( $link_page_id, '_link_page_links', true );
	$links         = is_array( $links ) ? ec_normalize_link_page_link_expirations( $links ) : $links;
	$defaults      = ec_link_page_defaults_for( 'styles' );
	$stored_styles = is_array( $styles ) ? $styles : array();
	$styles        = array_merge( $defaults, $stored_styles );
	// Resolve legacy derived colors only when no independent value was saved.
	if ( ! isset( $stored_styles['--link-page-button-hover-text-color'] ) ) {
		$styles['--link-page-button-hover-text-color'] = $styles['--link-page-link-text-color'];
	}
	if ( ! isset( $stored_styles['--link-page-icon-color'] ) ) {
		$styles['--link-page-icon-color'] = $styles['--link-page-text-color'];
	}
	$settings = ec_link_page_defaults_for( 'settings' );
	$map      = array(
		'link_expiration_enabled' => '_link_expiration_enabled',
		'redirect_enabled'        => '_link_page_redirect_enabled',
		'redirect_target_url'     => '_link_page_redirect_target_url',
		'youtube_embed_enabled'   => '_enable_youtube_inline_embed',
		'meta_pixel_id'           => '_link_page_meta_pixel_id',
		'google_tag_id'           => '_link_page_google_tag_id',
		'google_tag_manager_id'   => '_link_page_google_tag_manager_id',
		'social_icons_position'   => '_link_page_social_icons_position',
		'profile_image_shape'     => '_link_page_profile_img_shape',
		'background_image_id'     => '_link_page_background_image_id',
		'subscribe_display_mode'  => '_link_page_subscribe_display_mode',
		'subscribe_description'   => '_link_page_subscribe_description',
	);
	foreach ( $map as $key => $meta_key ) {
		if ( metadata_exists( 'post', $link_page_id, $meta_key ) ) {
			$value            = get_post_meta( $link_page_id, $meta_key, true );
			$settings[ $key ] = in_array( $key, array( 'link_expiration_enabled', 'redirect_enabled' ), true ) ? '1' === $value : $value;
			if ( 'youtube_embed_enabled' === $key ) {
				$settings[ $key ] = '0' !== $value;
			}
		}
	}
	// Compatibility style aliases are projections, not independent settings.
	$styles['_link_page_profile_img_shape']     = $settings['profile_image_shape'];
	$styles['--link-page-profile-img-shape']    = $settings['profile_image_shape'];
	$styles['--link-page-background-image-url'] = ! empty( $settings['background_image_id'] ) ? (string) wp_get_attachment_url( absint( $settings['background_image_id'] ) ) : '';
	$settings['overlay_enabled']                = '1' === (string) ( $styles['overlay'] ?? '1' );
	if ( ! in_array( $settings['subscribe_display_mode'], array( 'icon_modal', 'inline_form', 'disabled' ), true ) ) {
		$settings['subscribe_display_mode'] = 'icon_modal';
	}
	$settings['subscribe_description'] = (string) $settings['subscribe_description'];

	// The page's own post_title is the default when no explicit title is set.
	$display_title_raw = (string) get_post_meta( $link_page_id, '_link_page_display_title', true );
	$profile_image_id  = absint( get_post_meta( $link_page_id, '_link_page_profile_image_id', true ) );
	$social_links_raw  = get_post_meta( $link_page_id, '_link_page_social_links', true );
	$post_title        = get_post_field( 'post_title', $link_page_id );
	$display_title     = '' !== trim( $display_title_raw ) ? $display_title_raw : ( is_scalar( $post_title ) ? (string) $post_title : '' );

	$data = array(
		'link_page_id'           => $link_page_id,
		'css_vars'               => $styles,
		'links'                  => is_array( $links ) ? $links : array(),
		'link_sections'          => isset( $links[0]['links'] ) || empty( $links ) ? ( is_array( $links ) ? $links : array() ) : array(
			array(
				'section_title' => '',
				'links'         => $links,
			),
		),
		'bio'                    => (string) get_post_meta( $link_page_id, '_link_page_bio_text', true ),
		'display_title'          => $display_title,
		'display_title_is_owned' => '' !== trim( $display_title ),
		'profile_image_is_owned' => (bool) get_post_meta( $link_page_id, '_link_page_profile_image_is_owned', true ),
		'profile_image_id'       => $profile_image_id,
		'profile_image_url'      => $profile_image_id ? (string) wp_get_attachment_url( $profile_image_id ) : '',
		'social_links'           => is_array( $social_links_raw ) ? $social_links_raw : array(),
		'schema_entity'          => array(
			'type' => (string) get_post_meta( $link_page_id, '_link_page_schema_entity_type', true ),
			'url'  => (string) get_post_meta( $link_page_id, '_link_page_schema_entity_url', true ),
		),
		'settings'               => $settings,
		'previous_links'         => ec_get_link_page_previous_links( $link_page_id ),
		'default_tab_id'         => ec_link_page_default_tab( $link_page_id, ec_read_link_page_tabs( $link_page_id ) )['id'] ?? null,
		'background_image_id'    => absint( $settings['background_image_id'] ),
		'background_image_url'   => $styles['--link-page-background-image-url'],
	);
	return array_replace_recursive( $data, is_array( $overrides ) ? $overrides : array() );
}

/** Snapshot one metadata key for compensation. */
function ec_snapshot_link_page_meta( $link_page_id, $meta_key ) {
	return array(
		'exists' => metadata_exists( 'post', $link_page_id, $meta_key ),
		'value'  => get_post_meta( $link_page_id, $meta_key, true ),
	);
}

/**
 * Compare a stored meta value with an intended one the way WordPress stores it.
 *
 * Post meta round-trips scalars as strings (an int 42 reads back as "42"),
 * while arrays keep their inner types through serialization. A strict
 * comparison against the PHP value would report every integer write as
 * failed and roll it back.
 *
 * @param mixed $stored   Value read back from post meta.
 * @param mixed $intended Value that was written.
 * @return bool
 */
function ec_link_page_meta_value_matches( $stored, $intended ) {
	if ( is_scalar( $intended ) && is_scalar( $stored ) ) {
		if ( is_bool( $intended ) ) {
			return ( $intended ? '1' : '' ) === (string) $stored;
		}
		return (string) $intended === (string) $stored;
	}
	return $stored === $intended;
}

/** Write or delete one metadata key and verify its final state. */
function ec_write_link_page_meta( $link_page_id, $meta_key, $value, $delete = false ) {
	if ( $delete ) {
		if ( ! metadata_exists( 'post', $link_page_id, $meta_key ) ) {
			return true;
		}
		$result = delete_post_meta( $link_page_id, $meta_key );
		// PHPStan reuses the pre-delete metadata_exists() result, but delete_post_meta() changes it.
		return false !== $result && ! metadata_exists( 'post', $link_page_id, $meta_key ); // @phpstan-ignore booleanNot.alwaysFalse, booleanAnd.alwaysFalse
	}
	$current_exists = metadata_exists( 'post', $link_page_id, $meta_key );
	$current        = $current_exists ? get_post_meta( $link_page_id, $meta_key, true ) : null;
	if ( $current_exists && ec_link_page_meta_value_matches( $current, $value ) ) {
		return true;
	}
	$result = update_post_meta( $link_page_id, $meta_key, $value );
	return false !== $result && metadata_exists( 'post', $link_page_id, $meta_key ) && ec_link_page_meta_value_matches( get_post_meta( $link_page_id, $meta_key, true ), $value );
}

/** Restore and verify metadata snapshots after a failed mutation. */
function ec_restore_link_page_meta_snapshots( $link_page_id, $snapshots ) {
	$restored = true;
	foreach ( $snapshots as $meta_key => $snapshot ) {
		$success  = ec_write_link_page_meta( $link_page_id, $meta_key, $snapshot['value'], ! $snapshot['exists'] );
		$restored = $success && $restored;
	}
	return $restored;
}

/** Return a primary save error unless compensation itself failed. */
function ec_compensate_link_page_save_error( $link_page_id, $snapshots, $error ) {
	if ( ec_restore_link_page_meta_snapshots( $link_page_id, $snapshots ) ) {
		return $error;
	}
	return new WP_Error( 'link_page_save_compensation_failed', 'The failed Link Page save could not be compensated.', array( 'cause' => $error->get_error_code() ) );
}

/** Request the trusted Extra Chill Cache internal post purge contract once. */
function ec_purge_link_page_after_mutation( $link_page_id ) {
	do_action( 'extrachill_cache_purge_post', absint( $link_page_id ) );
}

/** Persist only generic Link Page fields. */
function ec_save_link_page_persistence( $link_page_id, $save_data ) {
	return ec_save_link_page_persistence_composed( $link_page_id, $save_data, '__return_true' );
}

/** Persist generic fields and finalize owner state under one exact page lock. */
function ec_save_link_page_persistence_composed( $link_page_id, $save_data, $finalizer ) {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id, $save_data, $finalizer ) {
				return ec_save_link_page_persistence_composed( $link_page_id, $save_data, $finalizer );
			}
		);
	}
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ec_link_page_post_type() !== get_post_type( $link_page_id ) || ! is_array( $save_data ) ) {
		return new WP_Error( 'invalid_link_page', 'Invalid Link Page save request.' );
	}
	if ( ! is_callable( $finalizer ) ) {
		return new WP_Error( 'invalid_link_page_mutation_finalizer', 'The Link Page mutation finalizer is invalid.' );
	}
	return ec_with_link_page_lock_scope(
		$link_page_id,
		static function () use ( $link_page_id, $save_data, $finalizer ) {
			return ec_save_link_page_persistence_composed_locked( $link_page_id, $save_data, $finalizer );
		}
	);
}

/** Persist generic fields while the exact per-page advisory lock is held. */
function ec_save_link_page_persistence_locked( $link_page_id, $save_data ) {
	return ec_save_link_page_persistence_composed_locked( $link_page_id, $save_data, '__return_true' );
}

/** Persist and finalize a composed save while the exact page lock is held. */
function ec_save_link_page_persistence_composed_locked( $link_page_id, $save_data, $finalizer ) {
	$meta_keys    = array(
		'links'                   => '_link_page_links',
		'tabs'                    => '_link_page_tabs',
		'default_tab_id'          => '_link_page_default_tab_id',
		'css_vars'                => '_link_page_custom_css_vars',
		'bio'                     => '_link_page_bio_text',
		'display_title'           => '_link_page_display_title',
		'profile_image_id'        => '_link_page_profile_image_id',
		'social_links'            => '_link_page_social_links',
		'link_expiration_enabled' => '_link_expiration_enabled',
		'redirect_enabled'        => '_link_page_redirect_enabled',
		'redirect_target_url'     => '_link_page_redirect_target_url',
		'youtube_embed_enabled'   => '_enable_youtube_inline_embed',
		'meta_pixel_id'           => '_link_page_meta_pixel_id',
		'google_tag_id'           => '_link_page_google_tag_id',
		'google_tag_manager_id'   => '_link_page_google_tag_manager_id',
		'social_icons_position'   => '_link_page_social_icons_position',
		'profile_image_shape'     => '_link_page_profile_img_shape',
		'background_image_id'     => '_link_page_background_image_id',
		'schema_entity_type'      => '_link_page_schema_entity_type',
		'schema_entity_url'       => '_link_page_schema_entity_url',
	);
	$edit_feeds   = ! empty( $save_data['edit_feeds'] );
	$save_tabs    = array_key_exists( 'tabs', $save_data );
	$save_default = array_key_exists( 'default_tab_id', $save_data );
	// Tabs and arbitrary feeds are layout authoring (the tabs rollout). Turning a
	// one-switch platform section on or off is free for every owner.
	$tabs_available = ec_link_page_tabs_available();
	if ( ( $save_tabs || $save_default ) && ! $tabs_available ) {
		return new WP_Error( 'link_page_tabs_unavailable', 'Link Page tabs are unavailable.', array( 'status' => 403 ) );
	}
	if ( $edit_feeds && ! $tabs_available && ( ! array_key_exists( 'links', $save_data ) || ! function_exists( 'ec_link_page_feed_change_is_toggle_only' ) || ! ec_link_page_feed_change_is_toggle_only( get_post_meta( $link_page_id, '_link_page_links', true ), $save_data['links'] ) ) ) {
		return new WP_Error( 'link_page_tabs_unavailable', 'Link Page tabs are unavailable.', array( 'status' => 403 ) );
	}
	$touched = array_intersect_key( $meta_keys, $save_data );
	if ( $save_tabs ) {
		$touched['default_tab_id'] = $meta_keys['default_tab_id'];
	}
	if ( array_key_exists( 'profile_image_id', $save_data ) ) {
		$touched['profile_image_is_owned']  = '_link_page_profile_image_is_owned';
		$touched['profile_image_source_id'] = '_link_page_profile_image_source_id';
	}
	if ( array_key_exists( 'links', $save_data ) ) {
		$touched += ec_link_page_id_meta_keys() + ec_link_page_previous_links_meta_keys();
	}
	$snapshots = array();
	foreach ( $touched as $meta_key ) {
		$snapshots[ $meta_key ] = ec_snapshot_link_page_meta( $link_page_id, $meta_key );
	}
	$writes = array();
	if ( array_key_exists( 'links', $save_data ) ) {
		$stored_links = get_post_meta( $link_page_id, '_link_page_links', true );
		$allow_empty  = isset( $save_data['allow_empty'] ) && true === $save_data['allow_empty'];
		$refused      = ec_refuse_link_page_silent_empty( $stored_links, $save_data['links'], $allow_empty );
		if ( is_wp_error( $refused ) ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $refused );
		}
		$stored_sections = ec_link_page_existing_sections( $stored_links );
		$incoming        = $save_data['links'];
		if ( ! is_array( $incoming ) ) {
			return new WP_Error( 'invalid_link_page_links', 'Link Page links must be an array.' );
		}
		if ( ! $edit_feeds ) {
			$feeds    = array_values( array_filter( $stored_sections, static fn( $section ) => 'feed' === ( $section['type'] ?? '' ) ) );
			$feed_ids = array_column( $feeds, 'id' );
			foreach ( $incoming as $section ) {
				if ( 'feed' === sanitize_key( $section['type'] ?? '' ) || in_array( sanitize_text_field( $section['id'] ?? '' ), $feed_ids, true ) ) {
					return new WP_Error( 'link_page_feed_requires_ability', 'Use the feed section abilities to edit a feed.', array( 'status' => 400 ) );
				}
			}
			if ( $feeds && isset( $incoming[0]['link_text'] ) ) {
				$incoming = array( array( 'links' => $incoming ) );
			}
			$incoming = array_merge( $incoming, $feeds );
		}
		$links = ec_sanitize_link_page_links_locked( $incoming, $link_page_id, ec_collect_link_page_element_ids( is_array( $stored_links ) ? $stored_links : array() ), $stored_sections );
		if ( is_wp_error( $links ) ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $links );
		}
		if ( $links !== $stored_links && ec_link_page_links_count( $stored_links ) ) {
			$restorable = ec_write_link_page_restore_point( $link_page_id, $stored_links );
			if ( is_wp_error( $restorable ) ) {
				return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $restorable );
			}
		}
		$writes['_link_page_links'] = array(
			'value'  => $links,
			'delete' => false,
		);
	}
	if ( $save_tabs ) {
		$sections = $writes['_link_page_links']['value'] ?? get_post_meta( $link_page_id, '_link_page_links', true );
		$tabs     = ec_sanitize_link_page_tabs( $save_data['tabs'], ec_link_page_existing_sections( $sections ) );
		if ( is_wp_error( $tabs ) ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $tabs );
		}
		$writes['_link_page_tabs'] = array(
			'value'  => $tabs,
			'delete' => ! $tabs,
		);
	}
	if ( $save_tabs || $save_default ) {
		$meta_key   = $meta_keys['default_tab_id'];
		$tab_ids    = array_column( $tabs ?? ec_read_link_page_tabs( $link_page_id ), 'id' );
		$default_id = $save_default ? $save_data['default_tab_id'] : $snapshots[ $meta_key ]['value'];
		$valid      = is_string( $default_id ) && '' !== $default_id && in_array( $default_id, $tab_ids, true );
		if ( $save_default && ! $valid ) {
			$error = new WP_Error( 'invalid_link_page_default_tab', 'The default must be an existing Link Page tab.', array( 'status' => 400 ) );
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $error );
		}
		if ( $save_default || ( ! $valid && $snapshots[ $meta_key ]['exists'] ) ) {
			$writes[ $meta_key ] = array(
				'value'  => $default_id,
				'delete' => ! $valid,
			);
		}
	}
	if ( array_key_exists( 'css_vars', $save_data ) ) {
		$existing_vars = $snapshots['_link_page_custom_css_vars']['exists'] && is_array( $snapshots['_link_page_custom_css_vars']['value'] ) ? $snapshots['_link_page_custom_css_vars']['value'] : array();
		$vars          = ec_sanitize_link_page_css_vars( array_merge( $existing_vars, $save_data['css_vars'] ), $existing_vars );
		if ( is_wp_error( $vars ) ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $vars );
		}
		$writes['_link_page_custom_css_vars'] = array(
			'value'  => $vars,
			'delete' => false,
		);
	}
	if ( array_key_exists( 'bio', $save_data ) ) {
		$bio                           = sanitize_textarea_field( wp_unslash( (string) $save_data['bio'] ) );
		$writes['_link_page_bio_text'] = array(
			'value'  => $bio,
			'delete' => '' === $bio,
		);
	}
	if ( array_key_exists( 'display_title', $save_data ) ) {
		$display_title                      = sanitize_text_field( wp_unslash( (string) $save_data['display_title'] ) );
		$writes['_link_page_display_title'] = array(
			'value'  => $display_title,
			'delete' => '' === $display_title,
		);
	}
	if ( array_key_exists( 'profile_image_id', $save_data ) ) {
		// A source ID is supplied only by the owner image sync; a direct save is an override.
		$profile_image_id = absint( $save_data['profile_image_id'] );
		$source_id        = $profile_image_id ? absint( $save_data['profile_image_source_id'] ?? 0 ) : 0;
		$is_owned         = $profile_image_id && ! $source_id;

		$writes['_link_page_profile_image_id']        = array(
			'value'  => $profile_image_id,
			'delete' => ! $profile_image_id,
		);
		$writes['_link_page_profile_image_is_owned']  = array(
			'value'  => 1,
			'delete' => ! $is_owned,
		);
		$writes['_link_page_profile_image_source_id'] = array(
			'value'  => $source_id,
			'delete' => ! $source_id,
		);
	}
	if ( array_key_exists( 'schema_entity_type', $save_data ) ) {
		$entity_type = trim( (string) $save_data['schema_entity_type'] );
		if ( '' !== $entity_type && 1 !== preg_match( '/^[A-Z][A-Za-z]{1,63}$/', $entity_type ) ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, new WP_Error( 'invalid_link_page_schema_entity_type', 'The schema entity type must be a schema.org type name.' ) );
		}
		$writes['_link_page_schema_entity_type'] = array(
			'value'  => $entity_type,
			'delete' => '' === $entity_type,
		);
	}
	if ( array_key_exists( 'schema_entity_url', $save_data ) ) {
		$raw_entity_url = trim( (string) $save_data['schema_entity_url'] );
		$entity_url     = '' === $raw_entity_url ? '' : esc_url_raw( $raw_entity_url, array( 'http', 'https' ) );
		if ( '' !== $raw_entity_url && '' === $entity_url ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, new WP_Error( 'invalid_link_page_schema_entity_url', 'The schema entity URL must use HTTP or HTTPS.' ) );
		}
		$writes['_link_page_schema_entity_url'] = array(
			'value'  => $entity_url,
			'delete' => '' === $entity_url,
		);
	}
	if ( array_key_exists( 'social_links', $save_data ) ) {
		$social_links = ec_sanitize_link_page_social_links( $save_data['social_links'] );
		if ( is_wp_error( $social_links ) ) {
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $social_links );
		}
		$writes['_link_page_social_links'] = array(
			'value'  => $social_links,
			'delete' => empty( $social_links ),
		);
	}
	$settings = ec_sanitize_link_page_settings( $save_data );
	if ( is_wp_error( $settings ) ) {
		return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $settings );
	}
	$map = array(
		'link_expiration_enabled' => '_link_expiration_enabled',
		'redirect_enabled'        => '_link_page_redirect_enabled',
		'redirect_target_url'     => '_link_page_redirect_target_url',
		'youtube_embed_enabled'   => '_enable_youtube_inline_embed',
		'meta_pixel_id'           => '_link_page_meta_pixel_id',
		'google_tag_id'           => '_link_page_google_tag_id',
		'google_tag_manager_id'   => '_link_page_google_tag_manager_id',
		'social_icons_position'   => '_link_page_social_icons_position',
		'profile_image_shape'     => '_link_page_profile_img_shape',
	);
	foreach ( $map as $key => $meta_key ) {
		if ( array_key_exists( $key, $settings ) ) {
			$writes[ $meta_key ] = array(
				'value'  => $settings[ $key ],
				'delete' => '' === $settings[ $key ],
			);
		}
	}
	if ( array_key_exists( 'background_image_id', $save_data ) ) {
		$image_id                                 = absint( $save_data['background_image_id'] );
		$writes['_link_page_background_image_id'] = array(
			'value'  => $image_id,
			'delete' => ! $image_id,
		);
	}
	foreach ( $writes as $meta_key => $write ) {
		if ( ! ec_write_link_page_meta( $link_page_id, $meta_key, $write['value'], $write['delete'] ) ) {
			$primary = new WP_Error( 'link_page_save_failed', 'Link Page metadata could not be persisted.', array( 'meta_key' => $meta_key ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Error context, not a query.
			return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $primary );
		}
	}
	$persistence = ec_read_link_page_persistence( $link_page_id );
	if ( is_wp_error( $persistence ) ) {
		return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $persistence );
	}
	$finalized = ec_invoke_link_page_mutation_finalizer( $finalizer, array( $link_page_id, $persistence ) );
	if ( is_wp_error( $finalized ) ) {
		return ec_compensate_link_page_save_error( $link_page_id, $snapshots, $finalized );
	}
	do_action( 'ec_link_page_persistence_saved', $link_page_id, array_keys( $writes ) );
	return $persistence;
}

/** Invoke a composed mutation finalizer without allowing storage-context leakage. */
function ec_invoke_link_page_mutation_finalizer( $finalizer, $arguments ) {
	if ( ! is_callable( $finalizer ) || ! is_array( $arguments ) ) {
		return new WP_Error( 'invalid_link_page_mutation_finalizer', 'The Link Page mutation finalizer is invalid.' );
	}
	$blog_id  = get_current_blog_id();
	$stack    = isset( $GLOBALS['_wp_switched_stack'] ) && is_array( $GLOBALS['_wp_switched_stack'] ) ? $GLOBALS['_wp_switched_stack'] : array();
	$switched = ! empty( $GLOBALS['switched'] );
	$result   = null;
	try {
		$result = call_user_func_array( $finalizer, $arguments );
	} catch ( Throwable $throwable ) {
		$result = new WP_Error( 'link_page_mutation_finalizer_exception', 'The Link Page mutation finalizer failed with an exception.' );
	}
	$leaked   = get_current_blog_id() !== $blog_id || ( $GLOBALS['_wp_switched_stack'] ?? array() ) !== $stack || ! empty( $GLOBALS['switched'] ) !== $switched;
	$restored = ec_restore_link_pages_site_context( $blog_id, $stack, $switched );
	if ( ! $restored ) {
		return new WP_Error( 'link_page_mutation_finalizer_restore_failed', 'The Link Page mutation finalizer context could not be restored.' );
	}
	if ( $leaked ) {
		return new WP_Error( 'link_page_mutation_finalizer_context_leak', 'The Link Page mutation finalizer leaked its site context.' );
	}
	if ( true !== $result && ! is_wp_error( $result ) ) {
		return new WP_Error( 'link_page_mutation_finalizer_invalid_result', 'The Link Page mutation finalizer returned an invalid result.' );
	}
	return $result;
}

/** Remove a newly inserted page after failed ownership assignment. */
function ec_compensate_created_link_page( $link_page_id ) {
	delete_post_meta( $link_page_id, EC_LINK_PAGE_OWNER_META_KEY );
	if ( ! empty( ec_get_stored_link_page_owner_references( $link_page_id ) ) ) {
		return new WP_Error( 'link_page_creation_compensation_failed', 'The failed Link Page owner assignment could not be removed.' );
	}
	return wp_delete_post( $link_page_id, true ) ? true : new WP_Error( 'link_page_creation_compensation_failed', 'The unowned Link Page could not be removed.' );
}

/** Restore and verify a force-replaced Link Page. */
function ec_restore_replaced_link_page( $link_page_id, $owner_reference, $slug ) {
	if ( ! $link_page_id ) {
		return true;
	}
	$assigned = ec_assign_link_page_owner( $link_page_id, $owner_reference );
	$updated  = wp_update_post(
		array(
			'ID'        => $link_page_id,
			'post_name' => $slug,
		),
		true
	);
	return ! is_wp_error( $assigned )
		&& ! is_wp_error( $updated )
		&& array( $owner_reference ) === ec_get_stored_link_page_owner_references( $link_page_id )
		&& get_post_field( 'post_name', $link_page_id ) === $slug;
}

/** Preserve a creation error unless replacement compensation failed. */
function ec_compensate_link_page_creation_error( $error, $existing, $owner_reference, $slug ) {
	if ( ! $existing || ec_restore_replaced_link_page( $existing, $owner_reference, $slug ) ) {
		return $error;
	}
	return new WP_Error( 'link_page_creation_compensation_failed', 'The failed Link Page creation could not restore the previous page.', array( 'cause' => $error->get_error_code() ) );
}

/** Provision under the canonical owner lock and report whether this call won. */
function ec_provision_owned_link_page( $owner_reference, $title, $slug, $force = false, $precondition = null ) {
	return ec_provision_owned_link_page_internal( $owner_reference, $title, $slug, null, $force, $precondition );
}

/** Provision and finalize owner state before reporting successful creation. */
function ec_provision_owned_link_page_composed( $owner_reference, $title, $slug, $finalizer, $force = false, $precondition = null ) {
	if ( ! is_callable( $finalizer ) ) {
		return new WP_Error( 'invalid_link_page_mutation_finalizer', 'The Link Page mutation finalizer is invalid.' );
	}
	return ec_provision_owned_link_page_internal( $owner_reference, $title, $slug, $finalizer, $force, $precondition );
}

/** Run direct or composed provisioning under the canonical owner lock. */
function ec_provision_owned_link_page_internal( $owner_reference, $title, $slug, $finalizer, $force, $precondition ) {
	global $wpdb;
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $owner_reference, $title, $slug, $finalizer, $force, $precondition ) {
				return ec_provision_owned_link_page_internal( $owner_reference, $title, $slug, $finalizer, $force, $precondition );
			}
		);
	}
	$owner_reference = ec_normalize_link_page_owner_reference( $owner_reference );
	if ( is_wp_error( $owner_reference ) ) {
		return $owner_reference;
	}
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return new WP_Error( 'link_page_owner_lock_unsupported', 'Link Page provisioning requires owner advisory lock support.' );
	}
	// MySQL rejects advisory lock names longer than 64 characters.
	$lock_name = 'ec_link_page_owner:' . md5( $owner_reference );
	$acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owner lock serializes provisioning before a page exists.
	if ( '1' !== (string) $acquired ) {
		return new WP_Error( 'link_page_owner_lock_failed', 'The Link Page owner provisioning lock could not be acquired.' );
	}
	try {
		if ( null !== $precondition ) {
			if ( ! is_callable( $precondition ) ) {
				return new WP_Error( 'invalid_link_page_provision_precondition', 'The Link Page provisioning precondition is invalid.' );
			}
			$allowed = ec_invoke_link_page_provision_precondition( $precondition, $owner_reference );
			if ( true !== $allowed ) {
				return $allowed;
			}
		}
		$existing = ec_get_link_page_id_for_owner( $owner_reference );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( $existing && ! $force ) {
			if ( null !== $finalizer ) {
				$finalized = ec_with_link_page_lock_scope(
					$existing,
					static function () use ( $existing, $owner_reference, $finalizer ) {
						return ec_invoke_link_page_mutation_finalizer( $finalizer, array( (int) $existing, $owner_reference, false ) );
					},
					'combined'
				);
				if ( is_wp_error( $finalized ) ) {
					return $finalized;
				}
			}
			return array(
				'link_page_id' => (int) $existing,
				'created'      => false,
			);
		}
		// An existing page only reaches this point when $force replaces it.
		$previous_slug = $existing ? get_post_field( 'post_name', $existing ) : '';
		$previous_slug = is_scalar( $previous_slug ) ? (string) $previous_slug : '';
		$result        = ec_prepare_owned_link_page_creation( $owner_reference, $title, $slug, $force );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( null !== $finalizer ) {
			$finalized = ec_with_link_page_lock_scope(
				$result,
				static function () use ( $result, $owner_reference, $finalizer ) {
					return ec_invoke_link_page_mutation_finalizer( $finalizer, array( (int) $result, $owner_reference, true ) );
				},
				'combined'
			);
			if ( is_wp_error( $finalized ) ) {
				$compensated = ec_compensate_created_link_page( $result );
				if ( is_wp_error( $compensated ) ) {
					return new WP_Error( 'link_page_creation_compensation_failed', 'The failed Link Page creation could not be compensated.', array( 'cause' => $finalized->get_error_code() ) );
				}
				return ec_compensate_link_page_creation_error( $finalized, $existing, $owner_reference, $previous_slug );
			}
		}
		do_action( 'ec_owned_link_page_created', $result, $owner_reference, (bool) $force );
		return array(
			'link_page_id' => (int) $result,
			'created'      => true,
		);
	} finally {
		$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Paired owner lock release.
		if ( '1' !== (string) $released ) {
			do_action( 'ec_link_page_owner_lock_release_failed', $owner_reference );
		}
	}
}

/** Invoke an owner precondition without allowing storage-context leakage. */
function ec_invoke_link_page_provision_precondition( $precondition, $owner_reference ) {
	$blog_id  = get_current_blog_id();
	$stack    = isset( $GLOBALS['_wp_switched_stack'] ) && is_array( $GLOBALS['_wp_switched_stack'] ) ? $GLOBALS['_wp_switched_stack'] : array();
	$switched = ! empty( $GLOBALS['switched'] );
	$result   = null;
	$error    = null;
	try {
		$result = call_user_func( $precondition, $owner_reference );
	} catch ( Throwable $throwable ) {
		$error = new WP_Error( 'link_page_provision_precondition_exception', 'The Link Page provisioning precondition failed with an exception.' );
	}
	$leaked   = get_current_blog_id() !== $blog_id || ( $GLOBALS['_wp_switched_stack'] ?? array() ) !== $stack || ! empty( $GLOBALS['switched'] ) !== $switched;
	$restored = ec_restore_link_pages_site_context( $blog_id, $stack, $switched );
	if ( ! $restored ) {
		return new WP_Error( 'link_page_provision_precondition_restore_failed', 'The Link Page provisioning precondition context could not be restored.' );
	}
	if ( $leaked ) {
		return new WP_Error( 'link_page_provision_precondition_context_leak', 'The Link Page provisioning precondition leaked its site context.' );
	}
	if ( $error ) {
		return $error;
	}
	if ( true !== $result && ! is_wp_error( $result ) ) {
		return new WP_Error( 'link_page_provision_precondition_invalid_result', 'The Link Page provisioning precondition returned an invalid result.' );
	}
	return $result;
}

/** Preserve the historical integer-return creation contract. */
function ec_create_owned_link_page( $owner_reference, $title, $slug, $force = false ) {
	$result = ec_provision_owned_link_page( $owner_reference, $title, $slug, $force );
	return is_wp_error( $result ) ? $result : (int) $result['link_page_id'];
}

/** Create and assign a page while the canonical owner lock is held. */
function ec_create_owned_link_page_unlocked( $owner_reference, $title, $slug, $force = false ) {
	$result = ec_prepare_owned_link_page_creation( $owner_reference, $title, $slug, $force );
	if ( ! is_wp_error( $result ) ) {
		do_action( 'ec_owned_link_page_created', $result, ec_normalize_link_page_owner_reference( $owner_reference ), (bool) $force );
	}
	return $result;
}

/** Create and assign a page without emitting its deferred success event. */
function ec_prepare_owned_link_page_creation( $owner_reference, $title, $slug, $force = false ) {
	$owner_reference = ec_normalize_link_page_owner_reference( $owner_reference );
	$title           = sanitize_text_field( (string) $title );
	$slug            = sanitize_title( (string) $slug );
	if ( is_wp_error( $owner_reference ) ) {
		return $owner_reference;
	}
	if ( '' === $title || '' === $slug ) {
		return new WP_Error( 'incomplete_link_page_data', 'A Link Page title and slug are required.' );
	}
	$existing = ec_get_link_page_id_for_owner( $owner_reference );
	if ( is_wp_error( $existing ) ) {
		return $existing;
	}
	if ( $existing && ! $force ) {
		return $existing;
	}
	$previous_slug = '';
	// An existing page only reaches this point when $force replaces it.
	if ( $existing ) {
		$previous_slug = get_post_field( 'post_name', $existing );
		$previous_slug = is_scalar( $previous_slug ) ? (string) $previous_slug : '';
		$renamed       = wp_update_post(
			array(
				'ID'        => $existing,
				'post_name' => $previous_slug . '-replaced-' . $existing,
			),
			true
		);
		if ( is_wp_error( $renamed ) ) {
			return $renamed;
		}
	}
	$link_page_post_type = ec_link_page_post_type();
	$slug_matches        = get_posts(
		array(
			'name'           => $slug,
			'post_type'      => $link_page_post_type,
			'post_status'    => 'any',
			'posts_per_page' => 2,
			'fields'         => 'ids',
		)
	);
	if ( ! empty( $slug_matches ) ) {
		return ec_compensate_link_page_creation_error( new WP_Error( 'link_page_slug_conflict', 'The requested Link Page slug is already in use.' ), $existing, $owner_reference, $previous_slug );
	}
	$link_page_id = wp_insert_post(
		array(
			'post_type'   => $link_page_post_type,
			'post_title'  => $title,
			'post_name'   => $slug,
			'post_status' => 'publish',
		),
		true
	);
	if ( is_wp_error( $link_page_id ) ) {
		return ec_compensate_link_page_creation_error( $link_page_id, $existing, $owner_reference, $previous_slug );
	}
	// The stubs promise a positive ID, but a zero insert ID must still be refused.
	if ( ! $link_page_id ) { // @phpstan-ignore booleanNot.alwaysFalse
		return ec_compensate_link_page_creation_error( new WP_Error( 'link_page_creation_failed', 'The Link Page could not be created.' ), $existing, $owner_reference, $previous_slug );
	}
	$created = get_post( $link_page_id );
	if ( ! $created || $slug !== $created->post_name ) {
		$compensated = ec_compensate_created_link_page( $link_page_id );
		$error       = is_wp_error( $compensated ) ? $compensated : new WP_Error( 'link_page_slug_conflict', 'WordPress changed the requested Link Page slug.' );
		return ec_compensate_link_page_creation_error( $error, $existing, $owner_reference, $previous_slug );
	}
	$assigned = ec_assign_link_page_owner( $link_page_id, $owner_reference, $force ? (int) $existing : 0 );
	if ( is_wp_error( $assigned ) ) {
		$compensated = ec_compensate_created_link_page( $link_page_id );
		$error       = is_wp_error( $compensated ) ? $compensated : new WP_Error( 'link_page_owner_assignment_failed', 'The Link Page owner could not be assigned.' );
		return ec_compensate_link_page_creation_error( $error, $existing, $owner_reference, $previous_slug );
	}
	if ( $existing ) {
		delete_post_meta( $existing, EC_LINK_PAGE_OWNER_META_KEY, $owner_reference );
		if ( ! empty( ec_get_stored_link_page_owner_references( $existing ) ) ) {
			$compensated = ec_compensate_created_link_page( $link_page_id );
			$error       = is_wp_error( $compensated ) ? $compensated : new WP_Error( 'link_page_previous_owner_detach_failed', 'The previous Link Page owner could not be detached.' );
			return ec_compensate_link_page_creation_error( $error, $existing, $owner_reference, $previous_slug );
		}
	}
	if ( ! ec_write_link_page_meta( $link_page_id, '_link_page_custom_css_vars', ec_link_page_defaults_for( 'styles' ) ) ) {
		$compensated = ec_compensate_created_link_page( $link_page_id );
		$error       = is_wp_error( $compensated ) ? $compensated : new WP_Error( 'link_page_default_styles_failed', 'The Link Page default styles could not be persisted.' );
		return ec_compensate_link_page_creation_error( $error, $existing, $owner_reference, $previous_slug );
	}
	if ( ! $existing && ec_link_page_tabs_available() ) {
		$layout = ec_seed_link_page_layout( $link_page_id, $owner_reference );
		if ( is_wp_error( $layout ) ) {
			$compensated = ec_compensate_created_link_page( $link_page_id );
			return is_wp_error( $compensated ) ? $compensated : $layout;
		}
	}
	return (int) $link_page_id;
}

/** Remove expired links from all opted-in pages. */
function ec_cleanup_expired_link_page_links() {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog( 'ec_cleanup_expired_link_page_links' );
	}
	$ids = get_posts(
		array(
			'post_type'      => ec_link_page_post_type(),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	$now = current_datetime()->getTimestamp();
	foreach ( $ids as $link_page_id ) {
		$data = ec_read_link_page_persistence( $link_page_id );
		if ( is_wp_error( $data ) || empty( $data['settings']['link_expiration_enabled'] ) ) {
			continue;
		}
		$changed  = false;
		$sections = isset( $data['links'][0]['links'] ) || empty( $data['links'] );
		$filter   = static function ( $link ) use ( $now, &$changed ) {
			if ( empty( $link['expires_at'] ) ) {
				return true;
			}
			// A value that names no instant never removes the link.
			$expires = ec_link_page_expiration_datetime( $link['expires_at'] );
			$keep    = null === $expires || $now < $expires->getTimestamp();
			$changed = $changed || ! $keep;
			return $keep;
		};
		if ( $sections ) {
			// Feed configuration is preserved by the ordinary save path.
			$data['links'] = array_values( array_filter( $data['links'], static fn( $section ) => 'feed' !== ( $section['type'] ?? '' ) ) );
			foreach ( $data['links'] as &$section ) {
				$section['links'] = array_values( array_filter( $section['links'] ?? array(), $filter ) );
			}
			unset( $section );
			$data['links'] = array_values(
				array_filter(
					$data['links'],
					static function ( $section ) {
						return ! empty( $section['links'] );
					}
				)
			);
		} else {
			$data['links'] = array_values( array_filter( $data['links'], $filter ) );
		}
		if ( $changed ) {
			$result = ec_save_link_page_persistence(
				$link_page_id,
				array(
					'links'       => $data['links'],
					'allow_empty' => true,
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			ec_purge_link_page_after_mutation( $link_page_id );
		}
	}
	return true;
}

/** Purge the canonical public page before its post is deleted. */
function ec_purge_link_page_before_delete( $post_id ) {
	if ( ec_link_page_post_type( get_current_blog_id() ) === get_post_type( $post_id ) ) {
		ec_purge_link_page_after_mutation( $post_id );
	}
}

/** Schedule generic expiration cleanup for the current site. */
function ec_schedule_link_page_expiration_cleanup() {
	if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'ec_link_pages_cleanup_expired_links' ) ) {
		wp_schedule_event( time(), 'hourly', 'ec_link_pages_cleanup_expired_links' );
	}
}

/** Remove generic expiration cleanup from the current site. */
function ec_unschedule_link_page_expiration_cleanup() {
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'ec_link_pages_cleanup_expired_links' );
	}
}

add_action( 'ec_link_pages_cleanup_expired_links', 'ec_cleanup_expired_link_page_links' );
add_action( 'before_delete_post', 'ec_purge_link_page_before_delete', 5 );
add_action( 'ec_link_page_save', 'ec_purge_link_page_after_mutation', 20 );
