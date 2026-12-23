<?php
/**
 * Block registrar.
 *
 * Registers all Gutenberg blocks from the build directory.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers all WPMediaVerse Gutenberg blocks.
 */
class BlockRegistrar {

	/**
	 * Registered Gutenberg blocks.
	 *
	 * Stories live in the Pro plugin (engine, REST, admin, frontend
	 * block, and cleanup cron all live in WPMediaVerse Pro, gated by the
	 * `mvs_stories_enabled` option). Free ships no story block.
	 *
	 * @var string[]
	 */
	const BLOCKS = array(
		'media-upload',
		'media-grid',
		'media-player',
		'album-viewer',
		'media-stats',
		'explore-feed',
		'member-photos',
		'pdf-viewer',
	);

	/**
	 * Initialize block registration.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_filter( 'block_categories_all', array( $this, 'register_category' ) );
		add_filter( 'block_type_metadata', array( StandardAttributes::class, 'inject' ) );
		add_filter( 'render_block', array( StandardAttributes::class, 'mark_output' ), 10, 2 );
		MVS_CSS::init();
	}

	/**
	 * Register all blocks.
	 */
	public function register_blocks(): void {
		$build_dir = MVS_PLUGIN_DIR . 'build/blocks/';

		foreach ( self::BLOCKS as $block_name ) {
			$block_path = $build_dir . $block_name;

			if ( file_exists( $block_path . '/block.json' ) ) {
				register_block_type( $block_path );
			}
		}
	}

	/**
	 * Register custom block category.
	 *
	 * @param array $categories Existing categories.
	 * @return array
	 */
	public function register_category( array $categories ): array {
		array_unshift(
			$categories,
			array(
				'slug'  => 'wpmediaverse',
				'title' => __( 'MediaVerse', 'wpmediaverse' ),
				'icon'  => 'format-gallery',
			)
		);

		return $categories;
	}
}
