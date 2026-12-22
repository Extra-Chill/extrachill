<?php
/**
 * Standalone smoke: every PHPUnit test file belongs to a suite that runs (Refs #2868, #2761).
 *
 * Run from a monorepo checkout: php tests/phpunit-suite-coverage-smoke.php
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

/** Finds PHPUnit test files that no suite registered with Homeboy covers. */
final class Phpunit_Suite_Coverage_Check {
	/**
	 * Test files that no suite can run yet, with the reason. Remove an entry once its file is covered.
	 *
	 * @var array<string, string>
	 */
	public const EXCEPTIONS = array(
		'plugins/extrachill-artist-platform/tests/MySQLIntegration/ArtistBindingProductionMySQLProof.php' => 'Needs MySQL and a second PHP process. The extrachill-artist-platform-artist-binding-mysql.yml workflow runs it.',
		'plugins/extrachill-booking/tests/BookingMarketingDelegatedSchemaTest.php' => 'Loads Data Machine source from a sibling directory, which host suites do not have.',
		'plugins/extrachill-booking/tests/BookingMarketingTest.php' => 'Loads Data Machine Socials source from a sibling directory, which host suites do not have.',
	);

	/** Test case classes that stay test cases even when a bootstrap declares a stand-in. */
	private const TEST_CASES = array( 'phpunit\framework\testcase', 'wp_unittestcase' );

	/** Homeboy's PHPUnit harness version. It ignores a phpunit.<N>.xml for a newer one. */
	private const HARNESS_MAJOR = 9;

	/**
	 * Read named class declarations and their resolved parents from PHP source.
	 *
	 * @return array<int, array{name: string, parent: string, abstract: bool}>
	 */
	public static function classes( string $source ): array {
		if ( false === stripos( $source, 'extends' ) ) {
			return array();
		}

		$tokens = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = is_array( $token ) ? $token : array( $token, $token );
		}

