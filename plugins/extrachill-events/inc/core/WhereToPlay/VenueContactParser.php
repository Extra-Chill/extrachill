<?php
/**
 * Pure booking-contact extraction from a venue's own public HTML.
 *
 * Given one fetched page and its URL, finds the venue's PUBLIC booking
 * contact (Extra-Chill/extrachill#2420):
 *
 * - an email (mailto link or plain visible text) whose local part says
 *   booking/talent, or whose surrounding text says booking / book a show /
 *   talent buying. Generic inboxes (info@, hello@) only match with that
 *   booking context, and a private-events/rentals/tickets context never
 *   makes a non-booking inbox a booking contact;
 * - otherwise a booking page or form URL: a same-site link whose text or
 *   path says booking / book a show / talent, or a link to a known form
 *   host (Google Forms, Typeform, JotForm, Airtable) whose link text says
 *   booking. Other external links are never treated as the venue's page.
 *
 * Only visible text and mailto links are scanned: scripts, styles,
 * noscript, attributes and JSON blobs are dropped first, and machine
 * addresses (hex/hash local parts, Sentry/Wix tracker domains) are rejected.
 * Booking URLs must be `<a href>` HTML pages, never image/media/asset/PDF
 * files (Extra-Chill/extrachill#2422).
 *
 * Addresses are only ever read from the page; nothing is guessed or built.
 * No WordPress dependencies, so it is unit tested directly.
 *
 * @package ExtraChillEvents\Core\WhereToPlay
 */

namespace ExtraChillEvents\Core\WhereToPlay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Extracts booking emails, booking URLs and follow-up links from HTML. */
final class VenueContactParser {

	/** Text that marks band booking (not private events or tickets). */
	private const BOOKING_TEXT = '/\bbook(?:ing|ings|er|ers)\b|\bbook\s+(?:a|your)\s+(?:show|gig|date|band|act)\b|\btalent\s+(?:buy(?:er|ers|ing)|booking)\b|\bbooking\s+inquir/i';

	/** Link text that marks a booking page. */
	private const BOOKING_LINK_TEXT = '/\bbook(?:ing|ings)\b|\bbook\s+(?:a|your)\s+(?:show|gig|date|band|act)\b|\btalent\b|\bbook\s+us\b/i';

	/** Paths that mark a booking page. */
	private const BOOKING_PATH = '#/(?:[^/]*[-_])?(?:booking|bookings|book-a-show|book-a-gig|book-your-show|talent|talent-buying|band-booking)(?:[-_.][^/]*)?/?$#i';

	/** Paths/text worth one follow-up fetch when the home page has no email. */
	private const FOLLOW_TEXT = '/\bbook(?:ing|ings)?\b|\btalent\b|\bcontact\b/i';
	private const FOLLOW_PATH = '#/(?:[^/]*[-_])?(?:booking|bookings|book|book-a-show|talent|contact|contact-us)(?:[-_.][^/]*)?/?$#i';

	/** Contexts that are about something other than booking an act. */
	private const NON_BOOKING_CONTEXT = '/\bprivate\s+(?:event|events|part(?:y|ies)|rental|rentals)\b|\brentals?\b|\bwedding|\bbanquet|\bcatering|\breservations?\b|\btickets?\b|\bbook\s+(?:a|your)\s+(?:table|room|party|event|tickets?)\b/i';

	/** Local parts that are booking inboxes on their own. */
	private const BOOKING_LOCAL = '/(?:^|[._+-])(?:booking|bookings|book|booker|talent|talentbuyer|talentbuying)(?:[._+-]|$)|booking|talent/i';

	/** Shared inboxes that need explicit booking context. */
	private const GENERIC_LOCAL = '/^(?:info|hello|hi|hey|contact|contactus|office|admin|mail|general|team|inquiries|enquiries|questions|support|events)$/';

	/** Link destinations that are never a band booking page. */
	private const EXCLUDED_LINK = '/ticket|table|reserv|private|part(?:y|ies)|wedding|rental|hotel|room|lesson|class|appointment|tour|cart|checkout/i';

	/** Paths that end in an image/media/asset file, never an HTML booking page. */
	private const ASSET_PATH = '/\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?|svg|ico|heic|pdf|css|js|mjs|json|xml|txt|mp4|m4v|mov|webm|avi|wmv|mp3|m4a|wav|ogg|flac|zip|gz|rar|7z|ics|doc|docx|xls|xlsx|ppt|pptx|woff2?|ttf|otf|eot)$/i';

	/** Tracker/vendor domains (and their subdomains) whose addresses are never a human inbox. */
	private const NON_HUMAN_DOMAINS = array( 'sentry.io', 'sentry.wixpress.com', 'sentry-next.wixpress.com', 'wixpress.com', 'sentry-cdn.com', 'ingest.sentry.io' );

