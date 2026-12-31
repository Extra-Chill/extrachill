<?php
/**
 * Connect a flyer-only venue to its public Instagram account.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

use DataMachineEvents\Core\InstagramHandle;
use DataMachineEvents\Core\Venue_Taxonomy;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/ArtistUrlSubmissionsTable.php';
require_once __DIR__ . '/EventSourceHandler.php';
require_once __DIR__ . '/VenueNameIdentity.php';

/**
 * Find a venue's handle, save it, and submit the profile as an event source.
 *
 * Nothing is written until the handle is known to be readable. A rate limit
 * defers the connection; other failures are returned as rejections.
 */
class VenueInstagramConnector {

	public const CONNECTED = 'connected';
	public const COVERED   = 'covered';
	public const REJECTED  = 'rejected';
	public const DEFERRED  = 'deferred';

	public const REASON_NO_INSTAGRAM      = 'flyer_no_instagram';
	public const REASON_PARENT_ACCOUNT    = 'instagram_parent_account';
	public const REASON_UNREADABLE        = 'instagram_unreadable';
	public const REASON_RATE_LIMITED      = 'instagram_rate_limited';
	public const REASON_PENDING_REVIEW    = 'instagram_pending_review';
	public const REASON_SUBMISSION_FAILED = 'instagram_submission_failed';

	/** Website fetch timeout, in seconds; shorter than the qualifier's own fetch. */
	private const FETCH_TIMEOUT_SECONDS = 8;

	/** First path segments on instagram.com that are not profiles. */
	private const RESERVED_PATHS = array( 'p', 'reel', 'reels', 'tv', 'stories', 'explore', 'accounts', 'share', 'sharer', 'about', 'legal', 'developer', 'direct', 'web', 'embed.js', 'popular' );

	/** @var callable */
	private $ability_resolver;

	/** @var callable */
	private $stored_handle;

	/** @var callable */
	private $fetch_html;

	/** @var callable */
	private $preflight;

	/** @var callable */
	private $resolve_term;

	/**
	 * Inject the lookups that touch WordPress, the network, or Data Machine.
	 *
	 * @param callable      $ability_resolver Ability lookup by name.
	 * @param callable|null $stored_handle    Handle saved on a venue term: fn( int $term_id ): string.
	 * @param callable|null $fetch_html       Website HTML: fn( string $url ): string.
	 * @param callable|null $preflight        Readability check: fn( string $handle ): array|\WP_Error.
	 * @param callable|null $resolve_term     Canonical venue term: fn( string $name, array $data ): int.
	 */
	public function __construct( callable $ability_resolver, ?callable $stored_handle = null, ?callable $fetch_html = null, ?callable $preflight = null, ?callable $resolve_term = null ) {
		$this->ability_resolver = $ability_resolver;
		$this->stored_handle    = $stored_handle ?? static function ( int $term_id ): string {
			return class_exists( InstagramHandle::class ) ? InstagramHandle::read( $term_id, 'venue' ) : '';
		};
		$this->fetch_html       = $fetch_html ?? static function ( string $url ): string {
			return (string) QualifyFingerprinter::fetch_homepage( $url, array( 'timeout' => self::FETCH_TIMEOUT_SECONDS ) )['html'];
		};
		$this->preflight        = $preflight ?? static function ( string $handle ) {
			return EventSourceHandler::preflight(
				array(
					'handler_slug'   => 'instagram_account',
					'handler_config' => array( 'username' => $handle ),
				)
			);
		};
		$this->resolve_term     = $resolve_term ?? static function ( string $name, array $data ): int {
			if ( ! class_exists( Venue_Taxonomy::class ) ) {
				return 0;
			}
			return (int) ( Venue_Taxonomy::find_or_create_venue( $name, $data )['term_id'] ?? 0 );
		};
	}

