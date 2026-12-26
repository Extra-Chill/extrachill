<?php
/**
 * Standalone smoke: report temporary stubs that can be deleted (Refs #2765, #2690).
 *
 * Run: php tests/removal-conditions-smoke.php
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

// Exiting inside a loaded WordPress would abort the whole suite.
if ( defined( 'ABSPATH' ) ) {
	return;
}

/** Checks removal-condition tags and finds the stubs whose conditions are all met. */
final class Removal_Conditions {
	private const TAG = '@removal-condition';

	private const FORMAT = self::TAG . ' <component> > <last version that needs the stub> https://github.com/<owner>/<repo>/issues/<number>';

	private const PATTERN = '~^\s+([a-z0-9-]+) > (\d+(?:\.\d+)+) https://github\.com/[\w.-]+/[\w.-]+/issues/\d+$~D';

	/** Directories that hold no source of ours, at any depth. */
	private const EXCLUDED = array( 'vendor', 'node_modules' );

	/**
	 * Check every tag in one file. Each docblock is one stub.
	 *
	 * @param array<string, string> $versions Version by component.
	 * @return array{failures: string[], ready: int[]} Messages, and the line of each ready stub's first tag.
	 */
	public static function scan( string $path, string $source, array $versions ): array {
		$result = array( 'failures' => array(), 'ready' => array() );
		if ( false === stripos( $source, self::TAG ) ) {
			return $result;
		}

		foreach ( token_get_all( $source ) as $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$first = null;
			$met   = true;
			foreach ( explode( "\n", $token[1] ) as $offset => $text ) {
				$start = stripos( $text, self::TAG );
				if ( false === $start ) {
					continue;
				}
				$line    = $token[2] + $offset;
				$first ??= $line;
				$tag     = preg_replace( '~\s*(?:\*/)?\s*$~D', '', substr( $text, $start + strlen( self::TAG ) ) );
				$problem = null;
				if ( T_DOC_COMMENT !== $token[0] ) {
					$problem = 'the tag must be in a docblock';
				} elseif ( ! preg_match( self::PATTERN, $tag, $match ) ) {
					$problem = 'malformed tag';
				} elseif ( ! isset( $versions[ $match[1] ] ) ) {
					$problem = "unknown component \"$match[1]\"";
				}
				if ( null !== $problem ) {
					$result['failures'][] = "$path:$line: $problem. Expected: " . self::FORMAT;
				}
				$met = $met && null === $problem && version_compare( $versions[ $match[1] ], $match[2], '>' );
			}
			if ( null !== $first && $met ) {
				$result['ready'][] = $first;
			}
		}

		return $result;
	}

	/** Read the Version header of a plugin file or theme stylesheet. */
	public static function version( string $source ): ?string {
		return preg_match( '~^[ \t/*]*Version:\s*(\d\S*)~mi', $source, $match ) ? $match[1] : null;
	}

	/** Exercise the rules on inline sources, without executing them. */
	public static function run_cases(): int {
		$versions = array(
			'extrachill-events' => self::version( "<?php\n/**\n * Plugin Name: Events\n * Version: 0.10.0\n */" ),
			'extrachill'        => self::version( "/*\nTheme Name: Extra Chill\nVersion: 2.0.1\n*/" ),
		);
		$link     = 'https://github.com/Extra-Chill/extrachill/issues/2765';
		$equal    = self::TAG . " extrachill-events > 0.10.0 $link";
		$higher   = self::TAG . " extrachill-events > 0.9.9 $link";
		$theme    = self::TAG . " extrachill > 2.0.0 $link";
		$doc      = static fn ( string ...$tags ): string => "<?php\n/**\n * Stub.\n * " . implode( "\n * ", $tags ) . "\n */\nfunction a() {}\n";

		// Expected failure text (or null) and ready lines.
		$cases = array(
			'free text'            => array( 'a.php:4: malformed tag', array(), $doc( self::TAG . ' Remove once Events is live (#2765).' ) ),
			'no issue link'        => array( 'a.php:4: malformed tag', array(), $doc( self::TAG . ' extrachill-events > 0.9.9' ) ),
			'misspelled tag'       => array( 'a.php:4: malformed tag', array(), $doc( str_replace( 'condition', 'conditions', $higher ) ) ),
			'line comment'         => array( 'a.php:2: the tag must be in a docblock', array(), "<?php\n// $higher\n" ),
			'unknown component'    => array( 'a.php:4: unknown component "extrachill-nope"', array(), $doc( str_replace( 'events', 'nope', $higher ) ) ),
			'version equal'        => array( null, array(), $doc( $equal ) ),
			'version higher'       => array( null, array( 4 ), $doc( $higher ) ),
			'one-line, CRLF'       => array( null, array( 2 ), "<?php\r\n/** $higher */\r\n" ),
			'two tags, one met'    => array( null, array(), $doc( $higher, str_replace( '2.0.0', '2.0.1', $theme ) ) ),
			'two tags, both met'   => array( null, array( 4 ), $doc( $higher, $theme ) ),
			'one met, one invalid' => array( 'a.php:5: malformed tag', array(), $doc( $higher, self::TAG ) ),
			'theme component'      => array( null, array( 4 ), $doc( $theme ) ),
			'two stubs'            => array( null, array( 10 ), $doc( $equal ) . substr( $doc( $higher ), 5 ) ),
			'string'               => array( null, array(), "<?php \$a = '" . self::TAG . "';" ),
		);
		foreach ( $cases as $label => list( $failure, $ready, $source ) ) {
			$result  = self::scan( 'a.php', $source, $versions );
			$matches = null === $failure
				? array() === $result['failures']
				: 1 === count( $result['failures'] ) && str_starts_with( $result['failures'][0], $failure ) && str_ends_with( $result['failures'][0], self::FORMAT );
			if ( ! $matches || $ready !== $result['ready'] ) {
				throw new RuntimeException( "Self-check failed: $label. Got " . json_encode( $result ) );
			}
		}

		return count( $cases );
	}

