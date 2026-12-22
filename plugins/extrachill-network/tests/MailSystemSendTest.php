<?php
/**
 * Platform mail wrappers, sender identity and email templates on real WordPress.
 *
 * Mail goes through Data Machine's own abilities and is stopped at pre_wp_mail.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Abilities\Publish\SendEmailQueuedAbility;

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * @group mail
 */
class MailSystemSendTest extends WP_UnitTestCase {

	use NetworkSiteFixtures {
		set_up as private register_network_sites;
	}

	private const DEFAULT_SENDER = array(
		'name'  => 'Default sender',
		'email' => 'wordpress@example.com',
	);

	private const MAIN_MAIL = array(
		'mailer'     => 'smtp',
		'from_name'  => 'Extra Chill',
		'from_email' => 'noreply@extrachill.com',
	);

	/**
	 * Messages stopped at pre_wp_mail, with the context they were sent in.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mail = array();

	/**
	 * Ability executions: name, input and whether the system context was active.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $executions = array();

	/**
	 * Sites with their own mail settings.
	 *
	 * @return string[]
	 */
	protected static function network_site_keys(): array {
		return array( 'community', 'wire' );
	}

	/**
	 * Configure main-site SMTP and record sends for a logged-out request.
	 */
	public function set_up() {
		global $wpdb;
		$this->register_network_sites();
		// Data Machine looks up the main site, which the sandbox may not have registered.
		clean_blog_cache( (int) ec_get_blog_id( 'main' ) );
		if ( ! get_site( (int) ec_get_blog_id( 'main' ) ) ) {
			$wpdb->insert(
				$wpdb->blogs,
				array(
					'blog_id' => (int) ec_get_blog_id( 'main' ),
					'site_id' => get_current_network_id(),
					'domain'  => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					'path'    => '/',
				)
			);
			clean_blog_cache( (int) ec_get_blog_id( 'main' ) );
		}
		wp_set_current_user( 0 );
		$this->configure_mail( 'main', self::MAIN_MAIL );
		add_filter(
			'pre_wp_mail',
			function ( $sent, $atts ) {
				$this->mail[] = $atts + array( 'blog_id' => get_current_blog_id() );
				return true;
			},
			10,
			2
		);
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ) {
				$this->executions[] = array(
					'name'   => $name,
					'input'  => $input,
					'system' => PermissionHelper::is_system_context(),
				);
			},
			10,
			2
		);
	}

	/**
	 * Save a site's Easy WP SMTP option.
	 *
	 * @param string $key  Canonical site key.
	 * @param array  $mail The option's `mail` block.
	 */
	private function configure_mail( string $key, array $mail ): void {
		$this->on_site(
			$key,
			static fn() => update_option(
				'easy_wp_smtp',
				array(
					'mail' => $mail,
					'smtp' => array( 'host' => 'smtp.test' ),
				)
			)
		);
	}

	/**
	 * A direct send runs as the system, even with nobody logged in.
	 */
	public function test_direct_send_runs_as_the_system(): void {
		$result = ec_send_email(
			array(
				'to'      => 'fan@example.com',
				'subject' => 'Hi',
				'context' => array( 'body_html' => '<p>Doors at 8</p>' ),
			)
		);

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( array( 'datamachine/send-email' ), array_column( $this->executions, 'name' ), 'A direct send runs once and never falls back to the queue.' );
		$this->assertTrue( $this->executions[0]['system'] );
		$this->assertArrayNotHasKey( 'system', $this->executions[0]['input'], 'No system flag is passed as input.' );
		$this->assertFalse( PermissionHelper::is_system_context(), 'The system context ends with the send.' );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( array( 'fan@example.com' ), (array) $this->mail[0]['to'] );
		$this->assertStringContainsString( '<p>Doors at 8</p>', $this->mail[0]['message'] );
		$this->assertStringContainsString( 'From: Extra Chill <noreply@extrachill.com>', implode( "\n", (array) $this->mail[0]['headers'] ) );
	}

	/**
	 * A queued send is issued by the system and delivered by the real worker.
	 */
	public function test_queued_send_runs_as_the_system(): void {
		$result = ec_send_email_queued(
			array(
				'to'      => 'fan@example.com',
				'subject' => 'Hi',
				'context' => array( 'body_html' => '<p>Queued</p>' ),
			)
		);

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertGreaterThan( 0, $result['action_id'] );
		$this->assertSame( array( 'datamachine/send-email-queued' ), array_column( $this->executions, 'name' ) );
		$this->assertTrue( $this->executions[0]['system'] );
		$this->assertFalse( PermissionHelper::is_system_context() );
		$this->assertSame( (int) ec_get_blog_id( 'main' ), $this->executions[0]['input']['mail_site_id'] );
		$this->assertSame( 'extrachill/branded', $this->executions[0]['input']['template'] );
		$this->assertSame( array(), $this->mail, 'Nothing is sent before the worker runs.' );

		$action = ActionScheduler::store()->fetch_action( (string) $result['action_id'] );
		$this->assertSame( SendEmailQueuedAbility::WORKER_HOOK, $action->get_hook() );
	}

	/**
	 * Refused sends come back as the documented array, not a WP_Error.
	 */
	public function test_refused_sends_return_the_array_envelope(): void {
		$args = array(
			'to'       => 'fan@example.com',
			'subject'  => 'Hi',
			'auth_ref' => 'email_imap:no-such-mailbox',
		);

		foreach ( array( ec_send_email( $args ), ec_send_email_queued( $args ) ) as $result ) {
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
			$this->assertNotSame( '', $result['error'] );
			$this->assertNotSame( '', $result['error_code'] );
		}
		$this->assertSame( 'email_queue_authorization_failed', $result['error_code'], 'The ability error code is preserved.' );
		$this->assertSame( array(), $this->mail );
	}

	/**
	 * Data Machine's site sender comes from the resolved SMTP site.
	 */
	public function test_site_sender_comes_from_the_resolved_smtp_site(): void {
		$sender = static fn() => apply_filters( 'datamachine_email_site_sender', self::DEFAULT_SENDER );
		$main   = array(
			'name'  => 'Extra Chill',
			'email' => 'noreply@extrachill.com',
		);

		$this->configure_mail(
			'community',
			array(
				'mailer'     => 'smtp',
				'from_name'  => 'Community sender',
				'from_email' => 'community@example.com',
			)
		);
		$this->assertSame(
			array(
				'name'  => 'Community sender',
				'email' => 'community@example.com',
			),
			$this->on_site( 'community', $sender ),
			'A configured subsite uses its own sender.'
		);

		$this->configure_mail(
			'wire',
			array(
				'mailer'     => 'mail',
				'from_name'  => 'Unconfigured subsite',
				'from_email' => 'subsite@example.com',
			)
		);
		switch_to_blog( (int) ec_get_blog_id( 'wire' ) );
		$stack = $GLOBALS['_wp_switched_stack'];
		$this->assertSame( $main, $sender(), 'An unconfigured subsite uses the main SMTP sender.' );
		$this->assertSame( (int) ec_get_blog_id( 'wire' ), get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );

		$this->on_site( 'main', static fn() => delete_option( 'easy_wp_smtp' ) );
		$this->assertSame( self::DEFAULT_SENDER, $sender(), 'A missing option leaves the default sender.' );
		$this->assertSame( (int) ec_get_blog_id( 'wire' ), get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
		restore_current_blog();
	}

	/**
	 * An unusable name or address never replaces the default sender.
	 *
	 * @dataProvider invalid_senders
	 *
	 * @param array $mail The option's `mail` block.
	 */
	public function test_invalid_sender_leaves_the_default( array $mail ): void {
		$this->configure_mail( 'main', $mail );
		$this->assertSame( self::DEFAULT_SENDER, $this->on_site( 'wire', static fn() => apply_filters( 'datamachine_email_site_sender', self::DEFAULT_SENDER ) ) );
	}

	/**
	 * Incomplete or malformed sender settings.
	 *
	 * @return array<string, array<int, array<string, string>>>
	 */
	public static function invalid_senders(): array {
		$name  = self::MAIN_MAIL['from_name'];
		$email = self::MAIN_MAIL['from_email'];
		return array(
			'missing name'   => array( array( 'from_email' => $email ) ),
			'missing email'  => array( array( 'from_name' => $name ) ),
			'blank name'     => array(
				array(
					'from_name'  => ' ',
					'from_email' => $email,
				),
			),
			'multiline name' => array(
				array(
					'from_name'  => "Extra\nChill",
					'from_email' => $email,
				),
			),
			'invalid email'  => array(
				array(
					'from_name'  => $name,
					'from_email' => 'not-an-email',
				),
			),
		);
	}

	/**
	 * Site mail defaults to the branded template, keeping an earlier choice.
	 */
	public function test_default_template_is_branded(): void {
		$this->assertSame( 'extrachill/branded', apply_filters( 'datamachine_email_default_template', '' ) );
		$this->assertSame( 'another/template', apply_filters( 'datamachine_email_default_template', 'another/template' ) );
		$this->assertIsCallable( apply_filters( 'datamachine_email_templates', array() )['extrachill/branded'] ?? null );
	}

	/**
	 * The branded template renders from a body and subject alone.
	 */
	public function test_branded_template_renders_minimal_context(): void {
		$body    = '<p>Bot &amp; agent message</p>';
		$subject = 'Updates &amp; news';
		$render  = apply_filters( 'datamachine_email_templates', array() )['extrachill/branded'];

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Any PHP diagnostic fails the test.
		set_error_handler(
			static function ( $severity, $message, $file, $line ) {
				throw new ErrorException( $message, 0, $severity, $file, $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test failure output.
			}
		);
		try {
			$html = $render(
				array(
					'body_html'    => $body,
					'subject_html' => $subject,
				)
			);
		} finally {
			restore_error_handler();
		}

		$this->assertStringContainsString( '<title>' . $subject . '</title>', $html );
		$this->assertMatchesRegularExpression( '#<body .*' . preg_quote( $body, '#' ) . '.*</body>#s', $html );
		$this->assertStringContainsString( 'Explore the Platform', $html );
		$this->assertStringNotContainsString( '>Hey ', $html, 'No empty greeting.' );
		$this->assertStringNotContainsString( 'margin:24px 0;', $html, 'No empty CTA.' );
		$this->assertStringNotContainsString( 'mso-hide:all', $html, 'No empty preheader.' );
	}

	/**
	 * Templates leave the sign-off to the message body.
	 */
	public function test_templates_leave_the_sign_off_to_the_caller(): void {
		$body      = '<p>Bot &amp; agent message</p>';
		$templates = apply_filters( 'datamachine_email_templates', array() );
		foreach ( array( 'extrachill/branded', 'extrachill/minimal' ) as $id ) {
			$this->assertIsCallable( $templates[ $id ] ?? null, $id );
			$unsigned = $templates[ $id ]( array( 'body_html' => $body ) );
			$this->assertStringContainsString( $body, $unsigned, $id );
			$this->assertStringNotContainsString( 'Much love', $unsigned, $id );

			$signed = $templates[ $id ]( array( 'body_html' => $body . '<p>Much love,<br>Extra Chill</p>' ) );
			$this->assertSame( 1, substr_count( $signed, 'Much love' ), $id );
		}
	}
}
