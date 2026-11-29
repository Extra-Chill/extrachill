<?php
/**
 * Provider contract for the resolver's read-only enrichment pipeline.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** Enrich a normalized result using its known artist links. */
interface Provider {
	/** Return the enriched record, leaving it unchanged if no data is available. */
	public function enrich( array $record ): array;
}
