<?php
/**
 * Share destination URLs round-trip the plain-text title and the page URL (extrachill#97).
 *
 * A title containing "&" used to be HTML-escaped into the query string unencoded, so X, Reddit
 * and Email split the query at the ampersand and Bluesky shared a literal "&amp;".
 *
 * @package ExtraChill
 */

final class ShareUrlsTest extends WP_UnitTestCase {

	private const PAGE  = 'https://events.extrachill.com/events/wordpress-meetup-charleston-october-2026?view=full&utm_source=old&utm_medium=email&utm_campaign=old#details';
	private const PLAIN = 'Extra Chill & WordPress Meetup: "AI" Era';

	/** The page URL attributed to a destination. */
	private function attributed( string $destination ): string {
		return strtok( self::PAGE, '?' ) . '?view=full&utm_source=' . $destination . '&utm_medium=share&utm_campaign=share#details';
	}

	/** Decoded query arguments of a destination URL. */
	private function query( string $url ): array {
		parse_str( substr( $url, strpos( $url, '?' ) + 1 ), $args );
		return $args;
	}

	private function assert_round_trip( string $title, string $expected ): void {
		$urls = extrachill_share_urls( self::PAGE, $title );

		$this->assertSame( $this->attributed( 'native' ), $urls['native'] );
		$this->assertSame( $this->attributed( 'copy_link' ), $urls['copy_link'] );

		$queries = array(
			'twitter'  => array(
				'url'  => $this->attributed( 'twitter' ),
				'text' => $expected,
			),
			'reddit'   => array(
				'url'   => $this->attributed( 'reddit' ),
				'title' => $expected,
			),
			'email'    => array(
				'subject' => $expected,
				'body'    => 'Check out this: ' . $this->attributed( 'email' ),
			),
			'bluesky'  => array( 'text' => $expected . ' ' . $this->attributed( 'bluesky' ) ),
			'facebook' => array( 'u' => $this->attributed( 'facebook' ) ),
		);
		foreach ( $queries as $destination => $query ) {
			// Exact match: no missing, changed or stray arguments.
			$this->assertSame( $query, $this->query( $urls[ $destination ] ), $destination );
			$this->assertStringNotContainsString( '&amp;', $urls[ $destination ] );
			$this->assertStringNotContainsString( '&#', $urls[ $destination ] );
		}
	}

	/** @dataProvider titles */
	public function test_every_title_form_shares_the_same_plain_text( string $title ): void {
		$this->assert_round_trip( $title, self::PLAIN );
	}

	public static function titles(): array {
		return array(
			'plain'          => array( self::PLAIN ),
			'post_title'     => array( 'Extra Chill &amp; WordPress Meetup: &quot;AI&quot; Era' ),
			'with HTML tags' => array( 'Extra Chill &amp; <em>WordPress</em> Meetup: "AI" Era' ),
		);
	}

	public function test_a_texturized_post_title_shares_its_typographic_quotes(): void {
		// Only super admins may store a bare "&" on a network.
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		$title = get_the_title( self::factory()->post->create( array( 'post_title' => self::PLAIN ) ) );

		$this->assertSame( 'Extra Chill &#038; WordPress Meetup: &#8220;AI&#8221; Era', $title );
		$this->assert_round_trip( $title, "Extra Chill & WordPress Meetup: \u{201C}AI\u{201D} Era" );
	}

	public function test_email_stays_a_mailto_url(): void {
		$this->assertStringStartsWith( 'mailto:?', extrachill_share_urls( self::PAGE, self::PLAIN )['email'] );
	}
}
