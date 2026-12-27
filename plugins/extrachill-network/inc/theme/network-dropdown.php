<?php
/**
 * Network Dropdown Component
 *
 * Renders a dropdown site-switcher in place of the current site's breadcrumb,
 * on network homepages and on the pages inside each site.
 *
 * @package ExtraChill\Network
 * @since 1.4.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'extrachill_breadcrumbs_trail_output', 'extrachill_network_breadcrumb_dropdown' );

function extrachill_network_breadcrumb_dropdown( $trail ) {
	if ( preg_match( '/^<span class="network-dropdown-target">(.+)<\/span>$/', $trail, $matches ) ) {
		return extrachill_network_dropdown( $matches[1] );
	}
	return $trail;
}

/**
 * Split a breadcrumb root into its shared prefix and trailing current-site crumb.
 *
 * Site plugins commonly render `Extra Chill › <a href="{home_url}">Site</a>`.
 * The trailing link is the site crumb only when it points at this site's home
 * URL or at this site's own dropdown entry (the blog lives at /blog), so no
 * plugin is special-cased by name. Roots without one return an empty crumb.
 *
 * @param string $root Filtered root breadcrumb HTML.
 * @return array{0:string,1:string,2:string} Prefix HTML, site crumb HTML (separator included) and site crumb URL.
 */
function extrachill_network_dropdown_split_root( $root ) {
	if ( ! preg_match( '/^(.*?)(\s*(?:›|&rsaquo;|&#8250;)\s*<a\s[^>]*\bhref=(["\'])([^"\']*)\3[^>]*>(?:(?!<\/a>).)*<\/a>\s*)$/su', $root, $matches ) ) {
		return array( $root, '', '' );
	}
	$href = untrailingslashit( html_entity_decode( $matches[4], ENT_QUOTES ) );
	$home = untrailingslashit( home_url() );
	$own  = array( $home );
	foreach ( extrachill_get_dropdown_network_sites() as $site ) {
		if ( 0 === strpos( (string) $site['url'], $home . '/' ) ) {
			$own[] = untrailingslashit( $site['url'] );
		}
	}
	if ( '' === trim( $matches[1] ) || ! in_array( $href, $own, true ) ) {
		return array( $root, '', '' );
	}
	return array( $matches[1], $matches[2], $href );
}

/**
 * Swap the current-site crumb on inside pages for the network dropdown.
 *
 * Hooked late on `extrachill_breadcrumbs_root` so site plugin roots are final.
 * Roots without a site crumb (homepages, whose trail already is the dropdown,
 * and standalone main-site pages) are left alone. The dropdown goes out through the
 * after-root hook because sanitizing the root strips buttons and SVG.
 *
 * @param string $root Filtered root breadcrumb HTML.
 * @return string Root without its site crumb when the dropdown replaces it.
 */
function extrachill_network_dropdown_root( $root ) {
	list( $prefix, $site_crumb, $site_url ) = extrachill_network_dropdown_split_root( $root );

	extrachill_network_dropdown_pending(
		'' === $site_crumb ? '' : ' › ' . extrachill_network_dropdown( trim( wp_strip_all_tags( $site_crumb ), " \t\n\r›" ), $site_url )
	);
	return $prefix;
}
add_filter( 'extrachill_breadcrumbs_root', 'extrachill_network_dropdown_root', 1000 );

/**
 * Dropdown markup handed from the root filter to the after-root hook.
 *
 * @param string|null $markup Replacement markup; null only reads.
 * @return string Previous markup.
 */
function extrachill_network_dropdown_pending( $markup = null ) {
	static $pending = '';

	$previous = $pending;
	if ( null !== $markup ) {
		$pending = (string) $markup;
	}
	return $previous;
}

/** Output the inside-page dropdown through the theme's unsanitized sibling hook. */
function extrachill_network_dropdown_after_root() {
	echo extrachill_network_dropdown_pending( '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Component escapes labels and URLs.
}
add_action( 'extrachill_breadcrumbs_after_root', 'extrachill_network_dropdown_after_root' );

function extrachill_get_dropdown_network_sites() {
	$sites = array(
		array(
			'label' => 'Blog',
			'url'   => ec_get_site_url( 'main' ) . '/blog',
		),
		array(
			'label' => 'Community',
			'url'   => ec_get_site_url( 'community' ),
		),
		array(
			'label' => 'Events Calendar',
			'url'   => ec_get_site_url( 'events' ),
		),
		array(
			'label' => 'Artist Platform',
			'url'   => ec_get_site_url( 'artist' ),
		),
		array(
			'label' => 'Newsletter',
			'url'   => ec_get_site_url( 'newsletter' ),
		),
		array(
			'label' => 'Shop',
			'url'   => ec_get_site_url( 'shop' ),
		),
		array(
			'label' => 'Documentation',
			'url'   => ec_get_site_url( 'docs' ),
		),
		array(
			'label' => 'News Wire',
			'url'   => ec_get_site_url( 'wire' ),
		),
	);

	/**
	 * Filter the list of network sites shown in the dropdown.
	 *
	 * Allows plugins to add or remove sites from the network dropdown.
	 * Each site entry should be an array with 'label' and 'url' keys.
	 *
	 * @since 1.8.0
	 * @param array $sites Array of site arrays with 'label' and 'url' keys.
	 */
	$sites = apply_filters( 'extrachill_network_dropdown_sites', $sites );

	// Add team-member-only sites.
	if ( ec_is_team_member() ) {
		$sites[] = array(
			'label' => 'Studio',
			'url'   => ec_get_site_url( 'studio' ),
		);
	}

	return $sites;
}

/**
 * Render the network dropdown.
 *
 * @param string $current_label Current site label, shown on the toggle.
 * @param string $home_url      Current site's landing URL, listed first on inside pages.
 * @return string Dropdown HTML.
 */
function extrachill_network_dropdown( $current_label, $home_url = '' ) {
	$sites = extrachill_get_dropdown_network_sites();

	$other_sites = array_filter(
		$sites,
		function ( $site ) use ( $current_label ) {
			return $site['label'] !== $current_label;
		}
	);

	// The dropdown renderer (and its Interactivity store) ships with the theme.
	if ( empty( $other_sites ) || ! function_exists( 'extrachill_ui_dropdown' ) ) {
		if ( '' !== $home_url ) {
			return '<a href="' . esc_url( $home_url ) . '">' . esc_html( $current_label ) . '</a>';
		}
		return '<span>' . esc_html( $current_label ) . '</span>';
	}

	if ( '' !== $home_url ) {
		array_unshift(
			$other_sites,
			array(
				'label' => $current_label,
				'url'   => $home_url,
			)
		);
	}

	$items = array();
	foreach ( $other_sites as $site ) {
		$items[] = sprintf(
			'<a href="%1$s" data-ec-track="%2$s">%3$s</a>',
			esc_url( $site['url'] ),
			esc_attr( 'network-dropdown-link' ),
			esc_html( $site['label'] )
		);
	}

	return extrachill_ui_dropdown(
		array(
			'tag'               => 'span',
			'toggle'            => esc_html( $current_label ) . ( function_exists( 'ec_icon' ) ? ' ' . ec_icon( 'chevron-down' ) : '' ),
			'items'             => $items,
			'toggle_class'      => 'network-dropdown-toggle',
			'attributes'        => array( 'data-ec-track-placement' => 'network-dropdown' ),
			'toggle_attributes' => array( 'data-ec-track' => 'network-dropdown-open' ),
		)
	);
}
