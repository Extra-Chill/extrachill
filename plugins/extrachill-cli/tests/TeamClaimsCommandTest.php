<?php
/**
 * Contract tests for `wp extrachill users claims` (extrachill#2291): the
 * command runs the owner-site claim abilities through /wp-abilities/v1.
 *
 * Run standalone: php tests/TeamClaimsCommandTest.php
 */

// phpcs:disable -- Standalone test doubles for WP-CLI, WordPress and abilities.

namespace WP_CLI\Utils {
	if ( ! function_exists( __NAMESPACE__ . '\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['claims_test_formatted'][] = compact( 'format', 'items', 'fields' );
		}
	}
}

namespace {
	use ExtraChill\CLI\CommandRegistry;
	use ExtraChill\CLI\Commands\Users\TeamClaimsCommand;

	// Real WordPress (managed PHPUnit harness) already declares these doubles.
	if ( ! function_exists( 'wp_get_ability' ) && ! class_exists( 'WP_Error', false ) ) {

		define( 'ABSPATH', __DIR__ . '/' );

		class TeamClaimsCommandTestError extends RuntimeException {}

		class WP_CLI {
			public static $messages = array();

			public static function error( $message ) {
				throw new TeamClaimsCommandTestError( $message );
			}

			public static function success( $message ) {
				self::$messages[] = 'Success: ' . $message;
			}

			public static function log( $message ) {
				self::$messages[] = $message;
			}
		}

		class WP_Error {
			private $message;

			public function __construct( $code, $message ) {
				unset( $code );
				$this->message = $message;
			}

			public function get_error_message() {
				return $this->message;
			}
		}

		function is_wp_error( $value ) {
			return $value instanceof WP_Error;
		}

		$GLOBALS['claims_test_user']   = 3;
		$GLOBALS['claims_test_calls']  = array();
		$GLOBALS['claims_test_claims'] = array(
			'artist' => array(
				array( 'id' => 7, 'claim_type' => 'artist', 'team_name' => 'The Fakes', 'claimant_name' => 'Casey', 'claimant_email' => 'casey@example.org', 'evidence_url' => 'https://thefakes.example', 'status' => 'pending', 'version' => 3, 'created_at' => '2026-11-15 12:00:00' ),
			),
			'events' => array(
				array( 'id' => 9, 'claim_type' => 'venue', 'team_name' => 'The Room', 'claimant_name' => 'Riley', 'claimant_email' => 'riley@example.org', 'status' => 'pending', 'version' => 1, 'created_at' => '2026-11-14 12:00:00' ),
				array( 'id' => 11, 'claim_type' => 'venue', 'team_name' => 'Old Room', 'status' => 'rejected', 'version' => 2 ),
			),
		);

		function get_current_user_id() {
			return $GLOBALS['claims_test_user'];
		}

		function ec_cross_site_rest_request( $site, $method, $path, $args = array() ) {
			$GLOBALS['claims_test_calls'][] = array( $site, $method, $path, $args );
			if ( isset( $GLOBALS['claims_test_failure'] ) ) {
				return new WP_Error( 'conflict', $GLOBALS['claims_test_failure'] );
			}
			if ( 'POST' === $method ) {
				return $GLOBALS['claims_test_recheck'];
			}
			if ( 'GET' !== $method ) {
				return array( 'status' => $args['query']['input']['decision'] );
			}
			$status = $args['query']['input']['status'] ?? '';
			return array_values( array_filter( $GLOBALS['claims_test_claims'][ $site ], static fn( $claim ) => '' === $status || $claim['status'] === $status ) );
		}

		function claims_assert( $condition, $message ) {
			if ( ! $condition ) {
				throw new RuntimeException( $message );
			}
			echo 'PASS: ' . $message . PHP_EOL;
		}

		function claims_reset() {
			$GLOBALS['claims_test_calls']     = array();
			$GLOBALS['claims_test_formatted'] = array();
			WP_CLI::$messages                 = array();
			unset( $GLOBALS['claims_test_failure'] );
		}

		function claims_expect_error( callable $callback, $needle, $message ) {
			try {
				$callback();
			} catch ( TeamClaimsCommandTestError $error ) {
				claims_assert( false !== strpos( $error->getMessage(), $needle ), $message );
				return;
			}
			throw new RuntimeException( 'Expected an error: ' . $message );
		}

		require_once dirname( __DIR__ ) . '/inc/CommandRegistry.php';
		require_once dirname( __DIR__ ) . '/inc/Commands/Users/TeamClaimsCommand.php';

		claims_assert( TeamClaimsCommand::class === ( CommandRegistry::map()['extrachill users claims'] ?? null ), 'registers wp extrachill users claims' );

		$command = new TeamClaimsCommand();

		claims_reset();
		$command->list_( array(), array() );
		claims_assert(
			array(
				array( 'artist', 'GET', '/wp-abilities/v1/abilities/extrachill/list-artist-claims/run', array( 'query' => array( 'input' => array( 'status' => 'pending' ) ) ) ),
				array( 'events', 'GET', '/wp-abilities/v1/abilities/extrachill/list-venue-claims/run', array( 'query' => array( 'input' => array( 'status' => 'pending' ) ) ) ),
			) === $GLOBALS['claims_test_calls'],
			'list defaults to pending claims of both types on their owner sites'
		);
		$items = $GLOBALS['claims_test_formatted'][0]['items'];
		claims_assert( array( 7, 9 ) === array_column( $items, 'id' ) && 'casey@example.org' === $items[0]['claimant_email'] && 'venue' === $items[1]['type'], 'list prints claimant, type and evidence columns' );

		$unverified = "Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.";
		claims_assert( $unverified === $items[0]['signals'] && '' === $items[0]['known_instagram'], 'list says how to verify an artist without signals' );
		claims_assert( '' === $items[1]['signals'] && '' === $items[1]['known_instagram'], 'list leaves artist verification text off venue claims' );

		$claims = $GLOBALS['claims_test_claims'];
		$GLOBALS['claims_test_claims']['artist'][0]['evidence_signals']    = array( 'email_domain_matches_url' => true, 'slug_in_url' => false, 'email_on_evidence_page' => true );
		$GLOBALS['claims_test_claims']['artist'][0]['known_instagram_url'] = 'https://www.instagram.com/thefakes/';
		claims_reset();
		$command->list_( array(), array( 'type' => 'artist' ) );
		$item = $GLOBALS['claims_test_formatted'][0]['items'][0];
		claims_assert( 'Email domain matches URL · Claimant email appears on evidence page' === $item['signals'], 'list prints only the signals that matched' );
		claims_assert( 'https://www.instagram.com/thefakes/' === $item['known_instagram'], 'list prints the Instagram profile on file' );
		claims_assert( array() === array_diff( array( 'signals', 'known_instagram' ), $GLOBALS['claims_test_formatted'][0]['fields'] ), 'list shows the verification columns' );

		$GLOBALS['claims_test_claims']['artist'][0]['evidence_signals'] = array( 'email_domain_matches_url' => false, 'slug_in_url' => false );
		claims_reset();
		$command->list_( array(), array( 'type' => 'artist' ) );
		claims_assert( $unverified === $GLOBALS['claims_test_formatted'][0]['items'][0]['signals'], 'list says how to verify when no signal matched' );
		$GLOBALS['claims_test_claims'] = $claims;

		claims_reset();
		$command->list_( array(), array( 'type' => 'venue', 'status' => 'rejected', 'format' => 'json' ) );
		claims_assert( 1 === count( $GLOBALS['claims_test_calls'] ) && 'events' === $GLOBALS['claims_test_calls'][0][0] && array( 11 ) === array_column( $GLOBALS['claims_test_formatted'][0]['items'], 'id' ), 'list honors --type and --status' );

		claims_reset();
		claims_expect_error( static fn() => $command->list_( array(), array( 'type' => 'shop' ) ), 'Unknown --type', 'list rejects unknown types' );

		claims_reset();
		$command->approve( array( '7' ), array() );
		$review = end( $GLOBALS['claims_test_calls'] );
		claims_assert(
			array( 'artist', 'DELETE', '/wp-abilities/v1/abilities/extrachill/review-artist-claim/run', array( 'query' => array( 'input' => array( 'claim_id' => 7, 'decision' => 'approved', 'expected_version' => 3 ) ) ) ) === $review,
			'approve runs review-artist-claim with the current version'
		);
		claims_assert( array( 'Success: Claim 7 approved (artist: The Fakes).' ) === WP_CLI::$messages, 'approve reports success' );

		claims_reset();
		$command->reject( array( '9' ), array( 'reason' => '  No proof of ownership. ' ) );
		$review = end( $GLOBALS['claims_test_calls'] );
		claims_assert(
			array( 'events', 'DELETE', '/wp-abilities/v1/abilities/extrachill/review-venue-claim/run', array( 'query' => array( 'input' => array( 'claim_id' => 9, 'decision' => 'rejected', 'expected_version' => 1, 'reason' => 'No proof of ownership.' ) ) ) ) === $review,
			'reject runs review-venue-claim with the reason'
		);

		claims_reset();
		$GLOBALS['claims_test_recheck'] = array( 'evidence_url' => 'https://thefakes.example', 'evidence_signals' => array( 'email_on_evidence_page' => true ), 'evidence_check_error' => '' );
		$command->recheck( array( '7' ), array() );
		claims_assert(
			array( array( 'artist', 'POST', '/wp-abilities/v1/abilities/extrachill/recheck-artist-claim-evidence/run', array( 'body' => array( 'input' => array( 'claim_id' => 7 ) ) ) ) ) === $GLOBALS['claims_test_calls'],
			'recheck runs recheck-artist-claim-evidence'
		);
		claims_assert( array( 'Success: Claim 7: claimant email on https://thefakes.example: yes.' ) === WP_CLI::$messages, 'recheck reports the signal' );
		$GLOBALS['claims_test_recheck']['evidence_check_error'] = 'http_status_404';
		claims_expect_error( static fn() => $command->recheck( array( '7' ), array() ), 'http_status_404', 'recheck surfaces a failed fetch' );
		claims_expect_error( static fn() => $command->recheck( array( '0' ), array() ), 'positive claim ID', 'recheck requires an ID' );

		claims_reset();
		claims_expect_error( static fn() => $command->approve( array( '11' ), array() ), 'not pending', 'approve refuses resolved claims' );
		claims_expect_error( static fn() => $command->approve( array( '404' ), array() ), 'not pending', 'approve refuses unknown claims' );
		claims_expect_error( static fn() => $command->reject( array( '0' ), array() ), 'positive claim ID', 'reject requires an ID' );

		claims_reset();
		$command->list_( array(), array() );
		$GLOBALS['claims_test_failure'] = 'The claim changed.';
		claims_expect_error( static fn() => $command->approve( array( '7' ), array() ), 'The claim changed.', 'ability errors surface' );

		claims_reset();
		$GLOBALS['claims_test_user'] = 0;
		claims_expect_error( static fn() => $command->list_( array(), array() ), '--user=', 'requires a reviewer user' );

		echo 'All team claims command tests passed.' . PHP_EOL;
	}
}
