<?php
/**
 * Production private storage with countable calls and injectable failures.
 *
 * Bytes, claims and retirement are handled by the real local provider in a
 * disposable private directory. This wrapper only records what production asked
 * for and refuses a chosen call.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Fixture files live in a disposable temporary directory.

use ExtraChillEvents\Core\BookingPrivateFileProvider;
use ExtraChillEvents\Core\LocalBookingPrivateFileProvider;

require_once __DIR__ . '/sandbox-process-user.php';

/** Wraps LocalBookingPrivateFileProvider with a call record and refusals. */
final class FaultInjectingPrivateFileProvider implements BookingPrivateFileProvider {
	public int $stage_count   = 0;
	public int $fail_stage_at = 0;
	public int $claim_count   = 0;
	public int $fail_claim_at = 0;
	public bool $fail_retire  = false;
	public array $claims      = array();
	public array $released    = array();
	public array $retired     = array();
	/** @var callable|null Runs once bytes are stored, before production continues. */
	public $after_stage = null;
	/** Bytes delivered instead of the stored ones, as damaged or substituted storage would. */
	public ?string $delivered_bytes = null;
	private string $root;
	private LocalBookingPrivateFileProvider $storage;

	public function __construct() {
		$this->root = realpath( sys_get_temp_dir() ) . '/ec-booking-private-' . wp_generate_uuid4();
		mkdir( $this->root, 0700 );
		$this->storage = new LocalBookingPrivateFileProvider( $this->root );
		if ( ! $this->storage->is_ready() ) {
			throw new RuntimeException( $this->storage->configuration_error()->get_error_message() );
		}
	}

	/** Every reference whose bytes are still stored. */
	public function stored_references(): array {
		$references = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->root . '/objects', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() && 'blob' === $file->getExtension() ) {
				$references[] = $file->getBasename( '.blob' );
			}
		}
		return $references;
	}

	/** Remove the storage directory. */
	public function destroy(): void {
		if ( ! is_dir( $this->root ) ) {
			return;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $this->root );
	}

	public function stage( string $source_path, string $filename, string $purpose ) {
		if ( ++$this->stage_count === $this->fail_stage_at ) {
			return new WP_Error( 'simulated_stage_failure' );
		}
		$reference = $this->storage->stage( $source_path, $filename, $purpose );
		if ( is_callable( $this->after_stage ) ) {
			( $this->after_stage )();
		}
		return $reference;
	}

	public function claim( string $storage_reference, string $claim_key, string $purpose = '' ) {
		if ( ++$this->claim_count === $this->fail_claim_at ) {
			return new WP_Error( 'simulated_claim_failure' );
		}
		$this->claims[] = array( $storage_reference, $claim_key );
		return $this->storage->claim( $storage_reference, $claim_key, $purpose );
	}

	public function release_claim( string $storage_reference, string $claim_key ) {
		$this->released[] = array( $storage_reference, $claim_key );
		return $this->storage->release_claim( $storage_reference, $claim_key );
	}

	public function inspect_claims( ?string $cursor = null ) {
		return $this->storage->inspect_claims( $cursor );
	}

	public function download_descriptor( string $storage_reference, string $attachment_public_id, int $actor_id, string $purpose, string $claim_key, string $correlation_id ) {
		return $this->storage->download_descriptor( $storage_reference, $attachment_public_id, $actor_id, $purpose, $claim_key, $correlation_id );
	}

	public function open_stream( string $stream_token, string $attachment_public_id, int $actor_id, string $purpose, string $correlation_id ) {
		$stream = $this->storage->open_stream( $stream_token, $attachment_public_id, $actor_id, $purpose, $correlation_id );
		if ( null === $this->delivered_bytes || is_wp_error( $stream ) ) {
			return $stream;
		}
		fclose( $stream );
		$stream = fopen( 'php://temp', 'w+b' );
		fwrite( $stream, $this->delivered_bytes );
		rewind( $stream );
		return $stream;
	}

	public function retire( string $storage_reference ) {
		$this->retired[] = $storage_reference;
		return $this->fail_retire ? new WP_Error( 'simulated_retirement_failure' ) : $this->storage->retire( $storage_reference );
	}
}
