<?php
/**
 * Advisory corrections for common email provider domain typos.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exact domain matches only. Never guess from an arbitrary company domain,
 * country-code domain, or local part. The same map is sent to the browser
 * so checking an address does not require sending it over the network.
 *
 * @return array<string, string> Typo domain => intended domain.
 */
function ec_users_email_typo_domains(): array {
	$providers = array(
		'gmail'   => array( 'gmial', 'gmai', 'gamil', 'gmal' ),
		'yahoo'   => array( 'yahooo', 'yaho' ),
		'hotmail' => array( 'hotmial' ),
		'outlook' => array( 'outlok' ),
		'icloud'  => array( 'icoud', 'iclod', 'icluod', 'iclould' ),
	);
	$bad_tlds  = array( 'con', 'cmo', 'comm', 'co', 'om' );
	$domains   = array();
	foreach ( $providers as $provider => $typos ) {
		foreach ( $typos as $typo ) {
			$domains[ $typo . '.com' ] = $provider . '.com';
		}
		foreach ( array_merge( array( $provider ), $typos ) as $label ) {
			foreach ( $bad_tlds as $tld ) {
				$domains[ $label . '.' . $tld ] = $provider . '.com';
			}
		}
	}
	return $domains;
}

/**
 * Suggest a correction without changing or rejecting the address.
 *
 * @param string $email Email as entered.
 * @return string|null Suggested address, or null for no match.
 */
function ec_users_suggest_email_typo( string $email ): ?string {
	$email = trim( $email );
	if ( ! is_email( $email ) ) {
		return null;
	}

	$at     = strrpos( $email, '@' );
	$domain = strtolower( substr( $email, $at + 1 ) );
	$fixed  = ec_users_email_typo_domains()[ $domain ] ?? null;

	return null === $fixed ? null : substr( $email, 0, $at + 1 ) . $fixed;
}

/**
 * Enqueue the opt-in guest-form hint; inputs use data-ec-email-typo.
 */
function ec_users_enqueue_email_typo_hint(): void {
	$handle = 'extrachill-users-email-typo';
	if ( wp_script_is( $handle, 'enqueued' ) || wp_script_is( $handle, 'done' ) ) {
		return;
	}

	$path = 'assets/js/email-typo.js';
	wp_enqueue_script( $handle, EXTRACHILL_USERS_PLUGIN_URL . $path, array(), (string) filemtime( EXTRACHILL_USERS_PLUGIN_DIR . $path ), true );
	wp_localize_script(
		$handle,
		'ecUsersEmailTypo',
		array(
			'domains' => ec_users_email_typo_domains(),
			/* translators: %s: Suggested email address. */
			'label'   => __( 'Did you mean %s?', 'extrachill-users' ),
		)
	);
}
