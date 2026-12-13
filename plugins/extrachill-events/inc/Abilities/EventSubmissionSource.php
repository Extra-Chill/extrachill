<?php
/**
 * Structured ticket-page evidence for public event intake.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\JsonLdExtractor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EventSubmissionSource {
	/** Fill missing location fields and distinguish a billed act from a presenter. */
	public static function enrich( array $submission ): array {
		$url          = $submission['event_link'];
		$needs_region = empty( $submission['venue_term_id'] ) && empty( $submission['venue_state'] );
		if ( '' === $url || '' === $submission['event_title'] || '' === $submission['event_date']
			|| ( ! $needs_region && '' === $submission['event_lineup'] ) || ! class_exists( JsonLdExtractor::class ) ) {
			return $submission;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 4,
				'redirection'         => 2,
				'limit_response_size' => 1024 * 1024,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $submission;
		}

		try {
			$events = ( new JsonLdExtractor() )->extract( wp_remote_retrieve_body( $response ), $url );
		} catch ( \Throwable $error ) {
			// Structured data supplied by third-party pages can be malformed.
			return $submission;
		}
		return self::applyEvents( $submission, $events );
	}

	/**
	 * Apply evidence only when a single structured event matches the submission.
	 *
	 * @param array<string, mixed>             $submission Sanitized submission.
	 * @param array<int, array<string, mixed>> $events     Events emitted by the extractor.
	 * @return array<string, mixed>
	 */
	public static function applyEvents( array $submission, array $events ): array {
		$title = self::key( $submission['event_title'] );
		$date  = $submission['event_date'];
		$venue = self::key( $submission['venue_name'] );
		if ( '' === $title || '' === $date ) {
			return $submission;
		}

		$matches = array_values(
			array_filter(
				$events,
				static fn( array $event ): bool => self::key( self::field( $event, 'title' ) ) === $title
					&& self::field( $event, 'startDate' ) === $date
					&& ( '' === $venue || self::key( self::field( $event, 'venue' ) ) === $venue )
			)
		);
		if ( 1 !== count( $matches ) ) {
			return $submission;
		}

		$event       = $matches[0];
		$city        = self::key( $submission['event_city'] );
		$source_city = self::key( self::field( $event, 'venueCity' ) );
		if ( empty( $submission['venue_term_id'] ) && empty( $submission['venue_state'] ) && '' !== $source_city
			&& ( '' !== $venue || '' === $city || $city === $source_city ) ) {
			// A matching venue disambiguates the region even if the ticket page
			// uses a different city label. Keep city disagreements reviewable.
			$submission['venue_state'] = self::field( $event, 'venueState' );
			if ( '' !== $submission['venue_state'] && ( '' === $city || $city === $source_city ) ) {
				foreach ( array(
					'event_city'    => 'venueCity',
					'venue_address' => 'venueAddress',
					'venue_zip'     => 'venueZip',
				) as $target => $source ) {
					if ( empty( $submission[ $target ] ) ) {
						$submission[ $target ] = self::field( $event, $source );
					}
				}
			}
		}

		$organizer = self::field( $event, 'organizer' );
		$lineup    = self::key( $submission['event_lineup'] );
		if ( '' !== $organizer && empty( $event['performer'] ) && '' !== $lineup
			&& ( self::key( $organizer ) === $lineup || ! self::listingNamesAct( $event, $submission['event_lineup'], $organizer ) ) ) {
			$submission['organizer']           = $organizer;
			$submission['organizer_presented'] = true;
			$submission['event_lineup']        = '';
		}
		return $submission;
	}

	/** A listing can bill acts in prose instead of its structured performer field. */
	private static function listingNamesAct( array $event, string $lineup, string $organizer ): bool {
		$presenter = self::key( $organizer );
		$parts     = preg_split( '/[,;|]|\s+(?:with|w\/)\s+/iu', $lineup );
		$title     = ' ' . self::key( self::field( $event, 'title' ) ) . ' ';
		$body      = ' ' . self::key( self::field( $event, 'description' ) ) . ' ';
		foreach ( array( $lineup, ...( is_array( $parts ) ? $parts : array() ) ) as $part ) {
			$act = self::key( $part );
			if ( '' !== $act && $presenter !== $act && ( str_contains( $title, ' ' . $act . ' ' ) || str_contains( $body, ' ' . $act . ' ' ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function field( array $event, string $key ): string {
		return is_string( $event[ $key ] ?? null ) ? sanitize_text_field( $event[ $key ] ) : '';
	}

	private static function key( string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( $value ) ) );
	}
}
