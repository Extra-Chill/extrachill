<?php
/**
 * A Link Pages runtime whose answers a standalone smoke sets per case.
 *
 * Loaded only after the missing-runtime case, which needs these undeclared.
 *
 * @package ExtraChillArtistPlatform
 */

// phpcs:ignoreFile -- standalone CLI smoke support; no WordPress runtime.

namespace ExtraChill\LinkPages {
	class Owned_Link_Pages {}
}

namespace {
	function ec_validate_link_pages_runtime() { return EC_Refused_Link_Pages_Runtime::$valid; }
	function ec_link_pages_runtime_ready() { return EC_Refused_Link_Pages_Runtime::$ready; }
	function ec_get_link_page_storage_blog_id() { return EC_Refused_Link_Pages_Runtime::$blog; }
}
