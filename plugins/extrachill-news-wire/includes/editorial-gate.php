<?php
/**
 * Festival Wire editorial gate.
 *
 * Classifies every candidate Festival Wire story by type with a deterministic
 * keyword contract. Stories without a concrete development (community
 * chatter: nostalgia threads, gear tips, dream lineups) are held as drafts
 * before they are published. The story type is stored on every Wire post so
 * output and performance can be measured by type.
 *
 * Data Machine has no AI-step skip that sees the fetched Reddit title (the
 * `datamachine_pre_ai_step_check` filter only receives engine data, which for
 * Reddit carries the source URL), and its WordPress publish ability has no
 * decline hook. The gate therefore runs at WordPress's own publish-time
 * boundary (`wp_insert_post_data`) on the story Data Machine is inserting.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Post meta key holding the classified story type. */
const EC_NEWS_WIRE_STORY_TYPE_META = '_ec_wire_story_type';

/** Story type assigned to stories without a concrete development. */
const EC_NEWS_WIRE_STORY_TYPE_CHATTER = 'chatter';

/**
 * Concrete-development patterns per story type, in tie-break priority order.
 *
 * @return array<string,string[]>
 */
function ec_news_wire_story_type_patterns() {
	return array(
		'incident'     => array(
			'/\b(?:injur(?:y|ies|ed)|dies|died|death|deaths|dead)\b/',
			'/\b(?:arrest(?:s|ed)?|police|charged|charges)\b/',
			'/\b(?:lawsuits?|sues|sued|suing|litigation|settlement)\b/',
			'/\b(?:evacuat\w*|stampede|crowd crush|overdos\w*|shooting|stabbing|wildfire|fire breaks out|blaze|outage)\b/',
			'/\b(?:hospitali[sz]ed|medical emergency|heat ?stroke|investigation)\b/',
			'/\b(?:severe weather|storm|lightning|flood(?:ing|ed)?)\b/',
		),
		'tickets'      => array(
			'/\b(?:tickets?|presales?|pre-sales?|on sale|onsale)\b/',
			'/\b(?:passes|wristbands?|ga\+?|vip)\b/',
			'/\b(?:sold out|sells out|sell out|refunds?|resale|price (?:increase|hike)|pricing)\b/',
			'/\b(?:payment plans?|layaway|tier [0-9])\b/',
		),
		'lineup'       => array(
			'/\b(?:line-?ups?|headlin(?:e|es|er|ers|ing))\b/',
			'/\b(?:added to the bill|joins? the bill|undercard|phase (?:one|two|three|[0-9]))\b/',
			'/\b(?:leak(?:s|ed)?|rumou?r(?:s|ed)?)\b/',
		),
		'dates'        => array(
			'/\b(?:dates?|date change|rescheduled|reschedul\w*)\b/',
			'/\b(?:moves? to|moved to|will take place|returns? (?:in|on|to|for))\b/',
		),
		'policy'       => array(
			'/\b(?:polic(?:y|ies)|bans?|banned|banning|prohibit\w*|new rules?|rule changes?)\b/',
			'/\b(?:age (?:limit|restriction)|permits?|ordinance|city council|licen[cs]e[sd]?|curfew)\b/',
			'/\b(?:clear bag|re-?entry)\b/',
		),
		'logistics'    => array(
			'/\b(?:shuttles?|parking|road closures?|transportation|transit)\b/',
			'/\b(?:set ?times|schedule|stage times|gates open|festival map|official app)\b/',
			'/\b(?:venue change|new venue|relocat\w*|new site)\b/',
			'/\bcamping (?:opens|closed|passes|policy|sold out|changes?)\b/',
		),
		'business'     => array(
			'/\b(?:founders?|ceo|chief executive|ownership)\b/',
			'/\b(?:acqui(?:re|res|red|sition)|sold to|buys|bought|merger|investment|investors?)\b/',
			'/\b(?:bankrupt\w*|layoffs?|revenue|attendance (?:record|numbers|figures)|sponsors?(?:hip)?)\b/',
			'/\b(?:live nation|aeg|insomniac|c3 presents|goldenvoice|superfly)\b/',
		),
		'announcement' => array(
			'/\b(?:announc\w*|confirm(?:s|ed)?|unveil\w*|revea(?:l|ls|led))\b/',
			'/\b(?:cancel\w*|postpon\w*|called off|scrapped|axed)\b/',
			'/\b(?:book(?:s|ed)|to perform|will perform|debut(?:s)?|returns? for)\b/',
			'/\b(?:official(?:ly)?|statement|press release)\b/',
		),
	);
}

