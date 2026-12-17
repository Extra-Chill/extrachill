<?php
/**
 * Promoter authority domain tests.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone harness bundles WordPress stubs and test doubles.

use ExtraChillEvents\Abilities\PromoterAuthorityAbilities;
use ExtraChillEvents\Abilities\PromoterWorkspaceAbilities;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\PromoterWorkspace;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/tests/fixtures/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! class_exists( 'WP_Error' ) ) {
	/** Minimal WordPress error double. */
	class WP_Error {
		/**
		 * Error code.
		 *
		 * @var string
		 */
		private $code;
		/**
		 * Error message.
		 *
		 * @var string
		 */
		private $message;
		/**
		 * Error data.
		 *
		 * @var mixed
		 */
		private $data;
		public function __construct( $code, $message = '', $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code; }
		public function get_error_message() {
			return $this->message; }
		public function get_error_data() {
			return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error; }
}
if ( ! function_exists( '__' ) ) {
	function __( $text ) {
		return $text; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value ); }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value ) {
		return json_encode( $value ); }
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default_value = false ) {
		return $GLOBALS['promoter_test']['options'][ $key ] ?? $default_value; }
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$term = $GLOBALS['promoter_test']['terms'][ $term_id ] ?? null;
		return $term && ( '' === $taxonomy || $taxonomy === $term->taxonomy ) ? $term : null;
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		return $GLOBALS['promoter_test']['users'][ $user_id ] ?? false; }
}
if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user_id, $capability, ...$args ) {
		if ( 'ec_access_promoter' === $capability ) {
			return array( 'exist' ) === \ExtraChillEvents\Core\TeamCapabilities::map_meta_cap( array(), $capability, (int) $user_id, $args );
		}
		if ( 'manage_options' === $capability ) {
			return ! empty( $GLOBALS['promoter_test']['administrators'][ $user_id ] );
		}
		return TeamAuthorization::ACCESS_CAPABILITY === $capability && ! empty( $GLOBALS['promoter_test']['team_access'][ $user_id ] ); }
}
if ( ! function_exists( 'ec_feature_available' ) ) {
	function ec_feature_available( $feature, $user_id = null ) {
		return TeamAuthorization::FEATURE === $feature && ! empty( $GLOBALS['promoter_test']['feature_access'][ $user_id ] );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return $GLOBALS['promoter_test']['current_user_id']; }
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback ) {
		$GLOBALS['promoter_test']['actions'][ $hook ][] = $callback; }
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $definition ) {
		$GLOBALS['promoter_test']['abilities'][ $name ] = $definition; }
}

require_once __DIR__ . '/Support/post-fixtures.php';
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return ec_events_test_fixture_post( $post_id );
	}
}
if ( ! function_exists( 'wp_get_post_terms' ) ) {
	function wp_get_post_terms( $post_id, $taxonomy ) {
		return ec_events_test_fixture_post_terms( $post_id, $taxonomy );
	}
}

require_once __DIR__ . '/Support/team-members-fake.php';
require_once __DIR__ . '/../../extrachill-users/inc/teams/TeamMembershipRepository.php';
require_once __DIR__ . '/../../extrachill-booking/inc/Core/BookingSchema.php';
require_once dirname( __DIR__ ) . '/inc/core/VenueMembershipRepository.php';
require_once dirname( __DIR__ ) . '/inc/core/TeamAuthorization.php';
require_once __DIR__ . '/Support/promoter-term-meta-fake.php';
require_once dirname( __DIR__ ) . '/inc/core/PromoterAuthorityRepository.php';
require_once dirname( __DIR__ ) . '/inc/core/VenueOnboardingAdapter.php';
require_once dirname( __DIR__ ) . '/inc/core/PromoterWorkspace.php';
require_once dirname( __DIR__ ) . '/inc/Abilities/PromoterAuthorityAbilities.php';
require_once dirname( __DIR__ ) . '/inc/Abilities/PromoterWorkspaceAbilities.php';
require_once __DIR__ . '/fixtures/promoter-link-pages-principal.php';
require_once dirname( __DIR__ ) . '/inc/core/TeamCapabilities.php';
require_once dirname( __DIR__ ) . '/inc/core/event-management-authority.php';
require_once dirname( __DIR__ ) . '/inc/core/RsvpPassesTable.php';
require_once dirname( __DIR__ ) . '/inc/core/owner-guest-list.php';
require_once dirname( __DIR__ ) . '/inc/core/guest-list-requests.php';

/** Drives the promoter authority abilities as an explicit acting user. */
final class PromoterAuthorityActor {
	/** @var PromoterAuthorityAbilities */
	private $abilities;

	public function __construct() {
		$this->abilities = new PromoterAuthorityAbilities();
	}

	public function verify( int $actor_user_id, int $promoter_term_id, ?int $owner_user_id = null ) {
		$input = array( 'promoter_term_id' => $promoter_term_id );
		if ( null !== $owner_user_id ) {
			$input['owner_user_id'] = $owner_user_id;
		}
		return $this->run( $actor_user_id, 'verify', $input );
	}

	public function revoke_organization( int $actor_user_id, int $promoter_term_id, int $expected_version ) {
		return $this->run(
			$actor_user_id,
			'revoke_organization',
			array(
				'promoter_term_id' => $promoter_term_id,
				'expected_version' => $expected_version,
			)
		);
	}

	public function create_membership( int $actor_user_id, int $promoter_term_id, int $user_id, bool $is_owner ) {
		return $this->run(
			$actor_user_id,
			'create_membership',
			array(
				'promoter_term_id' => $promoter_term_id,
				'user_id'          => $user_id,
				'is_owner'         => $is_owner,
			)
		);
	}

	public function update_membership( int $actor_user_id, int $promoter_term_id, int $user_id, bool $is_owner, int $expected_version ) {
		return $this->run(
			$actor_user_id,
			'update_membership',
			array(
				'promoter_term_id' => $promoter_term_id,
				'user_id'          => $user_id,
				'is_owner'         => $is_owner,
				'expected_version' => $expected_version,
			)
		);
	}

	public function revoke_membership( int $actor_user_id, int $promoter_term_id, int $user_id, int $expected_version ) {
		return $this->run(
			$actor_user_id,
			'revoke_membership',
			array(
				'promoter_term_id' => $promoter_term_id,
				'user_id'          => $user_id,
				'expected_version' => $expected_version,
			)
		);
	}

	public function set_membership_access( int $actor_user_id, int $promoter_term_id, int $user_id, bool $enabled, int $expected_version ) {
		return $this->run(
			$actor_user_id,
			'set_membership_access',
			array(
				'promoter_term_id' => $promoter_term_id,
				'user_id'          => $user_id,
				'enabled'          => $enabled,
				'expected_version' => $expected_version,
			)
		);
	}

	public function list_memberships( int $actor_user_id, int $promoter_term_id ) {
		return $this->run( $actor_user_id, 'list_memberships', array( 'promoter_term_id' => $promoter_term_id ) );
	}

	/** Execute one ability as the actor, keeping any active principal on that same user. */
	private function run( int $actor_user_id, string $operation, array $input ) {
		$previous_user  = $GLOBALS['promoter_test']['current_user_id'];
		$has_venue_user = isset( $GLOBALS['venue_membership_test'] );
		$previous_venue = $has_venue_user ? ( $GLOBALS['venue_membership_test']['current_user_id'] ?? 0 ) : 0;
		$has_principal  = array_key_exists( 'principal_user_id', $GLOBALS['promoter_link_page_fixture'] ?? array() );
		$previous_agent = $has_principal ? $GLOBALS['promoter_link_page_fixture']['principal_user_id'] : null;

		$GLOBALS['promoter_test']['current_user_id'] = $actor_user_id;
		if ( $has_venue_user ) {
			$GLOBALS['venue_membership_test']['current_user_id'] = $actor_user_id;
		}
		if ( $has_principal ) {
			$GLOBALS['promoter_link_page_fixture']['principal_user_id'] = $actor_user_id;
		}
		try {
			return $this->abilities->$operation( $input );
		} finally {
			$GLOBALS['promoter_test']['current_user_id'] = $previous_user;
			if ( $has_venue_user ) {
				$GLOBALS['venue_membership_test']['current_user_id'] = $previous_venue;
			}
			if ( $has_principal ) {
				$GLOBALS['promoter_link_page_fixture']['principal_user_id'] = $previous_agent;
			}
		}
	}
}

