<?php
/**
 * Run the News Wire filter behavior tests under node.
 *
 * Run with: php tests/smoke-news-wire-filters-js.php
 */

// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_passthru -- Standalone CLI harness.
passthru( 'node ' . escapeshellarg( __DIR__ . '/NewsWireFiltersJsTest.js' ), $status );
exit( $status );
