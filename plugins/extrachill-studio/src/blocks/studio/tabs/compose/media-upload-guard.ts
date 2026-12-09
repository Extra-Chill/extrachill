/**
 * Compose Media Library guard.
 *
 * Closes the one image path the cross-site apiFetch middleware cannot see
 * (Extra-Chill/extrachill#2433).
 *
 * Compose posts are born on main extrachill.com (blog 1). The middleware in
 * `cross-site-middleware.ts` gets them there by rewriting `/wp/v2/media*` apiFetch
 * calls onto the Studio compose proxy. The `wp.media` Media Library modal
 * does not use apiFetch. It uploads with plupload to
 * `/wp-admin/async-upload.php` and browses through
 * `admin-ajax.php?action=query-attachments`, both on the LOCAL Studio site
 * (blog 12). Images added through the modal therefore landed in Studio's media
 * library, and the image blocks pointed at attachment IDs that do not exist on
 * main.
 *
 * The modal is offered because Studio grants `hasUploadPermissions`, so
 * Blocks Everywhere calls `wp_enqueue_media()` and registers
 * `addFilter( 'editor.MediaUpload', 'blocks-everywhere/media-upload', ... )`
 * with the `@wordpress/media-utils` `MediaUpload` component, which wraps
 * `wp.media`. That filter drives the "Media Library" button in
 * `MediaPlaceholder` and "Open Media Library" in `MediaReplaceFlow`.
 *
 * This guard adds a later `editor.MediaUpload` filter (priority 100, after
 * Blocks Everywhere's default 10, whatever the registration order) that
 * returns a component rendering `null`. With no `MediaUpload`, the editor
 * hides those buttons. Every remaining image path goes through apiFetch,
 * which the middleware proxies to main:
 * the Upload button, drag-and-drop, gallery multi-upload through
 * `settings.mediaUpload`, and the inserter Media tab (`GET /wp/v2/media`).
 *
 * Installed once per page from the Compose pane's mount path and never
 * removed. On Studio the block editor exists only for Compose, so no other
 * editor needs the modal. Blocks Everywhere is a generic layer and is left
 * untouched.
 */

/**
 * WordPress dependencies
 */
import * as wpHooks from '@wordpress/hooks';

/** Filter hook that supplies the editor's MediaUpload component. */
export const MEDIA_UPLOAD_FILTER = 'editor.MediaUpload';

/** Namespace for the guard's filter callback. */
export const MEDIA_UPLOAD_GUARD_NAMESPACE =
	'extrachill-studio/compose-media-upload';

/**
 * Priority later than the default 10 that Blocks Everywhere uses, so the guard
 * runs last and its return value wins.
 */
export const MEDIA_UPLOAD_GUARD_PRIORITY = 100;

/** Minimal hooks surface the guard needs (real `wp.hooks` or `createHooks()`). */
export interface MediaUploadGuardHooks {
	addFilter: typeof wpHooks.addFilter;
	hasFilter: typeof wpHooks.hasFilter;
}

/**
 * MediaUpload replacement that renders nothing, so the `wp.media` Media
 * Library button never appears.
 *
 * @return Always null.
 */
export function DisabledMediaUpload(): null {
	return null;
}

/**
 * Install the Compose Media Library guard (idempotent).
 *
 * @param hooks Hooks instance to register on. Defaults to `@wordpress/hooks`,
 *              which the dependency-extraction build maps to `wp.hooks`, the
 *              same instance Blocks Everywhere and the block editor use.
 * @return True when the filter was added by this call, false if it was
 *         already present.
 */
export function installComposeMediaUploadGuard(
	hooks: MediaUploadGuardHooks = wpHooks
): boolean {
	if ( hooks.hasFilter( MEDIA_UPLOAD_FILTER, MEDIA_UPLOAD_GUARD_NAMESPACE ) ) {
		return false;
	}
	hooks.addFilter(
		MEDIA_UPLOAD_FILTER,
		MEDIA_UPLOAD_GUARD_NAMESPACE,
		() => DisabledMediaUpload,
		MEDIA_UPLOAD_GUARD_PRIORITY
	);
	return true;
}
