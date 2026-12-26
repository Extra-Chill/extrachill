<?php
/**
 * Standalone smoke: ratchet down multisite switches and cross-site table names (Refs #2690).
 *
 * Run from a monorepo checkout: php tests/switch-to-blog-ratchet-smoke.php
 * Refresh after removing calls: php tests/switch-to-blog-ratchet-smoke.php --update
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

/**
 * Count calls to any of the named functions, or methods when $methods is true.
 *
 * Functions count only when called directly; methods count on any object, such
 * as $wpdb or $this->wpdb. Names are lowercase.
 */
function ec_ratchet_count_calls( string $source, array $names, bool $methods = false ): int {
	$mentioned = array_filter( $names, static fn ( string $name ): bool => false !== stripos( $source, $name ) );
	if ( array() === $mentioned ) {
		return 0;
	}

	$tokens = array();
	foreach ( token_get_all( $source ) as $token ) {
		if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$tokens[] = $token;
	}

	$count = 0;
	foreach ( $tokens as $i => $token ) {
		if ( ! is_array( $token ) || T_STRING !== $token[0] || ! in_array( strtolower( $token[1] ), $names, true ) ) {
			continue;
		}
		if ( '(' !== ( $tokens[ $i + 1 ] ?? null ) ) {
			continue;
		}

		$previous  = $tokens[ $i - 1 ] ?? null;
		$on_object = is_array( $previous ) && in_array( $previous[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true );
		if ( $methods !== $on_object ) {
			continue;
		}
		if ( '&' === ( is_array( $previous ) ? $previous[1] : $previous ) && T_FUNCTION === ( $tokens[ $i - 2 ][0] ?? null ) ) {
			continue; // A by-reference function declaration.
		}
		if ( is_array( $previous ) && in_array( $previous[0], array( T_FUNCTION, T_NEW, T_DOUBLE_COLON ), true ) ) {
			continue;
		}
		$argument = $tokens[ $i + 2 ] ?? null;
		if ( is_array( $argument ) && T_ELLIPSIS === $argument[0] && ')' === ( $tokens[ $i + 3 ] ?? null ) ) {
			continue; // A first-class callable reference, not an invocation.
		}

		++$count;
	}

	return $count;
}

/** Exercise the tokenizer without loading WordPress or executing the snippets. */
function ec_ratchet_smoke_cases( array $ratchets ): int {
	$cases = array(
		'comment mention'          => array( 0, '<?php // switch_to_blog() does not load plugins.' ),
		'docblock mention'         => array( 0, '<?php /** Use ec_with_blog() instead. */' ),
		'string mention'           => array( 0, '<?php echo "switch_to_blog() or ec_with_blog()";' ),
		'raw switch'               => array( 1, '<?php switch_to_blog( 2 );' ),
		'wrapper call'             => array( 1, '<?php ec_with_blog( 2, $callback );' ),
		'call with trivia'         => array( 1, '<?php EC_WITH_BLOG /* comment */ ( 2, $callback );' ),
		'function declaration'     => array( 0, '<?php function ec_with_blog( $blog_id, $callback ) {}' ),
		'by-reference declaration' => array( 0, '<?php function &ec_with_blog() {}' ),
		'method call'              => array( 0, '<?php $other->ec_with_blog( 2 );' ),
		'nullsafe method call'     => array( 0, '<?php $other?->switch_to_blog( 2 );' ),
		'static method call'       => array( 0, '<?php Other::switch_to_blog( 2 );' ),
		'callable reference'       => array( 0, '<?php $callback = ec_with_blog(...);' ),
	);
	$prefix_cases = array(
		'prefix call'               => array( 1, '<?php $wpdb->get_blog_prefix( 7 );' ),
		'prefix call on a property' => array( 1, '<?php $this->wpdb?->GET_BLOG_PREFIX /* comment */ ( 7 );' ),
		'prefix call in a string'   => array( 1, '<?php $sql = "SELECT 1 FROM {$wpdb->get_blog_prefix( 7 )}posts";' ),
		'prefix mentions'           => array( 0, '<?php /** get_blog_prefix() */ echo "$wpdb->get_blog_prefix()"; // get_blog_prefix()' ),
		'prefix declaration'        => array( 0, '<?php class DB { function get_blog_prefix() {} }' ),
		'prefix callable reference' => array( 0, '<?php $callback = $wpdb->get_blog_prefix(...);' ),
	);
	foreach ( array( 'blog switch' => $cases, 'get_blog_prefix' => $prefix_cases ) as $name => $group ) {
		foreach ( $group as $label => list( $expected, $source ) ) {
			$actual = $ratchets[ $name ]['counter']( $source );
			if ( $expected !== $actual ) {
				throw new RuntimeException( "Tokenizer case $label: expected $expected, got $actual." );
			}
		}
	}

	return count( $cases ) + count( $prefix_cases );
}

/** Scan PHP files beneath each plugin and theme, pruning excluded directories. */
function ec_ratchet_scan( string $root, array $allowlist, callable $counter ): array {
	$counts = array();
	foreach ( array( 'plugins', 'themes' ) as $group ) {
		$components = glob( "$root/$group/*", GLOB_ONLYDIR );
		if ( empty( $components ) ) {
			throw new RuntimeException( 'Run the ratchet from a full Extra Chill monorepo checkout (plugins/ and themes/ are required).' );
		}
		foreach ( $components as $component ) {
			$entries = new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $component, FilesystemIterator::SKIP_DOTS ),
				static fn ( SplFileInfo $entry ): bool => ! $entry->isLink() && ( $entry->isDir()
					? ! in_array( $entry->getFilename(), array( 'vendor', 'node_modules', 'tests', 'build' ), true )
					: $entry->isFile() && 'php' === strtolower( $entry->getExtension() ) )
			);
			foreach ( new RecursiveIteratorIterator( $entries ) as $file ) {
				$path = substr( $file->getPathname(), strlen( $root ) + 1 );
				if ( isset( $allowlist[ $path ] ) ) {
					continue;
				}
				$source = file_get_contents( $file->getPathname() );
				if ( false === $source ) {
					throw new RuntimeException( "Cannot read $path." );
				}
				$count = $counter( $source );
				if ( $count > 0 ) {
					$counts[ $path ] = $count;
				}
			}
		}
	}
	ksort( $counts, SORT_STRING );

	return $counts;
}

