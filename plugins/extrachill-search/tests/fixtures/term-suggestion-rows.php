<?php
/**
 * Term rows shaped like the matcher's hydrated candidates, from production
 * events-blog data (term IDs and counts as of 2026-12-02, extrachill#2101).
 *
 * @package ExtraChill\Search
 */

$row = static function ( int $id, string $name, string $taxonomy, int $count ): array {
	return array(
		'term_id'          => $id,
		'term_taxonomy_id' => $id,
		'name'             => $name,
		'taxonomy'         => $taxonomy,
		'count'            => $count,
		'url'              => 'https://events.example/' . $taxonomy . '/' . strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $name ) ),
	);
};

return array(
	$row( 32089, 'Emancipator', 'artist', 12 ),
	$row( 90001, 'Emancipator Ensemble', 'artist', 2 ),
	$row( 90002, 'Emancipatr', 'artist', 0 ),
	$row( 1536, 'Charleston Pour House', 'venue', 702 ),
	$row( 2311, 'Charleston Pour House', 'artist', 7 ),
	$row( 98810, 'The Pour House Music Hall &amp; Record Shop', 'venue', 1 ),
	$row( 17171, 'Our House', 'artist', 4 ),
	$row( 35834, 'Hour House', 'artist', 1 ),
	$row( 6296, 'Lotus', 'artist', 38 ),
	$row( 58472, 'The Lotus', 'artist', 1 ),
	$row( 50017, 'Flying Lotus', 'artist', 4 ),
	$row( 77385, 'Lotus Juice', 'artist', 3 ),
	$row( 90003, 'Black Lotus Band', 'artist', 2 ),
	$row( 90004, 'Blue Lotus', 'artist', 2 ),
	$row( 90005, 'DJ Greenie of Lotus', 'artist', 1 ),
	$row( 90006, 'Flotussin', 'artist', 1 ),
	$row( 78497, 'LotisMusic', 'artist', 2 ),
	$row( 516, 'Billy Strings', 'artist', 95 ),
	$row( 426, 'Wu-Tang Clan', 'artist', 24 ),
	$row( 2, 'The Royal American', 'venue', 162 ),
	$row( 27128, 'Spokane', 'location', 351 ),
	$row( 390, 'Phish', 'artist', 58 ),
	$row( 6330, 'Soul Fish', 'artist', 56 ),
	$row( 90007, 'Abba', 'artist', 3 ),
	$row( 1495, 'Hed Hi Studio', 'venue', 17 ),
	$row( 90008, 'HEADHIGH', 'artist', 1 ),
	$row( 1453, 'Khruangbin', 'artist', 0 ),
	$row( 90009, 'Kikagaku Moyo', 'artist', 1 ),
);
