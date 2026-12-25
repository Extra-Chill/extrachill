<?php
/**
 * No results template for empty search results and missing content
 *
 * Displays contextual messages and search forms for different scenarios.
 * Provides admin links for post creation when appropriate.
 *
 * @package ExtraChill
 * @since 1.0.0
 */

if ( ! function_exists( 'extrachill_no_results' ) ) :
	function extrachill_no_results() {
		?>
		<section class="no-results not-found">

			<div class="page-content">
				<?php if ( is_home() && current_user_can( 'publish_posts' ) ) : ?>

					<p>
					<?php
					printf(
						/* translators: %1$s: URL to the post creation screen. */
						wp_kses_post( __( 'Ready to publish your first post? <a href="%1$s">Get started here</a>.', 'extrachill' ) ),
						esc_url( admin_url( 'post-new.php' ) )
					);
					?>
					</p>

				<?php elseif ( is_search() ) : ?>

					<?php
					// The footer's online stats aren't a next step for an empty search.
					remove_action( 'extrachill_before_footer', 'extrachill_users_maybe_display_online_stats' );
					$community_url = ec_get_site_url( 'community' );
					?>
					<p><?php esc_html_e( 'No results found. Try another search or explore the community.', 'extrachill' ); ?></p>
					<p>
						<?php if ( $community_url ) : ?>
							<a href="<?php echo esc_url( trailingslashit( $community_url ) . 'recent' ); ?>"><?php esc_html_e( 'Browse recent topics', 'extrachill' ); ?></a><br>
							<a href="<?php echo esc_url( trailingslashit( $community_url ) . 'forums' ); ?>"><?php esc_html_e( 'Browse all forums', 'extrachill' ); ?></a><br>
						<?php endif; ?>
						<?php if ( function_exists( 'extrachill_resolve_search_scope' ) && function_exists( 'extrachill_search_scope_query_var' ) ) : ?>
							<?php
							$use_network = 'network' !== extrachill_resolve_search_scope();
							$scope_var   = extrachill_search_scope_query_var();
							$scope_url   = add_query_arg(
								array(
									's'        => rawurlencode( get_search_query( false ) ),
									$scope_var => $use_network ? 'network' : 'site',
								),
								home_url( '/' )
							);
							?>
							<a href="<?php echo esc_url( $scope_url ); ?>"><?php echo $use_network ? esc_html__( 'Search the whole network', 'extrachill' ) : esc_html__( 'Search only this site', 'extrachill' ); ?></a>
						<?php endif; ?>
					</p>
					<?php extrachill_search_form(); ?>

				<?php else : ?>

					<p><?php esc_html_e( 'It seems we can&rsquo;t find what you&rsquo;re looking for. Perhaps searching can help.', 'extrachill' ); ?></p>
					<?php extrachill_search_form(); ?>

				<?php endif; ?>
			</div><!-- .page-content -->

		</section><!-- .no-results -->
		<?php
	}
endif;
