<?php
/**
 * Short Links naming (#2368): people and agents read "short link", while
 * ability names, error codes and printed codes stay put.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';
require_once __DIR__ . '/support/ManagedQrFixtures.php';

/** What people and agents read about Short Links. */
final class ShortLinksNamingTest extends LinkPagesTestCase {
	use ManagedQrFixtures;

	public function test_abilities_keep_their_names_and_are_described_as_short_links(): void {
		$labels = array(
			'extrachill/create-managed-qr-code'    => 'Create short link',
			'extrachill/list-managed-qr-code'      => 'List short links',
			'extrachill/update-managed-qr-code'    => 'Update short link',
			'extrachill/delete-managed-qr-code'    => 'Delete short link',
			'extrachill/get-stats-managed-qr-code' => 'Get short link stats',
		);
		$found  = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( ! str_contains( $ability->get_name(), 'managed-qr-code' ) ) {
				continue;
			}
			$found[ $ability->get_name() ] = $ability->get_label();
			$this->assertStringNotContainsString( 'QR', $ability->get_label() );
			foreach ( array( 'short link', 'extrachill.link', 'qr_input', 'extrachill/generate-qr-code', '90 days' ) as $text ) {
				$this->assertStringContainsString( $text, $ability->get_description(), $ability->get_name() );
			}
		}
		$this->assertSame( $labels, $found );
	}

	public function test_error_messages_say_short_link(): void {
		wp_set_current_user( $this->create_member( 'artist', 7 ) );
		$input = array(
			'team_type'   => 'artist',
			'team_id'     => 7,
			'label'       => 'Merch',
			'destination' => 'https://band.example/',
		);
		for ( $i = 0; $i < EC_MANAGED_QR_FREE_QUOTA; ++$i ) {
			$this->run_operation( 'create', $input );
		}
		$this->assertSame(
			"You've used 10/10 free short links. Supporters get unlimited short links and no ads.",
			$this->assert_refused( 'qr_quota', 'create', $input )->get_error_message()
		);
		$this->assertSame( 'Short link unavailable.', $this->assert_refused( 'qr_not_found', 'update', array( 'id' => 999999 ) )->get_error_message() );
		wp_set_current_user( 0 );
		$this->assertStringContainsString( 'short links', $this->assert_refused( 'qr_forbidden', 'list', array() )->get_error_message() );
	}

	public function test_the_live_printed_code_resolves_as_before(): void {
		$this->create_legacy_code( 'https://live.example/dest' );
		$short = ec_get_site_url( 'link_pages' ) . '/q/78fb35cdefdd';
		$this->assertSame( array( 'https://live.example/dest', 302 ), $this->visit( '78fb35cdefdd' ) );
		$this->assertSame( array( "13763|$short|QR scan" => 1 ), $this->hits() );
		$record = ec_with_blog( $this->link_site(), static fn() => ec_managed_qr_present( get_post( 13763 ) ) );
		$this->assertSame( array( 'url' => $short ), $record['qr_input'] );
	}
}
