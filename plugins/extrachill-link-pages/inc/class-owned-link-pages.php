<?php
/**
 * Owned Link Page engine shared by every owner definition.
 *
 * @package ExtraChillLinkPages
 */

namespace ExtraChill\LinkPages;

defined( 'ABSPATH' ) || exit;

/**
 * Owns authorization, snapshots, operations, provisioning, lifecycle, and
 * public projection for one kind of canonical owner object.
 *
 * An owner definition extends this class and supplies only what genuinely
 * differs: the owner reference shape (object kind, blog, subtype), its
 * authorization policy, the canonical source read, the management URL, and
 * optional snapshot/schema/projection extras, slug qualifiers, refresh hooks,
 * and an authority lock. The owner supplies identity; the page owns content.
 * The engine knows owner-reference shapes, never owner domains.
 */
abstract class Owned_Link_Pages {

	/** Owner object kind in the owner reference: `term` or `post`. */
	public const OWNER_KIND = 'term';

	/** Taxonomy or post type, owner-reference subtype, and error-code prefix. */
	public const KIND = '';

	/** Prefix for this definition's lifecycle failure actions and globals. */
	protected const HOOK_PREFIX = '';

	/** Stored snapshot meta key on the canonical Link Page. */
	public const SNAPSHOT_META_KEY = '';

	/** Audit meta key written when the owner disappears or is withdrawn. */
	public const ORPHAN_META_KEY = '';

	public const SNAPSHOT_VERSION = 1;

	/** Schema.org entity type for the public projection. */
	protected const SCHEMA_TYPE = '';

	/** Open Graph type for the public projection. */
	protected const OG_TYPE = 'profile';

	/** Audit policy recorded when the owner object is deleted. */
	protected const ORPHAN_POLICY = 'draft_on_owner_deleted';

	/**
	 * Whether mutation hooks registered in this request, keyed by owner class.
	 *
	 * @var array<string, bool>
	 */
	private static $hooks_registered = array();

	/** Resolve the blog that holds canonical owner objects. */
	abstract protected static function owner_blog_id(): int;

	/** Check the current user's exact authority over the owner; runs on the owner blog. */
	abstract protected static function authorize_owner( int $owner_id );

	/**
	 * Read the canonical owner profile; runs on the owner blog.
	 *
	 * Returns id, name, slug, description, website, image_url, image_alt,
	 * social_links, source_url, optional revision, and any kind-specific fields.
	 *
	 * @param \WP_Term|\WP_Post $owner Validated canonical owner object.
	 */
	abstract protected static function read_source( $owner );

	/**
	 * Build the owner's management destination.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	abstract public static function management_url( int $owner_id ): string;

	/**
	 * Kind-specific snapshot fields inserted before `source`.
	 *
	 * @param array $source Canonical source.
	 */
	protected static function snapshot_extras( array $source ): array {
		unset( $source );
		return array();
	}

	/**
	 * Validate the kind-specific snapshot fields.
	 *
	 * @param array $snapshot Stored snapshot.
	 */
	protected static function snapshot_extras_valid( array $snapshot ): bool {
		unset( $snapshot );
		return true;
	}

	/**
	 * The schema.org entity node's `@id` and `url`. Defaults to the Link
	 * Page itself; a kind whose owner publishes the same entity on its own
	 * canonical page returns that node so both pages describe one entity.
	 *
	 * @param array  $snapshot  Validated snapshot.
	 * @param string $canonical Canonical Link Page URL.
	 * @return array<string, string> The `@id` and `url` keys.
	 */
	protected static function schema_entity_node( array $snapshot, string $canonical ): array {
		unset( $snapshot );
		return array(
			'@id' => $canonical . '#' . static::KIND,
			'url' => $canonical,
		);
	}

	/**
	 * Kind-specific schema.org entity properties.
	 *
	 * @param array $snapshot Validated snapshot.
	 */
	protected static function schema_entity_extras( array $snapshot ): array {
		unset( $snapshot );
		return array();
	}

	/**
	 * Kind-specific public projection fields merged over the engine projection.
	 *
	 * A definition may add `assets`, `legacy_head_arguments`, `components` or
	 * extra `body_attributes`. Body attributes merge with the engine's; the
	 * engine's owner-type and owner-ID attributes always win. Executable keys
	 * apply only to the live projection and are dropped from the stored one.
	 *
	 * @param array $snapshot     Validated snapshot.
	 * @param int   $link_page_id Canonical Link Page ID.
	 */
	protected static function projection_extras( array $snapshot, int $link_page_id ): array {
		unset( $snapshot, $link_page_id );
		return array();
	}

	/**
	 * Optional slug qualifier tried before the stable ID suffix.
	 *
	 * @param array $source Canonical source.
	 */
	protected static function slug_qualifier( array $source ): string {
		unset( $source );
		return '';
	}

	/**
	 * Whether the snapshot's owner may be shown publicly. A kind whose owner
	 * has a visibility lifecycle (e.g. a post status) records it in its
	 * snapshot extras and answers here; an unavailable owner renders 404.
	 *
	 * @param array $snapshot Validated snapshot.
	 */
	protected static function snapshot_is_public( array $snapshot ): bool {
		unset( $snapshot );
		return true;
	}

	/**
	 * Serialize a mutation against owner authority changes. Kinds without an
	 * authority lifecycle run the callback directly.
	 *
	 * @param int      $owner_id  Canonical owner object ID.
	 * @param bool     $trusted  Whether the mutation follows a trusted canonical write.
	 * @param callable $callback Mutation.
	 */
	protected static function with_authority_lock( int $owner_id, bool $trusted, callable $callback ) {
		unset( $owner_id, $trusted );
		return $callback();
	}

	/**
	 * Actions that announce a committed canonical owner update, keyed by hook
	 * name with their priority. Each passes the owner ID as its first argument.
	 *
	 * @return array<string,int>
	 */
	protected static function refresh_hooks(): array {
		return array();
	}

