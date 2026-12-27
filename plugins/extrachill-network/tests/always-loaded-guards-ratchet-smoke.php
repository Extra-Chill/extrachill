<?php
/**
 * Standalone smoke: ratchet down existence checks for always-loaded code (Refs #2762, #2690).
 *
 * Count this checkout: php tests/always-loaded-guards-ratchet-smoke.php
 * Compare with the commit it builds on: php tests/always-loaded-guards-ratchet-smoke.php --base-dir=<checkout>
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

// Exiting inside a loaded WordPress would abort the whole suite.
if ( defined( 'ABSPATH' ) ) {
	return;
}

/** Counts function_exists() and class_exists() calls that are always true in production. */
final class Always_Loaded_Guards_Ratchet {
	/** Plugins that run on every site of the network. */
	private const ALWAYS_ACTIVE = array(
		'extrachill-analytics',
		'extrachill-api',
		'extrachill-cache',
		'extrachill-link-pages',
		'extrachill-network',
		'extrachill-newsletter',
		'extrachill-search',
		'extrachill-seo',
		'extrachill-users',
	);

	/** Directories without production source, at any depth. Stubs declare third-party names for PHPStan. */
	private const EXCLUDED = array( 'tests', 'vendor', 'node_modules', 'build', 'stubs' );

	/**
	 * Read global declarations and literal existence checks from PHP source.
	 *
	 * Names are lowercase and namespaced. The kind is the check that finds the name.
	 *
	 * @return array{declarations: list<array{kind: string, name: string, index: int}>, checks: list<array{kind: string, name: string, line: int}>}
	 */
	public static function parse( string $source ): array {
		$tokens = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}

		$declarations  = array();
		$checks        = array();
		$namespace     = '';
		$braces        = 0;
		$parens        = 0;
		$pending_class = null; // Paren depth of a class header whose body has not opened yet.
		$class_body    = null; // Brace depth outside the outermost open class body.
		foreach ( $tokens as $i => $token ) {
			$id       = is_array( $token ) ? $token[0] : $token;
			$next     = $tokens[ $i + 1 ] ?? null;
			$previous = $tokens[ $i - 1 ][0] ?? null;

			if ( '(' === $id ) {
				++$parens;
			} elseif ( ')' === $id ) {
				--$parens;
			} elseif ( self::opens_brace( $token ) ) {
				// Constructor arguments of an anonymous class may contain their own braces.
				if ( null === $class_body && $pending_class === $parens ) {
					$class_body    = $braces;
					$pending_class = null;
				}
				++$braces;
			} elseif ( '}' === $id ) {
				--$braces;
				if ( $class_body === $braces ) {
					$class_body = null;
				}
			} elseif ( T_NAMESPACE === $id ) {
				$namespace = is_array( $next ) ? $next[1] . '\\' : '';
			} elseif ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
				// Ignore Foo::class and a named argument called "class".
				if ( null !== $class_body || T_DOUBLE_COLON === $previous || ':' === $next ) {
					continue;
				}
				$pending_class = $parens;
				if ( T_NEW !== $previous && is_array( $next ) && T_STRING === $next[0] ) {
					$declarations[] = array(
						'kind'  => 'class_exists',
						'name'  => strtolower( $namespace . $next[1] ),
						'index' => $i,
					);
				}
			} elseif ( T_FUNCTION === $id ) {
				$offset = '&' === ( is_array( $next ) ? $next[1] : $next ) ? 2 : 1; // By-reference declarations.
				$name   = $tokens[ $i + $offset ] ?? null;
				// The parenthesis rules out "use function name;" imports.
				if ( null === $class_body && is_array( $name ) && '(' === ( $tokens[ $i + $offset + 1 ] ?? null ) ) {
					$declarations[] = array(
						'kind'  => 'function_exists',
						'name'  => strtolower( $namespace . $name[1] ),
						'index' => $i,
					);
				}
			} elseif ( T_STRING === $id || T_NAME_FULLY_QUALIFIED === $id ) {
				$kind = strtolower( ltrim( $token[1], '\\' ) );
				if ( ! in_array( $kind, array( 'function_exists', 'class_exists' ), true ) || '(' !== $next
					|| in_array( $previous, array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
					continue;
				}
				$argument = $tokens[ $i + 2 ] ?? null;
				// Only a whole literal is checked, not one side of a concatenation.
				if ( is_array( $argument ) && T_CONSTANT_ENCAPSED_STRING === $argument[0] && in_array( $tokens[ $i + 3 ] ?? null, array( ')', ',' ), true ) ) {
					$checks[] = array(
						'kind'  => $kind,
						'name'  => strtolower( ltrim( str_replace( '\\\\', '\\', substr( $argument[1], 1, -1 ) ), '\\' ) ),
						'line'  => $token[2],
						'index' => $i,
					);
				}
			}
		}

