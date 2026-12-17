<?php
/**
 * Run the ticket regression suite through Homeboy's standalone PHP route.
 *
 * @package ExtraChillShop
 */

$extension = getenv( 'HOMEBOY_EXTENSION_PATH' );
$phpunit   = $extension ? $extension . '/vendor/bin/phpunit' : '';
if ( ! is_file( $phpunit ) ) {
	fwrite( STDERR, "Set HOMEBOY_EXTENSION_PATH to the WordPress extension with PHPUnit installed.\n" );
	exit( 1 );
}

passthru(
	escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $phpunit ) .
	' --do-not-cache-result --configuration ' . escapeshellarg( dirname( __DIR__ ) . '/phpunit.xml.dist' ) .
	' ' . escapeshellarg( __DIR__ . '/TicketTest.php' ),
	$status
);
exit( $status );