	/** Register snapshot refreshes and deletion lifecycle hooks once. */
	public static function register_hooks(): void {
		if ( ! empty( self::$hooks_registered[ static::class ] ) ) {
			return;
		}
		self::$hooks_registered[ static::class ] = true;
		foreach ( static::refresh_hooks() as $hook => $priority ) {
			add_action( $hook, array( static::class, 'refresh_after_profile_update' ), $priority, 1 );
		}
		if ( 'term' === static::OWNER_KIND ) {
			add_action( 'pre_delete_term', array( static::class, 'capture_before_term_deletion' ), 10, 2 );
			add_action( 'delete_term', array( static::class, 'orphan_after_term_deletion' ), 20, 4 );
		}
	}

	/**
	 * Return the canonical opaque owner reference.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	public static function owner_reference( int $owner_id ) {
		if ( $owner_id < 1 || static::owner_blog_id() < 1 ) {
			return new \WP_Error( 'invalid_' . static::KIND . '_link_page_owner', __( 'A canonical Link Page owner is required.', 'extrachill-link-pages' ), array( 'status' => 404 ) );
		}
		return ec_normalize_link_page_owner_reference(
			array(
				'kind'      => static::OWNER_KIND,
				'blog_id'   => static::owner_blog_id(),
				'subtype'   => static::KIND,
				'object_id' => $owner_id,
			)
		);
	}

	/**
	 * Require exact current authority, evaluated on the canonical owner blog.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	public static function authorize( int $owner_id ) {
		return static::with_owner_blog(
			static function () use ( $owner_id ) {
				return static::authorize_owner( $owner_id );
			}
		);
	}

	/**
	 * Canonical ownership metadata needs no legacy claims.
	 *
	 * @param mixed $operation Runtime operation.
	 * @param mixed $context   Runtime context.
	 */
	public static function compatibility_provider( $operation, $context ): array {
		unset( $operation, $context );
		return array();
	}

	/**
	 * Claim only exact canonical owners of this kind.
	 *
	 * @param array $resolved Resolved runtime owner binding.
	 */
	public static function operation_provider( $resolved ) {
		if ( ! self::is_owner( $resolved['owner'] ?? array() ) ) {
			return null;
		}
		return array(
			'authorize' => array( static::class, 'operation_authorize' ),
			'read'      => array( static::class, 'operation_read' ),
			'save'      => array( static::class, 'operation_save' ),
		);
	}

	/**
	 * Reauthorize every generic operation against exact membership.
	 *
	 * @param array  $resolved  Resolved runtime owner binding.
	 * @param string $operation Runtime operation.
	 */
	public static function operation_authorize( $resolved, $operation ) {
		if ( ! in_array( $operation, array( 'read', 'save', 'read-analytics' ), true ) || ! self::binding_is_exact( $resolved ) ) {
			return false;
		}
		return static::authorize( (int) $resolved['owner']['object_id'] );
	}

	/**
	 * Read generic persistence and the stored identity snapshot.
	 *
	 * @param array $resolved Resolved runtime owner binding.
	 */
	public static function operation_read( $resolved ) {
		$allowed = static::operation_authorize( $resolved, 'read' );
		if ( true !== $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : static::forbidden();
		}
		$snapshot = self::read_snapshot( (int) $resolved['link_page_id'], (string) $resolved['owner_reference'] );
		$data     = is_wp_error( $snapshot ) ? $snapshot : ec_read_link_page_persistence( (int) $resolved['link_page_id'] );
		return is_wp_error( $data ) ? $data : self::compose_response( $data, $snapshot );
	}

	/**
	 * Save generic data and a fresh identity snapshot in one compensatable lock.
	 *
	 * @param array $resolved Resolved runtime owner binding.
	 * @param mixed $data     Generic save payload.
	 */
	public static function operation_save( $resolved, $data ) {
		$allowed = static::operation_authorize( $resolved, 'save' );
		if ( true !== $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : static::forbidden();
		}
		return static::with_authority_lock(
			(int) $resolved['owner']['object_id'],
			false,
			static function () use ( $resolved, $data ) {
				return ec_with_link_page_storage_blog(
					static function () use ( $resolved, $data ) {
						return ec_with_link_page_lock_scope(
							(int) $resolved['link_page_id'],
							static function () use ( $resolved, $data ) {
								return self::operation_save_locked( $resolved, $data );
							}
						);
					}
				);
			}
		);
	}

