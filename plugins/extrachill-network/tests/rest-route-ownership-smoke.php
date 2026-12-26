<?php
/**
 * Standalone smoke: extrachill-api registers every REST route (Refs #2764, #2690).
 *
 * Run: php tests/rest-route-ownership-smoke.php
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

// Exiting inside a loaded WordPress would abort the whole suite.
if ( defined( 'ABSPATH' ) ) {
	return;
}

/** Finds register_rest_route() calls outside extrachill-api. */
final class Rest_Route_Ownership {
	/** Where every route belongs. */
	private const OWNER = 'plugins/extrachill-api/';

	/** Directories that hold no shipped source, at any depth. */
	private const EXCLUDED = array( 'tests', 'vendor', 'node_modules', 'build', 'stubs' );

	/** Files that may call register_rest_route(), with their exact call count and the reason. */
	private const ALLOWED = array(
		// Permanent.
		'plugins/extrachill-network/inc/core/frontend-path-resolver.php'         => array( 1, 'Internal cross-site transport that extrachill-api itself depends on.' ),
		// Moving to extrachill-api.
		'plugins/extrachill-ai-adventure/extrachill-ai-adventure.php'            => array( 1, 'To be moved under #2764.' ),
		'plugins/extrachill-newsletter/inc/core/delegated-campaign-dispatch.php' => array( 1, 'To be moved under #2764.' ),
		'plugins/extrachill-studio/inc/compose/rest.php'                         => array( 5, 'To be moved under #2764.' ),
		'plugins/extrachill-studio/inc/transcription/callback.php'               => array( 1, 'To be moved under #2764.' ),
		'plugins/extrachill-studio/inc/transcription/persist.php'                => array( 1, 'To be moved under #2764.' ),
	);

