<?php
/**
 * Correction mode of the event submission block, included by render.php.
 *
 * @var string       $endpoint   Submission endpoint URL.
 * @var string       $rest_nonce REST nonce.
 * @var bool         $is_member  Whether the visitor is signed in.
 * @var string       $form_id    Unique form ID.
 * @var WP_Post|null $event      Event to correct, or null when it is unavailable.
 */

defined( 'ABSPATH' ) || exit;

use ExtraChillEvents\Abilities\EventCorrectionRequest;
?>
<div class="ec-event-submission" data-endpoint="<?php echo esc_url( $endpoint ); ?>"
	data-member="<?php echo $is_member ? '1' : '0'; ?>"
	data-email-endpoint="<?php echo $is_member || ! $event ? '' : esc_url( rest_url( 'extrachill/v1/event-submissions/email' ) ); ?>"
	data-nonce-url="<?php echo $is_member ? esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ) : ''; ?>"
	data-login-url="<?php echo $is_member ? esc_url( wp_login_url() ) : ''; ?>"
	data-rest-nonce="<?php echo esc_attr( $rest_nonce ); ?>"
	data-success-message="<?php esc_attr_e( 'Thanks! The team will review your correction.', 'extrachill-events' ); ?>">
	<div class="ec-event-submission__inner">
		<h2 class="ec-event-submission__headline"><?php esc_html_e( 'Suggest a correction', 'extrachill-events' ); ?></h2>
		<?php if ( ! $event ) : ?>
			<p><?php esc_html_e( 'This event listing is not available.', 'extrachill-events' ); ?></p>
		<?php else : ?>
			<p><a href="<?php echo esc_url( (string) get_permalink( $event ) ); ?>"><?php echo esc_html( get_the_title( $event ) ); ?></a></p>
			<p><?php esc_html_e( 'The team will review your suggestion before changing the listing.', 'extrachill-events' ); ?></p>
			<form class="ec-event-submission__form" data-ec-track="off" method="post" aria-label="<?php esc_attr_e( 'Event correction', 'extrachill-events' ); ?>">
				<input type="hidden" name="correction_event_id" value="<?php echo esc_attr( (string) $event->ID ); ?>" />
				<div class="ec-event-submission__field">
					<label for="<?php echo esc_attr( $form_id ); ?>-problem"><?php esc_html_e( 'What is wrong?', 'extrachill-events' ); ?></label>
					<textarea id="<?php echo esc_attr( $form_id ); ?>-problem" name="correction_problem" rows="2" maxlength="<?php echo esc_attr( (string) EventCorrectionRequest::MAX_LENGTH ); ?>" required></textarea>
				</div>
				<div class="ec-event-submission__field">
					<label for="<?php echo esc_attr( $form_id ); ?>-detail"><?php esc_html_e( 'What is the correct detail?', 'extrachill-events' ); ?></label>
					<textarea id="<?php echo esc_attr( $form_id ); ?>-detail" name="correction_detail" rows="2" maxlength="<?php echo esc_attr( (string) EventCorrectionRequest::MAX_LENGTH ); ?>" required></textarea>
				</div>
				<div class="ec-event-submission__field">
					<label for="<?php echo esc_attr( $form_id ); ?>-source"><?php esc_html_e( 'Source link (optional)', 'extrachill-events' ); ?></label>
					<input type="url" id="<?php echo esc_attr( $form_id ); ?>-source" name="correction_source" maxlength="2048" />
				</div>
				<?php
				$has_email_fallback = true;
				require __DIR__ . '/turnstile.php';
				?>
				<?php if ( ! $is_member ) : ?>
					<div class="ec-event-submission__field" data-ec-event-email-contact hidden>
						<label for="<?php echo esc_attr( $form_id ); ?>-contact-email"><?php esc_html_e( 'Email address (only used to send your confirmation link)', 'extrachill-events' ); ?></label>
						<input type="email" id="<?php echo esc_attr( $form_id ); ?>-contact-email" name="contact_email" autocomplete="email" maxlength="254" disabled />
					</div>
				<?php endif; ?>
				<div class="ec-event-submission__actions">
					<button type="submit" class="button-primary button-large"><?php esc_html_e( 'Send correction', 'extrachill-events' ); ?></button>
					<?php if ( ! $is_member ) : ?>
						<button type="button" class="button-primary button-medium" data-ec-event-email hidden><?php esc_html_e( 'Email me a link to finish', 'extrachill-events' ); ?></button>
					<?php endif; ?>
					<div class="ec-event-submission__status" aria-live="polite"></div>
				</div>
			</form>
		<?php endif; ?>
	</div>
</div>