/**
 * Community-chatter patterns. A title match marks the story as chatter unless
 * the title also carries a hard development signal.
 *
 * @return string[]
 */
function ec_news_wire_chatter_patterns() {
	return array(
		'/\b(?:reminisc\w*|nostalgi\w*|memories|throwback|looking back|flashback)\b/',
		'/\b(?:debat\w*|discuss\w*|hypothetical|concept|what if|would you|anyone else)\b/',
		'/\b(?:dream|fantasy|wish ?list|predictions?)\b/',
		'/\b(?:swear by|tips?|advice|hacks?|packing|essentials|must-haves?|gear)\b/',
		'/\b(?:reddit|redditors?|subreddit|thread|megathread|spotlight)\b/',
		'/\b(?:fans? (?:share|recall|celebrate|remember|swap|trade|praise|gush|weigh in)|community (?:shares|celebrates))\b/',
		'/\b(?:photos?|pics?|videos?|footage) (?:spark|resurface|show|capture)\w*\b/',
		'/\b(?:favou?rites?|rank(?:s|ed|ing)?|appreciation|vibes|recap|memes?)\b/',
	);
}

/**
 * Hard development signals that override chatter wording in a title, e.g.
 * "Fans React as Coachella Announces Lineup".
 *
 * @return string[]
 */
function ec_news_wire_hard_development_patterns() {
	return array(
		'/\b(?:announc\w*|confirm(?:s|ed)?|unveil\w*|cancel\w*|postpon\w*|rescheduled)\b/',
		'/\b(?:lawsuits?|sues|sued|arrest(?:s|ed)?|injur\w*|dies|died|death|evacuat\w*)\b/',
		'/\b(?:on sale|presales?|pre-sales?|sold out|sells out|refunds?)\b/',
		'/\b(?:leak(?:s|ed)?|line-?up (?:drop|drops|revealed|release))\b/',
		'/\b(?:bans?|banned|new policy|policy change|relocat\w*|moves? to)\b/',
	);
}

/**
 * All story types the gate can assign.
 *
 * @return string[]
 */
function ec_news_wire_story_types() {
	return array_merge( array_keys( ec_news_wire_story_type_patterns() ), array( EC_NEWS_WIRE_STORY_TYPE_CHATTER ) );
}

/**
 * Normalize text for deterministic matching.
 *
 * @param string $text Raw text or HTML.
 * @return string
 */
function ec_news_wire_story_text( $text ) {
	$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = strtolower( str_replace( array( '’', '‘' ), "'", $text ) );

	return trim( preg_replace( '/\s+/', ' ', $text ) );
}

/**
 * Count how many patterns from a set match a text.
 *
 * @param string[] $patterns Regex patterns.
 * @param string   $text     Normalized text.
 * @return string[] Matched patterns.
 */
function ec_news_wire_story_matches( array $patterns, $text ) {
	$matched = array();
	foreach ( $patterns as $pattern ) {
		if ( '' !== $text && preg_match( $pattern, $text, $hit ) ) {
			$matched[] = $hit[0];
		}
	}

	return $matched;
}

/**
 * Classify a candidate story by type.
 *
 * Contract:
 * - Title signals weigh 3, body signals weigh 1. The highest score wins and
 *   ties break by type priority (incident first, announcement last).
 * - A chatter phrase in the title makes the story chatter unless the title
 *   also carries a hard development signal.
 * - Body-only signals need a score of at least 2 to count as a development.
 * - Anything else is chatter: no concrete development was found.
 *
 * @param string $title   Story title.
 * @param string $content Story body (HTML allowed).
 * @return array{type:string,publishable:bool,reason:string,signals:string[]}
 */
