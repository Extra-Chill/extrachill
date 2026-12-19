<?php
/**
 * Register the gated `news-wire.post-type` migration with Data Machine.
 *
 * The `datamachine_migrations` filter only fires from Data Machine's
 * MigrationRunner, and the callback re-checks the base class, so the
 * migration is registered only when Data Machine is active.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Append the News Wire post type migration.
 *
 * @param mixed $migrations Registered migrations.
 * @return mixed
 */
function ec_news_wire_register_migrations( $migrations ) {
	if ( ! is_array( $migrations ) || ! class_exists( '\DataMachine\Core\Database\Migrations\Migration' ) ) {
		return $migrations;
	}

	require_once __DIR__ . '/class-news-wire-post-type-migration.php';

	$migrations[] = new EC_News_Wire_Post_Type_Migration();

	return $migrations;
}
add_filter( 'datamachine_migrations', 'ec_news_wire_register_migrations' );
