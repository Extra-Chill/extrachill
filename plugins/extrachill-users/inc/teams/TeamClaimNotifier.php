<?php
/**
 * Team claim notifications: review-queue alert on submit, decision email on review.
 *
 * One mechanism for every claim-capable team type (venue, artist, ...).
 * Consumers only supply copy and links through TeamClaimEmailCopy.
 *
 * @package ExtraChillUsers\Teams
 */

namespace ExtraChill\Users\Teams;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listens to the claim lifecycle actions fired by TeamOnboardingRepository.
 *
 * Submit: stages Data Machine pending actions (approve and reject) with signed
 * links when Data Machine is available, then emails the review queue. Review:
 * emails the claimant the decision. Both run only on real transitions, so each
 * path (signed link, CLI, ability) sends exactly one email.
 */
final class TeamClaimNotifier {

	/** Pending-action kind shared by every team type. */
	public const ACTION_KIND = 'extrachill_team_claim';

	/** Pending-action and signed-link lifetime, matching artist access approvals. */
	public const ACTION_TTL = 2592000;

	private const HELPER  = '\DataMachine\Engine\AI\Actions\PendingActionHelper';
	private const SIGNER  = '\DataMachine\Engine\AI\Actions\SignPendingActionResolutionAbility';
	private const RECEIPT = '\DataMachine\Engine\AI\Actions\PendingActionAuthorizationReceipt';

	/** Wire lifecycle listeners and the pending-action handler. */
	public static function register(): void {
		add_action( 'extrachill_team_claim_submitted', array( self::class, 'handle_submitted' ), 10, 3 );
		add_action( 'extrachill_team_claim_reviewed', array( self::class, 'handle_reviewed' ), 10, 4 );
		add_filter( 'datamachine_pending_action_handlers', array( self::class, 'action_handlers' ) );
	}

	/**
	 * Lifecycle listener: a notification failure never fails a committed claim.
	 *
	 * @param mixed $claim   Hydrated claim.
	 * @param mixed $adapter Team-type adapter.
	 * @param mixed $context Submission context.
	 */
	public static function handle_submitted( $claim, $adapter, $context = array() ): void {
		if ( ! is_array( $claim ) || ! $adapter instanceof TeamOnboardingAdapter ) {
			return;
		}
		try {
			self::on_submitted( $claim, $adapter, is_array( $context ) ? $context : array() );
		} catch ( \Throwable $exception ) {
			self::log( 'team_claim_review', $exception->getMessage() );
		}
	}

	/**
	 * Lifecycle listener: a notification failure never fails a committed review.
	 *
	 * @param mixed $claim    Hydrated claim.
	 * @param mixed $decision Decision.
	 * @param mixed $adapter  Team-type adapter.
	 * @param mixed $context  Review context.
	 */
	public static function handle_reviewed( $claim, $decision, $adapter, $context = array() ): void {
		if ( ! is_array( $claim ) || ! is_string( $decision ) || ! $adapter instanceof TeamOnboardingAdapter ) {
			return;
		}
		try {
			self::on_reviewed( $claim, $decision, $adapter, is_array( $context ) ? $context : array() );
		} catch ( \Throwable $exception ) {
			self::log( 'team_claim_decision', $exception->getMessage() );
		}
	}

	/**
	 * Review-queue recipient: the same admin email existing approval notices use.
	 */
	public static function review_recipient(): string {
		/**
		 * Filter the address that receives team claim review alerts.
		 *
		 * @param string $recipient Defaults to the site admin email.
		 */
		return (string) apply_filters( 'extrachill_team_claim_review_recipient', (string) get_option( 'admin_email' ) );
	}

