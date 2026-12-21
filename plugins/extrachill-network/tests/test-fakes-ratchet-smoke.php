<?php
/**
 * Standalone smoke: ratchet down hand-defined test fakes (Refs #2817, #2761).
 *
 * Run from a monorepo checkout: php tests/test-fakes-ratchet-smoke.php
 * Refresh after removing fakes: php tests/test-fakes-ratchet-smoke.php --update
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

// WP Codebox loads tests/test-*.php as PHPUnit files. Exiting there would abort the whole suite.
if ( defined( 'ABSPATH' ) ) {
	return;
}

/** Count named function declarations outside class bodies, in any namespace. */
function ec_fakes_count_functions( string $source ): int {
	if ( false === stripos( $source, 'function' ) ) {
		return 0;
	}

	$tokens = array();
	foreach ( token_get_all( $source ) as $token ) {
		if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$tokens[] = $token;
	}

	$count         = 0;
	$braces        = 0;
	$parens        = 0;
	$pending_class = null; // Paren depth of a class header whose body has not opened yet.
	$class_body    = null; // Brace depth outside the outermost open class body.
	foreach ( $tokens as $i => $token ) {
		$id   = is_array( $token ) ? $token[0] : null;
		$text = is_array( $token ) ? $token[1] : $token;
		$next = $tokens[ $i + 1 ] ?? null;

		if ( '(' === $token ) {
			++$parens;
		} elseif ( ')' === $token ) {
			--$parens;
		} elseif ( '{' === $token || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
			// Constructor arguments of an anonymous class may contain their own braces.
			if ( $pending_class === $parens && null === $class_body ) {
				$class_body    = $braces;
				$pending_class = null;
			}
			++$braces;
		} elseif ( '}' === $token ) {
			--$braces;
			if ( $class_body === $braces ) {
				$class_body = null;
			}
		}
		if ( null !== $class_body ) {
			continue;
		}

		if ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
			// Ignore Foo::class and a named argument called "class".
			if ( T_DOUBLE_COLON !== ( $tokens[ $i - 1 ][0] ?? null ) && ':' !== $next ) {
				$pending_class = $parens;
			}
			continue;
		}

		if ( T_FUNCTION !== $id ) {
			continue;
		}
		$offset = '&' === ( is_array( $next ) ? $next[1] : $next ) ? 2 : 1; // By-reference declarations.
		// The parenthesis rules out "use function name;" imports.
		if ( is_array( $tokens[ $i + $offset ] ?? null ) && '(' === ( $tokens[ $i + $offset + 1 ] ?? null ) ) {
			++$count;
		}
	}

	return $count;
}

