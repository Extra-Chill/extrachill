<?php
/**
 * A Link Pages runtime whose storage site a standalone smoke sets per case.
 *
 * Loaded only after the missing-runtime case, which needs this undeclared.
 *
 * @package ExtraChillArtistPlatform
 */

// phpcs:ignoreFile -- standalone CLI smoke support; no WordPress runtime.

function ec_get_link_page_storage_blog_id() { return EC_Refused_Link_Pages_Runtime::$blog; }
