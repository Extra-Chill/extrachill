<?php
/**
 * Share Button Component
 *
 * Self-contained share button with native sharing and a social dropdown fallback.
 * Share URLs are built here; the `share` and `dropdown` pieces of the
 * `extrachill/ui` store handle native share, copy and the menu.
 *
 * @package ExtraChill
 * @since 1.0.0
 */

/**
 * Decode the title once for native and social sharing.
 *
 * @param string $title Plain or HTML-encoded page title.
 * @return string
 */
function extrachill_share_title_text( $title ) {
	return html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

if ( ! function_exists( 'extrachill_share_urls' ) ) :
	/**
	 * Build the share destination URLs for a page.
	 *
	 * Titles usually arrive HTML-encoded (get_the_title() turns "&" into
	 * "&#038;", post_title stores "&amp;"). Decode once to plain text, then
	 * URL-encode each value as a query argument. HTML escaping belongs to the
	 * href attribute at output time (esc_url), never to the query value, or a
	 * title with "&" splits the query string and truncates the shared text.
	 *
	 * @param string $share_url   Page URL.
	 * @param string $share_title Page title, plain or HTML-encoded.
	 * @return array<string,string> Unescaped URLs keyed by destination.
	 */
	function extrachill_share_urls( $share_url, $share_title ) {
		$title = extrachill_share_title_text( $share_title );
		$urls  = array();

		foreach ( array( 'native', 'copy_link', 'facebook', 'twitter', 'reddit', 'bluesky', 'email' ) as $destination ) {
			$campaign = array(
				'utm_source'   => $destination,
				'utm_medium'   => 'share',
				'utm_campaign' => 'share',
			);
			// These fixed slugs are also valid when the analytics plugin is inactive.
			if ( function_exists( 'extrachill_analytics_campaign_from_input' ) ) {
				$campaign = extrachill_analytics_campaign_from_input( $campaign );
			}
			$urls[ $destination ] = add_query_arg( $campaign, (string) $share_url );
		}

		$urls['facebook'] = 'https://www.facebook.com/sharer.php?u=' . rawurlencode( $urls['facebook'] );
		$urls['twitter']  = 'https://twitter.com/intent/tweet?url=' . rawurlencode( $urls['twitter'] ) . '&text=' . rawurlencode( $title );
		$urls['reddit']   = 'https://reddit.com/submit?url=' . rawurlencode( $urls['reddit'] ) . '&title=' . rawurlencode( $title );
		$urls['bluesky']  = 'https://bsky.app/intent/compose?text=' . rawurlencode( $title . ' ' . $urls['bluesky'] );
		$urls['email']    = 'mailto:?subject=' . rawurlencode( $title ) . '&body=' . rawurlencode( 'Check out this: ' . $urls['email'] );

		return $urls;
	}
endif;

if ( ! function_exists( 'extrachill_share_button' ) ) :
	/**
	 * Display share button
	 *
	 * Renders an `extrachill_ui_dropdown()` whose toggle runs the `share`
	 * piece of the `extrachill/ui` store: native share first, then the menu.
	 *
	 * @param array $args Optional arguments (share_url, share_title, button_size)
	 */
	function extrachill_share_button( $args = array() ) {
		echo extrachill_share_button_html( (array) $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped values in extrachill_share_button_html().
	}
endif;

/**
 * Build the share button markup.
 *
 * @param array $args Optional arguments (share_url, share_title, button_size).
 * @return string Share button HTML.
 */
function extrachill_share_button_html( array $args = array() ) {
	$share_url   = isset( $args['share_url'] ) ? $args['share_url'] : '';
	$share_title = isset( $args['share_title'] ) ? $args['share_title'] : '';
	$button_size = isset( $args['button_size'] ) ? $args['button_size'] : 'button-small';

	if ( is_array( $share_url ) ) {
		$share_url = reset( $share_url );
	}

	if ( is_array( $share_title ) ) {
		$share_title = reset( $share_title );
	}

	$share_url   = $share_url ? (string) $share_url : (string) get_permalink();
	$share_title = $share_title ? (string) $share_title : (string) get_the_title();
	if ( ! in_array( $button_size, array( 'button-small', 'button-medium', 'button-large' ), true ) ) {
		$button_size = 'button-small';
	}
	$share_urls = extrachill_share_urls( $share_url, $share_title );
	$labels     = array(
		'copyLink'     => __( 'Copy Link', 'extrachill' ),
		'copyMarkdown' => __( 'Copy Markdown', 'extrachill' ),
		'copied'       => __( 'Copied!', 'extrachill' ),
		'loading'      => __( 'Loading...', 'extrachill' ),
	);

	$social = array(
		'facebook' => 'Facebook',
		'twitter'  => 'X',
		'reddit'   => 'Reddit',
		'bluesky'  => 'Bluesky',
	);
	$items  = array();
	foreach ( $social as $destination => $label ) {
		$items[] = sprintf(
			'<a href="%1$s" data-share-destination="%2$s" target="_blank" rel="noopener noreferrer" data-wp-on--click="actions.trackShareDestination">%3$s</a>',
			esc_url( $share_urls[ $destination ] ),
			esc_attr( $destination ),
			esc_html( $label )
		);
	}
	$items[] = sprintf(
		'<a href="%s" data-share-destination="email" data-wp-on--click="actions.trackShareDestination">%s</a>',
		esc_url( $share_urls['email'], array( 'mailto' ) ),
		esc_html__( 'Email', 'extrachill' )
	);
	$items[] = sprintf(
		'<a href="#" data-share-destination="copy_link" data-share-url="%s" data-wp-on--click="actions.copyShareLink" data-wp-text="context.copyLinkText">%s</a>',
		esc_url( $share_urls['copy_link'] ),
		esc_html( $labels['copyLink'] )
	);
	$items[] = sprintf(
		'<a href="#" data-share-destination="copy_markdown" data-wp-on--click="actions.copyShareMarkdown" data-wp-text="context.copyMarkdownText">%s</a>',
		esc_html( $labels['copyMarkdown'] )
	);

	extrachill_ui_enqueue_piece( 'share' );

	return extrachill_ui_dropdown(
		array(
			'toggle'        => ec_icon( 'share' ) . ' ' . esc_html__( 'Share', 'extrachill' ),
			'items'         => $items,
			'class'         => 'share-dropdown',
			'toggle_class'  => 'button-secondary ' . $button_size,
			'toggle_action' => 'actions.toggleShare',
			'context'       => array(
				'shareTitle'       => extrachill_share_title_text( $share_title ),
				'shareUrl'         => esc_url_raw( $share_urls['native'] ),
				'copyUrl'          => esc_url_raw( $share_urls['copy_link'] ),
				'postId'           => (string) get_the_ID(),
				'blogId'           => (string) get_current_blog_id(),
				'sharePending'     => false,
				'copyLinkText'     => $labels['copyLink'],
				'copyMarkdownText' => $labels['copyMarkdown'],
				'labels'           => $labels,
			),
		)
	);
}

add_action( 'extrachill_share_button', 'extrachill_share_button', 10 );
