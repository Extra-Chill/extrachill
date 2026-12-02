<?php
/**
 * Tests for ImageResultText: image results reach the model with their fields.
 *
 * An MCP client shows the model content blocks, not block `_meta`. These
 * tests prove a `tools/call` image result leaving this server's route holds
 * the image block plus a text block with the target ability's fields as
 * JSON, built from the same `extrachill/ability-call` result the adapter
 * receives.
 *
 * @package ExtraChillMcp\Tests
 */

declare( strict_types = 1 );

use ExtraChillMcp\Abilities\NetworkAbilityCall;
use ExtraChillMcp\Server\ImageResultText;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * @group extrachill-mcp
 * @group mcp-server
 */
class ImageResultTextTest extends WP_UnitTestCase {

	private ImageResultText $filter;

	public function set_up(): void {
		parent::set_up();
		$this->filter = new ImageResultText();
	}

	/**
	 * The JSON-RPC message the adapter would emit for an image tool result:
	 * one image block with the result's `_meta` on it.
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	private function image_message( array $meta, int $id = 1 ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => array(
				'content' => array(
					array(
						'type'     => 'image',
						'data'     => 'iVBORw0KGgo=',
						'mimeType' => 'image/png',
						'_meta'    => $meta,
					),
				),
				'isError' => false,
			),
		);
	}

	/**
	 * @param mixed $data
	 */
	private function dispatch( $data, string $route = ImageResultText::ROUTE ) {
		$response = new WP_REST_Response( $data, 200 );
		$request  = new WP_REST_Request( 'POST', $route );

		return $this->filter->filter_response( $response, rest_get_server(), $request )->get_data();
	}

	/**
	 * @param array<string,mixed> $message
	 * @return array<string,mixed>
	 */
	private function decoded_text_block( array $message ): array {
		$content = $message['result']['content'];
		$this->assertCount( 2, $content );
		$this->assertSame( 'image', $content[0]['type'] );
		$this->assertSame( 'text', $content[1]['type'] );

		$decoded = json_decode( $content[1]['text'], true );
		$this->assertIsArray( $decoded );

		return $decoded;
	}

	public function test_registers_on_rest_post_dispatch(): void {
		$this->filter->register();

		$this->assertSame( 10, has_filter( 'rest_post_dispatch', array( $this->filter, 'filter_response' ) ) );

		remove_filter( 'rest_post_dispatch', array( $this->filter, 'filter_response' ), 10 );
	}

	public function test_ability_call_image_result_gains_a_text_block_with_the_url(): void {
		// Exercise NetworkAbilityCall's own result formatting without the
		// network stub: installing it here would leak the stub's globals into
		// NetworkAbilityAbsenceTest, which must see them genuinely absent.
		$call   = new NetworkAbilityCall( new \ExtraChillMcp\Access() );
		$format = new ReflectionMethod( $call, 'format_result' );
		$format->setAccessible( true );

		$result = $format->invoke(
			$call,
			array(
				'name'   => 'vendor/some-image',
				'site'   => 'main',
				'result' => array(
					'type'         => 'image',
					'mimeType'     => 'image/jpeg',
					'image_base64' => 'iVBORw0KGgo=',
					'url'          => 'https://cdn.example.test/flyer.jpg',
					'final_url'    => 'https://cdn.example.test/flyer.jpg?x=1',
					'width'        => 1080,
					'height'       => 1350,
					'slide'        => 1,
					'slide_count'  => 2,
					'permalink'    => 'https://www.example.test/p/abc/',
					'caption'      => 'Doors at 7',
					'username'     => 'somevenue',
					'media_type'   => 'CAROUSEL_ALBUM',
				),
			),
			'vendor/some-image'
		);
		$this->assertIsArray( $result );
		$this->assertSame( 'image', $result['type'] );

		// What the adapter's image branch emits for that result.
		$message = $this->dispatch( $this->image_message( $result['_meta'] ) );
		$fields  = $this->decoded_text_block( $message );

		$this->assertSame( 'https://cdn.example.test/flyer.jpg', $fields['url'] );
		$this->assertSame( 'https://cdn.example.test/flyer.jpg?x=1', $fields['final_url'] );
		$this->assertSame( 1080, $fields['width'] );
		$this->assertSame( 1350, $fields['height'] );
		$this->assertSame( 'Doors at 7', $fields['caption'] );
		$this->assertSame( 'somevenue', $fields['username'] );
		$this->assertSame( 'https://www.example.test/p/abc/', $fields['permalink'] );
		$this->assertSame( 1, $fields['slide'] );
		$this->assertSame( 2, $fields['slide_count'] );
		$this->assertSame( 'CAROUSEL_ALBUM', $fields['media_type'] );
		$this->assertSame( 'vendor/some-image', $fields['name'] );
		$this->assertSame( 'main', $fields['site'] );
		$this->assertArrayNotHasKey( 'image_base64', $fields );
		$this->assertStringNotContainsString( 'iVBORw0KGgo=', $message['result']['content'][1]['text'] );
	}

	public function test_batch_responses_get_a_text_block_per_image_result(): void {
		$data = $this->dispatch(
			array(
				$this->image_message( array( 'url' => 'https://a.test/1.png' ), 1 ),
				$this->image_message( array( 'url' => 'https://a.test/2.png' ), 2 ),
			)
		);

		$this->assertSame( 'https://a.test/1.png', $this->decoded_text_block( $data[0] )['url'] );
		$this->assertSame( 'https://a.test/2.png', $this->decoded_text_block( $data[1] )['url'] );
	}

	public function test_other_routes_are_untouched(): void {
		$message = $this->image_message( array( 'url' => 'https://a.test/1.png' ) );

		$this->assertSame( $message, $this->dispatch( $message, '/some-other/v1/mcp' ) );
	}

	public function test_image_without_meta_and_text_results_are_untouched(): void {
		$bare = $this->image_message( array() );
		unset( $bare['result']['content'][0]['_meta'] );
		$this->assertSame( $bare, $this->dispatch( $bare ) );

		$text = array(
			'jsonrpc' => '2.0',
			'id'      => 3,
			'result'  => array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => '{"ok":true}',
					),
				),
			),
		);
		$this->assertSame( $text, $this->dispatch( $text ) );

		$error = array(
			'jsonrpc' => '2.0',
			'id'      => 4,
			'error'   => array(
				'code'    => -32602,
				'message' => 'bad',
			),
		);
		$this->assertSame( $error, $this->dispatch( $error ) );
	}
}
