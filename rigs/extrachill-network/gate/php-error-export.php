<?php
/**
 * Journey PHP error log export (extrachill#2916). Run through
 * `wordpress.run-php bootstrap=none` after each journey, never deployed.
 *
 * Prints wp-content/debug.log (written by php-error-log.php) as one
 * EXTRACHILL_PHP_ERROR_LOG:<base64 JSON> line with the distinct PHP fatals,
 * each with its count, and the log text. WordPress is not loaded, so the log
 * can still be read when WordPress itself is what broke.
 *
 * Journey artifacts are public and WP Codebox does not redact step output, so
 * credentials are removed here, before anything leaves the sandbox. The log
 * text is bounded: the start and end are kept and the middle is dropped.
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- runs without WordPress.

if ( ! function_exists( 'ec_rig_redact_log_line' ) ) {
	/**
	 * Remove credentials from one log line.
	 *
	 * @param string $line Log line.
	 * @return string
	 */
	function ec_rig_redact_log_line( $line ) {
		$secret = '[redacted]';
		$rules  = array(
			// Quoted stack-frame arguments: any function can receive a password.
			'/^#\d+ .*$/'                  => static fn( $frame ) => preg_replace( "/'[^']*'/", "'...'", $frame[0] ),
			// Values in a failed query, which can be hashes or session data.
			'/\bfor query .*$/i'           => static fn( $query ) => preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/", "'?'", $query[0] ),
			// HTTP credential headers, to the end of the line.
			'/\b((?:proxy-)?authorization|(?:set-)?cookie)(["\']?\s*(?:=>?|:(?!:))\s*).+$/i' => '$1$2' . $secret,
			'/\b(Bearer|Basic)\s+[\w.~+\/=-]{8,}/i' => '$1 ' . $secret,
			// Credentials with a recognizable shape.
			'/\b(?:(?:sk|rk|pk)_(?:live|test)_\w+|whsec_\w+|sk-[\w-]{20,}|github_pat_\w+|gh[pousr]_\w{20,}|xox[baprs]-[\w-]+|AKIA[0-9A-Z]{16}|eyJ[\w-]+\.[\w-]+\.[\w-]*)/' => $secret,
			'#(://)[^/\s:@]+:[^/\s@]+@#'   => '$1' . $secret . '@',
			'/([?&](?:key|code|state|login|email|sig|signature)=)[^&\s"\'<>]+/i' => '$1' . $secret,
			// name=value, name: value, "name":"value" and [name] => value. `::` is a method call.
			'/([\w-]*(?:passw(?:or)?d|user_pass|pwd|secret|token|nonce|credential|cookie|api[_-]?key|private[_-]?key|session[_-]?id|wordpress_logged_in|wordpress_sec)[\w-]*[\\\\"\'\]]*\s*(?:=>?|:(?!:))\s*)(?:\\\\*"[^"]*"|\\\\*\'[^\']*\'|[^\s&,;"\'<>)\]]+)/i' => '$1' . $secret,
		);
		foreach ( $rules as $pattern => $replacement ) {
			$redacted = $replacement instanceof Closure
				? preg_replace_callback( $pattern, $replacement, $line )
				: preg_replace( $pattern, $replacement, $line );
			if ( null === $redacted ) {
				return '[line dropped: it could not be redacted]';
			}
			$line = $redacted;
		}
		return $line;
	}
}

$ec_log_path  = $ec_log_path ?? '/wordpress/wp-content/debug.log';
$ec_log_half  = 128 * 1024; // Kept from each end of the log.
$ec_log_line  = 4096;       // Longest line kept.
$ec_log_bytes = 0;
$ec_log_head  = '';
$ec_log_tail  = array();
$ec_log_kept  = 0;
$ec_log_drop  = 0;
$ec_fatals    = array();

$ec_log_handle = is_file( $ec_log_path ) ? fopen( $ec_log_path, 'rb' ) : false;
// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- line reader.
while ( $ec_log_handle && false !== ( $ec_raw = fgets( $ec_log_handle ) ) ) {
	$ec_log_bytes += strlen( $ec_raw );
	$ec_text       = ec_rig_redact_log_line( rtrim( $ec_raw, "\r\n" ) );
	if ( strlen( $ec_text ) > $ec_log_line ) {
		$ec_text = substr( $ec_text, 0, $ec_log_line ) . ' [line cut]';
	}
	if ( preg_match( '/PHP (?:Fatal|Parse|Recoverable fatal) error.*/i', $ec_text, $ec_match ) ) {
		$ec_key = substr( $ec_match[0], 0, 500 );
		if ( isset( $ec_fatals[ $ec_key ] ) || count( $ec_fatals ) < 50 ) {
			$ec_fatals[ $ec_key ] = ( $ec_fatals[ $ec_key ] ?? 0 ) + 1;
		}
	}
	$ec_text .= "\n";
	if ( ! $ec_log_tail && strlen( $ec_log_head ) + strlen( $ec_text ) <= $ec_log_half ) {
		$ec_log_head .= $ec_text;
		continue;
	}
	$ec_log_tail[] = $ec_text;
	$ec_log_kept  += strlen( $ec_text );
	while ( $ec_log_kept > $ec_log_half ) {
		$ec_log_kept -= strlen( $ec_log_tail[ array_key_first( $ec_log_tail ) ] );
		unset( $ec_log_tail[ array_key_first( $ec_log_tail ) ] );
		++$ec_log_drop;
	}
}
if ( $ec_log_handle ) {
	fclose( $ec_log_handle );
}

$ec_export = array(
	'exists' => false !== $ec_log_handle,
	'bytes'  => $ec_log_bytes,
	'fatals' => array_map(
		static fn( $message, $count ) => array(
			'message' => (string) $message,
			'count'   => $count,
		),
		array_keys( $ec_fatals ),
		$ec_fatals
	),
	'log'    => $ec_log_head . ( $ec_log_drop ? "[... {$ec_log_drop} lines dropped ...]\n" : '' ) . implode( '', $ec_log_tail ),
);
echo "\nEXTRACHILL_PHP_ERROR_LOG:" . base64_encode( (string) json_encode( $ec_export, JSON_INVALID_UTF8_SUBSTITUTE ) ) . "\n";
