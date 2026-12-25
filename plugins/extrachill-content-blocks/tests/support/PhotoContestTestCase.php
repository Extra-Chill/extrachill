<?php
/**
 * Base class for photo contest tests on real WordPress.
 *
 * @package ExtraChillContentBlocks
 */

require_once __DIR__ . '/NetworkSites.php';

/**
 * Contest posts hold real block markup, entries are real attachments, and
 * participants get real accounts on the community site.
 *
 * Two edges are answered here. PHP only accepts an HTTP upload in
 * wp_handle_upload(), so entry photos are written to the uploads directory
 * through the plugin's own storage filter. The newsletter ability calls Sendy,
 * so it is answered through core's `wp_pre_execute_ability` filter.
 */
abstract class PhotoContestTestCase extends WP_UnitTestCase {
	use NetworkSites;

	protected const CONTEST_ID = 'contest-1729000000000-123456';

	/** @var array<int,array{email:string,context:string}> Newsletter requests, in order. */
	protected array $subscriptions = array();

	/** @var array<int,array<string,mixed>> Participant events, in order. */
	protected array $participant_events = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::create_network_site( 'community' );
	}

	public static function tear_down_after_class() {
		self::remove_network_sites();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		$this->subscriptions      = array();
		$this->participant_events = array();
		add_filter( 'extrachill_content_blocks_photo_contest_store_photo', array( $this, 'store_photo' ), 10, 4 );
		add_filter( 'wp_pre_execute_ability', array( $this, 'answer_subscribe' ), 10, 3 );
		add_action( 'extrachill_content_blocks_photo_contest_participant', array( $this, 'record_participant' ), 1 );
	}

	public function tear_down() {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Store an entry photo as a real attachment. An earlier filter wins.
	 *
	 * @param int|WP_Error|null $stored       Earlier filter result.
	 * @param int               $post_id      Contest post ID.
	 * @param array             $file         Upload fields.
	 * @param string            $display_name Entrant name.
	 * @return int|WP_Error
	 */
	public function store_photo( $stored, $post_id, $file, $display_name ) {
		if ( null !== $stored ) {
			return $stored;
		}
		$bytes  = is_file( $file['tmp_name'] ) ? file_get_contents( $file['tmp_name'] ) : 'photo'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$upload = wp_upload_bits( $file['name'], null, $bytes );
		$this->assertFalse( $upload['error'] );
		return self::factory()->attachment->create_object(
			$upload['file'],
			$post_id,
			array(
				'post_mime_type' => $upload['type'],
				'post_title'     => $display_name,
			)
		);
	}

	/**
	 * Record a newsletter request instead of calling Sendy.
	 *
	 * @param mixed  $pre   Earlier short-circuit value.
	 * @param string $name  Ability name.
	 * @param mixed  $input Ability input.
	 * @return mixed
	 */
	public function answer_subscribe( $pre, $name, $input ) {
		if ( 'extrachill/subscribe' !== $name ) {
			return $pre;
		}
		$this->subscriptions[] = array(
			'email'   => $input['email'],
			'context' => $input['context'],
		);
		return array(
			'success' => true,
			'status'  => 'subscribed',
			'message' => 'Subscribed.',
		);
	}

	/**
	 * Record a participant event.
	 *
	 * @param array<string,mixed> $event Event payload.
	 */
	public function record_participant( $event ): void {
		$this->participant_events[] = $event;
	}

	/** Create a published contest post, with extra block attributes. */
	protected function createContestPost( array $attrs = array() ): int {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Test Photo Contest' ) );
		$this->setBlocks( $post_id, array( $this->contestBlock( $attrs ) ) );
		return $post_id;
	}

	/** Replace a post's content with serialized blocks. */
	protected function setBlocks( int $post_id, array $blocks ): void {
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( serialize_blocks( $blocks ) ),
			)
		);
	}

	/** Build a contest block. */
	protected function contestBlock( array $attrs = array() ): array {
		return array(
			'blockName'    => 'extrachill/photo-contest',
			'attrs'        => array_merge( array( 'contestId' => self::CONTEST_ID ), $attrs ),
			'innerBlocks'  => array(),
			'innerContent' => array(),
		);
	}

	/** Submit a valid entry, overriding any argument. */
	protected function submitEntry( int $post_id, array $overrides = array() ) {
		return extrachill_content_blocks_photo_contest_submit_entry(
			array_merge(
				array(
					'post_id'      => $post_id,
					'contest_id'   => self::CONTEST_ID,
					'email'        => 'ghoul@example.com',
					'display_name' => 'Ghoul Friend',
					'instagram'    => '@ghoulfriend',
					'honeypot'     => '',
					'file'         => array(
						'name'     => 'entry.jpg',
						'tmp_name' => '/tmp/phpXXXXXX',
						'size'     => 1024 * 1024,
						'error'    => 0,
					),
				),
				$overrides
			)
		);
	}

	/** Submit a valid entry and return its attachment ID. */
	protected function createEntry( int $post_id, string $email = 'ghoul@example.com' ): int {
		return (int) $this->submitEntry( $post_id, array( 'email' => $email ) )['entry']['id'];
	}

	/** Sign in a new user with a role; editors can moderate a contest. */
	protected function signIn( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}
}
