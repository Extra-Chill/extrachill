<?php
/**
 * Standalone contract tests for `wp extrachill events artist-links`.
 *
 * @package ExtraChill\CLI
 */

// phpcs:disable Universal.Namespaces, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO -- Standalone doubles for WordPress, WP-CLI, and Data Machine Events.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test failure diagnostics go to the terminal.

namespace DataMachineEvents\Core {
	if ( ! class_exists( TermLinks::class, false ) && ! function_exists( 'wp_get_ability' ) ) {
		class TermLinks {
			public static function readForTerm( int $term_id, string $taxonomy ): array {
				return 42 === $term_id && 'artist' === $taxonomy ? array( 'bandcamp' => 'https://example.bandcamp.com' ) : array();
			}
		}

		class InstagramHandle {
			public static function read( int $term_id, string $taxonomy ): string {
				return 42 === $term_id && 'artist' === $taxonomy ? 'the.band' : '';
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['artist_links_cli_table'] = array( $format, $items, $fields );
		}
	}
}

namespace {
	use ExtraChill\CLI\CommandRegistry;
	use ExtraChill\CLI\Commands\Events\ArtistLinksCommand;

	// Standalone contract only: under a bootstrapped WordPress/WP-CLI runtime
	// (PHPUnit discovery) the real classes and functions already exist.
	if ( ! function_exists( 'wp_get_ability' ) ) {
		define( 'ABSPATH', __DIR__ );

		class ArtistLinksCliError extends RuntimeException {}

		class WP_CLI {
			public static $output;

			public static function error( $message ) {
				throw new ArtistLinksCliError( $message );
			}

			public static function line( $message ) {
				self::$output = $message;
			}
		}

		class WP_Term {
			public $term_id = 42;
		}

		class WP_Error {
			public function get_error_message() {
				return 'Permission denied.';
			}
		}

		function ec_get_blog_id( $site ) {
			return 'events' === $site ? 7 : 0;
		}

		function ec_get_site_url( $site ) {
			return 'https://' . $site . '.extrachill.com';
		}

		function get_current_blog_id() {
			return $GLOBALS['artist_links_cli_blog'];
		}

		function get_term( $id, $taxonomy ) {
			return 42 === $id && 'artist' === $taxonomy ? new WP_Term() : null;
		}

		function get_term_by( $field, $slug, $taxonomy ) {
			return 'slug' === $field && 'the-band' === $slug && 'artist' === $taxonomy ? new WP_Term() : false;
		}

		function is_wp_error( $result ) {
			return $result instanceof WP_Error;
		}

		function wp_json_encode( $value, $flags ) {
			return json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone wp_json_encode() double.
		}

		function wp_get_ability( $name ) {
			return 'data-machine-events/set-term-links' === $name ? $GLOBALS['artist_links_cli_ability'] : null;
		}

		require dirname( __DIR__ ) . '/inc/CommandRegistry.php';
		require dirname( __DIR__ ) . '/inc/OwnerSiteAbility.php';
		require dirname( __DIR__ ) . '/inc/Commands/Events/ArtistLinksCommand.php';

		$expect       = static function ( $expected, $actual, $message ) {
			if ( $expected !== $actual ) {
				throw new RuntimeException( $message . ' Actual: ' . var_export( $actual, true ) );
			}
		};
		$expect_error = static function ( $text, $run ) use ( $expect ) {
			try {
				$run();
			} catch ( ArtistLinksCliError $error ) {
				$expect( true, str_contains( $error->getMessage(), $text ), 'Expected CLI error: ' . $text );
				return;
			}
			throw new RuntimeException( 'Missing CLI error: ' . $text );
		};

		$canonical                           = array(
			'term_id'   => 42,
			'taxonomy'  => 'artist',
			'instagram' => 'the.band',
			'links'     => array( 'bandcamp' => 'https://example.bandcamp.com' ),
		);
		$ability                             = new class() {
			public $inputs = array();
			public $result;

			public function execute( $input ) {
				$this->inputs[] = $input;
				return $this->result;
			}
		};
		$ability->result                     = array_replace( $canonical, array( 'links' => (object) $canonical['links'] ) );
		$GLOBALS['artist_links_cli_ability'] = $ability;
		$GLOBALS['artist_links_cli_blog']    = 7;
		$command                             = new ArtistLinksCommand();

		$expect( ArtistLinksCommand::class, CommandRegistry::map()['extrachill events artist-links'], 'Command is registered.' );
		$command->get( array( 'the-band' ), array( 'format' => 'json' ) );
		$expect( $canonical, json_decode( WP_CLI::$output, true ), 'Get resolves a slug and prints the canonical JSON.' );
		$command->get( array( '42' ), array() );
		$expect(
			array(
				'table',
				array(
					array(
						'platform' => 'instagram',
						'value'    => 'the.band',
					),
					array(
						'platform' => 'bandcamp',
						'value'    => 'https://example.bandcamp.com',
					),
				),
				array( 'platform', 'value' ),
			),
			$GLOBALS['artist_links_cli_table'],
			'Get resolves an ID and prints both sources in the table.'
		);

		$command->set(
			array( '42' ),
			array(
				'links'       => '{"spotify":"https://open.spotify.com/artist/old","x":""}',
				'spotify'     => '',
				'apple_music' => 'https://music.apple.com/artist/example',
				'instagram'   => '',
				'format'      => 'json',
			)
		);
		$input = $ability->inputs[0];
		$expect( 'artist', $input['taxonomy'], 'Set targets the artist taxonomy.' );
		$expect( 42, $input['term_id'], 'Set sends an integer term ID.' );
		$expect( true, $input['links'] instanceof stdClass, 'The links patch is an object.' );
		$expect(
			array(
				'spotify'     => '',
				'x'           => '',
				'apple_music' => 'https://music.apple.com/artist/example',
				'instagram'   => '',
			),
			(array) $input['links'],
			'Flags override JSON, empty values clear keys, and omitted keys are not sent.'
		);
		$expect( $canonical, json_decode( WP_CLI::$output, true ), 'Set prints the result returned by the ability.' );

		$expect_error( 'must be a JSON object', static fn() => $command->set( array( '42' ), array( 'links' => '[]' ) ) );
		$expect_error( 'at least one platform flag', static fn() => $command->set( array( '42' ), array() ) );
		$expect_error( 'not found on Events', static fn() => $command->get( array( '99' ), array() ) );

		$GLOBALS['artist_links_cli_blog'] = 1;
		$expect_error( '--url=https://events.extrachill.com', static fn() => $command->get( array( 'the-band' ), array() ) );
		$expect_error( '--url=https://events.extrachill.com', static fn() => $command->set( array( '42' ), array( 'instagram' => '' ) ) );
		$expect( 1, count( $ability->inputs ), 'Invalid or off-site calls do not execute the ability.' );

		$GLOBALS['artist_links_cli_blog'] = 7;
		$ability->result                  = new WP_Error();
		$expect_error( 'Permission denied.', static fn() => $command->set( array( 'the-band' ), array( 'instagram' => '' ) ) );
		$GLOBALS['artist_links_cli_ability'] = null;
		$expect_error( 'data-machine-events/set-term-links ability not available', static fn() => $command->set( array( '42' ), array( 'spotify' => '' ) ) );

		echo "Artist links CLI contract tests passed.\n";
	}
}
