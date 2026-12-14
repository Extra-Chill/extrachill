<?php
// phpcs:ignoreFile WordPress.Files.FileName -- Composer PSR-4 class filename.
/**
 * Shop Stripe Payment Method Domain backfill command.
 *
 * @package ExtraChill\CLI\Commands\Shop
 */

namespace ExtraChill\CLI\Commands\Shop;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Manage Shop wallet domains. */
class PaymentDomainsCommand extends ShopCommandBase {
	/**
	 * Register the configured wallet domains for every charges-enabled seller.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill shop payment-domains backfill --url=shop.extrachill.com --user=1
	 */
	public function backfill() {
		$result = $this->run( 'extrachill/shop-backfill-payment-domains' );
		foreach ( $result['errors'] as $error ) {
			WP_CLI::warning( $error );
		}
		$message = sprintf( '%d accounts registered; %d skipped (charges disabled).', $result['registered'], $result['skipped'] );
		if ( $result['errors'] ) {
			WP_CLI::error( $message . ' Some accounts failed; rerun after resolving the errors.' );
		}
		WP_CLI::success( $message );
	}
}
