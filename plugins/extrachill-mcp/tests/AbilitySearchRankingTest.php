<?php
/**
 * Ranking and matching of network ability search, using the real Agents API
 * query parser.
 *
 * @package ExtraChillMcp\Tests
 */

declare( strict_types = 1 );

use ExtraChillMcp\Abilities\NetworkAbilitySearch;

use function AgentsAPI\AI\Tools\agents_parse_ability_search_query;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * @group extrachill-mcp
 */
class AbilitySearchRankingTest extends WP_UnitTestCase {

	/** The substrate owns the query syntax; it alone drops repeated terms. */
	public function test_queries_are_parsed_by_the_substrate(): void {
		$this->assertSame(
			array(
				'terms'    => array( 'artist' ),
				'required' => array( 'link' ),
				'selected' => array( 'a/b', 'c/d' ),
			),
			agents_parse_ability_search_query( 'Artist artist + +Link select:a/b,,c/d,a/b' )
		);
		$this->assertFalse( method_exists( NetworkAbilitySearch::class, 'parse_query' ), 'The plugin must not keep its own parser.' );
	}

	public function test_matching_and_ranking(): void {
		$records = array(
			array(
				'name'        => 'extrachill/update-artist',
				'label'       => 'Update Artist',
				'description' => 'Edit an artist profile.',
			),
			array(
				'name'        => 'extrachill/save-link-page-links',
				'label'       => 'Save Link Page Links',
				'description' => 'Save links for an artist.',
			),
			array(
				'name'        => 'extrachill/save-link-page-settings',
				'label'       => 'Save Link Page Settings',
				'description' => 'Save settings for an artist.',
			),
			array(
				'name'        => 'extrachill/save-link-page-styles',
				'label'       => 'Save Link Page Styles',
				'description' => 'Save styles for an artist.',
			),
			array(
				'name'        => 'extrachill/create-artist-link-page',
				'label'       => 'Create Artist Link Page',
				'description' => 'Create an artist link page.',
			),
			array(
				'name'        => 'extrachill/get-artist-platform-stats',
				'description' => 'Statistics for create artist profile link page activity.',
			),
			array(
				'name'        => 'extrachill/list-orders',
				'description' => 'Read shop orders.',
			),
			array(
				'name'        => 'extrachill/list-forums',
				'description' => 'Read community forums.',
			),
		);
		$by_name = array_column( $records, null, 'name' );
		$query   = 'create artist profile link page';
		$entries = NetworkAbilitySearch::match_records( $records, $query );
		$ranked  = NetworkAbilitySearch::rank( $entries, $query, 1, $by_name );
		$names   = array_column( $ranked, 'name' );
		$top     = array_slice( $names, 0, 6 );
		foreach ( array_slice( $records, 0, 5 ) as $record ) {
			$this->assertTrue( in_array( $record['name'], $top, true ), 'Missing top result: ' . $record['name'] );
		}
		$this->assertTrue( 'extrachill/create-artist-link-page' === $names[0], 'More name hits should rank first.' );
		$this->assertTrue( ! in_array( 'extrachill/list-orders', $names, true ), 'Unrelated records must not match.' );
		$this->assertTrue( array_search( 'extrachill/save-link-page-links', $names, true ) < array_search( 'extrachill/get-artist-platform-stats', $names, true ), 'Name hits should outweigh description hits.' );

		foreach ( array( '+link', $query . ' +link' ) as $required_query ) {
			$matches = NetworkAbilitySearch::match_records( $records, $required_query );
			$this->assertTrue( 5 === count( $matches ), 'Required link should retain exactly five records.' );
			$this->assertTrue( ! in_array( 'extrachill/update-artist', array_column( $matches, 'name' ), true ), '+link must exclude update-artist.' );
		}
		$this->assertTrue( array() === NetworkAbilitySearch::match_records( $records, 'artist +missing' ), 'Every required term must match.' );
		$this->assertTrue( array() === NetworkAbilitySearch::match_records( $records, 'missing +link' ), 'A required hit must not replace a plain-term hit.' );
		$this->assertTrue( count( $records ) === count( NetworkAbilitySearch::match_records( $records, '' ) ), 'Empty query should retain every record.' );
		foreach ( array( 'select:extrachill/update-artist', 'missing +link select:extrachill/update-artist' ) as $selected_query ) {
			$this->assertTrue( array( 'extrachill/update-artist' ) === array_column( NetworkAbilitySearch::match_records( $records, $selected_query ), 'name' ), 'select: must pick exactly the requested ability.' );
		}

		/* Local and remote candidates use the same matcher and weighted ranking. */
		foreach ( array( 'local', 'remote' ) as $site ) {
			$site_entries = $entries;
			foreach ( $site_entries as &$entry ) {
				$entry['site'] = $site;
			}
			unset( $entry );
			$this->assertTrue( array_column( NetworkAbilitySearch::rank( NetworkAbilitySearch::dedupe( $site_entries ), $query, 1, $by_name ), 'name' ) === $names, 'Ranking must not depend on the source site.' );
		}

		/* Label and category are searchable, including case-insensitive terms. */
		$fields = array(
			array(
				'name'  => 'fixture/one',
				'label' => 'Artist',
			),
			array(
				'name'     => 'fixture/two',
				'category' => 'artist',
			),
		);
		$this->assertTrue( 2 === count( NetworkAbilitySearch::match_records( $fields, 'ARTIST missing' ) ), 'Label and category should support any-match queries.' );
		$this->assertTrue( 2 === count( NetworkAbilitySearch::match_records( $fields, '+ARTIST' ) ), 'Required terms should match label and category case-insensitively.' );

		/* #1223: hyphenated and natural queries reach network-wide tools like web-fetch. */
		$all_sites = array( 'auth', 'main', 'community', 'shop', 'artist', 'events', 'newsletter', 'docs', 'wire', 'studio', 'link_pages' );
		$web       = array(
			array(
				'name'        => 'datamachine/web-fetch',
				'label'       => 'Web Fetch',
				'description' => 'Fetch a public web page (http/https) and return its title and readable text. Use it to read an article, show listing, episode page or profile you have a link for.',
				'sites'       => $all_sites,
			),
			array(
				'name'        => 'data-machine-events/backfill-canonical-ticket-urls',
				'label'       => 'Backfill Canonical Ticket URLs',
				'description' => 'Backfill canonical ticket URLs for events.',
				'sites'       => array( 'events' ),
			),
			array(
				'name'        => 'data-machine-events/resync-ticket-urls',
				'label'       => 'Resync Ticket URLs',
				'description' => 'Resync ticket URLs from sources.',
				'sites'       => array( 'events' ),
			),
			array(
				'name'        => 'datamachine/fetch-reddit',
				'label'       => 'Fetch Reddit',
				'description' => 'Fetch posts from a subreddit.',
				'sites'       => $all_sites,
			),
			array(
				'name'        => 'datamachine/facebook-read',
				'label'       => 'Facebook Read',
				'description' => 'Read posts from the connected Facebook Page.',
				'sites'       => array( 'main' ),
			),
			array(
				'name'        => 'data-machine-events/get-calendar-page',
				'label'       => 'Get Calendar Page',
				'description' => 'Render one page of the events calendar.',
				'sites'       => array( 'events' ),
			),
			array(
				'name'        => 'datamachine/webhook-trigger-enable',
				'label'       => 'Enable Webhook Trigger',
				'description' => 'Enable webhook trigger for a flow.',
				'sites'       => $all_sites,
			),
		);
		$web_by_name = array_column( $web, null, 'name' );
		$web_rank    = static function ( string $web_query ) use ( $web, $web_by_name, $all_sites ): array {
			$matched = NetworkAbilitySearch::match_records( $web, $web_query );
			foreach ( $matched as &$match ) {
				$match['sites'] = $web_by_name[ $match['name'] ]['sites'];
			}
			unset( $match );
			return array_column( NetworkAbilitySearch::rank( $matched, $web_query, count( $all_sites ), $web_by_name ), 'name' );
		};
		foreach ( array( 'fetch-url' => 1, 'fetch url' => 1, 'web' => 1, 'read a web page' => 3, 'open link' => 3 ) as $web_query => $within ) {
			$position = array_search( 'datamachine/web-fetch', $web_rank( $web_query ), true );
			$this->assertTrue( false !== $position && $position < $within, "web-fetch must rank in the top {$within} for '{$web_query}'." );
		}

		/* Term expansion: split on separators, drop stopwords, keep the joined token as a non-counting group. */
		$groups = NetworkAbilitySearch::expand_terms( array( 'fetch-url', 'a', 'the' ) );
		$this->assertTrue( array( 'fetch-url', 'fetch', 'url' ) === array_map( static fn( $g ) => array_key_first( $g['alternates'] ), $groups ), 'Hyphenated terms split and stopwords drop.' );
		$this->assertTrue( false === $groups[0]['counts'] && true === $groups[1]['counts'], 'Only split words count toward coverage.' );
		$this->assertTrue( isset( $groups[2]['alternates']['web'] ) && $groups[2]['alternates']['web'] < 1.0, 'Synonyms carry a reduced weight.' );
		$this->assertTrue( array() !== NetworkAbilitySearch::match_records( $web, 'fetch-url' ), 'Hyphenated query must match records.' );
	}
}
