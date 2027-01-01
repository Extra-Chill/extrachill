<?php
/** Bounded, evidence-backed edits to a pending public event submission. */

namespace ExtraChillEvents\Abilities;

use WP_Error;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/ResaleTicketHosts.php';

final class EventSubmissionCorrection {
	public const META          = '_extrachill_events_bot_correction';
	public const ESCALATE_META = '_extrachill_events_bot_correction_escalation';
	public const FIELDS        = array( 'venue_city', 'venue_state', 'venue_address', 'performer', 'ticket_url' );

	/** @return array|WP_Error */
	public static function apply( array $input ) {
		if ( ! EventSubmissionAutoReview::canDecide() ) {
			return new WP_Error( 'events_bot_correction_forbidden', 'Only the Events Bot or a Data Machine manager may correct submissions.' );
		}
		if ( ! EventSubmissionAutoReview::autoDecisionsEnabled() ) {
			return new WP_Error( 'events_bot_auto_decisions_off', 'Auto-decisions are off. Escalate without making corrections.' );
		}
		$post_id = (int) ( $input['post_id'] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || 'data_machine_events' !== $post->post_type || 'pending' !== $post->post_status
			|| 'event_submission' !== get_post_meta( $post_id, '_datamachine_event_source', true ) ) {
			return new WP_Error( 'events_bot_not_pending', 'Only pending public event submissions can be corrected.' );
		}
		$field = $input['field'] ?? '';
		if ( ! in_array( $field, self::FIELDS, true ) ) {
			return new WP_Error( 'events_bot_invalid_correction_field', 'This field is not editable by the Events Bot.' );
		}
		$evidence = is_string( $input['evidence'] ?? null ) ? sanitize_text_field( $input['evidence'] ) : '';
		$value    = is_string( $input['value'] ?? null ) ? trim( $input['value'] ) : '';
		$value    = 'ticket_url' === $field ? $value : sanitize_text_field( $value );
		if ( '' === $evidence || '' === $value ) {
			return new WP_Error( 'events_bot_missing_correction_evidence', 'Provide a value and a source quote or listing URL.' );
		}
		if ( 'ticket_url' === $field ) {
			$value = esc_url_raw( $value, array( 'https', 'http' ) );
			if ( ! preg_match( '~^https?://~i', $value ) || ! wp_parse_url( $value, PHP_URL_HOST ) ) {
				return new WP_Error( 'events_bot_invalid_ticket_url', 'A complete HTTP(S) ticket URL is required.' );
			}
			$resale_host = ResaleTicketHosts::match( $value );
			if ( null !== $resale_host ) {
				return new WP_Error( 'events_bot_resale_ticket_url', 'Ticket URL correction refused: ' . $resale_host . ' is a resale host. Use a verified official link.' );
			}
		}

		$changes = str_starts_with( $field, 'venue_' )
			? self::correctVenue( $post_id, $field, $value )
			: self::correctEventDetails( $post, $field, $value );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		foreach ( $changes as $change ) {
			$entry = $change + array(
				'evidence' => $evidence,
				'time'     => time(),
			);
			if ( ! add_post_meta( $post_id, self::META, wp_slash( $entry ) ) ) {
				$message = 'Could not record the correction audit. Escalate to a reviewer.';
				update_post_meta( $post_id, self::ESCALATE_META, $message );
				return new WP_Error( 'events_bot_correction_audit_failed', $message );
			}
		}
		return array(
			'success'          => true,
			'corrected_fields' => array_column( $changes, 'field' ),
		);
	}

	/** @return array|WP_Error */
	private static function correctVenue( int $post_id, string $field, string $value ) {
		$terms = wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );
		if ( ! is_array( $terms ) || 1 !== count( $terms ) ) {
			return new WP_Error( 'events_bot_venue_not_unique', 'Cannot identify one assigned venue. Escalate to a reviewer.' );
		}
		$term_id = (int) reset( $terms );
		$objects = get_objects_in_term( $term_id, 'venue' );
		// Term counts exclude pending/draft posts. Check relationships instead.
		if ( ! is_array( $objects ) || array( $post_id ) !== array_values( array_unique( array_map( 'intval', $objects ) ) ) ) {
			$message = 'The venue is shared with another event or its usage could not be verified. Escalate to a reviewer.';
			update_post_meta( $post_id, self::ESCALATE_META, $message );
			return new WP_Error( 'events_bot_shared_venue', $message );
		}
		$meta_key = '_' . $field;
		$old      = (string) get_term_meta( $term_id, $meta_key, true );
		if ( $old !== $value ) {
			$saved = update_term_meta( $term_id, $meta_key, $value );
			if ( is_wp_error( $saved ) || ! $saved ) {
				return new WP_Error( 'events_bot_correction_failed', 'Could not save the venue correction.' );
			}
		}

