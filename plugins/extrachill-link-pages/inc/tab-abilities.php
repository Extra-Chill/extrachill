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
			// Editor presentation hints map onto JSON Schema `title`; `ui` is editor-only.
			if ( isset( $field['label'] ) ) {
				$field['title'] = $field['label'];
			}
			unset( $field['label'], $field['ui'] );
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
 * means the preset collects unclaimed manual sections instead. `summary`
 * phrases the editor suggestion state (`none`, `one`, `some` with `%s`).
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
			'summary'  => array(
				'none' => 'no upcoming shows',
				'one'  => '1 upcoming',
				'some' => '%s upcoming',
			),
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
			'summary'  => array(
				'none' => 'nothing to show yet',
				'one'  => '1 item',
				'some' => '%s items',
			),
		),
		'news'  => array(
			'label'    => 'News',
			'sections' => array( array( 'sources' => array( array( 'type' => 'extra_chill_coverage' ) ) ) ),
			'summary'  => array(
				'none' => 'no articles yet',
				'one'  => '1 article',
				'some' => '%s articles',
			),
		),
		// `products` is registered by extrachill-shop.
		'shop'  => array(
			'label'    => 'Shop',
			'sections' => array( array( 'sources' => array( array( 'type' => 'products' ) ) ) ),
			'summary'  => array(
				'none' => 'no products yet',
				'one'  => '1 product',
				'some' => '%s products',
			),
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

/**
 * Source types already read by a page's feed sections.
 *
 * @param array $sections Stored or layout-document sections.
 * @return string[]
 */
function ec_link_page_covered_source_types( array $sections ) {
	$types = array();
	foreach ( $sections as $section ) {
		if ( ! is_array( $section ) || 'feed' !== ( $section['type'] ?? '' ) ) {
			continue;
		}
		foreach ( (array) ( $section['source_config']['sources'] ?? array() ) as $source ) {
			if ( is_array( $source ) && isset( $source['type'] ) ) {
				$types[] = (string) $source['type'];
			}
		}
	}
	return array_values( array_unique( $types ) );
}

/**
 * Ask each feed preset's sources how many items they hold for the page owner.
 *
 * Uses each source's `feed_items` callback with a small limit (RSS reads
 * stored items only). Omitted `ui: auto` fields are resolved from the owner
 * first, so the counted sources are the ones a new section would store.
 *
 * @param int $link_page_id Link Page ID.
 * @param int $limit        Items to ask each source for.
 * `complete` is true when every section of the preset would show items; the
 * builder only adds complete presets, so a composite tab never lands with an
 * empty half.
 *
 * @return array<string, array{label: string, sections: array, types: string[], count: int, complete: bool}>
 */
function ec_link_page_preset_candidates( $link_page_id, $limit = 3 ) {
	$owner      = ec_get_link_page_owner( $link_page_id );
	$reference  = is_array( $owner ) ? (string) $owner['reference'] : '';
	$candidates = array();
	foreach ( ec_link_page_tab_presets() as $key => $preset ) {
		if ( empty( $preset['sections'] ) ) {
			continue;
		}
		$sections = array();
		$types    = array();
		$count    = 0;
		$complete = true;
		foreach ( $preset['sections'] as $preset_section ) {
			$before   = $count;
			$sources  = (array) $preset_section['sources'];
			$prepared = ec_connect_link_page_feed_sources( $link_page_id, $sources );
			$sources  = is_array( $prepared ) ? array_values( $prepared ) : $sources;
			foreach ( $sources as $source ) {
				$types[] = (string) ( $source['type'] ?? '' );
				$count  += ec_link_page_feed_source_item_count( $link_page_id, $reference, $source, $limit );
			}
			$sections[] = array( 'sources' => $sources ) + $preset_section;
			$complete   = $complete && $count > $before;
		}
		$candidates[ $key ] = array(
			'label'    => $preset['label'],
			'sections' => $sections,
			'types'    => array_values( array_unique( $types ) ),
			'count'    => $count,
			'complete' => $complete,
		);
	}
	return $candidates;
}

/**
 * Plan the canonical layout: ensure a Links tab, add non-empty preset tabs.
 *
 * Idempotent. A preset is skipped when any of its source types is already
 * read by an existing feed section, so reruns never duplicate a tab and
 * never touch, rename or remove tabs the owner made. Call with the page
 * lock held.
 *
 * @param int   $id         Link Page ID.
 * @param array $candidates Output of ec_link_page_preset_candidates().
 * @return array|null|WP_Error Save data, or null when nothing changes.
 */
function ec_link_page_layout_plan( $id, array $candidates ) {
	$data = ec_read_link_page_persistence( $id );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$sections = (array) ec_link_page_existing_sections( $data['links'] );
	$tabs     = ec_sanitize_link_page_tabs( ec_read_link_page_tabs( $id ), $sections );
	if ( is_wp_error( $tabs ) ) {
		return $tabs;
	}
	$tabs            = is_array( $tabs ) ? $tabs : array();
	$next            = 1 + (int) get_post_meta( $id, ec_link_page_id_meta_keys()['section'], true );
	$change_tabs     = false;
	$change_sections = false;
	if ( ! $sections && ! empty( $data['links'] ) ) {
		$sections[]      = array(
			'id'            => $id . '-section-' . ( $next++ ),
			'section_title' => '',
			'links'         => $data['links'],
		);
		$change_sections = true;
	}
	if ( ! $tabs ) {
		$tabs[]      = array(
			'id'          => wp_generate_uuid4(),
			'label'       => 'Links',
			'slug'        => ec_link_page_tab_slug( 'Links', array() ),
			'section_ids' => array(),
		);
		$change_tabs = true;
	}
	$covered      = ec_link_page_covered_source_types( $sections );
	$existing_ids = array_column( $sections, 'id' );
	foreach ( $candidates as $candidate ) {
		if ( count( $tabs ) >= 20 || empty( $candidate['complete'] ) || array_intersect( $candidate['types'], $covered ) ) {
			continue;
		}
		$member_ids = array();
		foreach ( $candidate['sections'] as $preset_section ) {
			do {
				$section_id = $id . '-section-' . ( $next++ );
			} while ( in_array( $section_id, $existing_ids, true ) );
			$existing_ids[] = $section_id;
			$member_ids[]   = $section_id;
			$sections[]     = ec_link_page_preset_feed_section( $section_id, $preset_section );
		}
		$tabs[]          = array(
			'id'          => wp_generate_uuid4(),
			'label'       => $candidate['label'],
			'slug'        => ec_link_page_tab_slug( $candidate['label'], array_column( $tabs, 'slug' ) ),
			'section_ids' => $member_ids,
		);
		$covered         = array_merge( $covered, $candidate['types'] );
		$change_tabs     = true;
		$change_sections = true;
	}
	if ( ! $change_tabs && ! $change_sections ) {
		return null;
	}
	$save = array( 'tabs' => array_values( $tabs ) );
	if ( $change_sections ) {
		$save['links']      = array_values( $sections );
		$save['edit_feeds'] = true;
	}
	return $save;
}

/**
 * Build the canonical layout for a page: the shared first-claim and
 * "Set up my page" path.
 *
 * @param int $id Link Page ID.
 * @return array|true|WP_Error Saved persistence, true when nothing changed.
 */
function ec_build_link_page_layout( $id ) {
	$candidates = ec_link_page_preset_candidates( $id );
	return ec_with_link_page_storage_blog(
		static fn() => ec_with_link_page_lock_scope(
			$id,
			static function () use ( $id, $candidates ) {
				$save = ec_link_page_layout_plan( $id, $candidates );
				if ( null === $save || is_wp_error( $save ) ) {
					return $save ?? true;
				}
				return ec_save_link_page_persistence( $id, $save );
			}
		)
	);
}

/** Seed ordinary, editable tabs on eligible first claims only. */
function ec_seed_link_page_layout( $id, $owner_reference ) {
	unset( $owner_reference );
	return ec_build_link_page_layout( $id );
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
		'set-link-page-default-tab'     => array( 'Set the tab shown at the bare page URL', array( 'tab_id' => $tab ), array( 'tab_id' ) ),
		'reorder-link-page-tabs'        => array(
			'Reorder tabs',
			array(
				'tab_ids' => array(
					'type'        => 'array',
					'description' => 'All tab IDs in display order. The first collects unassigned sections and is the fallback when no default tab is set.',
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
		'setup-link-page-layout'        => array( 'Set up tabs from what the platform already knows', array(), array() ),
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
	// abilities-docs: extrachill/remove-link-page-feed-section, extrachill/set-link-page-default-tab.
	// abilities-docs: extrachill/setup-link-page-layout.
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
		'tabs'           => $tabs,
		'default_tab_id' => $data['default_tab_id'],
		'sections'       => array_map(
			static function ( $section ) use ( $link_page_id ) {
				$document = array_intersect_key( $section, array_flip( array( 'id', 'section_title', 'type', 'source_config' ) ) );
				if ( 'feed' === ( $section['type'] ?? '' ) ) {
					$document['source_status'] = ec_link_page_feed_source_statuses( $link_page_id, $section['source_config']['sources'] ?? array() );
				}
				return $document;
			},
			$sections
		),
	);
}

/**
 * Read-only status per configured source, aligned with the source list.
 *
 * Uses each source's optional `status` callback; stored state only, no fetch.
 *
 * @param int   $link_page_id Link page ID.
 * @param mixed $sources      Configured sources.
 * @return array<int, array<string, mixed>|null>
 */
function ec_link_page_feed_source_statuses( $link_page_id, $sources ) {
	$statuses = array();
	foreach ( is_array( $sources ) ? array_values( $sources ) : array() as $source ) {
		$descriptor = is_array( $source ) ? ec_link_page_section_source_registry()->get( (string) ( $source['type'] ?? '' ) ) : null;
		$status     = is_callable( $descriptor['status'] ?? null ) ? ec_invoke_link_page_section_source_callback( $descriptor['status'], array( (int) $link_page_id, $source ) ) : null;
		$statuses[] = is_array( $status ) ? $status : null;
	}
	return $statuses;
}

/** Compare two source configurations independent of key order. */
function ec_link_page_feed_source_unchanged( $source, $previous_sources ) {
	$normalize = static function ( $value ) {
		if ( is_array( $value ) ) {
			ksort( $value );
		}
		return $value;
	};
	$candidate = $normalize( $source );
	foreach ( $previous_sources as $previous ) {
		if ( $normalize( $previous ) == $candidate ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Stored integers may round-trip as numeric strings.
			return true;
		}
	}
	return false;
}

/**
 * Whether a stored source already connects the same required field values.
 *
 * Editing only optional fields (such as a label) keeps the connection, so
 * the `connect` callback is not run again.
 *
 * @param array $source           Submitted source.
 * @param array $schema           Source feed schema.
 * @param array $previous_sources Stored sources.
 * @return bool
 */
function ec_link_page_feed_source_connected( $source, $schema, $previous_sources ) {
	$required = array_keys( array_filter( $schema, static fn( $field ) => ! empty( $field['required'] ) ) );
	if ( ! $required ) {
		return false;
	}
	foreach ( $previous_sources as $previous ) {
		if ( ! is_array( $previous ) || ( $previous['type'] ?? '' ) !== ( $source['type'] ?? '' ) ) {
			continue;
		}
		$same = true;
		foreach ( $required as $key ) {
			$same = $same && isset( $previous[ $key ], $source[ $key ] ) && (string) $previous[ $key ] === (string) $source[ $key ];
		}
		if ( $same ) {
			return true;
		}
	}
	return false;
}

/**
 * Connect new or changed feed sources before a feed section save.
 *
 * Fills omitted `ui: auto` fields through each source's `auto_config`
 * callback, then runs its `connect` callback (rss feed autodiscovery).
 * Unchanged sources are kept as stored, so saving never refetches them.
 * This runs inside the save/update ability only, never during render.
 *
 * @param int   $link_page_id     Link page ID.
 * @param mixed $sources          Submitted sources.
 * @param array $previous_sources Sources currently stored on the section.
 * @return array|WP_Error Prepared sources.
 */
function ec_connect_link_page_feed_sources( $link_page_id, $sources, $previous_sources = array() ) {
	if ( ! is_array( $sources ) ) {
		return $sources;
	}
	$owner   = ec_get_link_page_owner( $link_page_id );
	$context = array(
		'link_page_id'    => (int) $link_page_id,
		'owner_reference' => is_array( $owner ) ? $owner['reference'] : '',
	);
	foreach ( $sources as $index => $source ) {
		if ( ! is_array( $source ) || ec_link_page_feed_source_unchanged( $source, $previous_sources ) ) {
			continue;
		}
		$descriptor = ec_link_page_section_source_registry()->get( (string) ( $source['type'] ?? '' ) );
		if ( ! $descriptor ) {
			continue;
		}
		$auto = array();
		foreach ( (array) ( $descriptor['feed_schema'] ?? array() ) as $key => $field ) {
			if ( 'auto' === ( $field['ui'] ?? '' ) && ! array_key_exists( $key, $source ) ) {
				$auto[ $key ] = true;
			}
		}
		if ( $auto && is_callable( $descriptor['auto_config'] ?? null ) ) {
			$resolved = ec_invoke_link_page_section_source_callback( $descriptor['auto_config'], array( $context, $source ) );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$source += array_filter( array_intersect_key( is_array( $resolved ) ? $resolved : array(), $auto ), 'is_scalar' );
		}
		if ( is_callable( $descriptor['connect'] ?? null ) && ! ec_link_page_feed_source_connected( $source, (array) ( $descriptor['feed_schema'] ?? array() ), $previous_sources ) ) {
			$source = ec_invoke_link_page_section_source_callback( $descriptor['connect'], array( $source, $context ) );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			if ( ! is_array( $source ) ) {
				return new WP_Error( 'invalid_link_page_feed_source', 'A feed source could not be connected.', array( 'status' => 400 ) );
			}
		}
		$sources[ $index ] = $source;
	}
	return $sources;
}

/** Connect a feed section ability's submitted sources outside the page lock. */
function ec_prepare_link_page_feed_section_input( $id, $name, $input ) {
	if ( ! in_array( $name, array( 'add-link-page-feed-section', 'update-link-page-feed-section' ), true ) || ! isset( $input['source_config']['sources'] ) ) {
		return $input;
	}
	$previous = array();
	if ( 'update-link-page-feed-section' === $name ) {
		$layout = ec_link_page_layout_document( $id );
		foreach ( is_array( $layout ) ? $layout['sections'] : array() as $section ) {
			if ( ( $section['id'] ?? '' ) === ( $input['section_id'] ?? null ) ) {
				$previous = (array) ( $section['source_config']['sources'] ?? array() );
			}
		}
	}
	$sources = ec_connect_link_page_feed_sources( $id, $input['source_config']['sources'], $previous );
	if ( is_wp_error( $sources ) ) {
		return $sources;
	}
	$input['source_config']['sources'] = $sources;
	return $input;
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
		return ec_link_page_editor_layout_document( $id, ec_link_page_layout_document( $id ) );
	}
	if ( 'setup-link-page-layout' === $name ) {
		// Source reads run before the page lock is taken.
		$candidates = ec_link_page_preset_candidates( $id );
		$result     = ec_with_link_page_storage_blog(
			static fn() => ec_with_link_page_lock_scope( $id, static fn() => ec_setup_link_page_layout_locked( $id, $input, $candidates ) )
		);
		return ec_link_page_editor_layout_document( $id, $result );
	}
	// Network discovery runs before the page lock is taken, never during render.
	$input = ec_prepare_link_page_feed_section_input( $id, $name, $input );
	if ( is_wp_error( $input ) ) {
		return $input;
	}
	$result = ec_with_link_page_storage_blog(
		static fn() => ec_with_link_page_lock_scope( $id, static fn() => ec_mutate_link_page_layout_locked( $id, $name, $input ) )
	);
	return ec_link_page_editor_layout_document( $id, $result, false );
}

/** Apply the canonical layout builder under the page lock. */
function ec_setup_link_page_layout_locked( $id, $input, array $candidates ) {
	$allowed = ec_can_manage_link_page_tabs( $input, 'save' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$save = ec_link_page_layout_plan( $id, $candidates );
	if ( is_wp_error( $save ) ) {
		return $save;
	}
	return null === $save ? ec_link_page_layout_document( $id ) : ec_save_link_page_layout_locked( $id, $save );
}

/**
 * Add editor-only state to a layout document.
 *
 * - `hidden_tab_ids`: tabs the public page leaves out until they have
 *   something to show.
 * - `presets`: per-preset suggestion state from ec_link_page_preset_statuses().
 *   It asks every preset source, so only the list and set-up abilities add it.
 *
 * @param int            $id           Link Page ID.
 * @param array|WP_Error $layout       Layout document.
 * @param bool           $with_presets Whether to add `presets`.
 * @return array|WP_Error
 */
function ec_link_page_editor_layout_document( $id, $layout, $with_presets = true ) {
	if ( ! is_array( $layout ) || ! isset( $layout['tabs'] ) ) {
		return $layout;
	}
	$data                     = ec_read_link_page_persistence( $id );
	$sections                 = is_wp_error( $data ) ? array() : (array) ec_link_page_existing_sections( $data['links'] );
	$layout['hidden_tab_ids'] = ec_link_page_hidden_tab_ids( $id, $layout['tabs'], $sections );
	if ( $with_presets ) {
		$layout['presets'] = ec_link_page_preset_statuses( $id, $sections );
	}
	return $layout;
}

/**
 * Suggestion state per feed preset for the editor.
 *
 * Each entry has `count` (capped at `$limit`), a plain `summary` such as
 * "3 upcoming" or "no products yet", `addable` (every section has items and no existing
 * feed section reads its sources, so "Set up my page" would add it) and, when
 * empty, an optional `action` `{ url, label }` from `ec_link_page_preset_action`.
 *
 * @param int   $id       Link Page ID.
 * @param array $sections Stored sections.
 * @param int   $limit    Items to ask each source for.
 * @return array<string, array>
 */
function ec_link_page_preset_statuses( $id, array $sections, $limit = 10 ) {
	$owner     = ec_get_link_page_owner( $id );
	$reference = is_array( $owner ) ? (string) $owner['reference'] : '';
	$presets   = ec_link_page_tab_presets();
	$covered   = ec_link_page_covered_source_types( $sections );
	$statuses  = array();
	foreach ( ec_link_page_preset_candidates( $id, $limit ) as $key => $candidate ) {
		$count   = (int) $candidate['count'];
		$phrases = (array) ( $presets[ $key ]['summary'] ?? array() ) + array(
			'none' => 'nothing yet',
			'one'  => '1 item',
			'some' => '%s items',
		);
		if ( 0 === $count ) {
			$summary = $phrases['none'];
		} elseif ( 1 === $count ) {
			$summary = $phrases['one'];
		} else {
			$summary = sprintf( $phrases['some'], $count >= $limit ? $limit . '+' : (string) $count );
		}
		$status = array(
			'count'   => $count,
			'summary' => $summary,
			'addable' => ! empty( $candidate['complete'] ) && ! array_intersect( $candidate['types'], $covered ),
		);
		if ( 0 === $count ) {
			/**
			 * Filter the action offered beside an empty preset suggestion.
			 *
			 * @param array|null $action    `{ url, label }`, or null for none.
			 * @param string     $preset    Preset key.
			 * @param string     $reference Page owner reference.
			 */
			$action = apply_filters( 'ec_link_page_preset_action', null, $key, $reference );
			$url    = is_array( $action ) ? esc_url_raw( (string) ( $action['url'] ?? '' ), array( 'http', 'https' ) ) : '';
			if ( '' !== $url && '' !== (string) ( $action['label'] ?? '' ) ) {
				$status['action'] = array(
					'url'   => $url,
					'label' => sanitize_text_field( (string) $action['label'] ),
				);
			}
		}
		$statuses[ $key ] = $status;
	}
	return $statuses;
}

/** Translate ability input into the existing composed persistence save. */
function ec_mutate_link_page_layout_locked( $id, $name, $input ) {
	$allowed = ec_can_manage_link_page_tabs( $input, 'save' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	if ( 'set-link-page-default-tab' === $name ) {
		return ec_save_link_page_layout_locked( $id, array( 'default_tab_id' => $input['tab_id'] ?? null ) );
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
		if ( '' === $label || ec_is_link_page_tool( sanitize_title( $label ) ) ) {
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
	return ec_save_link_page_layout_locked( $id, $save );
}

/** Commit changes to core layout fields and return the updated layout. */
function ec_save_link_page_layout_locked( $id, array $save ) {
	$result = ec_save_link_page_persistence_locked( $id, $save );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	ec_purge_link_page_after_mutation( $id );
	return ec_link_page_layout_document( $id );
}

/**
 * One-switch sections: owner-filled feed sources any page owner can turn on.
 *
 * These are not layout authoring, so they skip the tabs rollout gate. The
 * owner's page permission still applies. The section reads the registered
 * source when the page renders (shows from Events, products from Shop), so
 * there is nothing to type and nothing to refresh.
 */
function ec_register_link_page_source_section_abilities() {
	$link_page_id = array(
		'type'        => 'integer',
		'minimum'     => 1,
		'description' => 'Canonical Link Page post ID.',
	);
	$output       = array(
		'type'                 => 'object',
		'additionalProperties' => true,
	);
	wp_register_ability(
		'extrachill/list-link-page-source-sections',
		array(
			'label'               => 'List one-switch Link Page sections',
			'description'         => 'List the sections Extra Chill fills for a Link Page owner (such as Upcoming Shows) and whether each is on the page.',
			'category'            => 'site',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array( 'link_page_id' => $link_page_id ),
				'required'             => array( 'link_page_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => $output,
			'permission_callback' => static fn( $input ) => ec_can_manage_link_page_source_sections( $input, 'read' ),
			'execute_callback'    => 'ec_list_link_page_source_sections',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		)
	);
	wp_register_ability(
		'extrachill/set-link-page-source-section',
		array(
			'label'               => 'Turn a one-switch Link Page section on or off',
			'description'         => 'Add or remove a section Extra Chill fills for the Link Page owner, such as Upcoming Shows.',
			'category'            => 'site',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'link_page_id' => $link_page_id,
					'source'       => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => 'Source ID from list-link-page-source-sections, such as `shows`.',
					),
					'enabled'      => array(
						'type'        => 'boolean',
						'description' => 'True adds the section when the page has none for this source; false removes the source from every feed section. The response counts the items of a source just turned on.',
					),
				),
				'required'             => array( 'link_page_id', 'source', 'enabled' ),
				'additionalProperties' => false,
			),
			'output_schema'       => $output,
			'permission_callback' => static fn( $input ) => ec_can_manage_link_page_source_sections( $input, 'save' ),
			'execute_callback'    => 'ec_set_link_page_source_section',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'ec_register_link_page_source_section_abilities' );

/** Owner permission only: one-switch sections are free for every owner. */
function ec_can_manage_link_page_source_sections( $input, $operation ) {
	$prepared = ec_prepare_link_page_operation( (int) ( is_array( $input ) ? ( $input['link_page_id'] ?? 0 ) : 0 ), $operation );
	return is_wp_error( $prepared ) ? $prepared : true;
}

/**
 * Describe each one-switch source for a page.
 *
 * Listing reads stored sections only, so opening the editor never calls
 * another site. Only the source the owner just turned on is counted.
 *
 * @param int    $link_page_id Link Page ID.
 * @param string $counted      Source to count, or ''.
 * @return array{sources: array<int, array{id: string, enabled: bool, count?: int}>}|WP_Error
 */
function ec_link_page_source_sections_document( $link_page_id, $counted = '' ) {
	$data = ec_read_link_page_persistence( $link_page_id );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$owner    = ec_get_link_page_owner( $link_page_id );
	$owner    = is_array( $owner ) ? (string) $owner['reference'] : '';
	$stored   = array();
	$sections = (array) ec_link_page_existing_sections( $data['links'] );
	foreach ( $sections as $section ) {
		if ( is_array( $section ) && 'feed' === ( $section['type'] ?? '' ) ) {
			foreach ( (array) ( $section['source_config']['sources'] ?? array() ) as $source ) {
				if ( is_array( $source ) && ! isset( $stored[ (string) ( $source['type'] ?? '' ) ] ) ) {
					$stored[ (string) ( $source['type'] ?? '' ) ] = $source;
				}
			}
		}
	}
	$sources = array();
	foreach ( ec_link_page_toggle_sources() as $descriptor ) {
		$id    = $descriptor['id'];
		$entry = array(
			'id'      => $id,
			'enabled' => isset( $stored[ $id ] ),
		);
		if ( $id === $counted ) {
			// Capped at 10, like the Layout suggestions.
			$entry['count'] = ec_link_page_feed_source_item_count( $link_page_id, $owner, $stored[ $id ] ?? array( 'type' => $id ), 10 );
		}
		$sources[] = $entry;
	}
	return array( 'sources' => $sources );
}

/** Read the one-switch sections for the editor. */
function ec_list_link_page_source_sections( $input ) {
	$allowed = ec_can_manage_link_page_source_sections( $input, 'read' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	return ec_link_page_source_sections_document( (int) $input['link_page_id'] );
}

/** Turn one one-switch section on or off through the locked composed save. */
function ec_set_link_page_source_section( $input ) {
	$allowed = ec_can_manage_link_page_source_sections( $input, 'save' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$id         = (int) $input['link_page_id'];
	$type       = (string) ( $input['source'] ?? '' );
	$descriptor = null;
	foreach ( ec_link_page_toggle_sources() as $candidate ) {
		if ( $candidate['id'] === $type ) {
			$descriptor = $candidate;
		}
	}
	if ( ! $descriptor ) {
		return new WP_Error( 'invalid_link_page_source_section', 'That section can’t be turned on from here.', array( 'status' => 400 ) );
	}
	$enabled = ! empty( $input['enabled'] );
	$source  = array( 'type' => $type );
	$covered = ec_with_link_page_storage_blog(
		static function () use ( $id ) {
			$data = ec_read_link_page_persistence( $id );
			return is_wp_error( $data ) ? array() : ec_link_page_covered_source_types( (array) ec_link_page_existing_sections( $data['links'] ) );
		}
	);
	if ( $enabled && ! in_array( $type, (array) $covered, true ) ) {
		// Resolve `ui: auto` fields and connect the source before the page lock is taken.
		$prepared = ec_connect_link_page_feed_sources( $id, array( $source ) );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$source = is_array( $prepared[0] ?? null ) ? $prepared[0] : $source;
	}
	$title  = (string) ( $descriptor['display_label'] ?? $descriptor['label'] );
	$result = ec_with_link_page_storage_blog(
		static fn() => ec_with_link_page_lock_scope( $id, static fn() => ec_set_link_page_source_section_locked( $id, $source, $enabled, $title ) )
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return ec_link_page_source_sections_document( $id, $enabled ? $type : '' );
}

/**
 * Add or remove one source's section while the page lock is held.
 *
 * On: appends one feed section titled with the source's display label, unless
 * a feed section already reads the source. Off: removes the source from every
 * feed section and drops sections left with no source. Manual sections and
 * tabs are untouched; a new section shows on the first tab.
 *
 * @param int    $id      Link Page ID.
 * @param array  $source  Source configuration.
 * @param bool   $enabled Whether the section should be on the page.
 * @param string $title   Section heading for a new section.
 * @return true|WP_Error
 */
function ec_set_link_page_source_section_locked( $id, array $source, $enabled, $title ) {
	$data = ec_read_link_page_persistence( $id );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$type     = (string) $source['type'];
	$sections = (array) ec_link_page_existing_sections( $data['links'] );
	$next     = 1 + (int) get_post_meta( $id, ec_link_page_id_meta_keys()['section'], true );
	if ( ! $sections && ! empty( $data['links'] ) ) {
		$sections[] = array(
			'id'            => $id . '-section-' . ( $next++ ),
			'section_title' => '',
			'links'         => $data['links'],
		);
	}
	$covered = in_array( $type, ec_link_page_covered_source_types( $sections ), true );
	if ( $enabled === $covered ) {
		return true;
	}
	if ( $enabled ) {
		$existing_ids = array_column( $sections, 'id' );
		do {
			$section_id = $id . '-section-' . ( $next++ );
		} while ( in_array( $section_id, $existing_ids, true ) );
		$sections[] = array(
			'id'            => $section_id,
			'type'          => 'feed',
			'section_title' => $title,
			'source_config' => array( 'sources' => array( $source ) ),
			'links'         => array(),
		);
	} else {
		foreach ( $sections as $index => $section ) {
			if ( ! is_array( $section ) || 'feed' !== ( $section['type'] ?? '' ) ) {
				continue;
			}
			$kept = array_values( array_filter( (array) ( $section['source_config']['sources'] ?? array() ), static fn( $item ) => ! is_array( $item ) || ( $item['type'] ?? '' ) !== $type ) );
			if ( ! $kept ) {
				unset( $sections[ $index ] );
			} elseif ( count( $kept ) !== count( (array) $section['source_config']['sources'] ) ) {
				$sections[ $index ]['source_config']['sources'] = $kept;
			}
		}
	}
	$saved = ec_save_link_page_persistence_locked(
		$id,
		array(
			'links'      => array_values( $sections ),
			'edit_feeds' => true,
		)
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	ec_purge_link_page_after_mutation( $id );
	return true;
}