/** Minimal transaction-aware database double for promoter authority. */
final class PromoterAuthorityWpdb {
	/**
	 * Current site table prefix.
	 *
	 * @var string
	 */
	public $base_prefix = 'wp_';
	public $prefix = 'wp_7_';
	/** @var string Current site taxonomy table. */
	public $term_taxonomy = 'wp_7_term_taxonomy';
	public $terms = 'wp_7_terms';
	public $termmeta = 'wp_7_termmeta';
	public $queries = array();
	/**
	 * Last database error.
	 *
	 * @var string
	 */
	public $last_error = '';
	/**
	 * Last inserted identifier.
	 *
	 * @var int
	 */
	public $insert_id = 0;
	/**
	 * Rows grouped by table.
	 *
	 * @var array
	 */
	public $rows = array();
	/**
	 * Whether activity writes should fail.
	 *
	 * @var bool
	 */
	/** @var bool Whether the bounded identity read should fail. */
	public $fail_identity_read = false;
	/** @var int Number of bounded identity reads. */
	public $identity_queries = 0;
	/** @var string Last bounded identity query. */
	public $identity_query = '';
	/**
	 * Whether an external organization insert should win a simulated race.
	 *
	 * @var bool
	 */
	public $race_organization_insert = false;
	/**
	 * Whether organization insertion should fail without a winner.
	 *
	 * @var bool
	 */
	public $fail_organization_insert = false;
	/**
	 * Transaction snapshot.
	 *
	 * @var array|null
	 */
	private $snapshot;
	/** @var string|null */
	private $page_status_snapshot;
	/**
	 * Simulated externally committed organization winner.
	 *
	 * @var array|null
	 */
	private $external_winner;

