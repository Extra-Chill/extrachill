<?php
/**
 * Shared parts of the review notices plugins queue with team-dispatch.php.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recipient of claim and event submission review notices.
 *
 * @return string Recipient, or '' to use ec_users_team_dispatch_recipient().
 */
function ec_users_team_review_recipient(): string {
	/**
	 * Filter the recipient of claim and event submission review notices.
	 *
	 * @param string $recipient Recipient, or ''.
	 */
	return trim( (string) apply_filters( 'extrachill_team_review_recipient', (string) get_site_option( 'extrachill_team_review_recipient', '' ) ) );
}

/**
 * Make public input safe for one line of a team message.
 *
 * Also breaks up Markdown links, which could hide where they lead.
 *
 * @param string $text Untrusted text.
 * @return string
 */
function ec_users_team_review_line( string $text ): string {
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = trim( (string) preg_replace( '/\s+/u', ' ', ec_users_team_dispatch_neutralize( $text ) ) );
	return str_replace( '](', "]\u{200B}(", $text );
}

/**
 * Remove email addresses from a public URL without breaking the rest of it.
 *
 * Other `@` characters are percent-encoded, so ec_users_team_dispatch_neutralize()
 * leaves a link such as `https://example.com/@band` working.
 *
 * @param string $url Untrusted URL.
 * @return string
 */
function ec_users_team_review_url( string $url ): string {
	return str_replace( '@', '%40', ec_users_team_dispatch_redact_emails( str_ireplace( '%40', '@', $url ) ) );
}

/**
 * Render ec_send_email() arguments as the wp_mail() arguments a notice carries.
 *
 * Team notices are delivered from the main site, so the sender is that site's.
 *
 * @param array $args to, subject, template, context and optional from_name.
 * @return array to, subject, message and headers. Empty when the template can't be rendered.
 */
function ec_users_team_review_email( array $args ): array {
	$templates = apply_filters( 'datamachine_email_templates', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Data Machine's template registry.
	$renderer  = is_array( $templates ) ? ( $templates[ $args['template'] ] ?? null ) : null;
	$message   = is_callable( $renderer ) ? $renderer( $args['context'] ) : '';
	if ( ! is_string( $message ) || '' === $message ) {
		return array();
	}

	$sender  = ec_with_blog(
		(int) ec_get_blog_id( 'main' ),
		static function () {
			return class_exists( '\DataMachine\Abilities\Publish\SendEmailAbility' )
				? \DataMachine\Abilities\Publish\SendEmailAbility::siteSender()
				: array();
		}
	);
	$name    = (string) ( $args['from_name'] ?? $sender['name'] ?? '' );
	$address = (string) ( $sender['email'] ?? '' );
	$headers = array( 'Content-Type: text/html; charset=UTF-8' );
	if ( '' !== $address ) {
		$headers[] = '' !== $name ? sprintf( 'From: %s <%s>', $name, $address ) : 'From: ' . $address;
	}

	return array(
		'to'      => $args['to'],
		'subject' => $args['subject'],
		'message' => $message,
		'headers' => $headers,
	);
}
