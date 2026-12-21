<?php
/**
 * The RSVP pass and door-list templates must use classes that actually
 * render.
 *
 * Same failure mode Test_OAuth_Template_Design_System (extrachill-users)
 * and Test_Attendance_Button_Design_System guard against: these templates
 * render inside the theme chrome and ship no CSS of their own. A class
 * that invents itself renders unstyled, and unstyled HTML is still valid
 * HTML, so nothing in the pipeline notices unless a test asserts the
 * vocabulary at the source.
 *
 * The allowed vocabulary is the union of:
 *   1. Theme classes, pinned from themes/extrachill/style.css (verified by
 *      grep at the time this test was written — .card does NOT exist on
 *      this theme; the real generic container class is .ec-surface-card).
 *   2. An explicit, commented list of classes that intentionally carry no
 *      CSS rule (JS/test hooks, state containers).
 *
 * @package ExtraChillEvents
 */

class RsvpPassDesignSystemTest extends WP_UnitTestCase {

	/**
	 * Templates that render inside the theme and own no CSS.
	 *
	 * @var string[]
	 */
	private const TEMPLATES = array(
		'templates/rsvp-pass.php',
		'templates/rsvp-pass-card.php',
		'templates/guest-list-management.php',
		'inc/templates/rsvp-verify.php',
		'inc/templates/guest-list.php',
		'templates/guest-list-door.php',
		'templates/guest-list-setup.php',
		'templates/ticket-setup.php',
		'inc/templates/guest-list-invite.php',
		'templates/owner-guest-list.php',
		'templates/show-ticket-report.php',
		'templates/door-list-print.php',
	);

	/**
	 * Classes the extrachill theme defines that these templates may use.
	 * Pinned from themes/extrachill/style.css.
	 *
	 * @var string[]
	 */
	private const THEME_CLASSES = array(
		'ec-surface-card',
		'ec-card-vertical-padding',
		'ec-card-padding',
		'ec-narrow-column',
		'ec-form-stack',
		'ec-fields-success',
		'ec-button-row',
		'content-column',
		'breadcrumbs',
		'extrachill-content',
		'notice',
		'notice-info',
		'notice-success',
		'notice-error',
		'button-1',
		'button-2',
		'button-primary',
		'button-secondary',
		'button-tertiary',
		'button-danger',
		'button-success',
		'button-small',
		'button-medium',
		'button-large',
	);

	/**
	 * Events calendar item classes, styled by the data-machine-events calendar
	 * stylesheet (wp-block-data-machine-events-calendar), which
	 * extrachill_events_render_pass_card() enqueues. The pass card reuses the
	 * calendar's markup so it looks like a calendar item (extrachill#1127).
	 *
	 * @var string[]
	 */
	private const CALENDAR_CLASSES = array(
		'data-machine-event-item',
		'data-machine-event-link',
		'data-machine-event-title',
		'data-machine-event-meta',
		'data-machine-event-time',
	);

