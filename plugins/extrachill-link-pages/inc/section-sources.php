<?php
/**
 * Feed section source registry.
 *
 * A section source is registered by any owning plugin and supplies the items
 * a `feed` section lists (see feed-sections.php). Stored sections are either
 * `manual` (the owner's own links) or `feed` (sources read at render time).
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Return the append-only section source registry. */
function ec_link_page_section_source_registry() {
	static $registry = null;
	if ( null === $registry ) {
		$registry = new class() {
			/**
			 * Registered section sources keyed by id.
			 *
			 * @var array<string, array{id: string, label: string, display_label: string, feed_items: callable, order: string}>
			 */
			private $sources = array();

			public function can_register( $id, $args ) {
				if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $id ) || 'manual' === $id ) {
					return new WP_Error( 'invalid_link_page_section_source', 'The Link Page section source id is invalid.' );
				}
				if ( ! is_array( $args ) || ! isset( $args['label'] ) || ! is_string( $args['label'] ) || '' === $args['label'] || ! is_callable( $args['feed_items'] ?? null ) || ( isset( $args['order'] ) && ! in_array( $args['order'], array( 'newest', 'upcoming' ), true ) ) ) {
					return new WP_Error( 'invalid_link_page_section_source', 'The Link Page section source registration is invalid.' );
				}
				if ( ! ec_link_page_section_source_hints_valid( $args ) ) {
					return new WP_Error( 'invalid_link_page_section_source', 'The Link Page section source presentation hints are invalid.' );
				}
				return isset( $this->sources[ $id ] ) ? new WP_Error( 'duplicate_link_page_section_source', 'The Link Page section source is already registered.' ) : true;
			}

			public function register( $id, $args ) {
				$valid = $this->can_register( $id, $args );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				$this->sources[ $id ] = array(
					'id'            => $id,
					'label'         => $args['label'],
					'display_label' => is_string( $args['display_label'] ?? null ) && '' !== $args['display_label'] ? $args['display_label'] : $args['label'],
					'feed_items'    => $args['feed_items'] ?? null,
					'feed_schema'   => $args['feed_schema'] ?? null,
					// Feed item order: `newest` (default) sorts newest first; `upcoming` sorts soonest first and drops past items.
					'order'         => $args['order'] ?? 'newest',
					'icon'          => (string) ( $args['icon'] ?? '' ),
					'description'   => (string) ( $args['description'] ?? '' ),
					'auto_config'   => $args['auto_config'] ?? null,
					'connect'       => $args['connect'] ?? null,
					'status'        => $args['status'] ?? null,
				);
				return true;
			}

			public function get( $id ) {
				return $this->sources[ $id ] ?? null;
			}

			public function snapshot() {
				$sources = array_values( $this->sources );
				usort(
					$sources,
					static function ( $left, $right ) {
						return strcmp( $left['id'], $right['id'] );
					}
				);
				return $sources;
			}
		};
	}
	return $registry;
}

/**
 * Validate optional, source-agnostic presentation hints and save-time hooks.
 *
 * - `icon`: Font Awesome class list (e.g. `fas fa-rss`) for the decorative
 *   icon on the editor's source card. No emoji glyphs in front-end UI.
 * - `description`: one-line explanation shown on the source card.
 * - `feed_schema[field].label`: human label for the field's input.
 * - `feed_schema[field].ui`: `auto` (resolved server-side by `auto_config`
 *   when omitted) or `hidden` (managed by `connect`); neither is rendered.
 * - `auto_config`: callable( $context, $source ) returning values for omitted
 *   `ui: auto` fields, run when a feed section is saved.
 * - `connect`: callable( $source, $context ) returning the source to store or
 *   a WP_Error, run when a feed section is saved with a new or changed source.
 * - `status`: callable( $link_page_id, $source ) returning a read-only status
 *   array for the editor, or null.
 *
 * @param array $args Registration arguments.
 * @return bool
 */
function ec_link_page_section_source_hints_valid( $args ) {
	$limits = array(
		'icon'        => 64,
		'description' => 300,
	);
	foreach ( $limits as $key => $max ) {
		if ( isset( $args[ $key ] ) && ( ! is_string( $args[ $key ] ) || strlen( $args[ $key ] ) > $max ) ) {
			return false;
		}
	}
	foreach ( array( 'auto_config', 'connect', 'status' ) as $key ) {
		if ( isset( $args[ $key ] ) && ! is_callable( $args[ $key ] ) ) {
			return false;
		}
	}
	if ( isset( $args['feed_schema'] ) ) {
		if ( ! is_array( $args['feed_schema'] ) ) {
			return false;
		}
		foreach ( $args['feed_schema'] as $field ) {
			if ( ! is_array( $field ) || ( isset( $field['label'] ) && ! is_string( $field['label'] ) ) || ( isset( $field['ui'] ) && ! in_array( $field['ui'], array( 'auto', 'hidden' ), true ) ) ) {
				return false;
			}
		}
	}
	return true;
}

/** Return a source descriptor's presentation hints for the editor, without callables. */
function ec_link_page_section_source_editor_descriptor( $source ) {
	return array(
		'id'          => $source['id'],
		'label'       => $source['label'],
		'icon'        => (string) ( $source['icon'] ?? '' ),
		'description' => (string) ( $source['description'] ?? '' ),
		'feed_schema' => is_array( $source['feed_schema'] ?? null ) ? $source['feed_schema'] : array(),
	);
}

/** Register a push-based section source. */
function ec_register_link_page_section_source( $id, $args ) {
	return ec_link_page_section_source_registry()->register( $id, $args );
}

/** Preflight a section source registration without mutating the registry. */
function ec_can_register_link_page_section_source( $id, $args ) {
	return ec_link_page_section_source_registry()->can_register( $id, $args );
}

/** Invoke a section source callback without allowing context leakage. */
function ec_invoke_link_page_section_source_callback( $callback, $arguments ) {
	$blog_id  = get_current_blog_id();
	$stack    = isset( $GLOBALS['_wp_switched_stack'] ) && is_array( $GLOBALS['_wp_switched_stack'] ) ? $GLOBALS['_wp_switched_stack'] : array();
	$switched = ! empty( $GLOBALS['switched'] );
	$result   = null;
	$error    = null;
	try {
		$result = call_user_func_array( $callback, $arguments );
	} catch ( Throwable $throwable ) {
		$error = new WP_Error( 'link_page_section_source_exception', 'A Link Page section source failed.' );
	}
	$restored = ec_restore_link_page_owner_provider_context( $blog_id, $stack, $switched );
	if ( ! $restored ) {
		return new WP_Error( 'link_page_section_source_context_leak', 'A Link Page section source did not restore the storage context.' );
	}
	return $error ? $error : $result;
}
