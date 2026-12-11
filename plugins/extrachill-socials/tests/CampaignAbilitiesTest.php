<?php
/**
 * Exercise team campaign policy with mocked Instagram abilities and Short Links.
 *
 * @package ExtraChillSocials
 */

use DataMachine\Abilities\AuthAbilities;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use PHPUnit\Framework\TestCase;

final class CampaignAbilitiesTest extends TestCase {
	private const TEAM = array( 'team_type' => 'venue', 'team_id' => 17 );
	private const REF = 'ec_team_venue:17:local';
	private const FOREIGN = 'ec_team_promoter:17:local';
	private array $calls = array();

	protected function setUp(): void {
		$GLOBALS['ec_socials_test_user'] = 11;
		$GLOBALS['ec_socials_test_blog'] = 2;
		$GLOBALS['ec_socials_test_network_options'] = array();
		$GLOBALS['ec_socials_test_abilities'] = array();
		$GLOBALS['ec_socials_test_short_link_calls'] = array();
		$GLOBALS['ec_socials_test_short_links'] = array();
		unset( $GLOBALS['ec_socials_test_short_link_result'] );
		TeamMembershipRepository::$rows = array( 'venue' => array( array( 'term' => 17, 'user_id' => 11, 'status' => 'active' ) ) );
		AuthAbilities::$providers = array(
			'instagram' => new class() {
				public function list_named_accounts( string $type, int $id ): array {
					return array( 'local' );
				}
			},
		);
		$this->mock( 'keyword-dm-enable' );
		$this->mock( 'keyword-dm-disable' );
		$this->mock( 'keyword-dm-list' );
		$this->mock( 'read', array( 'media' => array( array( 'id' => '123', 'caption' => 'A recent post' ) ) ) );
	}

	protected function tearDown(): void {
		AuthAbilities::$providers = array();
		TeamMembershipRepository::$rows = array();
		unset( $GLOBALS['ec_socials_test_abilities'], $GLOBALS['ec_socials_test_network_options'], $GLOBALS['ec_socials_test_user'], $GLOBALS['ec_socials_test_blog'] );
	}

	private function mock( string $name, array $data = array(), bool $account_aware = true ): void {
		$GLOBALS['ec_socials_test_abilities'][ 'datamachine/instagram-' . $name ] = new WP_Ability(
			array( 'properties' => $account_aware ? array( 'account' => array( 'type' => 'string' ) ) : array() ),
			function ( array $input ) use ( $name, $data ): array {
				self::assertSame( self::REF, $input['account'] ?? null, 'Never run an Instagram ability on the site or another team account.' );
				$this->calls[] = array( $name, $input, get_current_blog_id() );
				return array( 'success' => true, 'data' => $data );
			}
		);
	}

	private function save( array $overrides = array() ): array|WP_Error {
		return ec_socials_campaign_execute(
			'campaigns-save',
			$overrides + self::TEAM + array(
				'account'         => self::REF,
				'media_id'        => '123',
				'keywords'        => ' tickets, show ',
				'template'        => 'Here is {title}: {url}',
				'destination_url' => 'https://example.com/show',
			)
		);
	}

	public function test_missing_upstream_account_support_never_uses_site_account(): void {
		$this->mock( 'keyword-dm-enable', array(), false );
		$this->mock( 'keyword-dm-disable', array(), false );
		$this->mock( 'keyword-dm-list', array(), false );
		ec_socials_sync_campaign_index( array(), array( array( 'account' => self::REF, 'media_id' => '123', 'enabled' => true ) ) );
		self::assertFalse( ec_socials_campaigns_supported() );
		self::assertSame( 501, $this->save()->data['status'] );
		self::assertSame( 501, ec_socials_campaign_execute( 'campaigns-disable', self::TEAM + array( 'account' => self::REF, 'media_id' => '123' ) )->data['status'] );
		self::assertSame( 501, ec_socials_campaign_execute( 'recent-posts', self::TEAM + array( 'account' => self::REF ) )->data['status'] );
		self::assertNull( ec_socials_campaign_execute( 'campaigns-list', self::TEAM )['items'][0]['sent'] );
		self::assertSame( array(), $this->calls );
		self::assertSame( array(), $GLOBALS['ec_socials_test_short_link_calls'] );
	}

	public function test_only_keyword_comment_configuration_is_forwarded_and_defaults_to_team_short_link(): void {
		self::assertTrue( $this->save()['enabled'] );
		self::assertSame(
			array(
				array( 'read', array( 'account' => self::REF, 'action' => 'list' ), 1 ),
				array(
					'keyword-dm-enable',
					array(
						'account'         => self::REF,
						'media_id'        => '123',
						'keywords'        => array( 'tickets', 'show' ),
						'template'        => 'Here is {title}: {url}',
						'title'           => '',
						'public_reply'    => false,
						'destination_url' => 'https://example.com/q/team',
					),
					1,
				),
			),
			$this->calls
		);
		self::assertSame( array( array( 'create', self::TEAM + array( 'destination' => 'https://example.com/show', 'label' => 'Instagram campaign' ) ) ), $GLOBALS['ec_socials_test_short_link_calls'] );
		self::assertSame( 2, get_current_blog_id() );
	}

