<?php
/**
 * Standalone smoke: ratchet down suppressed PHPStan findings (Refs #2763, #2690).
 *
 * Count this checkout: php tests/phpstan-suppressions-ratchet-smoke.php
 * Compare with the commit it builds on: php tests/phpstan-suppressions-ratchet-smoke.php --base-dir=<checkout>
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

// phpcs:disable -- Standalone CLI harness; no WordPress runtime.

// Exiting inside a loaded WordPress would abort the whole suite.
if ( defined( 'ABSPATH' ) ) {
	return;
}

/** Counts ignoreErrors entries (baselines included) and inline ignore comments, and finds duplicate NEON keys. */
final class PHPStan_Suppressions_Ratchet {
	/** Directories PHPStan does not analyse, at any depth. */
	private const EXCLUDED = array( 'tests', 'tools', 'vendor', 'vendor_prefixed', 'node_modules', 'build', 'dist' );

	/** Directories whose NEON files are not ours. A component may keep its own under tests/ or tools/. */
	private const EXCLUDED_NEON = array( 'vendor', 'vendor_prefixed', 'node_modules', 'build', 'dist' );

	/** Token patterns of the NEON grammar, in matching order. */
	private const NEON_TOKENS = array(
		'string'  => "'''\\n(?:(?:[^\\n]|\\n(?![\\t ]*+'''))*+\\n)?[\\t ]*+'''"
			. '|"""\n(?:(?:[^\n]|\n(?![\t ]*+"""))*+\n)?[\t ]*+"""'
			. "|'(?:''|[^'\\n])*+'"
			. '|"(?:\\\\.|[^"\\\\\n])*+"',
		'literal' => '(?:[^#"\',:=[\]{}()\n\t `-]|(?<!["\'])[:-][^"\',=[\]{}()\n\t ])(?:[^,:=\]})(\n\t ]++|:(?![\n\t ,\]})]|$)|[ \t]++[^#,:=\]})(\n\t ])*+',
		'char'    => '[,:=[\]{}()-]',
		'comment' => '\#[^\n]*+',
		'newline' => '\n',
		'space'   => '[\t ]++',
	);

	/** @var list<array{type: string, text: string, line: int}> */
	private array $tokens = array();
	private int $at       = 0;
	private int $entries  = 0;

	/** @var list<array{key: string, line: int}> */
	private array $duplicates = array();

