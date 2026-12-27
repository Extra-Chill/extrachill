<?php
/**
 * PHPUnit entry point for the runtime contract.
 *
 * @package ExtraChillSocials
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/socials-smoke.php';

final class SocialsContractTest extends TestCase {
	public function test_team_ownership_and_quota_contract(): void {
		ec_socials_test_contract( array( self::class, 'assertSame' ) );
	}
}
