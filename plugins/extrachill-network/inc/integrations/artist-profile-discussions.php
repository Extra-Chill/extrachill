<?php
/**
 * Community discussions on canonical artist profiles.
 *
 * Network owns this integration because it is active on the Artist site and can
 * resolve Community data without loading Community or bbPress there.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the cross-site discussion section through Artist Platform's seam.
 *
 * @param array[] $sections Registered artist-profile sections.
 * @return array[]
 */
function extrachill_network_register_artist_discussions_section( $sections ) {
	$sections[] = array(
		'id'       => 'discussions',
		'label'    => __( 'Discussions', 'extrachill-network' ),
		'priority' => 50,
		'as_tab'   => false,
		'visible'  => 'extrachill_network_artist_discussions_visible',
		'render'   => 'extrachill_network_render_artist_discussions_section',
	);

	return $sections;
}
add_filter( 'ec_artist_profile_sections', 'extrachill_network_register_artist_discussions_section', 10, 1 );

/**
 * Resolve the bound main-site artist term to its network join key.
 *
 * @param int $artist_term_id Main-site artist term ID.
 * @return string Artist slug, or an empty string when unavailable.
 */
function extrachill_network_resolve_bound_artist_slug( $artist_term_id ) {
	$artist_term_id = (int) $artist_term_id;
	$main_blog_id   = (int) ec_get_blog_id( 'main' );
	if ( $artist_term_id <= 0 || $main_blog_id <= 0 ) {
		return '';
	}

	$identity = ec_get_artist_identity( array( 'term_id' => $artist_term_id ) );

	return null === $identity ? '' : $identity['term_slug'];
}

/**
 * Gather a canonical Community archive and bounded topic-card payloads.
 *
 * Main-site and Community term IDs are site-local, so the shared slug is used
 * as the join key. All destination-dependent values are captured before the
 * blog context is restored.
 *
 * @param int $artist_id      Artist profile post ID.
 * @param int $artist_term_id Bound main-site artist term ID.
 * @return array{archive_url:string,artist_name:string,topics:array[]}
 */
function extrachill_network_get_artist_discussions( $artist_id, $artist_term_id ) {
	static $memo = array();

	$artist_id      = (int) $artist_id;
	$artist_term_id = (int) $artist_term_id;
	$key            = $artist_id . ':' . $artist_term_id;
	$empty          = array(
		'archive_url' => '',
		'artist_name' => '',
		'topics'      => array(),
	);

	if ( isset( $memo[ $key ] ) ) {
		return $memo[ $key ];
	}
	$memo[ $key ] = $empty;

	if ( $artist_id <= 0 || 'artist_profile' !== get_post_type( $artist_id ) ) {
		return $empty;
	}

	$slug              = extrachill_network_resolve_bound_artist_slug( $artist_term_id );
	$community_blog_id = (int) ec_get_blog_id( 'community' );
	$community_site    = $community_blog_id > 0 ? get_site( $community_blog_id ) : null;
	if (
		'' === $slug ||
		! ( $community_site instanceof WP_Site ) ||
		$community_site->deleted ||
		$community_site->archived ||
		$community_site->spam
	) {
		return $empty;
	}

	if ( function_exists( 'extrachill_community_artist_discussions' ) ) {
		$memo[ $key ] = extrachill_community_artist_discussions( $slug ) ?? $empty;
	}

	return $memo[ $key ];
}

/**
 * Hide the section when no canonical Community destination can be resolved.
 *
 * @param int $artist_id      Artist profile post ID.
 * @param int $artist_term_id Bound main-site artist term ID.
 * @return bool
 */
function extrachill_network_artist_discussions_visible( $artist_id, $artist_term_id ) {
	$data = extrachill_network_get_artist_discussions( $artist_id, $artist_term_id );

	return '' !== $data['archive_url'];
}

/**
 * Render recent discussion cards and the canonical Community archive link.
 *
 * @param int $artist_id      Artist profile post ID.
 * @param int $artist_term_id Bound main-site artist term ID.
 * @return void
 */
function extrachill_network_render_artist_discussions_section( $artist_id, $artist_term_id ) {
	$data = extrachill_network_get_artist_discussions( $artist_id, $artist_term_id );
	if ( '' === $data['archive_url'] ) {
		return;
	}

	echo '<section class="artist-discussions-section">';
	echo '<h2 class="section-title">' . esc_html__( 'Discussions', 'extrachill-network' ) . '</h2>';

	if ( ! empty( $data['topics'] ) ) {
		echo '<div class="related-tax-section artist-discussions-group"><div class="related-tax-grid">';
		foreach ( $data['topics'] as $topic ) {
			?>
			<div class="related-tax-card artist-discussion-card">
				<h4 class="related-tax-title"><a href="<?php echo esc_url( $topic['url'] ); ?>"><?php echo esc_html( $topic['title'] ); ?></a></h4>
				<div class="related-tax-meta">
					<?php if ( '' !== $topic['date'] ) : ?>
						<div class="ec-related-meta-item"><span><?php echo esc_html( $topic['date'] ); ?></span></div>
					<?php endif; ?>
					<a href="<?php echo esc_url( $topic['url'] ); ?>" class="button-tertiary button-small"><?php esc_html_e( 'Join discussion', 'extrachill-network' ); ?></a>
				</div>
			</div>
			<?php
		}
		echo '</div></div>';
	} else {
		echo '<p class="artist-discussions-empty">' . esc_html__( 'No discussions yet. Start the conversation in the Community.', 'extrachill-network' ) . '</p>';
	}

	printf(
		'<div class="artist-discussions-view-all"><a href="%1$s" class="button-tertiary button-small">%2$s</a></div>',
		esc_url( $data['archive_url'] ),
		esc_html__( 'View artist discussions', 'extrachill-network' )
	);
	echo '</section>';
}
