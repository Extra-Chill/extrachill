<?php
/**
 * Public voice contract of the topic and reply write abilities.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Validates and executes the registered abilities with a real managed artist. */
class PublicVoiceContractTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}
	use MemberFixtures;

	private const ENVELOPE = array( 'reference', 'type', 'id', 'name', 'url', 'accountable_user_id', 'automated' );

	/** @var int Publishing member. */
	private int $member;

	/** Sites this class needs. */
	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'artist' );
	}

	/** Create the table artist teams are stored in. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
	}

	/** Sign in a member who may publish. */
	public function set_up(): void {
		$this->set_up_community_site();
		$this->member = $this->member( 'Publisher' );
		wp_set_current_user( $this->member );
	}

	/**
	 * Write abilities with an input that satisfies everything but the voice.
	 *
	 * @return array<string,array{string,array,bool}> Ability, input and whether an empty voice clears.
	 */
	public static function write_abilities(): array {
		return array(
			'create topic' => array(
				'extrachill/community-create-topic',
				array(
					'forum_id' => 10,
					'title'    => 'Topic',
					'content'  => 'Body',
				),
				false,
			),
			'create reply' => array(
				'extrachill/community-create-reply',
				array(
					'topic_id' => 20,
					'content'  => 'Body',
				),
				false,
			),
			'update topic' => array(
				'extrachill/community-update-topic',
				array(
					'topic_id' => 20,
					'content'  => 'Body',
				),
				true,
			),
			'update reply' => array(
				'extrachill/community-update-reply',
				array(
					'reply_id' => 21,
					'content'  => 'Body',
				),
				true,
			),
		);
	}

	/**
	 * Canonical references pass, malformed ones fail, and only updates may clear.
	 *
	 * @dataProvider write_abilities
	 * @param string $name      Ability name.
	 * @param array  $input     Valid input without a voice.
	 * @param bool   $can_clear Whether an empty voice is accepted.
	 */
	public function test_voice_input( string $name, array $input, bool $can_clear ): void {
		$ability = wp_get_ability( $name );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->assertTrue( $ability->validate_input( $input + array( 'public_voice' => 'artist:101' ) ) );
		$this->assertWPError( $ability->validate_input( $input + array( 'public_voice' => 'artist:0' ) ) );

		$cleared = $ability->validate_input( $input + array( 'public_voice' => '' ) );
		if ( $can_clear ) {
			$this->assertTrue( $cleared );
		} else {
			$this->assertWPError( $cleared );
		}
	}

	/**
	 * The output declares null or one exact envelope.
	 *
	 * @dataProvider write_abilities
	 * @param string $name Ability name.
	 */
	public function test_voice_output_schema( string $name ): void {
		$voice = wp_get_ability( $name )->get_output_schema()['properties']['public_voice'];
		$this->assertSame( array( 'null', 'object' ), array_column( $voice['oneOf'], 'type' ) );
		$this->assertFalse( $voice['oneOf'][1]['additionalProperties'] );
		$this->assertSame( self::ENVELOPE, $voice['oneOf'][1]['required'] );
	}

	/** Posting as yourself returns a null voice that passes output validation. */
	public function test_personal_post_returns_a_null_voice(): void {
		$created = wp_get_ability( 'extrachill/community-create-topic' )->execute(
			array(
				'forum_id' => $this->create_forum(),
				'title'    => 'Topic',
				'content'  => 'Body',
			)
		);
		$this->assertNotWPError( $created );
		$this->assertNull( $created['public_voice'] );
	}

	/** Posting as a managed artist returns the envelope; an empty voice on update clears it. */
	public function test_managed_artist_voice_is_returned_and_cleared(): void {
		$artist = $this->artist_profile( 'Human Resources' );
		$this->join_artist( $artist, $this->member );
		$topic = $this->create_topic( $this->create_forum(), array( 'post_author' => $this->member ) );

		$created = wp_get_ability( 'extrachill/community-create-reply' )->execute(
			array(
				'topic_id'     => $topic,
				'content'      => 'Body',
				'public_voice' => 'artist:' . $artist,
			)
		);
		$this->assertNotWPError( $created );
		$voice = $created['public_voice'];
		$this->assertSame( self::ENVELOPE, array_keys( $voice ) );
		$this->assertSame( array( 'artist:' . $artist, 'artist', $artist, 'Human Resources' ), array( $voice['reference'], $voice['type'], $voice['id'], $voice['name'] ) );
		$this->assertSame( $this->member, $voice['accountable_user_id'] );
		$this->assertFalse( $voice['automated'] );

		$replies = get_posts(
			array(
				'post_type'   => bbp_get_reply_post_type(),
				'post_parent' => $topic,
				'fields'      => 'ids',
			)
		);
		$this->assertCount( 1, $replies );
		$updated = wp_get_ability( 'extrachill/community-update-reply' )->execute(
			array(
				'reply_id'     => $replies[0],
				'content'      => 'Edited body',
				'public_voice' => '',
			)
		);
		$this->assertNotWPError( $updated );
		$this->assertNull( $updated['public_voice'] );
	}
}