/** Return the root bootstrap attribute of a PHPUnit config, or null when it has none. */
function ec_fakes_config_bootstrap( string $xml ): ?string {
	$previous = libxml_use_internal_errors( true );
	$root     = simplexml_load_string( $xml, SimpleXMLElement::class, LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	if ( false === $root ) {
		throw new RuntimeException( 'Invalid PHPUnit XML.' );
	}

	return isset( $root['bootstrap'] ) ? (string) $root['bootstrap'] : null;
}

/** Exercise the parsers without loading WordPress or executing the snippets. */
function ec_fakes_smoke_cases(): int {
	$cases = array(
		'comment mention'           => array( 0, '<?php // function get_option() {}' ),
		'string mention'            => array( 0, '<?php echo "function get_option() {}";' ),
		'declaration'               => array( 1, '<?php function get_option( $name ) {}' ),
		'declaration with trivia'   => array( 1, '<?php FUNCTION /* comment */ get_option /* comment */ () {}' ),
		'by-reference declaration'  => array( 1, '<?php function &get_option() {}' ),
		'guarded declaration'       => array( 1, '<?php if ( ! function_exists( "x" ) ) { function x() {} }' ),
		'declaration in function'   => array( 2, '<?php function load() { function get_option() {} }' ),
		'closure'                   => array( 0, '<?php $f = function () {}; $g = function &() {};' ),
		'arrow function'            => array( 0, '<?php $f = fn( $x ) => $x;' ),
		'function import'           => array( 0, '<?php use function Other\get_option; use function other;' ),
		'class method'              => array( 0, '<?php class A { function b() { if ( 1 ) {} } function c() {} }' ),
		'interface method'          => array( 0, '<?php interface A { function b(); }' ),
		'trait method'              => array( 0, '<?php trait A { function b() {} }' ),
		'enum method'               => array( 0, '<?php enum A: string { case B = "b"; function c() {} }' ),
		'anonymous class method'    => array( 0, '<?php $a = new class { function b() {} };' ),
		'anonymous class arguments' => array( 0, '<?php $a = new class( function () {} ) { function b() {} };' ),
		'function after class'      => array( 1, '<?php class A { function b() {} } function c() {}' ),
		'function after nested'     => array( 1, '<?php class A { function b() { return new class { function c() {} }; } function d() {} } function e() {}' ),
		'class name constant'       => array( 1, '<?php $a = A::class; if ( $a ) { function b() {} }' ),
		'interpolated braces'       => array( 1, '<?php class A { function b() { return "{$c} ${d}"; } function e() {} } function f() {}' ),
		'global namespace block'    => array( 1, '<?php namespace Fakes { class A { function b() {} } } namespace { function get_option() {} }' ),
		'namespaced declaration'    => array( 1, '<?php namespace Fakes; function get_option() {}' ),
	);
	foreach ( $cases as $label => list( $expected, $source ) ) {
		$actual = ec_fakes_count_functions( $source );
		if ( $expected !== $actual ) {
			throw new RuntimeException( "Tokenizer case $label: expected $expected, got $actual." );
		}
	}

	$configs = array(
		'root attribute'   => array( 'tests/bootstrap.php', "<?xml version=\"1.0\"?>\n<phpunit colors=\"true\"\n bootstrap='tests/bootstrap.php'/>" ),
		'no attribute'     => array( null, '<phpunit colors="true"/>' ),
		'comment mention'  => array( null, '<phpunit><!-- bootstrap="tests/bootstrap.php" --></phpunit>' ),
		'nested attribute' => array( null, '<phpunit><testsuite bootstrap="tests/bootstrap.php"/></phpunit>' ),
	);
	foreach ( $configs as $label => list( $expected, $xml ) ) {
		$actual = ec_fakes_config_bootstrap( $xml );
		if ( $expected !== $actual ) {
			throw new RuntimeException( "Config case $label: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . '.' );
		}
	}

	return count( $cases ) + count( $configs );
}

/** List files beneath a directory, pruning dependencies and symlinks. */
function ec_fakes_files( string $directory ): iterable {
	return new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			static fn ( SplFileInfo $entry ): bool => ! $entry->isLink() && ( $entry->isFile()
				|| ( $entry->isDir() && ! in_array( $entry->getFilename(), array( 'vendor', 'node_modules' ), true ) ) )
		)
	);
}

/** Read a file or fail with its repository path. */
function ec_fakes_read( string $root, string $path ): string {
	$contents = file_get_contents( "$root/$path" );
	if ( false === $contents ) {
		throw new RuntimeException( "Cannot read $path." );
	}

	return $contents;
}

/** Scan every plugin and theme. Bootstraps and configs are keyed by path. */
function ec_fakes_scan( string $root ): array {
	$self   = substr( __FILE__, strlen( $root ) + 1 );
	$result = array(
		'functions'    => array(),
		'bootstraps'   => array(),
		'host_configs' => array(),
	);
	foreach ( array( 'plugins', 'themes' ) as $group ) {
		$components = glob( "$root/$group/*", GLOB_ONLYDIR );
		if ( empty( $components ) ) {
			throw new RuntimeException( 'Run the ratchet from a full Extra Chill monorepo checkout (plugins/ and themes/ are required).' );
		}
		foreach ( $components as $component ) {
			foreach ( ec_fakes_files( $component ) as $file ) {
				$path = substr( $file->getPathname(), strlen( $root ) + 1 );

				if ( str_starts_with( $file->getPathname(), "$component/tests/" ) && 'php' === strtolower( $file->getExtension() ) && $self !== $path ) {
					$count = ec_fakes_count_functions( ec_fakes_read( $root, $path ) );
					if ( $count > 0 ) {
						$result['functions'][ $path ] = $count;
					}
				}

				if ( ! fnmatch( 'phpunit*.xml*', $file->getFilename() ) ) {
					continue;
				}
				try {
					$bootstrap = ec_fakes_config_bootstrap( ec_fakes_read( $root, $path ) );
				} catch ( RuntimeException $error ) {
					throw new RuntimeException( "$path: " . $error->getMessage() );
				}
				if ( null === $bootstrap ) {
					continue;
				}
				$result['host_configs'][ $path ] = 1;

				// Dependencies are not ours to ratchet, and exist only after an install.
				$target = realpath( $file->getPath() . '/' . $bootstrap );
				$base   = realpath( $component ) . '/';
				if ( false !== $target && is_file( $target ) && str_starts_with( $target, $base ) && ! preg_match( '#/(vendor|node_modules)/#', substr( $target, strlen( $base ) - 1 ) ) ) {
					$result['bootstraps'][ substr( $component, strlen( $root ) + 1 ) . '/' . substr( $target, strlen( $base ) ) ] = 1;
				}
			}
		}
	}
	foreach ( $result as &$entries ) {
		ksort( $entries, SORT_STRING );
	}

	return $result;
}

