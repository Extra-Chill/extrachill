<?php
/**
 * Records what a WP-CLI command prints, for the managed WordPress tests.
 *
 * Homeboy's sandbox loads the real WP-CLI classes without its executable, so commands run
 * against WP-CLI's own output functions. The WP_CLI constant stays undefined, so no plugin
 * believes it runs under WP-CLI. WP_CLI::confirm() reads the terminal; pass --yes to it.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Support;

use WP_CLI;
use WP_CLI\ExitException;

/** A WP-CLI logger that keeps messages, and the echoed output between them, in order. */
final class CliRecorder {

	/** @var string[] Printed messages and blocks of echoed output, such as one table. */
	public array $output = array();

	/** @var string[] Messages passed to WP_CLI::error(). */
	public array $errors = array();

	/** Run a command, replacing the previous record. Returns the exit status. */
	public function run( callable $command ): int {
		$this->output = array();
		$this->errors = array();
		$logger       = WP_CLI::get_logger();
		$capture_exit = new \ReflectionProperty( WP_CLI::class, 'capture_exit' );
		$shell_pipe   = getenv( 'SHELL_PIPE' );

		WP_CLI::set_logger( $this );
		$capture_exit->setValue( null, true ); // An error throws instead of ending PHP.
		putenv( 'SHELL_PIPE=1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Makes WP-CLI print tables as tab-separated lines.
		ob_start();
		try {
			$command();
			return 0;
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		} finally {
			$this->keep_echoed();
			ob_end_clean();
			putenv( false === $shell_pipe ? 'SHELL_PIPE' : 'SHELL_PIPE=' . $shell_pipe ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Restores the environment.
			$capture_exit->setValue( null, false );
			WP_CLI::set_logger( $logger );
		}
	}

	/** Printed tables, each as a list of rows keyed by column. Every value is a string. */
	public function tables(): array {
		$tables = array();
		foreach ( $this->output as $block ) {
			if ( ! str_contains( $block, "\t" ) ) {
				continue;
			}
			$lines    = array_map( static fn( $line ) => explode( "\t", $line ), explode( "\n", $block ) );
			$columns  = array_shift( $lines );
			$tables[] = array_map( static fn( $cells ) => array_combine( $columns, $cells ), $lines );
		}
		return $tables;
	}

	/** The whole output decoded as JSON, or null when it is anything else. */
	public function json() {
		return json_decode( implode( "\n", $this->output ), true );
	}

	public function info( $message ): void {
		$this->keep( (string) $message );
	}

	public function success( $message ): void {
		$this->keep( 'Success: ' . $message );
	}

	public function warning( $message ): void {
		$this->keep( 'Warning: ' . $message );
	}

	public function error( $message ): void {
		$this->keep_echoed();
		$this->errors[] = (string) $message;
	}

	public function error_multi_line( $message_lines ): void {
		$this->error( implode( "\n", $message_lines ) );
	}

	public function debug(): void {}

	private function keep( string $message ): void {
		$this->keep_echoed();
		$this->output[] = $message;
	}

	/** Move output echoed since the last message into the record. */
	private function keep_echoed(): void {
		$echoed = (string) ob_get_contents();
		ob_clean();
		if ( '' !== $echoed ) {
			$this->output[] = preg_replace( '/\n$/', '', $echoed );
		}
	}
}
