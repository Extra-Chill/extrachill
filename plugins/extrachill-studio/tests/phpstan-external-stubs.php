<?php
/**
 * Dev-only PHPStan/Homeboy stubs for runtime dependencies.
 *
 * wp-native-auth and the theme are not part of this component's source tree,
 * so PHPStan needs their public symbols declared somewhere. Always-loaded
 * sibling plugins come from extrachill-network/phpstan-siblings.neon. This file
 * is scanned (never loaded at runtime).
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

/** @return array<string, mixed>|null */
function wp_native_auth_verify_external_token( string $token, string $secret, int $now = 0 ) {}

/** @return string */
function wp_native_auth_sign_external_token( array $payload, string $secret ) {}

function extrachill_breadcrumbs(): void {}

// phpcs:enable
