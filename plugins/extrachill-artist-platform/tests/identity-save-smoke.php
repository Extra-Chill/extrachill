<?php
/**
 * Regression smoke test for identity pushes across artist and Link Page saves.
 *
 * @package ExtraChillArtistPlatform
 */

define( 'EC_TEST_ARTIST_IDENTITY_SAVE', true );
require __DIR__ . '/fixtures/combined-runtime-smoke.php';

/** The fixture only saves ordinary posts, not revisions. */
function wp_is_post_revision() {
	return false;
}

/** The fixture only saves ordinary posts, not autosaves. */
function wp_is_post_autosave() {
	return false;
}

/** Verify the outcome, including snapshot refreshes queued during the save. */
function ec_assert_identity_save( $result, $page_id, $title, $action_offset ) {
	\ExtraChillArtistPlatform\Artist_Link_Pages::flush_refreshes();
	if ( is_wp_error( $result ) || false === $result ) {
		throw new RuntimeException( 'Save failed: ' . esc_html( $title ) );
	}
	foreach ( array_slice( $GLOBALS['ec_test']['fired_actions'], $action_offset ) as $action ) {
		if ( 'ec_artist_link_page_identity_push_failed' === $action[0] ) {
			throw new RuntimeException( esc_html( $title . ': ' . $action[1][1]->get_error_code() ) );
		}
	}
	$persistence = ec_read_link_page_persistence( $page_id );
	if ( 1 !== $GLOBALS['identity_push_attempts'] || is_wp_error( $persistence ) || 'Combined Artist' !== $persistence['display_title'] || 56 !== $persistence['profile_image_id'] ) {
		throw new RuntimeException( 'Expected one schema sync and unchanged page content for ' . esc_html( $title ) );
	}
	unset( $GLOBALS['identity_push_attempts'] );
}

if ( is_wp_error( $created ) ) {
	throw new RuntimeException( 'Failed to provision the artist Link Page.' );
}

$saved = ec_artist_save_link_page_fields( $created, array( 'profile_image_id' => 56 ) );
if ( is_wp_error( $saved ) ) {
	throw new RuntimeException( 'Failed to set the Link Page image.' );
}

// The test runtime omits Core's post-meta hooks; the thumbnail stub emits
// the deletion hook for this scenario so an intermediate push is observable.
update_post_meta( 20, '_thumbnail_id', 55 );
$action_offset                     = count( $GLOBALS['ec_test']['fired_actions'] );
$GLOBALS['identity_push_attempts'] = 0;
$result                            = extrachill_artist_platform_ability_update_artist(
	array(
		'artist_id'        => 20,
		'name'             => 'Ability rename',
		'profile_image_id' => 0,
	)
);
ec_assert_identity_save( $result, $created, 'Ability rename', $action_offset );

$action_offset                     = count( $GLOBALS['ec_test']['fired_actions'] );
$GLOBALS['identity_push_attempts'] = 0;
$result                            = ec_handle_artist_profile_save( 20, array( 'post_title' => 'Profile editor rename' ) );
ec_assert_identity_save( $result, $created, 'Profile editor rename', $action_offset );

// The runtime's wp_update_post() stub doesn't emit the native save hook.
wp_update_post(
	array(
		'ID'         => 20,
		'post_title' => 'Classic editor rename',
	)
);
$action_offset                     = count( $GLOBALS['ec_test']['fired_actions'] );
$GLOBALS['identity_push_attempts'] = 0;
do_action( 'save_post_artist_profile', 20, get_post( 20 ) );
ec_assert_identity_save( true, $created, 'Classic editor rename', $action_offset );

// Change the owner without changing the page, then save through the REST provider.
wp_update_post(
	array(
		'ID'         => 20,
		'post_title' => 'Link Page identity pull',
	)
);
$action_offset                     = count( $GLOBALS['ec_test']['fired_actions'] );
$GLOBALS['identity_push_attempts'] = 0;
$result                            = ec_save_link_page( $created, array( 'bio' => 'Updated page bio' ) );
ec_assert_identity_save( $result, $created, 'Link Page identity pull', $action_offset );

echo "Artist identity save smoke passed.\n";
