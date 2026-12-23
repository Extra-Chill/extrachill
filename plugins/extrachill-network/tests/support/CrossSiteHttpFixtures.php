<?php
/**
 * The network edge for cross-site tests: records loopback requests and answers them.
 *
 * Everything up to wp_remote_request() is production code. A test maps a REST
 * path (without /wp-json) to a response, WP_Error or callback; other paths get
 * WordPress's own rest_no_route answer.
 *
 * @package ExtraChillNetwork
 */

use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

trait CrossSiteHttpFixtures {

	/**
	 * Requests that reached the network, with the caller's context at that moment.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $http_requests = array();

	/**
	 * Answers by REST path.
	 *
	 * @var array<string,mixed>
	 */
	private array $http_answers = array();

	/**
	 * Abilities to unregister.
	 *
	 * @var string[]
	 */
	private array $test_abilities = array();

	/** Answer every outgoing request from the test. The suite removes the filter. */
	private function intercept_http(): void {
		$this->http_requests = array();
		$this->http_answers  = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				$path                  = explode( '/wp-json', (string) wp_parse_url( $url, PHP_URL_PATH ), 2 )[1] ?? '';
				$this->http_requests[] = array(
					'url'     => $url,
					'path'    => $path,
					'query'   => wp_parse_url( $url, PHP_URL_QUERY ),
					'args'    => $args,
					'headers' => $args['headers'],
					'blog_id' => get_current_blog_id(),
					'user_id' => get_current_user_id(),
				);

				$answer = $this->http_answers[ $path ] ?? $this->http_answer(
					404,
					array(
						'code'    => 'rest_no_route',
						'message' => 'No route found.',
					)
				);
				return $answer instanceof Closure ? $answer( $args ) : $answer;
			},
			10,
			3
		);
	}

	/**
	 * Build an HTTP response. Array bodies are sent as JSON.
	 *
	 * @param int                  $status  HTTP status.
	 * @param array|string         $body    Response body.
	 * @param array<string,string> $headers Response headers.
	 */
	private function http_answer( int $status, $body, array $headers = array() ): array {
		return array(
			'headers'  => new CaseInsensitiveDictionary( $headers ),
			'body'     => is_array( $body ) ? wp_json_encode( $body ) : $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** The latest request that reached the network. */
	private function last_http_request(): array {
		$this->assertNotEmpty( $this->http_requests, 'A request must reach the network.' );
		return $this->http_requests[ count( $this->http_requests ) - 1 ];
	}

	/** Register a real ability for one test. */
	private function register_test_ability( string $name, array $args = array() ): void {
		$ability = WP_Abilities_Registry::get_instance()->register(
			$name,
			array_replace_recursive(
				array(
					'label'               => $name,
					'description'         => 'Cross-site test ability.',
					'category'            => 'extrachill-network',
					'execute_callback'    => static fn () => array( 'runtime' => 'shared' ),
					'permission_callback' => '__return_true',
					'meta'                => array( 'show_in_rest' => true ),
				),
				$args
			)
		);
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->test_abilities[] = $name;
	}

	/** Call from tear_down(); the registry outlives the test. */
	private function unregister_test_abilities(): void {
		foreach ( $this->test_abilities as $name ) {
			if ( wp_has_ability( $name ) ) {
				WP_Abilities_Registry::get_instance()->unregister( $name );
			}
		}
		$this->test_abilities = array();
	}
}
