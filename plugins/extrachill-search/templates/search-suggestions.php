<?php
/**
 * Search suggestions above network search results.
 *
 * Renders, in order: the "Showing results for X. Search instead for Y"
 * correction notice, the exact-name entity
 * row ("Artist: Lotus"), and the "Did you mean" list. Included by
 * extrachill_search_render_suggestions(), which supplies $entity, $fallback,
 * $did_you_mean and $search_term.
 *
 * Uses only classes defined in themes/extrachill/style.css (.notice,
 * .notice-info); this plugin ships no CSS
 * for it. TermSuggestionsTest asserts the vocabulary.
 *
 * @package ExtraChill\Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$extrachill_search_typed_term = isset( $search_term ) ? (string) $search_term : '';

$extrachill_search_events_label = static function ( array $suggestion ) {
	return sprintf(
		/* translators: 1: taxonomy label (Artist, Venue, City), 2: number of events. */
		_n( '%1$s, %2$s event', '%1$s, %2$s events', (int) $suggestion['count'], 'extrachill-search' ),
		extrachill_search_suggestion_taxonomy_label( $suggestion['taxonomy'] ),
		number_format_i18n( (int) $suggestion['count'] )
	);
};
?>
<?php if ( ! empty( $fallback ) ) : ?>
	<div class="notice notice-info" role="status">
		<p>
			<?php
			printf(
				/* translators: %s: corrected artist, venue or city name. */
				esc_html__( 'Showing results for %s.', 'extrachill-search' ),
				'<a href="' . esc_url( $fallback['url'] ) . '"><strong>' . esc_html( $fallback['name'] ) . '</strong></a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			);
			echo ' ';
			printf(
				/* translators: %s: the search as typed. */
				esc_html__( 'Search instead for %s.', 'extrachill-search' ),
				'<a href="' . esc_url( extrachill_search_rerun_url( $extrachill_search_typed_term, true ) ) . '">' . esc_html( $extrachill_search_typed_term ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			);
			?>
		</p>
	</div>
<?php endif; ?>

<?php if ( ! empty( $entity ) ) : ?>
	<div class="notice notice-info">
		<p>
			<strong><?php echo esc_html( extrachill_search_suggestion_taxonomy_label( $entity['taxonomy'] ) ); ?>:</strong>
			<a href="<?php echo esc_url( $entity['url'] ); ?>"><?php echo esc_html( $entity['name'] ); ?></a>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: number of events. */
					_n( '(%s event)', '(%s events)', (int) $entity['count'], 'extrachill-search' ),
					number_format_i18n( (int) $entity['count'] )
				)
			);
			?>
		</p>
	</div>
<?php endif; ?>

<?php if ( ! empty( $did_you_mean ) ) : ?>
	<div class="notice notice-info">
		<p><strong><?php esc_html_e( 'Did you mean:', 'extrachill-search' ); ?></strong></p>
		<ul>
			<?php foreach ( $did_you_mean as $suggestion ) : ?>
				<li>
					<a href="<?php echo esc_url( $suggestion['url'] ); ?>"><?php echo esc_html( $suggestion['name'] ); ?></a>
					(<?php echo esc_html( $extrachill_search_events_label( $suggestion ) ); ?>)
					&middot;
					<a href="<?php echo esc_url( extrachill_search_rerun_url( $suggestion['name'] ) ); ?>"><?php esc_html_e( 'search this name', 'extrachill-search' ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>
