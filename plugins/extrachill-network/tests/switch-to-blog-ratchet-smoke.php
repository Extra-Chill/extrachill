<?php
/**
 * Standalone smoke: ratchet down raw multisite switches (Refs #2690).
 *
 * Run from a monorepo checkout: php tests/switch-to-blog-ratchet-smoke.php
 * Refresh after removing calls: php tests/switch-to-blog-ratchet-smoke.php --update
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

/** Count direct calls to the WordPress function, including fully qualified calls. */
function ec_ratchet_count_switches( string $source ): int {
	if ( false === stripos( $source, 'switch_to_blog' ) ) {
		return 0;
	}

	$tokens = array_values(
		array_filter(
			PhpToken::tokenize( $source ),
			static fn ( PhpToken $token ): bool => ! $token->isIgnorable()
		)
	);
	$count = 0;

	foreach ( $tokens as $i => $token ) {
		$name = strtolower( $token->text );
		if ( ! $token->is( array( T_STRING, T_NAME_FULLY_QUALIFIED ) ) || ! in_array( $name, array( 'switch_to_blog', '\\switch_to_blog' ), true ) ) {
			continue;
		}
		if ( '(' !== ( $tokens[ $i + 1 ]->text ?? '' ) ) {
			continue;
		}

		$previous = $tokens[ $i - 1 ] ?? null;
		if ( '&' === ( $previous->text ?? '' ) && ( $tokens[ $i - 2 ] ?? null )?->is( T_FUNCTION ) ) {
			continue; // A by-reference function declaration.
		}
		if ( $previous?->is( array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ) ) ) {
			continue;
		}
		if ( '...' === ( $tokens[ $i + 2 ]->text ?? '' ) && ')' === ( $tokens[ $i + 3 ]->text ?? '' ) ) {
			continue; // A first-class callable reference, not an invocation.
		}

		++$count;
	}

	return $count;
}

/** Scan PHP files beneath each plugin and theme, pruning excluded directories. */
function ec_ratchet_scan( string $root, array $allowlist ): array {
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
				$count = ec_ratchet_count_switches( $source );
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

$update        = array( '--update' ) === $args;
$baseline_path = __DIR__ . '/fixtures/switch-to-blog-baseline.json';
$docs          = 'plugins/extrachill-network/docs/site-contracts.md';
$fixture       = 'plugins/extrachill-network/tests/fixtures/switch-to-blog-baseline.json';

try {
	$baseline = json_decode( (string) file_get_contents( $baseline_path ), false, 512, JSON_THROW_ON_ERROR );
	if ( ! is_object( $baseline->allowlist ?? null ) || ! is_object( $baseline->counts ?? null ) ) {
		throw new RuntimeException( 'Expected allowlist and counts objects in the baseline.' );
	}
	$allowlist = (array) $baseline->allowlist;
	$expected  = (array) $baseline->counts;
	foreach ( $allowlist as $path => $reason ) {
		if ( ! is_string( $reason ) || '' === trim( $reason ) || isset( $expected[ $path ] ) ) {
			throw new RuntimeException( "Invalid allowlist entry for $path (requires a reason and no baseline count)." );
		}
	}
	foreach ( $expected as $path => $count ) {
		if ( ! is_int( $count ) || $count < 1 ) {
			throw new RuntimeException( "Invalid baseline count for $path (expected a positive integer)." );
		}
	}

	$actual = ec_ratchet_scan( dirname( __DIR__, 3 ), $allowlist );
	$failed = false;
	foreach ( $actual + $expected as $path => $_ ) {
		$before = $expected[ $path ] ?? 0;
		$after  = $actual[ $path ] ?? 0;
		if ( $after > $before ) {
			fwrite( STDERR, "FAIL: $path: switch_to_blog() count increased ($before -> $after). New cross-site reads go through the owner's contract. See $docs and the allowlist in $fixture.\n" );
			$failed = true;
		} elseif ( $after < $before && ! $update ) {
			fwrite( STDERR, "FAIL: $path: switch_to_blog() count decreased ($before -> $after). Run php plugins/extrachill-network/tests/switch-to-blog-ratchet-smoke.php --update and commit the updated baseline.\n" );
			$failed = true;
		}
	}
	if ( $failed ) {
		exit( 1 );
	}

	if ( $update ) {
		$baseline->counts = (object) $actual;
		$json             = json_encode( $baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		if ( false === file_put_contents( $baseline_path, $json . "\n" ) ) {
			throw new RuntimeException( "Cannot write $fixture." );
		}
		fwrite( STDOUT, "Updated $fixture.\n" );
	} else {
		fwrite( STDOUT, sprintf( "switch_to_blog() ratchet passed: %d calls in %d non-allowlisted files.\n", array_sum( $actual ), count( $actual ) ) );
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: switch_to_blog() ratchet: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
