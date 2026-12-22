/* global describe, it, expect, beforeEach */
/**
 * WordPress dependencies
 */
import * as wpHooks from '@wordpress/hooks';
/**
 * Internal dependencies
 */
import {
	DisabledMediaUpload,
	MEDIA_UPLOAD_FILTER,
	MEDIA_UPLOAD_GUARD_NAMESPACE,
	installComposeMediaUploadGuard,
} from './media-upload-guard';

function FakeMediaUpload() {
	return 'wp.media modal';
}

function registerBlocksEverywhereFilter( hooks ) {
	hooks.addFilter(
		MEDIA_UPLOAD_FILTER,
		'blocks-everywhere/media-upload',
		() => FakeMediaUpload
	);
}

function countGuardFilters( hooks ) {
	const handlers = hooks.filters[ MEDIA_UPLOAD_FILTER ]?.handlers ?? [];
	return handlers.filter(
		( handler ) => handler.namespace === MEDIA_UPLOAD_GUARD_NAMESPACE
	).length;
}

describe( 'installComposeMediaUploadGuard', () => {
	let hooks;

	beforeEach( () => {
		hooks = wpHooks.createHooks();
	} );

	it( 'wins when Blocks Everywhere registers its MediaUpload filter first', () => {
		registerBlocksEverywhereFilter( hooks );
		installComposeMediaUploadGuard( hooks );

		const component = hooks.applyFilters( MEDIA_UPLOAD_FILTER, () => null );
		expect( component ).toBe( DisabledMediaUpload );
		expect( component() ).toBeNull();
	} );

	it( 'wins when Blocks Everywhere registers its MediaUpload filter later', () => {
		installComposeMediaUploadGuard( hooks );
		registerBlocksEverywhereFilter( hooks );

		expect( hooks.applyFilters( MEDIA_UPLOAD_FILTER, () => null ) ).toBe(
			DisabledMediaUpload
		);
	} );

	it( 'registers a single filter when installed twice', () => {
		expect( installComposeMediaUploadGuard( hooks ) ).toBe( true );
		expect( installComposeMediaUploadGuard( hooks ) ).toBe( false );
		expect( countGuardFilters( hooks ) ).toBe( 1 );
	} );

	it( 'installs on the shared @wordpress/hooks instance by default', () => {
		registerBlocksEverywhereFilter( wpHooks );
		installComposeMediaUploadGuard();
		installComposeMediaUploadGuard();

		expect( wpHooks.applyFilters( MEDIA_UPLOAD_FILTER, () => null ) ).toBe(
			DisabledMediaUpload
		);
		expect( countGuardFilters( wpHooks ) ).toBe( 1 );
	} );
} );
