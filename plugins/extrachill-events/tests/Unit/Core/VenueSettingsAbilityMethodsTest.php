<?php
/**
 * Tests for the Venue Settings ability method map.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/venue-settings.php';

final class VenueSettingsAbilityMethodsTest extends TestCase {
	/** Match core's method rules and REST discovery scope. */
	public function test_builds_methods_for_rest_visible_extrachill_abilities(): void {
		$abilities = array(
			'extrachill/get-venue-calendar-feed'  => self::ability( array( 'readonly' => true ) ),
			'extrachill/cancel-show-ticket-sales' => self::ability(
				array(
					'destructive' => true,
					'idempotent'  => true,
				)
			),
			'extrachill/non-idempotent'           => self::ability( array( 'destructive' => true ) ),
			'extrachill/default'                  => self::ability( array() ),
			'extrachill/readonly-first'           => self::ability(
				array(
					'readonly'    => true,
					'destructive' => true,
					'idempotent'  => true,
				)
			),
			'extrachill/internal'                 => self::ability( array(), false ),
			'other/public'                        => self::ability( array() ),
		);

		$this->assertSame(
			array(
				'extrachill/get-venue-calendar-feed'  => 'GET',
				'extrachill/cancel-show-ticket-sales' => 'DELETE',
				'extrachill/non-idempotent'           => 'POST',
				'extrachill/default'                  => 'POST',
				'extrachill/readonly-first'           => 'GET',
			),
			ec_events_get_venue_settings_ability_methods( $abilities )
		);
	}

	/**
	 * Stub the registry object's metadata accessor.
	 *
	 * @param array $annotations Ability annotations.
	 * @param bool  $show_in_rest REST visibility.
	 * @return object
	 */
	private static function ability( array $annotations, bool $show_in_rest = true ): object {
		$meta = array(
			'annotations'  => $annotations,
			'show_in_rest' => $show_in_rest,
		);
		return new class( $meta ) {
			/** @var array Ability metadata. */
			private array $meta;

			/** @param array $meta Ability metadata. */
			public function __construct( array $meta ) {
				$this->meta = $meta;
			}

			/** @param string $key Metadata key. */
			public function get_meta_item( string $key ) {
				return $this->meta[ $key ] ?? null;
			}
		};
	}
}