	/**
	 * Save generic persistence and owner state through one composed mutation.
	 *
	 * @param array $resolved Resolved runtime owner binding.
	 * @param mixed $data     Generic save payload.
	 */
	private static function operation_save_locked( array $resolved, $data ) {
		$allowed_keys = array( 'links', 'css_vars', 'bio', 'default_tab_id', 'link_expiration_enabled', 'redirect_enabled', 'redirect_target_url', 'youtube_embed_enabled', 'meta_pixel_id', 'google_tag_id', 'google_tag_manager_id', 'social_icons_position', 'profile_image_shape', 'profile_image_id', 'background_image_id', 'expected_revision' );
		if ( ! is_array( $data ) || array_diff( array_keys( $data ), $allowed_keys ) ) {
			return new \WP_Error( 'invalid_' . static::KIND . '_link_page_save', __( 'The Link Page save contains unsupported fields.', 'extrachill-link-pages' ), array( 'status' => 400 ) );
		}
		$link_page_id = (int) $resolved['link_page_id'];
		$current      = ec_read_link_page_persistence( $link_page_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$expected_revision = isset( $data['expected_revision'] ) ? (string) $data['expected_revision'] : '';
		if ( '' !== $expected_revision && ! hash_equals( self::persistence_revision( $current ), $expected_revision ) ) {
			return static::error( 'revision_conflict', __( 'The Link Page changed before this save could be applied.', 'extrachill-link-pages' ), array( 'status' => 409 ) );
		}
		unset( $data['expected_revision'] );
		$snapshot = self::build_snapshot( (int) $resolved['owner']['object_id'], (string) $resolved['owner_reference'], $source_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$saved = self::save_owner_state_locked( $link_page_id, $snapshot, $source_id, 'save', $data );
		return is_wp_error( $saved ) ? $saved : self::compose_response( $saved, $snapshot );
	}

	/**
	 * Provision one page under the generic owner/page locks and slug tiers.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	public static function provision( int $owner_id ) {
		$allowed = static::authorize( $owner_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return static::with_authority_lock(
			$owner_id,
			false,
			static function () use ( $owner_id ) {
				return self::provision_locked( $owner_id );
			}
		);
	}

	/**
	 * Provision generic ownership and owner state through one composed mutation.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	private static function provision_locked( int $owner_id ) {
		$reference = static::owner_reference( $owner_id );
		if ( is_wp_error( $reference ) ) {
			return $reference;
		}
		return ec_with_link_page_storage_blog(
			static function () use ( $owner_id, $reference ) {
				$source = self::read_live_source( $owner_id );
				if ( is_wp_error( $source ) ) {
					return $source;
				}
				$provisioned = null;
				$snapshot    = self::snapshot_from_source( $source, $reference );
				foreach ( self::slug_candidates( $source ) as $slug ) {
					$provisioned = ec_provision_owned_link_page_composed(
						$reference,
						$source['name'],
						$slug,
						static function ( $link_page_id, $owner_reference, $created ) use ( $snapshot, $source ) {
							unset( $owner_reference );
							$fields = array();
							if ( $created ) {
								$fields['display_title'] = wp_slash( $snapshot['title'] );
								if ( '' !== $snapshot['description'] && '' === (string) get_post_meta( $link_page_id, '_link_page_bio_text', true ) ) {
									$fields['bio'] = wp_slash( $snapshot['description'] );
								}
							}
							$saved = self::save_owner_state_locked( (int) $link_page_id, $snapshot, $source['image_id'] ?? null, 'provision', $fields );
							return is_wp_error( $saved ) ? $saved : true;
						},
						false,
						static function () use ( $owner_id ) {
							return static::authorize( $owner_id );
						}
					);
					if ( ! is_wp_error( $provisioned ) || 'link_page_slug_conflict' !== $provisioned->get_error_code() ) {
						break;
					}
				}
				if ( is_wp_error( $provisioned ) ) {
					return $provisioned;
				}
				$link_page_id        = (int) $provisioned['link_page_id'];
				$response            = self::compose_response( ec_read_link_page_persistence( $link_page_id ), $snapshot );
				$response['created'] = ! empty( $provisioned['created'] );
				return $response;
			}
		);
	}

	/**
	 * Persist image ownership and the public snapshot under the exact page lock.
	 *
	 * @param int      $link_page_id Canonical Link Page ID.
	 * @param array    $snapshot     Fresh snapshot.
	 * @param int|null $source_id    Owner image ID, or null if the provider does not supply images.
	 * @param string   $operation    save, provision, or refresh.
	 * @param array    $fields       Generic save fields.
	 */
	private static function save_owner_state_locked( int $link_page_id, array $snapshot, ?int $source_id, string $operation, array $fields = array() ) {
		$explicit = array_key_exists( 'profile_image_id', $fields );
		$current  = absint( get_post_meta( $link_page_id, '_link_page_profile_image_id', true ) );
		$owned    = (bool) get_post_meta( $link_page_id, '_link_page_profile_image_is_owned', true );
		$previous = absint( get_post_meta( $link_page_id, '_link_page_profile_image_source_id', true ) );
		$copied   = 0;
		if ( $explicit ) {
			$image_id = $fields['profile_image_id'];
			if ( ! is_int( $image_id ) || $image_id < 0 || ( $image_id && ( 'attachment' !== get_post_type( $image_id ) || ! wp_attachment_is_image( $image_id ) ) ) ) {
				return self::error( 'invalid_profile_image', __( 'Use an image attachment ID from the Link Page storage site, or 0 to follow the owner.', 'extrachill-link-pages' ), array( 'status' => 400 ) );
			}
			$owned = $image_id > 0;
		}
		if ( ! $owned && ( $explicit || null !== $source_id ) ) {
			$source_id = $source_id ?? 0;
			$image_id  = 0;
			if ( $source_id && $source_id === $previous && $current && wp_attachment_is_image( $current ) ) {
				$image_id = $current;
			} elseif ( $source_id ) {
				$image_id = self::materialize_seed_image( $source_id );
				if ( is_wp_error( $image_id ) ) {
					return $image_id;
				}
				$copied = get_current_blog_id() !== static::owner_blog_id() ? $image_id : 0;
			}
			if ( $explicit || $current !== $image_id || $previous !== $source_id ) {
				$fields['profile_image_id']        = $image_id;
				$fields['profile_image_source_id'] = $source_id;
			}
		}
		$finalizer = static function ( $id ) use ( $snapshot, $operation ) {
			return self::finalize_owner_state( (int) $id, (string) $snapshot['owner_reference'], $snapshot, $operation );
		};
		if ( ! $fields && 'save' !== $operation ) {
			$finalized = $finalizer( $link_page_id );
			return is_wp_error( $finalized ) ? $finalized : ec_read_link_page_persistence( $link_page_id );
		}
		$saved           = ec_save_link_page_persistence_composed_locked( $link_page_id, $fields, $finalizer );
		$rollback_errors = array( 'link_page_save_compensation_failed', static::KIND . '_link_page_' . $operation . '_compensation_failed' );
		if ( is_wp_error( $saved ) && $copied && ! in_array( $saved->get_error_code(), $rollback_errors, true ) ) {
			wp_delete_attachment( $copied, true );
		}
		return $saved;
	}

	/**
	 * Copy an owner attachment to the storage blog. Attachment IDs are site-local.
	 *
	 * @param int $image_id Owner attachment ID.
	 * @return int|\WP_Error Storage attachment ID or error.
	 */
	private static function materialize_seed_image( int $image_id ) {
		$source = static::with_owner_blog(
			static function () use ( $image_id ) {
				if ( ! wp_attachment_is_image( $image_id ) ) {
					return self::error( 'invalid_profile_image', __( 'The owner image is not an image attachment.', 'extrachill-link-pages' ) );
				}
				return array(
					'file'  => get_attached_file( $image_id ),
					'title' => get_the_title( $image_id ),
				);
			}
		);
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( get_current_blog_id() === static::owner_blog_id() ) {
			return $image_id;
		}
		if ( ! $source['file'] || ! is_readable( $source['file'] ) ) {
			return self::error( 'profile_image_file_missing', __( 'The owner image file is unavailable.', 'extrachill-link-pages' ) );
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		$temp = wp_tempnam( $source['file'] );
		try {
			if ( ! $temp || ! copy( $source['file'], $temp ) ) {
				return self::error( 'profile_image_copy_failed', __( 'The owner image could not be copied.', 'extrachill-link-pages' ) );
			}
			return media_handle_sideload(
				array(
					'name'     => wp_basename( $source['file'] ),
					'tmp_name' => $temp,
				),
				0,
				$source['title']
			);
		} finally {
			if ( $temp && file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}

	/**
	 * Write owner-owned state under the composed page lock, compensating on failure.
	 *
	 * @param int    $link_page_id Canonical Link Page ID.
	 * @param string $reference    Owner reference.
	 * @param array  $snapshot     Fresh snapshot.
	 * @param string $operation    save, provision, or refresh.
	 */
	private static function finalize_owner_state( int $link_page_id, string $reference, array $snapshot, string $operation ) {
		$before = array(
			static::SNAPSHOT_META_KEY             => ec_snapshot_link_page_meta( $link_page_id, static::SNAPSHOT_META_KEY ),
			EC_LINK_PAGE_PUBLIC_SNAPSHOT_META_KEY => ec_snapshot_link_page_meta( $link_page_id, EC_LINK_PAGE_PUBLIC_SNAPSHOT_META_KEY ),
		);
		if ( ! ec_write_link_page_meta( $link_page_id, static::SNAPSHOT_META_KEY, $snapshot ) ) {
			$error = static::error( 'snapshot_save_failed', __( 'The Link Page snapshot could not be saved.', 'extrachill-link-pages' ) );
			return ec_restore_link_page_meta_snapshots( $link_page_id, $before ) ? $error : static::compensation_failed( $error, $operation );
		}
		$public = ec_save_link_page_public_projection_snapshot( $link_page_id, $reference, array_diff_key( self::projection_from_snapshot( $snapshot, $link_page_id ), array_flip( array( 'assets', 'legacy_head_arguments', 'body_style', 'components' ) ) ) );
		if ( is_wp_error( $public ) ) {
			return ec_restore_link_page_meta_snapshots( $link_page_id, $before ) ? $public : static::compensation_failed( $public, $operation );
		}
		try {
			do_action( 'ec_link_page_save', $link_page_id );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			$error = static::error( 'final_hook_failed', __( 'The Link Page final mutation hook failed.', 'extrachill-link-pages' ) );
			return ec_restore_link_page_meta_snapshots( $link_page_id, $before ) ? $error : static::compensation_failed( $error, $operation );
		}
		return true;
	}

	/**
	 * Refresh the public snapshot without provisioning a missing page.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	public static function refresh_snapshot( int $owner_id ) {
		return self::refresh_snapshot_mutation( $owner_id, false );
	}

	/**
	 * Execute an authorized or trusted snapshot refresh.
	 *
	 * @param int  $owner_id Canonical owner object ID.
	 * @param bool $trusted Whether a trusted canonical mutation already persisted.
	 */
	private static function refresh_snapshot_mutation( int $owner_id, bool $trusted ) {
		if ( ! $trusted ) {
			$allowed = static::authorize( $owner_id );
			if ( true !== $allowed ) {
				return $allowed;
			}
		}
		return static::with_authority_lock(
			$owner_id,
			$trusted,
			static function () use ( $owner_id, $trusted ) {
				return self::refresh_snapshot_locked( $owner_id, $trusted );
			}
		);
	}

	/**
	 * Refresh while owner authority remains lock-current.
	 *
	 * @param int  $owner_id Canonical owner object ID.
	 * @param bool $trusted Whether a trusted canonical mutation already persisted.
	 */
	private static function refresh_snapshot_locked( int $owner_id, bool $trusted ) {
		$reference    = static::owner_reference( $owner_id );
		$link_page_id = is_wp_error( $reference ) ? $reference : ec_get_link_page_id_for_owner( $reference );
		if ( is_wp_error( $link_page_id ) || ! $link_page_id ) {
			return is_wp_error( $link_page_id ) ? $link_page_id : self::not_found();
		}
		$source_id = null;
		$snapshot  = self::build_snapshot( $owner_id, $reference, $source_id );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id, $snapshot, $source_id, $trusted, $owner_id ) {
				return ec_with_link_page_lock_scope(
					(int) $link_page_id,
					static function () use ( $link_page_id, $snapshot, $source_id, $trusted, $owner_id ) {
						if ( ! $trusted ) {
							$allowed = static::authorize( $owner_id );
							if ( true !== $allowed ) {
								return $allowed;
							}
						}
						$saved = self::save_owner_state_locked( (int) $link_page_id, $snapshot, $source_id, 'refresh' );
						return self::compose_response( $saved, $snapshot );
					}
				);
			}
		);
	}

	/**
	 * Trusted refresh after an already-authorized canonical profile mutation.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	public static function refresh_after_profile_update( $owner_id ): void {
		if ( get_current_blog_id() !== static::owner_blog_id() ) {
			return;
		}
		$result = self::refresh_snapshot_mutation( absint( $owner_id ), true );
		if ( is_wp_error( $result ) && ! in_array( $result->get_error_code(), array( static::KIND . '_link_page_not_found', static::KIND . '_link_page_forbidden' ), true ) ) {
			do_action( static::HOOK_PREFIX . static::KIND . '_link_page_snapshot_refresh_failed', absint( $owner_id ), $result );
		}
	}

	/**
	 * Capture the exact owner/page binding while the owner term still exists.
	 *
	 * @param int    $owner_id  Term being deleted.
	 * @param string $taxonomy Term taxonomy.
	 */
	public static function capture_before_term_deletion( $owner_id, $taxonomy ): void {
		if ( static::KIND !== $taxonomy || get_current_blog_id() !== static::owner_blog_id() ) {
			return;
		}
		$reference = static::owner_reference( absint( $owner_id ) );
		$page_id   = is_wp_error( $reference ) ? $reference : ec_get_link_page_id_for_owner( $reference );
		if ( is_wp_error( $page_id ) ) {
			do_action( static::HOOK_PREFIX . static::KIND . '_link_page_orphan_capture_failed', absint( $owner_id ), $page_id );
		} elseif ( $page_id ) {
			$GLOBALS[ static::HOOK_PREFIX . 'deleting_' . static::KIND . '_link_pages' ][ absint( $owner_id ) ] = array(
				'link_page_id'    => (int) $page_id,
				'owner_reference' => $reference,
			);
		}
	}

	/**
	 * Draft the public page and preserve audit metadata after owner deletion.
	 *
	 * @param int    $owner_id         Deleted owner term ID.
	 * @param int    $term_taxonomy_id Deleted term taxonomy ID.
	 * @param string $taxonomy         Term taxonomy.
	 * @param mixed  $deleted_term     Deleted term copy.
	 */
	public static function orphan_after_term_deletion( $owner_id, $term_taxonomy_id, $taxonomy, $deleted_term ): void {
		unset( $term_taxonomy_id );
		if ( static::KIND !== $taxonomy || get_current_blog_id() !== static::owner_blog_id() ) {
			return;
		}
		$global  = static::HOOK_PREFIX . 'deleting_' . static::KIND . '_link_pages';
		$capture = $GLOBALS[ $global ][ absint( $owner_id ) ] ?? null;
		unset( $GLOBALS[ $global ][ absint( $owner_id ) ] );
		if ( ! is_array( $capture ) ) {
			$reference = sprintf( '%s:%d:%s:%d', static::OWNER_KIND, static::owner_blog_id(), static::KIND, absint( $owner_id ) );
			$capture   = ec_with_link_page_storage_blog(
				static function () use ( $reference ) {
					$ids = get_posts(
						array(
							'post_type'      => ec_link_page_post_type(),
							'post_status'    => 'any',
							'meta_key'       => EC_LINK_PAGE_OWNER_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Rare orphan recovery, capped at two rows.
							'meta_value'     => $reference, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Rare orphan recovery, capped at two rows.
							'posts_per_page' => 2,
							'fields'         => 'ids',
						)
					);
					return 1 === count( $ids ) ? array(
						'link_page_id'    => (int) $ids[0],
						'owner_reference' => $reference,
					) : null;
				}
			);
			if ( ! is_array( $capture ) ) {
				do_action( static::HOOK_PREFIX . static::KIND . '_link_page_orphan_capture_failed', absint( $owner_id ), static::error( 'orphan_recovery_failed', __( 'The deleted Link Page owner binding could not be recovered.', 'extrachill-link-pages' ) ) );
				return;
			}
		}
		$result = static::draft_captured_page( $capture, absint( $owner_id ), static::ORPHAN_POLICY, sanitize_text_field( is_object( $deleted_term ) && isset( $deleted_term->name ) ? (string) $deleted_term->name : '' ) );
		if ( is_wp_error( $result ) ) {
			do_action( static::HOOK_PREFIX . static::KIND . '_link_page_orphan_failed', absint( $owner_id ), $capture, $result );
		}
	}

	/**
	 * Draft one exact captured page and preserve immutable audit owner metadata.
	 *
	 * @param array  $capture Captured page binding.
	 * @param int    $owner_id Owner object ID.
	 * @param string $policy  Audit policy.
	 * @param string $name    Owner name at deletion time.
	 */
	protected static function draft_captured_page( array $capture, int $owner_id, string $policy, string $name ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $capture, $owner_id, $policy, $name ) {
				$link_page_id = (int) $capture['link_page_id'];
				return ec_with_link_page_lock_scope(
					$link_page_id,
					static function () use ( $capture, $owner_id, $policy, $name, $link_page_id ) {
						if ( array( $capture['owner_reference'] ) !== ec_get_stored_link_page_owner_references( $link_page_id ) ) {
							return static::error( 'orphan_owner_changed', __( 'The Link Page owner changed before cleanup.', 'extrachill-link-pages' ) );
						}
						if ( ! ec_write_link_page_meta( $link_page_id, static::ORPHAN_META_KEY, static::orphan_audit( (string) $capture['owner_reference'], $owner_id, $name, $policy ) ) ) {
							ec_purge_link_page_after_mutation( $link_page_id );
							return static::error( 'orphan_audit_failed', __( 'The Link Page audit could not be saved.', 'extrachill-link-pages' ) );
						}
						$updated = wp_update_post(
							array(
								'ID'          => $link_page_id,
								'post_status' => 'draft',
							),
							true
						);
						ec_purge_link_page_after_mutation( $link_page_id );
						return is_wp_error( $updated ) || 'draft' !== get_post_field( 'post_status', $link_page_id ) ? static::error( 'orphan_draft_failed', __( 'The Link Page could not be made non-public.', 'extrachill-link-pages' ) ) : true;
					}
				);
			}
		);
	}

	/**
	 * Build the immutable owner audit record.
	 *
	 * @param string $reference Owner reference.
	 * @param int    $owner_id   Owner object ID.
	 * @param string $name      Owner name.
	 * @param string $policy    Audit policy.
	 */
	protected static function orphan_audit( string $reference, int $owner_id, string $name, string $policy ): array {
		return array(
			'version'               => 1,
			'owner_reference'       => $reference,
			static::source_id_key() => $owner_id,
			static::KIND . '_name'  => $name,
			'orphaned_at'           => gmdate( 'c' ),
			'policy'                => $policy,
		);
	}

	/**
	 * Project public output from the stored owner snapshot and page content.
	 *
	 * @param array $context Runtime projection context.
	 */
	public static function public_projection_provider( $context ) {
		if ( ! self::is_owner( $context['owner'] ?? array() ) ) {
			return null;
		}
		$link_page_id = (int) $context['link_page_id'];
		$snapshot     = self::read_snapshot( $link_page_id, (string) $context['owner_reference'] );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		if ( ! isset( $context['draft_data'] ) && ! static::snapshot_is_public( $snapshot ) ) {
			return new \WP_Error( 'link_page_public_owner_unavailable', __( 'The Link Page public owner is unavailable.', 'extrachill-link-pages' ), array( 'status' => 404 ) );
		}
		return self::projection_from_snapshot( $snapshot, $link_page_id, $context['draft_data'] ?? null );
	}

	/**
	 * Fit free text inside the stored schema value limit (2048 bytes), cut
	 * at a word boundary; shorter text is returned unchanged.
	 *
	 * @param string $text Plain text.
	 */
	private static function schema_text( string $text ): string {
		if ( strlen( $text ) <= 2048 ) {
			return $text;
		}
		// 510 characters of at most four bytes each, plus the ellipsis.
		$cut   = mb_substr( $text, 0, 510 );
		$space = strrpos( $cut, ' ' );
		return rtrim( false === $space ? $cut : substr( $cut, 0, $space ) ) . '...';
	}

	/**
	 * Build the public projection shared by live and stored paths.
	 *
	 * The snapshot supplies entity metadata, not the page title, image or bio.
	 *
	 * @param array $snapshot     Validated snapshot.
	 * @param int   $link_page_id Canonical Link Page ID.
	 * @param array $draft_data   Authorized draft data, or null for the saved page.
	 */
	private static function projection_from_snapshot( array $snapshot, int $link_page_id, ?array $draft_data = null ): array {
		$canonical = ec_get_link_page_public_url( $link_page_id );
		$node      = static::schema_entity_node( $snapshot, $canonical );
		$entity_id = (string) $node['@id'];
		$owner_id  = (int) $snapshot['source'][ static::source_id_key() ];
		$page      = $draft_data ?? ec_read_link_page_persistence( $link_page_id );
		$bio       = is_wp_error( $page ) ? '' : (string) ( $page['bio'] ?? '' );
		$title     = is_wp_error( $page ) ? '' : (string) $page['display_title'];
		$image_url = is_wp_error( $page ) ? '' : (string) $page['profile_image_url'];
		$entity    = array(
			'@type'       => static::SCHEMA_TYPE,
			'@id'         => $entity_id,
			'name'        => $title,
			'url'         => (string) $node['url'],
			'description' => self::schema_text( $snapshot['description'] ),
		);
		if ( '' !== $image_url ) {
			$entity['image'] = $image_url;
		}
		$entity  = array_merge( $entity, static::schema_entity_extras( $snapshot ) );
		$same_as = array_values( array_unique( array_filter( array_merge( array( $snapshot['website'] ), array_column( $snapshot['social_links'], 'url' ) ) ) ) );
		if ( $same_as ) {
			$entity['sameAs'] = $same_as;
		}
		$projection = array(
			'display_title'   => $title,
			'bio'             => $bio,
			'profile_img_url' => $image_url,
			'social_links'    => $snapshot['social_links'],
			'social_renderer' => 'ec_render_link_page_social_links',
			'management_url'  => static::management_url( $owner_id ),
			'body_attributes' => array(
				'data-extrch-owner-type'              => static::KIND,
				'data-extrch-' . static::KIND . '-id' => (string) $owner_id,
			),
			'seo'             => array(
				'description' => $bio,
				'canonical'   => $canonical,
				'image'       => $image_url,
				'og_type'     => static::OG_TYPE,
				'schema'      => array(
					$entity,
					array(
						'@type'      => 'ProfilePage',
						'@id'        => $canonical . '#profilepage',
						'url'        => $canonical,
						'name'       => $title,
						'mainEntity' => array( '@id' => $entity_id ),
					),
				),
			),
			'tracking_url'    => trailingslashit( get_home_url( ec_get_link_page_storage_blog_id(), '/' ) ) . 'wp-json/extrachill/v1/analytics/click',
		);
		$extras     = static::projection_extras( $snapshot, $link_page_id );
		if ( isset( $extras['body_attributes'] ) && is_array( $extras['body_attributes'] ) ) {
			$extras['body_attributes'] = array_merge( $extras['body_attributes'], $projection['body_attributes'] );
		}
		return array_merge( $projection, $extras );
	}

	/**
	 * Delegate analytics in canonical storage context after exact authorization.
	 *
	 * @param int    $owner_id    Canonical owner object ID.
	 * @param int    $date_range Days, clamped to 1-90.
	 * @param string $start_date Optional Y-m-d start.
	 * @param string $end_date   Optional Y-m-d end.
	 */
	public static function analytics( int $owner_id, int $date_range = 30, string $start_date = '', string $end_date = '' ) {
		$allowed = static::authorize( $owner_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$reference    = static::owner_reference( $owner_id );
		$link_page_id = is_wp_error( $reference ) ? $reference : ec_get_link_page_id_for_owner( $reference );
		if ( is_wp_error( $link_page_id ) || ! $link_page_id ) {
			return is_wp_error( $link_page_id ) ? $link_page_id : self::not_found();
		}
		$result = ec_with_link_page_storage_blog(
			static function () use ( $link_page_id, $date_range, $start_date, $end_date ) {
				return apply_filters( 'extrachill_get_link_page_analytics', null, (int) $link_page_id, max( 1, min( 90, $date_range ) ), '' !== $start_date ? $start_date : null, '' !== $end_date ? $end_date : null );
			}
		);
		return is_array( $result ) || is_wp_error( $result ) ? $result : static::error( 'analytics_unavailable', __( 'Link Page analytics are unavailable.', 'extrachill-link-pages' ), array( 'status' => 503 ) );
	}

	/**
	 * Build a fresh snapshot from canonical owner data without HTTP.
	 *
	 * @param int      $owner_id  Canonical owner object ID.
	 * @param string   $reference Owner reference.
	 * @param int|null $source_id Output: owner attachment ID when supplied.
	 */
	private static function build_snapshot( int $owner_id, string $reference, ?int &$source_id = null ) {
		$source = self::read_live_source( $owner_id );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$source_id = $source['image_id'] ?? null;
		return self::snapshot_from_source( $source, $reference );
	}

	/**
	 * Read the canonical source on the owner blog, restoring the caller exactly.
	 *
	 * @param int $owner_id Canonical owner object ID.
	 */
	private static function read_live_source( int $owner_id ) {
		return static::with_owner_blog(
			static function () use ( $owner_id ) {
				$owner = 'term' === static::OWNER_KIND ? get_term( $owner_id, static::KIND ) : get_post( $owner_id );
				$type  = 'term' === static::OWNER_KIND ? ( $owner->taxonomy ?? '' ) : ( $owner->post_type ?? '' );
				if ( ! $owner || is_wp_error( $owner ) || static::KIND !== $type ) {
					return static::error( 'owner_not_found', __( 'The canonical Link Page owner no longer exists.', 'extrachill-link-pages' ), array( 'status' => 404 ) );
				}
				return static::read_source( $owner );
			}
		);
	}

	/**
	 * Convert canonical source data into the immutable public snapshot.
	 *
	 * @param array  $source    Canonical source.
	 * @param string $reference Owner reference.
	 */
	private static function snapshot_from_source( array $source, string $reference ): array {
		$extras      = static::snapshot_extras( $source );
		$fingerprint = array_intersect_key( $source, array_flip( array( 'id', 'name', 'slug', 'description', 'website', 'image_url', 'image_alt', 'social_links' ) ) ) + $extras;
		ksort( $fingerprint );
		$encoded = wp_json_encode( $fingerprint, JSON_INVALID_UTF8_SUBSTITUTE );
		return array(
			'version'         => static::SNAPSHOT_VERSION,
			'owner_reference' => $reference,
			'title'           => sanitize_text_field( (string) $source['name'] ),
			'description'     => sanitize_textarea_field( (string) $source['description'] ),
			'image_url'       => esc_url_raw( (string) ( $source['image_url'] ?? '' ), array( 'http', 'https' ) ),
			'image_alt'       => sanitize_text_field( (string) ( $source['image_alt'] ?? '' ) ),
			'website'         => esc_url_raw( (string) ( $source['website'] ?? '' ), array( 'http', 'https' ) ),
			'social_links'    => array_values( (array) ( $source['social_links'] ?? array() ) ),
		) + $extras + array(
			'source' => array(
				'blog_id'                 => static::owner_blog_id(),
				static::source_type_key() => static::KIND,
				static::source_id_key()   => (int) $source['id'],
				'version'                 => ! empty( $source['revision'] ) ? (string) $source['revision'] : hash( 'sha256', false === $encoded ? static::KIND . '-source-json-encoding-failed' : $encoded ),
				'refreshed_at'            => gmdate( 'c' ),
				'public_url'              => is_wp_error( $source['source_url'] ?? null ) ? '' : esc_url_raw( (string) ( $source['source_url'] ?? '' ), array( 'http', 'https' ) ),
			),
		);
	}

	/**
	 * Validate a stored snapshot against the exact immutable owner binding.
	 *
	 * @param int    $link_page_id Canonical Link Page ID.
	 * @param string $reference    Owner reference.
	 */
	private static function read_snapshot( int $link_page_id, string $reference ) {
		$snapshot = get_post_meta( $link_page_id, static::SNAPSHOT_META_KEY, true );
		$source   = is_array( $snapshot ) ? (array) ( $snapshot['source'] ?? array() ) : array();
		$owner    = ec_parse_link_page_owner_reference( $reference );
		$required = array( 'version', 'owner_reference', 'title', 'description', 'image_url', 'image_alt', 'website', 'social_links', 'source' );
		if ( is_wp_error( $owner ) || ! is_array( $snapshot ) || array_diff( $required, array_keys( $snapshot ) ) || static::SNAPSHOT_VERSION !== (int) $snapshot['version'] || $reference !== $snapshot['owner_reference'] || static::owner_blog_id() !== (int) ( $source['blog_id'] ?? 0 ) || static::KIND !== ( $source[ static::source_type_key() ] ?? '' ) || (int) ( $source[ static::source_id_key() ] ?? 0 ) !== (int) $owner['object_id'] || empty( $source['version'] ) || empty( $source['refreshed_at'] ) || ! is_array( $snapshot['social_links'] ) || ! static::snapshot_extras_valid( $snapshot ) ) {
			return static::error( 'snapshot_invalid', __( 'The Link Page public snapshot is missing, stale, or corrupt.', 'extrachill-link-pages' ), array( 'status' => 503 ) );
		}
		return $snapshot;
	}

	/**
	 * Compose owner identity with owner-neutral persistence.
	 *
	 * @param array|\WP_Error $data     Generic persistence.
	 * @param array           $snapshot Validated snapshot.
	 */
	private static function compose_response( $data, array $snapshot ) {
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$owner_id         = (int) $snapshot['source'][ static::source_id_key() ];
		$data['revision'] = self::persistence_revision( $data );
		// Legacy clients edit only ordinary sections; feed abilities own feed mutations.
		foreach ( array( 'links', 'link_sections' ) as $key ) {
			$data[ $key ] = array_values( array_filter( $data[ $key ], static fn( $section ) => 'feed' !== ( $section['type'] ?? '' ) ) );
		}
		return array(
			static::KIND => array(
				static::OWNER_KIND . '_id' => $owner_id,
				'owner_reference'          => $snapshot['owner_reference'],
				'title'                    => $snapshot['title'],
				'management_url'           => static::management_url( $owner_id ),
				'snapshot'                 => $snapshot,
			),
			'link_page'  => array_merge( $data, array( 'public_url' => ec_get_link_page_public_url( (int) $data['link_page_id'] ) ) ),
		);
	}

	/**
	 * Hash only canonical generic persistence fields for optimistic concurrency.
	 *
	 * @param array $data Generic persistence.
	 */
	private static function persistence_revision( array $data ): string {
		$encoded = wp_json_encode( array_intersect_key( $data, array_flip( array( 'links', 'css_vars', 'bio', 'settings', 'background_image_id', 'default_tab_id', 'profile_image_id', 'profile_image_is_owned' ) ) ) );
		return hash( 'sha256', false === $encoded ? '{}' : $encoded );
	}

	/**
	 * Deterministic base, optional qualifier, and stable ID suffix.
	 *
	 * @param array $source Canonical source.
	 */
	private static function slug_candidates( array $source ): array {
		$base       = sanitize_title( (string) $source['slug'] );
		$qualifier  = sanitize_title( static::slug_qualifier( $source ) );
		$candidates = array( $base );
		if ( $qualifier ) {
			$candidates[] = $base . '-' . $qualifier;
		}
		$candidates[] = $base . '-' . static::KIND . '-' . (int) $source['id'];
		return array_values( array_unique( array_filter( $candidates ) ) );
	}

	/**
	 * Run against the canonical owner blog and restore the caller exactly.
	 *
	 * @param callable $callback Work to run on the owner blog.
	 */
	protected static function with_owner_blog( callable $callback ) {
		$owner_blog_id = static::owner_blog_id();
		$did_switch    = get_current_blog_id() !== $owner_blog_id;
		if ( $did_switch ) {
			switch_to_blog( $owner_blog_id );
			if ( get_current_blog_id() !== $owner_blog_id ) {
				return static::error( 'owner_blog_switch_failed', __( 'The canonical Link Page owner site is unavailable.', 'extrachill-link-pages' ) );
			}
		}
		try {
			return $callback();
		} finally {
			if ( $did_switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Confirm the page and owner form an exact round-trip binding.
	 *
	 * @param array $resolved Resolved runtime owner binding.
	 */
	private static function binding_is_exact( array $resolved ): bool {
		if ( ! self::is_owner( $resolved['owner'] ?? array() ) || empty( $resolved['link_page_id'] ) || empty( $resolved['owner_reference'] ) ) {
			return false;
		}
		$owner    = ec_get_link_page_owner( (int) $resolved['link_page_id'] );
		$owner_id = ec_get_link_page_id_for_owner( (string) $resolved['owner_reference'] );
		return ! is_wp_error( $owner ) && ! is_wp_error( $owner_id ) && $owner['reference'] === $resolved['owner_reference'] && (int) $owner_id === (int) $resolved['link_page_id'];
	}

	/**
	 * Match only canonical owners of this definition's shape.
	 *
	 * @param array $owner Parsed owner.
	 */
	private static function is_owner( array $owner ): bool {
		return static::OWNER_KIND === ( $owner['kind'] ?? '' ) && static::owner_blog_id() === (int) ( $owner['blog_id'] ?? 0 ) && static::KIND === ( $owner['subtype'] ?? '' ) && (int) ( $owner['object_id'] ?? 0 ) > 0;
	}

	/** Snapshot source key naming the owner object type. */
	protected static function source_type_key(): string {
		return 'term' === static::OWNER_KIND ? 'taxonomy' : 'post_type';
	}

	/** Snapshot and audit key holding the owner object ID. */
	protected static function source_id_key(): string {
		return static::KIND . '_' . static::OWNER_KIND . '_id';
	}

	/**
	 * Build a kind-prefixed error.
	 *
	 * @param string $code    Code suffix after `{kind}_link_page_`.
	 * @param string $message Translated message.
	 * @param array  $data    Optional error data.
	 */
	protected static function error( string $code, string $message, array $data = array() ): \WP_Error {
		return new \WP_Error( static::KIND . '_link_page_' . $code, $message, $data ? $data : null );
	}

	/** Return a stable non-enumerating denial. */
	protected static function forbidden(): \WP_Error {
		return static::error( 'forbidden', __( 'You are not authorized to manage this Link Page.', 'extrachill-link-pages' ), array( 'status' => 403 ) );
	}

	/** Report a missing page for this owner. */
	private static function not_found(): \WP_Error {
		return static::error( 'not_found', __( 'No Link Page exists for this owner.', 'extrachill-link-pages' ), array( 'status' => 404 ) );
	}

	/**
	 * Report failed rollback without leaking persistence details.
	 *
	 * @param \WP_Error $cause     Original failure.
	 * @param string    $operation save, provision, refresh, or revocation.
	 */
	protected static function compensation_failed( \WP_Error $cause, string $operation ): \WP_Error {
		return static::error( $operation . '_compensation_failed', __( 'The failed Link Page mutation could not be compensated.', 'extrachill-link-pages' ), array( 'cause' => $cause->get_error_code() ) );
	}
}
