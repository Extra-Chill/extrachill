<?php
/**
 * "Where should my band play?" ability.
 *
 * Registers `extrachill/booking-intel-query`: a free, public, bounded lookup
 * that ranks the rooms in a city that book acts like a reference artist and
 * the acts to share a bill with. REST (extrachill-api), WP-CLI
 * (extrachill-cli) and the /where-to-play/ page are thin adapters over it.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\WhereToPlay\WhereToPlayService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/core/WhereToPlay/WhereToPlayRanker.php';
require_once dirname( __DIR__ ) . '/core/WhereToPlay/WhereToPlayGraph.php';
require_once dirname( __DIR__ ) . '/core/WhereToPlay/WhereToPlayService.php';

/** Registers the public lookup ability and its Local Support producer. */
class WhereToPlayAbilities {

	public const ABILITY = 'extrachill/booking-intel-query';

	/**
	 * Whether the registration hook is attached.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Hook ability registration once.
	 */
	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			add_filter( 'extrachill_artist_platform_local_support_producer_authorized', array( self::class, 'authorize_local_support_producer' ), 10, 2 );
			self::$registered = true;
		}
	}

	/**
	 * Authorize this lookup as a Local Support producer.
	 *
	 * @param bool   $authorized Current decision.
	 * @param string $producer   Producer key.
	 * @return bool
	 */
	public static function authorize_local_support_producer( $authorized, $producer ) {
		return WhereToPlayService::LOCAL_SUPPORT_PRODUCER === $producer ? true : (bool) $authorized;
	}

	/** Input schema shared with the REST adapter. */
	public static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'artist', 'city' ),
			'properties'           => array(
				'artist'      => array(
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'description' => __( 'Reference artist slug on the events calendar.', 'extrachill-events' ),
				),
				'city'        => array(
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'description' => __( 'City: a location slug (charleston) or a label such as "Charleston, SC" or "Portland, Oregon". The state picks between same-name cities.', 'extrachill-events' ),
				),
				'venue_limit' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => WhereToPlayService::MAX_VENUES,
					'default'     => WhereToPlayService::DEFAULT_VENUES,
					'description' => __( 'Rooms to return. The server caps this.', 'extrachill-events' ),
				),
				'act_limit'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => WhereToPlayService::MAX_ACTS,
					'default'     => WhereToPlayService::DEFAULT_ACTS,
					'description' => __( 'Acts to return. The server caps this.', 'extrachill-events' ),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Register the ability.
	 */
	public function register(): void {
		// abilities-docs: extrachill/booking-intel-query.
		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Where should my band play?', 'extrachill-events' ),
				'description'         => __( 'Rank the rooms in a city that book acts like a reference artist, plus local acts to share a bill with. Bounded, cached and rate limited.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => self::input_schema(),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'reference'     => array( 'type' => 'object' ),
						'city'          => array( 'type' => 'object' ),
						'window_months' => array( 'type' => 'integer' ),
						'venues'        => array(
							'type'     => 'array',
							'maxItems' => WhereToPlayService::MAX_VENUES,
						),
						'acts'          => array(
							'type'     => 'array',
							'maxItems' => WhereToPlayService::MAX_ACTS,
						),
						'cached'        => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);
	}

	/**
	 * Ability callback.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( array $input ) {
		return self::run( $input, defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : '' );
	}

	/**
	 * Caller IP for the anonymous rate limit.
	 *
	 * Transports that proxy requests (the extrachill-api route-affinity hop
	 * arrives from loopback) supply the verified original client through
	 * `extrachill_events_where_to_play_client`.
	 *
	 * @return string
	 */
	public static function client(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'extrachill_events_where_to_play_client', $remote );
	}

	/**
	 * Run the lookup on the Events site with the caller's context.
	 *
	 * Shared by the ability callback and the /where-to-play/ page so every
	 * surface passes through the same caps, cache and rate limit.
	 *
	 * @param array  $input   Lookup input.
	 * @param string $surface Analytics surface label.
	 * @return array|\WP_Error
	 */
	public static function run( array $input, string $surface = '' ) {
		$trusted = defined( 'WP_CLI' ) ? wp_validate_boolean( constant( 'WP_CLI' ) ) : false;
		$surface = sanitize_key( $surface );
		$context = array(
			'user_id' => get_current_user_id(),
			'client'  => self::client(),
			'trusted' => $trusted,
			'surface' => '' !== $surface ? $surface : ( $trusted ? 'cli' : 'ability' ),
		);

		$events_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'events' ) : 0;
		$switched       = $events_blog_id > 0 && (int) get_current_blog_id() !== $events_blog_id;
		if ( $switched ) {
			switch_to_blog( $events_blog_id );
		}
		try {
			return ( new WhereToPlayService() )->query( $input, $context );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
}
