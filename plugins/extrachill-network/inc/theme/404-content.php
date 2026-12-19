<?php
/**
 * Extra Chill 404 Page Content
 *
 * Provides Extra Chill-specific 404 messaging and navigation links.
 *
 * The link buttons come from the `extrachill_404_links` filter so each site
 * can point lost visitors somewhere useful (the events site leads with the
 * calendar). Network supplies the defaults and owns the markup.
 *
 * @package ExtraChill\Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'extrachill_404_heading', 'extrachill_network_404_heading' );
add_filter( 'extrachill_404_message', 'extrachill_network_404_message' );
add_filter( 'extrachill_fallback_error_heading', 'extrachill_network_fallback_error_heading' );
add_action( 'extrachill_404_content_links', 'extrachill_network_404_content_links' );

function extrachill_network_404_heading( $heading ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter contract; the incoming value is intentionally overridden.
	return "Well, that's not very chill of us.";
}

function extrachill_network_404_message( $message ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter contract; the incoming value is intentionally overridden.
	return "We can't find what you're looking for. Try a search instead.";
}

function extrachill_network_fallback_error_heading( $heading ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter contract; the incoming value is intentionally overridden.
	return 'Yeah, something is royally f*cked.';
}

/**
 * Default 404 link buttons: contact, docs, tech support.
 *
 * @return array<int,array{label:string,url:string}>
 */
function extrachill_network_404_default_links() {
	return array(
		array(
			'label' => __( 'Contact Us', 'extrachill-network' ),
			'url'   => ec_get_site_url( 'main' ) . '/contact/',
		),
		array(
			'label' => __( 'Browse Documentation', 'extrachill-network' ),
			'url'   => ec_get_site_url( 'docs' ),
		),
		array(
			'label' => __( 'Tech Support Forum', 'extrachill-network' ),
			'url'   => ec_get_site_url( 'community' ) . '/r/tech-support',
		),
	);
}

/**
 * The 404 link buttons for the current site.
 *
 * Sites filter `extrachill_404_links` with a list of `label` + `url` items.
 * Items missing either key, or with an empty value, are dropped.
 *
 * @return array<int,array{label:string,url:string}>
 */
function extrachill_network_404_links() {
	$links = apply_filters( 'extrachill_404_links', extrachill_network_404_default_links() );
	if ( ! is_array( $links ) ) {
		return array();
	}

	$clean = array();
	foreach ( $links as $link ) {
		if ( ! is_array( $link ) || empty( $link['label'] ) || empty( $link['url'] ) ) {
			continue;
		}
		if ( ! is_string( $link['label'] ) || ! is_string( $link['url'] ) ) {
			continue;
		}
		$clean[] = array(
			'label' => $link['label'],
			'url'   => $link['url'],
		);
	}

	return $clean;
}

function extrachill_network_404_content_links() {
	$main_site_url = ec_get_site_url( 'main' );
	$links         = extrachill_network_404_links();
	?>
	<p><?php esc_html_e( 'Think this page should exist?', 'extrachill-network' ); ?> <a href="<?php echo esc_url( $main_site_url ); ?>/contact/"><?php esc_html_e( 'Let us know.', 'extrachill-network' ); ?></a></p>
	<?php if ( $links ) : ?>
	<div class="error-404-links">
		<?php foreach ( $links as $link ) : ?>
		<a href="<?php echo esc_url( $link['url'] ); ?>" class="button-secondary button-medium"><?php echo esc_html( $link['label'] ); ?></a>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
	<?php
}
