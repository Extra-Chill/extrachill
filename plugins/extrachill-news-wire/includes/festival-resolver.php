<?php
/**
 * Festival Wire story-festival resolution.
 *
 * Wire flows are configured per source subreddit, and most of them pre-select
 * a fixed festival term (r/hulaween => Hulaween). Subreddits regularly carry
 * news about other festivals, so the configured term is only a hint: the
 * festival named by the story itself wins when it maps to an existing term.
 * New terms are never created here.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize free text (titles, bodies, term names) for phrase matching.
 *
 * Punctuation becomes whitespace so possessives and dashes do not glue words
 * together, then the shared classification normalizer is applied.
 *
 * @param string $text Raw text.
 * @return string
 */
function ec_news_wire_normalize_festival_text( $text ) {
	$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = preg_replace( "/['\x{2019}]s\b/u", '', $text );
	$text = preg_replace( '/[^\p{L}\p{N}\s&]+/u', ' ', $text );

	return ec_news_wire_normalize_classification( $text );
}

/**
 * Phrases that identify a festival term inside story text.
 *
 * @param WP_Term $term Festival term.
 * @return string[] Normalized phrases, longest first.
 */
function ec_news_wire_festival_match_phrases( $term ) {
	$name = (string) $term->name;
	if ( '' !== ec_news_wire_invalid_classification_reason( $name, 'festival' ) ) {
		return array();
	}

	$phrases = array( ec_news_wire_normalize_festival_text( $name ) );

	// "Bonnaroo Music and Arts Festival" is usually written as "Bonnaroo".
	$short = preg_replace( '/\s+(?:music\s+and\s+arts\s+festival|music\s+festival|arts\s+festival|festival)$/', '', $phrases[0] );
	if ( $short !== $phrases[0] ) {
		$phrases[] = $short;
	}

	$phrases = array_values(
		array_unique(
			array_filter(
				$phrases,
				function ( $phrase ) {
					return strlen( $phrase ) >= 3;
				}
			)
		)
	);
	usort(
		$phrases,
		function ( $left, $right ) {
			return strlen( $right ) <=> strlen( $left );
		}
	);

	return $phrases;
}

/**
 * Find existing festival terms named in a piece of text.
 *
 * Longer phrases are matched first and masked, so "Suwannee Hulaween" does not
 * also count as a mention of a shorter overlapping term.
 *
 * @param string    $text  Raw text.
 * @param WP_Term[] $terms Festival terms.
 * @return array<int,array{count:int,position:int}> Keyed by term ID.
 */
function ec_news_wire_find_festival_mentions( $text, $terms ) {
	$haystack = ' ' . ec_news_wire_normalize_festival_text( $text ) . ' ';
	if ( '  ' === $haystack ) {
		return array();
	}

	$candidates = array();
	foreach ( $terms as $term ) {
		foreach ( ec_news_wire_festival_match_phrases( $term ) as $phrase ) {
			$candidates[] = array(
				'term_id' => (int) $term->term_id,
				'phrase'  => $phrase,
			);
		}
	}
	usort(
		$candidates,
		function ( $left, $right ) {
			return strlen( $right['phrase'] ) <=> strlen( $left['phrase'] );
		}
	);

	$mentions = array();
	foreach ( $candidates as $candidate ) {
		$needle   = ' ' . $candidate['phrase'] . ' ';
		$position = strpos( $haystack, $needle );
		while ( false !== $position ) {
			$term_id = $candidate['term_id'];
			if ( ! isset( $mentions[ $term_id ] ) ) {
				$mentions[ $term_id ] = array(
					'count'    => 0,
					'position' => $position,
				);
			}
			++$mentions[ $term_id ]['count'];
			$mentions[ $term_id ]['position'] = min( $mentions[ $term_id ]['position'], $position );

			// Mask the match (keeping boundary spaces) so shorter phrases cannot reuse it.
			$haystack = substr_replace( $haystack, ' ' . str_repeat( '#', strlen( $candidate['phrase'] ) ) . ' ', $position, strlen( $needle ) );
			$position = strpos( $haystack, $needle, $position + strlen( $needle ) - 1 );
		}
	}

	return $mentions;
}

