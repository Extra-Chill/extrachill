<?php
/**
 * Core Abilities for owner-managed Link Page presentation.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** List the editable feed fields, including each registered source's config. */
function ec_link_page_feed_config_schema() {
	$variants = array();
	foreach ( ec_link_page_feed_sources() as $source ) {
		$fields   = $source['feed_schema'] ?? array();
		$required = array( 'type' );
		foreach ( $fields as $key => &$field ) {
			if ( ! empty( $field['required'] ) ) {
				$required[] = $key;
				unset( $field['required'] );
			}
		}
		unset( $field );
		$variants[] = array(
			'type'                 => 'object',
			'properties'           => array(
				'type' => array(
					'type'        => 'string',
					'description' => $source['label'],
					'enum'        => array( $source['id'] ),
				),
			) + $fields,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}
	return array(
		'type'                 => 'object',
		'description'          => 'Feed source list and display cap.',
		'properties'           => array(
			'limit'   => array(
				'type'        => 'integer',
				'description' => 'Maximum items shown after merging by date. Upcoming sources (such as shows) list soonest first and hide past items; other sources list newest first.',
				'minimum'     => 1,
				'maximum'     => 25,
				'default'     => 10,
			),
			'sources' => array(
				'type'        => 'array',
				'description' => 'Ordered source configurations. Replace the list to add, edit, reorder or remove sources. A section cannot mix upcoming sources (such as shows) with newest-first sources.',
				'maxItems'    => 10,
				'default'     => array(),
				'items'       => array( 'oneOf' => $variants ),
			),
		),
		'additionalProperties' => false,
	);
}

/**
 * Presets are editable bundles, not special tab types.
 *
 * `sections` lists the feed sections a preset adds to its tab, in order; null
 * means the preset collects unclaimed manual sections instead.
 */
function ec_link_page_tab_presets() {
	return array(
		'links' => array(
			'label'    => 'Links',
			'sections' => null,
		),
		'shows' => array(
			'label'    => 'Shows',
			'sections' => array( array( 'sources' => array( array( 'type' => 'shows' ) ) ) ),
		),
		'feed'  => array(
			'label'    => 'Feed',
			'sections' => array(
				array(
					'section_title' => 'Shows',
					'sources'       => array( array( 'type' => 'shows' ) ),
				),
				array(
					'section_title' => 'News',
					'sources'       => array( array( 'type' => 'extra_chill_coverage' ) ),
				),
			),
		),
		'news'  => array(
			'label'    => 'News',
			'sections' => array( array( 'sources' => array( array( 'type' => 'extra_chill_coverage' ) ) ) ),
		),
		// `products` is registered by extrachill-shop.
		'shop'  => array(
			'label'    => 'Shop',
			'sections' => array( array( 'sources' => array( array( 'type' => 'products' ) ) ) ),
		),
	);
}

/** Build the stored feed section for one preset section. */
function ec_link_page_preset_feed_section( $section_id, $preset_section ) {
	return array(
		'id'            => $section_id,
		'type'          => 'feed',
		'section_title' => $preset_section['section_title'] ?? '',
		'source_config' => array( 'sources' => $preset_section['sources'] ),
		'links'         => array(),
	);
}

/** Seed ordinary, editable tabs on eligible first claims only. */
function ec_seed_link_page_layout( $id, $owner_reference ) {
	$tabs   = array(
		array(
			'id'          => wp_generate_uuid4(),
			'label'       => 'Links',
			'slug'        => 'links',
			'section_ids' => array(),
		),
	);
	$save   = array();
	$choice = apply_filters( 'ec_link_page_initial_feed_preset', '', $owner_reference );
	$preset = ec_link_page_tab_presets()[ $choice ] ?? null;
	if ( ! empty( $preset['sections'] ) ) {
		$sections = array();
		foreach ( array_values( $preset['sections'] ) as $index => $preset_section ) {
			$sections[] = ec_link_page_preset_feed_section( $id . '-section-' . ( $index + 1 ), $preset_section );
		}
		$tabs[] = array(
			'id'          => wp_generate_uuid4(),
			'label'       => $preset['label'],
			'slug'        => ec_link_page_tab_slug( $preset['label'], array( 'links' ) ),
			'section_ids' => array_column( $sections, 'id' ),
		);
		$save   = array(
			'edit_feeds' => true,
			'links'      => $sections,
		);
	}
	return ec_save_link_page_persistence( $id, $save + array( 'tabs' => $tabs ) );
}

/** Define complete schemas for both REST clients and MCP agents. */
function ec_link_page_tab_ability_specs() {
	$id      = array(
		'type'      => 'string',
		'minLength' => 1,
	);
	$tab     = $id + array( 'description' => 'Stable tab ID from list-link-page-tabs.' );
	$section = $id + array( 'description' => 'Stable feed section ID from list-link-page-tabs.' );
	$label   = $id + array(
		'description' => 'Display label; a unique URL slug is generated when it changes.',
		'maxLength'   => 100,
	);
	$members = array(
		'type'        => 'array',
		'description' => 'Ordered section IDs. Assigned sections move from any previous tab; unassigned sections appear on the first tab.',
		'items'       => $id + array( 'description' => 'Stable section ID.' ),
		'maxItems'    => 100,
		'uniqueItems' => true,
	);
	$title   = array(
		'type'        => 'string',
		'description' => 'Optional heading displayed above the feed.',
		'maxLength'   => 200,
	);
	$config  = ec_link_page_feed_config_schema();
	return array(
		'list-link-page-tabs'           => array( 'List tabs and editable sections', array(), array() ),
		'create-link-page-tab'          => array(
			'Create a tab',
			array(
				'label'       => $label,
				'section_ids' => $members + array( 'default' => array() ),
			),
			array( 'label' ),
		),
		'update-link-page-tab'          => array(
			'Update a tab',
			array(
				'tab_id'      => $tab,
				'label'       => $label,
				'section_ids' => $members,
			),
			array( 'tab_id' ),
		),
		'reorder-link-page-tabs'        => array(
			'Reorder tabs',
			array(
				'tab_ids' => array(
					'type'        => 'array',
					'description' => 'All tab IDs, in the desired order. The first is the default tab.',
					'maxItems'    => 20,
					'uniqueItems' => true,
					'items'       => $tab,
				),
			),
			array( 'tab_ids' ),
		),
		'delete-link-page-tab'          => array( 'Delete a tab without deleting its sections', array( 'tab_id' => $tab ), array( 'tab_id' ) ),
		'apply-link-page-tab-preset'    => array(
			'Append an editable preset bundle',
			array(
				'preset' => array(
					'type'        => 'string',
					'description' => 'Default tab and section bundle to add.',
					'enum'        => array_keys( ec_link_page_tab_presets() ),
				),
			),
			array( 'preset' ),
		),
		'add-link-page-feed-section'    => array(
			'Add a feed section',
			array(
				'tab_id'        => $tab,
				'section_title' => $title + array( 'default' => '' ),
				'source_config' => $config + array(
					'default' => array(
						'limit'   => 10,
						'sources' => array(),
					),
				),
			),
			array(),
		),
		'update-link-page-feed-section' => array(
			'Update a feed section or replace its sources',
			array(
				'section_id'    => $section,
				'section_title' => $title,
				'source_config' => $config,
			),
			array( 'section_id' ),
		),
		'remove-link-page-feed-section' => array( 'Remove a feed section and its configured sources', array( 'section_id' => $section ), array( 'section_id' ) ),
	);
}

/** Enforce the feature and owner permissions both at discovery/transport and execution. */
function ec_can_manage_link_page_tabs( $input, $operation ) {
	if ( ! ec_link_page_tabs_available() ) {
		return new WP_Error( 'link_page_tabs_unavailable', 'Link Page tabs are unavailable.', array( 'status' => 403 ) );
	}
	$prepared = ec_prepare_link_page_operation( (int) ( $input['link_page_id'] ?? 0 ), $operation );
	return is_wp_error( $prepared ) ? $prepared : true;
}

/** Register tab and feed tools on the core abilities transport. */
function ec_register_link_page_tab_abilities() {
	// abilities-docs: extrachill/list-link-page-tabs, extrachill/create-link-page-tab.
	// abilities-docs: extrachill/update-link-page-tab, extrachill/reorder-link-page-tabs.
	// abilities-docs: extrachill/delete-link-page-tab, extrachill/apply-link-page-tab-preset.
	// abilities-docs: extrachill/add-link-page-feed-section, extrachill/update-link-page-feed-section.
	// abilities-docs: extrachill/remove-link-page-feed-section.
	foreach ( ec_link_page_tab_ability_specs() as $name => list( $label, $properties, $required ) ) {
		$read = 'list-link-page-tabs' === $name;
		wp_register_ability(
			'extrachill/' . $name,
			array(
				'label'               => $label,
				'description'         => $label . ' on an owned Link Page with the tabs rollout enabled.',
				'category'            => 'site',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'link_page_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Canonical Link Page post ID.',
						),
					) + $properties,
					'required'             => array_merge( array( 'link_page_id' ), $required ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'permission_callback' => static fn( $input ) => ec_can_manage_link_page_tabs( $input, $read ? 'read' : 'save' ),
				'execute_callback'    => static fn( $input ) => ec_run_link_page_tab_ability( $name, $input ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => $read ),
				),
			)
		);
	}
}
add_action( 'wp_abilities_api_init', 'ec_register_link_page_tab_abilities' );

