<?php
/**
 * Events Archive Template
 *
 * Renders data-machine-events calendar block with automatic context-aware filtering.
 * Handles all archive types (taxonomy, post type, date, author).
 * Only applies on blog ID 7 (events.extrachill.com).
 *
 * @package ExtraChillEvents
 * @since 0.1.0
 */

get_header();
extrachill_breadcrumbs();
?>


<div class="events-calendar-container ec-mobile-full-width-panel">
	<div class="page-content">
	<?php
	if ( is_tax( 'venue' ) ) :
		/** @var \WP_Term $queried_term Venue archives always query a term. */
		$queried_term      = get_queried_object();
		$venue_data        = function_exists( 'data_machine_events_get_venue_data' ) ? data_machine_events_get_venue_data( (int) $queried_term->term_id ) : null;
		$formatted_address = function_exists( 'data_machine_events_get_venue_address' ) ? data_machine_events_get_venue_address( (int) $queried_term->term_id, $venue_data ) : '';
		?>
		<header class="taxonomy-archive-header venue-archive-header">
			<h1 class="page-title"><?php single_term_title(); ?> Live Music Calendar</h1>
			<?php
			do_action( 'extrachill_events_venue_archive_actions', $queried_term );
			?>
			
			<?php if ( ! empty( $queried_term->description ) ) : ?>
				<div class="taxonomy-description"><?php echo wp_kses_post( wpautop( $queried_term->description ) ); ?></div>
			<?php endif; ?>

			<?php extrachill_events_render_term_calendar_stats( 'venue', (int) $queried_term->term_id ); ?>

			<?php if ( $formatted_address || ! empty( $venue_data['website'] ) ) : ?>
				<div class="taxonomy-meta">
					<?php if ( $formatted_address ) : ?>
						<span class="venue-address"><?php echo esc_html( $formatted_address ); ?></span>
					<?php endif; ?>
					
					<?php if ( ! empty( $venue_data['website'] ) ) : ?>
						<a class="taxonomy-website" href="<?php echo esc_url( $venue_data['website'] ); ?>" target="_blank" rel="noopener">
							<?php echo esc_html( (string) wp_parse_url( $venue_data['website'], PHP_URL_HOST ) ); ?>
						</a>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</header>
		<?php
	elseif ( is_tax( 'promoter' ) ) :
		/** @var \WP_Term $queried_term */
		$queried_term  = get_queried_object();
		$promoter_data = function_exists( 'data_machine_events_get_promoter_data' ) ? data_machine_events_get_promoter_data( (int) $queried_term->term_id ) : null;
		?>
		<header class="taxonomy-archive-header promoter-archive-header">
			<h1 class="page-title"><?php single_term_title(); ?> Live Music Calendar</h1>
			<?php
			do_action( 'extrachill_events_promoter_archive_actions', $queried_term );
			?>
			
			<?php if ( ! empty( $queried_term->description ) ) : ?>
				<div class="taxonomy-description"><?php echo wp_kses_post( wpautop( $queried_term->description ) ); ?></div>
			<?php endif; ?>
			
			<?php if ( ! empty( $promoter_data['url'] ) ) : ?>
				<div class="taxonomy-meta">
					<a class="taxonomy-website" href="<?php echo esc_url( $promoter_data['url'] ); ?>" target="_blank" rel="noopener">
						<?php echo esc_html( (string) wp_parse_url( $promoter_data['url'], PHP_URL_HOST ) ); ?>
					</a>
				</div>
			<?php endif; ?>
		</header>
		<?php
	elseif ( is_tax( 'location' ) ) :
		/** @var \WP_Term $queried_term */
		$queried_term = get_queried_object();
		?>
		<header class="taxonomy-archive-header location-archive-header">
			<h1 class="page-title">
				<?php
				$location_title_term = function_exists( 'extrachill_events_get_single_event_type_filter' ) ? extrachill_events_get_single_event_type_filter() : null;
				echo esc_html(
					function_exists( 'extrachill_events_location_archive_title' )
						? extrachill_events_location_archive_title( $queried_term->name, $location_title_term )
						: 'Live Music in ' . $queried_term->name
				);
				?>
			</h1>
			<?php if ( term_description() ) : ?>
				<div class="taxonomy-description"><?php echo wp_kses_post( wpautop( term_description() ) ); ?></div>
			<?php endif; ?>
			<?php extrachill_events_render_term_calendar_stats( 'location', (int) $queried_term->term_id ); ?>
		</header>
		<?php
	elseif ( is_tax( 'artist' ) ) :
		/** @var \WP_Term $queried_term */
		$queried_term = get_queried_object();
		?>
		<header class="taxonomy-archive-header artist-archive-header">
			<h1 class="page-title"><?php single_term_title(); ?> Tour Dates</h1>
			<?php
			do_action( 'extrachill_events_artist_archive_actions', $queried_term );
			?>
			<?php if ( term_description() ) : ?>
				<div class="taxonomy-description"><?php echo wp_kses_post( wpautop( term_description() ) ); ?></div>
			<?php endif; ?>
			<?php extrachill_events_render_term_calendar_stats( 'artist', (int) $queried_term->term_id ); ?>
		</header>
	<?php elseif ( is_tax( 'event_type' ) && function_exists( 'extrachill_events_event_type_term_title_profile' ) ) : ?>
		<header class="taxonomy-archive-header event-type-archive-header">
			<h1 class="page-title"><?php echo esc_html( extrachill_events_event_type_term_title_profile( get_queried_object() )['archive_title'] ); ?></h1>
			<?php if ( term_description() ) : ?>
				<div class="taxonomy-description"><?php echo wp_kses_post( wpautop( term_description() ) ); ?></div>
			<?php endif; ?>
		</header>
	<?php elseif ( is_tax() ) : ?>
		<header class="taxonomy-archive-header">
			<h1 class="page-title"><?php single_term_title(); ?> Live Music Calendar</h1>
			<?php if ( term_description() ) : ?>
				<div class="taxonomy-description"><?php echo wp_kses_post( wpautop( term_description() ) ); ?></div>
			<?php endif; ?>
		</header>
	<?php endif; ?>

	<?php do_action( 'extrachill_archive_below_description' ); ?>
	</div>

	<div class="page-content">
		<p><a href="<?php echo esc_url( extrachill_events_docs_url( 'using-calendar-filters' ) ); ?>" data-ec-track="docs-help-using-calendar-filters"><?php esc_html_e( 'How does this work?', 'extrachill-events' ); ?></a></p>
		<?php
		// Render the in-block scope-preset chips (data-machine-events#374) in
		// the calendar's filter-bar toolbar on EVERY archive type — venue,
		// promoter, artist, location, and generic taxonomy. Keeping the scope
		// control in the same DM toolbar everywhere is what makes the UI
		// consistent (data-machine-events#373).
		//
		// Location archives previously rendered a separate
		// discovery-scope-nav element (crawlable /location/<city>/tonight/
		// links) above the calendar, which placed the control differently from
		// every other archive type and looked inconsistent. That nav is
		// dropped here in favour of the toolbar chips; the crawlable SEO scope
		// URLs still live on the dedicated discovery landing pages rendered by
		// discovery.php (extrachill_events_render_scope_nav with real links),
		// which is their canonical home.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- do_blocks() renders a hardcoded, trusted block-comment string into safe block markup.
		echo do_blocks( '<!-- wp:data-machine-events/calendar {"showScopePresets":true} /-->' );
		?>
	</div>

	<?php
	/**
	 * Fires after the calendar block on every archive type.
	 *
	 * Introduced in #847 so archive furniture that is secondary to the event
	 * listings (map, sign-in prompts, operator tools) can render BENEATH the
	 * events instead of pushing them down the page. Consumers moved here from
	 * `extrachill_archive_below_description` must keep the listings first:
	 * nothing hooked here renders above a single event card.
	 *
	 * `extrachill_archive_below_description` remains fired above the calendar
	 * for archive headers and other consumers that belong before the listings.
	 */
	do_action( 'extrachill_archive_below_calendar' );
	?>
	<?php if ( is_tax( 'venue' ) ) : ?>
		<?php do_action( 'extrachill_events_venue_archive_after_calendar', get_queried_object() ); ?>
	<?php endif; ?>
</div>

<?php get_footer(); ?>
