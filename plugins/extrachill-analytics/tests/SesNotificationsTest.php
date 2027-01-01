<?php
/**
 * SNS verification and storage with local HTTP and advisory-lock doubles.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

final class SesNotificationsTest extends Extrachill_Analytics_TestCase {
	private const TOPIC  = 'arn:aws:sns:us-east-1:123456789012:ses-events';
	private const ORIGIN = 'https://sns.us-east-1.amazonaws.com';
	private const CERT   = self::ORIGIN . '/SimpleNotificationService-123abc.pem';
	private const ID     = 'f7b47a00-7acc-4273-aa8d-270646f8cb92';
	private $key;
	private string $pem;
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		$options   = array(
			'config'           => __DIR__ . '/fixtures/openssl.cnf',
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		);
		$this->key = openssl_pkey_new( $options );
		$this->assertNotFalse( $this->key );
		$csr  = openssl_csr_new( array( 'commonName' => 'SNS test' ), $this->key, $options );
		$cert = openssl_csr_sign( $csr, null, $this->key, 1, $options );
		openssl_x509_export( $cert, $pem );
		$this->pem = $pem;
		delete_site_transient( 'ec_sns_cert_' . hash( 'sha256', self::CERT ) );
		update_site_option( 'extrachill_ses_topic_arn', self::TOPIC );
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
		add_filter( 'query', array( $this, 'fake_lock' ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'respond' ), 10 );
		remove_filter( 'query', array( $this, 'fake_lock' ) );
		delete_site_transient( 'ec_sns_cert_' . hash( 'sha256', self::CERT ) );
		delete_site_option( 'extrachill_ses_topic_arn' );
		delete_site_option( 'extrachill_ses_configuration_set' );
		parent::tear_down();
	}

	public function fake_lock( string $sql ): string {
		return preg_match( "/^SELECT (?:GET|RELEASE)_LOCK\\('ec_sns_/", $sql ) ? 'SELECT 1' : $sql;
	}

	public function respond( $pre, array $args, string $url ): array {
		$this->requests[] = $url;
		$this->assertSame( 0, $args['redirection'] );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => self::CERT === $url ? $this->pem : '',
		);
	}

	private function envelope( string $version = '2', array $overrides = array() ): array {
		return array_replace(
			array(
				'Type'             => 'Notification',
				'MessageId'        => self::ID,
				'TopicArn'         => self::TOPIC,
				'Timestamp'        => '2027-01-01T12:00:00Z',
				'SigningCertURL'   => self::CERT,
				'SignatureVersion' => $version,
				'Message'          => '{"eventType":"Bounce","mail":{"timestamp":"2027-01-01T11:59:59Z","tags":{"ec_message_id":["abcdef0123456789abcdef0123456789"]}},"bounce":{"bounceType":"Permanent","bounceSubType":"General","timestamp":"2027-01-01T12:00:00Z","bouncedRecipients":[{"emailAddress":"person@example.com","diagnosticCode":"smtp; 550 5.1.1 <person@example.com> rejected"}]}}',
			),
			$overrides
		);
	}

	private function sign( array $envelope ): array {
		$fields = 'Notification' === $envelope['Type']
			? array( 'Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type' )
			: array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
		$bytes  = '';
		foreach ( $fields as $field ) {
			$bytes .= "$field\n{$envelope[$field]}\n";
		}
		$this->assertTrue( openssl_sign( $bytes, $signature, $this->key, '1' === $envelope['SignatureVersion'] ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256 ) );
		$envelope['Signature'] = base64_encode( $signature ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SNS wire format.
		return $envelope;
	}

	private function ingest( array $envelope ): array|WP_Error {
		$ability = wp_get_ability( 'extrachill/ingest-ses-notification' );
		$this->assertNotNull( $ability );
		return $ability->execute( array( 'body' => wp_json_encode( $envelope ) ) );
	}

	public function test_accepts_both_signature_versions_and_deduplicates(): void {
		$v1 = $this->sign( $this->envelope( '1' ) );
		$v2 = $this->sign( $this->envelope( '2', array( 'MessageId' => '29a85a3b-f0fb-4a31-a13e-c7e38fa19901' ) ) );
		$this->assertSame( array( 'status' => 'stored' ), $this->ingest( $v1 ) );
		$this->assertSame( array( 'status' => 'stored' ), $this->ingest( $v2 ) );
		$this->assertSame( array( 'status' => 'duplicate' ), $this->ingest( $v2 ) );
		$this->assertSame( array( self::CERT ), $this->requests );
		$lookup = extrachill_analytics_ability_lookup_email_delivery( array( 'email' => 'person@example.com' ) );
		$this->assertSame( array( 'bounced', 'bounced' ), array_column( $lookup['events'], 'outcome' ) );
		$this->assertSame( 2, extrachill_analytics_ability_get_email_delivery_status()['counts']['bounced_24h'] );
		$this->assertStringNotContainsString( 'person@example.com', wp_json_encode( $lookup['events'] ) );
		$export = extrachill_analytics_email_event_exporter( 'person@example.com' );
		$this->assertCount( 2, $export['data'] );
		$this->assertStringContainsString( '550 5.1.1', wp_json_encode( $export['data'] ) );
		$this->assertStringContainsString( 'abcdef0123456789abcdef0123456789', wp_json_encode( $export['data'] ) );
		$this->assertStringNotContainsString( 'person@example.com', wp_json_encode( $export['data'] ) );
		$this->assertTrue( extrachill_analytics_email_event_eraser( 'person@example.com' )['items_removed'] );
		$this->assertSame( array(), extrachill_analytics_email_event_exporter( 'person@example.com' )['data'] );
	}

	public function test_live_and_replayed_outcomes_identify_the_affected_account(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'person@example.com' ) );
		$hash    = extrachill_analytics_email_recipient_hash( 'person@example.com' );
		$tag     = 'abcdef0123456789abcdef0123456789';
		$seen    = array();
		$collect = static function ( array $outcome, array $accounts ) use ( &$seen ): void {
			$seen[] = array( $outcome['message_id'], $accounts );
		};
		add_action( 'extrachill_analytics_email_outcome', $collect, 10, 2 );
		try {
			$this->assertSame( array( 'status' => 'stored' ), $this->ingest( $this->sign( $this->envelope() ) ) );
			$this->assertSame( array( array( $tag, array( $user_id ) ) ), $seen );
			extrachill_analytics_ses_replay_outcomes( $tag, extrachill_analytics_email_recipient_hash( 'other@example.com' ), $user_id );
			$this->assertCount( 1, $seen );
			extrachill_analytics_ses_replay_outcomes( $tag, $hash, $user_id );
			$this->assertSame( array( $seen[0], $seen[0] ), $seen );
		} finally {
			remove_action( 'extrachill_analytics_email_outcome', $collect );
		}
	}

	public function test_rejects_untrusted_envelopes_without_storing(): void {
		$valid = $this->sign( $this->envelope() );
		foreach ( array( 'https://example.com/cert.pem', self::CERT . '.example.org', 'https://sns.us-east-1.amazonaws.com.example.org/SimpleNotificationService-123abc.pem', 'https://sns.us-east-1.amazonaws.com@example.org/SimpleNotificationService-123abc.pem' ) as $url ) {
			$this->assert_forbidden( array_replace( $valid, array( 'SigningCertURL' => $url ) ) );
		}
		$this->assert_forbidden( $this->sign( $this->envelope( '2', array( 'TopicArn' => self::TOPIC . '-other' ) ) ) );
		$this->assert_forbidden( array_replace( $valid, array( 'TopicArn' => array() ) ) );
		$this->assertSame( array(), $this->requests );
		$this->assert_forbidden( array_replace( $valid, array( 'Signature' => 'ZnJhdWQ=' ) ) );
		delete_site_option( 'extrachill_ses_topic_arn' );
		$this->assert_forbidden( $valid );
		$this->assertSame( array(), extrachill_analytics_email_event_exporter( 'person@example.com' )['data'] );
	}

	private function assert_forbidden( array $envelope ): void {
		$result = $this->ingest( $envelope );
		$this->assertWPError( $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_only_confirms_signed_allowed_subscriptions(): void {
		$envelope = $this->envelope(
			'2',
			array(
				'Type'         => 'SubscriptionConfirmation',
				'Token'        => 'token+test',
				'SubscribeURL' => self::ORIGIN . '/?Action=ConfirmSubscription',
			)
		);
		$this->assert_forbidden( $this->sign( array_replace( $envelope, array( 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com.example.org/?Action=ConfirmSubscription' ) ) ) );
		$this->assert_forbidden( array_replace( $this->sign( $envelope ), array( 'Token' => array( 'invalid' ) ) ) );
		$this->assertSame( array( self::CERT ), $this->requests );
		$this->assertSame( array( 'status' => 'confirmed' ), $this->ingest( $this->sign( $envelope ) ) );
		$this->assertSame( self::ORIGIN . '/?Action=ConfirmSubscription&TopicArn=' . rawurlencode( self::TOPIC ) . '&Token=token%2Btest', $this->requests[1] );
	}

	public function test_feedback_notifications_and_unknown_types(): void {
		foreach ( array(
			'Delivery'  => 'delivered',
			'Complaint' => 'complained',
			'Send'      => 'ignored',
		) as $type => $outcome ) {
			$message  = array(
				'notificationType' => $type,
				'mail'             => array( 'timestamp' => '2027-01-01T12:00:00Z' ),
				'delivery'         => array( 'recipients' => array( 'person@example.com' ) ),
				'complaint'        => array( 'complainedRecipients' => array( array( 'emailAddress' => 'person@example.com' ) ) ),
			);
			$envelope = $this->envelope( '2', array(
				'MessageId' => wp_generate_uuid4(),
				'Message'   => wp_json_encode( $message ),
			) );
			$this->assertSame( array( 'status' => 'ignored' === $outcome ? 'ignored' : 'stored' ), $this->ingest( $this->sign( $envelope ) ) );
		}
		$lookup = extrachill_analytics_ability_lookup_email_delivery( array( 'email' => 'person@example.com' ) );
		$this->assertSame( array( 'complained', 'delivered' ), array_column( $lookup['events'], 'outcome' ) );
		$result = extrachill_analytics_ingest_ses_notification( array( 'body' => str_repeat( 'a', 512 * 1024 + 1 ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 413, $result->get_error_data()['status'] );
	}

	public function test_unconfigured_headers_are_unchanged(): void {
		delete_site_option( 'extrachill_ses_configuration_set' );
		$mail = array( 'headers' => "From: Sender <sender@example.com>\r\nX-Example: hello" );
		$this->assertSame( $mail, extrachill_analytics_ses_mail_headers( $mail ) );
		update_site_option( 'extrachill_ses_configuration_set', 'ec-events' );
		$tagged = extrachill_analytics_ses_mail_headers( $mail );
		$this->assertContains( 'X-Example: hello', $tagged['headers'] );
		$this->assertContains( 'X-SES-CONFIGURATION-SET: ec-events', $tagged['headers'] );
		$id = extrachill_analytics_ses_sent_id( $tagged );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $id );
		$parsed = array( 'X-SES-MESSAGE-TAGS' => 'ec_message_id=' . $id );
		$this->assertSame( $id, extrachill_analytics_ses_sent_id( array( 'headers' => $parsed ) ) );
		do_action( 'wp_mail_succeeded', array(
			'to'      => array( 'person@example.com' ),
			'headers' => $parsed,
		) );
		$lookup = extrachill_analytics_ability_lookup_email_delivery( array( 'email' => 'person@example.com' ) );
		$this->assertSame( $id, $lookup['events'][0]['message_id'] );
		$this->assertNotSame( $id, extrachill_analytics_ses_sent_id( extrachill_analytics_ses_mail_headers( $mail ) ) );
	}
}