	public function esc_like( $value ) { return addcslashes( $value, '_%' ); }

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[dsi]/',
			static function ( $placeholder ) use ( &$args, &$i ) {
				$value = $args[ $i++ ];
				if ( '%i' === $placeholder[0] ) {
					return (string) $value;
				}
				return '%d' === $placeholder[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function get_var( $query ) {
		$this->queries[] = $query;

		$query            = ec_team_fake_sql( $query );
		$this->last_error = '';
		if ( preg_match( '/SELECT term_id FROM \\S+ WHERE term_id = (\\d+) FOR UPDATE/', $query, $match ) ) {
			return isset( $GLOBALS['promoter_test']['terms'][ $match[1] ] ) || isset( $GLOBALS['venue_membership_test']['terms'][ $match[1] ] ) ? $match[1] : null;
		}
		if ( false === strpos( $query, 'SELECT 1 FROM ' . ec_team_fake_partition( 'promoter' ) . ' AS membership' ) ) {
			return null;
		}
		++$this->identity_queries;
		$this->identity_query = $query;
		if ( $this->fail_identity_read ) {
			$this->last_error = 'simulated promoter identity read failure';
			return null;
		}
		preg_match( '/membership\.user_id = (\d+)/', $query, $user_match );
		preg_match( "/membership\.status = '([^']+)'/", $query, $status_match );
		foreach ( $this->rows[ ec_team_fake_partition( 'promoter' ) ] ?? array() as $membership ) {
			if ( (int) $membership['user_id'] !== (int) $user_match[1] || stripslashes( $status_match[1] ) !== $membership['status'] ) {
				continue;
			}
			$promoter_term_id = (int) $membership['promoter_term_id'];
			$term             = $GLOBALS['promoter_test']['terms'][ $promoter_term_id ] ?? null;
			foreach ( $this->rows[ ec_promoter_fake_table() ] ?? array() as $organization ) {
				if ( (int) $organization['promoter_term_id'] === $promoter_term_id && PromoterAuthorityRepository::STATUS_ACTIVE === $organization['status'] && $term && 'promoter' === $term->taxonomy ) {
					return '1';
				}
			}
		}
		return null;
	}

	public function insert( $table, $row ) {

		list( $table, $row ) = ec_team_fake_write( $table, $row );
		$this->last_error    = '';


		if ( ec_promoter_fake_table() === $table && $this->race_organization_insert ) {
			$this->race_organization_insert = false;
			$this->last_error               = 'Duplicate entry for promoter term';
			$row['id']                      = ++$this->insert_id;
			$this->external_winner          = $row;
			return false;
		}
		if ( ec_promoter_fake_table() === $table && $this->fail_organization_insert ) {
			$this->last_error = 'Storage engine unavailable';
			return false;
		}
		foreach ( $this->rows[ $table ] ?? array() as $existing ) {

			if ( isset( $row['promoter_term_id'] ) && isset( $row['user_id'] ) && (int) $existing['promoter_term_id'] === (int) $row['promoter_term_id'] && (int) ( $existing['user_id'] ?? 0 ) === (int) $row['user_id'] ) {
				$this->last_error = 'duplicate promoter user';
				return false;
			}
			if ( isset( $row['promoter_term_id'] ) && ! isset( $row['user_id'] ) && ! isset( $row['venue_term_id'] ) && ! isset( $row['event'] ) && (int) $existing['promoter_term_id'] === (int) $row['promoter_term_id'] ) {
				$this->last_error = 'duplicate promoter';
				return false;
			}
		}
		$row['id']              = ++$this->insert_id;
		$this->rows[ $table ][] = $row;
		return 1;
	}

	public function update( $table, $data, $where ) {
		list( $table, $data, $where ) = ec_team_fake_write( $table, $data, $where );
		$this->last_error             = '';
		foreach ( $this->rows[ $table ] ?? array() as $id => $row ) {
			if ( (int) $row['promoter_term_id'] === (int) $where['promoter_term_id'] && (int) $row['user_id'] === (int) $where['user_id'] && (int) $row['version'] === (int) $where['version'] ) {
				$this->rows[ $table ][ $id ] = array_merge( $row, $data );
				return 1;
			}
		}
		return 0;
	}

	public function query( $query ) {

		$query            = ec_team_fake_sql( $query );
		$this->last_error = '';
		if ( 'START TRANSACTION' === $query ) {
			$this->snapshot             = $this->rows;
			$this->page_status_snapshot = $GLOBALS['promoter_test']['page_status'] ?? null;
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			$this->rows = $this->snapshot;
			if ( null !== $this->page_status_snapshot ) {
				$GLOBALS['promoter_test']['page_status'] = $this->page_status_snapshot;
			}
			if ( $this->external_winner ) {
				$this->rows[ ec_promoter_fake_table() ][] = $this->external_winner;
				$this->external_winner = null;
			}

			return 1;
		}
		if ( 'COMMIT' === $query ) {
			$this->snapshot             = null;
			$this->page_status_snapshot = null;
			return 1;
		}

		if ( preg_match( '/UPDATE (\S+) SET (.+) WHERE promoter_term_id = (\d+)(?: AND user_id = (\d+))? AND version = (\d+)/', $query, $match ) ) {
			$table = $match[1];
			if ( ! isset( $this->rows[ $table ] ) ) {
				return 0;
			}
			foreach ( $this->rows[ $table ] as &$row ) {
				if ( (int) $row['promoter_term_id'] !== (int) $match[3] || ( ! empty( $match[4] ) && (int) $row['user_id'] !== (int) $match[4] ) || (int) $row['version'] !== (int) $match[5] ) {
					continue;
				}
				++$row['version'];
				if ( preg_match( "/status = '([^']+)'/", $match[2], $status ) ) {
					$row['status'] = $status[1]; }
				if ( preg_match( '/is_owner = (\d+)/', $match[2], $owner ) ) {
					$row['is_owner'] = (int) $owner[1]; }
				if ( preg_match( '/revoked_by_user_id = (\d+)/', $match[2], $revoker ) ) {
					$row['revoked_by_user_id'] = (int) $revoker[1]; }
				if ( preg_match_all( "/'([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]+)'/", $match[2], $dates ) ) {
					$row['updated_at'] = $dates[1][0];
					if ( false !== strpos( $match[2], 'revoked_at' ) ) {
						$row['revoked_at'] = end( $dates[1] ); }
				}
				unset( $row );
				return 1;
			}
			unset( $row );
			return 0;
		}
		return false;
	}

	public function get_row( $query, $output = null ) {

		$query = ec_team_fake_sql( $query );
		unset( $output );
		$this->last_error = '';

		if ( preg_match( '/FROM (\S+) WHERE venue_term_id = (\d+) AND user_id = (\d+)/', $query, $venue_match ) ) {
			foreach ( $this->rows[ $venue_match[1] ] ?? array() as $row ) {
				if ( (int) $row['venue_term_id'] === (int) $venue_match[2] && (int) $row['user_id'] === (int) $venue_match[3] ) {
					return $row;
				}
			}
			return null;
		}
		if ( ! preg_match( '/FROM (\S+) WHERE promoter_term_id = (\d+)(?: AND user_id = (\d+))?/', $query, $match ) ) {
			return null;
		}
		foreach ( $this->rows[ $match[1] ] ?? array() as $row ) {
			if ( (int) $row['promoter_term_id'] === (int) $match[2] && ( empty( $match[3] ) || (int) $row['user_id'] === (int) $match[3] ) ) {
				return $row;
			}
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		if ( str_contains( $query, "meta_key = '_ec_promoter_status'" ) ) {
			$query = preg_replace( '/SELECT DISTINCT term_id FROM \\S+ .+ LIMIT (\\d+)/', "SELECT * FROM wp_7_promoter_term_meta_fixture WHERE status = 'active' ORDER BY promoter_term_id ASC LIMIT $1", $query );
		}
		$query = ec_team_fake_sql( $query );
		unset( $output );
		$this->last_error = '';
		if ( preg_match( "/FROM (\S+) WHERE status = 'active' ORDER BY promoter_term_id ASC LIMIT (\d+)/", $query, $organization_match ) ) {
			if ( ! empty( $GLOBALS['promoter_test']['fail_active_organization_list'] ) ) {
				$this->last_error = 'simulated approved promoter query failure';
				return array();
			}
			$rows = array_values(
				array_filter(
					$this->rows[ $organization_match[1] ] ?? array(),
					static function ( $row ) {
						return PromoterAuthorityRepository::STATUS_ACTIVE === $row['status'];
					}
				)
			);
			usort( $rows, static function ( $left, $right ) { return (int) $left['promoter_term_id'] <=> (int) $right['promoter_term_id'];
			} );
			return array_map( static function ( $row ) { return array( 'term_id' => $row['promoter_term_id'] ); }, array_slice( $rows, 0, (int) $organization_match[2] ) );
		}
		if ( preg_match( "/FROM (\S+) WHERE user_id = (\d+) AND status = 'active' ORDER BY promoter_term_id ASC, id ASC LIMIT (\d+)/", $query, $membership_match ) ) {
			$rows = array_values(
				array_filter(
					$this->rows[ $membership_match[1] ] ?? array(),
					static function ( $row ) use ( $membership_match ) {
						return (int) $row['user_id'] === (int) $membership_match[2] && PromoterAuthorityRepository::STATUS_ACTIVE === $row['status'];
					}
				)
			);
			usort( $rows, static function ( $left, $right ) { return (int) $left['promoter_term_id'] <=> (int) $right['promoter_term_id'];
			} );
			return array_slice( $rows, 0, (int) $membership_match[3] );
		}
		if ( preg_match( '/FROM (\S+) WHERE venue_term_id = (\d+)/', $query, $venue_match ) ) {
			return array_values(
				array_filter(
					$this->rows[ $venue_match[1] ] ?? array(),
					static function ( $row ) use ( $venue_match ) {
						return (int) $row['venue_term_id'] === (int) $venue_match[2];
					}
				)
			);
		}
		preg_match( '/FROM (\S+) WHERE promoter_term_id = (\d+)/', $query, $match );
		$venue_term_id = preg_match( '/AND venue_term_id = (\d+)/', $query, $pair_match ) ? (int) $pair_match[1] : 0;
		return array_values(
			array_filter(
				$this->rows[ $match[1] ] ?? array(),
				static function ( $row ) use ( $match, $venue_term_id ) {
					return (int) $row['promoter_term_id'] === (int) $match[2] && ( 0 === $venue_term_id || (int) $row['venue_term_id'] === $venue_term_id );
				}
			)
		);
	}

	public function get_col( $query ) {

		$query            = ec_team_fake_sql( $query );
		$this->last_error = '';
		if ( preg_match( "/SELECT (?:DISTINCT )?venue_term_id FROM (\S+) WHERE status = '([^']+)' ORDER BY venue_term_id ASC/", $query, $active_venue_match ) ) {
			$ids = array();
			foreach ( $this->rows[ $active_venue_match[1] ] ?? array() as $row ) {
				if ( $active_venue_match[2] === $row['status'] ) {
					$ids[] = $row['venue_term_id'];
				}
			}
			sort( $ids );
			return array_values( array_unique( $ids ) );
		}
		if ( preg_match( "/FROM (\S+) WHERE user_id = (\d+) AND status = '([^']+)' ORDER BY venue_term_id ASC/", $query, $venue_match ) ) {
			$ids = array();
			foreach ( $this->rows[ $venue_match[1] ] ?? array() as $row ) {
				if ( (int) $row['user_id'] === (int) $venue_match[2] && $venue_match[3] === $row['status'] ) {
					$ids[] = $row['venue_term_id'];
				}
			}
			sort( $ids );
			return $ids;
		}
		preg_match( "/FROM (\\S+) WHERE promoter_term_id = (\\d+) AND action = '([^']+)' AND status = '([^']+)'/", $query, $match );
		$ids = array();
		foreach ( $this->rows[ $match[1] ] ?? array() as $row ) {
			if ( (int) $row['promoter_term_id'] === (int) $match[2] && stripslashes( $match[3] ) === $row['action'] && $match[4] === $row['status'] ) {
				$ids[] = $row['venue_term_id'];
			}
		}
		sort( $ids );
		return $ids;
	}
}

/** Covers verified promoter organization authority. */
final class PromoterAuthorityTest extends TestCase {
	protected function setUp(): void {
		unset( $GLOBALS['promoter_link_page_fixture']['principal_user_id'] );
		unset( $GLOBALS['promoter_link_page_fixture']['principal_capabilities'] );
		$GLOBALS['promoter_test']         = array(
			'options'         => array(
				BookingSchema::VERSION_OPTION           => BookingSchema::SCHEMA_VERSION,

			),
			'terms'           => array(
				100 => (object) array(
					'term_id'  => 100,
					'taxonomy' => 'promoter',
					'name'     => 'Extra Chill',
				),
				101 => (object) array(
					'term_id'  => 101,
					'taxonomy' => 'venue',
				),
				102 => (object) array(
					'term_id'  => 102,
					'taxonomy' => 'promoter',
					'name'     => 'Second Promoter',
				),
				200 => (object) array(
					'term_id'  => 200,
					'taxonomy' => 'venue',
					'name'     => 'The Royal American',
				),
				201 => (object) array(
					'term_id'  => 201,
					'taxonomy' => 'venue',
					'name'     => 'Charleston Pour House',
				),
			),
			'users'           => array(
				1 => (object) array(
					'ID'           => 1,
					'display_name' => 'Admin',
				),
				2 => (object) array(
					'ID'           => 2,
					'display_name' => 'Chris',
				),
				3 => (object) array(
					'ID'           => 3,
					'display_name' => 'Gardner',
				),
				4 => (object) array(
					'ID'           => 4,
					'display_name' => 'Venue Owner One',
				),
				5 => (object) array(
					'ID'           => 5,
					'display_name' => 'Venue Owner Two',
				),
				6 => (object) array(
					'ID'           => 6,
					'display_name' => 'Other Promoter',
				),
			),
			'administrators'  => array( 1 => true ),
			'team_access'     => array(
				2 => true,
				3 => true,
				4 => true,
				5 => true,
				6 => true,
			),
			'feature_access'  => array(
				2 => true,
				3 => true,
				4 => true,
				5 => true,
				6 => true,
			),
			'current_user_id' => 1,
			'actions'         => array(),
			'abilities'       => array(),
			'database_errors' => array(),
		);
		$GLOBALS['venue_membership_test'] = array(
			'options'           => array(
				BookingSchema::VERSION_OPTION           => BookingSchema::SCHEMA_VERSION,

			),
			'terms'             => $GLOBALS['promoter_test']['terms'],
			'users'             => $GLOBALS['promoter_test']['users'],
			'administrators'    => $GLOBALS['promoter_test']['administrators'],
			'team_access'       => $GLOBALS['promoter_test']['team_access'],
			'feature_available' => true,
			'current_user_id'   => 1,
			'abilities'         => array(),
		);
		$GLOBALS['ec_test_filters']       = array();
		add_filter( 'extrachill_users_team_onboarding_adapters', array( \ExtraChillEvents\Core\VenueOnboardingAdapter::class, 'register' ) );
		add_action(
			'extrachill_events_promoter_authority_database_error',
			static function ( array $context ): void {
				$GLOBALS['promoter_test']['database_errors'][] = $context;
			}
		);
		$GLOBALS['wpdb'] = new PromoterAuthorityWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test double.
	}

	/** Organizations live only in term metadata; a term without it is unverified. */
	public function test_organization_reads_only_term_metadata(): void {
		$repository = new PromoterAuthorityRepository();
		$this->assertNull( $repository->get_organization( 100 ) );
		$this->assertStringNotContainsString( 'ec_promoter_organizations', implode( "\n", $GLOBALS['wpdb']->queries ) );
		update_term_meta( 100, '_ec_promoter_verification', array( 'version' => 2 ) );
		update_term_meta( 100, '_ec_promoter_status', 'active' );
		$this->assertSame( 2, $repository->get_organization( 100 )['version'] );
		$this->assertSame( 'active', $repository->get_organization( 100 )['status'] );
	}

	/** Revocation retains members but removes all promoter-derived event authority. */
	public function test_organization_revocation_removes_event_and_guest_list_authority(): void {
		$service = new PromoterAuthorityActor();
		$this->assertIsArray( $service->verify( 1, 100, 2 ) );
		$this->assertIsArray( $service->create_membership( 2, 100, 3, false ) );
		$GLOBALS['promoter_test']['posts'][900] = (object) array(
			'ID'          => 900,
			'post_type'   => 'data_machine_events',
			'post_author' => 1,
		);
		$GLOBALS['promoter_test']['post_terms'][900]['promoter'] = array( $GLOBALS['promoter_test']['terms'][100] );

		$this->assertTrue( extrachill_events_user_can_manage_event( 3, 900 ) );
		$this->assertTrue( extrachill_events_user_can_manage_owner_list( 3, 'promoter', 100 ) );
		$this->assertSame( array( 1, 2, 3 ), extrachill_events_event_manager_user_ids( 900 ) );

		$this->assertIsArray( $service->revoke_organization( 1, 100, 1 ) );
		$this->assertIsArray( ( new PromoterAuthorityRepository() )->get_active_membership( 100, 3 ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( 3, 900 ) );
		$this->assertFalse( extrachill_events_user_can_manage_owner_list( 3, 'promoter', 100 ) );
		$this->assertSame( array( 1 ), extrachill_events_event_manager_user_ids( 900 ) );

		$GLOBALS['wpdb']->rows[ ec_promoter_fake_table() ] = array();
		$this->assertFalse( extrachill_events_user_can_manage_event( 3, 900 ) );
		$this->assertFalse( extrachill_events_user_can_manage_owner_list( 3, 'promoter', 100 ) );
		$this->assertSame( array( 1 ), extrachill_events_event_manager_user_ids( 900 ) );
	}

	public function test_schema_table_names_are_site_scoped(): void {
		$this->assertSame( 'wp_7_termmeta', $GLOBALS['wpdb']->termmeta );
		$this->assertSame( 'wp_7_ec_promoter_members', ec_team_fake_partition( 'promoter' ) );
	}

	/** The bounded promoter predicate requires active membership, organization, and taxonomy identity. */
	public function test_active_promoter_existence_predicate_uses_canonical_authority_state(): void {
		$service    = new PromoterAuthorityActor();
		$repository = new PromoterAuthorityRepository();
		$service->verify( 1, 100, 2 );
		$service->create_membership( 2, 100, 3, false );

		$this->assertTrue( $repository->has_active_organization_for_user( 2 ) );
		$this->assertTrue( $repository->has_active_organization_for_user( 3 ) );
		$this->assertFalse( $repository->has_active_organization_for_user( 4 ) );
		$service->revoke_membership( 2, 100, 3, 1 );
		$this->assertFalse( $repository->has_active_organization_for_user( 3 ) );
		$term = $GLOBALS['promoter_test']['terms'][100];
		unset( $GLOBALS['promoter_test']['terms'][100] );
		$this->assertFalse( $repository->has_active_organization_for_user( 2 ) );
		$GLOBALS['promoter_test']['terms'][100] = $term;
		foreach ( $GLOBALS['wpdb']->rows[ ec_promoter_fake_table() ] as &$organization ) {
			$organization['status'] = PromoterAuthorityRepository::STATUS_REVOKED;
		}
		unset( $organization );
		$this->assertFalse( $repository->has_active_organization_for_user( 2 ) );
		$GLOBALS['wpdb']->fail_identity_read = true;
		$this->assertSame( 'promoter_membership_list_failed', $repository->has_active_organization_for_user( 2 )->get_error_code() );
		$this->assertSame( 7, $GLOBALS['wpdb']->identity_queries );
		$this->assertStringContainsString( 'SELECT 1 FROM wp_7_ec_promoter_members AS membership', $GLOBALS['wpdb']->identity_query );
		$this->assertStringContainsString( 'LIMIT 1', $GLOBALS['wpdb']->identity_query );
	}

	public function test_verification_requires_exact_term_and_users_and_does_not_enroll_admin(): void {
		$service      = new PromoterAuthorityActor();
		$invalid_term = $service->verify( 1, 101, 2 );
		$this->assertSame( 'invalid_promoter_authority_term', $invalid_term->get_error_code() );
		$invalid_user = $service->verify( 1, 100, 99 );
		$this->assertSame( 'invalid_promoter_authority_user', $invalid_user->get_error_code() );

		$result = $service->verify( 1, 100, 2 );
		$this->assertSame( 100, $result['organization']['promoter_term_id'] );
		$this->assertTrue( $result['membership']['is_owner'] );
		$this->assertSame( 2, $result['membership']['user_id'] );
		$this->assertNull( ( new PromoterAuthorityRepository() )->get_membership( 100, 1 ) );
		$this->assertSame( 'promoter_organization_exists', $service->verify( 1, 100, 3 )->get_error_code() );
	}

	public function test_concurrent_verification_loser_returns_exact_winner_conflict(): void {
		$GLOBALS['wpdb']->race_organization_insert = true;

		$error = ( new PromoterAuthorityActor() )->verify( 1, 100, 2 );
		$this->assertSame( 'promoter_organization_exists', $error->get_error_code() );
		$this->assertSame(
			array(
				'status'          => 409,
				'current_version' => 1,
			),
			$error->get_error_data()
		);
		$this->assertSame( 'promoter_organization_create_race_lost', $GLOBALS['promoter_test']['database_errors'][0]['code'] );
		$this->assertSame( 'Duplicate entry for promoter term', $GLOBALS['promoter_test']['database_errors'][0]['database_error'] );
	}

	public function test_unrelated_organization_insert_failure_remains_safe_500(): void {
		$GLOBALS['wpdb']->fail_organization_insert = true;

		$error = ( new PromoterAuthorityActor() )->verify( 1, 100, 2 );
		$this->assertSame( 'promoter_organization_create_failed', $error->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $error->get_error_data() );
		$this->assertStringNotContainsString( 'Storage engine unavailable', wp_json_encode( $error->get_error_data() ) );
		$this->assertSame( 'Storage engine unavailable', $GLOBALS['promoter_test']['database_errors'][0]['database_error'] );
	}

	public function test_only_owner_manages_members_with_versions_and_final_owner_protection(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$created = $service->create_membership( 2, 100, 3, false );
		$this->assertFalse( $created['is_owner'] );
		$denied = $service->create_membership( 3, 100, 4, false );
		$this->assertSame( 'promoter_authority_forbidden', $denied->get_error_code() );

		$promoted = $service->update_membership( 2, 100, 3, true, 1 );
		$this->assertSame( 2, $promoted['version'] );
		$conflict = $service->update_membership( 2, 100, 3, false, 1 );
		$this->assertSame( 'promoter_membership_version_conflict', $conflict->get_error_code() );
		$this->assertSame( 2, $conflict->get_error_data()['current_version'] );

		$demoted = $service->update_membership( 2, 100, 2, false, 1 );
		$this->assertFalse( $demoted['is_owner'] );
		$last_owner = $service->revoke_membership( 3, 100, 3, 2 );
		$this->assertSame( 'promoter_membership_last_owner', $last_owner->get_error_code() );
	}

	/** Active non-owner members may manage promoter product surfaces only with current access. */
	public function test_promoter_product_access_requires_exact_active_member_and_current_feature_access(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$service->create_membership( 2, 100, 3, false );

		$this->assertTrue( TeamCapabilities::authorize( 'ec_access_promoter', 100, 2 ) );
		$this->assertTrue( TeamCapabilities::authorize( 'ec_access_promoter', 100, 3 ) );
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_access_promoter', 100, 1 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_access_promoter', 100, 4 )->get_error_code() );

		unset( $GLOBALS['promoter_test']['feature_access'][3] );
		$venue_feature_available                               = $GLOBALS['venue_membership_test']['feature_available'] ?? null;
		$GLOBALS['venue_membership_test']['feature_available'] = false;
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_access_promoter', 100, 3 )->get_error_code() );
		if ( null === $venue_feature_available ) {
			unset( $GLOBALS['venue_membership_test']['feature_available'] );
		} else {
			$GLOBALS['venue_membership_test']['feature_available'] = $venue_feature_available;
		}
		$GLOBALS['promoter_test']['feature_access'][3] = true;
		$service->revoke_membership( 2, 100, 3, 1 );
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_access_promoter', 100, 3 )->get_error_code() );
	}

	/** Promoter teams share the venue access switch through the same membership primitive. */
	public function test_promoter_access_switch_matches_venue_parity(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$member = $service->create_membership( 2, 100, 3, false );
		$this->assertTrue( TeamCapabilities::authorize( 'ec_access_promoter', 100, 3 ) );

		$this->assertSame( 'promoter_authority_forbidden', $service->set_membership_access( 3, 100, 2, false, 1 )->get_error_code() );
		$paused = $service->set_membership_access( 2, 100, 3, false, $member['version'] );
		$this->assertSame( TeamAuthorization::STATUS_PAUSED, $paused['status'] );
		$this->assertSame( 2, $paused['access_changed_by_user_id'] );
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_access_promoter', 100, 3 )->get_error_code() );
		$this->assertCount( 2, $service->list_memberships( 2, 100 ) );

		$this->assertSame( 'promoter_authority_forbidden', $service->set_membership_access( 3, 100, 3, true, $paused['version'] )->get_error_code() );
		$this->assertSame( 'promoter_membership_self_access', ( new PromoterAuthorityRepository() )->set_membership_access( 100, 3, true, $paused['version'], 3 )->get_error_code() );
		$this->assertSame( 'promoter_membership_owner_access', $service->set_membership_access( 1, 100, 2, false, 1 )->get_error_code() );

		$restored = $service->set_membership_access( 2, 100, 3, true, $paused['version'] );
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $restored['status'] );
		$this->assertTrue( TeamCapabilities::authorize( 'ec_access_promoter', 100, 3 ) );
	}

	public function test_normal_owner_membership_management_survives_feature_rollout_loss(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		unset( $GLOBALS['promoter_test']['feature_access'][2] );
		$venue_feature_available                               = $GLOBALS['venue_membership_test']['feature_available'] ?? null;
		$GLOBALS['venue_membership_test']['feature_available'] = false;

		$this->assertTrue( TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 2 ) );
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_access_promoter', 100, 2 )->get_error_code() );
		if ( null === $venue_feature_available ) {
			unset( $GLOBALS['venue_membership_test']['feature_available'] );
		} else {
			$GLOBALS['venue_membership_test']['feature_available'] = $venue_feature_available;
		}
		$created = $service->create_membership( 2, 100, 5, false );
		$this->assertIsArray( $created );
		$this->assertSame( 5, $created['user_id'] );
	}

