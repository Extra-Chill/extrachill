/** Most genres one artist profile can carry (matches the ability schema). */
export const MAX_GENRES = 3;

const parseGenres = ( value ) =>
	String( value || '' )
		.split( ',' )
		.map( ( genre ) => genre.trim() )
		.filter( Boolean );

/**
 * Message for a genre list that is too long to save, or an empty string.
 *
 * @param {string} value Comma-separated genres.
 */
export const genreLimitError = ( value ) => {
	const count = parseGenres( value ).length;
	return count > MAX_GENRES
		? `You listed ${ count } genres. Keep up to three, then save again.`
		: '';
};

/**
 * Message naming genres that were not saved, or an empty string.
 *
 * @param {string[]} unrecognized Values the genre vocabulary did not accept.
 * @param {string[]} options      Accepted genre names.
 */
export const unrecognizedGenresMessage = ( unrecognized, options = [] ) => {
	if ( ! Array.isArray( unrecognized ) || ! unrecognized.length ) {
		return '';
	}
	const choices = options.length ? ` Choose from: ${ options.join( ', ' ) }.` : '';
	return `Genres not recognized, so not saved: ${ unrecognized.join( ', ' ) }.${ choices }`;
};

/**
 * Update-artist request body. Image IDs are integers; 0 means no image.
 *
 * @param {Object} formState Info form state.
 */
export const buildArtistPayload = ( formState ) => ( {
	name: formState.name,
	bio: formState.bio,
	...( formState.localScene ? { local_scene: formState.localScene } : {} ),
	genres: parseGenres( formState.genres ),
	performer_kind: formState.performerKind,
	profile_image_id: Number( formState.profileImageId ) || 0,
	header_image_id: Number( formState.headerImageId ) || 0,
} );
