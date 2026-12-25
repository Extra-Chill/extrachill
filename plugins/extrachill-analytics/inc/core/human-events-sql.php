<?php
/**
 * Shared read-side human-event filter.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Build a bot-exclusion predicate, keeping unclassified legacy rows as human.
 *
 * Missing keys remain eligible (issues #85/#87). The value is compared as text
 * because engines disagree on a JSON value as a SQL boolean: MySQL 8 counts JSON
 * false as true, and some MariaDB versions count JSON true as false.
 *
 * @param string $table_alias Optional code-defined SQL table alias.
 * @return string SQL WHERE fragment with no value placeholders.
 * @throws InvalidArgumentException When the alias is not a SQL identifier.
 */
function extrachill_analytics_human_events_sql( $table_alias = '' ) {
	if ( '' !== $table_alias && ! preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table_alias ) ) {
		throw new InvalidArgumentException( 'Invalid analytics table alias.' );
	}

	$column = '' === $table_alias ? 'event_data' : $table_alias . '.event_data';

	return "COALESCE(CAST(JSON_EXTRACT({$column}, '$.is_bot') AS CHAR), 'false') NOT IN ('true', '1')";
}
