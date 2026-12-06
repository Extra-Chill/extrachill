<?php
/**
 * Focused behavior tests for the team claims CLI adapter.
 */

namespace {
	if ( ! function_exists( 'wp_get_ability' ) ) {
		// Real WordPress is bootstrapped elsewhere; these global doubles would
		// collide with core. Run standalone: `php tests/ClaimsCommandTest.php`.
		define( 'ABSPATH', __DIR__ . '/' );
		define( 'CLAIMS_COMMAND_STANDALONE', true );

		$GLOBALS['claims_messages']  = array();
		$GLOBALS['claims_calls']     = array();
		$GLOBALS['claims_current']   = 0;
		$GLOBALS['claims_abilities'] = array();

		class WP_CLI {
			public static function error( string $message ): void {
				throw new RuntimeException( $message );
			}

			public static function success( string $message ): void {
				$GLOBALS['claims_messages'][] = 'Success: ' . $message;
			}

			public static function log( string $message ): void {
				$GLOBALS['claims_messages'][] = $message;
			}
		}

		class WP_Error {
			private $message;
			public function __construct( string $code, string $message ) {
				$this->message = $message;
			}
			public function get_error_message(): string {
				return $this->message;
			}
		}

		class Claims_Fake_Ability {
			private $name;
			private $result;
			public function __construct( string $name, $result ) {
				$this->name   = $name;
				$this->result = $result;
			}
			public function execute( array $input ) {
				$GLOBALS['claims_calls'][] = array( $this->name, $input );
				return is_callable( $this->result ) ? call_user_func( $this->result, $input ) : $this->result;
			}
		}

		function wp_get_ability( string $name ) {
			return $GLOBALS['claims_abilities'][ $name ] ?? null;
		}

		function is_wp_error( $value ): bool {
			return $value instanceof WP_Error;
		}

		function get_current_user_id(): int {
			return $GLOBALS['claims_current'];
		}

		function wp_set_current_user( int $id ): void {
			$GLOBALS['claims_current'] = $id;
		}

		function get_super_admins(): array {
			return array( 'admin' );
		}

		function get_user_by( string $field, string $value ) {
			return 'admin' === $value ? (object) array( 'ID' => 7 ) : false;
		}

		function current_user_can( string $cap ): bool {
			return 7 === $GLOBALS['claims_current'];
		}

		function wp_json_encode( $value, int $flags = 0 ): string {
			return (string) json_encode( $value, $flags );
		}

		function claims_assert_same( $expected, $actual, string $message ): void {
			if ( $expected !== $actual ) {
				throw new RuntimeException( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
			}
		}

		function claims_reset( array $abilities ): void {
			$GLOBALS['claims_messages']  = array();
			$GLOBALS['claims_calls']     = array();
			$GLOBALS['claims_current']   = 0;
			$GLOBALS['claims_abilities'] = array();
			foreach ( $abilities as $name => $result ) {
				$GLOBALS['claims_abilities'][ $name ] = new Claims_Fake_Ability( $name, $result );
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( defined( 'CLAIMS_COMMAND_STANDALONE' ) ) {
		function format_items( string $format, array $items, array $fields ): void {
			$GLOBALS['claims_messages'][] = $format . ':' . implode( ',', array_column( $items, 'id' ) );
		}
	}
}

namespace {
	use ExtraChill\CLI\Commands\Users\ClaimsCommand;

	if ( defined( 'CLAIMS_COMMAND_STANDALONE' ) ) {
		require_once dirname( __DIR__ ) . '/inc/Commands/Users/ClaimsCommand.php';

		$artist_claim = array(
			'id'               => 4,
			'artist_term_id'   => 40,
			'artist_name'      => 'Signal Artist',
			'claimant_user_id' => 11,
			'status'           => 'pending',
			'version'          => 3,
			'created_at'       => '2024-01-01 00:00:00',
			'evidence_url'     => 'https://signal.example',
		);
		$venue_claim  = array(
			'id'               => 9,
			'venue_term_id'    => 90,
			'claimant_user_id' => 12,
			'status'           => 'pending',
			'version'          => 1,
			'created_at'       => '2024-01-02 00:00:00',
		);
		$abilities    = array(
			'extrachill/list-artist-claims'  => array( $artist_claim ),
			'extrachill/list-venue-claims'   => array( $venue_claim ),
			'extrachill/review-artist-claim' => static fn( $input ) => array( 'status' => $input['decision'] ),
			'extrachill/review-venue-claim'  => static fn( $input ) => array( 'status' => $input['decision'] ),
		);
		$command      = new ClaimsCommand();

		// list: every registered type, pending by default, as a bare CLI run acting as the super admin.
		claims_reset( $abilities );
		$command->list_( array(), array( 'format' => 'json' ) );
		claims_assert_same( 7, $GLOBALS['claims_current'], 'Bare CLI runs act as the first super admin.' );
		claims_assert_same(
			array(
				array( 'extrachill/list-artist-claims', array( 'status' => 'pending' ) ),
				array( 'extrachill/list-venue-claims', array( 'status' => 'pending' ) ),
			),
			$GLOBALS['claims_calls'],
			'List must query each type for pending claims.'
		);
		$rows = json_decode( $GLOBALS['claims_messages'][0], true );
		claims_assert_same( array( 4, 9 ), array_column( $rows, 'id' ), 'List must merge both types.' );
		claims_assert_same( array( 'artist', 40, 'Signal Artist', 'https://signal.example' ), array( $rows[0]['type'], $rows[0]['team_id'], $rows[0]['team_name'], $rows[0]['evidence_url'] ), 'Artist rows are normalized.' );
		claims_assert_same( array( 'venue', 90 ), array( $rows[1]['type'], $rows[1]['team_id'] ), 'Venue rows are normalized.' );

		// list --type --status, table output.
		claims_reset( $abilities );
		$command->list_( array(), array( 'type' => 'venue', 'status' => 'approved' ) );
		claims_assert_same( array( array( 'extrachill/list-venue-claims', array( 'status' => 'approved' ) ) ), $GLOBALS['claims_calls'], 'Type and status filters pass through.' );
		claims_assert_same( array( 'table:9' ), $GLOBALS['claims_messages'], 'Table output renders the rows.' );

		// approve: type and expected_version are read from the pending claim.
		claims_reset( $abilities );
		$command->approve( array( '4' ), array() );
		claims_assert_same(
			array( 'extrachill/review-artist-claim', array( 'claim_id' => 4, 'decision' => 'approved', 'expected_version' => 3 ) ),
			end( $GLOBALS['claims_calls'] ),
			'Approve must call the artist review ability with the fetched version.'
		);
		claims_assert_same( 'Success: Artist claim #4 approved. The claimant has been emailed.', end( $GLOBALS['claims_messages'] ), 'Approve reports success.' );

		// reject: reason passes through to the review ability.
		claims_reset( $abilities );
		$command->reject( array( '9' ), array( 'reason' => '  Could not verify ownership.  ' ) );
		claims_assert_same(
			array( 'extrachill/review-venue-claim', array( 'claim_id' => 9, 'decision' => 'rejected', 'expected_version' => 1, 'reason' => 'Could not verify ownership.' ) ),
			end( $GLOBALS['claims_calls'] ),
			'Reject must pass the reason to the venue review ability.'
		);

		// Explicit --type and --expected-version skip the lookup.
		claims_reset( $abilities );
		$command->reject( array( '9' ), array( 'type' => 'venue', 'expected-version' => '5' ) );
		claims_assert_same(
			array( array( 'extrachill/review-venue-claim', array( 'claim_id' => 9, 'decision' => 'rejected', 'expected_version' => 5 ) ) ),
			$GLOBALS['claims_calls'],
			'Explicit type and version go straight to review.'
		);

		// Unknown claim and ability errors surface as CLI errors.
		claims_reset( $abilities );
		try {
			$command->approve( array( '99' ), array() );
			throw new LogicException( 'Missing claim must error.' );
		} catch ( RuntimeException $e ) {
			claims_assert_same( true, false !== strpos( $e->getMessage(), 'not in the pending queue' ), 'Missing claim error is explicit.' );
		}
		$abilities['extrachill/review-artist-claim'] = new WP_Error( 'artist_claim_version_conflict', 'The claim changed.' );
		claims_reset( $abilities );
		try {
			$command->approve( array( '4' ), array() );
			throw new LogicException( 'Review errors must surface.' );
		} catch ( RuntimeException $e ) {
			claims_assert_same( 'The claim changed.', $e->getMessage(), 'Ability errors surface verbatim.' );
		}

		fwrite( STDOUT, "ClaimsCommand tests passed.\n" );
	}
}