	/**
	 * Classes styled by this plugin's single-event composition stylesheet
	 * (assets/css/single-event.css), which owns the layout of the event action
	 * row and the door list. Each must have a real rule there.
	 */
	private const COMPOSITION_CLASSES = array(
		'ec-rsvp-pass'                  => 'pass card: full-width centered line in the action row',
		'ec-rsvp-pass__perk'            => 'emphasized perk line',
		'ec-rsvp-pass__label'           => 'muted small label',
		'ec-rsvp-pass__code'            => 'monospace pass code',
		'ec-rsvp-pass__qr'              => 'centered QR block',
		'ec-rsvp-pass__art'             => 'per-event pass artwork, phone-width block (extrachill#500)',
		'ec-rsvp-pass__card'            => 'calendar-style event card when there is no art: resets the calendar grid-cell size (extrachill#1127)',
		'ec-guest-list-management__art' => 'pass image preview in the host panel (extrachill#1118)',
		'ec-rsvp-perk-teaser'           => 'teaser line for people without a pass',
		'ec-rsvp-guest'                 => 'guest email form: full-width centered line under the teaser',
		'ec-rsvp-guest__note'           => 'muted small note under the guest form',
		'ec-door-list'                  => 'door list card spacing',
		'ec-door-list__heading'         => 'heading margin reset',
		'ec-door-list__note'            => 'muted small note',
		'ec-door-list__rows'            => 'bullet-free list',
		'ec-door-list__row'             => 'name/action row',
		'ec-door-list__status'          => 'muted status; the small second line of a row (extrachill#2221)',
		'ec-door-list__name'            => 'name owns the first line of a row (extrachill#2221)',
		'ec-door-list__actions'         => 'compact Check in and More, right of the second line (extrachill#2221)',
		'ec-door-list__menu'            => 'small More menu holding Remove (extrachill#2221)',
		'ec-door-list__rest'            => 'Name the rest takes its own line under the row',
		'ec-door-list__back'            => 'compact Back to event above the door header (extrachill#2231)',
		'ec-door-header'                => 'sticky door header: name, time, headcount, Find a name (extrachill#2231)',
		'ec-door-header__title'         => 'show name sized for a phone header',
		'ec-door-header__meta'          => 'small time and guest list status line',
		'ec-door-header__status'        => 'guest list on/off as small status text, not a button',
		'ec-door-header__count'         => '"N of M in" headcount with the Setup link',
		'ec-door-header__search'        => 'Find a name box, filling its row beside the Scan button (extrachill#2409)',
		'ec-door-header__find'          => 'one row: Find a name and the Scan button; the open scan panel wraps below (extrachill#2409)',
		'ec-door-scan'                  => 'Scan a ticket form, display: contents so its button joins the Find a name row (extrachill#2409)',
		'ec-door-scan__toggle'          => 'compact Scan button beside Find a name, 44px tap target (extrachill#2409)',
		'ec-door-scan__panel'           => 'open scan panel: camera, Ticket code, Check in ticket; full width under the row (extrachill#2409)',
		'ec-door-section'               => 'one named door section (guest list, list, tickets, vendor)',
		'ec-door-section__heading'      => 'section name and its "X of Y in" on one line',
		'ec-door-section__count'        => 'muted per-section headcount',
		'ec-guest-list-setup'           => 'setup screen collapsibles spacing (extrachill#2231)',
		'ec-door-camera'                => 'inline camera block in the Scan a ticket form (extrachill#2360)',
		'ec-door-camera__video'         => 'full-width rear camera preview (extrachill#2360)',
		'ec-door-camera__start'         => 'full-width Scan with camera tap target inside the open scan panel (extrachill#2360)',
		'ec-door-camera__stop'          => 'full-width Stop camera tap target (extrachill#2360)',
		'ec-door-camera__result'        => 'scan result notice, large and above the video while the camera is on (extrachill#2370)',
	);

	/**
	 * Classes these templates render with no CSS rule anywhere, on purpose.
	 * Each entry is a deliberate, reviewed decision.
	 *
	 * @var array<string, string>
	 */
	private const CSS_FREE_CLASSES = array(
		// Container hook; visual treatment comes entirely from ec-surface-card.
		'ec-door-list__perk'       => 'plain text; inherits theme typography',
		'ec-door-list__redeem'     => 'styled via button-success button-medium; hook for JS only',
		'ec-door-list__checked-in' => 'styled via button-success (disabled); checked-in state hook (extrachill#1246)',
		'ec-door-list__check'      => 'check mark before a checked-in name; self-sized inline SVG, no emoji',
		'ec-door-list__check-icon' => 'inline SVG sized by width/height attributes; colored via inline --success-color',
		'ec-door-section__name'    => 'plain section name; inherits the summary typography',
		'ec-guest-list-door'       => 'host door view hook on /guest-list; surface from ec-surface-card, rows from ec-door-list (extrachill#1246)',
		'ec-rsvp-verify-page'      => 'page-level hook only; layout comes from extrachill-content',
		'ec-rsvp-verify'           => 'JS/test hook; surface styling from ec-surface-card',
		'ec-rsvp-verify__heading'  => 'plain heading; inherits theme typography',
		'ec-rsvp-verify__result'   => 'JS/test hook; data-* attribute carrier for the redeem script',
		'ec-rsvp-verify__event'    => 'plain text; inherits theme typography',
		'ec-rsvp-verify__name'     => 'plain text; inherits theme typography',
		'ec-rsvp-verify__perk'     => 'plain text; inherits theme typography',
		'ec-rsvp-verify__status'   => 'JS write target; plain text',
		'ec-rsvp-verify__redeem'   => 'styled via button-secondary button-large; hook for JS only',
		'ec-rsvp-guest__status'    => 'JS write target; styled via notice + notice-success|notice-error set by JS',
		'ec-door-list__count'      => 'plain text guest list count; inherits theme typography',
		'ec-rsvp-verify__count'    => 'plain text guest list count; inherits theme typography',
		'ec-guest-list-page'       => 'page-level hook only; layout comes from extrachill-content',
		'ec-guest-list'            => 'JS hook and data-event-id carrier; surface styling from ec-surface-card',
		'ec-guest-list__heading'   => 'plain heading; inherits theme typography',
		'ec-guest-list__event'     => 'plain text event link; inherits theme typography',
		'ec-guest-list__name'      => 'JS write target for the guest name; emphasis from ec-rsvp-pass__perk',
	);