	/**
	 * Stage approval links and email the review queue about a new claim.
	 *
	 * @param array                 $claim   Hydrated pending claim.
	 * @param TeamOnboardingAdapter $adapter Team-type adapter.
	 * @param array                 $context Submission context (`evidence_url`).
	 */
	public static function on_submitted( array $claim, TeamOnboardingAdapter $adapter, array $context = array() ): void {
		$to = self::review_recipient();
		if ( ! is_email( $to ) ) {
			return;
		}
		$copy     = self::review_copy( $claim, $adapter );
		$links    = self::stage_review_links( $claim, $adapter, $copy['team_name'] );
		$claimant = get_userdata( (int) $claim['claimant_user_id'] );
		$name     = $claimant ? (string) $claimant->display_name : __( 'A user', 'extrachill-users' );
		$email    = $claimant ? (string) $claimant->user_email : '';
		$evidence = isset( $context['evidence_url'] ) ? esc_url_raw( (string) $context['evidence_url'] ) : '';

		$subject = sprintf(
			/* translators: 1: Team type, 2: Team name. */
			__( 'New %1$s claim to review: %2$s', 'extrachill-users' ),
			$adapter->team_type(),
			$copy['team_name']
		);

		$team = '' !== $copy['team_url']
			? '<a href="' . esc_url( $copy['team_url'] ) . '">' . esc_html( $copy['team_name'] ) . '</a>'
			: esc_html( $copy['team_name'] );
		$body = '<p>' . sprintf(
			/* translators: 1: Claimant name, 2: Claimant email, 3: Linked team name. */
			esc_html__( '%1$s (%2$s) claimed %3$s.', 'extrachill-users' ),
			esc_html( $name ),
			esc_html( $email ),
			$team
		) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Claim:', 'extrachill-users' ) . '</strong> #' . (int) $claim['id'] . ' (' . esc_html( $adapter->team_type() ) . ')</p>';
		if ( '' !== $evidence ) {
			$body .= '<p><strong>' . esc_html__( 'Evidence:', 'extrachill-users' ) . '</strong> <a href="' . esc_url( $evidence ) . '">' . esc_html( $evidence ) . '</a></p>';
		}
		if ( '' !== $links['approve'] ) {
			$body .= '<p><a href="' . esc_url( $links['approve'] ) . '">' . esc_html__( 'Approve this claim', 'extrachill-users' ) . '</a></p>';
		}
		if ( '' !== $links['reject'] ) {
			$body .= '<p><a href="' . esc_url( $links['reject'] ) . '">' . esc_html__( 'Reject this claim', 'extrachill-users' ) . '</a></p>';
		}
		if ( '' !== $copy['review_url'] ) {
			$body .= '<p><a href="' . esc_url( $copy['review_url'] ) . '">' . esc_html__( 'Open the review queue', 'extrachill-users' ) . '</a></p>';
		}
		$body .= '<p>' . sprintf(
			/* translators: %1$d: Claim ID. */
			esc_html__( 'Or from WP-CLI: wp extrachill users claims approve %1$d (or reject %1$d --reason="...").', 'extrachill-users' ),
			(int) $claim['id']
		) . '</p>';

		self::send(
			'team_claim_review',
			array(
				'to'        => $to,
				'subject'   => $subject,
				'from_name' => $copy['from_name'],
				'template'  => 'extrachill/minimal',
				'context'   => array(
					'subject_html' => esc_html( $subject ),
					'body_html'    => $body,
					'preheader'    => $subject,
				),
			)
		);
	}

	/**
	 * Email the claimant the decision.
	 *
	 * @param array                 $claim    Hydrated decided claim.
	 * @param string                $decision `approved` or `rejected`.
	 * @param TeamOnboardingAdapter $adapter  Team-type adapter.
	 * @param array                 $context  Review context (`reason`).
	 */
	public static function on_reviewed( array $claim, string $decision, TeamOnboardingAdapter $adapter, array $context = array() ): void {
		$claimant = get_userdata( (int) $claim['claimant_user_id'] );
		if ( ! $claimant || ! is_email( $claimant->user_email ) ) {
			return;
		}
		$copy   = self::decision_copy( $claim, $decision, $adapter );
		$reason = TeamOnboardingRepository::CLAIM_REJECTED === $decision ? trim( (string) ( $context['reason'] ?? '' ) ) : '';
		$body   = '<p>' . esc_html( $copy['intro'] ) . '</p>';
		if ( '' !== $reason ) {
			$body .= '<p><strong>' . esc_html__( 'Reason:', 'extrachill-users' ) . '</strong> ' . esc_html( $reason ) . '</p>';
		}
		if ( '' !== $copy['cta_url'] ) {
			$body .= '<p><a href="' . esc_url( $copy['cta_url'] ) . '">' . esc_html( $copy['cta_label'] ) . '</a></p>';
		}

		self::send(
			'team_claim_decision',
			array(
				'to'        => $claimant->user_email,
				'subject'   => $copy['subject'],
				'from_name' => $copy['from_name'],
				'template'  => 'extrachill/branded',
				'context'   => array(
					'recipient_name' => $claimant->display_name,
					'body_html'      => $body,
					'cta_url'        => $copy['cta_url'],
					'cta_label'      => $copy['cta_label'],
				),
			)
		);
	}

