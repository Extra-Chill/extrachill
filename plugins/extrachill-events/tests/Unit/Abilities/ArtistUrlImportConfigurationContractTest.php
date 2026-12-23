<?php
/**
 * Tests for the Artist URL Import Data Machine configuration contract.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\ArtistUrlImportAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contracts.

final class ArtistUrlImportConfigurationContractTest extends WP_UnitTestCase {

	use EventsSiteFixtures;

	public function test_missing_data_machine_dependency_fails_explicitly(): void {
		$this->remove_ability( 'datamachine/get-pipelines' );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$result = $this->resolve_shared_pipeline();

		$this->assertWPError( $result );
		$this->assertSame( 'ability_unavailable', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	public function test_owner_wp_error_is_returned_unchanged(): void {
		$owner_error = new WP_Error( 'ability_invalid_permissions', 'Sorry, you are not allowed.', array( 'status' => 403 ) );
		$this->replace_ability( 'datamachine/get-pipelines', static fn() => $owner_error );

		$this->assertSame( $owner_error, $this->resolve_shared_pipeline() );
	}

	/** Find the shared pipeline the way approval does. */
	private function resolve_shared_pipeline() {
		return ( new ReflectionMethod( ArtistUrlImportAbilities::class, 'resolveSharedArtistImportPipeline' ) )->invoke( new ArtistUrlImportAbilities() );
	}

	public function test_artist_import_has_no_private_pipeline_or_flow_storage_access(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/ArtistUrlImportAbilities.php' );

		$this->assertIsString( $source );
		$this->assertStringNotContainsString( 'datamachine_pipelines', $source );
		$this->assertStringNotContainsString( 'datamachine_flows', $source );
		$this->assertStringNotContainsString( 'pipeline_config', $source );
		$this->assertStringNotContainsString( 'flow_config', $source );
	}

	/**
	 * WP_Ability::execute() returns WP_Error on failure. Reading it as an
	 * array threw "Cannot use object of type WP_Error as array" and hid the
	 * real create-flow error behind a generic Approve failure.
	 */
	public function test_approve_guards_ability_results_before_array_access(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/ArtistUrlImportAbilities.php' );

		$this->assertIsString( $source );
		$this->assertMatchesRegularExpression( '/\$flow_result = \$this->flowGateway\(\)->create_flow\( \$flow_input \);\s*if \( is_wp_error\( \$flow_result \) \)/', $source );
		$this->assertStringContainsString( "is_array( \$run_result ) && isset( \$run_result['events_imported'] )", $source );
	}

	/**
	 * The approve ability is the authorization boundary: every Data Machine
	 * flow/pipeline call goes through the system-elevating gateway, never as
	 * the caller (extrachill#1810).
	 */
	public function test_data_machine_flow_and_pipeline_calls_go_through_gateway(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/ArtistUrlImportAbilities.php' );

		$this->assertIsString( $source );
		foreach ( array( 'create-flow', 'run-flow', 'get-pipelines', 'create-pipeline', 'update-pipeline-step', 'delete-pipeline' ) as $ability ) {
			$this->assertStringNotContainsString( "wp_get_ability( 'datamachine/" . $ability . "' )", $source, $ability );
		}
	}

	/** upsert_event declares no venue, category or post_tag selection; create-flow rejects them. */
	public function test_artist_upsert_config_uses_only_declared_upsert_event_fields(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/ArtistUrlImportAbilities.php' );

		$this->assertIsString( $source );
		foreach ( array( 'taxonomy_venue_selection', 'taxonomy_category_selection', 'taxonomy_post_tag_selection' ) as $field ) {
			$this->assertStringNotContainsString( "'" . $field . "'", $source );
		}
	}
}
