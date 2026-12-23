<?php
/**
 * Records what a WP-CLI command prints, for the managed WordPress tests.
 *
 * Homeboy's sandbox loads the real WP-CLI classes without its executable, so commands run
 * against WP-CLI's own output functions. The WP_CLI constant stays undefined, so no plugin
 * believes it runs under WP-CLI. Every WP_CLI::confirm() question is recorded and answered "y".
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Support;

use WP_CLI;
use WP_CLI\ExitException;

/** Stands in for WP_CLI::confirm() ending PHP when its question is declined. */
final class DeclinedQuestion extends \RuntimeException {}

/** Turns what a command writes to the terminal, as WP-CLI does with CSV, into echoed output. */
final class EchoedStdout extends \php_user_filter {

	/** Whether the first question stops the command. */
	public static bool $declines = false;

	public function filter( $in, $out, &$consumed, bool $closing ): int {
		$bucket = stream_bucket_make_writeable( $in );
		while ( $bucket ) {
			$consumed += $bucket->datalen;
			echo $bucket->data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Recorded, never shown.
			if ( self::$declines && str_ends_with( $bucket->data, ' [y/n] ' ) ) {
				throw new DeclinedQuestion();
			}
			$bucket = stream_bucket_make_writeable( $in );
		}
		return PSFS_FEED_ME;
	}
}
stream_filter_register( 'extrachill-cli.echoed-stdout', EchoedStdout::class );

/** Types "y" and Enter at the terminal, often enough for every question of a test run. */
final class AnsweredStdin extends \php_user_filter {

	public function filter( $in, $out, &$consumed, bool $closing ): int {
		$bucket = stream_bucket_make_writeable( $in );
		while ( $bucket ) {
			$consumed += $bucket->datalen;
			$bucket    = stream_bucket_make_writeable( $in );
		}
		stream_bucket_append( $out, stream_bucket_new( $this->stream, str_repeat( "y\n", 200 ) ) );
		return PSFS_PASS_ON;
	}
}
stream_filter_register( 'extrachill-cli.answered-stdin', AnsweredStdin::class );

/** A WP-CLI logger that keeps messages, and the echoed output between them, in order. */
final class CliRecorder {

	/** @var string[] Printed messages and blocks of echoed output, such as one table. */
	public array $output = array();

	/** @var string[] Messages passed to WP_CLI::error(). */
	public array $errors = array();

	/** @var string[] Questions WP_CLI::confirm() asked. */
	public array $questions = array();

	/** Whether the terminal holds answers yet. */
	private static bool $answered = false;

	/** Run a command, replacing the previous record. Returns the exit status. */
	public function run( callable $command ): int {
		$this->output    = array();
		$this->errors    = array();
		$this->questions = array();
		self::answer_questions();
		$logger       = WP_CLI::get_logger();
		$capture_exit = new \ReflectionProperty( WP_CLI::class, 'capture_exit' );
		$shell_pipe   = getenv( 'SHELL_PIPE' );

		WP_CLI::set_logger( $this );
		$capture_exit->setValue( null, true ); // An error throws instead of ending PHP.
		putenv( 'SHELL_PIPE=1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Makes WP-CLI print tables as tab-separated lines.
		ob_start();
		$stdout = stream_filter_append( STDOUT, 'extrachill-cli.echoed-stdout', STREAM_FILTER_WRITE );
		try {
			$command();
			return 0;
		} catch ( ExitException $exit ) {
			return $exit->getCode();
		} finally {
			stream_filter_remove( $stdout );
			$this->keep_echoed();
			ob_end_clean();
			putenv( false === $shell_pipe ? 'SHELL_PIPE' : 'SHELL_PIPE=' . $shell_pipe ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Restores the environment.
			$capture_exit->setValue( null, false );
			WP_CLI::set_logger( $logger );
		}
	}

	/** Run a command and decline its first question. Returns whether it asked one. */
	public function decline( callable $command ): bool {
		EchoedStdout::$declines = true;
		try {
			$this->run( $command );
			return false;
		} catch ( DeclinedQuestion $declined ) {
			return true;
		} finally {
			EchoedStdout::$declines = false;
		}
	}

	/** Fill the terminal's read buffer with answers. */
	private static function answer_questions(): void {
		if ( self::$answered ) {
			return;
		}
		self::$answered = true;
		stream_set_blocking( STDIN, false );
		$answers = stream_filter_append( STDIN, 'extrachill-cli.answered-stdin', STREAM_FILTER_READ );
		fgets( STDIN );
		stream_filter_remove( $answers );
		stream_set_blocking( STDIN, true );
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

	/** The whole output read as CSV, as a list of rows keyed by column. Every value is a string. */
	public function csv(): array {
		$file = fopen( 'php://memory', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory buffer.
		fwrite( $file, implode( "\n", $this->output ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory buffer.
		rewind( $file );
		$columns = fgetcsv( $file, null, ',', '"', '\\' );
		$rows    = array();
		$cells   = fgetcsv( $file, null, ',', '"', '\\' );
		while ( $cells ) {
			$rows[] = array_combine( $columns, $cells );
			$cells  = fgetcsv( $file, null, ',', '"', '\\' );
		}
		return $rows;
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
		while ( preg_match( '/^(.*?) \[y\/n\] /s', $echoed, $question ) ) {
			$this->questions[] = $question[1];
			$echoed            = substr( $echoed, strlen( $question[0] ) );
		}
		if ( '' !== $echoed ) {
			$this->output[] = preg_replace( '/\n$/', '', $echoed );
		}
	}
}
