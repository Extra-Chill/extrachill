import { introductionBio } from '../../src/blocks/artist-creator/introduction-bio';

describe( 'artist introduction bio', () => {
	it( 'uses edited text and unique links as safe profile markup', () => {
		expect(
			introductionBio(
				'Band <3',
				'https://example.com/music?a=1&b=2\nhttps://example.com/music?a=1&b=2'
			)
		).toBe(
			'Band &lt;3\n\n<a href="https://example.com/music?a=1&amp;b=2">https://example.com/music?a=1&amp;b=2</a>'
		);
	} );

	it( 'allows clearing both fields and rejects non-web links', () => {
		expect( introductionBio( ' ', '\n' ) ).toBe( '' );
		expect( () => introductionBio( '', 'javascript:alert(1)' ) ).toThrow();
	} );
} );
