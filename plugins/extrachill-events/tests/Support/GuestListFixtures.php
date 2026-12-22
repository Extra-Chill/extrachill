<?php
/**
 * Guest list, ticket and door fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;

/** Adds the real pass, check-in, party and team tables, and records mail and cross-site HTTP at their edges. */
trait GuestListFixtures {

	use EventsSiteFixtures;

	/** @var array<int,array> Messages handed to datamachine/send-email-queued. */
	private array $queued_mail = array();

	/** @var array<int,array> Cross-site HTTP requests: path, method, user and input. */
	private array $site_requests = array();

	/** @var int[] Post IDs whose page cache was purged. */
	private array $purged = array();

	/** @var array<int,mixed> Inputs of the recorded ability. */
	private array $ability_inputs = array();

	/** @var string[] Named lock calls, "get" or "release", in order. */
	private array $locks = array();

	/** @var callable|null Query filter that records locks. */
	private $lock_filter = null;

	/** Install the plugin's own schema outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
		extrachill_users_install_concert_tracking_table();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		RsvpPassesTable::create_table();
		restore_current_blog();
	}

	/** Drop the pass schema so other tests keep the default one. */
	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( array( RsvpPassesTable::table_name(), RsvpPassesTable::checkins_table_name(), GuestListPartiesTable::table_name() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		}
		delete_option( RsvpPassesTable::VERSION_OPTION );
		restore_current_blog();
	}

	/**
	 * Record queued mail instead of scheduling it.
	 *
	 * @param array $result What the mail ability answers.
	 */
	private function capture_queued_mail( array $result = array( 'success' => true ) ): void {
		$this->queued_mail = array();
		remove_all_filters( 'wp_pre_execute_ability', 20 );
		add_filter(
			'wp_pre_execute_ability',
			function ( $pre, $name, $input ) use ( $result ) {
				if ( 'datamachine/send-email-queued' !== $name ) {
					return $pre;
				}
				$this->queued_mail[] = $input;
				return $result;
			},
			20,
			3
		);
	}

