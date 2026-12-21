<?php
/**
 * [mvs_gallery] can ask for a layout it cannot draw itself.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

/**
 *
 * The grid path could filter by tag, category, type and author but only ever
 * drew one layout; the platform layouts could draw four but accepted no
 * filter. This pins the seam that joins them: Free offers a slug it does not
 * recognise to `mvs_gallery_layout_html`, and treats markup coming back as
 * "handled".
 *
 * Free deliberately does NOT look up which slugs exist - Pro's MODES map is
 * private - so these assert the ask-and-see behaviour, including that an
 * unknown slug degrades to the grid instead of erroring.
 */
class GalleryLayoutSeamTest extends WP_UnitTestCase {

	/** @var array<int, array{layout: string, args: array}> */
	private array $calls = array();

	private ?string $answer = null;

	public function set_up(): void {
		parent::set_up();

		$this->calls  = array();
		$this->answer = null;

		add_filter(
			'mvs_gallery_layout_html',
			function ( $html, $layout, $args ) {
				$this->calls[] = array(
					'layout' => $layout,
					'args'   => $args,
				);

				return null === $this->answer ? $html : $this->answer;
			},
			10,
			3
		);
	}

	/**
	 * A slug Free draws itself never reaches the seam.
	 */
	public function test_a_core_layout_is_not_offered_to_an_extension(): void {
		foreach ( array( 'grid', 'masonry', 'list', 'square', 'original' ) as $core ) {
			$this->calls = array();

			do_shortcode( '[mvs_gallery layout="' . $core . '"]' );

			$this->assertSame(
				array(),
				$this->calls,
				"'{$core}' is a layout Free renders; it must not be offered out."
			);
		}
	}

	/**
	 * A slug Free does not know IS offered, with the resolved query args.
	 */
	public function test_an_unknown_layout_is_offered_with_the_query_args(): void {
		do_shortcode( '[mvs_gallery layout="flickr" tag="nature" category="travel"]' );

		$this->assertCount( 1, $this->calls, 'The seam was not offered the unknown layout.' );
		$this->assertSame( 'flickr', $this->calls[0]['layout'] );
		$this->assertSame( 'nature', $this->calls[0]['args']['tag'] );
		$this->assertSame( 'travel', $this->calls[0]['args']['category'] );
	}

	/**
	 * Markup returned by an extension short-circuits Free's own grid.
	 */
	public function test_returned_markup_replaces_the_grid(): void {
		$this->answer = '<div id="rendered-by-an-extension"></div>';

		$out = do_shortcode( '[mvs_gallery layout="flickr"]' );

		$this->assertStringContainsString( 'rendered-by-an-extension', $out );
		$this->assertStringNotContainsString( 'mvs-media-grid', $out, "Free's grid rendered as well as the extension's." );
	}

	/**
	 * THE DEGRADE PATH. Nobody answers, so the owner gets the grid - not an
	 * error and not an empty page, which is what a typo should cost.
	 */
	public function test_an_unanswered_layout_falls_back_to_the_grid(): void {
		$this->answer = null;

		$out = do_shortcode( '[mvs_gallery layout="not-a-real-layout"]' );

		$this->assertCount( 1, $this->calls, 'It should still have been offered.' );
		$this->assertStringContainsString( 'mvs-media-grid', $out, 'An unanswered layout did not fall back to the grid.' );
	}

	/**
	 * No layout asks for the site's layout (owner, 2026-12-16): the gallery is
	 * offered with '' so Pro can draw its feed layout, and unanswered it is
	 * still Free's grid (Basecamp 10594411844).
	 */
	public function test_no_layout_attribute_asks_for_the_site_layout(): void {
		$out = do_shortcode( '[mvs_gallery]' );

		$this->assertCount( 1, $this->calls, 'An unscoped gallery must be offered for the site layout.' );
		$this->assertSame( '', $this->calls[0]['layout'] );
		$this->assertStringContainsString( 'mvs-media-grid', $out, 'Unanswered, the gallery is the grid.' );
	}

	/**
	 * A gallery scoped to an author is never handed to a layout that would draw
	 * the whole library instead.
	 */
	public function test_a_profile_gallery_is_not_offered_for_the_site_layout(): void {
		$user = self::factory()->user->create();

		do_shortcode( '[mvs_gallery user_id="' . $user . '"]' );

		$this->assertSame( array(), $this->calls, 'A profile gallery would have listed everything.' );
	}

	/**
	 * A type gallery follows the site layout and carries its type, which every Pro
	 * feed layout applies (Free 9c9d12d6, Pro 903fa358, 2.8.2).
	 */
	public function test_a_type_gallery_is_offered_with_its_type(): void {
		do_shortcode( '[mvs_gallery type="video"]' );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( '', $this->calls[0]['layout'] );
		$this->assertSame( 'video', $this->calls[0]['args']['mediaType'] );
	}

	/**
	 * The block answers like the shortcode: one renderer, one rule.
	 */
	public function test_the_block_is_offered_like_the_shortcode(): void {
		$this->answer = '<div id="rendered-by-an-extension"></div>';

		$out = do_blocks( '<!-- wp:mvs/media-grid /-->' );

		$this->assertCount( 1, $this->calls );
		$this->assertStringContainsString( 'rendered-by-an-extension', $out );
	}
}
