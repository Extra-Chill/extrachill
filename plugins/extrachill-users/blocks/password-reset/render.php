<?php
/**
 * Password Reset Block Server-Side Render
 *
 * @package ExtraChillUsers
 */

if ( is_user_logged_in() ) {
	$logged_in_user = wp_get_current_user();
	?>
	<div class="password-reset-form">
		<p><strong>You're already logged in as <?php echo esc_html( $logged_in_user->display_name ); ?></strong></p>
		<p>
			<a href="<?php echo esc_url( home_url() ); ?>" class="button-primary button-medium">Go to Homepage</a>
			<a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" class="button-tertiary button-medium">Log Out</a>
		</p>
	</div>
	<?php
	return;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reset link query params; auth via check_password_reset_key() below using the key itself as the credential.
$password_reset_action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : 'request';
$key                   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
$login                 = isset( $_GET['login'] ) ? sanitize_text_field( wp_unslash( $_GET['login'] ) ) : '';
// phpcs:enable WordPress.Security.NonceVerification.Recommended

if ( 'reset' === $password_reset_action && ! empty( $key ) && ! empty( $login ) ) {
	$user = check_password_reset_key( $key, $login );

	if ( is_wp_error( $user ) ) {
		extrachill_set_notice( __( 'This password reset link is invalid or has expired. Please request a new one.', 'extrachill-users' ), 'error' );
		wp_safe_redirect( home_url( user_trailingslashit( '/reset-password' ) ) );
		exit;
	}

	$is_claim = function_exists( 'ec_users_is_account_unclaimed' ) && ec_users_is_account_unclaimed( $user->ID );
	?>
	<div class="password-reset-form">
		<?php if ( $is_claim ) : ?>
			<h2><?php esc_html_e( 'Set a password', 'extrachill-users' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: %s: account email address. */
					esc_html__( 'Your account is ready. Pick a password to finish it, then log in any time with %s.', 'extrachill-users' ),
					'<strong>' . esc_html( $user->user_email ) . '</strong>'
				);
				?>
			</p>
		<?php else : ?>
			<h2><?php esc_html_e( 'Set New Password', 'extrachill-users' ); ?></h2>
			<p><?php esc_html_e( 'Enter your new password below.', 'extrachill-users' ); ?></p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_reset_password">
			<?php EC_Redirect_Handler::render_hidden_fields(); ?>
			<?php wp_nonce_field( 'ec_reset_password', 'ec_reset_password_nonce' ); ?>
			<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
			<input type="hidden" name="login" value="<?php echo esc_attr( $login ); ?>">

			<label for="pass1"><?php esc_html_e( 'New Password', 'extrachill-users' ); ?></label>
			<input type="password" name="pass1" id="pass1" required minlength="8">

			<label for="pass2"><?php esc_html_e( 'Confirm Password', 'extrachill-users' ); ?></label>
			<input type="password" name="pass2" id="pass2" required minlength="8">

			<input type="submit" class="button-primary button-medium" value="<?php echo esc_attr( $is_claim ? __( 'Set password', 'extrachill-users' ) : __( 'Reset Password', 'extrachill-users' ) ); ?>">
		</form>
	</div>
	<?php
} else {
	?>
	<div class="password-reset-form">
		<h2><?php esc_html_e( 'Reset Your Password', 'extrachill-users' ); ?></h2>
		<p><?php esc_html_e( 'Enter your email or username and we\'ll send you a link to reset your password.', 'extrachill-users' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_password_reset_request">
			<?php EC_Redirect_Handler::render_hidden_fields(); ?>
			<?php wp_nonce_field( 'ec_password_reset_request', 'ec_password_reset_nonce' ); ?>

			<label for="user_login"><?php esc_html_e( 'Email or Username', 'extrachill-users' ); ?></label>
			<input type="text" name="user_login" id="user_login" required>

			<input type="submit" class="button-primary button-medium" value="<?php esc_attr_e( 'Send Reset Link', 'extrachill-users' ); ?>">
		</form>

		<p><a href="<?php echo esc_url( home_url( user_trailingslashit( '/login' ) ) ); ?>"><?php esc_html_e( '← Back to Login', 'extrachill-users' ); ?></a></p>
	</div>
	<?php
}