	/** Hosts that only serve forms; a booking-labelled link there is the venue's own form. */
	private const FORM_HOSTS = array( 'docs.google.com', 'forms.gle', 'typeform.com', 'jotform.com', 'form.jotform.com', 'airtable.com' );

	/**
	 * Extract the booking contact from one page.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url Absolute URL the HTML came from.
	 * @return array{email:string,url:string}
	 */
	public static function parse( string $html, string $page_url ): array {
		return array(
			'email' => self::booking_email( $html ),
			'url'   => self::booking_url( $html, $page_url ),
		);
	}

	/**
	 * Best booking email on the page, or ''.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	public static function booking_email( string $html ): string {
		$lines = self::text_lines( $html );
		$best  = '';
		$score = 0;

		foreach ( $lines as $index => $line ) {
			if ( ! preg_match_all( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,24}/', $line, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $matches[0] as $match ) {
				$email = strtolower( rtrim( (string) $match[0], '.' ) );
				if ( ! self::is_plausible_email( $email ) ) {
					continue;
				}
				$offset  = (int) $match[1];
				$before  = substr( $line, max( 0, $offset - 160 ), min( 160, $offset ) );
				$after   = substr( $line, $offset + strlen( (string) $match[0] ), 80 );
				$context = $before . ' ' . $after;

				$candidate = self::email_score( $email, $context, (string) ( $lines[ $index - 1 ] ?? '' ) );
				if ( $candidate > $score ) {
					$best  = $email;
					$score = $candidate;
				}
			}
		}

		return $best;
	}

	/**
	 * Score one email: 2 for a booking local part, 1 for booking context, 0 otherwise.
	 *
	 * The previous line counts as context for a label such as "booking:" or
	 * a "For booking inquiries" heading. Generic inboxes (info@, hello@) only
	 * take it when it ends in a colon, so a lone "booking" nav item above
	 * info@ is not booking context.
	 *
	 * @param string $email    Lowercased email.
	 * @param string $context  Visible text around the email on its line.
	 * @param string $previous Previous visible line.
	 * @return int
	 */
	public static function email_score( string $email, string $context, string $previous = '' ): int {
		$local = (string) strstr( $email, '@', true );
		if ( str_contains( $local, 'bookkeep' ) || preg_match( '/no-?reply|donotreply/', $local ) ) {
			return 0;
		}
		if ( preg_match( self::BOOKING_LOCAL, $local ) ) {
			return 2;
		}
		$generic  = (bool) preg_match( self::GENERIC_LOCAL, $local );
		$previous = trim( $previous );
		if ( str_ends_with( $previous, ':' ) || ( ! $generic && str_word_count( $previous ) >= 2 && strlen( $previous ) <= 80 ) ) {
			$context = $previous . ' ' . $context;
		}
		$context = (string) preg_replace( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,24}/', ' ', $context );
		if ( ! preg_match( self::BOOKING_TEXT, $context ) ) {
			return 0;
		}
		if ( preg_match( self::NON_BOOKING_CONTEXT, $context ) || preg_match( '/private|rental|wedding|ticket|reserv|catering|party/', $local ) ) {
			return 0;
		}
		return 1;
	}

	/**
	 * Best booking page/form URL on the page, or ''.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url Page URL.
	 * @return string
	 */
	public static function booking_url( string $html, string $page_url ): string {
		$best  = '';
		$score = 0;
		foreach ( self::links( $html, $page_url ) as $link ) {
			$candidate = self::booking_link_score( $link, $page_url );
			if ( $candidate > $score ) {
				$best  = $link['url'];
				$score = $candidate;
			}
		}
		return $best;
	}