function ec_news_wire_classify_story( $title, $content = '' ) {
	$title_text = ec_news_wire_story_text( $title );
	$body_text  = ec_news_wire_story_text( $content );

	$chatter = ec_news_wire_story_matches( ec_news_wire_chatter_patterns(), $title_text );
	$hard    = ec_news_wire_story_matches( ec_news_wire_hard_development_patterns(), $title_text );

	if ( ! empty( $chatter ) && empty( $hard ) ) {
		return array(
			'type'        => EC_NEWS_WIRE_STORY_TYPE_CHATTER,
			'publishable' => false,
			'reason'      => sprintf( 'chatter title (%s) without a concrete development', implode( ', ', array_unique( $chatter ) ) ),
			'signals'     => array_values( array_unique( $chatter ) ),
		);
	}

	$best_type    = '';
	$best_score   = 0;
	$best_signals = array();
	$title_hit    = false;
	foreach ( ec_news_wire_story_type_patterns() as $type => $patterns ) {
		$title_matches = ec_news_wire_story_matches( $patterns, $title_text );
		$body_matches  = ec_news_wire_story_matches( $patterns, $body_text );
		$score         = 3 * count( $title_matches ) + count( $body_matches );
		if ( $score > $best_score ) {
			$best_type    = $type;
			$best_score   = $score;
			$best_signals = array_values( array_unique( array_merge( $title_matches, $body_matches ) ) );
			$title_hit    = ! empty( $title_matches );
		}
	}

	if ( '' !== $best_type && ( $title_hit || $best_score >= 2 ) ) {
		return array(
			'type'        => $best_type,
			'publishable' => true,
			'reason'      => sprintf( '%s signals: %s', $best_type, implode( ', ', $best_signals ) ),
			'signals'     => $best_signals,
		);
	}

	return array(
		'type'        => EC_NEWS_WIRE_STORY_TYPE_CHATTER,
		'publishable' => false,
		'reason'      => 'no concrete development found',
		'signals'     => array(),
	);
}

/**
 * Classifications computed by the gate, keyed by title, awaiting a post ID.
 *
 * @param string     $key   Lookup key.
 * @param array|null $value Classification to remember, or null to read/clear.
 * @return array|null
 */
function ec_news_wire_gate_memo( $key, $value = null ) {
	static $memo = array();
	if ( null !== $value ) {
		$memo[ $key ] = $value;
		return $value;
	}
	$stored = $memo[ $key ] ?? null;
	unset( $memo[ $key ] );

	return $stored;
}

/**
 * Hold machine-published chatter as a draft before it goes live.
 *
 * Only new Festival Wire posts inserted directly as `publish` (Data Machine's
 * publish path) are gated. Editors updating an existing post are untouched.
 *
 * @param array $data    Slashed, sanitized post data.
 * @param array $postarr Raw post array.
 * @return array
 */
function ec_news_wire_editorial_gate( $data, $postarr ) {
	if ( 'festival_wire' !== ( $data['post_type'] ?? '' ) || 'publish' !== ( $data['post_status'] ?? '' ) || ! empty( $postarr['ID'] ) ) {
		return $data;
	}

	$title   = wp_unslash( (string) ( $data['post_title'] ?? '' ) );
	$content = wp_unslash( (string) ( $data['post_content'] ?? '' ) );
	$result  = ec_news_wire_classify_story( $title, $content );
	ec_news_wire_gate_memo( $title, $result );

	/**
	 * Filter whether the Festival Wire editorial gate holds this story.
	 *
	 * @param bool  $hold    True when the story is chatter.
	 * @param array $result  Classification result.
	 * @param array $data    Post data about to be inserted.
	 */
	$hold = (bool) apply_filters( 'ec_news_wire_editorial_gate_hold', ! $result['publishable'], $result, $data );
	if ( ! $hold ) {
		return $data;
	}

	$data['post_status'] = 'draft';
	do_action(
		'datamachine_log',
		'info',
		'Festival Wire editorial gate held chatter story as draft',
		array(
			'title'      => $title,
			'story_type' => $result['type'],
			'reason'     => $result['reason'],
		)
	);

	return $data;
}
add_filter( 'wp_insert_post_data', 'ec_news_wire_editorial_gate', 10, 2 );

