<?php
/**
 * Minimal WordPress style printer for draft rendering tests.
 *
 * @package ExtraChillLinkPages
 */

/** Print the style URLs captured by the fake enqueue functions. */
class WP_Styles {
	public function do_items() {
		foreach ( $GLOBALS['ec_test']['enqueued_styles'] ?? array() as $handle ) {
			$src = $GLOBALS['ec_test']['registered_styles'][ $handle ]['src'] ?? '';
			echo '<link rel="stylesheet" href="' . esc_url( $src ) . '">'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Stub for the core style printer.
		}
	}
}