	/**
	 * Look up the handle before the runner writes any venue metadata.
	 *
	 * @return array{handle:string, reason:string, detail:string}
	 */
	public function discoverHandle( array $venue, int $term_id, string $identity_name, array $venue_data ): array {
		$stored = $term_id > 0 ? (string) ( $this->stored_handle )( $term_id ) : '';
		if ( '' !== $stored ) {
			return array(
				'handle' => $stored,
				'reason' => '',
				'detail' => '',
			);
		}

		$website = (string) ( $venue_data['website'] ?? '' );
		$html    = (string) ( $this->fetch_html )( $website );
		$link    = self::handleFromHtml( $html, $identity_name, $venue_data, $website );
		if ( '' !== $link['review'] ) {
			return array(
				'handle' => $link['review'],
				'reason' => self::REASON_PARENT_ACCOUNT,
				'detail' => '',
			);
		}
		$handle = '' !== $link['handle'] ? $link['handle'] : self::handleFromPlaces( $venue );
		return array(
			'handle' => $handle,
			'reason' => '' === $handle ? self::REASON_NO_INSTAGRAM : '',
			'detail' => '' === $html ? 'website_unreachable' : '',
		);
	}

	/**
	 * Connect one venue using the outcome of discoverHandle().
	 *
	 * The term's saved handle is read again here, because a delayed retry can
	 * follow a curator's edit or an earlier attempt that already saved it.
	 *
	 * @return array{status:string, handle:string, term_id:int, flow_id:int, reason:string, detail:string}
	 */
	public function connect( array $discovery, string $name, int $term_id, array $venue_data, callable $find_flow, int $pipeline_id = 0 ): array {
		if ( '' !== $discovery['reason'] ) {
			return self::result( self::REJECTED, $discovery['handle'], $term_id, 0, $discovery['reason'], $discovery['detail'] );
		}
		$stored = $term_id > 0 ? (string) ( $this->stored_handle )( $term_id ) : '';
		$handle = '' !== $stored ? $stored : $discovery['handle'];

		$flow = $find_flow( self::profileUrl( $handle ) );
		if ( is_array( $flow ) ) {
			return self::result( self::COVERED, $handle, $term_id, (int) ( $flow['flow_id'] ?? 0 ), 'existing_instagram_flow' );
		}

		$readable = ( $this->preflight )( $handle );
		if ( is_wp_error( $readable ) || empty( $readable['success'] ) ) {
			$code = is_wp_error( $readable ) ? (string) $readable->get_error_code() : '';
			if ( 'instagram_rate_limit' === $code ) {
				return self::result( self::DEFERRED, $handle, $term_id, 0, self::REASON_RATE_LIMITED, $code );
			}
			return self::result( self::REJECTED, $handle, $term_id, 0, self::REASON_UNREADABLE, $code );
		}

		$update = ( $this->ability_resolver )( 'data-machine-events/update-venue' );
		$submit = ( $this->ability_resolver )( 'extrachill-events/submit-event-source' );
		if ( ! $update || ! $submit ) {
			return self::result( self::REJECTED, $handle, $term_id, 0, self::REASON_SUBMISSION_FAILED, 'missing_ability' );
		}

		// Submission binds a source through the term's saved handle, so a newly
		// discovered venue needs its canonical term first.
		if ( $term_id <= 0 ) {
			$term_id = (int) ( $this->resolve_term )( $name, array_filter( $venue_data ) );
			if ( $term_id <= 0 ) {
				return self::result( self::REJECTED, $handle, 0, 0, self::REASON_SUBMISSION_FAILED, 'venue_term_failed' );
			}
			// The resolver may match an existing term; its saved handle wins.
			$stored = (string) ( $this->stored_handle )( $term_id );
			if ( '' !== $stored && $stored !== $handle ) {
				$handle = $stored;
				$flow   = $find_flow( self::profileUrl( $handle ) );
				if ( is_array( $flow ) ) {
					return self::result( self::COVERED, $handle, $term_id, (int) ( $flow['flow_id'] ?? 0 ), 'existing_instagram_flow' );
				}
			}
		}

		if ( $stored !== $handle ) {
			$updated = $update->execute(
				array(
					'venue'     => (string) $term_id,
					'instagram' => $handle,
				)
			);
			if ( is_wp_error( $updated ) ) {
				return self::result( self::REJECTED, $handle, $term_id, 0, self::REASON_SUBMISSION_FAILED, (string) $updated->get_error_code() );
			}
		}

		$submission = array( 'url' => self::profileUrl( $handle ) );
		if ( $pipeline_id > 0 ) {
			$submission['pipeline_id'] = $pipeline_id;
		}
		return self::submissionResult( $submit->execute( $submission ), $handle, $term_id );
	}