	/**
	 * Review-email copy with generic defaults.
	 *
	 * @param array                 $claim   Hydrated claim.
	 * @param TeamOnboardingAdapter $adapter Team-type adapter.
	 * @return array{team_name:string,team_url:string,review_url:string,from_name:string}
	 */
	public static function review_copy( array $claim, TeamOnboardingAdapter $adapter ): array {
		$team_id  = (int) $claim['team_id'];
		$defaults = array(
			'team_name'  => sprintf( '%s #%d', $adapter->team_type(), $team_id ),
			'team_url'   => '',
			'review_url' => '',
			'from_name'  => 'Extra Chill',
		);
		$copy     = self::supplies_copy( $adapter, 'claim_review_email' ) ? (array) call_user_func( array( $adapter, 'claim_review_email' ), $claim ) : array();
		return self::merge_copy( $defaults, $copy );
	}

	/**
	 * Decision-email copy with generic defaults.
	 *
	 * @param array                 $claim    Hydrated claim.
	 * @param string                $decision `approved` or `rejected`.
	 * @param TeamOnboardingAdapter $adapter  Team-type adapter.
	 * @return array{subject:string,intro:string,cta_label:string,cta_url:string,from_name:string}
	 */
	public static function decision_copy( array $claim, string $decision, TeamOnboardingAdapter $adapter ): array {
		$review   = self::review_copy( $claim, $adapter );
		$name     = $review['team_name'];
		$approved = TeamOnboardingRepository::CLAIM_APPROVED === $decision;
		if ( $approved ) {
			/* translators: %s: Team name. */
			$subject = sprintf( __( 'Your claim on %s was approved', 'extrachill-users' ), $name );
			/* translators: %s: Team name. */
			$intro = sprintf( __( 'Your claim on %s has been approved. You can now manage it on Extra Chill.', 'extrachill-users' ), $name );
		} else {
			/* translators: %s: Team name. */
			$subject = sprintf( __( 'Your claim on %s was not approved', 'extrachill-users' ), $name );
			/* translators: %s: Team name. */
			$intro = sprintf( __( 'We reviewed your claim on %s and could not approve it.', 'extrachill-users' ), $name );
		}
		$defaults = array(
			'subject'   => $subject,
			'intro'     => $intro,
			'cta_label' => $approved ? __( 'Manage it now', 'extrachill-users' ) : __( 'View the page', 'extrachill-users' ),
			'cta_url'   => $approved ? $adapter->accepted_url( (int) $claim['team_id'], true ) : $review['team_url'],
			'from_name' => $review['from_name'],
		);
		$copy     = self::supplies_copy( $adapter, 'claim_decision_email' ) ? (array) call_user_func( array( $adapter, 'claim_decision_email' ), $claim, $decision ) : array();
		return self::merge_copy( $defaults, $copy );
	}

	/**
	 * Stage approve and reject pending actions and sign their links.
	 *
	 * Data Machine's own reject path only discards a pending action (its apply
	 * handler never runs), so a rejection is staged as its own action whose
	 * acceptance rejects the claim. Without Data Machine, both links are empty
	 * and the email falls back to the manage-only review queue.
	 *
	 * @param array                 $claim     Hydrated pending claim.
	 * @param TeamOnboardingAdapter $adapter   Team-type adapter.
	 * @param string                $team_name Display name for the summaries.
	 * @return array{approve:string,reject:string}
	 */
	public static function stage_review_links( array $claim, TeamOnboardingAdapter $adapter, string $team_name ): array {
		$links = array(
			'approve' => '',
			'reject'  => '',
		);
		if ( ! class_exists( self::HELPER ) || ! class_exists( self::SIGNER ) || ! class_exists( self::RECEIPT ) ) {
			return $links;
		}
		foreach ( array(
			'approve' => TeamOnboardingRepository::CLAIM_APPROVED,
			'reject'  => TeamOnboardingRepository::CLAIM_REJECTED,
		) as $key => $decision ) {
			$input   = array(
				'team_type'        => $adapter->team_type(),
				'claim_id'         => (int) $claim['id'],
				'decision'         => $decision,
				'expected_version' => (int) $claim['version'],
			);
			$summary = sprintf( '%s %s claim #%d on %s', 'approve' === $key ? 'Approve' : 'Reject', $adapter->team_type(), (int) $claim['id'], $team_name );
			try {
				$links[ $key ] = self::stage_one( $input, $summary );
			} catch ( \Throwable $exception ) {
				self::log( 'team_claim_review', 'pending action staging failed: ' . $exception->getMessage() );
			}
		}
		return $links;
	}

