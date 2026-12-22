<?php
/**
 * Team claim notifications: new-claim alert and claimant decision email.
 *
 * @package ExtraChillUsers\Teams
 */

namespace ExtraChill\Users\Teams;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One notification mechanism for every claim type.
 *
 * Both emails go through ec_send_email_queued() on the branded template with
 * the adapter's sender name, the identity TeamInvitationDeliveryWorker uses.
 * A failed send never fails the claim transition that triggered it.
 */
class TeamClaimNotifier {

	/** Sender name used when an adapter provides no claim copy. */
	public const DEFAULT_FROM_NAME = 'Extra Chill';

	/** Team-type adapter. */
	private $adapter;

	/** Build a notifier for one team type. */
	public function __construct( TeamOnboardingAdapter $adapter ) {
		$this->adapter = $adapter;
	}

	/**
	 * Tell the team review address that a claim is waiting.
	 *
	 * @param array $claim   Pending claim.
	 * @param array $context Optional submit context: `evidence_url` is shown, and
	 *                       `evidence_signals` is a callable taking the claim and
	 *                       returning advisory results as label => bool. It runs
	 *                       only when a notice is sent, and only matches are
	 *                       listed. `unverified_text` is shown when none match.
	 *                       `known_instagram_url` is an Instagram profile from a
	 *                       source other than the claimant.
	 * @return bool Whether the email was queued.
	 */
	public function submitted( array $claim, array $context = array() ): bool {
		if ( ! function_exists( 'ec_send_email_queued' ) ) {
			return false;
		}
		$to = function_exists( 'ec_users_team_claims_review_email' ) ? ec_users_team_claims_review_email() : '';
		if ( '' === $to ) {
			return false;
		}
		$claimant   = get_userdata( (int) $claim['claimant_user_id'] );
		$name       = $claimant instanceof \WP_User ? (string) $claimant->display_name : '';
		$email      = $claimant instanceof \WP_User ? (string) $claimant->user_email : '';
		$subject    = $this->subject( $claim );
		$label      = $this->label();
		$evidence   = esc_url_raw( (string) ( $context['evidence_url'] ?? '' ) );
		$review_url = function_exists( 'ec_users_team_claim_review_url' ) ? ec_users_team_claim_review_url( (int) $claim['id'] ) : '';

		$entity = '' !== $subject['url']
			? '<a href="' . esc_url( $subject['url'] ) . '">' . esc_html( $subject['name'] ) . '</a>'
			: esc_html( $subject['name'] );
		$body   = '<p>' . sprintf(
			/* translators: 1: claimant name, 2: claimant email, 3: claim type (artist or venue), 4: linked entity name. */
			esc_html__( '%1$s (%2$s) claimed the %3$s %4$s.', 'extrachill-users' ),
			esc_html( $name ),
			esc_html( $email ),
			esc_html( $label ),
			$entity
		) . '</p>';
		/* translators: %d: claim number. */
		$body   .= '<p>' . esc_html( sprintf( __( 'Claim #%d', 'extrachill-users' ), (int) $claim['id'] ) ) . '</p>';
		$body   .= '' !== $evidence
			? '<p>' . esc_html__( 'Evidence:', 'extrachill-users' ) . ' <a href="' . esc_url( $evidence ) . '">' . esc_html( $evidence ) . '</a></p>'
			: '<p>' . esc_html__( 'No evidence link was provided.', 'extrachill-users' ) . '</p>';
		$signals = is_callable( $context['evidence_signals'] ?? null ) ? (array) $context['evidence_signals']( $claim ) : array();
		$matched = array_map( 'esc_html', array_map( 'strval', array_keys( array_filter( $signals ) ) ) );
		if ( ! empty( $matched ) ) {
			$body .= '<p>' . esc_html__( 'Signals (advisory):', 'extrachill-users' ) . ' ' . implode( ' &middot; ', $matched ) . '</p>';
		} elseif ( ! empty( $context['unverified_text'] ) ) {
			$body .= '<p>' . esc_html( (string) $context['unverified_text'] ) . '</p>';
		}
		$body .= $this->link_html( __( 'Instagram we have on file:', 'extrachill-users' ), (string) ( $context['known_instagram_url'] ?? '' ) );
		$body .= '<p>' . esc_html__( 'Approve or reject it in the Studio Review tab.', 'extrachill-users' ) . '</p>';

		/* translators: 1: claim type (artist or venue), 2: entity name. */
		$title = sprintf( __( 'New %1$s claim: %2$s', 'extrachill-users' ), $label, $subject['name'] );
		return $this->send(
			array(
				'to'        => $to,
				'subject'   => $title,
				'from_name' => self::DEFAULT_FROM_NAME,
				'context'   => array(
					'subject_html'   => esc_html( $title ),
					'recipient_name' => __( 'Extra Chill team', 'extrachill-users' ),
					'body_html'      => $body,
					'cta_url'        => $review_url,
					'cta_label'      => __( 'Review claim in Studio', 'extrachill-users' ),
				),
			)
		);
	}