	/** Canonical profile URL for a normalized handle. */
	public static function profileUrl( string $handle ): string {
		return 'https://www.instagram.com/' . $handle . '/';
	}

	/**
	 * Find the venue's own handle in its website HTML.
	 *
	 * Prefer a unique name match in site chrome, then a unique body match.
	 * A lone site-wide account or a unique domain match can be nominated
	 * for review, but neither is evidence of ownership.
	 *
	 * @return array{handle:string, review:string}
	 */
	public static function handleFromHtml( string $html, string $name, array $location = array(), string $website = '' ): array {
		$empty = array(
			'handle' => '',
			'review' => '',
		);
		if ( false === stripos( $html, 'instagram.com' ) || ! class_exists( \DOMDocument::class ) ) {
			return $empty;
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return $empty;
		}

		$site = array();
		$body = array();
		foreach ( $document->getElementsByTagName( 'a' ) as $link ) {
			$handle = self::handleFromUrl( $link->getAttribute( 'href' ) );
			if ( '' === $handle ) {
				continue;
			}
			if ( self::isSiteChrome( $link ) ) {
				$site[ $handle ] = $handle;
			} else {
				$body[ $handle ] = $handle;
			}
		}
		foreach ( array( $site, $body ) as $handles ) {
			$matches = array_filter( $handles, static fn( string $handle ): bool => VenueNameIdentity::matchesHandle( $handle, $name, $location ) );
			if ( 1 === count( $matches ) ) {
				return array(
					'handle' => (string) reset( $matches ),
					'review' => '',
				);
			}
		}
		if ( 1 === count( $site ) ) {
			return array(
				'handle' => '',
				'review' => (string) reset( $site ),
			);
		}

		$host   = (string) wp_parse_url( $website, PHP_URL_HOST );
		$label  = explode( '.', (string) preg_replace( '/^www\./i', '', $host ) )[0];
		$domain = strtolower( str_replace( '-', '', $label ) );
		$review = array_filter(
			$site + $body,
			static function ( string $handle ) use ( $domain ): bool {
				$compact = str_replace( array( '.', '_' ), '', $handle );
				return min( strlen( $compact ), strlen( $domain ) ) >= 4
					&& ( str_contains( $compact, $domain ) || str_contains( $domain, $compact ) );
			}
		);
		return array(
			'handle' => '',
			'review' => 1 === count( $review ) ? (string) reset( $review ) : '',
		);
	}

	/** Extract a normalized handle from an Instagram profile URL. */
	public static function handleFromUrl( string $url ): string {
		if ( ! class_exists( InstagramHandle::class ) || ! preg_match( '~^\s*(?:https?:)?(?://)?(?:www\.|m\.)?instagram\.com/(?:_u/)?([^?#\s]+)~i', $url, $match ) ) {
			return '';
		}
		$segments = explode( '/', trim( rawurldecode( $match[1] ), '/' ) );
		if ( 1 !== count( $segments ) || in_array( strtolower( $segments[0] ), self::RESERVED_PATHS, true ) ) {
			return '';
		}
		$handle = InstagramHandle::normalize( $segments[0] );
		return is_wp_error( $handle ) ? '' : $handle;
	}

