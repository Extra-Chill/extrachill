<?php
/**
 * Standalone WordPress and upstream fixtures for the Socials policy tests.
 *
 * @package ExtraChillSocials
 */

namespace ExtraChill\Users\Teams {
	class TeamMembershipRepository {
		public const TYPES         = array( 'venue', 'promoter', 'artist' );
		public const STATUS_ACTIVE = 'active';
		public static array $rows  = array();

		public function get( string $type, int $term, int $user_id ): ?array {
			return $this->select( $type, compact( 'term', 'user_id' ) )[0] ?? null;
		}

		public function select( string $type, array $criteria, string $order = '' ): array {
			return array_values( array_filter( self::$rows[ $type ] ?? array(), static fn( array $row ): bool => $criteria == array_intersect_key( $row, $criteria ) ) );
		}

		public function term_ids( string $type, array $criteria ): array {
			return array_column( $this->select( $type, $criteria ), 'term' );
		}
	}
}

namespace DataMachine\Abilities {
	class AuthAbilities {
		public static array $providers = array();

		public function getAllProviders(): array {
			return self::$providers;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		public function __construct( public string $code, public string $message, public array $data ) {}
	}

	function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ) {
		$GLOBALS['ec_socials_test_hooks'][ $hook ][] = array( $callback, $accepted );
	}

	function add_action( $hook, $callback, $priority = 10, $accepted = 1 ) {
		add_filter( $hook, $callback, $priority, $accepted );
	}

	function remove_action( $hook, $callback ) {
		foreach ( $GLOBALS['ec_socials_test_hooks'][ $hook ] as $index => $entry ) {
			if ( $entry[0] === $callback ) {
				unset( $GLOBALS['ec_socials_test_hooks'][ $hook ][ $index ] );
			}
		}
	}

	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['ec_socials_test_hooks'][ $hook ] ?? array() as list( $callback, $accepted ) ) {
			$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted ) );
		}
		return $value;
	}

	function do_action( $hook, ...$args ) {
		foreach ( $GLOBALS['ec_socials_test_hooks'][ $hook ] ?? array() as list( $callback, $accepted ) ) {
			$callback( ...array_slice( $args, 0, $accepted ) );
		}
	}

	function __( $message, $domain ) {
		return $message;
	}

	function get_current_blog_id() {
		return $GLOBALS['ec_socials_test_blog'] ?? 1;
	}

	function get_current_user_id() {
		return $GLOBALS['ec_socials_test_user'] ?? 0;
	}

	function is_super_admin( $id ) {
		return 99 === $id;
	}

	function ec_is_supporter( $id ) {
		return 12 === $id;
	}

	function get_option( $key, $default ) {
		return $GLOBALS['ec_socials_test_options'][ get_current_blog_id() ][ $key ] ?? $default;
	}

	function get_site_option( $key, $default ) {
		return $GLOBALS['ec_socials_test_network_options'][ $key ] ?? $default;
	}

	function update_site_option( $key, $value ) {
		$GLOBALS['ec_socials_test_network_options'][ $key ] = $value;
	}

	function delete_site_option( $key ) {
		unset( $GLOBALS['ec_socials_test_network_options'][ $key ] );
	}

	require_once dirname( __DIR__ ) . '/extrachill-socials.php';
}