/** Validate the baseline and key its lists by path, matching the scan. */
function ec_fakes_parse_baseline( string $json ): array {
	$baseline = json_decode( $json, false, 512, JSON_THROW_ON_ERROR );
	if ( ! is_object( $baseline->functions ?? null ) || ! is_array( $baseline->bootstraps ?? null ) || ! is_array( $baseline->host_configs ?? null ) || ! is_object( $baseline->totals ?? null ) ) {
		throw new RuntimeException( 'Expected functions and totals objects, and bootstraps and host_configs lists, in the baseline.' );
	}
	$functions = (array) $baseline->functions;
	foreach ( $functions as $path => $count ) {
		if ( ! is_int( $count ) || $count < 1 ) {
			throw new RuntimeException( "Invalid baseline count for $path (expected a positive integer)." );
		}
	}

	return array(
		'functions'    => $functions,
		'bootstraps'   => array_fill_keys( $baseline->bootstraps, 1 ),
		'host_configs' => array_fill_keys( $baseline->host_configs, 1 ),
		'totals'       => (array) $baseline->totals,
	);
}

$args = array_slice( $argv, 1 );
if ( array() !== $args && array( '--update' ) !== $args ) {
	fwrite( STDERR, "Usage: php tests/test-fakes-ratchet-smoke.php [--update]\n" );
	exit( 2 );
}

$update        = array( '--update' ) === $args;
$baseline_path = __DIR__ . '/fixtures/test-fakes-baseline.json';
$docs          = 'plugins/extrachill-network/docs/site-contracts.md';
$fixture       = 'plugins/extrachill-network/tests/fixtures/test-fakes-baseline.json';
$lock_in       = 'Run php plugins/extrachill-network/tests/test-fakes-ratchet-smoke.php --update to lock in the improvement and commit the updated baseline.';
$labels        = array(
	'functions'    => 'global test function count',
	'bootstraps'   => 'PHPUnit bootstrap count',
	'host_configs' => 'host-mode PHPUnit config count',
);

try {
	$case_count = ec_fakes_smoke_cases();
	$actual     = ec_fakes_scan( dirname( __DIR__, 3 ) );
	$totals     = array(
		'functions'      => array_sum( $actual['functions'] ),
		'function_files' => count( $actual['functions'] ),
		'bootstraps'     => count( $actual['bootstraps'] ),
		'host_configs'   => count( $actual['host_configs'] ),
	);

	// Only the first --update may run without a baseline.
	$expected = $update && ! file_exists( $baseline_path )
		? $actual
		: ec_fakes_parse_baseline( (string) file_get_contents( $baseline_path ) );

	$failed = false;
	foreach ( $labels as $kind => $label ) {
		foreach ( $actual[ $kind ] + $expected[ $kind ] as $path => $_ ) {
			$before = $expected[ $kind ][ $path ] ?? 0;
			$after  = $actual[ $kind ][ $path ] ?? 0;
			if ( $after > $before ) {
				fwrite( STDERR, "FAIL: $path: $label increased ($before -> $after). Tests run on real WordPress via the Homeboy extension; use WP_UnitTestCase instead of fakes. See $docs.\n" );
				$failed = true;
			} elseif ( $after < $before && ! $update ) {
				fwrite( STDERR, "FAIL: $path: $label decreased ($before -> $after). $lock_in\n" );
				$failed = true;
			}
		}
	}
	if ( ! $failed && ! $update && $totals !== $expected['totals'] ) {
		fwrite( STDERR, "FAIL: $fixture: totals do not match its entries. Run php plugins/extrachill-network/tests/test-fakes-ratchet-smoke.php --update and commit the updated baseline.\n" );
		$failed = true;
	}
	if ( $failed ) {
		exit( 1 );
	}

	if ( $update ) {
		$baseline = array(
			'functions'    => (object) $actual['functions'],
			'bootstraps'   => array_keys( $actual['bootstraps'] ),
			'host_configs' => array_keys( $actual['host_configs'] ),
			'totals'       => $totals,
		);
		$json     = json_encode( $baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		if ( false === file_put_contents( $baseline_path, $json . "\n" ) ) {
			throw new RuntimeException( "Cannot write $fixture." );
		}
		fwrite( STDOUT, "Updated $fixture.\n" );
	} else {
		fwrite( STDOUT, sprintf( "Test fakes ratchet passed: %d functions in %d files; %d bootstraps; %d host-mode configs; %d parser cases.\n", $totals['functions'], $totals['function_files'], $totals['bootstraps'], $totals['host_configs'], $case_count ) );
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: test fakes ratchet: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
