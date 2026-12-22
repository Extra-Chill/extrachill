<?php
/**
 * Isolated WordPress and Data Machine Events doubles for music-policy tests.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO,Generic.Classes.DuplicateClassName -- Isolated host test doubles.
// phpcs:disable Universal.Namespaces.DisallowCurlyBraceSyntax,Universal.Namespaces.OneDeclarationPerFile,Universal.Namespaces.DisallowDeclarationWithoutName -- Keep the small dependency doubles in one isolated fixture.

namespace DataMachineEvents\Core {
	class EventDatesTable {
		public static function get( int $id ): ?object {
			return $GLOBALS['music_policy']['dates'][ $id ] ?? null;
		}
	}

	class Venue_Taxonomy {
		public static function get_venue_data( int $id ): array {
			return $GLOBALS['music_policy']['venues'][ $id ] ?? array();
		}
	}
}

namespace DataMachineEvents\Blocks\Calendar\Cache {
	class CalendarCache {
		public static function get_generation(): string {
			return $GLOBALS['music_policy']['generation'] ?? 'initial';
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/bootstrap.php';

	define( 'DATA_MACHINE_EVENTS_POST_TYPE', 'data_machine_events' );
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );

	class WP_Term {
		public function __construct( public int $term_id, public string $name ) {}
	}

	class WP_Post {
		public function __construct( public int $ID, public string $post_title, public string $post_status = 'publish' ) {}
	}

	function get_term_by( $field, $name, $taxonomy ) {
		return $GLOBALS['music_policy']['lookup'][ $field ][ $taxonomy ][ strtolower( $name ) ] ?? false;
	}

	function get_post_type( $id ) {
		return 10 === $id ? DATA_MACHINE_EVENTS_POST_TYPE : false;
	}

	function get_the_terms( $id, $taxonomy ) {
		return $GLOBALS['music_policy']['terms'][ $id ][ $taxonomy ] ?? false;
	}

	function get_term_link( $term ) {
		return 'https://events.example/artist/' . $term->term_id;
	}

	function data_machine_events_query_events( $args ) {
		$GLOBALS['music_policy']['queries'][] = $args;
		return array( 'posts' => $GLOBALS['music_policy']['events'][ $args['scope'] ] ?? array() );
	}

	function _prime_post_caches( $ids, $terms, $meta ) {}

	function get_post( $id ) {
		return $GLOBALS['music_policy']['posts'][ $id ] ?? null;
	}

	function get_permalink( $post ) {
		return 'https://events.example/event/' . $post->ID;
	}

	function get_the_title( $post ) {
		return $post->post_title;
	}

	function get_option( $name ) {
		return 'date_format' === $name ? 'Y-m-d' : false;
	}

	function date_i18n( $format, $stamp ) {
		return gmdate( $format, $stamp );
	}

	function esc_html( $text ) {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html__( $text, $domain ) {
		unset( $domain );
		return esc_html( $text );
	}

	function esc_attr( $text ) {
		return esc_html( $text );
	}

	function esc_url( $url ) {
		return str_starts_with( $url, 'https://' ) ? esc_attr( $url ) : '';
	}

	function wp_kses_post( $html ) {
		return $html;
	}

	function get_transient( $key ) {
		return $GLOBALS['music_policy']['cache'][ $key ] ?? false;
	}

	function set_transient( $key, $data, $ttl ) {
		unset( $ttl );
		$GLOBALS['music_policy']['cache'][ $key ] = $data;
	}
}
