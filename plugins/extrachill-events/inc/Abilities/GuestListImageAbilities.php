<?php
/**
 * Guest list names from a photo or screenshot (extrachill#2175).
 *
 * A host uploads a photo of a paper list, or a screenshot a band texted, and
 * gets the names back. The image is read by Data Machine's AI engine with
 * the same file message the flyer step uses (`type: file`, `file_path`,
 * `mime_type`), but synchronously: the host has to see the names before
 * anything is added, and an ephemeral workflow job would only report them
 * after the page is gone.
 *
 * Every read is cleaned server-side: phone numbers, emails, links, and lines
 * with no name are dropped and never returned or stored. The uploaded image
 * is deleted as soon as it has been read, whether the read worked or not.
 *
 * By default the ability only reads. The door form shows the names in an
 * editable box and adds them through extrachill/add-guest-list-names when
 * the host taps Add names, so a bad read never goes straight onto the door.
 * Callers that pass `add: true` hand the cleaned names to the same bulk-add
 * path (extrachill_events_add_guest_list_names()).
 *
 * Authorized like extrachill/add-guest-list-names: the event's hosts only
 * (RsvpPassAbilities::can_manage_door_list()).
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GuestListImageAbilities {

	public const ABILITY = 'extrachill/add-guest-list-names-from-image';

	/** Largest photo or screenshot the door form accepts, in bytes. */
	public const MAX_BYTES = 10485760;

	/** Accepted extensions => MIME type. */
	public const MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
		'heic'         => 'image/heic',
		'heif'         => 'image/heif',
	);

	/** Most "+N" a single line is expanded to ("Jake +2" = Jake, Jake +1, Jake +2). */
	public const MAX_PLUS = 20;

	/** Longest line kept as a name; longer lines are notes, not names. */
	public const MAX_NAME_LENGTH = 80;

	public const PROMPT = <<<'PROMPT'
This image is a guest list for a show: a photo of a handwritten or printed list, or a screenshot of a text message.

Reply with only the guests' names, one name per line, in the order they appear. No numbering, no bullets, no headings, no commentary.

If a line shows more than one ticket or guest for one person (for example "x2", "2 tix", "+1", "and a friend"), write the name followed by a space and +N, where N is the number of extra people beyond that person. Two tickets is +1, three tickets is +2.

Leave out phone numbers, email addresses, links, prices, times, ticket numbers, and any other text that is not a person's name.

