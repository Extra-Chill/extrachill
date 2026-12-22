<?php
/**
 * Standalone smoke: function_exists() must name namespaced functions in full (Refs #2844).
 *
 * Run from a monorepo checkout: php tests/namespaced-function-exists-smoke.php
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

/** Finds function_exists() checks that use the short name of a namespaced function. */
final class Namespaced_Function_Exists_Check {
	/**
	 * Read function declarations and function_exists() literals from PHP source.
	 *
	 * @return array{functions: string[], checks: array<int, array{name: string, line: int}>}
	 */
	public static function parse( string $source ): array {
		$found = array(
			'functions' => array(),
			'checks'    => array(),
		);
		if ( false === stripos( $source, 'function' ) ) {
			return $found;
		}

		$tokens = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}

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
			} elseif ( in_array( $id, array( '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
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
			} elseif ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) && T_DOUBLE_COLON !== $previous ) {
				if ( null === $class_body ) {
					$pending_class = $parens;
				}
			} elseif ( T_FUNCTION === $id && T_USE !== $previous && null === $class_body ) {
				$offset = '&' === ( is_array( $next ) ? $next[1] : $next ) ? 2 : 1;
				$name   = $tokens[ $i + $offset ] ?? null;
				if ( is_array( $name ) && '(' === ( $tokens[ $i + $offset + 1 ] ?? null ) ) {
					$found['functions'][] = strtolower( $namespace . $name[1] );
				}
			} elseif ( in_array( $id, array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) && 'function_exists' === strtolower( ltrim( $token[1], '\\' ) ) ) {
				if ( '(' !== $next || in_array( $previous, array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
					continue;
				}
				$argument = $tokens[ $i + 2 ] ?? null;
				// Only a whole literal is checked, not one side of a concatenation.
				if ( is_array( $argument ) && T_CONSTANT_ENCAPSED_STRING === $argument[0] && in_array( $tokens[ $i + 3 ] ?? null, array( ')', ',' ), true ) ) {
					$found['checks'][] = array(
						'name' => ltrim( str_replace( '\\\\', '\\', substr( $argument[1], 1, -1 ) ), '\\' ),
						'line' => $argument[2],
					);
				}
			}
		}

		return $found;
	}

	/**
	 * Find short names that only match namespaced declarations.
	 *
	 * @param array<string, string> $sources PHP source by path.
	 * @return string[] One message per broken check.
	 */
	public static function violations( array $sources ): array {
		$global     = array();
		$namespaced = array();
		$checks     = array();
		foreach ( $sources as $path => $source ) {
			$found = self::parse( $source );
			foreach ( $found['functions'] as $function ) {
				$separator = strrpos( $function, '\\' );
				if ( false === $separator ) {
					$global[ $function ] = true;
				} else {
					$namespaced[ substr( $function, $separator + 1 ) ][ $function ] = true;
				}
			}
			foreach ( $found['checks'] as $check ) {
				$checks[] = $check + array( 'path' => $path );
			}
		}

		$violations = array();
		foreach ( $checks as $check ) {
			$name = strtolower( $check['name'] );
			if ( isset( $namespaced[ $name ] ) && ! isset( $global[ $name ] ) ) {
				$violations[] = sprintf(
					"%s:%d: function_exists( '%s' ) is always false; it is only declared as %s.",
					$check['path'],
					$check['line'],
					$check['name'],
					implode( ', ', array_keys( $namespaced[ $name ] ) )
				);
			}
		}

		return $violations;
	}

	/** Exercise the scanner without loading WordPress or executing the snippets. */
	public static function run_cases(): int {
		$declaration = '<?php namespace A\B; function helper() {}';
		$cases       = array(
			'short name'                 => array( 1, $declaration, "<?php function_exists( 'helper' );" ),
			'same namespace'             => array( 1, $declaration . " function_exists( 'helper' );" ),
			'qualified call, any case'   => array( 1, $declaration, '<?php \FUNCTION_EXISTS( "Helper" );' ),
			'leading backslash'          => array( 1, $declaration, "<?php function_exists( '\\\\helper' );" ),
			'braced namespace'           => array( 1, "<?php namespace A { function helper() {} } namespace { function_exists( 'helper' ); }" ),
			'guarded declaration'        => array( 1, "<?php namespace A; if ( ! function_exists( 'helper' ) ) { function &helper() {} }" ),
			'after a class'              => array( 1, '<?php namespace A; class C { function m() { return "{$this->x}"; } } function helper() {}', "<?php function_exists( 'helper' );" ),
			'full name'                  => array( 0, $declaration, "<?php function_exists( 'A\\B\\helper' );" ),
			'full name, escaped'         => array( 0, $declaration, "<?php function_exists( '\\\\A\\\\B\\\\helper' );" ),
			'also global'                => array( 0, $declaration, "<?php function helper() {} function_exists( 'helper' );" ),
			'braced global namespace'    => array( 0, $declaration, "<?php namespace { function helper() {} function_exists( 'helper' ); }" ),
			'declared elsewhere'         => array( 0, $declaration, "<?php function_exists( 'other' );" ),
			'method of the same name'    => array( 0, "<?php namespace A; class C { function helper() {} } function_exists( 'helper' );" ),
			'anonymous class method'     => array( 0, "<?php namespace A; new class( function () {} ) { function helper() {} }; function_exists( 'helper' );" ),
			'imported function'          => array( 0, "<?php namespace A; use function X\helper; function_exists( 'helper' );" ),
			'comment mention'            => array( 0, $declaration, "<?php // function_exists( 'helper' )" ),
			'method call'                => array( 0, $declaration, "<?php \$other->function_exists( 'helper' );" ),
			'concatenated or dynamic'    => array( 0, $declaration, "<?php function_exists( 'helper' . \$x ); function_exists( \$name );" ),
		);
		foreach ( $cases as $label => $case ) {
			$expected = array_shift( $case );
			$actual   = count( self::violations( $case ) );
			if ( $expected !== $actual ) {
				throw new RuntimeException( "Tokenizer case $label: expected $expected, got $actual." );
			}
		}

		return count( $cases );
	}

	/** Read PHP files beneath each plugin and theme, pruning excluded directories. */
	public static function sources( string $root ): array {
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
						? ! in_array( $entry->getFilename(), array( 'vendor', 'node_modules', 'tests', 'build' ), true )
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
	$case_count = Namespaced_Function_Exists_Check::run_cases();
	$sources    = Namespaced_Function_Exists_Check::sources( dirname( __DIR__, 3 ) );
	$violations = Namespaced_Function_Exists_Check::violations( $sources );
	foreach ( $violations as $violation ) {
		fwrite( STDERR, "FAIL: $violation Use the full name, or drop the check if the function is always loaded. See plugins/extrachill-network/docs/site-contracts.md.\n" );
	}
	if ( array() !== $violations ) {
		exit( 1 );
	}
	fwrite( STDOUT, sprintf( "Namespaced function_exists() check passed: %d tokenizer cases; %d files.\n", $case_count, count( $sources ) ) );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: namespaced function_exists() check: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
