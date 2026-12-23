<?php
/**
 * Entry QR validation and temporary permission boundary tests.
 *
 * The network's real QR ability is public, so these tests deny it through
 * core's permission filter to prove the entry's own grant is what opens it.
 *
 * @package ExtraChillContentBlocks
 */

require_once dirname( __DIR__ ) . '/support/PhotoContestTestCase.php';

class PhotoContestEntryQrTest extends PhotoContestTestCase {

	private const QR = 'extrachill/generate-qr-code';

	private int $post_id;
	private int $entry_id;

	/** @var array<int,mixed> Inputs that reached the QR generator. */
	private array $qr_inputs = array();

	public function set_up() {
		parent::set_up();
		$this->post_id = $this->createContestPost();
		$this->setBlocks( $this->post_id, array( $this->contestBlock(), $this->contestBlock( array( 'contestId' => 'other' ) ) ) );
		$this->entry_id  = $this->createEntry( $this->post_id );
		$this->qr_inputs = array();
		add_filter( 'wp_ability_permission_result', static fn( $allowed, $name ) => self::QR === $name ? false : $allowed, 1, 2 );
		add_action( 'wp_before_execute_ability', array( $this, 'record_qr_input' ), 10, 2 );
	}

	/** Record what the QR generator was asked for. */
	public function record_qr_input( $name, $input ): void {
		if ( self::QR === $name ) {
			$this->qr_inputs[] = $input;
		}
	}

	/** Count the callbacks that can change an ability permission. */
	private function permission_filters(): int {
		return array_sum( array_map( 'count', $GLOBALS['wp_filter']['wp_ability_permission_result']->callbacks ?? array() ) );
	}

	private function execute( array $overrides = array() ) {
		return wp_get_ability( 'extrachill/photo-contest-entry-qr' )->execute(
			array_merge(
				array(
					'post_id'    => $this->post_id,
					'contest_id' => self::CONTEST_ID,
					'entry_id'   => $this->entry_id,
				),
				$overrides
			)
		);
	}

	public function test_valid_entry_and_scoped_grant(): void {
		$url     = add_query_arg( 'entry', $this->entry_id, get_permalink( $this->post_id ) );
		$qr      = wp_get_ability( self::QR );
		$before  = $this->permission_filters();
		$checked = false;
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ) use ( $qr, &$checked ) {
				if ( self::QR !== $name ) {
					return;
				}
				$this->assertFalse( $qr->check_permissions( array( 'url' => 'https://example.org/arbitrary' ) ) );
				$this->assertFalse( apply_filters( 'wp_ability_permission_result', false, 'other/ability', $input ) );
				$this->assertFalse( apply_filters( 'wp_ability_permission_result', false, self::QR, null ) );
				$checked = true;
			},
			10,
			2
		);

		$result = $this->execute( array( 'url' => 'https://ignored.example' ) );

		$this->assertTrue( $checked, 'The grant was inspected while it was active.' );
		$this->assertSame(
			array(
				array(
					'url'  => $url,
					'size' => 600,
				),
			),
			$this->qr_inputs
		);
		$this->assertSame( array( 'image', 'mime_type' ), array_keys( $result ) );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertStringStartsWith( "\x89PNG", base64_decode( $result['image'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The ability returns base64 image bytes.
		$this->assertFalse( $qr->check_permissions( array( 'url' => $url ) ) );
		$this->assertSame( $before, $this->permission_filters() );
		$meta = wp_get_ability( 'extrachill/photo-contest-entry-qr' )->get_meta();
		$this->assertFalse( $meta['show_in_rest'] );
		$this->assertTrue( $meta['annotations']['readonly'] );
	}

	public function test_hidden_invalid_and_wrong_contest_entries_are_rejected(): void {
		foreach ( array( array( 'entry_id' => 99999 ), array( 'entry_id' => $this->post_id ), array( 'contest_id' => 'other' ), array( 'post_id' => 99999 ) ) as $input ) {
			$error = $this->execute( $input );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 404, $error->get_error_data()['status'] );
		}
		extrachill_content_blocks_photo_contest_set_entry_hidden( $this->entry_id, true );
		$this->assertSame( 404, $this->execute()->get_error_data()['status'] );
		$this->assertSame( 400, $this->execute( array( 'entry_id' => 0 ) )->get_error_data()['status'] );
		$this->assertSame( array(), $this->qr_inputs, 'Invalid entry must not invoke QR generator.' );
	}

	public function test_filter_is_removed_on_returned_error_and_exception(): void {
		$before = $this->permission_filters();
		foreach ( array( 'error', 'exception', 'malformed' ) as $mode ) {
			$granted = 0;
			$fail    = function ( $pre, $name ) use ( $mode, $before, &$granted ) {
				if ( self::QR !== $name ) {
					return $pre;
				}
				$granted = $this->permission_filters() - $before;
				if ( 'exception' === $mode ) {
					throw new RuntimeException( 'render failed' );
				}
				return 'error' === $mode ? new WP_Error( 'render_failed', 'failed' ) : array();
			};
			add_filter( 'wp_pre_execute_ability', $fail, 10, 2 );
			$this->assertSame( 503, $this->execute()->get_error_data()['status'], $mode );
			remove_filter( 'wp_pre_execute_ability', $fail, 10 );
			$this->assertSame( 1, $granted, 'The grant was active when the generator failed.' );
			$this->assertSame( $before, $this->permission_filters(), $mode );
		}
	}

	public function test_missing_generator_is_status_coded(): void {
		$registry  = WP_Abilities_Registry::get_instance();
		$abilities = new ReflectionProperty( $registry, 'registered_abilities' );
		$all       = $abilities->getValue( $registry );
		wp_unregister_ability( self::QR );
		try {
			$error = $this->execute();
		} finally {
			$abilities->setValue( $registry, $all );
		}
		$this->assertSame( 503, $error->get_error_data()['status'] );
		$this->assertSame( 'qr_unavailable', $error->get_error_code() );
	}

	public function test_qr_is_generated_once_then_served_from_cache(): void {
		$first  = $this->execute();
		$second = $this->execute();
		$this->assertIsArray( $first );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->qr_inputs );
	}
}
