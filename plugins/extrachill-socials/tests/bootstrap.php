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

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}

	class WP_Ability {
		public function __construct( private array $schema, private Closure $callback ) {}

		public function check_permissions( $input ): bool {
			return true;
		}

		public function get_input_schema(): array {
			return $this->schema;
		}

		public function execute( $input ) {
			return ( $this->callback )( $input );
		}
	}

	function wp_has_ability( $name ) {
		return isset( $GLOBALS['ec_socials_test_abilities'][ $name ] );
	}

	function wp_get_ability( $name ) {
		return $GLOBALS['ec_socials_test_abilities'][ $name ] ?? null;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_parse_url( $url, $component ) {
		return parse_url( $url, $component );
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( $value ) );
	}

	function sanitize_textarea_field( $value ) {
		return sanitize_text_field( $value );
	}

	function rest_validate_value_from_schema( $input, $schema, $param ) {
		if ( ( ! $schema['additionalProperties'] && array_diff_key( $input, $schema['properties'] ) ) || array_diff( $schema['required'], array_keys( $input ) ) ) {
			return new WP_Error( 'invalid_fields', 'Unexpected or missing fields.', array() );
		}
		return true;
	}

	function ec_get_blog_id( $key ) {
		return array( 'main' => 1, 'link_pages' => 42 )[ $key ] ?? 0;
	}

	function switch_to_blog( $id ) {
		$GLOBALS['ec_socials_test_blog_stack'][] = get_current_blog_id();
		$GLOBALS['ec_socials_test_blog']         = $id;
	}

	function restore_current_blog() {
		$GLOBALS['ec_socials_test_blog'] = array_pop( $GLOBALS['ec_socials_test_blog_stack'] );
	}

	function ec_managed_qr_execute( $operation, $input ) {
		$GLOBALS['ec_socials_test_short_link_calls'][] = array( $operation, $input );
		return $GLOBALS['ec_socials_test_short_link_result'] ?? array( 'short_url' => 'https://example.com/q/team' );
	}

	function ec_register_managed_qr_codes() {}

	function ec_managed_qr_team_posts( $type, $id ) {
		return $GLOBALS['ec_socials_test_short_links'][ $type ][ $id ] ?? array();
	}

	function ec_managed_qr_present( $post ) {
		return $post;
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
