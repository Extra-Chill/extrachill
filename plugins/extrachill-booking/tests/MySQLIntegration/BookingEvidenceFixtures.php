<?php
/**
 * Private evidence files stored by the production attachment service.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingAttachmentService;

require_once __DIR__ . '/FaultInjectingPrivateFileProvider.php';

/** Evidence attachments in disposable private storage for a BookingStateTestCase. */
trait BookingEvidenceFixtures {
	private ?FaultInjectingPrivateFileProvider $provider = null;

	/** Remove the disposable storage; call from tear_down(). */
	private function destroy_evidence(): void {
		if ( $this->provider ) {
			$this->provider->destroy();
			$this->provider = null;
		}
	}

	/** The production attachment service on disposable storage. */
	private function files(): BookingAttachmentService {
		$this->provider = $this->provider ?? new FaultInjectingPrivateFileProvider();
		return new BookingAttachmentService( null, null, null, null, $this->provider );
	}

	/** Attach private bytes to a booking as its venue operator. */
	private function evidence( int $booking_id, string $bytes, string $filename, string $purpose = 'other_private_evidence' ): array {
		$files = $this->files();
		$path  = wp_tempnam( $filename );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable test evidence.
		$reference = $this->provider->stage( $path, $filename, $purpose );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
		$this->assertNotWPError( $reference );
		$attachment = $files->attach(
			array(
				'booking_id'        => $booking_id,
				'storage_reference' => $reference,
				'idempotency_key'   => 'evidence-' . hash( 'sha256', $filename . $bytes ),
				'purpose'           => $purpose,
				'uploader_type'     => 'user',
				'uploader_user_id'  => $this->actor_id,
			)
		);
		$this->assertNotWPError( $attachment );
		return $attachment;
	}
}
