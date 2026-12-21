<?php
/**
 * Minimal stand-in for the global WP_Query in standalone tests.
 *
 * Mirrors the core methods production code calls, so the runtime never
 * needs a code path for query objects core can't produce.
 */
#[\AllowDynamicProperties]
final class EcTestQuery {
	public $posts      = array();
	public $query_vars = array();
	public $is_404     = false;

	public function __construct( array $props = array() ) {
		foreach ( $props as $key => $value ) {
			$this->{$key} = $value;
		}
	}

	/** Core WP_Query::set_404(): reset every is_* flag, mark 404, fire the action. */
	public function set_404() {
		foreach ( array_keys( get_object_vars( $this ) ) as $key ) {
			if ( 0 === strpos( $key, 'is_' ) ) {
				$this->{$key} = false;
			}
		}
		$this->is_404 = true;
		do_action( 'set_404', $this );
	}
}