		$submitted = get_post_meta( $post_id, EventSubmissionAutoReview::FACTS_META, true );
		$raw       = (string) ( $submitted[ substr( $field, 6 ) ] ?? '' );
		foreach ( self::history( $post_id ) as $change ) {
			if ( $field === $change['field'] ) {
				$raw = $change['new_value'];
			}
		}
		if ( $old === $value && ( ! in_array( $field, array( 'venue_city', 'venue_state' ), true ) || $raw === $value ) ) {
			return array();
		}
		return array( self::change( $field, $old === $value ? $raw : $old, $value ) );
	}

	/** Change the canonical Event Details block, not the derived ticket dedup key. */
	private static function correctEventDetails( \WP_Post $post, string $field, string $value ) {
		$blocks  = parse_blocks( $post->post_content );
		$details = array_keys( array_filter( $blocks, static fn( $block ) => 'data-machine-events/event-details' === $block['blockName'] ) );
		if ( 1 !== count( $details ) ) {
			return new WP_Error( 'events_bot_no_event_details', 'Expected exactly one Event Details block. Escalate to a reviewer.' );
		}
		$attrs      = &$blocks[ $details[0] ]['attrs'];
		$attribute  = 'ticket_url' === $field ? 'ticketUrl' : 'performer';
		$old        = (string) ( $attrs[ $attribute ] ?? '' );
		$artist_ids = array();
		$remaining  = array();
		$matched    = array();
		$changes    = array();
		$organizer  = '';
		if ( 'performer' === $field ) {
			$organizer = (string) ( $attrs['organizer'] ?? '' );
			if ( ( '' !== $old && ! self::sameName( $old, $value ) ) || ( '' !== $organizer && ! self::sameName( $organizer, $value ) ) ) {
				return new WP_Error( 'events_bot_performer_not_organizer', 'Only the performer identified as the organizer in the source may be removed.' );
			}
			$artists = wp_get_post_terms( $post->ID, 'artist' );
			if ( ! is_array( $artists ) ) {
				return new WP_Error( 'events_bot_correction_failed', 'Could not read the assigned artist terms.' );
			}
			foreach ( $artists as $artist ) {
				$id           = (int) $artist->term_id;
				$artist_ids[] = $id;
				if ( self::sameName( $artist->name, $value ) ) {
					$matched[] = $id;
				} else {
					$remaining[] = $id;
				}
			}
			if ( '' === $old && ! $matched ) {
				return array();
			}
			$attrs['organizer'] = '' === $organizer ? $value : $organizer;
			$value              = '';
		}
		if ( $old !== $value || $matched ) {
			$attrs[ $attribute ] = $value;
			$saved               = self::saveContent( $post->ID, serialize_blocks( $blocks ) );
			if ( is_wp_error( $saved ) || ! $saved ) {
				return new WP_Error( 'events_bot_correction_failed', 'Could not save the event correction.' );
			}
		}
		if ( $old !== $value ) {
			$changes[] = self::change( $field, $old, $value );
		}
		if ( $matched ) {
			if ( true !== wp_remove_object_terms( $post->ID, $matched, 'artist' ) ) {
				self::saveContent( $post->ID, $post->post_content );
				$message = 'Could not remove the organizer’s artist term. Escalate to a reviewer.';
				update_post_meta( $post->ID, self::ESCALATE_META, $message );
				return new WP_Error( 'events_bot_correction_failed', $message );
			}
			$changes[] = self::change( 'artist_terms', $artist_ids, $remaining );
		}
		if ( 'performer' === $field && '' === $organizer ) {
			$changes[] = self::change( 'organizer', '', $attrs['organizer'] );
		}
		return $changes;
	}

	private static function saveContent( int $post_id, string $content ) {
		$post = array(
			'ID'           => $post_id,
			'post_content' => $content,
		);
		return wp_update_post( wp_slash( $post ), true );
	}

	private static function sameName( string $a, string $b ): bool {
		return 0 === strcasecmp( trim( html_entity_decode( $a, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), trim( $b ) );
	}

	private static function change( string $field, $old_value, $new_value ): array {
		return array(
			'field'     => $field,
			'old_value' => $old_value,
			'new_value' => $new_value,
		);
	}

	/** @return array[] Applied corrections, oldest first. */
	public static function history( int $post_id ): array {
		return array_values( array_filter( (array) get_post_meta( $post_id, self::META, false ), 'is_array' ) );
	}
}
