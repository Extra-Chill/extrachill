<?php
/**
 * Header Search Overlay Trigger
 *
 * Renders the minimalist search affordance + overlay inside the header via
 * extrachill_ui_header_search() (`nav` piece of the `extrachill/ui` store).
 *
 * @package ExtraChill
 * @since 1.0.0
 */

add_action(
	'extrachill_header_top_right',
	function () {
		echo extrachill_ui_header_search(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped strings, ec_icon() sprite markup and the theme search form.
	},
	10
);
