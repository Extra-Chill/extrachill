<?php
/**
 * `wp extrachill users settings` and `users profile` changing the named user's real account.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Users\ProfileCommand;
use ExtraChill\CLI\Commands\Users\SettingsCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';

final class UserSettingsCommandTest extends CommandTestCase {

	private const SETTINGS_ABILITY = 'extrachill/update-user-settings';
	private const PROFILE_ABILITY  = 'extrachill/update-user-profile';

	private int $member;

	/** Administrator who runs the commands. */
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		$this->member   = self::factory()->user->create( array( 'user_login' => 'chubes' ) );
		$this->operator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->operator );

		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( array(
			'South Carolina' => 'Charleston',
			'Texas'          => 'Austin',
		) as $state => $city ) {
			$region_id = $this->create_location( "{$state} Region" );
			$state_id  = $this->create_location( $state, $region_id );
			$this->create_location( $city, $state_id );
		}
		restore_current_blog();
	}

	private function create_location( string $name, int $parent = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => 'location',
				'name'     => $name,
				'slug'     => sanitize_title( $name ),
				'parent'   => $parent,
			)
		);
	}

	private function settings( string $subcommand, array $args = array(), array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new SettingsCommand() )->$subcommand( array( 'chubes', ...$args ), $assoc_args ) );
	}

	private function profile( string $subcommand, array $args = array(), array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new ProfileCommand() )->$subcommand( array( 'chubes', ...$args ), $assoc_args ) );
	}

	private function local_scene_of( int $user_id ): ?string {
		return extrachill_users_get_local_scene( $user_id )['slug'] ?? null;
	}

	public function test_settings_update_stores_the_local_scene_and_its_visibility(): void {
		$this->settings(
			'update',
			array(),
			array(
				'local-scene'            => 'charleston',
				'local-scene-visibility' => 'private',
			)
		);

		$this->assertSame(
			array(
				array(
					'local_scene'            => 'charleston',
					'local_scene_visibility' => 'private',
				),
			),
			$this->ability_inputs( self::SETTINGS_ABILITY )
		);
		$this->assertSame( "Success: Settings updated for user {$this->member} (chubes).", $this->cli->output[0] );
		$this->assertSame( 'charleston', $this->local_scene_of( $this->member ) );
		$this->assertSame( 'private', extrachill_users_get_local_scene_visibility( $this->member ) );
		$this->assertNull( $this->local_scene_of( $this->operator ), "The operator's own account must not change." );
		$this->assertSame( 'public', extrachill_users_get_local_scene_visibility( $this->operator ) );
		$this->assertSame( $this->operator, get_current_user_id() );
	}

	public function test_settings_update_needs_no_logged_in_operator(): void {
		wp_set_current_user( 0 );

		$this->settings( 'update', array(), array( 'local-scene' => 'charleston' ) );

		$this->assertSame( 'charleston', $this->local_scene_of( $this->member ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_profile_local_city_is_a_deprecated_alias_for_the_local_scene(): void {
		$this->profile( 'update', array(), array( 'local-city' => 'austin' ) );

		$this->assertSame( array( array( 'local_scene' => 'austin' ) ), $this->ability_inputs( self::SETTINGS_ABILITY ) );
		$this->assertSame( array(), $this->ability_inputs( self::PROFILE_ABILITY ) );
		$this->assertSame( 'Warning: --local-city is deprecated; use --local-scene=<location-slug> instead.', $this->cli->output[0] );
		$this->assertSame( 'austin', $this->local_scene_of( $this->member ) );
		$this->assertSame( '', get_user_meta( $this->member, 'local_city', true ), 'No parallel profile field may be written.' );
		$this->assertNull( $this->local_scene_of( $this->operator ) );
	}

	public function test_settings_get_shows_the_named_user(): void {
		$this->settings( 'get' );

		$this->assertSame( $this->member, $this->cli->json()['user_id'] );
		$this->assertSame( get_userdata( $this->member )->user_email, $this->cli->json()['email'] );
	}

	public function test_profile_update_and_links_change_the_named_user(): void {
		$this->profile( 'update', array(), array( 'bio' => 'Founder of Extra Chill' ) );
		$this->profile( 'update_links', array( '[{"type_key":"website","url":"https://extrachill.com"}]' ) );

		$this->assertSame( 'Founder of Extra Chill', get_userdata( $this->member )->description );
		$this->assertSame( '', get_userdata( $this->operator )->description );
		$this->assertCount( 1, get_user_meta( $this->member, '_user_profile_dynamic_links', true ) );
		$this->assertSame( '', get_user_meta( $this->operator, '_user_profile_dynamic_links', true ) );
	}

	public function test_change_password_checks_and_changes_the_named_user(): void {
		wp_set_password( 'old-password', $this->member );

		$this->settings(
			'change_password',
			array(),
			array(
				'current-password' => 'old-password',
				'new-password'     => 'new-password',
				'confirm-password' => 'new-password',
			)
		);

		$this->assertTrue( wp_check_password( 'new-password', get_userdata( $this->member )->user_pass, $this->member ) );
	}

	public function test_change_email_asks_the_named_user_to_confirm(): void {
		$recipients = array();
		add_filter(
			'pre_wp_mail',
			static function ( $sent, array $mail ) use ( &$recipients ): bool {
				$recipients[] = $mail['to'];
				return true;
			},
			10,
			2
		);

		$this->settings( 'change_email', array( 'new@example.com' ) );

		$this->assertSame( array( 'new@example.com' ), array_merge( ...array_map( static fn( $to ) => (array) $to, $recipients ) ) );
		$this->assertSame( 'new@example.com', get_user_meta( $this->member, '_new_email', true )['newemail'] );
		$this->assertSame( '', get_user_meta( $this->operator, '_new_email', true ) );
	}
}