	public function test_invalid_and_unsolicited_options_are_rejected(): void {
		foreach ( array( 'require_follow', 'bulk', 'recipients', 'cold_dm', 'bought_engagement', 'comment_id', 'public_reply' ) as $key ) {
			self::assertSame( 400, $this->save( array( $key => true ) )->data['status'], $key );
		}
		foreach ( array( array( 'keywords' => ' , ' ), array( 'template' => ' ' ), array( 'template' => 'Hi {username}' ), array( 'template' => 'Hi {{url}}' ), array( 'destination_url' => 'ftp://example.com/a' ), array( 'destination_url' => 'https://' ) ) as $input ) {
			self::assertSame( 400, $this->save( $input )->data['status'] );
		}
		self::assertSame( array(), $this->calls );
		self::assertSame( array(), $GLOBALS['ec_socials_test_short_link_calls'] );
	}

	public function test_cross_team_access_is_denied_even_with_same_numeric_id(): void {
		foreach ( array( 'recent-posts', 'campaigns-disable' ) as $operation ) {
			$input = self::TEAM + array( 'account' => self::FOREIGN );
			if ( 'campaigns-disable' === $operation ) {
				$input['media_id'] = '123';
			}
			self::assertSame( 403, ec_socials_campaign_execute( $operation, $input )->data['status'] );
		}
		self::assertSame( 403, $this->save( array( 'account' => self::FOREIGN ) )->data['status'] );
		self::assertSame( 403, $this->save( array( 'account' => '' ) )->data['status'] );
		self::assertSame( 403, ec_socials_campaign_execute( 'campaigns-list', array( 'team_type' => 'promoter', 'team_id' => 17 ) )->data['status'] );
		self::assertSame( array(), $this->calls );
	}

	public function test_list_filters_upstream_rows_and_disable_uses_indexed_blog(): void {
		ec_socials_sync_campaign_index( array(), array(
			array( 'account' => self::REF, 'media_id' => '123', 'enabled' => true ),
			array( 'account' => self::REF, 'media_id' => '456', 'enabled' => false ),
			array( 'account' => self::FOREIGN, 'media_id' => '999', 'enabled' => true ),
		) );
		$this->mock( 'keyword-dm-list', array( 'media' => array(
			array( 'account' => self::REF, 'media_id' => '123', 'sent' => 3, 'skipped' => 2, 'last_run' => 'today' ),
			array( 'account' => self::FOREIGN, 'media_id' => '123', 'sent' => 99 ),
		) ) );
		$items = ec_socials_campaign_execute( 'campaigns-list', self::TEAM )['items'];
		self::assertSame( array( '123', '456' ), array_column( $items, 'media_id' ) );
		self::assertSame( array( 3, null ), array_column( $items, 'sent' ) );
		self::assertSame( array( 2, null ), array_column( $items, 'skipped' ) );
		self::assertSame( array( 'today', null ), array_column( $items, 'last_run' ) );
		self::assertSame( 404, ec_socials_campaign_execute( 'campaigns-disable', self::TEAM + array( 'account' => self::REF, 'media_id' => '999', 'blog_id' => 2 ) )->data['status'] );
		self::assertFalse( ec_socials_campaign_execute( 'campaigns-disable', self::TEAM + array( 'account' => self::REF, 'media_id' => '123', 'blog_id' => 2 ) )['enabled'] );
		self::assertSame( array( 'keyword-dm-disable', array( 'account' => self::REF, 'media_id' => '123' ), 2 ), $this->calls[1] );
	}

	public function test_quota_and_media_ownership_are_checked_before_creating_a_link(): void {
		self::assertSame( 'ec_socials_invalid_media', $this->save( array( 'media_id' => '999' ) )->code );
		ec_socials_sync_campaign_index( array(), array( array( 'account' => self::REF, 'media_id' => '999', 'enabled' => true ) ) );
		self::assertSame( 'ec_socials_campaign_quota', $this->save()->code );
		self::assertSame( array( 'read' ), array_column( $this->calls, 0 ) );
		self::assertSame( array(), $GLOBALS['ec_socials_test_short_link_calls'] );
	}

	public function test_short_link_quota_error_passes_through_and_existing_links_are_team_scoped(): void {
		$error = new WP_Error( 'qr_quota', 'No Short Links remaining.', array( 'status' => 403 ) );
		$GLOBALS['ec_socials_test_short_link_result'] = $error;
		self::assertSame( $error, $this->save() );
		$GLOBALS['ec_socials_test_short_links']['promoter'][17] = array( array( 'id' => 74, 'short_url' => 'https://example.com/q/foreign' ) );
		$GLOBALS['ec_socials_test_short_links']['venue'][17] = array( array( 'id' => 75, 'short_url' => 'https://example.com/q/owned' ) );
		self::assertSame( 404, $this->save( array( 'short_link_id' => 74 ) )->data['status'] );
		self::assertTrue( $this->save( array( 'short_link_id' => 75 ) )['enabled'] );
		self::assertSame( 'https://example.com/q/owned', $this->calls[3][1]['destination_url'] );
	}
}