	/**
	 * Tell the claimant the outcome of their claim.
	 *
	 * @param array  $claim  Reviewed claim.
	 * @param string $reason Reviewer's reason.
	 * @return bool Whether the email was queued.
	 */
	public function decided( array $claim, string $reason = '' ): bool {
		if ( ! function_exists( 'ec_send_email_queued' ) ) {
			return false;
		}
		$claimant = get_userdata( (int) $claim['claimant_user_id'] );
		if ( ! $claimant instanceof \WP_User || ! is_email( (string) $claimant->user_email ) ) {
			return false;
		}
		$copy = $this->adapter instanceof TeamClaimMessages ? $this->adapter->claim_decision_email( $claim, $reason ) : $this->default_decision_copy( $claim );
		if ( ! is_array( $copy ) ) {
			return false;
		}
		$approved = TeamOnboardingRepository::CLAIM_APPROVED === $claim['status'];
		$body     = '<p>' . esc_html( (string) ( $copy['intro'] ?? '' ) ) . '</p>';
		if ( $approved ) {
			$body .= $this->sections_html( $copy['sections'] ?? array() );
			$body .= $this->link_html( '', (string) ( $copy['secondary_url'] ?? '' ), (string) ( $copy['secondary_label'] ?? '' ) );
		}
		if ( ! $approved && '' !== $reason ) {
			$body .= '<p><strong>' . esc_html__( 'Reason:', 'extrachill-users' ) . '</strong> ' . esc_html( $reason ) . '</p>';
		}
		if ( ! $approved ) {
			$body .= '<p>' . esc_html__( 'Reply to this email if you think this is a mistake.', 'extrachill-users' ) . '</p>';
		}
		$body   .= '<p>' . esc_html__( 'Powered by Extra Chill.', 'extrachill-users' ) . '</p>';
		$context = array(
			'subject_html'   => esc_html( (string) $copy['subject'] ),
			'recipient_name' => (string) $claimant->display_name,
			'body_html'      => $body,
		);
		if ( ! empty( $copy['cta_url'] ) ) {
			$context['cta_url']   = (string) $copy['cta_url'];
			$context['cta_label'] = (string) ( $copy['cta_label'] ?? __( 'Open', 'extrachill-users' ) );
		}
		return $this->send(
			array(
				'to'        => (string) $claimant->user_email,
				'subject'   => (string) $copy['subject'],
				'from_name' => (string) ( $copy['from_name'] ?? self::DEFAULT_FROM_NAME ),
				'context'   => $context,
			)
		);
	}

	/**
	 * The claimed entity's name and public page.
	 *
	 * @param array $claim Claim.
	 * @return array{name: string, url: string}
	 */
	public function subject( array $claim ): array {
		$subject = $this->adapter instanceof TeamClaimMessages ? $this->adapter->claim_subject( $claim ) : array();
		$name    = (string) ( $subject['name'] ?? '' );
		return array(
			/* translators: 1: claim type, 2: entity ID. */
			'name' => '' !== $name ? $name : sprintf( __( '%1$s #%2$d', 'extrachill-users' ), $this->label(), (int) ( $claim['team_id'] ?? 0 ) ),
			'url'  => (string) ( $subject['url'] ?? '' ),
		);
	}