/**
 * Resolve the festival a story is about.
 *
 * Order of evidence:
 * 1. Festivals named in the title. The hint is kept when the title names it;
 *    otherwise the first-named festival wins.
 * 2. Festivals named in the body, only when the hint is not mentioned and the
 *    body names exactly one festival. Passing references in a body are weaker
 *    evidence than the configured source hint.
 * 3. The source hint (the flow's pre-selected subreddit festival).
 *
 * @param string         $title        Story title.
 * @param string         $content      Story body (HTML allowed).
 * @param int            $hint_term_id Festival term configured for the source, or 0.
 * @param WP_Term[]|null $terms        Festival terms; loaded when null.
 * @return array{term_id:int,source:string,reason:string}
 */
function ec_news_wire_resolve_story_festival( $title, $content, $hint_term_id = 0, $terms = null ) {
	$hint_term_id = (int) $hint_term_id;

	if ( null === $terms ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'festival',
				'hide_empty' => false,
				'number'     => 0,
			)
		);
		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}
	}

	$names = array();
	foreach ( $terms as $term ) {
		$names[ (int) $term->term_id ] = (string) $term->name;
	}

	$title_mentions = ec_news_wire_find_festival_mentions( $title, $terms );
	if ( ! empty( $title_mentions ) ) {
		if ( $hint_term_id && isset( $title_mentions[ $hint_term_id ] ) ) {
			return array(
				'term_id' => $hint_term_id,
				'source'  => 'hint',
				'reason'  => sprintf( 'title names source festival %s', $names[ $hint_term_id ] ?? $hint_term_id ),
			);
		}

		uasort(
			$title_mentions,
			function ( $left, $right ) {
				return $left['position'] <=> $right['position'];
			}
		);
		$term_id = (int) array_key_first( $title_mentions );

		return array(
			'term_id' => $term_id,
			'source'  => 'title',
			'reason'  => sprintf( 'title names %s', $names[ $term_id ] ?? $term_id ),
		);
	}

	$text          = wp_strip_all_tags( (string) $content );
	$body_mentions = ec_news_wire_find_festival_mentions( $text, $terms );
	if ( $hint_term_id && isset( $body_mentions[ $hint_term_id ] ) ) {
		return array(
			'term_id' => $hint_term_id,
			'source'  => 'hint',
			'reason'  => sprintf( 'body names source festival %s', $names[ $hint_term_id ] ?? $hint_term_id ),
		);
	}

	if ( 1 === count( $body_mentions ) ) {
		$term_id = (int) array_key_first( $body_mentions );

		return array(
			'term_id' => $term_id,
			'source'  => 'body',
			'reason'  => sprintf( 'body names only %s', $names[ $term_id ] ?? $term_id ),
		);
	}

	return array(
		'term_id' => $hint_term_id,
		'source'  => $hint_term_id ? 'hint' : 'none',
		'reason'  => empty( $body_mentions ) ? 'story names no existing festival' : 'body names several festivals; keeping source hint',
	);
}

/**
 * Whether the current request should auto-correct festival assignments.
 *
 * Editors assigning terms by hand (classic editor or REST/block editor) are
 * trusted; automated publishing (cron, Action Scheduler, CLI) is corrected.
 *
 * @return bool
 */
function ec_news_wire_should_resolve_festival_on_assign() {
	$editor_request = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( function_exists( 'is_admin' ) && is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() );

	/**
	 * Filters whether festival assignments on Wire posts are re-resolved from the story.
	 *
	 * @param bool $resolve Default: true outside interactive editor requests.
	 */
	return (bool) apply_filters( 'ec_news_wire_resolve_festival_on_assign', ! $editor_request );
}

/**
 * Replace a source-configured festival term with the festival the story names.
 *
 * Hooked to `set_object_terms`, which Data Machine's pre-selected and
 * AI-decided taxonomy paths both reach after the post content is saved.
 *
 * @param int    $object_id Object ID.
 * @param array  $terms     Terms passed to wp_set_object_terms().
 * @param array  $tt_ids    Term taxonomy IDs.
 * @param string $taxonomy  Taxonomy slug.
 * @return void
 */
