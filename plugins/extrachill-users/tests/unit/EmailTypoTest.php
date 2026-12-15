<?php
/**
 * Exact provider-domain suggestions for guest email forms.
 *
 * @package ExtraChill\Users
 */

class EmailTypoTest extends WP_UnitTestCase {

	public function test_suggests_only_known_provider_typos(): void {
		$examples = array(
			'gmial.com'    => 'gmail.com',
			'gmai.com'     => 'gmail.com',
			'gamil.con'    => 'gmail.com',
			'GMAIL.CON'    => 'gmail.com',
			'yahooo.com'   => 'yahoo.com',
			'yaho.com'     => 'yahoo.com',
			'yahoo.cmo'    => 'yahoo.com',
			'hotmial.com'  => 'hotmail.com',
			'hotmail.comm' => 'hotmail.com',
			'outlok.com'   => 'outlook.com',
			'outlook.om'   => 'outlook.com',
			'icloud.co'    => 'icloud.com',
			'icluod.com'   => 'icloud.com',
		);
		foreach ( $examples as $typo => $fixed ) {
			$this->assertSame( 'Guest+tag@' . $fixed, ec_users_suggest_email_typo( 'Guest+tag@' . $typo ), $typo );
		}
	}

	public function test_leaves_other_domains_and_malformed_addresses_alone(): void {
		foreach ( array( 'gmail.com', 'GMAIL.COM', 'yahoo.co.uk', 'hotmail.com', 'outlook.com', 'icloud.com', 'company.co', 'company.om', 'company.con', 'mail.gmail.co', 'gmial.co.uk', 'company.com' ) as $domain ) {
			$this->assertNull( ec_users_suggest_email_typo( 'guest@' . $domain ), $domain );
		}
		$this->assertNull( ec_users_suggest_email_typo( '@gmail.con' ) );
		$this->assertNull( ec_users_suggest_email_typo( 'guest@@gmail.con' ) );
	}
}
