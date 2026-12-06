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
 * Lets a claim adapter supply the copy and links of claim emails.
 *
 * Mirrors TeamOnboardingAdapter::invitation_email(). It is a separate,
 * optional interface so existing adapters keep working: TeamClaimNotifier
 * falls back to generic copy for any key an adapter omits or for adapters
 * that do not implement it. The users layer owns staging, delivery and the
 * reason/evidence rendering; adapters only return strings.
 */
interface TeamClaimEmailCopy {

	/**
	 * Copy for the review-queue email sent when a claim is submitted.
	 *
	 * @param array $claim Hydrated pending claim.
	 * @return array {team_name, team_url, review_url, from_name}; every key optional.
	 */
	public function claim_review_email( array $claim ): array;

	/**
	 * Copy for the claimant's decision email.
	 *
	 * The notifier appends the reviewer's reason to rejections itself.
	 *
	 * @param array  $claim    Hydrated decided claim.
	 * @param string $decision `approved` or `rejected`.
	 * @return array {subject, intro, cta_label, cta_url, from_name}; every key optional.
	 */
	public function claim_decision_email( array $claim, string $decision ): array;
}