	/**
	 * Answer cross-site HTTP requests as the other site would.
	 *
	 * @param callable $answer Receives the path, method and input; returns the decoded body or a WP_Error.
	 */
	private function answer_site_requests( callable $answer ): void {
		$this->site_requests = array();
		remove_all_filters( 'pre_http_request', 20 );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answer ) {
				unset( $pre );
				$query = array();
				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$body    = is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : ( $args['body'] ?? null );
				$request = array(
					'path'   => preg_replace( '#^.*/wp-json#', '', (string) wp_parse_url( $url, PHP_URL_PATH ) ),
					'method' => $args['method'],
					'user'   => (int) ( $args['headers']['X-EC-Internal-User'] ?? 0 ),
					'input'  => ( is_array( $body ) ? $body : $query )['input'] ?? null,
				);

				$this->site_requests[] = $request;
				$result                = $answer( $request['path'], $request['method'], $request['input'] );
				$is_error              = is_wp_error( $result );
				return array(
					'headers'  => array(),
					'cookies'  => array(),
					'filename' => null,
					'response' => array(
						'code'    => $is_error ? 500 : 200,
						'message' => '',
					),
					'body'     => (string) wp_json_encode(
						$is_error ? array(
							'code'    => $result->get_error_code(),
							'message' => $result->get_error_message(),
							'data'    => array( 'status' => 500 ),
						) : $result
					),
				);
			},
			20,
			3
		);
	}

	/** Record which posts have their page cache purged from now on. */
	private function record_purges(): void {
		$this->purged = array();
		remove_all_filters( 'extrachill_cache_post_change_urls', 99 );
		add_filter(
			'extrachill_cache_post_change_urls',
			function ( $urls, $post_id ) {
				$this->purged[] = $post_id;
				return $urls;
			},
			99,
			2
		);
	}

	/** Record the input of every run of one ability from now on. */
	private function record_ability( string $ability ): void {
		$this->ability_inputs = array();
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ) use ( $ability ) {
				if ( $ability === $name ) {
					$this->ability_inputs[] = $input;
				}
			},
			10,
			2
		);
	}

	/**
	 * Record the named locks passes are issued under from now on.
	 *
	 * @param int $available How many locks can be taken before the rest time out, as when another request holds it.
	 */
	private function record_locks( int $available = PHP_INT_MAX ): void {
		$this->locks = array();
		$this->stop_recording_locks();
		$this->lock_filter = function ( $query ) use ( &$available ) {
			if ( preg_match( '/^\s*SELECT (GET|RELEASE)_LOCK\(/i', $query, $match ) ) {
				$this->locks[] = strtolower( $match[1] );
				if ( 'GET' === strtoupper( $match[1] ) && --$available < 0 ) {
					return 'SELECT 0';
				}
			}
			return $query;
		};
		add_filter( 'query', $this->lock_filter );
	}

	/** Let locks behave normally again, keeping what was recorded. */
	private function stop_recording_locks(): void {
		if ( $this->lock_filter ) {
			remove_filter( 'query', $this->lock_filter );
		}
		$this->lock_filter = null;
	}

	/**
	 * Every stored pass of one event, oldest first, with IDs as integers.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function pass_rows( int $event_id ): array {
		return $this->event_rows( RsvpPassesTable::table_name(), $event_id );
	}

	/**
	 * Every stored guest list party of one event, oldest first, with IDs as integers.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function party_rows( int $event_id ): array {
		return $this->event_rows( GuestListPartiesTable::table_name(), $event_id );
	}

	/** Read one event's rows of a plugin table. */
	private function event_rows( string $table, int $event_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d ORDER BY id', $table, $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads back stored state.
		foreach ( $rows as &$row ) {
			foreach ( $row as $column => $value ) {
				if ( null !== $value && ( 'id' === $column || str_ends_with( $column, '_id' ) ) ) {
					$row[ $column ] = (int) $value;
				}
			}
		}
		return $rows;
	}

	/** Store an account's pass in a given status and return its code. */
	private function seed_pass( int $event_id, int $user_id, string $status = 'active' ): string {
		$code = RsvpPassesTable::issue_or_reactivate( $event_id, $user_id )['code'];
		$this->update_pass( $code, array( 'status' => $status ) );
		return $code;
	}

	/** Every address mail was queued to, in order. */
	private function mail_recipients(): array {
		return array_column( $this->queued_mail, 'to' );
	}

	/** Create an image attachment on the Events site. */
	private function create_image( string $file = 'pass.png', string $alt = '' ): int {
		$image_id = self::factory()->attachment->create_object(
			$file,
			0,
			array(
				'post_mime_type' => wp_check_filetype( $file )['type'],
				'post_status'    => 'inherit',
			)
		);
		if ( '' !== $alt ) {
			update_post_meta( $image_id, '_wp_attachment_image_alt', $alt );
		}
		return $image_id;
	}

	/** Read one stored pass row by its code. */
	private function pass_row( string $code ): array {
		$row = RsvpPassesTable::find_by_code( $code );
		$this->assertIsArray( $row, 'The pass is stored.' );
		return $row;
	}

	/**
	 * Overwrite columns of a stored pass.
	 *
	 * @param string $code   Pass code.
	 * @param array  $fields Column values.
	 */
	private function update_pass( string $code, array $fields ): void {
		global $wpdb;
		$this->assertNotFalse( $wpdb->update( RsvpPassesTable::table_name(), $fields, array( 'code' => $code ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Seeds stored state.
	}

	/**
	 * Publish an artist profile on the artist site.
	 *
	 * @param string $name  Artist name.
	 * @param int    $owner Member who manages the artist's money, or 0 for none.
	 */
	private function create_artist( string $name, int $owner = 0 ): int {
		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		$artist_id = self::factory()->post->create(
			array(
				'post_type'  => 'artist_profile',
				'post_title' => $name,
			)
		);
		restore_current_blog();
		if ( $owner > 0 ) {
			$this->add_team_member( 'artist', $artist_id, $owner, true );
		}
		return $artist_id;
	}

	/** Create a promoter whose organization is verified and active. */
	private function create_promoter( string $name ): int {
		$promoter = $this->create_term( 'promoter', $name );
		update_term_meta( $promoter, '_ec_promoter_status', 'active' );
		return $promoter;
	}

	/** Create a user who holds the staff role promoter access needs, with a membership in one promoter. */
	private function create_promoter_member( int $promoter, bool $is_owner = false, string $status = 'active' ): int {
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'team' ) );
		$user_id = $this->create_user( 'extra_chill_team' );
		add_user_to_blog( (int) ec_get_blog_id( 'main' ), $user_id, 'extra_chill_team' );
		$this->add_team_member( 'promoter', $promoter, $user_id, $is_owner, $status );
		return $user_id;
	}
}
