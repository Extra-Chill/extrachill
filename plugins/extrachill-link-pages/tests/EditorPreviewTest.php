<?php
/**
 * Draft editor render tests.
 *
 * @package ExtraChillLinkPages
 */

use PHPUnit\Framework\TestCase;

/** Verify that editor drafts are authorized, read-only public renders. */
final class EditorPreviewTest extends TestCase {
	protected function setUp(): void {
		ec_test_reset();
		$GLOBALS['ec_test']['blogs'][4]['posts'][40] = (object) array(
			'ID'          => 40,
			'post_type'   => 'ec_link_page',
			'post_status' => 'publish',
			'post_title'  => 'Public title',
			'post_name'   => 'test-page',
		);
		$GLOBALS['ec_test']['blogs'][4]['posts'][20] = (object) array(
			'ID'          => 20,
			'post_type'   => 'profile',
			'post_status' => 'publish',
		);
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		ec_register_link_page_operation_provider(
			'test',
			static function () {
				return array(
					'authorize' => static function ( $target, $operation ) {
						return 40 === $target['link_page_id'] && 'save' === $operation && ! empty( $GLOBALS['ec_test']['preview_allowed'] );
					},
					'read'      => '__return_true',
					'save'      => static function () {
						throw new RuntimeException( 'Preview must not invoke save.' );
					},
				);
			}
		);
		ec_register_link_page_public_projection_provider(
			'test',
			static function () {
				return array(
					'display_title'   => 'Owner title',
					'profile_img_url' => 'https://media.example/owner.jpg',
					'bio'             => 'Owner fallback bio',
					'components'      => array(
						'before_header' => array(
							static function () {
								return '<div>Owner component</div>';
							},
						),
					),
				);
			}
		);
		add_filter(
			'ec_link_page_subscribe_url',
			static function () {
				return 'https://example.test/subscribe';
			}
		);
	}

	public function test_requires_save_authorization(): void {
		$result = ec_render_link_page_editor_draft(
			array(
				'link_page_id' => 40,
				'draft'        => array(),
				'dirty_areas'  => array(),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_unsaved_draft_matches_public_body_without_writing(): void {
		$GLOBALS['ec_test']['preview_allowed'] = true;
		$links                                 = array(
			array(
				'id'            => 'temp-section-1',
				'section_title' => 'Listen',
				'links'         => array(
					array(
						'id'        => 'temp-link-1',
						'link_text' => 'New song',
						'link_url'  => 'https://example.test/song',
						'featured'  => true,
					),
				),
			),
		);
		$styles                                = array(
			'--link-page-button-finish'     => 'gloss',
			'--link-page-title-font-family' => 'Inter',
		);
		$writes                                = $GLOBALS['ec_test']['meta_write_calls'];
		$preview                               = ec_render_link_page_editor_draft(
			array(
				'link_page_id' => 40,
				'draft'        => array(
					'page' => array(
						'bio'      => 'New bio',
						'links'    => $links,
						'styles'   => $styles,
						'settings' => array( 'subscribe_display_mode' => 'inline_form' ),
					),
				),
				'dirty_areas'  => array( 'bio', 'links', 'styles', 'settings' ),
			)
		);
		$this->assertIsArray( $preview, is_wp_error( $preview ) ? $preview->get_error_message() : '' );
		$this->assertSame( $writes, $GLOBALS['ec_test']['meta_write_calls'] );
		$this->assertSame( '', ec_read_link_page_persistence( 40 )['bio'] );
		$this->assertStringContainsString( 'New bio', $preview['html'] );
		$this->assertStringContainsString( 'Public title', $preview['html'] );
		$this->assertStringNotContainsString( 'Owner title', $preview['html'] );
		$this->assertStringNotContainsString( 'owner.jpg', $preview['html'] );
		$this->assertStringNotContainsString( 'Owner fallback bio', $preview['html'] );
		$this->assertStringContainsString( 'Owner component', $preview['html'] );
		$this->assertStringContainsString( 'is-featured', $preview['html'] );
		$this->assertStringContainsString( 'extrch-subscribe-form', $preview['html'] );
		$this->assertStringContainsString( 'extrch-links.css', $preview['html'] );
		$this->assertStringContainsString( '/plugins/extrachill-link-pages/build/components.css', $preview['html'] );
		$this->assertStringContainsString( 'family=Inter', $preview['html'] );
		$this->assertStringNotContainsString( '<script', $preview['html'] );

		$this->assertIsArray(
			ec_save_link_page_persistence(
				40,
				array(
					'bio'      => 'New bio',
					'links'    => $links,
					'css_vars' => $styles,
				)
			)
		);
		update_post_meta( 40, '_link_page_subscribe_display_mode', 'inline_form' );
		$GLOBALS['wp_query'] = (object) array( 'queried_object' => get_post( 40 ) );
		ob_start();
		require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/single-link-page.php';
		$public = ob_get_clean();
		$this->assertStringContainsString( '<body', $public );
		$this->assertStringContainsString( 'id="extrch-share-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-share-modal-title" hidden', $public );
		$this->assertSame( strstr( $public, '<body' ), strstr( $preview['html'], '<body' ) );

		// The public shell skips wp_footer(), so it loads the share and
		// subscribe store and prints script modules (import map, the theme's
		// extrachill/ui pieces, @wordpress/interactivity, state) itself.
		$this->assertContains( 'extrachill-link-pages/store', $GLOBALS['ec_test']['enqueued_script_modules'] );
		$module = $GLOBALS['ec_test']['registered_script_modules']['extrachill-link-pages/store'];
		$this->assertStringEndsWith( 'assets/js/link-page-store.js', $module['src'] );
		// Tab navigation imports core's router on first use only.
		$this->assertSame(
			array(
				array( 'id' => '@wordpress/interactivity' ),
				array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				),
			),
			$module['deps']
		);
		$this->assertSame( 'Copied!', $GLOBALS['ec_test']['interactivity_state']['extrachill-link-pages']['copiedLabel'] );
		$this->assertSame(
			array( 'print_import_map', 'print_script_module_preloads', 'print_enqueued_script_modules', 'print_script_module_data' ),
			$GLOBALS['ec_test']['script_module_printers']
		);
	}
}
