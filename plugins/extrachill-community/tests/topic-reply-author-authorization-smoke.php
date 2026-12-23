<?php
/**
 * Standalone test for author selection from WP-CLI.
 *
 * WP_CLI is a constant that would leak into every other test in a shared
 * WordPress process, so this branch runs alone. TopicReplyAuthorizationTest
 * covers every other context on real WordPress.
 */

namespace AgentsAPI\AI {
	class WP_Agent_Execution_Principal {
		public $acting_user_id     = 0;
		public $capability_ceiling = null;
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WP_CLI', true );

	class WP_Error {
		private $code;

		public function __construct( $code ) {
			$this->code = $code;
		}

		public function get_error_code() {
			return $this->code;
		}
	}

	class WP_Agent_Access {
		public static function get_current_principal() {
			return $GLOBALS['_test_principal'];
		}
	}

	$GLOBALS['_test_principal'] = null;
	$GLOBALS['_test_caps']      = array( 'publish_topics', 'publish_replies' );

	function get_current_user_id() {
		return 0;
	}

	function user_can( $user_id, $capability ) {
		return 8 === $user_id && in_array( $capability, $GLOBALS['_test_caps'], true );
	}

	function get_userdata( $user_id ) {
		return 8 === $user_id ? (object) array( 'ID' => 8 ) : false;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function ec_get_blog_id() {
		return 2;
	}

	function ec_with_blog( $blog_id, $callback ) {
		return $callback();
	}

	function extrachill_test_assert( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "FAIL: {$message}\n" );
			exit( 1 );
		}
	}

	require __DIR__ . '/../inc/content/topic-reply-write.php';

	$input = array( 'user_id' => 8 );
	extrachill_test_assert( extrachill_community_ability_create_topic_permission( $input ), 'WP-CLI topic author selection must pass ability permission.' );
	extrachill_test_assert( extrachill_community_ability_create_reply_permission( $input ), 'WP-CLI reply author selection must pass ability permission.' );
	extrachill_test_assert( 8 === extrachill_community_authorize_post_creation( $input, 'publish_topics' ), 'WP-CLI topic author selection must use a valid capable user.' );
	extrachill_test_assert( 8 === extrachill_community_authorize_post_creation( $input, 'publish_replies' ), 'WP-CLI reply author selection must use a valid capable user.' );
	extrachill_test_assert( 'missing_user' === extrachill_community_authorize_post_creation( array( 'user_id' => 99 ), 'publish_topics' )->get_error_code(), 'WP-CLI must reject an unknown author.' );

	$GLOBALS['_test_principal'] = new AgentsAPI\AI\WP_Agent_Execution_Principal();
	extrachill_test_assert( 'missing_user' === extrachill_community_authorize_post_creation( $input, 'publish_topics' )->get_error_code(), 'Agent execution cannot inherit WP-CLI author selection.' );

	$GLOBALS['_test_principal'] = null;
	$GLOBALS['_test_caps']      = array();
	extrachill_test_assert( 'cannot_publish' === extrachill_community_authorize_post_creation( $input, 'publish_replies' )->get_error_code(), 'WP-CLI must reject an author without the bbPress capability.' );

	echo "PASS: WP-CLI selects only valid, capable authors.\n";
}