	/**
	 * Stage one pending action and return its signed acceptance URL.
	 *
	 * @param array  $input   Apply input.
	 * @param string $summary Human summary.
	 * @return string Signed URL, or empty string when staging or signing fails.
	 */
	private static function stage_one( array $input, string $summary ): string {
		$helper = self::HELPER;
		$staged = $helper::stage(
			array(
				'kind'            => self::ACTION_KIND,
				'summary'         => $summary,
				'apply_input'     => $input,
				'preview_data'    => $input + array( 'summary' => $summary ),
				'ttl'             => self::ACTION_TTL,
				'resolver_grants' => array(
					array(
						'type'  => 'operator',
						'kinds' => array( self::ACTION_KIND ),
					),
				),
			)
		);
		if ( ! is_array( $staged ) || ( isset( $staged['staged'] ) && false === $staged['staged'] ) ) {
			return '';
		}
		$action_id = (string) ( $staged['action_id'] ?? $staged['payload']['pending_action']['action_id'] ?? $staged['payload']['action_id'] ?? '' );
		if ( '' === $action_id ) {
			return '';
		}
		$signer = self::SIGNER;
		$signed = $signer::execute(
			array(
				'action_id' => $action_id,
				'lifetime'  => self::ACTION_TTL,
			)
		);
		return is_array( $signed ) && ! empty( $signed['success'] ) ? (string) ( $signed['approve_url'] ?? '' ) : '';
	}

	/**
	 * Register the pending-action handler only when the receipt authority exists.
	 *
	 * @param mixed $handlers Registered handlers.
	 * @return mixed
	 */
	public static function action_handlers( $handlers ) {
		if ( is_array( $handlers ) && class_exists( self::RECEIPT ) ) {
			$handlers[ self::ACTION_KIND ] = array(
				'apply'       => array( self::class, 'apply_action' ),
				'can_resolve' => array( self::class, 'can_resolve' ),
			);
		}
		return $handlers;
	}