	/** Return the line of each call, ignoring comments, strings, declarations and methods. */
	public static function calls( string $source ): array {
		$tokens = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$tokens[] = $token;
			}
		}

		$lines = array();
		foreach ( $tokens as $i => $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true )
				&& 'register_rest_route' === strtolower( ltrim( $token[1], '\\' ) )
				&& '(' === ( $tokens[ $i + 1 ] ?? null )
				&& ! in_array( $tokens[ $i - 1 ][0] ?? null, array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
				$lines[] = $token[2];
			}
		}

		return $lines;
	}

	/** Whether a repository path is outside shipped source. Only a component's root tools/ is; inc/tools/ ships. */
	private static function is_excluded( string $path ): bool {
		$parts = explode( '/', $path );

		return 'tools' === ( $parts[2] ?? null ) || array() !== array_intersect( $parts, self::EXCLUDED );
	}

	/**
	 * Compare the calls in the sources with the allowlist, in both directions.
	 *
	 * @param array<string, string>            $sources PHP source by repository path.
	 * @param array<string, array{int, string}> $allowed Call count and reason by path.
	 * @return string[] One message per file that differs.
	 */
	public static function failures( array $sources, array $allowed ): array {
		$found = array();
		foreach ( $sources as $path => $source ) {
			$lines = str_starts_with( $path, self::OWNER ) || self::is_excluded( $path ) ? array() : self::calls( $source );
			if ( array() !== $lines ) {
				$found[ $path ] = $lines;
			}
		}

		$messages = array();
		foreach ( $found + $allowed as $path => $_ ) {
			$lines    = $found[ $path ] ?? array();
			$expected = $allowed[ $path ][0] ?? 0;
			if ( count( $lines ) > $expected ) {
				$messages[] = sprintf( '%s: %d register_rest_route() calls, %d allowed (lines %s). Register the route in plugins/extrachill-api/inc/routes/.', $path, count( $lines ), $expected, implode( ', ', $lines ) );
			} elseif ( count( $lines ) < $expected ) {
				$messages[] = sprintf( '%s: %d register_rest_route() calls, %d allowed. Lower or remove its ALLOWED entry.', $path, count( $lines ), $expected );
			}
		}

		return $messages;
	}

	/** Check this checkout. */
	public static function check( string $root ): array {
		return self::failures( self::sources( $root ), self::ALLOWED );
	}

	/** Exercise the rules on inline sources, without executing them. */
	public static function run_cases(): int {
		$call  = "<?php register_rest_route( 'a', '/b', array() );";
		$calls = array(
			'plain call'              => array( 1, $call ),
			'qualified, any case'     => array( 1, '<?php namespace X; \Register_Rest_Route( $a );' ),
			'comment inside the call' => array( 1, '<?php register_rest_route /* a */ ( $a );' ),
			'every call'              => array( 2, '<?php function f() { register_rest_route( $a ); register_rest_route( $b ); }' ),
			'comments and strings'    => array( 0, "<?php // register_rest_route( \$a )\n/** register_rest_route( \$a ) */ \$b = 'register_rest_route( 1 )';" ),
			'existence check'         => array( 0, "<?php function_exists( 'register_rest_route' );" ),
			'declaration and methods' => array( 0, '<?php function register_rest_route() {} $a->register_rest_route( 1 ); A::register_rest_route( 1 );' ),
			'other function'          => array( 0, '<?php register_rest_routes( $a );' ),
		);
		foreach ( $calls as $label => list( $expected, $source ) ) {
			if ( count( self::calls( $source ) ) !== $expected ) {
				throw new RuntimeException( "Scanner case failed: $label." );
			}
		}

		$file  = 'plugins/extrachill-shop/inc/a.php';
		$one   = array( $file => array( 1, 'Reason.' ) );
		$files = array(
			'unlisted plugin file' => array( 1, array( $file => $call ), array() ),
			'unlisted theme file'  => array( 1, array( 'themes/extrachill/a.php' => $call ), array() ),
			'shipped inc/tools/'   => array( 1, array( 'plugins/extrachill-shop/inc/tools/a.php' => $call ), array() ),
			'similar plugin name'  => array( 1, array( 'plugins/extrachill-api-extra/a.php' => $call ), array() ),
			'route owner'          => array( 0, array( self::OWNER . 'inc/routes/a.php' => $call ), array() ),
			'root tools/'          => array( 0, array( 'plugins/extrachill-shop/tools/a.php' => $call ), array() ),
			'allowed count'        => array( 0, array( $file => $call ), $one ),
			'more than allowed'    => array( 1, array( $file => $call . substr( $call, 5 ) ), $one ),
			'fewer than allowed'   => array( 1, array( $file => '<?php' ), $one ),
			'allowed file is gone' => array( 1, array(), $one ),
		);
		foreach ( self::EXCLUDED as $directory ) {
			$files[ "$directory/" ] = array( 0, array( "plugins/extrachill-shop/$directory/a.php" => $call ), array() );
		}
		foreach ( $files as $label => list( $expected, $sources, $allowed ) ) {
			if ( count( self::failures( $sources, $allowed ) ) !== $expected ) {
				throw new RuntimeException( "Allowlist case failed: $label." );
			}
		}

		return count( $calls ) + count( $files );
	}

	/** Read PHP files beneath each plugin and theme, pruning excluded directories and symlinks. */
	private static function sources( string $root ): array {
		$sources = array();
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			$components = glob( "$root/$group/*", GLOB_ONLYDIR );
			if ( empty( $components ) ) {
				throw new RuntimeException( 'Run the check from a full Extra Chill monorepo checkout (plugins/ and themes/ are required).' );
			}
			foreach ( $components as $component ) {
				$entries = new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $component, FilesystemIterator::SKIP_DOTS ),
					static fn ( SplFileInfo $entry ): bool => ! $entry->isLink() && ( $entry->isDir()
						? ! self::is_excluded( substr( $entry->getPathname(), strlen( $root ) + 1 ) )
						: $entry->isFile() && 'php' === strtolower( $entry->getExtension() ) )
				);
				foreach ( new RecursiveIteratorIterator( $entries ) as $file ) {
					$path   = substr( $file->getPathname(), strlen( $root ) + 1 );
					$source = file_get_contents( $file->getPathname() );
					if ( false === $source ) {
						throw new RuntimeException( "Cannot read $path." );
					}
					$sources[ $path ] = $source;
				}
			}
		}
		ksort( $sources, SORT_STRING );

		return $sources;
	}
}

try {
	$case_count = Rest_Route_Ownership::run_cases();
	$failures   = Rest_Route_Ownership::check( dirname( __DIR__, 3 ) );
	foreach ( $failures as $message ) {
		fwrite( STDERR, "FAIL: $message\n" );
	}
	if ( array() !== $failures ) {
		fwrite( STDERR, "See plugins/extrachill-network/docs/site-contracts.md.\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "REST route ownership check passed; $case_count self-checks.\n" );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: REST route ownership check: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
