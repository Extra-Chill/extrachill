<?php
/**
 * The extrachill_ui_modal() dialog, its trigger attributes and the `extrachill/ui/modal` piece.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class ModalTest extends WP_UnitTestCase {

	use RenderedUi;

	public function set_up(): void {
		parent::set_up();
		$this->empty_module_queue();
	}

	private function subscribe_modal(): string {
		return extrachill_ui_modal(
			array(
				'id'                 => 'extrch-subscribe-modal',
				'title'              => 'Subscribe to "The Band" & friends',
				'describedby'        => 'extrch-subscribe-modal-description',
				'content'            => '<form data-wp-on--submit="extrachill-link-pages::actions.submitSubscribe"><input type="email" data-ec-test></form><p data-wp-text="state.untouched">Kept</p>',
				'close_label'        => 'Close subscribe dialog',
				'initial_focus'      => 'input[type="email"]',
				'content_attributes' => array(
					'data-bg-type' => 'color',
					'onclick'      => 'alert(1)',
					'class'        => 'nope',
				),
			)
		);
	}

	private function composer_modal(): string {
		return extrachill_ui_modal(
			array(
				'id'            => 'new-topic-modal',
				'header'        => '<div class="ec-action-row"><h2 id="custom-title" data-wp-text="plugin::state.title"></h2></div>',
				'labelledby'    => 'custom-title',
				'auto_open'     => true,
				'escape_unless' => '.blocks-everywhere-editor-is-fullscreen',
				'class'         => 'is-composer',
			)
		);
	}

	public function test_rendering_enqueues_only_the_modal_piece(): void {
		$this->subscribe_modal();

		$this->assertSame( array( 'extrachill/ui/modal' ), wp_script_modules()->get_queue() );
		$this->assertSame( 'extrachill/ui/modal', extrachill_ui_enqueue_piece( 'modal' ) );
		$this->assert_theme_module( 'extrachill/ui/modal', '/assets/js/ui/modal.js' );
	}

	public function test_rendering_seeds_the_dialog_closed(): void {
		$this->subscribe_modal();
		$state = wp_interactivity_state( 'extrachill/ui' );

		$this->assertInstanceOf( Closure::class, $state['isModalOpen'] );
		$this->assertSame( array( 'open' => false ), $state['modals']['extrch-subscribe-modal'] );
	}

	public function test_root_is_a_labelled_dialog_hidden_on_first_paint(): void {
		$html = $this->subscribe_modal();
		$root = $this->tag( $html, 'role="dialog"' );

		$this->assertStringStartsWith( '<div id="extrch-subscribe-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-subscribe-modal-title" aria-describedby="extrch-subscribe-modal-description" hidden ', $html );
		$this->assert_contains_all(
			array(
				'data-wp-interactive="extrachill/ui"',
				'data-wp-bind--hidden="!state.isModalOpen"',
				'data-wp-init="callbacks.initModal"',
				'data-wp-watch="callbacks.syncModalFocus"',
				'data-wp-on-document--keydown="actions.handleModalKeydown"',
				"data-wp-context='{\"modalId\":\"extrch-subscribe-modal\",\"focusSelector\":\"input[type=\\u0022email\\u0022]\"}'",
			),
			$root
		);
	}

	public function test_structure_close_controls_and_escaping(): void {
		$this->assert_contains_all(
			array(
				'<div class="ec-modal__backdrop" aria-hidden="true" data-wp-on--click="actions.closeModal"></div>',
				// Event handlers and class are dropped.
				'<div class="ec-modal__content" data-bg-type="color">',
				'<h2 id="extrch-subscribe-modal-title">Subscribe to &quot;The Band&quot; &amp; friends</h2>',
				'<button type="button" data-modal-close aria-label="Close subscribe dialog" data-wp-on--click="actions.closeModal">&times;</button>',
				'<div class="ec-modal__body"><form data-wp-on--submit="extrachill-link-pages::actions.submitSubscribe">',
			),
			$this->subscribe_modal()
		);
	}

	public function test_caller_html_is_kept_out_of_directive_processing(): void {
		$body = '<p data-wp-text="state.untouched">Kept</p>';
		$html = $this->subscribe_modal();

		// Core would empty this element if it processed it.
		$this->assertStringNotContainsString( 'Kept', $this->process_in_context( array(), $body ) );
		$this->assertStringContainsString( $body, $html );
		$this->assertStringContainsString( 'data-ec-test', $html );
		$this->assertStringNotContainsString( '<!--extrachill-ui-modal-', $html );
	}

	public function test_custom_header_auto_open_and_escape_guard(): void {
		$html = $this->composer_modal();
		$root = $this->tag( $html, 'role="dialog"' );

		$this->assert_contains_all(
			array(
				'class="ec-modal is-composer"',
				'aria-labelledby="custom-title"',
				'"autoOpen":true',
				'"escapeUnless":".blocks-everywhere-editor-is-fullscreen"',
				// The client opens auto-open dialogs on hydration.
				' hidden ',
			),
			$root
		);
		$this->assertStringNotContainsString( 'aria-describedby', $root );
		$this->assertStringNotContainsString( 'focusSelector', $root );
		$this->assertStringContainsString( '<div class="ec-modal__header"><div class="ec-action-row"><h2 id="custom-title" data-wp-text="plugin::state.title"></h2></div><button type="button" data-modal-close aria-label="Close dialog"', $html );
	}

	public function test_a_dialog_without_an_id_renders_nothing(): void {
		$this->assertSame( '', extrachill_ui_modal( array( 'title' => 'No id' ) ) );
	}

	public function test_trigger_attributes(): void {
		$trigger = extrachill_ui_modal_trigger_attributes(
			'extrch-share-modal',
			array(
				'url'   => 'https://extrachill.link/band',
				'title' => 'The "Band"',
			)
		);

		$this->assert_contains_all(
			array(
				'data-wp-interactive="extrachill/ui"',
				'data-wp-on--click="actions.openModal"',
				'aria-haspopup="dialog" aria-controls="extrch-share-modal"',
				'"modalId":"extrch-share-modal","modalPayload":{"url":"https:\/\/extrachill.link\/band","title":"The \u0022Band\u0022"}',
			),
			$trigger
		);
		$this->assertStringNotContainsString( 'modalPayload', extrachill_ui_modal_trigger_attributes( 'new-topic-modal' ) );
		$this->assertSame( '', extrachill_ui_modal_trigger_attributes( '' ) );
	}

	public function test_derived_state_follows_the_seeded_modals(): void {
		extrachill_ui_modal( array( 'id' => 'derived-state-modal' ) );
		$element = '<p data-wp-bind--data-open="state.isModalOpen"></p>';
		$context = array( 'modalId' => 'derived-state-modal' );

		$this->assertStringContainsString( ' data-open="false"', $this->process_in_context( $context, $element ) );

		wp_interactivity_state( 'extrachill/ui', array( 'modals' => array( 'derived-state-modal' => array( 'open' => true ) ) ) );
		$this->assertStringContainsString( ' data-open="true"', $this->process_in_context( $context, $element ) );
		$this->assertStringContainsString( ' data-open="false"', $this->process_in_context( array(), $element ), 'Elements without a modal id are never open.' );
	}

	public function test_every_class_is_published_by_the_shared_styles(): void {
		$this->assert_classes_styled( $this->classes( extrachill_ui_modal( array( 'id' => 'styles-check' ) ) ), '/assets/css/components.css' );
	}
}
