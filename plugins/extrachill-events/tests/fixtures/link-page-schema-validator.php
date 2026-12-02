<?php
/**
 * Minimal JSON-schema validator for Link Page ability output fixtures.
 *
 * Mirrors the closed-object (additionalProperties: false) semantics the core
 * Abilities runner enforces, so drift between ec_read_link_page() and the
 * Events output schema fails in tests instead of production.
 *
 * @package ExtraChillEvents
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO

function link_page_fixture_schema_valid( $value, array $schema ): bool {
	if ( isset( $schema['oneOf'] ) ) {
		$matches = array_filter(
			$schema['oneOf'],
			static function ( $candidate ) use ( $value ) {
				return link_page_fixture_schema_valid( $value, $candidate );
			}
		);
		return 1 === count( $matches );
	}
	$type = $schema['type'] ?? null;
	if ( 'object' === $type ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( array_diff( $schema['required'] ?? array(), array_keys( $value ) ) ) {
			return false;
		}
		if ( false === ( $schema['additionalProperties'] ?? true ) && array_diff( array_keys( $value ), array_keys( $schema['properties'] ?? array() ) ) ) {
			return false;
		}
		foreach ( $value as $key => $child ) {
			if ( isset( $schema['properties'][ $key ] ) && ! link_page_fixture_schema_valid( $child, $schema['properties'][ $key ] ) ) {
				return false;
			}
		}
	} elseif ( 'array' === $type ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $child ) {
			if ( ! link_page_fixture_schema_valid( $child, $schema['items'] ) ) {
				return false;
			}
		}
	} elseif ( 'string' === $type && ! is_string( $value ) ) {
		return false;
	} elseif ( 'integer' === $type && ! is_int( $value ) ) {
		return false;
	} elseif ( 'boolean' === $type && ! is_bool( $value ) ) {
		return false;
	}
	return ! isset( $schema['enum'] ) || in_array( $value, $schema['enum'], true );
}
