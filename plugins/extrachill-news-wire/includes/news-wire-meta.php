<?php
/**
 * News Wire post meta.
 *
 * Structured fields for news_wire posts: release details, the credit shown to
 * readers ("Via {name}, {org}"), and linked events-site event IDs.
 *
 * Source provenance stays in Data Machine's own meta (see docs/provenance.md);
 * these fields are editorial, not origin tracking.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/core/post-types.php';

/**
 * Allowed values for ec_wire_release_type.
 *
 * @return string[]
 */
function ec_news_wire_release_types() {
	return array( 'single', 'ep', 'album', 'video', 'other' );
}

/**
 * Meta definitions for news_wire, key => register_post_meta() arguments.
 *
 * @return array<string,array<string,mixed>>
 */
function ec_news_wire_meta_definitions() {
	$text = array(
		'type'              => 'string',
		'single'            => true,
		'show_in_rest'      => true,
		'default'           => '',
		'sanitize_callback' => 'sanitize_text_field',
	);

	return array(
		'ec_wire_release_title' => array_merge( $text, array( 'description' => __( 'Title of the release the story covers.', 'extrachill' ) ) ),
		'ec_wire_release_type'  => array_merge(
			$text,
			array(
				'description'       => __( 'Release format: single, ep, album, video, or other.', 'extrachill' ),
				'sanitize_callback' => 'ec_news_wire_sanitize_release_type',
				'show_in_rest'      => array(
					'schema' => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), ec_news_wire_release_types() ),
					),
				),
			)
		),
		'ec_wire_release_date'  => array_merge( $text, array( 'description' => __( 'Release date (Y-m-d).', 'extrachill' ) ) ),
		'ec_wire_label'         => array_merge( $text, array( 'description' => __( 'Record label.', 'extrachill' ) ) ),
		'ec_wire_credit_name'   => array_merge( $text, array( 'description' => __( 'Credited person shown as "Via {name}, {org}".', 'extrachill' ) ) ),
		'ec_wire_credit_org'    => array_merge( $text, array( 'description' => __( 'Credited organization shown as "Via {name}, {org}".', 'extrachill' ) ) ),
		'ec_wire_event_ids'     => array(
			'type'              => 'array',
			'single'            => true,
			'default'           => array(),
			'description'       => __( 'Events-site event IDs the story covers.', 'extrachill' ),
			'sanitize_callback' => 'ec_news_wire_sanitize_event_ids',
			'show_in_rest'      => array(
				'schema' => array(
					'type'  => 'array',
					'items' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			),
		),
	);
}

/**
 * Register the news_wire post meta.
 *
 * @return void
 */
function ec_news_wire_register_post_meta() {
	foreach ( ec_news_wire_meta_definitions() as $key => $args ) {
		register_post_meta( EC_NEWS_WIRE_POST_TYPE, $key, $args );
	}
}
add_action( 'init', 'ec_news_wire_register_post_meta', 5 );

/**
 * Sanitize ec_wire_release_type to an allowed value or ''.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function ec_news_wire_sanitize_release_type( $value ) {
	$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';

	return in_array( $value, ec_news_wire_release_types(), true ) ? $value : '';
}

/**
 * Sanitize ec_wire_event_ids to unique positive integers.
 *
 * @param mixed $value Raw value.
 * @return int[]
 */
function ec_news_wire_sanitize_event_ids( $value ) {
	if ( ! is_array( $value ) ) {
		$value = is_scalar( $value ) && '' !== (string) $value ? explode( ',', (string) $value ) : array();
	}

	$ids = array();
	foreach ( $value as $id ) {
		$id = is_scalar( $id ) ? (int) $id : 0;
		if ( $id > 0 ) {
			$ids[] = $id;
		}
	}

	return array_values( array_unique( $ids ) );
}

/**
 * The visible credit line for a post, or '' when no credit is set.
 *
 * @param int $post_id Post ID.
 * @return string Plain text, e.g. "Via Jane Doe, Pitchfork".
 */
function ec_news_wire_get_credit_line( $post_id ) {
	$parts = array();
	foreach ( array( 'ec_wire_credit_name', 'ec_wire_credit_org' ) as $key ) {
		$value = trim( (string) get_post_meta( (int) $post_id, $key, true ) );
		if ( '' !== $value ) {
			$parts[] = $value;
		}
	}

	if ( empty( $parts ) ) {
		return '';
	}

	/* translators: %s: credited name and/or organization. */
	return sprintf( __( 'Via %s', 'extrachill' ), implode( ', ', $parts ) );
}

/**
 * Render the credit line on a single wire post. Theme classes only.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function ec_news_wire_render_credit( $post_id ) {
	$credit = ec_news_wire_get_credit_line( $post_id );
	if ( '' === $credit ) {
		return;
	}

	echo '<p class="below-entry-meta ec-edge-gutter" data-news-wire-credit>' . esc_html( $credit ) . '</p>';
}