	/**
	 * Read one NEON file: its ignoreErrors entries and the keys repeated at the same level.
	 *
	 * Lenient on purpose: PHPStan reports other syntax errors, and a broken base must stay comparable.
	 *
	 * @return array{entries: int, duplicates: list<array{key: string, line: int}>}
	 */
	public static function parse_neon( string $source ): array {
		$parser  = new self();
		$pattern = '~';
		foreach ( self::NEON_TOKENS as $type => $expression ) {
			$pattern .= ( '~' === $pattern ? '' : '|' ) . "(?<$type>$expression)";
		}
		preg_match_all( "$pattern~u", str_replace( "\r", '', $source ), $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$line = 1;
		foreach ( $matches as $match ) {
			foreach ( self::NEON_TOKENS as $type => $expression ) {
				if ( null !== $match[ $type ] ) {
					if ( 'comment' !== $type ) {
						$parser->tokens[] = array(
							'type' => 'char' === $type ? $match[0] : $type,
							'text' => $match[0],
							'line' => $line,
						);
					}
					break;
				}
			}
			$line += substr_count( $match[0], "\n" );
		}
		$parser->read_blocks();

		return array(
			'entries'    => $parser->entries,
			'duplicates' => $parser->duplicates,
		);
	}

	/** The type of the current token, or null at the end. */
	private function type(): ?string {
		return $this->tokens[ $this->at ]['type'] ?? null;
	}

	private function skip( string ...$types ): void {
		while ( in_array( $this->type(), $types, true ) ) {
			++$this->at;
		}
	}

	/** Consume a scalar that is followed by ":" or "=", and return it as a key. */
	private function read_key(): ?string {
		if ( ! in_array( $this->type(), array( 'string', 'literal' ), true ) ) {
			return null;
		}
		$start = $this->at++;
		$this->skip( 'space' );
		if ( ! in_array( $this->type(), array( ':', '=' ), true ) ) {
			$this->at = $start;
			return null;
		}
		++$this->at;
		$text = $this->tokens[ $start ]['text'];
		if ( 'literal' === $this->tokens[ $start ]['type'] ) {
			return $text;
		}

		return '"' === $text[0] ? stripcslashes( substr( $text, 1, -1 ) ) : str_replace( "''", "'", substr( $text, 1, -1 ) );
	}

	/** Record one item of the block or inline array at a path. */
	private function add_item( string $path, ?string $key, array &$keys, int $line ): void {
		if ( 'parameters/ignoreErrors' === $path ) {
			++$this->entries;
		}
		if ( null === $key ) {
			return;
		}
		if ( isset( $keys[ $key ] ) ) {
			$this->duplicates[] = array(
				'key'  => $key,
				'line' => $line,
			);
		}
		$keys[ $key ] = true;
	}

	/** Path of the value under a key. "key!" replaces inherited values. */
	private static function child( string $path, string $key ): string {
		return ltrim( $path . '/' . rtrim( $key, '!' ), '/' );
	}

	/** Read indented blocks. Each open block has an indentation, a path and the keys seen. */
	private function read_blocks(): void {
		$blocks = array();
		$child  = '';   // Path of a block opened by the next deeper line.
		$empty  = null; // Indentation of the last item, when that is a key without a value.
		while ( null !== $this->type() ) {
			$this->skip( 'newline' );
			$indent = 0;
			if ( 'space' === $this->type() ) {
				$indent = strlen( $this->tokens[ $this->at++ ]['text'] );
			}
			if ( null === $this->type() || 'newline' === $this->type() ) {
				continue;
			}

			// "- - key: value" opens one block per dash, two columns deeper each.
			while ( true ) {
				$line   = $this->tokens[ $this->at ]['line'];
				$bullet = '-' === $this->type();
				$key    = null;
				if ( $bullet ) {
					++$this->at;
				} else {
					$key = $this->read_key();
					if ( null === $key ) {
						break;
					}
				}

				while ( $blocks && ( end( $blocks )['indent'] > $indent || ( ! $bullet && end( $blocks )['dashes'] && end( $blocks )['indent'] === $indent ) ) ) {
					array_pop( $blocks );
				}
				$top = array_key_last( $blocks );
				// A list may sit at the indentation of the key that holds it. The next key there ends it.
				$dashes = $bullet && $empty === $indent;
				if ( null === $top || $blocks[ $top ]['indent'] < $indent || $dashes ) {
					$blocks[] = array(
						'indent' => $indent,
						'dashes' => $dashes,
						'path'   => $child,
						'keys'   => array(),
					);
					$top      = array_key_last( $blocks );
				}
				$path = $blocks[ $top ]['path'];
				$this->add_item( $path, $key, $blocks[ $top ]['keys'], $line );
				$child = self::child( $path, $key ?? '-' );
				$this->skip( 'space' );
				$empty = ! $bullet && in_array( $this->type(), array( null, 'newline' ), true ) ? $indent : null;
				if ( ! $bullet ) {
					break;
				}
				$indent += 2;
			}

			while ( null !== $this->type() && 'newline' !== $this->type() ) {
				$this->read_value( $child );
			}
		}
	}

	/** Consume one token, or a whole inline array. */
	private function read_value( string $path ): void {
		$end = array( '[' => ']', '{' => '}', '(' => ')' )[ $this->type() ] ?? null;
		++$this->at;
		if ( null === $end ) {
			return;
		}
		$keys = array();
		while ( true ) {
			$this->skip( 'newline', 'space', ',' );
			if ( null === $this->type() || $end === $this->type() ) {
				++$this->at;
				return;
			}
			$line = $this->tokens[ $this->at ]['line'];
			$key  = $this->read_key();
			$this->add_item( $path, $key, $keys, $line );
			while ( ! in_array( $this->type(), array( null, 'newline', ',', $end ), true ) ) {
				$this->read_value( self::child( $path, $key ?? '-' ) );
			}
		}
	}

	/** Count the ignore tags in the comments of a PHP file. */
	public static function inline_ignores( string $source ): int {
		$count = 0;
		if ( str_contains( $source, '@phpstan-ignore' ) ) {
			foreach ( token_get_all( $source ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$count += substr_count( $token[1], '@phpstan-ignore' );
				}
			}
		}

		return $count;
	}

	private static function is_neon( string $path ): bool {
		return 1 === preg_match( '/\.neon(\.dist)?$/i', $path );
	}

	private static function is_excluded( string $path, bool $neon ): bool {
		return array() !== array_intersect( explode( '/', $path ), $neon ? self::EXCLUDED_NEON : self::EXCLUDED );
	}

	/**
	 * Count suppressions per file and find duplicate NEON keys.
	 *
	 * @param array<string, string> $sources PHP and NEON source by repository path.
	 * @return array{counts: array<string, array<string, int>>, duplicates: string[]} Counts by component, then path.
	 */
	public static function scan( array $sources ): array {
		$counts     = array();
		$duplicates = array();
		foreach ( $sources as $path => $source ) {
			$neon = self::is_neon( $path );
			if ( self::is_excluded( $path, $neon ) ) {
				continue;
			}
			$component              = implode( '/', array_slice( explode( '/', $path ), 0, 2 ) );
			$counts[ $component ] ??= array();
			if ( $neon ) {
				$parsed = self::parse_neon( $source );
				$count  = $parsed['entries'];
				foreach ( $parsed['duplicates'] as $duplicate ) {
					$duplicates[] = "$path:{$duplicate['line']} duplicate key \"{$duplicate['key']}\". NEON rejects the file, so PHPStan does not run.";
				}
			} else {
				$count = self::inline_ignores( $source );
			}
			if ( $count > 0 ) {
				$counts[ $component ][ $path ] = $count;
			}
		}
		ksort( $counts, SORT_STRING );

		return array(
			'counts'     => $counts,
			'duplicates' => $duplicates,
		);
	}

	/**
	 * Compare two sets of counts. Suppressions may move between files of one component.
	 *
	 * @return string[] One message per component that grew, naming the files that did.
	 */
	public static function growth( array $before, array $after ): array {
		$messages = array();
		foreach ( $after as $component => $files ) {
			$old = $before[ $component ] ?? array();
			if ( array_sum( $files ) <= array_sum( $old ) ) {
				continue;
			}
			$message = sprintf( '%s: suppressed PHPStan findings increased (%d -> %d).', $component, array_sum( $old ), array_sum( $files ) );
			foreach ( $files as $path => $count ) {
				if ( $count > ( $old[ $path ] ?? 0 ) ) {
					$message .= sprintf( "\n  %s (%d -> %d)", $path, $old[ $path ] ?? 0, $count );
				}
			}
			$messages[] = $message;
		}

		return $messages;
	}

	/** Exercise the rules on inline sources. */
	public static function run_cases(): int {
		$neon  = 'plugins/extrachill-shop/phpstan.neon.dist';
		$php   = 'plugins/extrachill-shop/inc/a.php';
		$entry = "parameters:\n\tignoreErrors:\n\t\t- '#a#'\n";
		// Expected suppressions, expected duplicate keys, source.
		$neon_cases = array(
			'no entries'                    => array( 0, array(), "parameters:\n\tlevel: 5\n\tscanFiles:\n\t\t- a.php\n" ),
			'message entry'                 => array( 1, array(), $entry ),
			'spaces and no final newline'   => array( 1, array(), "parameters:\n    ignoreErrors:\n        - '#a#'" ),
			'Windows newlines'              => array( 1, array(), str_replace( "\n", "\r\n", $entry ) ),
			'entry with keys'               => array( 1, array(), "parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tidentifier: a.b\n\t\t\tcount: 3\n\t\t\tpath: a.php\n" ),
			'keys after the dash'           => array( 2, array(), "parameters:\n\tignoreErrors:\n\t\t- identifier: a.b\n\t\t  path: a.php\n\t\t- identifier: a.b\n\t\t  path: b.php\n" ),
			'list inside an entry'          => array( 1, array(), "parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tidentifier: a.b\n\t\t\tpaths:\n\t\t\t\t- a.php\n\t\t\t\t- b.php\n" ),
			'list at the key indentation'   => array( 2, array(), "parameters:\n\tignoreErrors:\n\t- '#a#'\n\t- '#b#'\n\tpaths:\n\t- a.php\n" ),
			'comments and blank lines'      => array( 1, array(), "parameters: # c\n\n\tignoreErrors: # - '#c#'\n# outdented\n\t\t# - '#c#'\n\n\t\t- '#a#' # c\n" ),
			'hash and colon in a string'    => array( 1, array(), "parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#^It''s: \"a\" \\- b\\.$#'\n\t\t\tpath: a.php\n" ),
			'multiline string'              => array( 1, array(), "parameters:\n\tignoreErrors:\n\t\t- '''\n\t\t\t- a: 1\n\t\t\t- a: 1\n\t\t'''\n" ),
			'inline entries'                => array( 2, array(), "parameters:\n\tignoreErrors: ['#a#', {identifier: a.b, paths: [a.php, b.php]}]\n" ),
			'inline entries, several lines' => array( 2, array(), "parameters:\n\tignoreErrors: [\n\t\t'#a#'\n\t\t'#b#',\n\t]\n\tlevel: 5\n" ),
			'inline parameters'             => array( 1, array(), "parameters: {ignoreErrors: ['#a#']}\n" ),
			'inline entry in a block list'  => array( 1, array(), "parameters:\n\tignoreErrors:\n\t\t- {identifier: a.b, path: a.php}\n" ),
			'replacing key'                 => array( 1, array(), "parameters:\n\tignoreErrors!:\n\t\t- '#a#'\n" ),
			'another ignoreErrors'          => array( 0, array(), "services:\n\tignoreErrors:\n\t\t- '#a#'\nparameters:\n\tx:\n\t\tignoreErrors: [a]\n" ),
			'same key at other levels'      => array( 0, array(), "a:\n\tpath: 1\n\tb:\n\t\tpath: 1\nc:\n\tpath: 1\npath: 1\n" ),
			'same key in list items'        => array( 0, array(), "a:\n\t-\n\t\tb: 1\n\t-\n\t\tb: 1\n\t- b: 1\n\t- b: 1\n\t- {b: 1}\n\t- {b: 1}\n" ),
			'same list value'               => array( 0, array(), "a:\n\t- b\n\t- b\n\t- ::b\n" ),
			'duplicate at the top'          => array( 0, array( 'a:3' ), "a: 1\nb: 1\na: 1\n" ),
			'duplicate block'               => array( 2, array( 'ignoreErrors:6' ), "$entry\n\tlevel: 5\n\tignoreErrors:\n\t\t- '#b#'\n" ),
			'duplicate after a nested list' => array( 0, array( 'scanFiles:6' ), "parameters:\n\tscanFiles:\n\t\t- a.php\n\tx:\n\t- a\n\tscanFiles:\n\t\t- b.php\n" ),
			'duplicate in an entry'         => array( 1, array( 'path:5' ), "parameters:\n\tignoreErrors:\n\t\t- path: a.php\n\t\t  count: 1\n\t\t  path: b.php\n" ),
			'duplicate inline'              => array( 0, array( 'b:1' ), 'a: {b: 1, c: {b: 1}, b: 1}' ),
			'duplicate in an entity'        => array( 0, array( 'b:1' ), 'a: foo(b: 1, b: 1)' ),
			'duplicate, quoted'             => array( 0, array( 'a:2', 'a:3' ), "a: 1\n'a': 1\n\"a\" = 1\n" ),
			'every duplicate is listed'     => array( 0, array( 'a:2', 'a:3' ), "a: 1\na: 1\na: 1\n" ),
			'list items beside keys'        => array( 1, array( 'a:4' ), "parameters:\n\t- x\n\ta: 1\n\ta: 1\n\tignoreErrors:\n\t\t- '#a#'\n" ),
			'nested lists'                  => array( 0, array( 'b:3' ), "a:\n\t- - b: 1\n\t    b: 1\n\t  - b: 1\n" ),
		);
		foreach ( $neon_cases as $label => list( $expected, $duplicates, $source ) ) {
			$parsed = self::parse_neon( $source );
			$found  = array_map( static fn ( array $duplicate ): string => "{$duplicate['key']}:{$duplicate['line']}", $parsed['duplicates'] );
			if ( $expected !== $parsed['entries'] || $duplicates !== $found ) {
				throw new RuntimeException( "NEON case $label: expected $expected and [" . implode( ', ', $duplicates ) . "], got {$parsed['entries']} and [" . implode( ', ', $found ) . '].' );
			}
		}

		$ignore = "<?php\na(); // @phpstan-ignore a.b\n";
		$cases  = array(
			'line comment'             => array( 1, array( $php => $ignore ) ),
			'block, next line and all' => array( 3, array( $php => "<?php /** @phpstan-ignore-next-line */ a(); # @phpstan-ignore-line\n/* @phpstan-ignore a.b */ a();" ) ),
			'template'                 => array( 1, array( $php => '<p><?php a(); // @phpstan-ignore a.b ?></p>' ) ),
			'string and other tags'    => array( 0, array( $php => "<?php \$a = '// @phpstan-ignore a.b'; // @phpstan-var int\n" ) ),
			'config, baseline and PHP' => array( 3, array( $neon => $entry, 'plugins/extrachill-shop/phpstan-baseline.neon' => $entry, $php => $ignore ) ),
			'theme'                    => array( 1, array( 'themes/extrachill/phpstan.neon' => $entry ) ),
			'NEON under tests/'        => array( 1, array( 'plugins/extrachill-shop/tests/extra.neon' => $entry ) ),
			'NEON under vendor/'       => array( 0, array( 'plugins/extrachill-shop/vendor/a/extension.neon' => $entry ) ),
		);
		foreach ( self::EXCLUDED as $directory ) {
			$cases[ "PHP in $directory/" ] = array( 0, array( "plugins/extrachill-shop/$directory/a.php" => $ignore ) );
		}
		foreach ( $cases as $label => list( $expected, $sources ) ) {
			$actual = array_sum( array_map( 'array_sum', self::scan( $sources )['counts'] ) );
			if ( $expected !== $actual ) {
				throw new RuntimeException( "Scanner case $label: expected $expected, got $actual." );
			}
		}
		if ( array( "$neon:2 duplicate key \"a\". NEON rejects the file, so PHPStan does not run." ) !== self::scan( array( $neon => "a: 1\na: 1" ) )['duplicates'] ) {
			throw new RuntimeException( 'A duplicate key is not reported.' );
		}

		$count  = static fn ( array $sources ): array => self::scan( $sources )['counts'];
		$one    = $count( array( $neon => $entry ) );
		$growth = array(
			'unchanged'                => array( array(), $one, $one ),
			'removed'                  => array( array(), $one, $count( array( $php => '<?php a();' ) ) ),
			'moved within the plugin'  => array( array(), $one, $count( array( $php => $ignore ) ) ),
			'moved to another plugin'  => array(
				array( "plugins/extrachill-blog: suppressed PHPStan findings increased (0 -> 1).\n  plugins/extrachill-blog/a.php (0 -> 1)" ),
				$one,
				$count( array( 'plugins/extrachill-blog/a.php' => $ignore ) ),
			),
			'added to a config'        => array(
				array( "plugins/extrachill-shop: suppressed PHPStan findings increased (1 -> 2).\n  $neon (1 -> 2)" ),
				$one,
				$count( array( $neon => "$entry\t\t- '#b#'\n" ) ),
			),
			'duplicate key in the base' => array( array(), $count( array( $neon => "a: 1\na: 1\n$entry" ) ), $one ),
		);
		foreach ( $growth as $label => list( $expected, $before, $after ) ) {
			if ( self::growth( $before, $after ) !== $expected ) {
				throw new RuntimeException( "Comparison case failed: $label." );
			}
		}

		return count( $neon_cases ) + count( $cases ) + 1 + count( $growth );
	}

	/** Read the PHP and NEON files beneath each plugin and theme, pruning excluded directories and symlinks. */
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
					static function ( SplFileInfo $entry ) use ( $root ): bool {
						if ( $entry->isLink() ) {
							return false;
						}
						$path = substr( $entry->getPathname(), strlen( $root ) + 1 );
						if ( $entry->isDir() ) {
							return ! self::is_excluded( $path, true );
						}
						$neon = self::is_neon( $path );

						return ( $neon || 'php' === strtolower( $entry->getExtension() ) ) && ! self::is_excluded( $path, $neon );
					}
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
		fwrite( STDERR, "Usage: php tests/phpstan-suppressions-ratchet-smoke.php [--base-dir=<checkout>]\n" );
		exit( 2 );
	}
	$base_dir = rtrim( substr( $arg, strlen( '--base-dir=' ) ), '/' );
}

