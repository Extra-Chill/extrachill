<?php
/**
 * Real page rendering: script modules, Interactivity state and theme chrome.
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Tests\Support;

/**
 * Gives each test its own request-scoped asset and Interactivity state, and
 * reads back what WordPress prints for a page.
 *
 * WordPress keeps this state for one request; a test process renders many.
 */
trait RenderedPageFixtures {
	/** @var array<string,mixed> Request globals to put back. */
	private array $request_globals = array();

	/** Start a page request with nothing enqueued and no Interactivity state. */
	private function start_page_request(): void {
		$this->request_globals = array();
		foreach ( array( 'wp_script_modules', 'wp_interactivity', 'wp_scripts', 'wp_styles', 'wp_rewrite', 'wp_taxonomies', 'wp_stylesheet_path', 'wp_template_path', 'ec_network_request_blog_id', '_wp_switched_stack', 'switched' ) as $name ) {
			$this->request_globals[ $name ] = $GLOBALS[ $name ] ?? null;
		}
		$modules = clone wp_script_modules();
		foreach ( $modules->get_queue() as $id ) {
			$modules->dequeue( $id );
		}
		$scripts        = clone wp_scripts();
		$scripts->queue = array();
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Request state, restored by end_page_request().
		// The request is for the current site, so the network's leaked-switch repair keeps it.
		$GLOBALS['ec_network_request_blog_id'] = get_current_blog_id();
		$GLOBALS['_wp_switched_stack']         = array();
		$GLOBALS['switched']                   = false;

		$GLOBALS['wp_script_modules'] = $modules;
		$GLOBALS['wp_scripts']        = $scripts;
		$GLOBALS['wp_styles']         = clone wp_styles();
		$GLOBALS['wp_interactivity']  = new \WP_Interactivity_API();
		$GLOBALS['wp_rewrite']        = clone $GLOBALS['wp_rewrite'];
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		foreach ( array( 'wp_script_modules', 'wp_interactivity' ) as $name ) {
			$this->move_hooks( $this->request_globals[ $name ], $GLOBALS[ $name ] );
		}
		$_GET = array();
	}

