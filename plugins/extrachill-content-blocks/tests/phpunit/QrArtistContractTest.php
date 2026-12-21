<?php
/** QR generator artist labels use the Artist Platform contract. */

use PHPUnit\Framework\TestCase;

final class QrArtistContractTest extends TestCase {
	public function test_artist_team_label_comes_from_contract_identity(): void {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/src/blocks/qr-code-generator/render.php' );
		$this->assertStringContainsString( "ec_get_artist_identity( array( 'profile_id' => (int) \$ec_qr_team_id ) )", $source );
		$this->assertStringContainsString( "\$ec_qr_identity['name']", $source );
		$this->assertStringNotContainsString( 'switch_to_blog(', $source );
	}
}