	/** Approved discovery is active-only, bounded, deterministic, and fails closed. */
	public function test_approved_organization_listing_fails_closed_on_database_error_and_overflow(): void {
		$service    = new PromoterAuthorityActor();
		$repository = new PromoterAuthorityRepository();
		$service->verify( 1, 100, 2 );
		$service->verify( 1, 102, 3 );
		$service->revoke_organization( 1, 102, 1 );

		$listed = $repository->list_active_organizations();
		$this->assertCount( 1, $listed );
		$this->assertSame( 100, $listed[0]['promoter_term_id'] );

		$GLOBALS['promoter_test']['fail_active_organization_list'] = true;
		$error = $repository->list_active_organizations();
		$this->assertSame( 'approved_promoter_list_failed', $error->get_error_code() );
		unset( $GLOBALS['promoter_test']['fail_active_organization_list'] );

		$table = ec_promoter_fake_table();
		for ( $index = 0; $index <= PromoterAuthorityRepository::MAX_ORGANIZATIONS; ++$index ) {
			$GLOBALS['wpdb']->rows[ $table ][] = array(
				'id'                  => 1000 + $index,
				'promoter_term_id'    => 1000 + $index,
				'status'              => PromoterAuthorityRepository::STATUS_ACTIVE,
				'version'             => 1,
				'verified_by_user_id' => 1,
				'verified_at'         => '2026-08-24 00:00:00',
				'updated_at'          => '2026-08-24 00:00:00',
				'revoked_by_user_id'  => null,
				'revoked_at'          => null,
			);
		}
		$error = $repository->list_active_organizations();
		$this->assertSame( 'approved_promoter_limit_exceeded', $error->get_error_code() );
	}