	/**
	 * Every class attribute value used in a template's markup.
	 *
	 * @param string $relative Path relative to the plugin root.
	 * @return string[] Distinct class names used.
	 */
	private function classes_in( string $relative ): array {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . $relative ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.

		// Strip the docblock: it deliberately names the wrong class (.card)
		// as a warning, and must not count as usage.
		$source = (string) preg_replace( '#^<\?php\s*/\*\*.*?\*/#s', '', $source );

		preg_match_all( '/class="([^"]+)"/', $source, $matches );

		$classes = array();
		foreach ( $matches[1] as $attr ) {
			foreach ( preg_split( '/\s+/', trim( $attr ) ) as $class ) {
				if ( '' !== $class && false === strpos( $class, '<?php' ) ) {
					$classes[] = $class;
				}
			}
		}

		return array_values( array_unique( $classes ) );
	}

	/**
	 * @dataProvider templates
	 */
	public function test_template_uses_only_classes_that_actually_render( string $template ): void {
		$allowed  = array_merge( self::THEME_CLASSES, self::CALENDAR_CLASSES, array_keys( self::CSS_FREE_CLASSES ), array_keys( self::COMPOSITION_CLASSES ) );
		$unstyled = array_diff( $this->classes_in( $template ), $allowed );

		$this->assertSame(
			array(),
			array_values( $unstyled ),
			"{$template} uses classes with no CSS rule in the theme or the pinned CSS-free list; they will render unstyled: " . implode( ', ', $unstyled )
		);
	}

	/**
	 * The specific mistake that keeps recurring: inventing .card / .btn.
	 *
	 * @dataProvider templates
	 */
	public function test_template_does_not_use_invented_classes( string $template ): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		$source = (string) preg_replace( '#^<\?php\s*/\*\*.*?\*/#s', '', $source );