		// Drop the guards around a declaration of the same name.
		$external = array();
		foreach ( $checks as $check ) {
			$body = self::negated_if_body( $tokens, $check['index'] );
			foreach ( $declarations as $declaration ) {
				if ( null !== $body && $declaration['index'] > $body[0] && $declaration['index'] < $body[1]
					&& $declaration['kind'] === $check['kind'] && $declaration['name'] === $check['name'] ) {
					continue 2;
				}
			}
			unset( $check['index'] );
			$external[] = $check;
		}

		return array(
			'declarations' => $declarations,
			'checks'       => $external,
		);
	}

	/**
	 * Whether a repository path is outside production source.
	 *
	 * Only a component's root tools/ holds development scripts; inc/tools/ and inc/routes/tools/ ship.
	 */
	private static function is_excluded( string $path ): bool {
		$parts = explode( '/', $path );

		return 'tools' === ( $parts[2] ?? null ) || array() !== array_intersect( $parts, self::EXCLUDED );
	}

	/** Whether a token opens a block closed by "}", including string interpolation. */
	private static function opens_brace( $token ): bool {
		return '{' === $token || in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true );
	}

	/**
	 * Find the body of the if statement whose condition holds this negated call.
	 *
	 * @return array{int, int}|null Token indexes around the body.
	 */
	private static function negated_if_body( array $tokens, int $call ): ?array {
		if ( '!' !== ( $tokens[ $call - 1 ] ?? null ) ) {
			return null;
		}

		// Walk out to the parenthesis that opens the condition.
		$depth = 0;
		for ( $open = $call - 1; $open > 0; $open-- ) {
			if ( in_array( $tokens[ $open ], array( ';', '{', '}' ), true ) ) {
				return null;
			}
			if ( ')' === $tokens[ $open ] ) {
				++$depth;
			} elseif ( '(' === $tokens[ $open ] && --$depth < 0 ) {
				if ( in_array( $tokens[ $open - 1 ][0], array( T_IF, T_ELSEIF ), true ) ) {
					break;
				}
				$depth = 0;
			}
		}
		if ( $open <= 0 ) {
			return null;
		}

		$total = count( $tokens );
		$depth = 0;
		for ( $start = $open; $start < $total; $start++ ) {
			if ( '(' === $tokens[ $start ] ) {
				++$depth;
			} elseif ( ')' === $tokens[ $start ] && 0 === --$depth ) {
				break;
			}
		}
		++$start;

		// PHP allows no declaration as the direct, unbraced statement of an if.
		$style = $tokens[ $start ] ?? null;
		if ( '{' !== $style && ':' !== $style ) {
			return null;
		}
		$depth = 0;
		for ( $end = $start; $end < $total; $end++ ) {
			if ( self::opens_brace( $tokens[ $end ] ) ) {
				++$depth;
			} elseif ( '}' === $tokens[ $end ] ) {
				--$depth;
			}
			if ( 0 === $depth && ( '{' === $style || in_array( $tokens[ $end ][0], array( T_ELSE, T_ELSEIF, T_ENDIF ), true ) ) ) {
				break;
			}
		}

		return array( $start, $end );
	}

	/**
	 * Find the checks for names that another, always-loaded component declares.
	 *
	 * @param array<string, string> $sources PHP source by repository path.
	 * @return array<string, list<array{path: string, line: int, kind: string, name: string}>> Checks by component.
	 */
	public static function scan( array $sources ): array {
		$owners = array();
		$checks = array();
		foreach ( $sources as $path => $source ) {
			if ( self::is_excluded( $path ) ) {
				continue;
			}
			$parts                  = explode( '/', $path );
			$component              = "$parts[0]/$parts[1]";
			$checks[ $component ] ??= array();
			$found                  = self::parse( $source );
			foreach ( $found['checks'] as $check ) {
				// MCP deploys before the Network release that introduces this reader.
				if ( 'plugins/extrachill-mcp/src/Network/NetworkDispatch.php' === $path
					&& 'function_exists' === $check['kind'] && 'ec_get_site_ability_catalog' === $check['name']
					&& str_contains( $source, '@removal-condition extrachill-network > 2.62.16 https://github.com/Extra-Chill/extrachill/issues/3238' ) ) {
					continue;
				}
				$checks[ $component ][] = array( 'path' => $path ) + $check;
			}

			if ( 'plugins' === $parts[0] && ( in_array( $parts[1], self::ALWAYS_ACTIVE, true ) || "$component/contract.php" === $path ) ) {
				foreach ( $found['declarations'] as $declaration ) {
					$owners[ $declaration['kind'] ][ $declaration['name'] ][ $component ] = true;
				}
			}
		}

		foreach ( $checks as $component => $entries ) {
			$checks[ $component ] = array_values(
				array_filter(
					$entries,
					static fn ( array $check ): bool => array() !== array_diff_key( $owners[ $check['kind'] ][ $check['name'] ] ?? array(), array( $component => true ) )
				)
			);
		}
		ksort( $checks, SORT_STRING );

		return $checks;
	}

	/**
	 * Compare two scans. Checks may move between files of one component.
	 *
	 * @return string[] One message per component that grew, naming the candidates.
	 */
	public static function growth( array $before, array $after ): array {
		$messages = array();
		foreach ( $after as $component => $checks ) {
			$old = $before[ $component ] ?? array();
			if ( count( $checks ) <= count( $old ) ) {
				continue;
			}
			// Line numbers shift, so match by file and name and list what the base does not account for.
			$known = array();
			foreach ( $old as $check ) {
				$key           = "{$check['path']} {$check['kind']} {$check['name']}";
				$known[ $key ] = ( $known[ $key ] ?? 0 ) + 1;
			}
			$message = sprintf( '%s: always-true existence checks increased (%d -> %d).', $component, count( $old ), count( $checks ) );
			foreach ( $checks as $check ) {
				$key = "{$check['path']} {$check['kind']} {$check['name']}";
				if ( ( $known[ $key ] ?? 0 ) > 0 ) {
					--$known[ $key ];
					continue;
				}
				$message .= "\n  {$check['path']}:{$check['line']} {$check['kind']}( '{$check['name']}' )";
			}
			$messages[] = $message;
		}

		return $messages;
	}

	/** Exercise the rules on inline sources, without loading WordPress or executing them. */
	public static function run_cases(): int {
		$users    = 'plugins/extrachill-users/inc/a.php';
		$caller   = 'plugins/extrachill-shop/inc/b.php';
		$helper   = '<?php function helper() {}';
		$repo     = '<?php namespace A\B; class Repo {}';
		$check    = "<?php function_exists( 'helper' );";
		$calls    = static fn ( string $source ): array => array( $users => $helper, $caller => $source );
		$classes  = static fn ( string $source ): array => array( $users => $repo, $caller => $source );
		$declares = static fn ( string $source ): array => array( $users => $source, $caller => $check );
		$cases    = array(
			// The call.
			'literal'                       => array( 1, $calls( $check ) ),
			'double quotes'                 => array( 1, $calls( '<?php function_exists( "helper" );' ) ),
			'leading backslash, any case'   => array( 1, $calls( "<?php namespace X; \\Function_Exists( 'HELPER' );" ) ),
			'name with leading backslash'   => array( 1, $calls( "<?php function_exists( '\\helper' );" ) ),
			'name with escaped backslash'   => array( 1, $calls( "<?php function_exists( '\\\\helper' );" ) ),
			'comments in call'              => array( 1, $calls( "<?php function_exists /* a */ ( /* b */ 'helper', );" ) ),
			'every call counts'             => array( 2, $calls( "<?php if ( function_exists( 'helper' ) || ! function_exists( 'helper' ) ) {}" ) ),
			'inside a method'               => array( 1, $calls( "<?php class C { function m() { return function_exists( 'helper' ); } }" ) ),
			'comment and string mentions'   => array( 0, $calls( "<?php // function_exists( 'helper' )\n\$a = \"function_exists( 'helper' )\";" ) ),
			'method and static calls'       => array( 0, $calls( "<?php \$a->function_exists( 'helper' ); A::function_exists( 'helper' );" ) ),
			'dynamic and concatenated'      => array( 0, $calls( "<?php function_exists( \$a ); function_exists( 'helper' . \$a );" ) ),
			'class name'                    => array( 1, $classes( "<?php class_exists( 'A\\B\\Repo' );" ) ),
			'class name, all escaped'       => array( 1, $classes( "<?php \\class_exists( '\\\\A\\\\B\\\\Repo', false );" ) ),
			'class constant'                => array( 0, $classes( '<?php class_exists( \A\B\Repo::class );' ) ),
			'class without its namespace'   => array( 0, $classes( "<?php class_exists( 'Repo' );" ) ),
			// The declaration.
			'undeclared or optional name'   => array( 0, $calls( "<?php class_exists( 'WooCommerce' ); function_exists( 'bbp_get_topic' );" ) ),
			'wrong kind of name'            => array( 0, $calls( "<?php class_exists( 'helper' );" ) ),
			'guarded declaration'           => array( 1, $declares( "<?php if ( ! function_exists( 'helper' ) ) { function &helper() {} }" ) ),
			'namespaced function'           => array( 1, array( $users => '<?php namespace A; function helper() {}', $caller => "<?php function_exists( 'A\\helper' );" ) ),
			'namespaced, checked as global' => array( 0, $declares( '<?php namespace A; function helper() {}' ) ),
			'braced global namespace'       => array( 1, $declares( '<?php namespace A { class C {} } namespace { function helper() {} }' ) ),
			'interface and trait'           => array( 2, array( $users => '<?php interface I {} trait T {}', $caller => "<?php class_exists( 'I' ); class_exists( 'T' );" ) ),
			'method'                        => array( 0, $declares( '<?php class C { function helper() {} }' ) ),
			'anonymous class method'        => array( 0, $declares( '<?php new class( function () {} ) { function helper() {} };' ) ),
			'function after a class'        => array( 1, $declares( '<?php class C { function m() { return "{$a} ${b}"; } } function helper() {}' ) ),
			'function import'               => array( 0, $declares( '<?php use function A\helper; use function helper;' ) ),
			// The owner and the caller.
			'same plugin'                   => array( 0, array( $users => $helper, 'plugins/extrachill-users/inc/c.php' => $check ) ),
			'theme caller'                  => array( 1, array( $users => $helper, 'themes/extrachill/functions.php' => $check ) ),
			'always-active caller'          => array( 1, array( $users => $helper, 'plugins/extrachill-api/a.php' => $check ) ),
			'site-active owner'             => array( 0, array( 'plugins/extrachill-events/inc/a.php' => $helper, $caller => $check ) ),
			'theme owner'                   => array( 0, array( 'themes/extrachill/functions.php' => $helper, $caller => $check ) ),
			'contract of site-active owner' => array( 1, array( 'plugins/extrachill-events/contract.php' => $helper, $caller => $check ) ),
			'caller in root tools/'         => array( 0, array( $users => $helper, 'plugins/extrachill-shop/tools/a.php' => $check ) ),
			'owner in root tools/'          => array( 0, array( 'plugins/extrachill-users/tools/a.php' => $helper, $caller => $check ) ),
			'shipped inc/tools/'            => array( 1, array( $users => $helper, 'plugins/extrachill-shop/inc/tools/a.php' => $check ) ),
			'nested contract.php'           => array( 0, array( 'plugins/extrachill-events/inc/contract.php' => $helper, $caller => $check ) ),
			// Guards around their own declaration.
			'own declaration'               => array( 0, $calls( "<?php if ( ! function_exists( 'helper' ) ) { function helper() { if ( 1 ) {} } }" ) ),
			'own declaration, qualified'    => array( 0, $calls( "<?php if ( ! \\function_exists( '\\\\helper' ) ) { function helper() {} }" ) ),
			'own declaration, compound'     => array( 0, $calls( "<?php if ( defined( 'A' ) && ( ! function_exists( 'helper' ) ) ) { function helper() {} }" ) ),
			'own declaration, endif'        => array( 0, $calls( "<?php if ( ! function_exists( 'helper' ) ) : function helper() { if ( 1 ) {} else {} } endif;" ) ),
			'own class declaration'         => array( 0, $classes( "<?php namespace A\\B; if ( ! class_exists( 'A\\B\\Repo' ) ) { final class Repo {} }" ) ),
			'declares another name'         => array( 1, $calls( "<?php if ( ! function_exists( 'helper' ) ) { function other() {} }" ) ),
			'declares it in a namespace'    => array( 1, $calls( "<?php namespace X; if ( ! function_exists( 'helper' ) ) { function helper() {} }" ) ),
			'declares it after the if'      => array( 1, $calls( "<?php if ( ! function_exists( 'helper' ) ) { return; } function helper() {}" ) ),
			'declares it, not negated'      => array( 1, $calls( "<?php if ( function_exists( 'helper' ) ) { function helper() {} }" ) ),
			'check inside the declaration'  => array( 1, $calls( "<?php if ( ! function_exists( 'helper' ) ) { function helper() { return function_exists( 'helper' ); } }" ) ),
		);
		foreach ( self::EXCLUDED as $directory ) {
			$cases[ "caller in $directory/" ] = array( 0, array( $users => $helper, "plugins/extrachill-shop/$directory/a.php" => $check ) );
			$cases[ "owner in $directory/" ]  = array( 0, array( "plugins/extrachill-users/inc/$directory/a.php" => $helper, $caller => $check ) );
		}
		foreach ( self::ALWAYS_ACTIVE as $plugin ) {
			$cases[ "owner $plugin" ] = array( 1, array( "plugins/$plugin/a.php" => $helper, $caller => $check ) );
		}
		foreach ( $cases as $label => list( $expected, $sources ) ) {
			$actual = array_sum( array_map( 'count', self::scan( $sources ) ) );
			if ( $expected !== $actual ) {
				throw new RuntimeException( "Scanner case $label: expected $expected, got $actual." );
			}
		}

		$scan   = static fn ( array $files ): array => self::scan( array( $users => '<?php function helper() {} function other() {}' ) + $files );
		$one    = $scan( array( $caller => $check ) );
		$both   = "<?php\nfunction_exists( 'other' );\nfunction_exists( 'helper' );";
		$growth = array(
			'unchanged'               => array( array(), $one, $one ),
			'removed'                 => array( array(), $one, $scan( array( $caller => '<?php helper();' ) ) ),
			'moved within the plugin' => array( array(), $one, $scan( array( 'plugins/extrachill-shop/c.php' => $check ) ) ),
			'added'                   => array(
				array( "plugins/extrachill-shop: always-true existence checks increased (1 -> 2).\n  $caller:2 function_exists( 'other' )" ),
				$one,
				$scan( array( $caller => $both ) ),
			),
			'moved to another plugin' => array(
				array( "plugins/extrachill-blog: always-true existence checks increased (0 -> 1).\n  plugins/extrachill-blog/a.php:1 function_exists( 'helper' )" ),
				$one,
				$scan( array( 'plugins/extrachill-blog/a.php' => $check ) ),
			),
		);
		foreach ( $growth as $label => list( $expected, $before, $after ) ) {
			if ( self::growth( $before, $after ) !== $expected ) {
				throw new RuntimeException( "Comparison case failed: $label." );
			}
		}

		return count( $cases ) + count( $growth );
	}

	/** Fail when a listed plugin is gone, because its names would silently stop counting. */
	public static function require_owners( string $root ): void {
		foreach ( self::ALWAYS_ACTIVE as $plugin ) {
			if ( ! is_dir( "$root/plugins/$plugin" ) ) {
				throw new RuntimeException( "Always-active plugin $plugin not found. Update ALWAYS_ACTIVE if it was renamed or removed." );
			}
		}
	}

	/** Read PHP files beneath each plugin and theme, pruning excluded directories and symlinks. */
	public static function sources( string $root ): array {
		$sources = array();
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			$components = glob( "$root/$group/*", GLOB_ONLYDIR );
			if ( empty( $components ) ) {
				throw new RuntimeException( 'Run the ratchet from a full Extra Chill monorepo checkout (plugins/ and themes/ are required).' );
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

$base_dir = null;
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( null !== $base_dir || ! str_starts_with( $arg, '--base-dir=' ) ) {
		fwrite( STDERR, "Usage: php tests/always-loaded-guards-ratchet-smoke.php [--base-dir=<checkout>]\n" );
		exit( 2 );
	}
	$base_dir = rtrim( substr( $arg, strlen( '--base-dir=' ) ), '/' );
}

try {
	$case_count = Always_Loaded_Guards_Ratchet::run_cases();
	$root       = dirname( __DIR__, 3 );
	Always_Loaded_Guards_Ratchet::require_owners( $root );
	$actual = Always_Loaded_Guards_Ratchet::scan( Always_Loaded_Guards_Ratchet::sources( $root ) );
	$base   = null === $base_dir ? null : Always_Loaded_Guards_Ratchet::scan( Always_Loaded_Guards_Ratchet::sources( $base_dir ) );
	foreach ( $actual as $component => $checks ) {
		fwrite( STDOUT, sprintf( "%4d  %s%s\n", count( $checks ), $component, null === $base ? '' : sprintf( ' (base %d)', count( $base[ $component ] ?? array() ) ) ) );
	}

	$growth = null === $base ? array() : Always_Loaded_Guards_Ratchet::growth( $base, $actual );
	foreach ( $growth as $message ) {
		fwrite( STDERR, "FAIL: $message\n" );
	}
	if ( array() !== $growth ) {
		fwrite( STDERR, "This code is loaded on every site, so call it directly without the check. See plugins/extrachill-network/docs/site-contracts.md.\n" );
		exit( 1 );
	}

	fwrite(
		STDOUT,
		sprintf(
			"Always-loaded guards %s: %d checks; %d self-checks.\n",
			null === $base ? 'counted (no --base-dir, nothing compared)' : 'ratchet passed',
			array_sum( array_map( 'count', $actual ) ),
			$case_count
		)
	);
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: always-loaded guards ratchet: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
