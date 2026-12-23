<?php
/**
 * Dev-only PHPStan stubs for runtime dependencies outside this component.
 *
 * wp-native-auth and data-machine-events are not part of this component's
 * source tree, so PHPStan needs their public symbols declared somewhere.
 * This file is scanned (never loaded at runtime).
 */

// phpcs:disable

namespace DataMachineEvents\Core\Fetch {

	interface HeadlessRenderer {

		public function isAvailable(): bool;

		/**
		 * @param array<string, mixed> $options Render options.
		 * @return array{success: bool, data?: string, error?: string}
		 */
		public function render( string $url, array $options = array() ): array;
	}

	class ChallengeDetector {

		public static function isChallenge( string $body ): bool {
			return false;
		}
	}

	class FetchTierSettings {

		/**
		 * @return array<string, mixed>
		 */
		public static function get(): array {
			return array();
		}
	}
}

namespace DataMachineEvents\Core {

	class VenueTimezoneResolver {

		public static function normalizeCountry( string $country ): string {
			return '';
		}

		public static function normalizeUsState( string $state ): string {
			return '';
		}
	}

	class TermLinks {

		/** @return array<string, string> */
		public static function readForTerm( int $term_id, string $taxonomy ): array {
			return array();
		}
	}

	class InstagramHandle {

		public static function normalize( mixed $value ): string|\WP_Error {
			return '';
		}

		public static function read( int $term_id, string $taxonomy ): string {
			return '';
		}
	}

	function is_bot_blocked_host( string $url ): bool {
		return false;
	}
}

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors {

	class JsonLdExtractor {

		/** @return array<int, array<string, mixed>> */
		public function extract( string $html, string $source_url ): array {
			return array();
		}
	}
}

namespace {

	/**
	 * @param array<string, mixed> $payload Token claims.
	 * @return mixed Signed token string on success.
	 */
	function wp_native_auth_sign_external_token( array $payload, string $secret ) {}
}

// phpcs:enable