	/**
	 * Check this checkout.
	 *
	 * @return array{failures: string[], ready: array<int, array{string, int}>}
	 */
	public static function check( string $root ): array {
		$versions = array();
		$files    = array();
		foreach ( array( 'plugins', 'themes' ) as $group ) {
			$components = glob( "$root/$group/*", GLOB_ONLYDIR );
			if ( empty( $components ) ) {
				throw new RuntimeException( 'Run the check from a full Extra Chill monorepo checkout (plugins/ and themes/ are required).' );
			}
			foreach ( $components as $component ) {
				$name   = basename( $component );
				$header = "$component/" . ( 'themes' === $group ? 'style.css' : "$name.php" );
				if ( is_file( $header ) ) {
					$versions[ $name ] = self::version( self::read( $header ) );
				}
				$entries = new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $component, FilesystemIterator::SKIP_DOTS ),
					static fn ( SplFileInfo $entry ): bool => ! $entry->isLink() && ( $entry->isDir()
						? ! in_array( $entry->getFilename(), self::EXCLUDED, true )
						: 'php' === strtolower( $entry->getExtension() ) && __FILE__ !== $entry->getRealPath() )
				);
				foreach ( new RecursiveIteratorIterator( $entries ) as $file ) {
					$files[] = $file->getPathname();
				}
			}
		}
		sort( $files, SORT_STRING );

		$report = array( 'failures' => array(), 'ready' => array() );
		foreach ( $files as $file ) {
			$path   = substr( $file, strlen( $root ) + 1 );
			$result = self::scan( $path, self::read( $file ), $versions );
			array_push( $report['failures'], ...$result['failures'] );
			foreach ( $result['ready'] as $line ) {
				$report['ready'][] = array( $path, $line );
			}
		}

		return $report;
	}

	private static function read( string $file ): string {
		$source = file_get_contents( $file );
		if ( false === $source ) {
			throw new RuntimeException( "Cannot read $file." );
		}
		return $source;
	}
}

try {
	$case_count = Removal_Conditions::run_cases();
	$report     = Removal_Conditions::check( dirname( __DIR__, 3 ) );
	foreach ( $report['ready'] as list( $path, $line ) ) {
		fwrite( STDOUT, "READY: $path:$line: this temporary stub can be deleted.\n" );
		if ( getenv( 'GITHUB_ACTIONS' ) ) {
			fwrite( STDOUT, "::warning file=$path,line=$line::This temporary stub can be deleted: every @removal-condition is met.\n" );
		}
	}
	foreach ( $report['failures'] as $message ) {
		fwrite( STDERR, "FAIL: $message\n" );
	}
	if ( array() !== $report['failures'] ) {
		fwrite( STDERR, "See plugins/extrachill-network/docs/site-contracts.md.\n" );
		exit( 1 );
	}
	fwrite( STDOUT, sprintf( "Removal conditions check passed; %d stubs ready to delete; %d self-checks.\n", count( $report['ready'] ), $case_count ) );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: removal conditions check: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
