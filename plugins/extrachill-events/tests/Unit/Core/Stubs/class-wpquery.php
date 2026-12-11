<?php
/**
 * Minimal WP_Query double for host router tests.
 *
 * @package ExtraChillEvents\Tests
 */

if ( ! class_exists( 'WP_Query' ) ) {
	/** Holds the query variables for a test request. */
	class WP_Query {
		/** @var array Query variables. */
		public $query_vars = array();

		/**
		 * Read a query variable.
		 *
		 * @param string $name Query variable name.
		 * @param mixed  $default Default value.
		 * @return mixed
		 */
		public function get( $name, $default = '' ) {
			return $this->query_vars[ $name ] ?? $default;
		}
	}
}
