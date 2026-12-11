<?php
/**
 * Minimal Co-Authors Plus double: the `author` taxonomy byline API.
 *
 * Mirrors CAP's get_coauthor_by() (including the swap to a guest author linked
 * to a WP account), get_author_term(), and get_coauthors(). Active only while a
 * test installs it in $GLOBALS['coauthors_plus'], so other tests keep the
 * post_author fallback. Declared only when the real plugin is absent.
 *
 * @package ExtraChill\Users\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting

if ( ! class_exists( 'EC_Users_Coauthors_Plus_Double' ) ) {
	class EC_Users_Coauthors_Plus_Double {
		/** @var string */
		public $coauthor_taxonomy = 'author';

		/** @var array<string,object> Guest authors keyed by user_nicename. */
		public $guest_authors = array();

		public function __construct() {
			register_taxonomy( $this->coauthor_taxonomy, 'post', array( 'public' => false ) );
		}

		public function add_guest_author( string $nicename, string $linked_account = '' ): object {
			$guest = (object) array(
				'ID'             => 0,
				'type'           => 'guest-author',
				'user_nicename'  => $nicename,
				'user_login'     => $nicename,
				'linked_account' => $linked_account,
			);
			$this->guest_authors[ $nicename ] = $guest;
			return $guest;
		}

		public function get_coauthor_by( string $key, $value ) {
			foreach ( $this->guest_authors as $guest ) {
				if ( ( 'user_login' === $key && $guest->user_login === $value ) || ( 'user_nicename' === $key && $guest->user_nicename === $value ) ) {
					return $guest;
				}
			}
			$user = get_user_by( 'user_login' === $key ? 'login' : 'slug', $value );
			if ( ! $user ) {
				return false;
			}
			$user->type = 'wpuser';
			foreach ( $this->guest_authors as $guest ) {
				if ( $guest->linked_account === $user->user_login ) {
					return $guest;
				}
			}
			return $user;
		}

		public function get_author_term( $coauthor ) {
			$slug = empty( $coauthor->linked_account ) ? $coauthor->user_nicename : $coauthor->linked_account;
			return get_term_by( 'slug', 'cap-' . $slug, $this->coauthor_taxonomy );
		}

		/** Attach bylines to a post the way CAP stores them. */
		public function set_coauthors( int $post_id, array $nicenames ): void {
			wp_set_object_terms(
				$post_id,
				array_map(
					static function ( string $nicename ): string {
						return 'cap-' . $nicename;
					},
					$nicenames
				),
				$this->coauthor_taxonomy
			);
		}
	}
}

if ( ! function_exists( 'get_coauthors' ) ) {
	function get_coauthors( $post_id = 0 ) {
		global $coauthors_plus;
		if ( ! $coauthors_plus instanceof EC_Users_Coauthors_Plus_Double ) {
			return array();
		}
		$coauthors = array();
		foreach ( wp_get_object_terms( $post_id, $coauthors_plus->coauthor_taxonomy, array( 'fields' => 'slugs' ) ) as $slug ) {
			$coauthor = $coauthors_plus->get_coauthor_by( 'user_nicename', substr( $slug, 4 ) );
			if ( $coauthor ) {
				$coauthors[] = $coauthor;
			}
		}
		if ( ! $coauthors ) {
			$author = get_userdata( (int) get_post_field( 'post_author', $post_id ) );
			if ( $author ) {
				$coauthors[] = $author;
			}
		}
		return $coauthors;
	}
}
