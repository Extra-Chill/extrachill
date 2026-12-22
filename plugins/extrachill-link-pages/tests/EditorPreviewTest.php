<?php
/**
 * Draft editor render tests.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

/** Verify that editor drafts are authorized, read-only public renders. */
final class EditorPreviewTest extends LinkPagesTestCase {
	/** Whether the owner's provider lets the user save. */
	private bool $may_save = false;

	public function set_up(): void {
		parent::set_up();
		$this->create_link_page( 40, array( 'post_title' => 'Public title', 'post_name' => 'test-page' ) );
		$this->create_profile();
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		ec_register_link_page_operation_provider(
			'test',
			function () {
				return array(
					'authorize' => function ( $target, $operation ) {
						return 40 === $target['link_page_id'] && 'save' === $operation && $this->may_save;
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
		$this->may_save = true;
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
		$writes                                = $this->stored_meta();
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
		$this->assertSame( $writes, $this->stored_meta() );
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
		$this->request( '/test-page/', 'extrachill.link', array( 'queried_object' => get_post( 40 ) ) );
		// The draft leaves out what network adds to the public page: analytics and script tags.
		remove_all_actions( 'ec_link_page_public_body_open' );
		$public = $this->render_page();
		$this->assertStringContainsString( '<body', $public );
		$this->assertStringContainsString( 'id="extrch-share-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-share-modal-title" hidden', $public );
		$body = preg_replace( '#(<script\b.*?</script>|<link rel="modulepreload"[^>]*>)\n#s', '', strstr( $public, '<body' ) );
		$this->assertSame( $body, strstr( $preview['html'], '<body' ) );

		// The public shell skips wp_footer(), so it loads the share and
		// subscribe store and prints script modules (import map, the theme's
		// extrachill/ui pieces, @wordpress/interactivity, state) itself.
		$this->assertMatchesRegularExpression( '#<script [^>]*src="[^"]*assets/js/link-page-store\.js[^>]*type="module"#', $public );
		$this->assertMatchesRegularExpression( '#<script [^>]*type="importmap"[^>]*>[^<]*"@wordpress/interactivity"[^<]*"@wordpress/interactivity-router"#', $public );
		// Tab navigation imports core's router on first use only.
		$this->assertStringContainsString( 'rel="modulepreload"', $public );
		$this->assertDoesNotMatchRegularExpression( '#<link rel="modulepreload"[^>]*interactivity-router#', $public );
		$this->assertMatchesRegularExpression( '#<script [^>]*id="wp-script-module-data-@wordpress/interactivity"[^>]*>[^<]*"copiedLabel":"Copied!"#', $public );
	}
}