	/** Human label for the claim type. */
	public function label(): string {
		return $this->adapter instanceof TeamClaimMessages ? $this->adapter->claim_label() : $this->adapter->team_type();
	}

	/**
	 * Escaped HTML for the optional approval sections.
	 *
	 * @param mixed $sections Adapter-supplied sections; see TeamClaimMessages::claim_decision_email().
	 * @return string
	 */
	private function sections_html( $sections ): string {
		$html = '';
		foreach ( is_array( $sections ) ? $sections : array() as $section ) {
			$heading = is_array( $section ) ? trim( (string) ( $section['heading'] ?? '' ) ) : '';
			$text    = is_array( $section ) ? trim( (string) ( $section['text'] ?? '' ) ) : '';
			if ( '' === $heading || '' === $text ) {
				continue;
			}
			$html .= '<p><strong>' . esc_html( $heading ) . '</strong><br>' . esc_html( $text ) . '</p>';
			$html .= $this->link_html(
				(string) ( $section['link_label'] ?? __( 'Example:', 'extrachill-users' ) ),
				(string) ( $section['link_url'] ?? '' )
			);
		}
		return $html;
	}

	/**
	 * One escaped link paragraph, or '' when the URL is missing or unsafe.
	 *
	 * @param string $prefix Text before the link; may be empty.
	 * @param string $url    Link URL.
	 * @param string $label  Link text; the URL itself when empty.
	 * @return string
	 */
	private function link_html( string $prefix, string $url, string $label = '' ): string {
		$href = esc_url( $url );
		if ( '' === $href ) {
			return '';
		}
		return '<p>' . ( '' !== $prefix ? esc_html( $prefix ) . ' ' : '' ) . '<a href="' . $href . '">' . esc_html( '' !== $label ? $label : $url ) . '</a></p>';
	}

	/** Generic decision copy for adapters without TeamClaimMessages. */
	private function default_decision_copy( array $claim ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingParamTag -- Private copy helper.
		$subject  = $this->subject( $claim );
		$approved = TeamOnboardingRepository::CLAIM_APPROVED === $claim['status'];
		return array(
			'subject'   => $approved
				/* translators: %s: entity name. */
				? sprintf( __( 'Your claim on %s was approved', 'extrachill-users' ), $subject['name'] )
				/* translators: %s: entity name. */
				: sprintf( __( 'Your claim on %s was not approved', 'extrachill-users' ), $subject['name'] ),
			'intro'     => $approved
				/* translators: %s: entity name. */
				? sprintf( __( 'Good news: your claim on %s was approved. You can manage it now.', 'extrachill-users' ), $subject['name'] )
				/* translators: %s: entity name. */
				: sprintf( __( 'We reviewed your claim on %s and could not approve it.', 'extrachill-users' ), $subject['name'] ),
			'cta_url'   => $approved ? $this->adapter->accepted_url( (int) $claim['team_id'], true ) : '',
			'cta_label' => __( 'Manage it now', 'extrachill-users' ),
			'from_name' => self::DEFAULT_FROM_NAME,
		);
	}

	/** Queue one branded email, logging (never throwing) on failure. */
	private function send( array $args ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingParamTag -- Private send helper.
		$args['template'] = 'extrachill/branded';
		try {
			$result = ec_send_email_queued( $args );
		} catch ( \Throwable $exception ) {
			error_log( 'extrachill-users team claim email failed: ' . $exception->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Canonical operational logging surface.
			return false;
		}
		$sent = ! empty( $result['success'] );
		if ( ! $sent ) {
			error_log( 'extrachill-users team claim email was not queued: ' . (string) ( $result['error'] ?? '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Canonical operational logging surface.
		}
		return $sent;
	}
}