	/**
	 * Signed links authorize the link holder; otherwise require a network admin.
	 *
	 * @param mixed  $payload  Pending-action payload.
	 * @param string $decision Resolution decision.
	 * @param int    $user_id  Resolving user.
	 * @param array  $context  Resolver context.
	 * @return true|\WP_Error
	 */
	public static function can_resolve( $payload, $decision, $user_id, $context = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBefore -- Data Machine handler signature.
		if ( is_array( $context ) && 'signed_url' === ( $context['resolution_transport'] ?? '' ) ) {
			return true;
		}
		if ( (int) $user_id > 0 && user_can( (int) $user_id, 'manage_network_options' ) ) {
			return true;
		}
		return new \WP_Error( 'team_claim_forbidden', __( 'Only a network administrator can review team claims.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	/**
	 * Consume the one-time authorization, then record the review decision.
	 *
	 * @param array $input   Stored apply input.
	 * @param array $payload Canonical pending-action payload.
	 * @param array $receipt One-time authorization receipt.
	 * @return array|\WP_Error Decided claim.
	 */
	public static function apply_action( array $input, array $payload, array $receipt ) {
		if ( ! class_exists( self::RECEIPT ) ) {
			return new \WP_Error( 'team_claim_review_unavailable', __( 'Pending-action review is unavailable.', 'extrachill-users' ), array( 'status' => 503 ) );
		}
		$subject    = (string) ( $payload['agent'] ?? $payload['creator'] ?? '' );
		$workspace  = isset( $payload['workspace'] ) && is_array( $payload['workspace'] ) ? $payload['workspace'] : array();
		$receipts   = self::RECEIPT;
		$authorized = $receipts::consume( $receipt, self::ACTION_KIND, self::ACTION_KIND, $input, $input, $subject, $workspace );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}
		$actor = self::reviewer_actor();
		if ( $actor < 1 ) {
			return new \WP_Error( 'team_claim_reviewer_missing', __( 'No operator account can record this claim review.', 'extrachill-users' ), array( 'status' => 503 ) );
		}
		return self::review(
			sanitize_key( (string) ( $input['team_type'] ?? '' ) ),
			$actor,
			absint( $input['claim_id'] ?? 0 ),
			sanitize_key( (string) ( $input['decision'] ?? '' ) ),
			absint( $input['expected_version'] ?? 0 )
		);
	}

	/**
	 * Route a review to the team type's owner, defaulting to the generic service.
	 *
	 * Team types whose approval needs extra policy (artist claims bind the
	 * artist first) register a reviewer on `extrachill_users_team_claim_reviewer`.
	 *
	 * @param string $team_type        Claim team type.
	 * @param int    $actor_user_id    Reviewer.
	 * @param int    $claim_id         Claim ID.
	 * @param string $decision         `approved` or `rejected`.
	 * @param int    $expected_version Expected claim version.
	 * @param string $reason           Optional note shared with the claimant.
	 * @return array|\WP_Error
	 */
	public static function review( string $team_type, int $actor_user_id, int $claim_id, string $decision, int $expected_version, string $reason = '' ) {
		/**
		 * Filter the callable that reviews claims of one team type.
		 *
		 * @param callable|null $reviewer  fn( int $actor, int $claim_id, string $decision, int $version, string $reason ).
		 * @param string        $team_type Claim team type.
		 */
		$reviewer = apply_filters( 'extrachill_users_team_claim_reviewer', null, $team_type );
		if ( is_callable( $reviewer ) ) {
			return call_user_func( $reviewer, $actor_user_id, $claim_id, $decision, $expected_version, $reason );
		}
		$adapter = TeamOnboardingAdapters::get( $team_type );
		if ( ! $adapter || ! in_array( 'claims', $adapter->operations(), true ) ) {
			return new \WP_Error( 'team_claims_unsupported', __( 'This team type does not support claims.', 'extrachill-users' ), array( 'status' => 400 ) );
		}
		return ( new TeamOnboardingService( $adapter ) )->review_claim( $actor_user_id, $claim_id, $decision, $expected_version, $reason );
	}

	/**
	 * The operator a signed-link review is recorded as.
	 *
	 * Signed links resolve anonymously, so the review is attributed to the
	 * current user when they can review, else the review-queue recipient's
	 * account, else the first network super admin.
	 */
	public static function reviewer_actor(): int {
		$candidates = array( get_current_user_id() );
		$recipient  = get_user_by( 'email', self::review_recipient() );
		if ( $recipient instanceof \WP_User ) {
			$candidates[] = (int) $recipient->ID;
		}
		foreach ( function_exists( 'get_super_admins' ) ? get_super_admins() : array() as $login ) {
			$user = get_user_by( 'login', $login );
			if ( $user instanceof \WP_User ) {
				$candidates[] = (int) $user->ID;
			}
		}
		$actor = 0;
		foreach ( $candidates as $candidate ) {
			if ( $candidate > 0 && user_can( $candidate, 'manage_options' ) ) {
				$actor = $candidate;
				break;
			}
		}
		/**
		 * Filter the operator a signed-link claim review is recorded as.
		 *
		 * @param int $actor Resolved operator user ID, or 0.
		 */
		return (int) apply_filters( 'extrachill_team_claim_review_actor', $actor );
	}

	/**
	 * Whether an adapter supplies one claim copy method.
	 *
	 * Implementing TeamClaimEmailCopy is the documented contract; a matching
	 * public method is also accepted so a consumer plugin released before this
	 * Users version can ship copy without a fatal missing-interface error.
	 *
	 * @param TeamOnboardingAdapter $adapter Team-type adapter.
	 * @param string                $method  Copy method name.
	 */
	private static function supplies_copy( TeamOnboardingAdapter $adapter, string $method ): bool {
		return $adapter instanceof TeamClaimEmailCopy || is_callable( array( $adapter, $method ) );
	}

	/**
	 * Overlay non-empty adapter strings on the defaults.
	 *
	 * @param array $defaults Default copy.
	 * @param array $copy     Adapter copy.
	 */
	private static function merge_copy( array $defaults, array $copy ): array {
		foreach ( $defaults as $key => $value ) {
			if ( isset( $copy[ $key ] ) && is_scalar( $copy[ $key ] ) && '' !== (string) $copy[ $key ] ) {
				$defaults[ $key ] = (string) $copy[ $key ];
			} else {
				$defaults[ $key ] = (string) $value;
			}
		}
		return $defaults;
	}

	/**
	 * Queue one transactional email, logging a failure.
	 *
	 * @param string $context Log context.
	 * @param array  $args    ec_send_email_queued() arguments.
	 */
	private static function send( string $context, array $args ): bool {
		$result = function_exists( 'ec_send_email_queued' )
			? ec_send_email_queued( $args )
			: array(
				'success' => false,
				'error'   => 'ec_send_email_queued() is unavailable.',
			);
		if ( ! empty( $result['success'] ) ) {
			return true;
		}
		$error = (string) ( $result['error'] ?? 'unknown error' );
		self::log( $context, sprintf( 'email to %s failed: %s', (string) $args['to'], $error ) );
		return false;
	}

	/**
	 * Operational log line.
	 *
	 * @param string $context Log context.
	 * @param string $message Message.
	 */
	private static function log( string $context, string $message ): void {
		error_log( sprintf( 'extrachill-users %s notification: %s', $context, $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Canonical operational logging surface.
	}
}
