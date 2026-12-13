<?php
/**
 * Standalone contract tests for the ownership and quota hooks.
 *
 * @package ExtraChillSocials
 */

require_once __DIR__ . '/bootstrap.php';

/** Run the same assertions under the standalone and PHPUnit runners. */
function ec_socials_test_contract( callable $same ): void {
	$repository = ExtraChill\Users\Teams\TeamMembershipRepository::class;
	$auth       = DataMachine\Abilities\AuthAbilities::class;
	$use_owner  = 'datamachine_auth_can_use_owner_account';
	$use_ref    = 'datamachine_socials_can_use_account';
	$connect    = 'datamachine_socials_can_add_account';
	$enable     = 'datamachine_socials_can_enable_keyword_dm';
	$types      = apply_filters( 'datamachine_auth_owner_types', array( 'external' ) );
	$same( array( 'external', 'ec_team_venue', 'ec_team_promoter', 'ec_team_artist' ), $types, 'All team types append to the registry' );

	$GLOBALS['ec_socials_test_user'] = 3;
	$expected_teams                  = array();
	foreach ( $repository::TYPES as $type ) {
		$repository::$rows[ $type ] = array(
			array( 'term' => 42, 'user_id' => 3, 'status' => 'active' ),
			array( 'term' => 42, 'user_id' => 4, 'status' => 'invited' ),
			array( 'term' => 42, 'user_id' => 5, 'status' => 'revoked' ),
			array( 'term' => 42, 'user_id' => 6, 'status' => 'paused' ),
			array( 'term' => 43, 'user_id' => 3, 'status' => 'paused' ),
			array( 'term' => 43, 'user_id' => 7, 'status' => 'active' ),
		);
		$owner_type                = 'ec_team_' . $type;
		$ref                       = ec_socials_build_account_ref( $type, 42, ' My.Account-1 ' );
		$same( $owner_type . ':42:my.account-1', $ref, 'Ref normalizes the name' );
		$team = array( 'team_type' => $type, 'team_id' => 42 );
		$same( $team + array( 'owner_type' => $owner_type, 'owner_id' => 42, 'name' => 'my.account-1' ), ec_socials_parse_account_ref( $ref ), 'Ref round-trip' );
		$expected_teams[] = $team;
		foreach ( array( 0, 3, 4, 5, 6, 7, 99 ) as $id ) {
			$expected = in_array( $id, array( 3, 99 ), true );
			$same( $expected, apply_filters( $use_owner, ! $expected, $owner_type, 42, 'my.account-1', $id ), 'Owner authorization uses the supplied actor' );
			$same( $expected, apply_filters( $use_ref, ! $expected, 'instagram', $ref, $id, array() ), 'Ref authorization uses the supplied actor' );
		}
	}
	$same( $expected_teams, ec_socials_user_teams(), 'Picker excludes inactive relationships' );
	$same( false, apply_filters( $use_owner, true, 'ec_team_artist', 0, 'main', 99 ), 'Invalid owned ID fails closed' );
	$same( false, apply_filters( $use_ref, true, 'instagram', 'ec_team_artist:42:main:other', 99, array() ), 'Malformed owned ref fails closed' );
	$same( true, apply_filters( $use_ref, false, 'future-platform', 'ec_team_artist:42:main', 3, array() ), 'Authorization is platform-neutral' );
	foreach ( array( true, false ) as $allowed ) {
		$same( $allowed, apply_filters( $use_owner, $allowed, 'external', 42, 'main', 3 ), 'Foreign owner policy is preserved' );
		$same( $allowed, apply_filters( $use_ref, $allowed, 'instagram', 'external:42:main', 3, array() ), 'Foreign ref policy is preserved' );
		$same( $allowed, apply_filters( $use_ref, $allowed, 'instagram', '', 3, array() ), 'Legacy site policy is preserved' );
	}
	$same( array(), ec_socials_team_accounts( 'venue', 42 ), 'No provider is safe' );
	$error = apply_filters( $connect, true, 'instagram', 'ec_team_venue:42:main' );
	$same( 'ec_socials_account_listing_unavailable', $error->code ?? null, 'Connecting without the upstream listing contract fails closed' );
	$provider = new class() {
		public array $scopes = array();

		public function list_named_accounts( string $owner_type, int $owner_id ): array {
			return $this->scopes[ $owner_type . ':' . $owner_id ] ?? array();
		}
	};
	$auth::$providers = array( 'instagram' => $provider );
	$ref              = 'ec_team_venue:42:main';
	$same( 1, ec_socials_team_quota( 'account', 'venue', 42 ), 'Free account quota' );
	$same( 1, ec_socials_team_quota( 'campaign', 'venue', 42 ), 'Free campaign quota' );
	$same( true, apply_filters( $connect, true, 'instagram', $ref ), 'First account fits' );
	$provider->scopes['ec_team_venue:42'] = array( 'main' => array( 'access_token' => 'never-return-this' ) );
	$same( array( array( 'platform' => 'instagram', 'name' => 'main', 'account_ref' => $ref ) ), ec_socials_team_accounts( 'venue', 42 ), 'Account API exposes no credentials' );
	$same( array(), ec_socials_team_accounts( 'artist', 42 ), 'Same ID on another type owns no accounts' );
	$same( 1, ec_socials_team_account_usage( 'venue', 42 ), 'Connected account count' );
	$same( true, apply_filters( $connect, true, 'instagram', $ref ), 'Reconnect does not take a slot' );
	$error = apply_filters( $connect, true, 'instagram', 'ec_team_venue:42:second' );
	$same( 403, $error->data['status'] ?? null, 'Second account is forbidden' );
	$same( $error, apply_filters( $connect, $error, 'instagram', $ref ), 'Earlier quota denial is preserved' );
	$auth::$providers['other-platform'] = $provider;
	$error = apply_filters( $connect, true, 'other-platform', 'ec_team_venue:42:second' );
	$same( 403, $error->data['status'] ?? null, 'The account allowance is shared across platforms' );
	unset( $auth::$providers['other-platform'] );

	$GLOBALS['ec_socials_test_blog']            = 1;
	$GLOBALS['ec_socials_test_network_options'] = array();
	$option                                     = EC_SOCIALS_KEYWORD_DM_OPTION;
	$configs                                    = array(
		array( 'account' => $ref, 'media_id' => '18156940360540724', 'enabled' => true, 'template' => 'not owned here' ),
		array( 'account' => $ref, 'media_id' => '2', 'enabled' => false ),
		array( 'media_id' => '3', 'enabled' => true ),
	);
	$media                                      = $configs[0]['media_id'];
	$same( true, apply_filters( $enable, true, 'instagram', $ref, $media ), 'First campaign fits' );
	do_action( 'add_option_' . $option, $option, $configs );
	$same( 1, ec_socials_team_campaign_usage( 'venue', 42 ), 'Only enabled team campaigns count' );
	$same( 2, count( ec_socials_team_campaigns( 'venue', 42 )[1] ), 'Mapping excludes legacy site campaigns' );
	$same( array( 'account_ref' => $ref, 'media_id' => $media, 'enabled' => true ), ec_socials_team_campaigns( 'venue', 42 )[1][ $ref . ':' . $media ], 'Mapping contains no campaign config' );
	$same( 0, ec_socials_team_campaign_usage( 'promoter', 42 ), 'No campaign quota leakage between team types' );
	$same( true, apply_filters( $enable, true, 'instagram', $ref, $media ), 'Editing an active campaign does not need a slot' );
	$error = apply_filters( $enable, true, 'instagram', $ref, '2' );
	$same( 403, $error->data['status'] ?? null, 'Second active campaign is forbidden' );
	$GLOBALS['ec_socials_test_blog'] = 2;
	$error                           = apply_filters( $enable, true, 'instagram', $ref, $media );
	$same( 403, $error->data['status'] ?? null, 'Campaign quota applies across blogs' );
	$GLOBALS['ec_socials_test_blog'] = 1;
	$disabled                       = $configs;
	$disabled[0]['enabled']          = false;
	do_action( 'update_option_' . $option, $configs, $disabled, $option );
	$same( true, apply_filters( $enable, true, 'instagram', $ref, '2' ), 'Disabling frees a slot' );
	do_action( 'update_option_' . $option, $disabled, $configs, $option );
	$repository::$rows['venue'][] = array( 'term' => 42, 'user_id' => 12, 'status' => 'paused' );
	$same( 1, ec_socials_team_quota( 'campaign', 'venue', 42 ), 'Paused supporter does not unlock the team' );
	$repository::$rows['venue'][] = array( 'term' => 42, 'user_id' => 12, 'status' => 'active' );
	$same( 0, ec_socials_team_quota( 'account', 'venue', 42 ), 'Active supporter unlocks accounts' );
	$same( 0, ec_socials_team_quota( 'campaign', 'venue', 42 ), 'Active supporter unlocks campaigns' );
	$same( true, apply_filters( $connect, true, 'instagram', 'ec_team_venue:42:second' ), 'Supporter can add accounts' );
	$same( true, apply_filters( $enable, true, 'instagram', $ref, '2' ), 'Supporter can add active campaigns' );
	$GLOBALS['ec_socials_test_options'][1][ $option ] = $configs;
	do_action( 'delete_option', $option );
	unset( $GLOBALS['ec_socials_test_options'][1][ $option ] );
	do_action( 'delete_option_' . $option, $option );
	$same( array(), ec_socials_team_campaigns( 'venue', 42 ), 'Deleting the config option clears ownership' );

	add_filter( 'ec_socials_team_quota', static fn( $quota, $kind, $type, $id ) => 'account' === $kind && 'promoter' === $type && 42 === $id ? 2 : $quota, 10, 4 );
	$same( 2, ec_socials_team_quota( 'account', 'promoter', 42 ), 'Quota is filterable by kind and owner' );
}

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	$assertions = 0;
	ec_socials_test_contract(
		static function ( $expected, $actual, string $message ) use ( &$assertions ): void {
			if ( $expected !== $actual ) {
				throw new RuntimeException( $message . ': got ' . var_export( $actual, true ) );
			}
			++$assertions;
		}
	);
	echo 'Socials contract: ' . $assertions . " assertions passed.\n";
}
