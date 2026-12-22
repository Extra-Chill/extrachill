<?php
/**
 * Optional per-type copy for team claim notifications.
 *
 * @package ExtraChillUsers\Teams
 */

namespace ExtraChill\Users\Teams;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-type claim copy, the claim-side sibling of invitation_email().
 *
 * An adapter that implements this names the claimed entity and writes the
 * claimant's decision email. Adapters without it fall back to generic copy
 * in TeamClaimNotifier, so every claim type still notifies.
 */
interface TeamClaimMessages {

	/** Human label for the claimed entity type, e.g. `artist` or `venue`. */
	public function claim_label(): string;

	/**
	 * The claimed entity's display name and public page.
	 *
	 * @param array $claim Hydrated claim.
	 * @return array{name: string, url: string}
	 */
	public function claim_subject( array $claim ): array;

	/**
	 * Decision email copy for the claimant.
	 *
	 * An approval may also carry these optional keys, which the notifier escapes
	 * and renders between the intro and the CTA. Rejections ignore them.
	 *
	 * - `sections`: list of {heading, text, link_url?, link_label?}, all plain
	 *   text. `link_label` is the text before the link (default "Example:").
	 * - `secondary_url`, `secondary_label`: one closing link after the sections.
	 *
	 * @param array  $claim  Reviewed claim (status approved or rejected).
	 * @param string $reason Reviewer's reason; may be empty.
	 * @return array|\WP_Error {subject, intro, cta_url, cta_label, from_name, sections?, secondary_url?, secondary_label?}
	 */
	public function claim_decision_email( array $claim, string $reason );
}
