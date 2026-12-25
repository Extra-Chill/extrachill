<?php
/**
 * `wp extrachill email status|lookup` over real logged deliveries (extrachill#2417).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Email\EmailCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class EmailCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const STATUS = 'extrachill/get-email-delivery-status';
	private const LOOKUP = 'extrachill/lookup-email-delivery';

	/** Error the caught mail reports, or empty when it is delivered. */
	private string $refusal = '';

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
		// No mail leaves the test: it is caught here, and reported the way wp_mail() reports a real delivery.
		add_filter(
			'pre_wp_mail',
			function ( $sent, array $mail ): bool {
				unset( $sent );
				if ( '' === $this->refusal ) {
					do_action( 'wp_mail_succeeded', $mail ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.
					return true;
				}
				do_action( 'wp_mail_failed', new \WP_Error( $this->refusal, 'Refused.', $mail ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.
				return false;
			},
			PHP_INT_MAX,
			2
		);
	}

	/** Mail an address through wp_mail(), optionally some days ago, and return the logged event's ID. */
	private function send( string $address, int $days_ago = 0 ): int {
		global $wpdb;
		$this->assertSame( '' === $this->refusal, wp_mail( $address, 'Show tonight', 'Doors at eight.' ) );
		$table = extrachill_analytics_events_table();
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the event just stored.
		if ( $days_ago ) {
			$wpdb->update( $table, array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The logger always writes the current time.
		}
		return $id;
	}

	private function status( array $assoc_args = array() ): \Closure {
		return static fn() => ( new EmailCommand() )->status( array(), $assoc_args );
	}

	private function lookup( string $address, array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new EmailCommand() )->lookup( array( $address ), $assoc_args ) );
	}

	/** Values of the printed status table by field. */
	private function status_values(): array {
		$table = $this->cli->tables()[0];
		$this->assertSame( array( 'field', 'value' ), array_keys( $table[0] ) );
		return array_column( $table, 'value', 'field' );
	}

	public function test_healthy_status_shows_logging_counts_and_mailer(): void {
		if ( ! defined( 'EASY_WP_SMTP_MAILER' ) ) {
			define( 'EASY_WP_SMTP_MAILER', 'smtp' );
		}
		$this->send( 'artist@example.com' );
		$this->send( 'artist@example.com' );
		$this->send( 'artist@example.com', 3 );

		$this->run_cli( $this->status() );

		$values = $this->status_values();
		$this->assertSame( 'yes', $values['logging_enabled'] );
		$this->assertSame( 'registered', $values['hook:wp_mail_succeeded'] );
		$this->assertSame( 'registered', $values['hook:wp_mail_failed'] );
		$this->assertSame( '30', $values['retention_days'] );
		$this->assertSame( '2', $values['sent_24h'] );
		$this->assertSame( '3', $values['sent_7d'] );
		$this->assertSame( '0', $values['failed_7d'] );
		$this->assertSame( '-', $values['last_failed_at'] );
		$this->assertSame( EASY_WP_SMTP_MAILER, $values['mailer:mailer'] );
	}

	public function test_status_names_the_missing_hook_and_fails_when_logging_is_disabled(): void {
		$this->disable_failure_logging();

		$error = $this->command_error( $this->status() );

		$this->assertStringContainsString( 'logging is disabled', $error );
		$values = $this->status_values();
		$this->assertSame( 'no', $values['logging_enabled'] );
		$this->assertSame( 'registered', $values['hook:wp_mail_succeeded'] );
		$this->assertSame( 'missing', $values['hook:wp_mail_failed'] );
	}

	public function test_json_status_prints_the_whole_result_before_failing(): void {
		$this->disable_failure_logging();

		$error = $this->command_error( $this->status( array( 'format' => 'json' ) ) );

		$this->assertStringContainsString( 'logging is disabled', $error );
		$this->assertFalse( $this->printed_result( self::STATUS )['logging_enabled'] );
	}

	private function disable_failure_logging(): void {
		$priority = has_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed' );
		$this->assertIsInt( $priority );
		remove_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed', $priority );
	}

	public function test_lookup_finds_one_address_since_a_date(): void {
		$this->send( 'artist@example.com', 3 );
		$this->send( 'someone-else@example.com' );
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$sent          = $this->send( 'artist@example.com' );
		$this->refusal = 'smtp_refused';
		$refused       = $this->send( 'artist@example.com' );
		restore_current_blog();
		$since = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );

		$this->lookup(
			'artist@example.com',
			array(
				'since'  => $since,
				'format' => 'json',
			)
		);

		$this->assertEquals(
			array(
				array(
					'email' => 'artist@example.com',
					'since' => $since,
					'limit' => 50,
				),
			),
			$this->ability_inputs( self::LOOKUP )
		);
		$events = $this->cli->json();
		$this->assertSame( $this->ability_results( self::LOOKUP )[0]['events'], $events );
		$this->assertSame( array( 'id', 'blog_id', 'event_type', 'context', 'error_code', 'created_at' ), array_keys( $events[0] ) );
		$this->assertSame( array( $refused, $sent ), array_column( $events, 'id' ), 'Newest first, without older mail or other addresses.' );
		$this->assertSame( array( 'email_failed', 'email_sent' ), array_column( $events, 'event_type' ) );
		$this->assertSame( array( 'smtp_refused', '' ), array_column( $events, 'error_code' ) );
		$this->assertSame( array_fill( 0, 2, (int) ec_get_blog_id( 'events' ) ), array_column( $events, 'blog_id' ) );
		$this->assertNotContains( '', array_column( $events, 'context' ) );
	}

	public function test_lookup_without_events_says_so_instead_of_printing_a_table(): void {
		$this->send( 'artist@example.com' );

		$this->lookup( 'nobody@example.com' );

		$this->assertSame( array( 'Success: No email delivery events found for that address in the last 30 days.' ), $this->cli->output );
		$this->assertSame(
			array(
				array(
					'email' => 'nobody@example.com',
					'limit' => 50,
				),
			),
			$this->ability_inputs( self::LOOKUP ),
			'An omitted --since is not forwarded.'
		);
	}
}