	/** Hook a request's own object where core hooked the shared one. WP_UnitTestCase restores hooks after each test. */
	private function move_hooks( ?object $from, object $to ): void {
		foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
			foreach ( $filter->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( null !== $from && is_array( $function ) && $from === $function[0] ) {
						remove_filter( $hook, $function, $priority );
						add_filter( $hook, array( $to, $function[1] ), $priority, $callback['accepted_args'] );
					}
				}
			}
		}
	}

	/** Put the request state back. */
	private function end_page_request(): void {
		foreach ( $this->request_globals as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		$this->request_globals = array();
		$_GET                  = array();
	}

	/**
	 * Print a directive next to the first print of an escaped text, so a test can
	 * see whether core's directive processor handled the markup around it.
	 *
	 * Unprocessed markup, and markup core refuses because its tags do not balance,
	 * keeps the probe empty. Text that is itself bound with `data-wp-text` loses
	 * the probe, because core prints that text again.
	 */
	private function probe_directives( string $text ): void {
		wp_interactivity_state( 'tests/probe', array( 'ran' => 'processed' ) );
		$printed = false;
		add_filter(
			'esc_html',
			static function ( $safe, $raw ) use ( $text, &$printed ) {
				if ( $printed || $text !== $raw ) {
					return $safe;
				}
				$printed = true;
				return $safe . '<b data-wp-text="tests/probe::state.ran"></b>';
			},
			10,
			2
		);
	}

	/** Assert the markup around the probed text went through core's directive processor. */
	private function assert_directives_processed( string $html ): void {
		$this->assertSame( 1, substr_count( $html, 'data-wp-text="tests/probe::state.ran"' ), 'The probed text prints.' );
		$this->assertSame( 1, substr_count( $html, 'data-wp-text="tests/probe::state.ran">processed</b>' ), 'Core processes the directives.' );
	}

	/** Render full pages in the real theme's header and footer. */
	private function use_theme_chrome(): void {
		$theme = WP_PLUGIN_DIR . '/extrachill-theme';
		foreach ( array( 'core/site-title', 'core/templates/breadcrumbs', 'components/ui', 'components/ui-title-menu', 'components/ui-header' ) as $file ) {
			require_once $theme . '/inc/' . $file . '.php';
		}
		add_filter( 'template_directory', static fn(): string => $theme );
		add_filter( 'template_directory_uri', static fn(): string => plugins_url( 'extrachill-theme' ) );
		$GLOBALS['wp_stylesheet_path'] = $theme; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by end_page_request().
		$GLOBALS['wp_template_path']   = $theme; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by end_page_request().
	}

	/** Script module IDs this request enqueued. */
	private function enqueued_modules(): array {
		return array_values( wp_script_modules()->get_queue() );
	}

	/**
	 * Script module URLs WordPress prints: the page's own by ID, and what they import.
	 *
	 * @param string|null $page A page that already ran wp_footer(), or null to print this request's modules.
	 * @return array{scripts:array<string,string>,imports:array<string,string>,preloads:string[]}
	 */
	private function printed_modules( ?string $page = null ): array {
		$page  ??= $this->capture(
			static function (): void {
				$modules = clone wp_script_modules();
				$modules->print_import_map();
				$modules->print_script_module_preloads();
				$modules->print_head_enqueued_script_modules();
				$modules->print_enqueued_script_modules();
			}
		);
		$printed = array(
			'scripts'  => array(),
			'imports'  => array(),
			'preloads' => array(),
		);
		$tags    = new \WP_HTML_Tag_Processor( $page );
		while ( $tags->next_tag() ) {
			if ( 'LINK' === $tags->get_tag() && 'modulepreload' === $tags->get_attribute( 'rel' ) ) {
				$printed['preloads'][] = $tags->get_attribute( 'href' );
			} elseif ( 'SCRIPT' === $tags->get_tag() && 'importmap' === $tags->get_attribute( 'type' ) ) {
				$printed['imports'] = json_decode( $tags->get_modifiable_text(), true )['imports'];
			} elseif ( 'SCRIPT' === $tags->get_tag() && 'module' === $tags->get_attribute( 'type' ) && is_string( $tags->get_attribute( 'src' ) ) ) {
				$printed['scripts'][ preg_replace( '/-js-module$/', '', $tags->get_attribute( 'id' ) ) ] = $tags->get_attribute( 'src' );
			}
		}
		return $printed;
	}

	/**
	 * Assert WordPress prints an events store piece that imports core's Interactivity API.
	 *
	 * @param string      $piece Piece name.
	 * @param string|null $page  A page that already ran wp_footer(), or null to print this request's modules.
	 */
	private function assert_piece_printed( string $piece, ?string $page = null ): void {
		$printed = $this->printed_modules( $page );
		$file    = 'assets/js/interactivity/' . $piece . '.js';
		$this->assertFileExists( EXTRACHILL_EVENTS_PLUGIN_DIR . $file );
		$this->assertSame(
			EXTRACHILL_EVENTS_PLUGIN_URL . $file,
			strtok( $printed['scripts'][ 'extrachill-events/' . $piece ] ?? '', '?' ),
			"The {$piece} piece prints as a script module."
		);
		$this->assertArrayHasKey( '@wordpress/interactivity', $printed['imports'], "The {$piece} piece imports core's Interactivity API." );
	}

	/** The `extrachill/events` server state. */
	private function events_state(): array {
		return wp_interactivity_state( EXTRACHILL_EVENTS_STORE );
	}

	/** The first Interactivity context in the markup. */
	private function context_of( string $html ): array {
		return $this->contexts_of( $html )[0] ?? array();
	}

	/** Every Interactivity context in the markup, in order. */
	private function contexts_of( string $html ): array {
		$contexts = array();
		$tags     = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$context = $tags->get_attribute( 'data-wp-context' );
			if ( is_string( $context ) ) {
				$contexts[] = (array) json_decode( $context, true );
			}
		}
		return $contexts;
	}

	/** Render the template a filter picks for the current request, starting from the given one. */
	private function render_page( string $hook = 'template_include', string $template = '' ): string {
		$file = apply_filters( $hook, $template );
		$this->assertFileExists( $file );
		return $this->capture(
			static function () use ( $file ): void {
				include $file;
			}
		);
	}

	/** Capture what a callback prints. */
	private function capture( callable $render ): string {
		ob_start();
		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}
}
