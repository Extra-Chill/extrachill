<?php
/**
 * Account deletion and two-step sign-in on the member settings block.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Renders the block for real accounts and checks the sources of its sections. */
class UserSettingsBlockTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
		tear_down as tear_down_community_site;
	}
	use MemberFixtures;

	private const QR_LIBRARY = 'two-factor-qr-code-generator';

	/** Sign in an ordinary member. */
	public function set_up(): void {
		$this->set_up_community_site();
		wp_set_current_user( $this->member( 'Member' ) );
	}

	/** Forget the QR library. */
	public function tear_down(): void {
		wp_dequeue_script( self::QR_LIBRARY );
		wp_deregister_script( self::QR_LIBRARY );
		$this->tear_down_community_site();
	}

	/**
	 * Read one data attribute of the rendered container.
	 *
	 * @param string $name Attribute name without the data- prefix.
	 * @return string
	 */
	private function attribute( string $name ): string {
		$html = $this->render_block_template( 'user-settings' );
		$this->assertSame( 1, preg_match( '/data-' . $name . '="([^"]*)"/', $html, $matches ), $name );
		return $matches[1];
	}

	/**
	 * Read a block source file.
	 *
	 * @param string $file File name.
	 * @return string
	 */
	private function source( string $file ): string {
		return (string) file_get_contents( EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'src/blocks/user-settings/' . $file );
	}

	/**
	 * Assert that classes are allowed, and that the theme defines the allowed ones.
	 *
	 * @param string[] $lists   Class attribute values.
	 * @param string[] $allowed Allowed classes.
	 * @return string[] Classes in use.
	 */
	private function assert_theme_classes( array $lists, array $allowed ): array {
		$used = array_unique( preg_split( '/\s+/', trim( implode( ' ', $lists ) ) ) );
		$this->assertNotEmpty( $lists );
		$this->assertSame( array(), array_diff( $used, $allowed ), 'Sections use theme classes only.' );
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/extrachill/style.css' );
		foreach ( $allowed as $class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '\b/', $css );
		}
		return $used;
	}

	/** Members may delete their account and return to the homepage afterwards. */
	public function test_members_are_offered_account_deletion(): void {
		$this->assertSame( 'allowed', $this->attribute( 'account-deletion' ) );
		$this->assertSame( esc_url( home_url( '/' ) ), $this->attribute( 'home-url' ) );
	}

	/** Staff get the contact note instead. */
	public function test_staff_are_refused_account_deletion(): void {
		// The sandbox installs its network with an empty admin list where WordPress stores an array.
		update_site_option( 'site_admins', array() );
		grant_super_admin( get_current_user_id() );
		$this->assertSame( 'staff', $this->attribute( 'account-deletion' ) );
	}

	/** The gate leaves the staff rule to the ability. */
	public function test_deletion_gate_does_not_check_roles(): void {
		$this->assertDoesNotMatchRegularExpression( '/current_user_can\(\s*[\'"](administrator|editor|author|subscriber)/', $this->source( 'render.php' ) );
	}

	/** The deletion form runs the shared ability and uses theme markup. */
	public function test_deletion_section_source(): void {
		$view  = $this->source( 'view.tsx' );
		$start = strpos( $view, 'export function DeleteAccountSection(' );
		$this->assertNotFalse( $start );
		$end     = strpos( $view, "\ntype TabId", $start );
		$section = substr( $view, $start, false === $end ? null : $end - $start );

		$this->assertStringContainsString( "'extrachill/delete-my-account'", $section );
		$this->assertStringContainsString( 'client.execute', $section );
		$this->assertStringNotContainsString( 'apiFetch', $section );
		$this->assertStringNotContainsString( 'extrachill/v1', $section );
		$this->assertMatchesRegularExpression( '/<Notice\s+type="error"/', $section );
		$this->assertStringContainsString( 'className={ `notice notice-${ type }` }', $view );

		preg_match_all( '/className="([^"]*)"/', $section, $classes );
		$used = $this->assert_theme_classes( $classes[1], array( 'button-danger', 'button-medium', 'notice', 'notice-error', 'notice-success' ) );
		$this->assertContains( 'button-danger', $used );
		$this->assertContains( 'button-medium', $used );
	}

	/** Without Two Factor's management routes nothing is shown, linked or loaded. */
	public function test_two_step_is_hidden_without_its_routes(): void {
		wp_register_script( self::QR_LIBRARY, 'https://example.com/qr.js', array(), '1', true );
		$this->assertFalse( extrachill_users_two_factor_settings_available() );
		$this->assertSame( '0', $this->attribute( 'two-factor' ) );
		$this->assertFalse( wp_script_is( self::QR_LIBRARY, 'enqueued' ) );

		$html = $this->render_block_template( 'user-settings' );
		$this->assertStringNotContainsString( 'profile.php', $html );
		$this->assertStringNotContainsString( 'wp-admin', $html );
	}

	/** With the routes the section shows and reuses the registered QR library. */
	public function test_two_step_is_shown_with_its_routes(): void {
		add_filter( 'extrachill_users_two_factor_settings_available', '__return_true' );
		$this->assertSame( '1', $this->attribute( 'two-factor' ) );
		$this->assertFalse( wp_script_is( self::QR_LIBRARY, 'enqueued' ), 'A missing library neither hides the section nor is enqueued.' );

		wp_register_script( self::QR_LIBRARY, 'https://example.com/qr.js', array(), '1', true );
		$this->assertSame( '1', $this->attribute( 'two-factor' ) );
		$this->assertTrue( wp_script_is( self::QR_LIBRARY, 'enqueued' ) );
	}

	/** The section calls Two Factor's own routes with cookie authentication. */
	public function test_two_step_section_calls_two_factor(): void {
		$section = $this->source( 'two-step-sign-in.tsx' );
		foreach ( array( 'users/${ userId }/providers', '/totp/enrollment', '/totp`', '/generate-backup-codes', '/revalidate', "const NS = 'two-factor/1.0';", 'apiFetch' ) as $needle ) {
			$this->assertStringContainsString( $needle, $section );
		}
		$this->assertStringNotContainsString( 'extrachill/v1', $section );
		$this->assertMatchesRegularExpression( '/twoFactor\s*&&\s*userId\s*>\s*0\s*&&/', $this->source( 'view.tsx' ) );
	}

	/** Members never see WordPress screens or technical terms. */
	public function test_two_step_member_copy(): void {
		foreach ( array( 'two-step-sign-in.tsx', 'two-step-model.ts' ) as $file ) {
			$source = $this->source( $file );
			$this->assertDoesNotMatchRegularExpression( '/wp-admin|profile\.php|wp-login\.php/', $source );

			// Keep only what a member could read: string literals and JSX text outside comments.
			$source = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', $source );
			preg_match_all( "/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"|>[^<>{}]+</", $source, $copy );
			$this->assertDoesNotMatchRegularExpression( '/\b(TOTP|2FA|two-factor authentication|OTP)\b/', implode( "\n", $copy[0] ) );
		}
	}

	/** The section uses theme buttons and notices. */
	public function test_two_step_section_classes(): void {
		$section = $this->source( 'two-step-sign-in.tsx' );
		preg_match_all( '/className="([^"]*)"/', $section, $attributes );
		preg_match_all( "/'((?:button|notice)-[a-z0-9-]+(?: [a-z0-9-]+)*)'/", $section, $literals );
		$used = $this->assert_theme_classes(
			array_merge( $attributes[1], $literals[1] ),
			array( 'button-primary', 'button-secondary', 'button-tertiary', 'button-danger', 'button-small', 'notice', 'notice-info', 'notice-success', 'notice-error' )
		);
		$this->assertContains( 'button-danger', $used );
		$this->assertStringContainsString( 'className={ `notice notice-${ notice.type }` }', $section );
		$this->assertDoesNotMatchRegularExpression( '/className=\{\s*`(?!notice notice-\$\{ notice\.type \})/', $section );
	}
}