/** Return one consistent layout document for the editor and agents. */
function ec_link_page_layout_document( $link_page_id ) {
	$data = ec_read_link_page_persistence( $link_page_id );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$sections = ec_link_page_existing_sections( $data['links'] );
	$tabs     = ec_sanitize_link_page_tabs( ec_read_link_page_tabs( $link_page_id ), $sections );
	if ( is_wp_error( $tabs ) ) {
		return $tabs;
	}
	return array(
		'tabs'     => $tabs,
		'sections' => array_map(
			static fn( $section ) => array_intersect_key( $section, array_flip( array( 'id', 'section_title', 'type', 'source_config' ) ) ),
			$sections
		),
	);
}

/** Apply a single mutation under the existing page and owner save locks. */
function ec_run_link_page_tab_ability( $name, $input ) {
	$read    = 'list-link-page-tabs' === $name;
	$allowed = ec_can_manage_link_page_tabs( $input, $read ? 'read' : 'save' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id = (int) $input['link_page_id'];
	if ( $read ) {
		return ec_link_page_layout_document( $id );
	}
	return ec_with_link_page_storage_blog(
		static fn() => ec_with_link_page_lock_scope( $id, static fn() => ec_mutate_link_page_layout_locked( $id, $name, $input ) )
	);
}

/** Translate ability input into the existing composed persistence save. */
function ec_mutate_link_page_layout_locked( $id, $name, $input ) {
	$allowed = ec_can_manage_link_page_tabs( $input, 'save' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$layout = ec_link_page_layout_document( $id );
	$data   = ec_read_link_page_persistence( $id );
	if ( is_wp_error( $layout ) || is_wp_error( $data ) ) {
		return is_wp_error( $layout ) ? $layout : $data;
	}
	$tabs          = array_column( $layout['tabs'], null, 'id' );
	$sections      = (array) ec_link_page_existing_sections( $data['links'] );
	$tab_id        = $input['tab_id'] ?? '';
	$section_id    = $input['section_id'] ?? '';
	$section_index = array_search( $section_id, array_map( static fn( $section ) => $section['id'] ?? '', $sections ), true );
	$error         = new WP_Error( 'invalid_link_page_layout_change', 'The tab or section selection is invalid.', array( 'status' => 400 ) );
	if ( $tab_id && ! isset( $tabs[ $tab_id ] ) ) {
		return $error;
	}
	$preset          = 'apply-link-page-tab-preset' === $name ? ( ec_link_page_tab_presets()[ $input['preset'] ] ?? null ) : null;
	$members         = $input['section_ids'] ?? null;
	$label           = isset( $input['label'] ) ? sanitize_text_field( $input['label'] ) : null;
	$change_sections = false;
	$next            = 1 + (int) get_post_meta( $id, ec_link_page_id_meta_keys()['section'], true );
	if ( ! $sections && ! empty( $data['links'] ) ) {
		$sections[]      = array(
			'id'            => $id . '-section-' . ( $next++ ),
			'section_title' => '',
			'links'         => $data['links'],
		);
		$change_sections = true;
	}
	if ( 'create-link-page-tab' === $name || $preset ) {
		$tab_id          = wp_generate_uuid4();
		$tabs[ $tab_id ] = array(
			'id'          => $tab_id,
			'slug'        => '',
			'label'       => '',
			'section_ids' => array(),
		);
		$label           = $preset['label'] ?? $label;
		if ( $preset && null === $preset['sections'] ) {
			$claimed = array_merge( array(), ...array_column( $tabs, 'section_ids' ) );
			$members = array_values( array_diff( array_column( array_filter( $sections, static fn( $section ) => 'manual' === ( $section['type'] ?? 'manual' ) ), 'id' ), $claimed ) );
		}
	} elseif ( 'delete-link-page-tab' === $name ) {
		unset( $tabs[ $tab_id ] );
	} elseif ( 'reorder-link-page-tabs' === $name ) {
		$order = $input['tab_ids'];
		if ( count( $order ) !== count( $tabs ) || array_diff( array_keys( $tabs ), $order ) ) {
			return $error;
		}
		$tabs = array_replace( array_fill_keys( $order, null ), $tabs );
	} elseif ( in_array( $name, array( 'update-link-page-feed-section', 'remove-link-page-feed-section' ), true ) ) {
		if ( false === $section_index || 'feed' !== ( $sections[ $section_index ]['type'] ?? '' ) ) {
			return $error;
		}
		$change_sections = true;
		if ( 'remove-link-page-feed-section' === $name ) {
			unset( $sections[ $section_index ] );
		} else {
			$sections[ $section_index ] = array_intersect_key( $input, array_flip( array( 'section_title', 'source_config' ) ) ) + $sections[ $section_index ];
		}
	}
	if ( isset( $input['source_config'] ) ) {
		// Reject a mixed-order section before any layout change; the storage boundary enforces the same rule.
		$order = ec_link_page_feed_order( $input['source_config']['sources'] ?? array() );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
	}
	if ( null !== $label ) {
		if ( '' === $label ) {
			return $error;
		}
		if ( $label !== $tabs[ $tab_id ]['label'] ) {
			$tabs[ $tab_id ]['slug']  = ec_link_page_tab_slug( $label, array_column( array_diff_key( $tabs, array( $tab_id => true ) ), 'slug' ) );
			$tabs[ $tab_id ]['label'] = $label;
		}
	}
	if ( null !== $members ) {
		if ( array_diff( $members, array_column( $sections, 'id' ) ) ) {
			return $error;
		}
		foreach ( $tabs as &$tab ) {
			$tab['section_ids'] = array_values( array_diff( $tab['section_ids'], $members ) );
		}
		unset( $tab );
		$tabs[ $tab_id ]['section_ids'] = $members;
	}
	$new_sections = array();
	if ( 'add-link-page-feed-section' === $name ) {
		$new_sections[] = array(
			'section_title' => $input['section_title'] ?? '',
			'source_config' => $input['source_config'] ?? array( 'sources' => array() ),
		);
	} elseif ( ! empty( $preset['sections'] ) ) {
		foreach ( $preset['sections'] as $preset_section ) {
			$new_sections[] = ec_link_page_preset_feed_section( '', $preset_section );
		}
	}
	if ( $new_sections ) {
		$change_sections = true;
		// Reserve the next IDs in memory; the composed save advances the counter with rollback.
		$existing_ids = array_column( $sections, 'id' );
		foreach ( $new_sections as $new_section ) {
			do {
				$section_id = $id . '-section-' . ( $next++ );
			} while ( in_array( $section_id, $existing_ids, true ) );
			$sections[] = array(
				'id'            => $section_id,
				'type'          => 'feed',
				'section_title' => $new_section['section_title'] ?? '',
				'source_config' => $new_section['source_config'],
				'links'         => array(),
			);
			if ( $tab_id ) {
				$tabs[ $tab_id ]['section_ids'][] = $section_id;
			}
		}
	}
	$save = array( 'tabs' => array_values( $tabs ) );
	if ( $change_sections ) {
		$save['links']      = array_values( $sections );
		$save['edit_feeds'] = true;
	}
	// Layout fields are owned by Link Pages, not by legacy owner save adapters.
	$result = ec_save_link_page_persistence_locked( $id, $save );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	ec_purge_link_page_after_mutation( $id );
	return ec_link_page_layout_document( $id );
}