	/**
	 * Score a link as the venue's booking page: 3 booking text, 2 booking path, 0 otherwise.
	 *
	 * @param array{url:string,text:string} $link     Resolved link.
	 * @param string                        $page_url Page URL.
	 * @return int
	 */
	public static function booking_link_score( array $link, string $page_url ): int {
		$url  = $link['url'];
		$text = $link['text'];
		$path = (string) parse_url( $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure class without WordPress.

		if ( self::is_asset_path( $path ) ) {
			return 0;
		}
		if ( preg_match( self::EXCLUDED_LINK, $text . ' ' . $path ) || preg_match( self::NON_BOOKING_CONTEXT, $text ) ) {
			return 0;
		}
		$text_match = (bool) preg_match( self::BOOKING_LINK_TEXT, $text );

		if ( ! self::same_site( $url, $page_url ) ) {
			return $text_match && self::is_form_host( $url ) ? 3 : 0;
		}
		if ( $text_match ) {
			return 3;
		}
		return preg_match( self::BOOKING_PATH, $path ) ? 2 : 0;
	}

	/**
	 * Same-site links worth fetching when the page had no booking email.
	 * Links that look like booking come before contact links.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url Page URL.
	 * @param int    $max      Maximum links.
	 * @return string[]
	 */
	public static function follow_links( string $html, string $page_url, int $max = 2 ): array {
		$booking = array();
		$contact = array();
		$self    = self::strip_fragment( $page_url );
		foreach ( self::links( $html, $page_url ) as $link ) {
			$url = self::strip_fragment( $link['url'] );
			if ( $url === $self || ! self::same_site( $url, $page_url ) ) {
				continue;
			}
			$path = (string) parse_url( $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure class without WordPress.
			if ( preg_match( self::EXCLUDED_LINK, $link['text'] . ' ' . $path ) || self::is_asset_path( $path ) ) {
				continue;
			}
			if ( ! preg_match( self::FOLLOW_TEXT, $link['text'] ) && ! preg_match( self::FOLLOW_PATH, $path ) ) {
				continue;
			}
			if ( preg_match( '/book|talent/i', $link['text'] . ' ' . $path ) ) {
				$booking[ $url ] = true;
			} else {
				$contact[ $url ] = true;
			}
		}
		return array_slice( array_keys( $booking + $contact ), 0, max( 0, $max ) );
	}

	/**
	 * Whether two URLs are on the same site (host match ignoring `www.`).
	 *
	 * @param string $url      Candidate URL.
	 * @param string $page_url Page URL.
	 * @return bool
	 */
	public static function same_site( string $url, string $page_url ): bool {
		$host = self::host( $url );
		return '' !== $host && self::host( $page_url ) === $host;
	}

	/**
	 * Lowercased host without a leading `www.`.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( string $url ): string {
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure class without WordPress.
		return (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Whether a URL points at a known form host.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_form_host( string $url ): bool {
		$host = self::host( $url );
		foreach ( self::FORM_HOSTS as $form_host ) {
			if ( $host === $form_host || str_ends_with( $host, '.' . $form_host ) ) {
				return 'docs.google.com' !== $form_host || str_contains( (string) parse_url( $url, PHP_URL_PATH ), '/forms/' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure class without WordPress.
			}
		}
		return false;
	}

	/**
	 * Anchors on the page with absolute http(s) URLs and visible text.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url Page URL.
	 * @return array<int,array{url:string,text:string}>
	 */
	public static function links( string $html, string $page_url ): array {
		$html = self::strip_noise( $html );
		if ( ! preg_match_all( '/<a\b([^>]*)>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches as $match ) {
			if ( ! preg_match( '/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $match[1], $href ) ) {
				continue;
			}
			$raw = html_entity_decode( trim( (string) $href[1] . (string) ( $href[2] ?? '' ) . (string) ( $href[3] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$url = self::resolve( $raw, $page_url );
			if ( '' === $url ) {
				continue;
			}
			$text = self::clean_text( $match[2] );
			if ( preg_match( '/\b(?:title|aria-label)\s*=\s*"([^"]*)"/i', $match[1], $label ) ) {
				$text = trim( $text . ' ' . self::clean_text( $label[1] ) );
			}
			$out[] = array(
				'url'  => $url,
				'text' => $text,
			);
		}
		return $out;
	}

	/**
	 * Resolve an href against the page URL; '' for non-http(s) targets.
	 *
	 * @param string $href     Raw href.
	 * @param string $page_url Page URL.
	 * @return string
	 */
	public static function resolve( string $href, string $page_url ): string {
		if ( '' === $href || '#' === $href[0] || preg_match( '/^(?:mailto|tel|sms|javascript|data):/i', $href ) ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $href ) ) {
			return $href;
		}
		$base = parse_url( $page_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure class without WordPress.
		if ( empty( $base['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $base['scheme'] ?? 'https' ) );
		if ( str_starts_with( $href, '//' ) ) {
			return $scheme . ':' . $href;
		}
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $href ) ) {
			return '';
		}
		$origin = $scheme . '://' . $base['host'] . ( isset( $base['port'] ) ? ':' . $base['port'] : '' );
		if ( '/' === $href[0] ) {
			return $origin . $href;
		}
		$dir = (string) ( $base['path'] ?? '/' );
		$dir = substr( $dir, 0, (int) strrpos( $dir, '/' ) + 1 );
		return $origin . ( '' === $dir ? '/' : $dir ) . $href;
	}

	/**
	 * Visible text split into lines at block boundaries, with mailto
	 * addresses inlined next to their link text.
	 *
	 * @param string $html Page HTML.
	 * @return string[]
	 */
	private static function text_lines( string $html ): array {
		$html = self::strip_noise( $html );
		$html = (string) preg_replace_callback(
			'/<a\b[^>]*\bhref\s*=\s*(["\'])\s*mailto:([^"\'?]+)[^"\']*\1[^>]*>(.*?)<\/a>/is',
			static fn( array $m ): string => ' ' . $m[3] . ' ' . rawurldecode( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . ' ',
			$html
		);
		$html = self::strip_attributes( $html );
		$html = (string) preg_replace( '/<(?:br|hr)\b[^>]*>|<\/(?:p|div|li|h[1-6]|tr|section|article|header|footer|ul|ol|table|dd|dt|blockquote|address|nav|aside|form)>/i', "\n", $html );
		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure class without WordPress.
		$text = self::strip_json( $text );

		$lines = array();
		$split = preg_split( '/\n+/', $text );
		foreach ( false === $split ? array() : $split as $line ) {
			$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return $lines;
	}

	/**
	 * Drop scripts, styles, noscript/svg/template blocks and comments.
	 *
	 * Scans with string search instead of one big lazy regex so a huge inline
	 * script (Wix bundles, JSON state) can never exhaust the PCRE backtrack
	 * limit and leak through. An unclosed block drops the rest of the page.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function strip_noise( string $html ): string {
		$out    = '';
		$offset = 0;
		$length = strlen( $html );
		while ( $offset < $length ) {
			if ( ! preg_match( '/<!--|<(script|style|noscript|svg|template)\b/i', $html, $open, PREG_OFFSET_CAPTURE, $offset ) ) {
				$out .= substr( $html, $offset );
				break;
			}
			$start = (int) $open[0][1];
			$out  .= substr( $html, $offset, $start - $offset ) . ' ';
			$close = isset( $open[1] ) ? '</' . strtolower( (string) $open[1][0] ) : '-->';
			$end   = stripos( $html, $close, $start + strlen( (string) $open[0][0] ) );
			if ( false === $end ) {
				break;
			}
			$offset = '-->' === $close ? $end + 3 : (int) ( false === strpos( $html, '>', $end ) ? $length : strpos( $html, '>', $end ) + 1 );
		}
		return $out;
	}

	/**
	 * Remove attributes from every tag so attribute values (data-*, JSON
	 * config, tracker DSNs) are never scanned as text. Mailto links are
	 * inlined before this runs.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function strip_attributes( string $html ): string {
		$stripped = preg_replace( '/<(\/?[A-Za-z][A-Za-z0-9:-]*)(?:"[^"]*"|\'[^\']*\'|[^\'">])*>/', '<$1>', $html );
		return null === $stripped ? $html : $stripped;
	}

	/**
	 * Remove JSON-like blobs (`{"key":...}`) left in the text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function strip_json( string $text ): string {
		for ( $i = 0; $i < 10; $i++ ) {
			$next = preg_replace( '/\{[^{}]*"[^"{}]*"\s*:[^{}]*\}/', ' ', $text );
			if ( null === $next || $next === $text ) {
				break;
			}
			$text = $next;
		}
		return $text;
	}

	/**
	 * Whether a URL path ends in an image/media/asset extension.
	 *
	 * @param string $path URL path.
	 * @return bool
	 */
	private static function is_asset_path( string $path ): bool {
		return (bool) preg_match( self::ASSET_PATH, rtrim( $path, '/' ) );
	}

	/**
	 * Whether an address is an obvious machine identity: a hex/hash local
	 * part (Sentry DSN keys) or a tracker/vendor domain.
	 *
	 * @param string $email Lowercased email.
	 * @return bool
	 */
	public static function is_non_human_email( string $email ): bool {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return true;
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		if ( preg_match( '/^[0-9a-f]{16,}$/', $local ) && preg_match( '/\d/', $local ) ) {
			return true;
		}
		foreach ( self::NON_HUMAN_DOMAINS as $blocked ) {
			if ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Inline text of an HTML fragment.
	 *
	 * @param string $html Fragment.
	 * @return string
	 */
	private static function clean_text( string $html ): string {
		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure class without WordPress.
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Whether a matched string is an address rather than an asset name.
	 *
	 * @param string $email Candidate.
	 * @return bool
	 */
	private static function is_plausible_email( string $email ): bool {
		if ( preg_match( '/\.(?:png|jpe?g|gif|webp|svg|css|js)$/', $email ) || str_contains( $email, '..' ) || self::is_non_human_email( $email ) ) {
			return false;
		}
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}

	/**
	 * URL without its fragment.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function strip_fragment( string $url ): string {
		return rtrim( (string) strtok( $url, '#' ), '/' );
	}
}