$args = array_slice( $argv, 1 );
if ( array() !== $args && array( '--update' ) !== $args ) {
	fwrite( STDERR, "Usage: php tests/switch-to-blog-ratchet-smoke.php [--update]\n" );
	exit( 2 );
}

$update   = array( '--update' ) === $args;
$docs     = 'plugins/extrachill-network/docs/site-contracts.md';
$ratchets = array(
	'blog switch'     => array(
		'file'    => 'switch-to-blog-baseline.json',
		'counter' => static fn ( string $source ): int => ec_ratchet_count_calls( $source, array( 'switch_to_blog', 'ec_with_blog' ) ),
		'advice'  => "New cross-site reads go through the owner's contract.",
	),
	'get_blog_prefix' => array(
		'file'    => 'get-blog-prefix-baseline.json',
		'counter' => static fn ( string $source ): int => ec_ratchet_count_calls( $source, array( 'get_blog_prefix' ), true ),
		'advice'  => "SQL that joins another site's tables gets their names from the owner's contract.",
	),
);

try {
	$case_count = ec_ratchet_smoke_cases( $ratchets );
	$failed     = false;
	$results    = array();

	foreach ( $ratchets as $name => $ratchet ) {
		$fixture  = 'plugins/extrachill-network/tests/fixtures/' . $ratchet['file'];
		$baseline = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/' . $ratchet['file'] ), false, 512, JSON_THROW_ON_ERROR );
		if ( ! is_object( $baseline->allowlist ?? null ) || ! is_object( $baseline->counts ?? null ) ) {
			throw new RuntimeException( "Expected allowlist and counts objects in $fixture." );
		}
		$allowlist = (array) $baseline->allowlist;
		$expected  = (array) $baseline->counts;
		foreach ( $allowlist as $path => $reason ) {
			if ( ! is_string( $reason ) || '' === trim( $reason ) || isset( $expected[ $path ] ) ) {
				throw new RuntimeException( "Invalid allowlist entry for $path in $fixture (requires a reason and no baseline count)." );
			}
		}
		foreach ( $expected as $path => $count ) {
			if ( ! is_int( $count ) || $count < 1 ) {
				throw new RuntimeException( "Invalid baseline count for $path in $fixture (expected a positive integer)." );
			}
		}

		$actual = ec_ratchet_scan( dirname( __DIR__, 3 ), $allowlist, $ratchet['counter'] );
		foreach ( $actual + $expected as $path => $_ ) {
			$before = $expected[ $path ] ?? 0;
			$after  = $actual[ $path ] ?? 0;
			if ( $after > $before ) {
				fwrite( STDERR, "FAIL: $path: $name count increased ($before -> $after). {$ratchet['advice']} See $docs and the allowlist in $fixture.\n" );
				$failed = true;
			} elseif ( $after < $before && ! $update ) {
				fwrite( STDERR, "FAIL: $path: $name count decreased ($before -> $after). Run php plugins/extrachill-network/tests/switch-to-blog-ratchet-smoke.php --update and commit the updated baseline.\n" );
				$failed = true;
			}
		}
		$results[ $name ] = array( $fixture, $baseline, $actual );
	}
	if ( $failed ) {
		exit( 1 );
	}

	foreach ( $results as $name => list( $fixture, $baseline, $actual ) ) {
		if ( ! $update ) {
			fwrite( STDOUT, sprintf( "%s ratchet passed: %d calls in %d non-allowlisted files.\n", 'blog switch' === $name ? 'Blog switch' : $name, array_sum( $actual ), count( $actual ) ) );
			continue;
		}
		$baseline->counts = (object) $actual;
		$json             = json_encode( $baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		if ( false === file_put_contents( dirname( __DIR__, 3 ) . "/$fixture", $json . "\n" ) ) {
			throw new RuntimeException( "Cannot write $fixture." );
		}
		fwrite( STDOUT, "Updated $fixture.\n" );
	}
	fwrite( STDOUT, "Tokenizer cases passed: $case_count.\n" );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: cross-site ratchet: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
