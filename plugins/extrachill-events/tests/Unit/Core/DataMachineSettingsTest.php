<?php
/** Events-owned Data Machine settings contract tests. */

namespace ExtraChillEvents\Tests\Unit\Core;

use WP_UnitTestCase;

class DataMachineSettingsTest extends WP_UnitTestCase {
	public function test_handles_owned_boolean_settings_without_disturbing_existing_values(): void {
		$result = apply_filters(
			'datamachine_update_settings',
			array(
				'settings'     => array( 'existing' => 'value' ),
				'handled_keys' => array( 'existing' ),
			),
			array(
				'dme_qualify_digest_enabled'             => false,
				'extrachill_local_scene_digest_enabled' => true,
				'extrachill_venue_show_updates_enabled' => true,
				'unrelated'                              => true,
			)
		);

		$this->assertSame( 'value', $result['settings']['existing'] );
		$this->assertFalse( $result['settings']['dme_qualify_digest_enabled'] );
		$this->assertTrue( $result['settings']['extrachill_local_scene_digest_enabled'] );
		$this->assertTrue( $result['settings']['extrachill_venue_show_updates_enabled'] );
		$this->assertSame(
			array( 'existing', 'dme_qualify_digest_enabled', 'extrachill_local_scene_digest_enabled', 'extrachill_venue_show_updates_enabled' ),
			$result['handled_keys']
		);
		$this->assertArrayNotHasKey( 'unrelated', $result['settings'] );
	}

	public function test_leaves_non_boolean_owned_values_unhandled(): void {
		$result = apply_filters(
			'datamachine_update_settings',
			array(
				'settings'     => array(),
				'handled_keys' => array(),
			),
			array( 'extrachill_local_scene_digest_enabled' => 'true' )
		);

		$this->assertSame( array(), $result['settings'] );
		$this->assertSame( array(), $result['handled_keys'] );
	}
}