/**
 * Store the story type on Festival Wire posts that do not have one yet.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post object.
 */
function ec_news_wire_store_story_type( $post_id, $post ) {
	if ( 'festival_wire' !== $post->post_type || 'auto-draft' === $post->post_status || wp_is_post_revision( $post_id ) ) {
		return;
	}

	$memo = ec_news_wire_gate_memo( (string) $post->post_title );
	if ( '' !== (string) get_post_meta( $post_id, EC_NEWS_WIRE_STORY_TYPE_META, true ) ) {
		return;
	}

	$result = $memo ? $memo : ec_news_wire_classify_story( $post->post_title, $post->post_content );
	update_post_meta( $post_id, EC_NEWS_WIRE_STORY_TYPE_META, $result['type'] );
}
add_action( 'wp_after_insert_post', 'ec_news_wire_store_story_type', 10, 2 );

/**
 * Register the story type meta for REST/query consumers.
 */
function ec_news_wire_register_story_type_meta() {
	register_post_meta(
		'festival_wire',
		EC_NEWS_WIRE_STORY_TYPE_META,
		array(
			'type'          => 'string',
			'single'        => true,
			'show_in_rest'  => array(
				'schema' => array(
					'type' => 'string',
					'enum' => ec_news_wire_story_types(),
				),
			),
			'auth_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
		)
	);
}
add_action( 'init', 'ec_news_wire_register_story_type_meta' );

/**
 * Classify existing Festival Wire posts. Report only unless $store is true,
 * which writes the story type meta. Nothing is deleted or unpublished.
 *
 * @param array $args {
 *     @type bool   $store  Persist computed story types. Default false.
 *     @type int    $limit  Maximum posts to scan, 0 for all. Default 0.
 *     @type string $status Post status to scan. Default 'publish'.
 * }
 * @return array{rows:array<int,array<string,mixed>>,counts:array<string,int>}
 */
function ec_news_wire_audit_story_types( array $args = array() ) {
	$store  = ! empty( $args['store'] );
	$limit  = max( 0, (int) ( $args['limit'] ?? 0 ) );
	$status = (string) ( $args['status'] ?? 'publish' );
	$rows   = array();
	$counts = array_fill_keys( ec_news_wire_story_types(), 0 );
	$page   = 1;
	$batch  = 200;

	do {
		$ids = get_posts(
			array(
				'post_type'        => 'festival_wire',
				'post_status'      => $status,
				'fields'           => 'ids',
				'posts_per_page'   => $batch,
				'paged'            => $page,
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$result = ec_news_wire_classify_story( $post->post_title, $post->post_content );
			$stored = (string) get_post_meta( $post_id, EC_NEWS_WIRE_STORY_TYPE_META, true );
			++$counts[ $result['type'] ];

			$action = 'report';
			if ( $store && $stored !== $result['type'] ) {
				$action = update_post_meta( $post_id, EC_NEWS_WIRE_STORY_TYPE_META, $result['type'] ) ? 'stored' : 'store failed';
			}

			$rows[] = array(
				'post_id'     => (int) $post_id,
				'title'       => $post->post_title,
				'story_type'  => $result['type'],
				'stored_type' => $stored,
				'publishable' => $result['publishable'] ? 'yes' : 'no',
				'reason'      => $result['reason'],
				'action'      => $action,
			);

			if ( $limit && count( $rows ) >= $limit ) {
				break 2;
			}
		}

		++$page;
		$fetched = count( $ids );
	} while ( $fetched === $batch );

	return array(
		'rows'   => $rows,
		'counts' => $counts,
	);
}
