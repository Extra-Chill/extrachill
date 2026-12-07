<?php
/**
 * Test double for Data Machine's ec_send_email_queued() helper.
 *
 * Shared by suites that run in one PHPUnit process, so whichever loads first
 * defines it for all of them. It honours a forced result in
 * $GLOBALS['test_ec_send_email_queued_result'] and otherwise routes through
 * the (test-swapped) datamachine/send-email-queued ability.
 *
 * @package ExtraChill\Users
 */

if ( ! function_exists( 'ec_send_email_queued' ) ) {
	/**
	 * Queue an email through the test double.
	 *
	 * @param array $args Email arguments.
	 * @return mixed
	 */
	function ec_send_email_queued( array $args ) {
		if ( array_key_exists( 'test_ec_send_email_queued_result', $GLOBALS ) ) {
			return $GLOBALS['test_ec_send_email_queued_result'];
		}
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/send-email-queued' ) : null;
		return $ability ? $ability->execute( $args ) : array( 'success' => true );
	}
}
