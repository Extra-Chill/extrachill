<?php
/** dbDelta stand-in for the standalone Pulse smoke test. */

function dbDelta( $sql ) {
	global $wpdb;
	$wpdb->install( $sql );
}
