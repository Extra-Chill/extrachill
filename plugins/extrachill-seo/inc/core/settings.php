<?php
/**
 * Network Settings
 *
 * Stores and retrieves Extra Chill SEO network settings (site options).
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const EC_SEO_OPTION_DEFAULT_OG_IMAGE_ID = 'extrachill_seo_default_og_image_id';

function ec_seo_get_default_og_image_id() {
	return (int) get_site_option( EC_SEO_OPTION_DEFAULT_OG_IMAGE_ID, 0 );
}

function ec_seo_set_default_og_image_id( $attachment_id ) {
	update_site_option( EC_SEO_OPTION_DEFAULT_OG_IMAGE_ID, (int) $attachment_id );
}

function ec_seo_get_indexnow_key() {
	$settings = get_option( 'datamachine_settings', array() );

	return isset( $settings['indexnow_api_key'] ) ? (string) $settings['indexnow_api_key'] : '';
}

function ec_seo_set_indexnow_key( $key ) {
	$settings                     = get_option( 'datamachine_settings', array() );
	$settings['indexnow_api_key'] = (string) $key;
	$settings['indexnow_enabled'] = '' !== (string) $key;

	// Data Machine invalidates its settings cache on update_option_datamachine_settings.
	update_option( 'datamachine_settings', $settings );
}

function ec_seo_is_indexnow_enabled() {
	$settings = get_option( 'datamachine_settings', array() );

	return ! empty( $settings['indexnow_enabled'] );
}
