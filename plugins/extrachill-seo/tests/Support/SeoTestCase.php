<?php
/**
 * Shared base for the SEO WordPress tests.
 *
 * @package ExtraChill\SEO\Tests
 */

namespace ExtraChill\SEO\Tests\Support;

use DataMachine\Core\PluginSettings;
use DataMachineEvents\Core\EventDatesTable;
use DateTimeImmutable;

/**
 * Runs SEO policy against the real network sites, Data Machine Events posts and queries.
 *
 * Extrachill-link-pages' harness topology creates sites 1, 4, 7 and 13 at their production IDs.
 */
abstract class SeoTestCase extends \WP_UnitTestCase {

	/** Status codes sent by the code under test. */
	protected array $statuses = array();

	/** Raw header lines sent by the code under test. */
	protected array $headers = array();

	/** Outgoing requests, as [url, args]. */
	protected array $http_requests = array();

	/** Answers for expected requests, by URL. Anything else is refused and fails the test. */
	protected array $http_responses = array();

	/** Requested URLs no test expected. */
	private array $refused_requests = array();

	private array $suite_state = array();

	/** Create the event date tables before the test transaction starts; MySQL DDL commits. */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		foreach ( array( 'main', 'events' ) as $site_key ) {
			ec_with_blog( (int) ec_get_blog_id( $site_key ), static fn() => EventDatesTable::create_table() );
		}
	}

	public function set_up(): void {
		parent::set_up();
		$this->suite_state = array( $_SERVER, get_current_blog_id(), $GLOBALS['_wp_switched_stack'] ?? array(), $GLOBALS['switched'] ?? false );
		PluginSettings::clearCache();
		add_filter( 'pre_http_request', array( $this, 'answer_http_request' ), 10, 3 );
		add_filter(
			'status_header',
			function ( $header, $code ) {
				$this->statuses[] = (int) $code;
				return $header;
			},
			10,
			2
		);
		$this->record_headers();
	}

	public function tear_down(): void {
		restore_error_handler();
		list( $_SERVER, $blog_id, $stack, $switched ) = $this->suite_state;
		if ( get_current_blog_id() !== $blog_id ) {
			switch_to_blog( $blog_id );
		}
		$GLOBALS['_wp_switched_stack'] = $stack;
		$GLOBALS['switched']           = $switched;
		PluginSettings::clearCache();
		parent::tear_down();
		$this->assertSame( array(), $this->refused_requests, 'No test may send an HTTP request it did not expect.' );
	}

	/** Answer an expected request; refuse every other one. */
	public function answer_http_request( $response, $args, $url ) {
		unset( $response );
		$this->http_requests[] = array( $url, $args );
		if ( ! array_key_exists( $url, $this->http_responses ) ) {
			$this->refused_requests[] = $url;
			return new \WP_Error( 'unexpected_http_request', $url );
		}
		return $this->http_responses[ $url ];
	}

	/** Build an HTTP response in the shape WP_Http returns. */
	protected static function http_response( int $code, string $body = '' ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Record header() calls.
	 *
	 * PHPUnit has already printed output, so PHP refuses each header with a warning.
	 * The refused call is still on the stack, with the header line it was given.
	 */
	private function record_headers(): void {
		$previous = null;
		$previous = set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- only the header warning is swallowed.
			function ( ...$error ) use ( &$previous ) {
				if ( ! str_starts_with( $error[1], 'Cannot modify header information' ) ) {
					return $previous ? $previous( ...$error ) : false;
				}
				foreach ( debug_backtrace( 0, 4 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace, PHPCompatibility.FunctionUse.ArgumentFunctionsReportCurrentValue.NeedsInspection
					if ( 'header' === $frame['function'] && ! isset( $frame['class'] ) ) {
						$this->headers[] = $frame['args'][0];
					}
				}
				return true;
			}
		);
	}

	/** Run the rest of the test on a network site, with plain permalinks; tear_down() leaves it again. */
	protected function use_site( string $site_key ): int {
		$blog_id = (int) ec_get_blog_id( $site_key );
		switch_to_blog( $blog_id );
		$this->set_permalink_structure( '' );
		return $blog_id;
	}

	/** Site-local time, taken just after a second starts so that exact boundaries hold for the test. */
	protected static function start_of_second(): DateTimeImmutable {
		while ( fmod( microtime( true ), 1 ) > 0.2 ) {
			usleep( 10000 );
		}
		return current_datetime();
	}

	/** Site-local MySQL datetime relative to now, such as '-7 days'. */
	protected static function relative( string $modifier, ?DateTimeImmutable $now = null ): string {
		return ( $now ?? current_datetime() )->modify( $modifier )->format( 'Y-m-d H:i:s' );
	}

	/** Event Details block markup, the authoring source of an event's dates. */
	protected static function event_block( array $attrs ): string {
		return serialize_block(
			array(
				'blockName'    => 'data-machine-events/event-details',
				'attrs'        => $attrs,
				'innerContent' => array(),
			)
		);
	}

	/**
	 * Save an event; Data Machine Events derives its dates from the block.
	 *
	 * @param string|null $start Site-local MySQL datetime, or null for an undated event.
	 * @param string|null $end   Site-local MySQL datetime.
	 * @param array       $post  Post field overrides.
	 * @param array       $attrs Extra block attributes.
	 */
	protected function create_event( ?string $start, ?string $end = null, array $post = array(), array $attrs = array() ): int {
		foreach ( array( 'start' => $start, 'end' => $end ) as $edge => $datetime ) {
			if ( null !== $datetime ) {
				list( $attrs[ $edge . 'Date' ], $attrs[ $edge . 'Time' ] ) = explode( ' ', $datetime );
			}
		}
		return self::factory()->post->create(
			wp_slash(
				$post + array(
					'post_type'    => 'data_machine_events',
					'post_status'  => 'publish',
					'post_content' => self::event_block( $attrs ),
				)
			)
		);
	}

	/** Serve pretty permalinks; types registered under plain ones have no rewrite rules yet. */
	protected function use_pretty_permalinks( string $structure = '/%postname%/' ): void {
		$this->set_permalink_structure( $structure );
		foreach ( array( 'data_machine_events', 'artist_profile' ) as $post_type ) {
			get_post_type_object( $post_type )?->add_rewrite_rules();
		}
		foreach ( array( 'venue', 'artist' ) as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( $object ) {
				$object->add_rewrite_rules();
			}
		}
		flush_rewrite_rules( false );
	}
}
