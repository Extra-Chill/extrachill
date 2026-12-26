<?php
/**
 * Dev-only PHPStan/Homeboy stubs for runtime dependencies.
 *
 * Scanned by PHPStan, never loaded at runtime. Declaring global and namespaced
 * symbols together requires multiple braced namespace blocks, which the WPCS
 * file-structure sniffs reject by design.
 */

// phpcs:ignoreFile

namespace {
	function extrachill_set_notice( string $message, string $type = 'info', array $args = array() ): void {}
	function ec_icon( string $name, string $class = '' ): string {}

	/** @return array{token:string,expires_at:int} */
	function wp_native_auth_generate_access_token( int $user_id, string $device_id ): array {}

	/** @return array{token:string,expires_at:int}|\WP_Error */
	function wp_native_auth_issue_refresh_token( int $user_id, string $device_id, string $device_name = '' ): array|\WP_Error {}

	/** @return array<string,mixed>|\WP_Error */
	function wp_native_auth_refresh_tokens( string $refresh_token, string $device_id ): array|\WP_Error {}

	function wp_native_auth_revoke_refresh_token( int $user_id, string $device_id ): bool {}

	/** @return array{user_id:int, device_id:string, device_name:?string, oauth_client_id:?string, created_at:int, challenge_policy:?string, challenge_verified_at:?int}|null */
	function wp_native_auth_get_session( int $user_id, string $device_id ): ?array {}

	function wp_native_auth_register_challenge_policy( string $policy_id, callable $challenge_callback, callable $verify_callback ): bool {}
}

namespace DataMachine\Core\OAuth {
	abstract class BaseAuthProvider {
		public function __construct( string $provider_slug ) {}

		/** @return array<string,mixed> */
		protected function get_config(): array {}
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function run_as_authenticated( callable $callback, int $acting_user_id = 0 ): mixed {}
	}
}
