<?php
/**
 * The template for displaying archive pages for the News Wire CPT.
 *
 * @link https://developer.wordpress.org/themes/basics/template-hierarchy/
 *
 * @package ExtraChillNewsWire
 * @since 0.1.0
 */

get_header();
do_action( 'extrachill_before_body_content' );
?>

	<div class="news-wire-page">

			<?php
			// Display breadcrumbs
			extrachill_breadcrumbs(); // @phpstan-ignore function.notFound (Provided by the required Extra Chill theme.)
			?>

				<header class="page-header">
					<div class="archive-header-row">
						<h1 class="page-title">News Wire</h1>
						<div class="archive-header-actions"><?php do_action( 'extrachill_archive_header_actions' ); ?></div>
					</div>
				</header><!-- .page-header -->
				<div class="taxonomy-description">Music news across festivals, releases, tours, the industry, and local scenes.</div>

				<?php
				do_action( 'extrachill_archive_below_description' );

				// Outside the loop check, so filters that match nothing can still be changed.
				do_action( 'extrachill_archive_above_posts' );

				if ( have_posts() ) :
					?>

					<?php
					// --- Display Last Updated Time ---
					$latest_post         = get_posts(array(
						'numberposts' => 1,
						'post_type'   => ec_news_wire_post_types(),
						'orderby'     => 'modified',
						'order'       => 'DESC',
					));
					$last_updated_string = '';

					if ( ! empty($latest_post) ) {
						$last_updated_string = 'Last updated: ' . get_the_modified_date('F j, Y \a\t g:i A', $latest_post[0]->ID);
					}

					// Output the string if it was generated
					if ( ! empty($last_updated_string) ) :
						?>
					<div class="news-wire-last-updated">
						<?php echo esc_html($last_updated_string); ?>
					</div>
					<?php endif; ?>
					<?php // --- End Display Last Updated Time --- ?>

				<div class="news-wire-grid-container full-width-breakout ec-mobile-full-width-panel">
					<div id="news-wire-posts-container" class="news-wire-grid">
					<?php
					/* Start the Loop */
					while ( have_posts() ) :
						the_post();
						/**
						 * Include the Post-Format-specific template for the content.
						 * If you want to override this in a child theme, then include a file
						 * called content-___.php (where ___ is the Post Format name) and that will be used instead.
						 */
						// Use plugin's content card
						require __DIR__ . '/content-card.php';
					endwhile;
					?>
					</div><!-- #news-wire-posts-container.news-wire-grid -->

					</div><!-- .news-wire-grid-container -->

				<div class="ec-edge-gutter"><?php extrachill_pagination( null, 'news-wire', 'post' ); // @phpstan-ignore function.notFound (Provided by the required Extra Chill theme.) ?></div>

				<?php elseif ( ec_news_wire_archive_is_filtered() ) : ?>
					<div class="notice notice-info">
						<p>No stories match these filters. Try a different search, festival, or location, or <a href="<?php echo esc_url( ec_news_wire_archive_url() ); ?>">see all stories</a>.</p>
					</div>
				<?php else : ?>
					<?php extrachill_no_results(); // @phpstan-ignore function.notFound (Provided by the required Extra Chill theme.) ?>
				<?php endif; ?>

				<!-- Community CTA -->
				<div class="forum-cta-container">
					<h2 class="forum-cta-title">Join our Community!</h2>
					<p class="forum-cta-description">Talk about new releases, tours, festivals, and your local scene with other music fans in our community forum.</p>
					<?php $community_url = ec_get_site_url( 'community' ); ?>
					<a href="<?php echo esc_url( trailingslashit( $community_url ) . 'r/music-discussion' ); ?>" class="forum-cta-link button-secondary button-medium" target="_blank" rel="noopener noreferrer">Visit the Forum</a>
				</div>

				<!-- News Wire FAQ Section -->
				<div class="news-wire-faq-container">
					<h2 class="faq-section-title">News Wire FAQ</h2>
					<div class="faq-accordion">
						
						<div class="faq-item">
							<button id="faq-question-1" class="faq-question" aria-expanded="false" aria-controls="faq-answer-1">What is the News Wire?</button>
							<div id="faq-answer-1" class="faq-answer" role="region" aria-labelledby="faq-question-1" hidden>
								<p>The News Wire brings together music news from our sources, including festival announcements, releases, tours, industry updates, and local scenes.</p>
							</div>
						</div>

						<div class="faq-item">
							<button id="faq-question-2" class="faq-question" aria-expanded="false" aria-controls="faq-answer-2">How does it work?</button>
							<div id="faq-answer-2" class="faq-answer" role="region" aria-labelledby="faq-question-2" hidden>
								<p>Our system automatically monitors official news outlets, festival sources, and online discussions (like Reddit) for updates. This data is then processed using AI to aggregate and summarize the information. While we strive for accuracy, always double-check the official festival website or source for the most current and definitive details.</p>
							</div>
						</div>

						<div class="faq-item">
							<button id="faq-question-3" class="faq-question" aria-expanded="false" aria-controls="faq-answer-3">Is it accurate?</button>
					<div id="faq-answer-3" class="faq-answer" role="region" aria-labelledby="faq-question-3" hidden>
						<p>We include fact-checking steps in our AI aggregation process and manually clean up entries that we notice are incorrect. However, due to the high volume of information and the nature of automated processing, occasional inaccuracies may slip through. If you spot something wrong, post in the Music Festivals forum or contact us directly so we can verify and update the entry.</p>
					</div>

						</div>

						<div class="faq-item">
							<button id="faq-question-4" class="faq-question" aria-expanded="false" aria-controls="faq-answer-4">How often is it updated?</button>
							<div id="faq-answer-4" class="faq-answer" role="region" aria-labelledby="faq-question-4" hidden>
								<p>The News Wire is updated multiple times per day as new information becomes available. We aim to bring you news as close to real-time as possible.</p>
							</div>
						</div>

						<div class="faq-item">
							<button id="faq-question-5" class="faq-question" aria-expanded="false" aria-controls="faq-answer-5">How can I follow along?</button>
							<div id="faq-answer-5" class="faq-answer" role="region" aria-labelledby="faq-question-5" hidden>
								<p>Stay plugged in! We share links to News Wire updates all day, every day on our social media channels.</p>
									<ul>
										<li><a href="https://x.com/extra_chill" target="_blank" rel="noopener noreferrer">X (formerly Twitter)</a></li>
										<li><a href="https://www.facebook.com/extrachill" target="_blank" rel="noopener noreferrer">Facebook</a></li>
										<li><a href="https://bsky.app/profile/festivalwire.bsky.social" target="_blank" rel="noopener noreferrer">BlueSky</a></li>
									</ul>
							</div>
						</div>

						<div class="faq-item">
							<button id="faq-question-6" class="faq-question" aria-expanded="false" aria-controls="faq-answer-6">How do the filters work?</button>
							<div id="faq-answer-6" class="faq-answer" role="region" aria-labelledby="faq-question-6" hidden>
								<p>Start typing a festival or location at the top of the page and pick a name from the list to see only those stories. You can use one filter or both, change the order, and search for a word. If what you typed fits more than one name, or none, a message by the field tells you what to do next. Select "Reset filters" to start over.</p>
							</div>
						</div>
						
					<div class="faq-item">
						<button id="faq-question-7" class="faq-question" aria-expanded="false" aria-controls="faq-answer-7">How do I share corrections or leads?</button>
						<div id="faq-answer-7" class="faq-answer" role="region" aria-labelledby="faq-question-7" hidden>
							<p>Use the Music Festivals forum or contact the editorial team directly if you spot something that needs attention. We monitor community reports and update the News Wire accordingly.</p>
						</div>
					</div>


						<div class="faq-item">
							<button id="faq-question-8" class="faq-question" aria-expanded="false" aria-controls="faq-answer-8">Why isn't my festival listed?</button>
							<div id="faq-answer-8" class="faq-answer" role="region" aria-labelledby="faq-question-8" hidden>
								<p>The festivals included depend on the sources our automated system monitors (official sites, news outlets, online discussions). We're continuously working to expand coverage. If a festival isn't listed, it might be because we haven't integrated a reliable source for it yet, or they simply haven't had recent relevant news or announcements detected by our system.</p>
							</div>
						</div>

					</div><!-- .faq-accordion -->
				</div><!-- .news-wire-faq-container -->

	</div><!-- .news-wire-page -->

<?php
do_action( 'extrachill_after_body_content' );
get_footer();
?>