		$names     = array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE );
		$classes   = array();
		$namespace = '';
		$imports   = array();
		foreach ( $tokens as $i => list( $id ) ) {
			$next = $tokens[ $i + 1 ] ?? array( null, '' );
			if ( T_NAMESPACE === $id ) {
				$namespace = in_array( $next[0], $names, true ) ? $next[1] . '\\' : '';
				$imports   = array();
			} elseif ( T_USE === $id && in_array( $next[0], $names, true ) ) {
				// A trait use matches too. It only maps the trait name, which no class can extend.
				$statement = '';
				for ( $j = $i + 1; isset( $tokens[ $j ] ) && ';' !== $tokens[ $j ][0]; $j++ ) {
					$statement .= T_AS === $tokens[ $j ][0] ? ' as ' : $tokens[ $j ][1];
				}
				$prefix = '';
				if ( preg_match( '/^(.*\\\\)\{(.*)\}$/', $statement, $group ) ) {
					list( , $prefix, $statement ) = $group;
				}
				foreach ( array_filter( explode( ',', $statement ) ) as $import ) {
					$parts = explode( ' as ', $prefix . $import );
					$alias = $parts[1] ?? substr( (string) strrchr( '\\' . $parts[0], '\\' ), 1 );
					$imports[ strtolower( $alias ) ] = ltrim( $parts[0], '\\' );
				}
			} elseif ( T_CLASS === $id && T_STRING === $next[0] && T_EXTENDS === ( $tokens[ $i + 2 ][0] ?? null ) && T_DOUBLE_COLON !== ( $tokens[ $i - 1 ][0] ?? null ) ) {
				list( $parent_id, $parent ) = $tokens[ $i + 3 ];
				if ( T_NAME_FULLY_QUALIFIED === $parent_id ) {
					$parent = ltrim( $parent, '\\' );
				} elseif ( T_NAME_RELATIVE === $parent_id ) {
					$parent = $namespace . substr( $parent, strlen( 'namespace\\' ) );
				} else {
					$segments = explode( '\\', $parent, 2 );
					$import   = $imports[ strtolower( $segments[0] ) ] ?? null;
					$parent   = null === $import ? $namespace . $parent : $import . ( isset( $segments[1] ) ? '\\' . $segments[1] : '' );
				}
				$abstract = false;
				for ( $j = $i - 1; in_array( $tokens[ $j ][0] ?? null, array( T_ABSTRACT, T_FINAL, T_READONLY ), true ); $j-- ) {
					$abstract = $abstract || T_ABSTRACT === $tokens[ $j ][0];
				}
				$classes[] = array(
					'name'     => strtolower( $namespace . $next[1] ),
					'parent'   => strtolower( $parent ),
					'abstract' => $abstract,
				);
			}
		}

		return $classes;
	}

	/**
	 * List the files that declare a concrete test case.
	 *
	 * @param array<string, string> $files Contents by repository path.
	 * @return string[]
	 */
	public static function test_files( array $files ): array {
		$declared = array();
		$parents  = array();
		foreach ( $files as $path => $source ) {
			if ( ! str_ends_with( strtolower( $path ), '.php' ) ) {
				continue;
			}
			foreach ( self::classes( $source ) as $class ) {
				$declared[ $path ][]           = $class;
				$parents[ $class['name'] ][] = $class['parent'];
			}
		}

		$is_test_case = static function ( string $name, array $seen = array() ) use ( &$is_test_case, $parents ): bool {
			if ( in_array( $name, self::TEST_CASES, true ) ) {
				return true;
			}
			if ( ! isset( $parents[ $name ] ) ) {
				// Declared outside the repo, such as WP_Ajax_UnitTestCase or the Yoast polyfills.
				return 1 === preg_match( '/test_?case(_base)?$/', $name );
			}
			foreach ( isset( $seen[ $name ] ) ? array() : $parents[ $name ] as $parent ) {
				if ( $is_test_case( $parent, $seen + array( $name => true ) ) ) {
					return true;
				}
			}
			return false;
		};

		$tests = array();
		foreach ( $declared as $path => $classes ) {
			foreach ( $classes as $class ) {
				if ( ! $class['abstract'] && $is_test_case( $class['parent'] ) ) {
					$tests[] = $path;
					break;
				}
			}
		}

		return $tests;
	}

	/** Resolve "." and ".." in a path, or return null when it leaves the component. */
	private static function normalize( string $path ): ?string {
		$segments = array();
		foreach ( explode( '/', strtr( $path, '\\', '/' ) ) as $segment ) {
			if ( '..' === $segment ) {
				if ( null === array_pop( $segments ) ) {
					return null;
				}
			} elseif ( '' !== $segment && '.' !== $segment ) {
				$segments[] = $segment;
			}
		}

		return implode( '/', $segments );
	}

	/**
	 * Read the files and directories a PHPUnit config selects.
	 *
	 * @return array{files: string[], directories: array<int, array{path: string, prefix: string, suffix: string}>, excludes: string[]}
	 */
	public static function membership( string $xml, string $config ): array {
		$previous = libxml_use_internal_errors( true );
		$root     = simplexml_load_string( $xml, SimpleXMLElement::class, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $root ) {
			throw new RuntimeException( "$config is not valid XML." );
		}

		// PHPUnit resolves entries from the config's directory.
		$resolve    = static fn ( SimpleXMLElement $entry ): ?string => self::normalize( dirname( $config ) . '/' . trim( (string) $entry ) );
		$membership = array(
			'files'       => array(),
			'directories' => array(),
			'excludes'    => array(),
		);
		foreach ( $root->xpath( '//testsuite/file' ) as $entry ) {
			$membership['files'][] = $resolve( $entry );
		}
		foreach ( $root->xpath( '//testsuite/directory' ) as $entry ) {
			$membership['directories'][] = array(
				'path'   => $resolve( $entry ),
				'prefix' => (string) $entry['prefix'],
				'suffix' => (string) ( $entry['suffix'] ?? 'Test.php' ),
			);
		}
		foreach ( $root->xpath( '//testsuite/exclude' ) as $entry ) {
			$membership['excludes'][] = $resolve( $entry );
		}

		return $membership;
	}

	/** Apply Homeboy's membership rule (suiteDeclaresFile): an exclude beats both a file and a directory. */
	public static function covers( array $membership, string $path ): bool {
		foreach ( $membership['excludes'] as $exclude ) {
			if ( null !== $exclude && ( $path === $exclude || str_starts_with( $path, "$exclude/" ) ) ) {
				return false;
			}
		}
		if ( in_array( $path, $membership['files'], true ) ) {
			return true;
		}
		foreach ( $membership['directories'] as $directory ) {
			$inside = null !== $directory['path'] && ( '' === $directory['path'] || str_starts_with( $path, $directory['path'] . '/' ) );
			if ( $inside && str_starts_with( basename( $path ), $directory['prefix'] ) && str_ends_with( $path, $directory['suffix'] ) ) {
				return true;
			}
		}

		return false;
	}

	/** Match a test_path_excludes glob: "*", "?" and "[...]" stay in one path segment, "**" spans any number. */
	public static function matches_glob( string $pattern, string $path ): bool {
		$segments = array_values( array_diff( explode( '/', $pattern ), array( '', '.' ) ) );
		$match    = static function ( array $globs, array $parts ) use ( &$match ): bool {
			if ( array() === $globs ) {
				return array() === $parts;
			}
			if ( '**' === $globs[0] ) {
				return $match( array_slice( $globs, 1 ), $parts ) || ( array() !== $parts && $match( $globs, array_slice( $parts, 1 ) ) );
			}
			return array() !== $parts && fnmatch( $globs[0], $parts[0], FNM_NOESCAPE ) && $match( array_slice( $globs, 1 ), array_slice( $parts, 1 ) );
		};

		return $match( $segments, explode( '/', $path ) );
	}

	/** Find the config Homeboy uses when homeboy.json registers none (wp-codebox-phpunit-discovery.mjs). */
	private static function default_config( array $files ): ?string {
		foreach ( array( 'phpunit.xml', 'phpunit.xml.dist' ) as $name ) {
			if ( isset( $files[ $name ] ) ) {
				return $name;
			}
		}
		for ( $major = self::HARNESS_MAJOR; $major > 0; $major-- ) {
			foreach ( array( "phpunit.$major.xml", "phpunit.$major.xml.dist" ) as $name ) {
				if ( isset( $files[ $name ] ) ) {
					return $name;
				}
			}
		}

		return null;
	}

	/**
	 * Tell whether Homeboy skips the default config.
	 *
	 * In "auto" mode a bootstrap that doesn't load WordPress sends the config to the component's own
	 * PHPUnit. Homeboy reports that suite as skipped, not failed, when Composer doesn't install PHPUnit.
	 */
	private static function is_skipped( array $files, array $settings, string $config ): bool {
		if ( 'auto' !== ( $settings['wp_codebox_phpunit_bootstrap_mode'] ?? 'auto' ) || ! preg_match( '/\bbootstrap\s*=\s*["\']([^"\']+)["\']/i', $files[ $config ], $match ) ) {
			return false;
		}
		$bootstrap = $files[ self::normalize( dirname( $config ) . '/' . $match[1] ) ?? '' ] ?? null;
		if ( null === $bootstrap ) {
			return false;
		}
		$code = '';
		foreach ( token_get_all( $bootstrap ) as $token ) {
			$code .= is_array( $token ) ? ( in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? ' ' : $token[1] ) : $token;
		}
		if ( preg_match( '/WP_UnitTestCase|wp-load\.php|WP_TESTS_DIR|wp-tests-config/i', $code ) ) {
			return false;
		}
		foreach ( array( 'composer.json', 'tools/composer.json' ) as $path ) {
			$manifest = json_decode( $files[ $path ] ?? '{}', true );
			if ( isset( $manifest['require-dev']['phpunit/phpunit'] ) || isset( $manifest['require']['phpunit/phpunit'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check one component.
	 *
	 * @param string                $component Repository path of the component.
	 * @param array<string, string> $files     Contents by component path.
	 * @param string[]              $tests     Component paths of its test files.
	 * @return array{errors: string[], uncovered: array<string, string>} Uncovered repository paths, with how to register each.
	 */
	private static function check_component( string $component, array $files, array $tests ): array {
		$errors  = array();
		$homeboy = json_decode( $files['homeboy.json'] ?? 'null', true );
		if ( ! is_array( $homeboy ) ) {
			if ( array() === $tests ) {
				return array( 'errors' => array(), 'uncovered' => array() );
			}
			$errors[] = "$component/homeboy.json is missing or not valid JSON, so Homeboy runs none of the component's tests.";
			return array( 'errors' => $errors, 'uncovered' => array() );
		}

		$settings = $homeboy['extensions']['wordpress']['settings'] ?? array();
		$configs  = array_column( $settings['wp_codebox_phpunit_suites'] ?? array(), 'config' );
		if ( array() === $configs && '' !== ( $settings['wp_codebox_phpunit_config'] ?? '' ) ) {
			$configs = array( $settings['wp_codebox_phpunit_config'] );
		}

		$memberships = array();
		$readable    = array();
		if ( array() === $configs ) {
			$default = self::default_config( $files );
			if ( null === $default ) {
				$advice        = "Homeboy's default suite runs tests/**/*Test.php. Move or rename the file to match.";
				$memberships[] = array(
					'files'       => array(),
					'directories' => array( array( 'path' => 'tests', 'prefix' => '', 'suffix' => 'Test.php' ) ),
					'excludes'    => array(),
				);
			} elseif ( self::is_skipped( $files, $settings, $default ) ) {
				$advice = "Homeboy skips $component/$default because its bootstrap doesn't load WordPress and composer.json doesn't require phpunit/phpunit. Add phpunit/phpunit to require-dev.";
			} else {
				$readable[] = $default;
			}
		}
		foreach ( $configs as $registered ) {
			// Sandbox paths name the component's mount point.
			$config = self::normalize( (string) preg_replace( '#^/wordpress/wp-content/(?:plugins|themes)/[^/]+/#', '', $registered ) );
			if ( null === $config || ! isset( $files[ $config ] ) ) {
				$errors[] = "$component/homeboy.json registers the PHPUnit config $registered, which doesn't exist. Create it or remove the suite.";
				continue;
			}
			$readable[] = $config;
		}
		foreach ( $readable as $config ) {
			try {
				$memberships[] = self::membership( $files[ $config ], $config );
			} catch ( RuntimeException $error ) {
				$errors[] = "$component/" . $error->getMessage();
			}
		}
		$advice ??= array() === $readable
			? "Register a config that lists it under wp_codebox_phpunit_suites in $component/homeboy.json."
			: "Add it as a <file> to a config that runs (" . implode( ', ', $readable ) . "), or register its config under wp_codebox_phpunit_suites in $component/homeboy.json.";

		$uncovered = array();
		foreach ( $tests as $test ) {
			foreach ( $settings['test_path_excludes'] ?? array() as $pattern ) {
				if ( self::matches_glob( $pattern, $test ) ) {
					$uncovered[ "$component/$test" ] = "Remove it from test_path_excludes in $component/homeboy.json ($pattern).";
					continue 2;
				}
			}
			foreach ( $memberships as $membership ) {
				if ( self::covers( $membership, $test ) ) {
					continue 2;
				}
			}
			$uncovered[ "$component/$test" ] = $advice;
		}

		return array( 'errors' => $errors, 'uncovered' => $uncovered );
	}

	/**
	 * Find test files outside every running suite, broken registrations and stale exceptions.
	 *
	 * @param array<string, string> $files      Contents by repository path.
	 * @param array<string, string> $exceptions Reason by repository path.
	 * @return string[] One message per problem.
	 */
	public static function violations( array $files, array $exceptions = array() ): array {
		$components = array();
		foreach ( $files as $path => $contents ) {
			list( $group, $slug, $relative )             = explode( '/', $path, 3 );
			$components[ "$group/$slug" ][ $relative ] = $contents;
		}
		$tests = array();
		foreach ( self::test_files( $files ) as $path ) {
			list( $group, $slug, $relative ) = explode( '/', $path, 3 );
			$tests[ "$group/$slug" ][]       = $relative;
		}

		$violations = array();
		$uncovered  = array();
		foreach ( $components as $component => $component_files ) {
			$result     = self::check_component( $component, $component_files, $tests[ $component ] ?? array() );
			$violations = array_merge( $violations, $result['errors'] );
			$uncovered += $result['uncovered'];
		}
		foreach ( array_diff_key( $uncovered, $exceptions ) as $path => $advice ) {
			$violations[] = "$path is a PHPUnit test file, but no suite that runs covers it. $advice";
		}
		foreach ( $exceptions as $path => $reason ) {
			if ( '' === trim( $reason ) ) {
				$violations[] = "The exception for $path needs a reason.";
			}
			if ( ! isset( $uncovered[ $path ] ) ) {
				$violations[] = "The exception for $path no longer applies: the file is covered, or is not a PHPUnit test file. Remove it from " . basename( __FILE__ ) . '.';
			}
		}

		return $violations;
	}

	/** Exercise the check on small components without loading PHPUnit or executing the snippets. */
	public static function run_cases(): int {
		$test    = '<?php class ATest extends WP_UnitTestCase {}';
		$config  = static fn ( string $entries, string $attributes = '' ): string => "<phpunit $attributes><testsuites><testsuite name=\"a\">$entries</testsuite></testsuites></phpunit>";
		$homeboy = static fn ( array $settings ): string => (string) json_encode( array( 'extensions' => array( 'wordpress' => array( 'settings' => $settings ) ) ) );
		$suite   = $homeboy( array( 'wp_codebox_phpunit_suites' => array( array( 'name' => 'a', 'config' => 'a.xml.dist', 'runtime' => 'host' ) ) ) );
		$host    = array( 'homeboy.json' => $homeboy( array() ), 'tests/ATest.php' => $test, 'tests/bootstrap.php' => '<?php // No WP_UnitTestCase here.', 'phpunit.xml.dist' => $config( '<directory>tests</directory>', 'bootstrap="tests/bootstrap.php"' ) );

		// Each case lists the text expected in each message, the component files and any exceptions.
		$uncovered = 'plugins/p/tests/ATest.php is a PHPUnit test file, but no suite';
		$cases     = array(
			'covered by directory'          => array( array(), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<directory>./tests</directory>' ) ) ),
			'covered by file'               => array( array(), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<file>tests/ATest.php</file>' ) ) ),
			'other directory'               => array( array( $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<directory>tests/A</directory><directory>test</directory>' ) ) ),
			'directory suffix'              => array( array( $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<directory suffix="Proof.php">tests</directory>' ) ) ),
			'directory suffix matches'      => array( array(), array( 'homeboy.json' => $suite, 'tests/AProof.php' => $test, 'a.xml.dist' => $config( '<directory suffix="Proof.php">tests</directory>' ) ) ),
			'default suffix'                => array( array( 'plugins/p/tests/test-a.php is' ), array( 'homeboy.json' => $suite, 'tests/test-a.php' => $test, 'a.xml.dist' => $config( '<directory>tests</directory>' ) ) ),
			'directory prefix'              => array( array( $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'tests/test-a.php' => $test, 'a.xml.dist' => $config( '<directory prefix="test-" suffix=".php">tests</directory>' ) ) ),
			'excluded'                      => array( array( $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<directory>tests</directory><exclude>tests/ATest.php</exclude>' ) ) ),
			'excluded directory'            => array( array( 'plugins/p/tests/B/ATest.php is' ), array( 'homeboy.json' => $suite, 'tests/B/ATest.php' => $test, 'a.xml.dist' => $config( '<directory>tests</directory><exclude>tests/B</exclude>' ) ) ),
			'excluded by Homeboy'           => array( array( 'Remove it from test_path_excludes' ), array( 'homeboy.json' => $homeboy( array( 'test_path_excludes' => array( 'tests/**/A*.php' ) ) ), 'tests/ATest.php' => $test ) ),
			'commented out'                 => array( array( $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<!-- <file>tests/ATest.php</file> -->' ) ) ),
			'only in an unregistered config' => array( array( $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '' ), 'phpunit-b.xml.dist' => $config( '<file>tests/ATest.php</file>' ) ) ),
			'missing config'                => array( array( "registers the PHPUnit config a.xml.dist, which doesn't exist", $uncovered ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test ) ),
			'missing config, no tests'      => array( array( "which doesn't exist" ), array( 'homeboy.json' => $suite ) ),
			'broken config'                 => array( array( 'plugins/p/a.xml.dist is not valid XML' ), array( 'homeboy.json' => $suite, 'a.xml.dist' => '<phpunit>' ) ),
			'config in a subdirectory'      => array( array(), array( 'homeboy.json' => $homeboy( array( 'wp_codebox_phpunit_config' => 'config/a.xml' ) ), 'tests/ATest.php' => $test, 'config/a.xml' => $config( '<directory>../tests</directory>' ) ) ),
			'sandbox config path'           => array( array(), array( 'homeboy.json' => $homeboy( array( 'wp_codebox_phpunit_config' => '/wordpress/wp-content/plugins/p/a.xml' ) ), 'tests/ATest.php' => $test, 'a.xml' => $config( '<directory>tests</directory>' ) ) ),
			'no homeboy.json'               => array( array( 'plugins/p/homeboy.json is missing' ), array( 'tests/ATest.php' => $test ) ),
			'default suite'                 => array( array( 'plugins/p/src/BTest.php is' ), array( 'homeboy.json' => $homeboy( array() ), 'tests/ATest.php' => $test, 'src/BTest.php' => $test ) ),
			'default config'                => array( array( $uncovered ), array( 'homeboy.json' => $homeboy( array() ), 'tests/ATest.php' => $test, 'phpunit.xml.dist' => $config( '<directory>tests/Unit</directory>' ) ) ),
			'default config needs PHPUnit'  => array( array( 'Add phpunit/phpunit to require-dev' ), $host ),
			'default config has PHPUnit'    => array( array(), $host + array( 'composer.json' => '{"require-dev":{"phpunit/phpunit":"^9.6"}}' ) ),
			'abstract base'                 => array( array(), array( 'homeboy.json' => $suite, 'a.xml.dist' => $config( '' ), 'tests/Base.php' => '<?php abstract class Base extends WP_UnitTestCase {}' ) ),
			'extends a base in the repo'    => array( array( 'plugins/p/tests/B.php is' ), array( 'homeboy.json' => $suite, 'a.xml.dist' => $config( '' ), 'tests/Base.php' => '<?php namespace N; use PHPUnit\Framework\TestCase as T; abstract class Base extends T {}', 'tests/B.php' => '<?php use N\{Base, Other}; final class B extends Base {}' ) ),
			'not a test case'               => array( array(), array( 'homeboy.json' => $suite, 'a.xml.dist' => $config( '' ), 'tests/B.php' => '<?php trait T {} class Fake extends RuntimeException {} new class extends WP_UnitTestCase {}; // class C extends WP_UnitTestCase {}' ) ),
			'exception'                     => array( array(), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '' ) ), array( 'plugins/p/tests/ATest.php' => 'Reason.' ) ),
			'exception without a reason'    => array( array( 'needs a reason' ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '' ) ), array( 'plugins/p/tests/ATest.php' => '' ) ),
			'exception for a covered file'  => array( array( 'no longer applies' ), array( 'homeboy.json' => $suite, 'tests/ATest.php' => $test, 'a.xml.dist' => $config( '<directory>tests</directory>' ) ), array( 'plugins/p/tests/ATest.php' => 'Reason.' ) ),
			'exception for a missing file'  => array( array( 'no longer applies' ), array( 'homeboy.json' => $suite, 'a.xml.dist' => $config( '' ) ), array( 'plugins/p/tests/ATest.php' => 'Reason.' ) ),
		);
		foreach ( $cases as $label => $case ) {
			$files = array();
			foreach ( $case[1] as $path => $contents ) {
				$files[ "plugins/p/$path" ] = $contents;
			}
			$actual = self::violations( $files, $case[2] ?? array() );
			$passed = count( $case[0] ) === count( $actual );
			foreach ( $case[0] as $i => $expected ) {
				$passed = $passed && str_contains( $actual[ $i ], $expected );
			}
			if ( ! $passed ) {
				throw new RuntimeException( "Case $label: unexpected result: " . ( implode( ' | ', $actual ) ?: 'no messages' ) );
			}
		}

		return count( $cases );
	}

	/** Read the PHP, PHPUnit config and manifest files beneath each plugin and theme. */
	public static function files( string $root ): array {
		$files = array();
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			$components = glob( "$root/$group/*", GLOB_ONLYDIR );
			if ( empty( $components ) ) {
				throw new RuntimeException( 'Run the check from a full Extra Chill monorepo checkout (plugins/ and themes/ are required).' );
			}
			foreach ( $components as $component ) {
				$entries = new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $component, FilesystemIterator::SKIP_DOTS ),
					static fn ( SplFileInfo $entry ): bool => ! $entry->isLink() && ( $entry->isDir()
						? ! in_array( $entry->getFilename(), array( 'vendor', 'node_modules' ), true )
						: $entry->isFile() && 1 === preg_match( '/(\.php|\.xml|\.xml\.dist|^homeboy\.json|^composer\.json)$/i', $entry->getFilename() ) )
				);
				foreach ( new RecursiveIteratorIterator( $entries ) as $file ) {
					$path     = substr( $file->getPathname(), strlen( $root ) + 1 );
					$contents = file_get_contents( $file->getPathname() );
					if ( false === $contents ) {
						throw new RuntimeException( "Cannot read $path." );
					}
					$files[ $path ] = $contents;
				}
			}
		}
		ksort( $files, SORT_STRING );

		return $files;
	}
}

try {
	$case_count = Phpunit_Suite_Coverage_Check::run_cases();
	$files      = Phpunit_Suite_Coverage_Check::files( dirname( __DIR__, 3 ) );
	$violations = Phpunit_Suite_Coverage_Check::violations( $files, Phpunit_Suite_Coverage_Check::EXCEPTIONS );
	foreach ( $violations as $violation ) {
		fwrite( STDERR, "FAIL: $violation\n" );
	}
	if ( array() !== $violations ) {
		fwrite( STDERR, "See plugins/extrachill-network/docs/site-contracts.md.\n" );
		exit( 1 );
	}
	fwrite(
		STDOUT,
		sprintf(
			"PHPUnit suite coverage check passed: %d test files; %d exceptions; %d self-checks.\n",
			count( Phpunit_Suite_Coverage_Check::test_files( $files ) ),
			count( Phpunit_Suite_Coverage_Check::EXCEPTIONS ),
			$case_count
		)
	);
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: PHPUnit suite coverage check: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