	/** Places has no social field, but some venues list a profile as their website. */
	private static function handleFromPlaces( array $venue ): string {
		foreach ( array( 'instagram', 'website' ) as $field ) {
			$value = $venue[ $field ] ?? '';
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$handle = self::handleFromUrl( $value );
			if ( '' === $handle && 'instagram' === $field && class_exists( InstagramHandle::class ) ) {
				$normalized = InstagramHandle::normalize( $value );
				$handle     = is_wp_error( $normalized ) ? '' : $normalized;
			}
			if ( '' !== $handle ) {
				return $handle;
			}
		}
		return '';
	}

	/** Whether a link sits in a header, footer, navigation, or social block. */
	private static function isSiteChrome( \DOMElement $link ): bool {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOM properties.
		for ( $node = $link; $node instanceof \DOMElement; $node = $node->parentNode ) {
			$tag = strtolower( $node->tagName );
			if ( 'body' === $tag ) {
				return false;
			}
			if ( in_array( $tag, array( 'header', 'footer', 'nav' ), true )
				|| preg_match( '/header|footer|social/i', $node->getAttribute( 'class' ) . ' ' . $node->getAttribute( 'id' ) ) ) {
				return true;
			}
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		return false;
	}

	/**
	 * Map the submit-event-source result onto one connection outcome.
	 *
	 * @param mixed  $submission Ability result.
	 * @param string $handle     Submitted handle.
	 * @param int    $term_id    Venue term.
	 * @return array{status:string, handle:string, term_id:int, flow_id:int, reason:string, detail:string}
	 */
	private static function submissionResult( $submission, string $handle, int $term_id ): array {
		if ( is_wp_error( $submission ) ) {
			$code = (string) $submission->get_error_code();
			if ( in_array( $code, array( 'url_already_tracked', 'source_already_covered' ), true ) ) {
				$data = (array) $submission->get_error_data();
				// A tracked submission still waiting for review has no flow yet.
				if ( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW === ( $data['existing_status'] ?? '' ) ) {
					return self::result( self::REJECTED, $handle, $term_id, 0, self::REASON_PENDING_REVIEW, $code );
				}
				return self::result( self::COVERED, $handle, $term_id, 0, $code, (string) ( $data['existing_status'] ?? '' ) );
			}
			if ( 'instagram_rate_limit' === $code ) {
				return self::result( self::DEFERRED, $handle, $term_id, 0, self::REASON_RATE_LIMITED, $code );
			}
			$unreadable = 'source_not_admissible' === $code || str_starts_with( $code, 'instagram_' );
			return self::result( self::REJECTED, $handle, $term_id, 0, $unreadable ? self::REASON_UNREADABLE : self::REASON_SUBMISSION_FAILED, $code );
		}

		$submission = (array) $submission;
		$flow_id    = (int) ( $submission['flow_id'] ?? 0 );
		if ( ! empty( $submission['auto_approved'] ) && $flow_id > 0 ) {
			return self::result( self::CONNECTED, $handle, (int) ( $submission['venue_term_id'] ?? $term_id ), $flow_id );
		}
		if ( empty( $submission['success'] ) ) {
			return self::result( self::REJECTED, $handle, $term_id, 0, self::REASON_SUBMISSION_FAILED );
		}
		return self::result( self::REJECTED, $handle, $term_id, 0, self::REASON_PENDING_REVIEW, (string) ( $submission['auto_approve_error'] ?? '' ) );
	}

	/**
	 * Build the stable outcome envelope.
	 *
	 * @return array{status:string, handle:string, term_id:int, flow_id:int, reason:string, detail:string}
	 */
	private static function result( string $status, string $handle, int $term_id, int $flow_id, string $reason = '', string $detail = '' ): array {
		return array(
			'status'  => $status,
			'handle'  => $handle,
			'term_id' => $term_id,
			'flow_id' => $flow_id,
			'reason'  => $reason,
			'detail'  => $detail,
		);
	}
}