try {
	$case_count = PHPStan_Suppressions_Ratchet::run_cases();
	$actual     = PHPStan_Suppressions_Ratchet::scan( PHPStan_Suppressions_Ratchet::sources( dirname( __DIR__, 3 ) ) );
	$base       = null === $base_dir ? null : PHPStan_Suppressions_Ratchet::scan( PHPStan_Suppressions_Ratchet::sources( $base_dir ) );
	foreach ( $actual['counts'] as $component => $files ) {
		fwrite( STDOUT, sprintf( "%4d  %s%s\n", array_sum( $files ), $component, null === $base ? '' : sprintf( ' (base %d)', array_sum( $base['counts'][ $component ] ?? array() ) ) ) );
	}

	$growth = null === $base ? array() : PHPStan_Suppressions_Ratchet::growth( $base['counts'], $actual['counts'] );
	foreach ( array_merge( $actual['duplicates'], $growth ) as $message ) {
		fwrite( STDERR, "FAIL: $message\n" );
	}
	if ( array() !== $growth ) {
		fwrite( STDERR, "Fix the finding instead of suppressing it. See plugins/extrachill-network/docs/site-contracts.md.\n" );
	}
	if ( array() !== $growth || array() !== $actual['duplicates'] ) {
		exit( 1 );
	}

	fwrite(
		STDOUT,
		sprintf(
			"PHPStan suppressions %s: %d suppressions; %d self-checks.\n",
			null === $base ? 'counted (no --base-dir, nothing compared)' : 'ratchet passed',
			array_sum( array_map( 'array_sum', $actual['counts'] ) ),
			$case_count
		)
	);
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL: PHPStan suppressions ratchet: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
