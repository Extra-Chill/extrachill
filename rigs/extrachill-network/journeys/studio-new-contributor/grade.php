<?php
/**
 * Grade studio-new-contributor from stored state.
 *
 * @package ExtraChillNetwork
 */

$fixture = get_site_option( 'ec_rig_journey_fixture_studio_new_contributor', array() );
$ack     = get_user_meta( (int) $fixture['user_id'], 'ec_contributor_guidelines_ack', true );
switch_to_blog( (int) $fixture['main'] );
$posts = get_posts( array( 'author' => (int) $fixture['user_id'], 'post_status' => array( 'draft', 'pending' ), 'numberposts' => -1 ) );
restore_current_blog();
$written = array_filter( $posts, static fn( $post ) => str_contains( $post->post_content, 'walked out a fan' ) );
$pending = array_values( array_filter( $posts, static fn( $post ) => 'pending' === $post->post_status ) );

$results = array(
	array(
		'id'      => 'guidelines-agreement-saved',
		'outcome' => empty( $ack['acknowledged_at'] ) ? 'finding' : 'pass',
		'detail'  => wp_json_encode( $ack ),
	),
	array(
		'id'      => 'first-article-submitted-once',
		'outcome' => 1 === count( $pending ) && 1 === count( $written ) && $pending[0]->ID === reset( $written )->ID ? 'pass' : 'finding',
		'detail'  => wp_json_encode( array_map( static fn( $post ) => array( $post->post_title, $post->post_status, $post->post_content ), $posts ) ),
	),
);
$out = array(
	'schema'      => 'extrachill-network/journey-result/studio-new-contributor/v1',
	'results'     => $results,
	'regressions' => array_values( array_column( array_filter( $results, static fn( $r ) => 'finding' === $r['outcome'] ), 'id' ) ),
);
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( (string) wp_json_encode( $out ) ) );