		$this->assertDoesNotMatchRegularExpression(
			'/class="[^"]*(?<![\w-])(card|btn|btn--[a-z]+|notice--[a-z]+)(?![\w-])/',
			$source,
			"{$template} uses .card / .btn / .btn--* / .notice--*, none of which exist in the extrachill theme"
		);
	}

	/**
	 * A visible action button must carry a real theme button class.
	 *
	 * @dataProvider templates
	 */
	public function test_every_button_is_styled( string $template ): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.

		preg_match_all( '/<button\b[^>]*?>/s', $source, $buttons );

		$this->assertIsArray( $buttons[0], "{$template}: button scan ran" );

		foreach ( $buttons[0] as $button ) {
			$this->assertMatchesRegularExpression(
				'/class="[^"]*\bbutton-(1|2|3|primary|secondary|tertiary|danger|success)\b/',
				$button,
				"{$template}: a button has no theme button class: {$button}"
			);
		}
	}

	/**
	 * Every composition-styled class has a rule in single-event.css, so moving
	 * a class into that list without writing its CSS fails here.
	 */
	public function test_composition_classes_have_rules(): void {
		$css = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/css/single-event.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level stylesheet read; local plugin file.

		foreach ( array_keys( self::COMPOSITION_CLASSES ) as $class ) {
			$this->assertMatchesRegularExpression(
				'/\\.' . preg_quote( $class, '/' ) . '(?![a-z0-9_-])[^{]*\\{/',
				$css,
				"single-event.css has no rule for .{$class}"
			);
		}
	}

	/**
	 * The pinned theme button and notice classes really exist in the theme
	 * stylesheet, so adding one here without its CSS fails
	 * (button-success landed with extrachill#1246).
	 */
	public function test_theme_classes_exist_in_theme_stylesheet(): void {
		$theme_css = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR, 2 ) . '/themes/extrachill/style.css';
		if ( ! is_readable( $theme_css ) ) {
			$this->markTestSkipped( 'Theme stylesheet not available in this checkout.' );
		}
		$css = (string) file_get_contents( $theme_css ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level stylesheet read; local theme file.

		foreach ( array( 'button-1', 'button-2', 'button-primary', 'button-secondary', 'button-tertiary', 'button-danger', 'button-success', 'button-small', 'button-medium', 'button-large' ) as $class ) {
			$this->assertMatchesRegularExpression( '/\\.' . preg_quote( $class, '/' ) . '(?![a-z0-9_-])[^{]*\\{/', $css, "theme style.css has no rule for .{$class}" );
		}
	}

	public function test_door_views_mark_checked_in_names(): void {
		foreach ( array( 'templates/guest-list-door.php' ) as $template ) {
			$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
			$this->assertStringContainsString( 'ec-door-list__check-icon', $source, "{$template} shows a check mark for checked-in names" );
			$this->assertDoesNotMatchRegularExpression( '/[\\x{1F300}-\\x{1FAFF}\\x{2600}-\\x{27BF}]/u', $source, "{$template} renders no emoji" );
			$this->assertStringContainsString( 'button-success', $source, "{$template} uses the green button" );
			$this->assertStringContainsString( 'ec-door-list__checked-in', $source, "{$template} renders a Checked in state" );
			$this->assertStringContainsString( 'ec-door-list__redeem', $source, "{$template} wires Check in to the redeem script" );
		}
		$door = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		$this->assertStringContainsString( 'button-success button-medium ec-door-list__redeem', $door, 'Compact Check in buttons at phone width (extrachill#2221).' );
		$this->assertStringContainsString( '<details class="ec-door-list__menu">', $door, 'Remove sits in a small row menu, less prominent than Check in.' );
		$this->assertStringNotContainsString( 'ec-host-tools', $door, 'No separate Host tools disclosure.' );
		$this->assertStringNotContainsString( 'WholyTickets', $door );
		$this->assertStringContainsString( 'ec-fields-success', $door, 'Entry fields carry the green outline.' );
		$this->assertStringContainsString( 'placeholder="<?php esc_attr_e( \'Find a name\', \'extrachill-events\' ); ?>"', $door );
		$this->assertStringContainsString( 'data-door-setup-link', $door, 'One Setup link (only when $setup_url is set).' );
		$this->assertStringContainsString( "if ( '' !== \$setup_url ) :", $door );
		$this->assertStringNotContainsString( 'button-danger button-medium', $door, 'Back to event is navigation, not a red button (extrachill#2231).' );
		$this->assertSame( 1, substr_count( $door, 'button-danger' ), 'Red is only for Remove.' );
		$this->assertMatchesRegularExpression( '#<button type="submit" class="button-danger button-small"><\?php esc_html_e\( \'Remove\'#', $door );
		$this->assertStringContainsString( 'Back to event', $door );
	}

	/**
	 * The scan result stays in view while the camera is open (extrachill#2370):
	 * the one live region per outcome renders before the video, the form
	 * flags camera mode, and the video height is capped.
	 */
	public function test_scan_result_renders_above_the_camera_video(): void {
		$door = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		$door = (string) preg_replace( '#^<\?php\s*/\*\*.*?\*/#s', '', $door );

		$this->assertStringContainsString( 'data-wp-class--ec-door-camera--on="context.cameraOn"', $door );
		$success = strpos( $door, '<p class="notice notice-success ec-door-camera__result" role="status"' );
		$error   = strpos( $door, '<p class="notice notice-error ec-door-camera__result" role="alert"' );
		$camera  = strpos( $door, '<div class="ec-door-camera"' );
		$video   = strpos( $door, '<video class="ec-door-camera__video"' );
		$this->assertNotFalse( $success );
		$this->assertNotFalse( $error );
		$this->assertNotFalse( $camera );
		$this->assertLessThan( $camera, $success, 'Checked in shows above the camera.' );
		$this->assertLessThan( $camera, $error, 'Not on this list shows above the camera.' );
		$this->assertLessThan( $video, $camera );
		$this->assertSame( 2, substr_count( $door, 'data-wp-text="context.scanMessage"' ), 'One success and one error region: announced once.' );

		$css = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/css/single-event.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level stylesheet read; local plugin file.
		$this->assertMatchesRegularExpression( '/\.ec-door-camera--on \.ec-door-camera__result\s*\{[^}]*font-size/', $css );
		$this->assertMatchesRegularExpression( '/\.ec-door-camera__video\s*\{[^}]*max-height:\s*40vh[^}]*object-fit:\s*cover/', $css );
	}

	/**
	 * Scanning collapses into one Scan button beside Find a name
	 * (extrachill#2409): closed, nothing scan-related sits between the
	 * search box and the rows, so a search's answer stays above the fold.
	 */
	public function test_scan_collapses_into_one_button_beside_find_a_name(): void {
		$door = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		$door = (string) preg_replace( '#^<\?php\s*/\*\*.*?\*/#s', '', $door );

		$find   = strpos( $door, '<div class="ec-door-header__find">' );
		$search = strpos( $door, '<input type="search" class="ec-door-header__search"' );
		$toggle = strpos( $door, 'data-door-scan-toggle' );
		$panel  = strpos( $door, '<div id="ec-door-scan-panel" class="ec-form-stack ec-door-scan__panel" hidden data-door-scan-panel data-wp-bind--hidden="!context.scanOpen">' );
		$header = strpos( $door, '</header>' );
		$this->assertNotFalse( $find );
		$this->assertNotFalse( $toggle );
		$this->assertNotFalse( $panel, 'The scan panel renders closed.' );
		$this->assertLessThan( $search, $find );
		$this->assertLessThan( $toggle, $search, 'Scan sits right after Find a name, on its row.' );
		$this->assertLessThan( $header, $toggle, 'Scan is in the header.' );
		$this->assertSame( 1, substr_count( $door, 'data-door-scan-toggle' ), 'One Scan button.' );
		$this->assertMatchesRegularExpression( '#<button type="button" class="button-primary button-small ec-door-scan__toggle" aria-expanded="false" aria-controls="ec-door-scan-panel" data-door-scan-toggle data-wp-bind--aria-expanded="context.scanOpen" data-wp-on--click="actions.toggleDoorScan"><span data-wp-bind--hidden="context.scanOpen"><\?php esc_html_e\( \'Scan\'#', $door );

		// Everything scan-related lives inside the closed panel.
		foreach ( array( 'name="scan_code"', "'Check in ticket'", 'data-door-camera-start', 'data-door-camera-stop', '<video', 'data-door-scan-result', 'data-door-camera-error' ) as $inside ) {
			$at = strpos( $door, $inside );
			$this->assertNotFalse( $at, $inside );
			$this->assertGreaterThan( $panel, $at, "{$inside} sits in the scan panel." );
			$this->assertLessThan( $header, $at, "{$inside} sits in the header, above the rows." );
		}
		$this->assertStringNotContainsString( 'CSV', $door );

		$css = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/css/single-event.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level stylesheet read; local plugin file.
		$this->assertMatchesRegularExpression( '/\.ec-door-scan\s*\{[^}]*display:\s*contents/', $css );
		$this->assertMatchesRegularExpression( '/\.ec-door-scan__panel\[hidden\]\s*\{[^}]*display:\s*none/', $css, 'The theme form stack must not reopen a closed panel.' );
	}

	/**
	 * The door view renders no setup forms (extrachill#2231): no ticket,
	 * price, discount, import or team inputs, no setup sections.
	 */
	public function test_door_view_renders_no_setup_forms(): void {
		$door = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		$door = (string) preg_replace( '#^<\?php\s*/\*\*.*?\*/#s', '', $door );
		foreach ( array( 'ticket_price', 'ticket_types', 'ticket_codes', 'discount', 'name="names"', 'names_file', 'names_image', 'ec_guest_list_bulk_add', 'ec_eventbrite_import', 'ec_team_member', 'ec_guest_list_toggle', 'ec_guest_list_settings', 'type="file"', '<textarea', 'ec-import-list', 'ec-manage-staffing', 'ec-team', 'show-ticket-report' ) as $setup_only ) {
			$this->assertStringNotContainsString( $setup_only, $door, "The door view has no {$setup_only}." );
		}

		$setup = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-setup.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		foreach ( array( 'import-list', 'team', 'bands', 'guest-list-settings', 'share-link', 'owners-list' ) as $section ) {
			$this->assertStringContainsString( '<details id="ec-' . $section . '"', $setup, "Setup has its own {$section} collapsible." );
		}
		$this->assertStringContainsString( 'name="names_file"', $setup, 'One Add a file input.' );
		$this->assertStringNotContainsString( 'names_image', $setup );
		$this->assertStringContainsString( 'ec_guest_list_bulk_add', $setup );
		$this->assertStringContainsString( '<details id="ec-eventbrite-options"', $setup, 'Eventbrite sits behind one line.' );
		$this->assertStringContainsString( 'ec-fields-success', $setup );
	}

	/**
	 * Ticket pricing, types and discount codes render on neither guest list
	 * screen (extrachill#2231); they have their own ticket setup page.
	 */
	public function test_ticket_fields_render_on_neither_guest_list_screen(): void {
		$management = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-management.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		$tickets    = strpos( $management, "<?php if ( \$settings && 'tickets' === \$part ) : ?>" );
		$this->assertNotFalse( $tickets, 'Ticket fields are their own part of the panel.' );
		foreach ( array( 'templates/guest-list-door.php', 'templates/guest-list-setup.php' ) as $template ) {
			$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
			$this->assertStringNotContainsString( "'tickets'", $source, "{$template} never renders the tickets part." );
			$this->assertStringNotContainsString( 'ticket_price', $source );
			$this->assertStringNotContainsString( 'ticket_types', $source );
		}
		$this->assertStringContainsString( "extrachill_events_render_guest_list_management( \$event_id, true, 'tickets' )", (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/ticket-setup.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
	}

	/**
	 * Hosts never see the word "CSV" (extrachill#2185); the sales report reads
	 * in plain words and offers a printable door list.
	 */
	public function test_host_facing_copy_never_says_csv(): void {
		$source = '';
		foreach ( array( 'templates/guest-list-door.php', 'templates/guest-list-setup.php', 'templates/ticket-setup.php', 'templates/show-ticket-report.php', 'templates/door-list-print.php', 'templates/eventbrite-import.php', 'templates/guest-list-management.php' ) as $template ) {
			$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
			$source = (string) preg_replace( '#^<\?php\s*/\*\*.*?\*/#s', '', $source );
			preg_match_all( "#(?:esc_html_e|esc_html__|esc_attr_e|esc_attr__|_n|__)\(\s*'((?:[^'\\\\]|\\\\.)*)'#", $source, $strings );
			foreach ( $strings[1] as $string ) {
				$this->assertStringNotContainsString( 'CSV', $string, "{$template}: hosts never see \"CSV\"" );
			}
		}
		$report = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/show-ticket-report.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read; local plugin file.
		foreach ( array( "'Sold'", "'Checked in'", "'Money'", 'Download printable door list', 'Download spreadsheet' ) as $required ) {
			$this->assertStringContainsString( $required, $report );
		}
	}

	public function test_management_controls_cover_host_workflow(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-management.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test reads a local source fixture.
		foreach ( array( 'extrachill_events_render_perk_mode_select', 'name="password"', 'name="capacity"', 'data-copy-guest-list', 'Download share QR', "\$counts['claimed']", "\$counts['checked_in']", "\$counts['spots_left']", '#ec-guest-list-door', 'Guest / Attendee Check-In', '/rsvp-verify/' ) as $required ) {
			$this->assertStringContainsString( $required, $source );
		}
		$this->assertStringNotContainsString( 'style=', $source );
	}

	public function test_management_endpoints_use_shared_authority_and_qr_tooling(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-management.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test reads a local source fixture.
		// Render and QR check manager authority directly; saving delegates to the set-event-perk ability's permission callback.
		$this->assertSame( 2, substr_count( $source, 'extrachill_events_user_can_manage_event( get_current_user_id(), $event_id )' ) );
		$this->assertStringContainsString( "wp_get_ability( 'extrachill/set-event-perk' )", $source );
		$this->assertStringContainsString( "check_admin_referer( 'ec_guest_list_settings_' . \$event_id )", $source );
		$this->assertStringContainsString( "wp_get_ability( 'extrachill/generate-qr-code' )", $source );
		$this->assertStringContainsString( 'finally {', $source );
		$this->assertStringContainsString( "remove_filter( 'wp_ability_permission_result'", $source );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function templates(): array {
		$cases = array();
		foreach ( self::TEMPLATES as $template ) {
			$cases[ basename( $template ) ] = array( $template );
		}

		return $cases;
	}
}
