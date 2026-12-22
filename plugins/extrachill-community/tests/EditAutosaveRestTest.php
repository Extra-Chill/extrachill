<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Topics and replies enter REST only for the edit page and its autosave requests. */
class EditAutosaveRestTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		tear_down as tear_down_community_site;
	}

	private const GUARD = 'extrachill_community_require_edit_record_context';

	/** Start a request the way bbPress does: types register before the query is parsed. */
	private function start_request( string $uri, int $user_id, string $method = 'GET' ): void {
		remove_filter( 'rest_request_before_callbacks', self::GUARD, 10 );
		wp_set_current_user( $user_id );
		$GLOBALS['wp_query']       = new WP_Query();
		$GLOBALS['wp_scripts']     = null;
		$GLOBALS['wp_rest_server'] = null;
		$_SERVER['REQUEST_URI']    = $uri;
		$_SERVER['REQUEST_METHOD'] = $method;
		$_POST                     = array();
		wp_parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $_GET );
		bbPress::register_post_types();
	}

	/** bbPress types visible in REST. */
	private static function visible(): array {
		return array_values( array_filter( array( 'topic', 'reply' ), static fn( string $type ): bool => (bool) get_post_type_object( $type )->show_in_rest ) );
	}

	/** The entity given to the editor, and the REST responses preloaded for it. */
	private static function editor(): array {
		$settings = apply_filters( 'blocks_everywhere_editor_settings', array() );
		$preload  = array();
		$after    = wp_scripts()->get_data( 'wp-api-fetch', 'after' );
		foreach ( is_array( $after ) ? $after : array() as $script ) {
			if ( is_string( $script ) && preg_match( '/^wp\.apiFetch\.use\( wp\.apiFetch\.createPreloadingMiddleware\( (.*) \) \);$/s', $script, $match ) && str_contains( $match[1], '/wp/v2/types' ) ) {
				$preload = json_decode( $match[1], true, 512, JSON_THROW_ON_ERROR );
			}
		}
		return array( $settings['postEntity'] ?? null, $preload );
	}

	public function tear_down(): void {
		$GLOBALS['wp_scripts']     = null;
		$GLOBALS['wp_rest_server'] = null;
		unset( $_SERVER['REQUEST_URI'] );
		$_GET = array();
		bbPress::register_post_types();
		$this->tear_down_community_site();
	}

	public function test_edit_page_exposes_its_own_type_to_the_editor(): void {
		$author = $this->create_member();
		$other  = $this->create_member();
		$topic  = $this->create_topic( $this->create_forum(), array( 'post_author' => $author ) );
		$reply  = $this->create_reply( $topic, array( 'post_author' => $author ) );

		foreach ( array( 'topic' => array( $topic, bbp_get_topic_edit_url( $topic ) ), 'reply' => array( $reply, bbp_get_reply_edit_url( $reply ) ) ) as $type => list( $id, $url ) ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$this->start_request( $path, $author );
			$this->assertSame( array( $type ), self::visible() );
			$this->go_to( $url );
			list( $entity, $preload ) = self::editor();
			$this->assertSame( array( 'type' => $type, 'id' => $id ), $entity );
			$types = array_keys( $preload['/wp/v2/types?context=view']['body'] );
			$this->assertContains( 'post', $types );
			$this->assertSame( array( $type ), array_values( array_intersect( array( 'topic', 'reply' ), $types ) ) );
			$this->assertTrue( $preload[ '/wp/v2/types/' . $type . '?context=edit' ]['body']['supports']['autosave'] );

			$this->start_request( $path, $other );
			$this->go_to( $url );
			$this->assertSame( array( null, array() ), self::editor(), 'The editor needs edit_post on the record.' );

			$this->start_request( $path, 0 );
			$this->go_to( $url );
			$this->assertSame( array(), self::visible() );
			$this->assertSame( array( null, array() ), self::editor() );
		}
	}

	/** @dataProvider unrelated_requests */
	public function test_unrelated_requests_expose_neither_type( string $uri ): void {
		foreach ( array( $this->create_member( 'bbp_keymaster' ), 0 ) as $user_id ) {
			$this->start_request( $uri, $user_id );
			$this->assertSame( array(), self::visible() );
			$this->assertSame( array( null, array() ), self::editor() );
		}
	}

	public static function unrelated_requests(): array {
		$uris = array(
			'/wp-json/wp/v2/types?context=view',
			'/wp-json/wp/v2/types/reply?context=edit',
			'/index.php?rest_route=%2Fwp%2Fv2%2Ftypes&context=view&edit=1&reply=50',
			'/wp-json/wp/v2/types?context=view&edit=1&topic=test-topic',
			'/wp-json/wp/v2/reply?context=edit',
			'/wp-json/wp/v2/reply/50?context=view',
			'/wp-json/wp/v2/reply/50/autosaves-other',
			'/t/test-topic/?next=/wp/v2/reply/50/autosaves',
		);
		return array_combine( $uris, array_map( static fn( string $uri ): array => array( $uri ), $uris ) );
	}

	public function test_edit_record_and_autosave_requests_expose_one_type(): void {
		$user = $this->create_member();
		foreach ( array(
			array( '/index.php?topic=test-topic&edit=1', 'GET', array( 'topic' ) ),
			array( '/index.php?rest_route=%2Fwp%2Fv2%2Ftopic%2F40%2Fautosaves', 'POST', array( 'topic' ) ),
			array( '/wp-json/wp/v2/reply/50/autosaves?context=edit', 'GET', array( 'reply' ) ),
			array( '/index.php?rest_route=%2Fwp%2Fv2%2Ftopic%2F40&context=edit', 'GET', array( 'topic' ) ),
			array( '/wp-json/wp/v2/reply/50?context=edit', 'GET', array( 'reply' ) ),
			array( '/wp-json/wp/v2/reply/50?context=edit', 'POST', array() ),
		) as list( $uri, $method, $types ) ) {
			$this->start_request( $uri, $user, $method );
			$this->assertSame( $types, self::visible(), "$method $uri" );
		}
	}

	public function test_edit_record_route_stays_read_only_in_edit_context(): void {
		$this->start_request( '/wp-json/wp/v2/reply/50?context=edit', $this->create_member() );
		foreach ( array( array( 'GET', 'edit', false ), array( 'GET', 'view', true ), array( 'DELETE', 'edit', true ) ) as list( $method, $context, $blocked ) ) {
			$request = new WP_REST_Request( $method, '/wp/v2/reply/50' );
			$request->set_query_params( array( 'context' => $context ) );
			$this->assertSame( $blocked, is_wp_error( apply_filters( 'rest_request_before_callbacks', null, array(), $request ) ), "$method $context" );
		}
	}
}
