<?php
/**
 * Member, profile, notification and ability fixtures for the Community WordPress tests.
 *
 * @package ExtraChillCommunity
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

/** Adds to CommunitySiteFixtures, whose helpers it uses. */
trait MemberFixtures {

	/** @var array<int,array<string,mixed>> Mail stopped at the transport edge. */
	private array $mail = array();

	/** @var array<string,int> Counters behind the network rate limiter. */
	private array $rate_counts = array();

	/** @var bool Whether the rate limit store reports an outage. */
	private bool $rate_store_down = false;

	/** @var array<string,\WP_Ability|null> Abilities replaced by the running test. */
	private array $displaced_abilities = array();

	/** Stop mail before it leaves WordPress and keep a copy. */
	private function capture_mail(): void {
		add_filter(
			'pre_wp_mail',
			function ( $sent, $mail ) {
				$this->mail[] = $mail;
				return true;
			},
			10,
			2
		);
	}

	/** Give the network rate limiter a shared store; the sandbox has no external object cache. */
	private function use_rate_limit_store(): void {
		$store = function ( $key, $ttl, $operation ) {
			if ( $this->rate_store_down ) {
				return new WP_Error( 'rate_limiter_unavailable', '', array( 'status' => 503 ) );
			}
			if ( 'reset' === $operation ) {
				unset( $this->rate_counts[ $key ] );
				return true;
			}
			$count = $this->rate_counts[ $key ] ?? 0;
			if ( 'increment' === $operation ) {
				$this->rate_counts[ $key ] = ++$count;
			}
			return $count;
		};
		add_filter( 'extrachill_rate_limit_store', static fn() => $store );
	}

	/** Create a member whose login, profile address and display name come from one name. */
	private function member( string $name, string $role = 'bbp_participant' ): int {
		return $this->create_member(
			$role,
			array(
				'user_login'    => sanitize_title( $name ),
				'user_nicename' => sanitize_title( $name ),
				'display_name'  => $name,
			)
		);
	}

	/** Create a member holding the bbPress moderator role. */
	private function moderator( string $name ): int {
		return $this->member( $name, bbp_get_moderator_role() );
	}

	/**
	 * Open a member's bbPress profile as the main request.
	 *
	 * @param int $user_id Profile owner.
	 */
	private function visit_profile( int $user_id ): void {
		$this->go_to( bbp_get_user_profile_url( $user_id ) );
	}

	/** Clear the profile bbPress remembers beyond the request. */
	private function leave_profile(): void {
		bbpress()->displayed_user = new WP_User();
	}

	/**
	 * Render a block's server template from source.
	 *
	 * @param string $block      Block directory name.
	 * @param array  $attributes Block attributes.
	 * @return string
	 */
	private function render_block_template( string $block, array $attributes = array() ): string {
		return self::render(
			static function () use ( $block, $attributes ): void {
				require EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'src/blocks/' . $block . '/render.php';
			}
		);
	}

	/**
	 * Stored notification rows of one type, oldest first.
	 *
	 * @param string $type Notification type.
	 * @return array<int,array<string,mixed>>
	 */
	private function notifications( string $type ): array {
		global $wpdb;
		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test reads the stored rows.
			$wpdb->prepare( 'SELECT * FROM %i WHERE type = %s ORDER BY id ASC', extrachill_users_notifications_table_name(), $type ),
			ARRAY_A
		);
	}

	/**
	 * Members holding a stored notification of one type, sorted.
	 *
	 * @param string $type Notification type.
	 * @return int[]
	 */
	private function notified( string $type ): array {
		$ids = array_map( 'intval', array_column( $this->notifications( $type ), 'user_id' ) );
		sort( $ids );
		return $ids;
	}

	/** Remove every stored notification. */
	private function clear_notifications(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', extrachill_users_notifications_table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rolled back with the test.
	}

	/**
	 * Sort IDs for set comparison.
	 *
	 * @param int ...$ids IDs.
	 * @return int[]
	 */
	private function sorted( int ...$ids ): array {
		sort( $ids );
		return $ids;
	}

	/**
	 * Register an ability owned by another site's plugin, replacing any existing one.
	 *
	 * @param string   $name     Ability name.
	 * @param callable $callback Execute callback.
	 */
	private function provide_ability( string $name, callable $callback ): void {
		if ( ! array_key_exists( $name, $this->displaced_abilities ) ) {
			$this->displaced_abilities[ $name ] = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		}
		if ( wp_has_ability( $name ) ) {
			wp_unregister_ability( $name );
		}
		$this->register_ability(
			$name,
			array(
				'label'               => $name,
				'description'         => $name,
				'category'            => 'extrachill-community',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => $callback,
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Register an ability while WordPress accepts registrations.
	 *
	 * @param string $name Ability name.
	 * @param array  $args Ability arguments.
	 */
	private function register_ability( string $name, array $args ): void {
		global $wp_filter;
		$saved = $wp_filter['wp_abilities_api_init'] ?? null;
		unset( $wp_filter['wp_abilities_api_init'] );
		add_action( 'wp_abilities_api_init', static fn() => wp_register_ability( $name, $args ) );
		do_action( 'wp_abilities_api_init', WP_Abilities_Registry::get_instance() );
		unset( $wp_filter['wp_abilities_api_init'] );
		if ( null !== $saved ) {
			$wp_filter['wp_abilities_api_init'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the plugins' own registrars.
		}
	}

	/** Put back the abilities the test replaced; the registry outlives a test. */
	private function restore_abilities(): void {
		foreach ( $this->displaced_abilities as $name => $ability ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
			if ( $ability ) {
				$property            = new ReflectionProperty( WP_Abilities_Registry::class, 'registered_abilities' );
				$registry            = WP_Abilities_Registry::get_instance();
				$registered          = $property->getValue( $registry );
				$registered[ $name ] = $ability;
				$property->setValue( $registry, $registered );
			}
		}
		$this->displaced_abilities = array();
	}

	/** Create an artist profile on the Artist site. */
	private function artist_profile( string $name, string $status = 'publish' ): int {
		$profile_id = ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static fn(): int => self::factory()->post->create(
				array(
					'post_type'   => 'artist_profile',
					'post_title'  => $name,
					'post_name'   => sanitize_title( $name ),
					'post_status' => $status,
				)
			)
		);
		ec_forget_artist_identity( $profile_id );
		return $profile_id;
	}

	/** Add a member to an artist's team. */
	private function join_artist( int $artist_id, int $user_id ): void {
		$teams = new TeamMembershipRepository();
		$teams->insert( 'artist', $teams->new_row( 'artist', $artist_id, $user_id, true, 0 ) );
	}
}
