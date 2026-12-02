<?php
/**
 * Mirror image-block metadata into a model-readable text block.
 *
 * @package ExtraChillMcp
 */

declare( strict_types = 1 );

namespace ExtraChillMcp\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a JSON text block next to every image block this server returns.
 *
 * `extrachill/ability-call` hands mcp-adapter an image result whose `_meta`
 * carries the target ability's non-binary fields (URLs, dimensions, caption,
 * permalink, ...). The adapter (0.6.x and 0.7.x alike) turns that into a
 * single image content block with the fields on the block's `_meta`. MCP
 * clients do not show block `_meta` to the model, so the model saw the image
 * and nothing else: no CDN URL to hand to `datamachine/upload-media`, no
 * caption, no permalink.
 *
 * The adapter has no way for a tool to return more than one content block,
 * so this appends the text block at the REST boundary of this server's own
 * route, the same `rest_post_dispatch` seam the adapter uses for its session
 * header. It is generic: any image block with `_meta` gets the text block,
 * regardless of which ability produced it.
 */
final class ImageResultText {

	/**
	 * REST route of the Extra Chill MCP server (see McpServer).
	 */
	public const ROUTE = '/extrachill-mcp/v1/mcp';

	public function register(): void {
		add_filter( 'rest_post_dispatch', array( $this, 'filter_response' ), 10, 3 );
	}

	/**
	 * @param mixed            $response REST response.
	 * @param mixed            $server   REST server.
	 * @param \WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public function filter_response( $response, $server, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		if ( self::ROUTE !== untrailingslashit( $request->get_route() ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$response->set_data( self::is_list( $data ) ? array_map( array( self::class, 'add_text_blocks' ), $data ) : self::add_text_blocks( $data ) );

		return $response;
	}

	/**
	 * Append a JSON text block for each image block that carries `_meta`.
	 *
	 * Results that already contain a text block are left alone.
	 *
	 * @param mixed $message One JSON-RPC response message.
	 * @return mixed
	 */
	public static function add_text_blocks( $message ) {
		if ( ! is_array( $message ) || ! isset( $message['result']['content'] ) || ! is_array( $message['result']['content'] ) ) {
			return $message;
		}

		$content = $message['result']['content'];
		foreach ( $content as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? null ) ) {
				return $message;
			}
		}

		foreach ( $message['result']['content'] as $block ) {
			if ( ! is_array( $block ) || 'image' !== ( $block['type'] ?? null ) || ! is_array( $block['_meta'] ?? null ) || array() === $block['_meta'] ) {
				continue;
			}

			$text = wp_json_encode( $block['_meta'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( false === $text ) {
				continue;
			}

			$content[] = array(
				'type' => 'text',
				'text' => $text,
			);
		}

		$message['result']['content'] = $content;

		return $message;
	}

	/**
	 * @param array<mixed> $data
	 */
	private static function is_list( array $data ): bool {
		return array() !== $data && array_keys( $data ) === range( 0, count( $data ) - 1 );
	}
}
