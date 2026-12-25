<?php
/**
 * Every Shop-owned ability declares a closed input schema.
 *
 * @package ExtraChillShop
 */

/** Contract: Shop ability input schemas are objects with additionalProperties false. */
final class AbilityInputSchemaTest extends WP_UnitTestCase {

	/**
	 * Registered abilities whose callback is Shop code.
	 *
	 * @return array<string,WP_Ability> By ability name.
	 */
	private function shop_abilities(): array {
		$execute = new ReflectionProperty( WP_Ability::class, 'execute_callback' );
		$plugin  = wp_normalize_path( realpath( EXTRACHILL_SHOP_PLUGIN_DIR ) . '/' );
		$shop    = array();
		foreach ( wp_get_abilities() as $ability ) {
			$source = ( new ReflectionFunction( Closure::fromCallable( $execute->getValue( $ability ) ) ) )->getFileName();
			if ( $source && str_starts_with( wp_normalize_path( (string) realpath( $source ) ), $plugin ) ) {
				$shop[ $ability->get_name() ] = $ability;
			}
		}
		return $shop;
	}

	public function test_every_shop_ability_input_schema_is_closed(): void {
		$abilities = $this->shop_abilities();

		$this->assertGreaterThanOrEqual( 29, count( $abilities ) );
		foreach ( array( 'extrachill/shop-create-product', 'extrachill/shop-select-seller', 'extrachill/shop-replay-webhook', 'extrachill/start-ticket-checkout' ) as $known ) {
			$this->assertArrayHasKey( $known, $abilities );
		}

		foreach ( $abilities as $name => $ability ) {
			$schema = $ability->get_input_schema();
			$this->assertNotSame( array(), $schema, $name . ' declares an input schema.' );
			$this->assertSame( 'object', $schema['type'] ?? null, $name . ' input schema is an object.' );
			$this->assertArrayHasKey( 'additionalProperties', $schema, $name . ' declares additionalProperties.' );
			$this->assertFalse( $schema['additionalProperties'], $name . ' input schema is closed.' );
			foreach ( $schema['required'] ?? array() as $required ) {
				$this->assertArrayHasKey( $required, $schema['properties'] ?? array(), $name . ' declares required property ' . $required . '.' );
			}
		}
	}

	/** Every ability written in Shop source is registered, so the check above sees it. */
	public function test_every_ability_in_source_is_registered(): void {
		$declared = array();
		$files    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				preg_match_all( "/wp_register_ability\(\s*'([^']+)'/", (string) file_get_contents( $file->getPathname() ), $matches ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin source.
				$declared = array_merge( $declared, $matches[1] );
			}
		}
		$this->assertNotSame( array(), $declared );
		$this->assertSame( array(), array_values( array_diff( $declared, array_keys( $this->shop_abilities() ) ) ) );
	}

	/**
	 * The shop manager creates products with `status: 'draft'`; the closed
	 * create schema must keep accepting it.
	 */
	public function test_create_product_accepts_the_draft_status_the_shop_manager_sends(): void {
		$status = wp_get_ability( 'extrachill/shop-create-product' )->get_input_schema()['properties']['status'] ?? null;

		$this->assertIsArray( $status );
		$this->assertSame( array( 'draft' ), $status['enum'] );
	}
}
