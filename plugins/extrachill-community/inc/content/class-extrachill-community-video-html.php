<?php
/**
 * Byte-preserving HTML scan for forum video links.
 *
 * @package ExtraChillCommunity
 */

/** Tokenize rendered HTML while retaining original byte ranges for targeted edits. */
class Extrachill_Community_Video_HTML extends WP_HTML_Tag_Processor {
	/** @return WP_HTML_Span Byte range of the current token. */
	private function video_token_span(): WP_HTML_Span {
		$this->set_bookmark( 'video_token' );
		$span = $this->bookmarks['video_token'];
		$this->release_bookmark( 'video_token' );
		return $span;
	}

	/**
	 * Collect existing players and candidate links, in document order.
	 *
	 * @param string $html Original rendered content.
	 * @return array
	 */
	public function scan_video_links( string $html ): array {
		$existing   = array();
		$candidates = array();
		$protected  = array();
		$paragraph  = null;
		$line       = array();
		$line_start = 0;
		$anchor     = null;

		while ( $this->next_token() ) {
			$tag     = $this->get_tag();
			$closing = $this->is_tag_closer();

			// Never generate players inside quotations, code, or existing embed figures.
			if ( in_array( $tag, array( 'BLOCKQUOTE', 'Q', 'PRE', 'CODE', 'FIGURE', 'TEMPLATE' ), true ) ) {
				if ( ! $closing ) {
					$protected[ $tag ] = ( $protected[ $tag ] ?? 0 ) + 1;
					$anchor            = null;
				} elseif ( isset( $protected[ $tag ] ) && 0 === --$protected[ $tag ] ) {
					unset( $protected[ $tag ] );
				}
			}

			if ( 'IFRAME' === $tag && ! $closing ) {
				$src = $this->get_attribute( 'src' );
				$key = is_string( $src ) ? extrachill_community_video_key( $src, true ) : null;
				if ( null !== $key ) {
					$existing[ $key ] = true;
				}
			}
			if ( $protected ) {
				continue;
			}

			if ( 'P' === $tag && ! $closing ) {
				$span       = $this->video_token_span();
				$paragraph  = array();
				$line       = array();
				$line_start = $span->start + $span->length;
				$anchor     = null;
			} elseif ( null === $paragraph ) {
				continue;
			} elseif ( ( 'BR' === $tag && ! $closing ) || 'P' === $tag ) {
				$span = $this->video_token_span();
				foreach ( $line as $link ) {
					$link['standalone'] = 1 === count( $line ) && '' === trim( substr( $html, $line_start, $link['start'] - $line_start ) . substr( $html, $link['end'], $span->start - $link['end'] ) );
					$paragraph[]        = $link;
				}
				$line_start = $span->start + $span->length;
				$line       = array();
				$anchor     = null;
				if ( 'P' === $tag ) {
					foreach ( $paragraph as $link ) {
						$link['after_paragraph'] = $line_start;
						$candidates[]            = $link;
					}
					$paragraph = null;
				}
			} elseif ( 'A' === $tag && ! $closing ) {
				$url    = $this->get_attribute( 'href' );
				$key    = is_string( $url ) ? extrachill_community_video_key( $url ) : null;
				$anchor = null === $key ? null : array(
					'url'   => $url,
					'key'   => $key,
					'start' => $this->video_token_span()->start,
					'text'  => '',
				);
			} elseif ( null !== $anchor ) {
				if ( 'A' === $tag ) {
					$label = trim( $anchor['text'] );
					if ( $anchor['url'] === $label ) {
						$span          = $this->video_token_span();
						$anchor['end'] = $span->start + $span->length;
						$line[]        = $anchor;
					}
					$anchor = null;
				} elseif ( '#text' === $this->get_token_type() ) {
					$anchor['text'] .= $this->get_modifiable_text();
				} elseif ( 'IMG' === $tag ) {
					$anchor = null;
				}
			}
		}

		return array( $existing, $candidates );
	}
}
