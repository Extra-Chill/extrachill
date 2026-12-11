<?php
/**
 * Social Media screen markup. All campaign actions are restricted to the selected team.
 *
 * @package ExtraChillSocials
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="ec-surface-card ec-card-padding">
	<h1><?php esc_html_e( 'Social Media', 'extrachill-socials' ); ?></h1>
	<div class="notice notice-info">
		<p><?php esc_html_e( 'Only people who comment with a matching keyword receive a DM. On free teams, polling can take up to 15 minutes. Supporter teams get instant delivery via webhooks. People who don’t follow you get the DM in Message Requests.', 'extrachill-socials' ); ?></p>
		<p><?php esc_html_e( 'Music isn’t available through the API. Collaborators and tags can only be set when publishing.', 'extrachill-socials' ); ?></p>
		<p><?php esc_html_e( 'Free: one connected account and one active campaign. Supporter: unlimited accounts and campaigns, instant delivery, click stats, and 20-slide carousels.', 'extrachill-socials' ); ?></p>
	</div>
	<?php if ( ! $supported ) : ?>
		<p class="notice notice-info"><?php echo esc_html( ec_socials_campaigns_coming_soon()->get_error_message() ); ?></p>
	<?php endif; ?>
	<?php if ( ! $team ) : ?>
		<?php if ( ! is_user_logged_in() ) : ?>
			<p><a href="<?php echo esc_url( wp_login_url( ec_socials_screen_url() ) ); ?>"><?php esc_html_e( 'Sign in to manage Social Media.', 'extrachill-socials' ); ?></a></p>
		<?php else : ?>
			<p><?php esc_html_e( 'You don’t manage any teams yet.', 'extrachill-socials' ); ?></p>
		<?php endif; ?>
	<?php else : ?>
		<form method="get" action="<?php echo esc_url( get_home_url( ec_socials_campaign_blog_id(), '/' ) ); ?>">
			<input type="hidden" name="team_socials" value="1">
			<label for="ec-socials-team"><?php esc_html_e( 'Team', 'extrachill-socials' ); ?></label>
			<select id="ec-socials-team" name="team">
				<?php foreach ( $teams as $choice ) : ?>
					<option value="<?php echo esc_attr( $choice['team_type'] . ':' . $choice['team_id'] ); ?>" <?php selected( $choice === $team ); ?>>
						<?php echo esc_html( ucfirst( $choice['team_type'] ) . ' #' . $choice['team_id'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button-2 button-small"><?php esc_html_e( 'Open team', 'extrachill-socials' ); ?></button>
		</form>
		<?php if ( is_wp_error( $error ) ) : ?>
			<p class="notice notice-error" role="alert"><?php echo esc_html( $error->get_error_message() ); ?></p>
		<?php endif; ?>
		<?php
		$team_url    = ec_socials_screen_url( $team['team_type'], $team['team_id'] );
		$nonce_scope = 'ec_socials_' . $team['team_type'] . '_' . $team['team_id'];
		$connect_url = ec_socials_team_connect_url( $team );
		?>
		<h2><?php esc_html_e( 'Instagram', 'extrachill-socials' ); ?></h2>
		<?php if ( $connect_url ) : ?>
			<p><a class="button-2 button-small" href="<?php echo esc_url( $connect_url ); ?>"><?php esc_html_e( 'Connect Instagram', 'extrachill-socials' ); ?></a></p>
		<?php elseif ( ! $accounts ) : ?>
			<p class="notice notice-info"><?php esc_html_e( 'Connecting Instagram accounts for teams is coming soon.', 'extrachill-socials' ); ?></p>
		<?php endif; ?>
		<?php if ( $accounts ) : ?>
			<ul>
				<?php foreach ( $accounts as $account ) : ?>
					<li><a href="<?php echo esc_url( add_query_arg( 'account', $account['account_ref'], $team_url ) ); ?>" <?php if ( $ref === $account['account_ref'] ) { echo 'aria-current="true"'; } ?>><?php echo esc_html( $account['name'] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( is_wp_error( $posts ) ) : ?>
			<p class="notice notice-error"><?php echo esc_html( $posts->get_error_message() ); ?></p>
		<?php elseif ( ! empty( $posts['items'] ) ) : ?>
			<h2><?php esc_html_e( 'Enable a campaign', 'extrachill-socials' ); ?></h2>
			<form method="post" action="<?php echo esc_url( add_query_arg( 'account', $ref, $team_url ) ); ?>">
				<?php wp_nonce_field( $nonce_scope ); ?>
				<input type="hidden" name="operation" value="campaigns-save">
				<input type="hidden" name="account" value="<?php echo esc_attr( $ref ); ?>">
				<p><label><?php esc_html_e( 'Recent post', 'extrachill-socials' ); ?>
					<select name="media_id" required>
						<?php foreach ( $posts['items'] as $post ) : ?>
							<option value="<?php echo esc_attr( $post['id'] ); ?>"><?php echo esc_html( $post['timestamp'] . ' ' . ( wp_trim_words( $post['caption'], 12 ) ?: $post['id'] ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label></p>
				<p><label><?php esc_html_e( 'Keywords (comma-separated)', 'extrachill-socials' ); ?> <input name="keywords" required></label></p>
				<p><label><?php esc_html_e( 'Destination type', 'extrachill-socials' ); ?>
					<select name="destination_mode">
						<option value="create"><?php esc_html_e( 'Create team Short Link', 'extrachill-socials' ); ?></option>
						<?php if ( ! is_wp_error( $links ) && $links ) : ?>
							<option value="existing"><?php esc_html_e( 'Use existing team Short Link', 'extrachill-socials' ); ?></option>
						<?php endif; ?>
						<option value="direct"><?php esc_html_e( 'Use destination URL directly', 'extrachill-socials' ); ?></option>
					</select>
				</label></p>
				<?php if ( ! is_wp_error( $links ) && $links ) : ?>
					<p><label><?php esc_html_e( 'Existing Short Link', 'extrachill-socials' ); ?>
						<select name="short_link_id">
							<option value=""><?php esc_html_e( 'Select a link', 'extrachill-socials' ); ?></option>
							<?php foreach ( $links as $link ) : ?>
								<option value="<?php echo esc_attr( (string) $link['id'] ); ?>"><?php echo esc_html( $link['label'] . ' — ' . $link['short_url'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</label></p>
				<?php endif; ?>
				<p><label><?php esc_html_e( 'Destination URL (for new or direct links)', 'extrachill-socials' ); ?> <input type="url" name="destination_url"></label></p>
				<p><label><?php esc_html_e( 'Title (optional)', 'extrachill-socials' ); ?> <input name="title"></label></p>
				<p><label><?php esc_html_e( 'DM template (supports {url} and {title})', 'extrachill-socials' ); ?> <textarea name="template" required></textarea></label></p>
				<button type="submit" class="button-1 button-medium"><?php esc_html_e( 'Enable campaign', 'extrachill-socials' ); ?></button>
			</form>
		<?php elseif ( $supported && $ref ) : ?>
			<p><?php esc_html_e( 'No recent posts were found for this account.', 'extrachill-socials' ); ?></p>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Campaigns', 'extrachill-socials' ); ?></h2>
		<?php if ( ! $items ) : ?>
			<p><?php esc_html_e( 'No campaigns yet.', 'extrachill-socials' ); ?></p>
		<?php endif; ?>
		<ul>
			<?php foreach ( $items as $item ) : ?>
				<li>
					<strong><?php echo esc_html( ec_socials_parse_account_ref( $item['account_ref'] )['name'] . ' — ' . $item['media_id'] ); ?></strong>
					<p><?php echo esc_html( $item['enabled'] ? __( 'Active', 'extrachill-socials' ) : __( 'Disabled', 'extrachill-socials' ) ); ?></p>
					<dl>
						<dt><?php esc_html_e( 'Sent', 'extrachill-socials' ); ?></dt><dd><?php echo esc_html( (string) ( $item['sent'] ?? '—' ) ); ?></dd>
						<dt><?php esc_html_e( 'Skipped', 'extrachill-socials' ); ?></dt><dd><?php echo esc_html( (string) ( $item['skipped'] ?? '—' ) ); ?></dd>
						<dt><?php esc_html_e( 'Last run', 'extrachill-socials' ); ?></dt><dd><?php echo esc_html( (string) ( $item['last_run'] ?? '—' ) ); ?></dd>
					</dl>
					<?php if ( $item['enabled'] && ec_socials_campaigns_supported( 'campaigns-disable' ) ) : ?>
						<form method="post" action="<?php echo esc_url( $team_url ); ?>">
							<?php wp_nonce_field( $nonce_scope ); ?>
							<input type="hidden" name="operation" value="campaigns-disable">
							<input type="hidden" name="account" value="<?php echo esc_attr( $item['account_ref'] ); ?>">
							<input type="hidden" name="media_id" value="<?php echo esc_attr( $item['media_id'] ); ?>">
							<input type="hidden" name="blog_id" value="<?php echo esc_attr( (string) $item['blog_id'] ); ?>">
							<button type="submit" class="button-3 button-small"><?php esc_html_e( 'Disable campaign', 'extrachill-socials' ); ?></button>
						</form>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>
