<?php
/**
 * Studio transcription results, saved as drafts on the main site.
 *
 * POST /extrachill/v1/transcribe/callback
 * POST /extrachill/v1/transcribe/draft
 *
 * The transcription service posts to the first route and the team member's
 * browser to the second. extrachill-studio owns the authorization and handlers
 * (inc/transcription/callback.php and inc/transcription/persist.php).
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_studio_transcription_routes' );

/** Register both routes where Studio, which runs only on some sites, is loaded. */
function extrachill_api_register_studio_transcription_routes() {
	if ( ! function_exists( 'ec_studio_transcription_handle_callback' ) ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/transcribe/callback',
		array(
			'methods'             => 'POST',
			'callback'            => 'ec_studio_transcription_handle_callback',
			// The handler verifies the service's signed bearer token and answers 401 or 403 itself.
			'permission_callback' => '__return_true',
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/transcribe/draft',
		array(
			'methods'             => 'POST',
			'callback'            => 'ec_studio_transcription_handle_persist',
			'permission_callback' => 'ec_studio_transcription_persist_permission_check',
			'args'                => array(
				'job_id'     => array(
					'type'     => 'string',
					'required' => true,
				),
				'transcript' => array(
					'type'     => 'string',
					'required' => true,
				),
				'filename'   => array(
					'type'     => 'string',
					'required' => false,
				),
			),
		)
	);
}