	/** Domain change hooks contain no user identifiers and fire only after commits. */
	public function test_authority_mutations_emit_privacy_safe_post_commit_changes(): void {
		$changes = array();
		add_action(
			'extrachill_events_promoter_authority_changed',
			static function ( $promoter_term_id, $change ) use ( &$changes ): void {
				$changes[] = array( $promoter_term_id, $change );
			},
			10,
			2
		);
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$service->create_membership( 2, 100, 3, false );
		$service->revoke_membership( 2, 100, 3, 1 );
		$service->revoke_organization( 1, 100, 1 );

		$this->assertSame(
			array(
				array( 100, 'organization_verified' ),
				array( 100, 'membership_created' ),
				array( 100, 'membership_revoked' ),
				array( 100, 'organization_revoked' ),
			),
			$changes
		);
	}

	/** Revocation rolls authority and its domain withdrawal back together. */
	public function test_revocation_precommit_failure_rolls_back_authority_and_public_state(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$GLOBALS['promoter_test']['page_status'] = 'publish';
		$withdraw                                = static function ( $allowed, $promoter_term_id, $change ) {
			if ( true === $allowed && 100 === $promoter_term_id && 'organization_revoked' === $change ) {
				$GLOBALS['promoter_test']['page_status'] = 'draft';
				return new WP_Error( 'simulated_withdrawal_failure', 'Withdrawal failed.' );
			}
			return $allowed;
		};
		add_filter( 'extrachill_events_promoter_authority_precommit', $withdraw, 10, 3 );
		$result = $service->revoke_organization( 1, 100, 1 );
		remove_filter( 'extrachill_events_promoter_authority_precommit', $withdraw, 10 );

		$this->assertSame( 'simulated_withdrawal_failure', $result->get_error_code() );
		$this->assertSame( 'publish', $GLOBALS['promoter_test']['page_status'] );
		$organization = ( new PromoterAuthorityRepository() )->get_organization( 100 );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $organization['status'] );
		$this->assertSame( 1, $organization['version'] );
	}

	/** Successful revocation invokes the public withdrawal callback. */
	public function test_revocation_invokes_public_withdrawal(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$GLOBALS['promoter_test']['page_status'] = 'publish';
		$withdrawals                             = 0;
		$withdraw                                = static function ( $allowed, $promoter_term_id, $change ) use ( &$withdrawals ) {
			if ( true === $allowed && 100 === $promoter_term_id && 'organization_revoked' === $change ) {
				++$withdrawals;
				$GLOBALS['promoter_test']['page_status'] = 'draft';
			}
			return $allowed;
		};
		add_filter( 'extrachill_events_promoter_authority_precommit', $withdraw, 10, 3 );
		$result = $service->revoke_organization( 1, 100, 1 );
		remove_filter( 'extrachill_events_promoter_authority_precommit', $withdraw, 10 );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $withdrawals );
		$this->assertSame( 'draft', $GLOBALS['promoter_test']['page_status'] );
		$organization = ( new PromoterAuthorityRepository() )->get_organization( 100 );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $organization['status'] );
		$this->assertSame( 2, $organization['version'] );
	}

	/** Throwing post-commit listeners are observable but cannot obscure success. */
	public function test_throwing_post_commit_notification_cannot_ambiguate_committed_mutation(): void {
		$failures = array();
		$thrower  = static function ( $promoter_term_id, $change ): void {
			if ( 100 === $promoter_term_id && 'organization_verified' === $change ) {
				throw new RuntimeException( 'Listener failed.' );
			}
		};
		$observer = static function ( $promoter_term_id, $change, $throwable ) use ( &$failures ): void {
			$failures[] = array( $promoter_term_id, $change, get_class( $throwable ) );
		};
		add_action( 'extrachill_events_promoter_authority_changed', $thrower, 1, 2 );
		add_action( 'extrachill_events_promoter_authority_notification_failed', $observer, 10, 3 );
		$result = ( new PromoterAuthorityActor() )->verify( 1, 100, 2 );
		remove_action( 'extrachill_events_promoter_authority_changed', $thrower, 1 );
		remove_action( 'extrachill_events_promoter_authority_notification_failed', $observer, 10 );

		$this->assertIsArray( $result );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $result['organization']['status'] );
		$this->assertSame( array( array( 100, 'organization_verified', RuntimeException::class ) ), $failures );
	}

	/** Lock-current mutation callbacks reject authority revoked before acquisition. */
	public function test_locked_promoter_mutation_revalidates_current_authority(): void {
		$service    = new PromoterAuthorityActor();
		$repository = new PromoterAuthorityRepository();
		$service->verify( 1, 100, 2 );
		$calls  = 0;
		$result = $repository->with_active_membership_lock(
			100,
			2,
			static function () use ( &$calls ) {
				++$calls;
				return 'mutated';
			}
		);
		$this->assertSame( 'mutated', $result );
		$this->assertSame( 1, $calls );

		$service->revoke_organization( 1, 100, 1 );
		$result = $repository->with_active_membership_lock(
			100,
			2,
			static function () use ( &$calls ) {
				++$calls;
				return 'must-not-run';
			}
		);
		$this->assertSame( 'promoter_authority_forbidden', $result->get_error_code() );
		$this->assertSame( 1, $calls );
	}

	public function test_revocation_is_preserved_and_corrupt_values_fail_closed(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$service->create_membership( 2, 100, 4, false );
		$revoked = $service->revoke_membership( 2, 100, 4, 1 );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $revoked['status'] );
		$this->assertSame( 2, $revoked['revoked_by_user_id'] );
		$this->assertCount( 2, $service->list_memberships( 2, 100 ) );

		$repository = new PromoterAuthorityRepository();
		$bad_status = $repository->hydrate_membership(
			array(
				'status'   => 'trusted',
				'is_owner' => 1,
			)
		);
		$this->assertSame( 'promoter_membership_corrupt_status', $bad_status->get_error_code() );
		$bad_owner = $repository->hydrate_membership(
			array(
				'status'   => 'active',
				'is_owner' => 2,
			)
		);
		$this->assertSame( 'promoter_membership_corrupt_owner', $bad_owner->get_error_code() );
		$bad_org = $repository->hydrate_organization( array( 'status' => 'verified' ) );
		$this->assertSame( 'promoter_organization_corrupt_status', $bad_org->get_error_code() );
	}

	public function test_membership_listing_fails_when_hard_organization_cap_is_exceeded(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$table = ec_team_fake_partition( 'promoter' );
		for ( $user_id = 10; $user_id < 110; ++$user_id ) {
			$GLOBALS['wpdb']->rows[ $table ][] = array(
				'id'                 => $user_id,
				'promoter_term_id'   => 100,
				'user_id'            => $user_id,
				'is_owner'           => 0,
				'status'             => 'active',
				'version'            => 1,
				'created_by_user_id' => 2,
				'created_at'         => '2026-01-01 00:00:00',
				'updated_at'         => '2026-01-01 00:00:00',
				'revoked_by_user_id' => null,
				'revoked_at'         => null,
			);
		}
		$error = $service->list_memberships( 2, 100 );
		$this->assertSame( 'promoter_membership_limit_exceeded', $error->get_error_code() );
	}

	public function test_administrator_revokes_organization_and_loses_member_management_after_revocation(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$organization = $service->revoke_organization( 1, 100, 1 );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $organization['status'] );
		$this->assertSame( 2, $organization['version'] );
		$this->assertSame( 'promoter_authority_forbidden', $service->list_memberships( 2, 100 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->list_memberships( 1, 100 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->create_membership( 1, 100, 3, false )->get_error_code() );
	}

	/** Issue #1181: a site administrator adds members without being a member or owner. */
	public function test_site_administrator_can_add_member_without_membership(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );

		$this->assertTrue( TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 1 ) );
		$created = $service->create_membership( 1, 100, 3, false );
		$this->assertIsArray( $created );
		$this->assertSame( 3, $created['user_id'] );
		$this->assertFalse( $created['is_owner'] );
		$this->assertSame( 1, $created['created_by_user_id'] );
		$this->assertNull( ( new PromoterAuthorityRepository() )->get_membership( 100, 1 ) );
		$this->assertCount( 2, $service->list_memberships( 1, 100 ) );

		$abilities = new PromoterAuthorityAbilities();
		$input     = array(
			'promoter_term_id' => 100,
			'user_id'          => 4,
			'is_owner'         => false,
		);
		$this->assertTrue( $abilities->can_manage_members( $input ) );
		$this->assertSame( 4, $abilities->create_membership( $input )['user_id'] );
	}

	/** Site administrators may grant and remove ownership, including the final owner. */
	public function test_site_administrator_can_change_ownership_and_leave_organization_ownerless(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$service->create_membership( 1, 100, 3, false );

		$promoted = $service->update_membership( 1, 100, 3, true, 1 );
		$this->assertTrue( $promoted['is_owner'] );
		$this->assertSame( 2, $promoted['version'] );
		$demoted = $service->update_membership( 1, 100, 2, false, 1 );
		$this->assertFalse( $demoted['is_owner'] );

		// Owners still cannot remove the final owner, but administrators can.
		$this->assertSame( 'promoter_membership_last_owner', $service->update_membership( 3, 100, 3, false, 2 )->get_error_code() );
		$ownerless = $service->update_membership( 1, 100, 3, false, 2 );
		$this->assertFalse( $ownerless['is_owner'] );
		$this->assertNotContains( true, array_column( $service->list_memberships( 1, 100 ), 'is_owner' ) );

		// Former owners are now ordinary members and cannot manage the team.
		$this->assertSame( 'promoter_authority_forbidden', $service->create_membership( 2, 100, 4, false )->get_error_code() );
		$this->assertSame( 4, $service->create_membership( 1, 100, 4, true )['user_id'] );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $service->revoke_membership( 1, 100, 4, 1 )['status'] );
	}

	/** Owner promotion remains the only member path; non-owner members are still denied. */
	public function test_non_owner_member_still_cannot_manage_members(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$service->create_membership( 1, 100, 3, false );

		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 3 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->create_membership( 3, 100, 4, false )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->update_membership( 3, 100, 3, true, 1 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->revoke_membership( 3, 100, 2, 1 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->list_memberships( 3, 100 )->get_error_code() );
		$this->assertTrue( TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 2 ) );
	}

	/** The admin member-management branch honors the execution-principal ceiling like verify/revoke. */
	public function test_site_administrator_under_restricted_principal_cannot_manage_members(): void {
		$service = new PromoterAuthorityActor();
		$service->verify( 1, 100, 2 );
		$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 1;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( TeamAuthorization::ACCESS_CAPABILITY );

		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 1 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $service->create_membership( 1, 100, 3, false )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', ( new PromoterAuthorityRepository() )->create_membership( 100, 3, false, 1 )->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', ( new PromoterAuthorityRepository() )->update_owner( 100, 2, false, 1, 1 )->get_error_code() );
		$this->assertNull( ( new PromoterAuthorityRepository() )->get_membership( 100, 3 ) );

		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( 'manage_options' );
		$this->assertSame( 3, $service->create_membership( 1, 100, 3, false )['user_id'] );
	}

	/** Verification without an owner creates a verified organization with no memberships. */
	public function test_verify_without_owner_creates_ownerless_organization(): void {
		$service = new PromoterAuthorityActor();
		$result  = $service->verify( 1, 100 );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $result['organization']['status'] );
		$this->assertNull( $result['membership'] );
		$this->assertSame( array(), $service->list_memberships( 1, 100 ) );
		$this->assertSame( 'promoter_authority_forbidden', TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 2 )->get_error_code() );
		$this->assertSame( 'promoter_membership_owner_required', $service->create_membership( 1, 100, 2, false )->get_error_code() );
		$this->assertSame( 2, $service->create_membership( 1, 100, 2, true )['user_id'] );

		$abilities = new PromoterAuthorityAbilities();
		$abilities->register();
		$definition = $this->registered_abilities()['extrachill/verify-promoter-organization'];
		$this->assertSame( array( 'promoter_term_id' ), $definition['input_schema']['required'] );
		$this->assertSame( array( 'object', 'null' ), $definition['output_schema']['properties']['membership']['type'] );
		$via_ability = $abilities->verify( array( 'promoter_term_id' => 102 ) );
		$this->assertNull( $via_ability['membership'] );
		$this->assertSame( 102, $via_ability['organization']['promoter_term_id'] );
		$this->assertSame( 'promoter_organization_exists', $service->verify( 1, 102 )->get_error_code() );
	}

	/** Verification with an owner keeps the established bootstrap behavior. */
	public function test_verify_with_owner_is_unchanged(): void {
		$abilities = new PromoterAuthorityAbilities();
		$result    = $abilities->verify(
			array(
				'promoter_term_id' => 100,
				'owner_user_id'    => 2,
			)
		);
		$this->assertTrue( $result['membership']['is_owner'] );
		$this->assertSame( 2, $result['membership']['user_id'] );
		$this->assertTrue( TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 2 ) );
	}

	public function test_ability_object_schemas_are_closed(): void {
		$abilities = new PromoterAuthorityAbilities();
		$abilities->register();
		$registered = $this->registered_abilities();
		$this->assertCount( 12, $registered );
		foreach ( $registered as $definition ) {
			$this->assertFalse( $definition['input_schema']['additionalProperties'] );
			$this->assertClosedSchema( $definition['output_schema'] );
		}
		$this->assertSame( PromoterAuthorityRepository::MAX_MEMBERS, $registered['extrachill/list-promoter-memberships']['output_schema']['maxItems'] );
		$provider = file_get_contents( dirname( __DIR__ ) . '/inc/Providers/AbilitiesProvider.php' );
		$this->assertStringNotContainsString( 'VenueSchema', $provider );
		$this->assertStringNotContainsString( '::is_ready()', $provider );
	}

	public function test_workspace_honors_effective_principal_without_treating_selection_as_authority(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$this->set_current_user( 1 );
		$GLOBALS['promoter_link_page_fixture']['principal_user_id'] = 3;
		$workspace = new PromoterWorkspace();

		$allowed = $workspace->resolve( 'promoter:100' );
		$this->assertSame( 3, $allowed['actor']['id'] );
		$this->assertSame( 'active', $allowed['selection']['state'] );
		$this->assertSame( array(), $allowed['granted_venues'] );

		$denied = $workspace->resolve( 'promoter:102' );
		$this->assertSame( 'denied', $denied['selection']['state'] );
		$this->assertNull( $denied['promoter'] );
		$this->assertSame( array(), $denied['granted_venues'] );
	}

	public function test_restricted_principal_cannot_exceed_administrator_or_owner_capability_ceiling(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 1;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array();
		$admin = TeamCapabilities::authorize( 'ec_revoke_promoter', 100, 1 );
		$this->assertSame( 'promoter_authority_forbidden', $admin->get_error_code() );
		$admin_write = ( new PromoterAuthorityRepository() )->revoke_organization( 100, 1, 1 );
		$this->assertSame( 'promoter_authority_forbidden', $admin_write->get_error_code() );
		$this->assertSame( array(), ( new PromoterWorkspace() )->identities()['identities'] );

		$GLOBALS['promoter_link_page_fixture']['principal_user_id'] = 2;
		$promoter_access = TeamCapabilities::authorize( 'ec_access_promoter', 100, 2 );
		$promoter_manage = TeamCapabilities::authorize( 'ec_manage_promoter_members', 100, 2 );
		$this->assertSame( 'promoter_authority_forbidden', $promoter_access->get_error_code() );
		$this->assertSame( 'promoter_authority_forbidden', $promoter_manage->get_error_code() );
		$membership_write = ( new PromoterAuthorityActor() )->create_membership( 2, 100, 5, false );
		$this->assertSame( 'promoter_authority_forbidden', $membership_write->get_error_code() );

	}

	public function test_browser_workspace_uses_explicit_current_user_when_principal_differs(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 3;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array();
		$browser = ( new PromoterWorkspace( null, null, false ) )->resolve_for_user( 2, 'promoter:100' );

		$this->assertSame( 2, $browser['actor']['id'] );
		$this->assertSame( 'active', $browser['selection']['state'] );
		$this->assertSame( array(), $browser['granted_venues'] );
	}

	public function test_administrator_typed_venues_preserve_management_without_synthetic_access(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$this->set_current_user( 1 );
		$workspace = new PromoterWorkspace();
		$listed    = $workspace->identities();
		$venues    = array_values( array_filter( $listed['identities'], static function ( $identity ) { return 'venue' === $identity['type'];
		} ) );

		$this->assertSame( array( 'venue:200', 'venue:201' ), array_column( $venues, 'reference' ) );
		foreach ( $venues as $venue ) {
			$this->assertFalse( $venue['is_owner'] );
			$this->assertSame( array( TeamAuthorization::ACTION_MANAGE_MEMBERS ), $venue['permissions'] );
		}
		$selected = $workspace->resolve( 'venue:200' );
		$this->assertSame( array(), $selected['promoter_relationships'] );
	}

	public function test_workspace_members_resolve_only_their_current_organization(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$workspace = new PromoterWorkspace();

		foreach ( array( 2, 3 ) as $member_id ) {
			$this->set_current_user( $member_id );
			$result = $workspace->resolve( 'promoter:100' );
			$this->assertSame( 'active', $result['selection']['state'] );
			$this->assertSame( array(), $result['granted_venues'] );
			$this->assertSame( array( 'promoter:100' ), array_values( array_filter( array_column( $result['identities'], 'reference' ), static function ( $reference ) { return 0 === strpos( $reference, 'promoter:' );
			} ) ) );
		}

		$this->set_current_user( 6 );
		$result = $workspace->resolve( 'promoter:102' );
		$this->assertSame( array( 'promoter:102' ), array_column( $result['identities'], 'reference' ) );
		$this->assertSame( array(), $result['granted_venues'] );
		$this->assertSame( 'denied', $workspace->resolve( 'promoter:100' )['selection']['state'] );
	}

	public function test_workspace_direct_venue_owner_has_empty_legacy_relationships(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$this->set_current_user( 4 );
		unset( $GLOBALS['venue_membership_test']['team_access'][4], $GLOBALS['promoter_test']['team_access'][4] );
		$this->assertFalse( user_can( 4, TeamAuthorization::ACCESS_CAPABILITY ) );
		$result = ( new PromoterWorkspace( null, null, false ) )->resolve_for_user( 4, 'venue:200' );

		$this->assertSame( 'active', $result['selection']['state'] );
		$this->assertTrue( $result['venue']['is_owner'] );
		$this->assertSame( TeamAuthorization::actions( 'venue' ), $result['venue']['permissions'] );
		$this->assertSame( array(), $result['promoter_relationships'] );
	}

	public function test_workspace_stale_cross_promoter_and_revoked_selections_fail_without_fallback(): void {
		$this->bootstrap_promoter_workspace_fixtures();
		$this->set_current_user( 3 );
		$workspace = new PromoterWorkspace();
		$this->assertSame( 'denied', $workspace->resolve( 'promoter:102' )['selection']['state'] );
		$this->assertSame( 'stale', $workspace->resolve( 'promoter:999' )['selection']['state'] );

		foreach ( $GLOBALS['wpdb']->rows[ ec_team_fake_partition( 'promoter' ) ] as &$membership ) {
			if ( 100 === (int) $membership['promoter_term_id'] && 3 === (int) $membership['user_id'] ) {
				$membership['status'] = PromoterAuthorityRepository::STATUS_REVOKED;
			}
		}
		unset( $membership );
		$revoked = $workspace->resolve( 'promoter:100' );
		$this->assertSame( 'stale', $revoked['selection']['state'] );
		$this->assertNull( $revoked['promoter'] );
		$this->assertSame( array(), $revoked['granted_venues'] );
	}

	public function test_workspace_abilities_are_self_scoped_closed_and_rest_visible(): void {
		( new PromoterWorkspaceAbilities() )->register();
		$registered = $this->registered_abilities();
		$this->assertArrayHasKey( 'extrachill/list-managed-workspace-identities', $registered );
		$this->assertArrayHasKey( 'extrachill/resolve-managed-workspace-context', $registered );
		foreach ( array( 'extrachill/list-managed-workspace-identities', 'extrachill/resolve-managed-workspace-context' ) as $name ) {
			$this->assertFalse( $registered[ $name ]['input_schema']['additionalProperties'] );
			$this->assertTrue( $registered[ $name ]['meta']['show_in_rest'] );
			$this->assertTrue( $registered[ $name ]['meta']['annotations']['readonly'] );
			$this->assertClosedSchema( $registered[ $name ]['output_schema'] );
			$this->assertArrayNotHasKey( 'user_id', $registered[ $name ]['input_schema']['properties'] );
		}
		$this->assertSame( array( 'selected_reference' ), $registered['extrachill/resolve-managed-workspace-context']['input_schema']['required'] );
	}

	public function test_user_membership_read_orders_by_real_team_table_columns(): void {
		// The in-memory fake rewrites team_id to {type}_term_id, which would also
		// accept a nonexistent team_term_id column; record the raw SQL instead.
		$real_wpdb        = $GLOBALS['wpdb'];
		$recorder         = new class() {
			public $base_prefix = 'wp_';
			public $prefix      = 'wp_7_';
			public $last_error  = '';
			public $queries     = array();
			public function prepare( $query, ...$args ) {
				$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
				return vsprintf( str_replace( array( '%d', '%s' ), array( '%d', "'%s'" ), $query ), $args );
			}
			public function get_results( $query ) {
				$this->queries[] = $query;
				return array();
			}
		};
		$GLOBALS['wpdb'] = $recorder;
		try {
			$result = ( new PromoterAuthorityRepository() )->list_active_memberships_for_user( 7 );
		} finally {
			$GLOBALS['wpdb'] = $real_wpdb;
		}

		$this->assertSame( array(), $result );
		$this->assertCount( 1, $recorder->queries );
		$this->assertMatchesRegularExpression( '/ORDER BY (.+?)(?: LIMIT| FOR UPDATE|$)/', $recorder->queries[0] );
		preg_match( '/ORDER BY (.+?)(?: LIMIT| FOR UPDATE|$)/', $recorder->queries[0], $order );
		$columns = array( 'id', 'team_type', 'team_id', 'user_id', 'is_owner', 'status', 'version', 'created_by_user_id', 'created_at', 'updated_at', 'revoked_by_user_id', 'revoked_at' );
		foreach ( array_map( 'trim', explode( ',', $order[1] ) ) as $term ) {
			$this->assertContains( strtok( $term, ' ' ), $columns, 'ORDER BY must use a real ec_team_members column.' );
		}
	}

	public function test_workspace_repository_reads_fail_explicitly_at_their_hard_bounds(): void {
		$promoter_memberships = ec_team_fake_partition( 'promoter' );
		for ( $index = 1; $index <= PromoterAuthorityRepository::MAX_ORGANIZATIONS + 1; ++$index ) {
			$GLOBALS['wpdb']->rows[ $promoter_memberships ][] = $this->promoter_membership_row( $index, 100, 2 );
		}
		$promoter_error = ( new PromoterAuthorityRepository() )->list_active_memberships_for_user( 2 );
		$this->assertSame( 'promoter_membership_user_limit_exceeded', $promoter_error->get_error_code() );

		$venue_memberships = ec_team_fake_partition( 'venue' );
		for ( $index = 1; $index <= \ExtraChillEvents\Core\VenueMembershipRepository::MAX_USER_VENUES + 1; ++$index ) {
			$GLOBALS['wpdb']->rows[ $venue_memberships ][] = $this->venue_membership_row( $index, 200, 4 );
		}
		$venue_error = ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->list_active_venue_ids_for_user( 4 );
		$this->assertSame( 'venue_membership_user_limit_exceeded', $venue_error->get_error_code() );

	}

	private function registered_abilities(): array {
		if ( ! empty( $GLOBALS['promoter_test']['abilities'] ) ) {
			return $GLOBALS['promoter_test']['abilities'];
		}
		return $GLOBALS['venue_membership_test']['abilities'] ?? array();
	}

	private function bootstrap_promoter_workspace_fixtures(): void {
		$promoters = new PromoterAuthorityActor();
		$promoters->verify( 1, 100, 2 );
		$promoters->create_membership( 2, 100, 3, false );
		$promoters->verify( 1, 102, 6 );
		$this->seed_venue_owner( 200, 4 );
		$this->seed_venue_owner( 201, 5 );
	}

	private function set_current_user( int $user_id ): void {
		$GLOBALS['promoter_test']['current_user_id']         = $user_id;
		$GLOBALS['venue_membership_test']['current_user_id'] = $user_id;
	}

	private function seed_venue_owner( int $venue_term_id, int $user_id ): void {
		$table                             = ec_team_fake_partition( 'venue' );
		$GLOBALS['wpdb']->rows[ $table ][] = $this->venue_membership_row( 1000 + $venue_term_id, $venue_term_id, $user_id );
	}

	private function venue_membership_row( int $id, int $venue_term_id, int $user_id ): array {
		return array(
			'id'                 => $id,
			'venue_term_id'      => $venue_term_id,
			'user_id'            => $user_id,
			'is_owner'           => 1,
			'status'             => TeamAuthorization::STATUS_ACTIVE,
			'version'            => 1,
			'created_by_user_id' => $user_id,
			'created_at'         => '2026-01-01 00:00:00',
			'updated_at'         => '2026-01-01 00:00:00',
			'revoked_at'         => null,
		);
	}

	private function promoter_membership_row( int $id, int $promoter_term_id, int $user_id ): array {
		return array(
			'id'                 => $id,
			'promoter_term_id'   => $promoter_term_id,
			'user_id'            => $user_id,
			'is_owner'           => 0,
			'status'             => PromoterAuthorityRepository::STATUS_ACTIVE,
			'version'            => 1,
			'created_by_user_id' => 2,
			'created_at'         => '2026-01-01 00:00:00',
			'updated_at'         => '2026-01-01 00:00:00',
			'revoked_by_user_id' => null,
			'revoked_at'         => null,
		);
	}

	private function assertClosedSchema( array $schema ): void {
		if ( 'array' === ( $schema['type'] ?? '' ) ) {
			$this->assertClosedSchema( $schema['items'] );
			return;
		}
		$this->assertContains( 'object', (array) $schema['type'] );
		$this->assertFalse( $schema['additionalProperties'] );
		foreach ( $schema['properties'] as $property ) {
			if ( in_array( 'object', (array) ( $property['type'] ?? '' ), true ) ) {
				$this->assertClosedSchema( $property );
			}
		}
	}
}
