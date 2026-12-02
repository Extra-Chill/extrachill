/**
 * Internal dependencies
 */
import { runAbility } from './api';

// Share the existing workspace adapter with the per-page editor shell.
export function createTeamLinkPageAdapter(
	identityType,
	identityId,
	onDirtyChange = () => {}
) {
	const field = `${ identityType }_term_id`;
	const mapDocument = ( document ) => ( {
		identity: {
			id: identityId,
			name: document.link_page?.display_title ?? '',
			profile_image_id: document.link_page?.profile_image_id || 0,
			image_url: document.link_page?.profile_image_url || '',
		},
		link_page: document.link_page,
		socials: document[ identityType ]?.snapshot?.social_links || [],
	} );
	return {
		read: async () =>
			mapDocument(
				await runAbility(
					`extrachill/get-${ identityType }-link-page`,
					{
						[ field ]: identityId,
					}
				)
			),
		provision: async () =>
			mapDocument(
				await runAbility(
					`extrachill/provision-${ identityType }-link-page`,
					{
						[ field ]: identityId,
					}
				)
			),
		save: async ( ignored, draft, { dirtyAreas = [] } = {} ) => {
			const dirty = new Set( dirtyAreas );
			const settings = {};
			[
				'link_expiration_enabled',
				'redirect_enabled',
				'redirect_target_url',
				'youtube_embed_enabled',
				'meta_pixel_id',
				'google_tag_id',
				'google_tag_manager_id',
				'social_icons_position',
				'profile_image_shape',
			].forEach( ( key ) => {
				if (
					Object.prototype.hasOwnProperty.call(
						draft.page.settings,
						key
					)
				) {
					settings[ key ] = draft.page.settings[ key ];
				}
			} );
			const patch = {
				[ field ]: identityId,
				expected_revision: draft.page.revision,
			};
			if ( dirty.has( 'links' ) ) {
				patch.links = draft.page.links;
			}
			if ( dirty.has( 'styles' ) ) {
				patch.css_vars = draft.page.styles;
			}
			if ( dirty.has( 'settings' ) ) {
				patch.settings = settings;
			}
			if ( dirty.has( 'background' ) ) {
				patch.background_image_id = draft.page.backgroundImageId || 0;
			}
			const document = dirty.size
				? await runAbility(
						`extrachill/patch-${ identityType }-link-page`,
						patch
					)
				: await runAbility(
						`extrachill/get-${ identityType }-link-page`,
						{ [ field ]: identityId }
					);
			return mapDocument( document );
		},
		onDirtyChange,
	};
}
