<?php
/** Judgement seam for the Events Bot submission review. */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * The part of an Events Bot review that needs judgement rather than rules:
 * is this a music event, and is it junk (spam, non-music, abuse)?
 *
 * Deterministic checks (date, venue geography, source corroboration,
 * duplicates) live in EventSubmissionAutoReview. Implementations are
 * supplied through the `extrachill_events_bot_judge` filter, e.g. a Data
 * Machine job run as the events-bot agent.
 */
interface EventSubmissionJudge {
	/**
	 * @param array  $facts       Submission facts (see EventSubmissionAutoReview::facts()).
	 * @param string $source_text Normalized text of the fetched info/ticket page, or ''.
	 * @return array{music_event: ?bool, junk: string, rationale: string}
	 *         `music_event` null means undetermined. `junk` is '' or one of
	 *         spam, non_music, abuse.
	 */
	public function judge( array $facts, string $source_text ): array;
}