function ec_news_wire_resolve_festival_on_assign( $object_id, $terms, $tt_ids, $taxonomy ) {
	static $running = false;

	if ( $running || 'festival' !== $taxonomy || 'festival_wire' !== get_post_type( $object_id ) ) {
		return;
	}
	if ( ! ec_news_wire_should_resolve_festival_on_assign() ) {
		return;
	}

	$assigned = wp_get_object_terms( (int) $object_id, 'festival', array( 'fields' => 'ids' ) );
	if ( is_wp_error( $assigned ) || 1 !== count( $assigned ) ) {
		// Only single-festival assignments are corrected; multi-term posts are editorial.
		return;
	}

	$hint   = (int) $assigned[0];
	$post   = get_post( $object_id );
	$result = $post ? ec_news_wire_resolve_story_festival( $post->post_title, $post->post_content, $hint ) : null;
	if ( ! $result || ! $result['term_id'] || $result['term_id'] === $hint ) {
		return;
	}

	$running = true;
	$set     = wp_set_object_terms( (int) $object_id, array( (int) $result['term_id'] ), 'festival' );
	$running = false;

	do_action(
		'datamachine_log',
		is_wp_error( $set ) ? 'error' : 'info',
		'Festival Wire replaced source festival with story festival',
		array(
			'post_id'    => (int) $object_id,
			'hint_term'  => $hint,
			'story_term' => (int) $result['term_id'],
			'reason'     => $result['reason'],
			'error'      => is_wp_error( $set ) ? $set->get_error_message() : '',
		)
	);
}
add_action( 'set_object_terms', 'ec_news_wire_resolve_festival_on_assign', 10, 4 );

/**
 * Audit (and optionally repair) Wire posts whose festival disagrees with the story.
 *
 * Dry-run by default. Only posts with exactly one festival term are evaluated.
 *
 * @param bool $apply      Whether to reassign reported posts.
 * @param int  $batch_size Posts per query page.
 * @return array<int,array<string,mixed>>
 */
function ec_news_wire_audit_festival_assignments( $apply = false, $batch_size = 200 ) {
	$findings = array();
	$terms    = get_terms(
		array(
			'taxonomy'   => 'festival',
			'hide_empty' => false,
			'number'     => 0,
		)
	);
	if ( is_wp_error( $terms ) ) {
		return array(
			array(
				'post_id' => 0,
				'title'   => '',
				'current' => '',
				'target'  => '',
				'reason'  => $terms->get_error_message(),
				'result'  => 'partial (taxonomy lookup failed)',
			),
		);
	}

	$names = array();
	foreach ( $terms as $term ) {
		$names[ (int) $term->term_id ] = (string) $term->name;
	}

	$page = 1;
	do {
		$post_ids = get_posts(
			array(
				'post_type'        => 'festival_wire',
				'post_status'      => 'any',
				'fields'           => 'ids',
				'posts_per_page'   => (int) $batch_size,
				'paged'            => $page,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( $post_ids as $post_id ) {
			$assigned = wp_get_object_terms( (int) $post_id, 'festival', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $assigned ) || 1 !== count( $assigned ) ) {
				continue;
			}

			$current = (int) $assigned[0];
			$post    = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}

			$result = ec_news_wire_resolve_story_festival( $post->post_title, $post->post_content, $current, $terms );
			if ( ! $result['term_id'] || $result['term_id'] === $current ) {
				continue;
			}

			$finding = array(
				'post_id' => (int) $post_id,
				'title'   => $post->post_title,
				'current' => $names[ $current ] ?? (string) $current,
				'target'  => $names[ $result['term_id'] ] ?? (string) $result['term_id'],
				'reason'  => $result['reason'],
				'result'  => 'planned',
			);

			if ( $apply ) {
				$set               = wp_set_object_terms( (int) $post_id, array( (int) $result['term_id'] ), 'festival' );
				$finding['result'] = ( is_wp_error( $set ) || empty( $set ) ) ? 'partial (assignment failed)' : 'repaired';
			}

			$findings[] = $finding;
		}

		++$page;
		$fetched = count( $post_ids );
	} while ( $fetched === (int) $batch_size );

	return $findings;
}