If you cannot read any names, reply with nothing.
PROMPT;

	private static bool $registered = false;

	/** @var callable(string, string): (string|\WP_Error) */
	private $reader;

	/** @var callable(string): bool */
	private $is_upload;

	/**
	 * @param callable|null $reader    Reads an image path + MIME type into raw text. Defaults to Data Machine's AI engine.
	 * @param callable|null $is_upload Whether a path is this request's PHP upload. Defaults to is_uploaded_file().
	 */
	public function __construct( ?callable $reader = null, ?callable $is_upload = null ) {
		$this->reader    = $reader ?? array( self::class, 'read_with_data_machine' );
		$this->is_upload = $is_upload ?? 'is_uploaded_file';
		if ( null === $reader && ! self::$registered && function_exists( 'add_action' ) ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			self::$registered = true;
		}
	}

	public function register(): void {
		// abilities-docs: extrachill/add-guest-list-names-from-image.
		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Add Guest List Names From Image', 'extrachill-events' ),
				'description'         => __( 'Host-only: read guest names from a photo or screenshot of a list (JPG, PNG, HEIC, or WebP, up to 10 MB). Returns the names, one per line, for the host to check. Phone numbers, emails, and other non-name text are dropped and never stored, and the image is deleted after reading. With add: true the names go through the same path as extrachill/add-guest-list-names.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'image'    => array(
							'type'        => 'object',
							'description' => __( 'Uploaded image file data from $_FILES (name, tmp_name, size, error).', 'extrachill-events' ),
						),
						'add'      => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'false (default): only read the names for review. true: also add them to the guest list.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'image' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'names'          => array( 'type' => 'string' ),
						'count'          => array( 'type' => 'integer' ),
						'added'          => array( 'type' => 'integer' ),
						'already_listed' => array( 'type' => 'integer' ),
						'not_added'      => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'permission' ),
				'meta'                => array(
					// Takes a $_FILES upload; the door form is the entry point.
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => false,
						'instructions' => __( 'Read first (add omitted), show the names to a person, then add the checked list with extrachill/add-guest-list-names.', 'extrachill-events' ),
					),
				),
			)
		);
	}

	/**
	 * Same authority as the other door list abilities.
	 *
	 * @param array $input Ability input.
	 * @return bool|\WP_Error
	 */
	public function permission( array $input ) {
		if ( ! class_exists( RsvpPassAbilities::class, false ) ) {
			require_once __DIR__ . '/RsvpPassAbilities.php';
		}

		return ( new RsvpPassAbilities() )->can_manage_door_list( $input );
	}

	/**
	 * Read the image, clean the names, and optionally add them.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function execute( array $input ) {
		$event_id = (int) ( $input['event_id'] ?? 0 );
		$file     = is_array( $input['image'] ?? null ) ? $input['image'] : array();
		$tmp_name = (string) ( $file['tmp_name'] ?? '' );

		// Only this request's own upload is ever read or deleted.
		if ( '' === $tmp_name || ! call_user_func( $this->is_upload, $tmp_name ) ) {
			return new \WP_Error( 'invalid_guest_list_image', __( 'Upload a JPG, PNG, HEIC, or WebP photo or screenshot up to 10 MB.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		try {
			$image = self::validate_image( $file );
			if ( is_wp_error( $image ) ) {
				return $image;
			}

			$raw = call_user_func( $this->reader, $image['path'], $image['mime'] );
			if ( is_wp_error( $raw ) ) {
				return $raw;
			}

			$names = self::clean_names( (string) $raw );
		} finally {
			// The image is only needed for the read. Never keep it.
			self::delete_file( $tmp_name );
		}

		$result = array(
			'names' => implode( "\n", $names ),
			'count' => count( $names ),
		);

		if ( empty( $input['add'] ) ) {
			return $result;
		}

		if ( ! $names ) {
			return new \WP_Error( 'guest_names_not_found', __( 'No names could be read from that image. Try a clearer photo, or type the names.', 'extrachill-events' ), array( 'status' => 422 ) );
		}

		if ( ! function_exists( 'extrachill_events_add_guest_list_names' ) ) {
			require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-bulk-add.php';
		}

		$added = extrachill_events_add_guest_list_names( $event_id, $result['names'], 'text', get_current_user_id() );
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		return array_merge( $result, (array) $added );
	}

	/**
	 * Check an upload is a photo or screenshot we can read.
	 *
	 * @param array $file Upload data from $_FILES.
	 * @return array{path: string, mime: string}|\WP_Error
	 */
	public static function validate_image( array $file ) {
		$invalid = new \WP_Error( 'invalid_guest_list_image', __( 'Upload a JPG, PNG, HEIC, or WebP photo or screenshot up to 10 MB.', 'extrachill-events' ), array( 'status' => 400 ) );

		$tmp_name = (string) ( $file['tmp_name'] ?? '' );
		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || '' === $tmp_name || ! is_file( $tmp_name ) ) {
			return $invalid;
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return $invalid;
		}

		$check = wp_check_filetype_and_ext( $tmp_name, (string) ( $file['name'] ?? '' ), self::MIMES );
		$mime  = (string) $check['type'];
		if ( '' === $mime || ! in_array( $mime, self::MIMES, true ) ) {
			return $invalid;
		}

		return array(
			'path' => $tmp_name,
			'mime' => $mime,
		);
	}

	/**
	 * Turn the model's reply into names the bulk-add path can take.
	 *
	 * Drops phone numbers, emails, links, list markers, and any line left
	 * with no letters or too long to be a name. "Name +N" is expanded into
	 * the name plus one "Name +1" ... "Name +N" line each, the plus-one form
	 * the door list groups under the primary name.
	 *
	 * @param string $text Raw reply.
	 * @return string[] Names, in order.
	 */
	public static function clean_names( string $text ): array {
		$names = array();

		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$line = (string) $line;
			$line = (string) preg_replace( '#\b(?:https?://|www\.)\S+#iu', ' ', $line );
			$line = (string) preg_replace( '/\S+@\S+\.\S+/u', ' ', $line );
			// "+15551234567" is a phone; "Jane +1 555-123-4567" keeps its +1.
			$line = (string) preg_replace( '/\+\d{8,15}\b/u', ' ', $line );
			$line = (string) preg_replace_callback(
				'/(?<!\+)(?<!\+\s)\(?\d[\d\s().\/-]{5,}\d\)?/u',
				static fn( array $m ) => strlen( (string) preg_replace( '/\D/', '', $m[0] ) ) >= 7 ? ' ' : $m[0],
				$line
			);
			$line = (string) preg_replace( '/^\s*(?:\d{1,3}[.)]|[-*•·–—])\s+/u', '', $line );
			$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ), " \t-–—:;,|•·*" );

			if ( '' === $line || ! preg_match( '/\p{L}/u', $line ) ) {
				continue;
			}

			$plus = 0;
			if ( preg_match( '/^(.*?)\s*\+\s*(\d{1,3})$/u', $line, $match ) && preg_match( '/\p{L}/u', $match[1] ) ) {
				$line = trim( $match[1], " \t-–—:;,|" );
				$plus = (int) $match[2];
			}

			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $line, 'UTF-8' ) : strlen( $line ) ) > self::MAX_NAME_LENGTH ) {
				continue;
			}

			$names[] = $line;
			$plus    = min( $plus, self::MAX_PLUS );
			for ( $i = 1; $i <= $plus; $i++ ) {
				$names[] = $line . ' +' . $i;
			}
		}

		return $names;
	}

	/**
	 * Read the image with Data Machine's AI engine and the system model.
	 *
	 * @param string $path Image path.
	 * @param string $mime MIME type.
	 * @return string|\WP_Error Raw reply.
	 */
	public static function read_with_data_machine( string $path, string $mime ) {
		$unavailable = new \WP_Error( 'guest_list_image_unavailable', __( 'Reading names from a photo is unavailable right now. Paste or type the names instead.', 'extrachill-events' ), array( 'status' => 503 ) );

		if ( ! class_exists( '\DataMachine\Engine\AI\ConversationManager' ) || ! class_exists( '\DataMachine\Engine\AI\RequestBuilder' ) || ! class_exists( '\DataMachine\Core\PluginSettings' ) ) {
			return $unavailable;
		}

		$model = \DataMachine\Core\PluginSettings::resolveModelForAgentMode( 0, 'system' );
		if ( '' === (string) $model['provider'] || '' === (string) $model['model'] ) {
			return $unavailable;
		}

		$converted = self::convert_heic( $path, $mime );
		$read_path = $converted ? $converted : $path;
		$read_mime = $converted ? 'image/jpeg' : $mime;

		try {
			$response = \DataMachine\Engine\AI\RequestBuilder::build(
				array(
					\DataMachine\Engine\AI\ConversationManager::buildConversationMessage(
						'user',
						array(
							array(
								'type'      => 'file',
								'file_path' => $read_path,
								'mime_type' => $read_mime,
							),
						)
					),
					\DataMachine\Engine\AI\ConversationManager::buildConversationMessage( 'user', self::PROMPT ),
				),
				(string) $model['provider'],
				(string) $model['model'],
				array(),
				array( 'system' ),
				array(
					'task_type'       => 'extrachill_events_guest_list_image',
					'calling_user_id' => get_current_user_id(),
				)
			);

			if ( is_wp_error( $response ) ) {
				do_action( 'datamachine_log', 'warning', 'GuestListImage: read failed', array( 'code' => $response->get_error_code() ) );
				return new \WP_Error( 'guest_list_image_read_failed', __( 'We couldn\'t read that image. Try again, or paste the names.', 'extrachill-events' ), array( 'status' => 502 ) );
			}

			return \DataMachine\Engine\AI\RequestBuilder::resultText( $response );
		} catch ( \Throwable $e ) {
			do_action( 'datamachine_log', 'warning', 'GuestListImage: read failed', array( 'error' => get_class( $e ) ) );
			return new \WP_Error( 'guest_list_image_read_failed', __( 'We couldn\'t read that image. Try again, or paste the names.', 'extrachill-events' ), array( 'status' => 502 ) );
		} finally {
			if ( $converted ) {
				self::delete_file( $converted );
			}
		}
	}

	/**
	 * Convert a HEIC/HEIF photo to a temporary JPEG when the server can,
	 * since not every AI provider reads HEIC. Returns '' to send the original.
	 *
	 * @param string $path Image path.
	 * @param string $mime MIME type.
	 * @return string Temporary JPEG path, or ''.
	 */
	private static function convert_heic( string $path, string $mime ): string {
		if ( ! in_array( $mime, array( 'image/heic', 'image/heif' ), true ) || ! function_exists( 'wp_get_image_editor' ) || ! function_exists( 'wp_tempnam' ) ) {
			return '';
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return '';
		}

		$target = wp_tempnam( 'ec-guest-list.jpg' );
		self::delete_file( $target );
		$saved = $editor->save( $target . '.jpg', 'image/jpeg' );

		return is_array( $saved ) && ! empty( $saved['path'] ) ? (string) $saved['path'] : '';
	}

	/**
	 * Delete a file if it is there.
	 *
	 * @param string $path File path.
	 */
	private static function delete_file( string $path ): void {
		if ( '' !== $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
