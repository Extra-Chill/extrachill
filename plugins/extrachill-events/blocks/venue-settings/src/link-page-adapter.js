/**
 * Internal dependencies
 */
import { createTeamLinkPageAdapter } from './team-link-page-adapter';

if (
	document.getElementById( 'ec-link-page-edit-root' ) &&
	window.ExtraChillLinkPageEditor
) {
	for ( const type of [ 'venue', 'promoter' ] ) {
		window.ExtraChillLinkPageEditor.registerAdapter(
			`extrachill-events-${ type }`,
			{
				read: ( id ) => createTeamLinkPageAdapter( type, id ).read(),
				save: ( id, draft, options ) =>
					createTeamLinkPageAdapter( type, id ).save(
						id,
						draft,
						options
					),
			}
		);
	}
}
