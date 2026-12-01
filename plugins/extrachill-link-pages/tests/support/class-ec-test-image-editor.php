<?php
/**
 * Image editor test double used by the wp_get_image_editor() stub.
 *
 * @package ExtraChillLinkPages
 */

/** Records resize and save calls; save writes a small marker file. */
class EC_Test_Image_Editor {
	/**
	 * Loaded file path.
	 *
	 * @var string
	 */
	private $file;

	/**
	 * Requested size.
	 *
	 * @var array<int, mixed>
	 */
	private $size = array();

	public function __construct( $file ) {
		$this->file = $file;
	}

	public function get_size() {
		$size = $GLOBALS['ec_test']['image_editor_size'] ?? array( 1200, 630 );
		if ( ! $this->size ) {
			$this->size = array( $size[0], $size[1], false );
		}
		return array(
			'width'  => $size[0],
			'height' => $size[1],
		);
	}

	public function resize( $width, $height, $crop = false ) {
		$this->size                                     = array( $width, $height, $crop );
		$GLOBALS['ec_test']['image_editor']['resize'][] = array( $this->file, $width, $height, $crop );
		return true;
	}

	public function save( $path, $mime = null ) {
		file_put_contents( $path, ( $this->size[2] ? 'resized:' : 'original:' ) . $this->size[0] . 'x' . $this->size[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test double.
		$GLOBALS['ec_test']['image_editor']['save'][] = array( $path, $mime );
		return array(
			'path'      => $path,
			'file'      => basename( $path ),
			'width'     => $this->size[0],
			'height'    => $this->size[1],
			'mime-type' => $mime,
		);
	}
}
