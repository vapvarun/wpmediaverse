<?php
/**
 * Security regressions found in the 2.5.1 release cycle.
 *
 * Both were found by the release security gate (Gate G) during the 2.5.1 cycle,
 * and both had existed for several releases:
 *
 * 1. GET /media/{id}/group answered for ANY id, to ANYONE. The route is public
 *    so a public gallery opens for a signed-out visitor, but the handler never
 *    asked can_view(), so walking the id space returned the title, description,
 *    owner, filename, tags and stats of every private and members-only item.
 * 2. MVS_CSS interpolated block CSS units into a <style> element with no
 *    allowlist, so an author-controlled "px} </style><script>..." executed for
 *    every visitor of a page using the block.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;

class SecurityRegressionTest extends WP_UnitTestCase {

	/** @var int */
	private int $owner;

	/** @var int */
	private int $other;

	public function set_up(): void {
		parent::set_up();

		global $wpdb;
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'mvs_media_index' ) ) ) {
			( new \WPMediaVerse\Core\Migrator() )->run();
		}

		$this->owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, fired to register routes in the test bootstrap.
		do_action( 'rest_api_init' );
	}

	private function repo() {
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
	}

	private function make( int $author, string $privacy ): int {
		return (int) $this->repo()->insert(
			array(
				'title'             => 'Group probe ' . $privacy,
				'post_author'       => $author,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => $privacy,
				'file_path'         => '2026/09/group-probe.jpg',
				'file_type'         => 'image/jpeg',
				'slug'              => 'group-probe-' . wp_generate_password( 10, false, false ),
			)
		);
	}

	private function group_request( int $id, int $viewer ) {
		wp_set_current_user( $viewer );

		return rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/media/' . $id . '/group' ) );
	}

	public function test_private_media_is_not_disclosed_to_anonymous_callers(): void {
		$id = $this->make( $this->owner, 'private' );

		$res = $this->group_request( $id, 0 );

		$this->assertSame( 404, $res->get_status(), 'Anonymous caller read a private item through /group.' );
		$this->assertStringNotContainsString( 'Group probe', wp_json_encode( $res->get_data() ) );
	}

	public function test_private_media_is_not_disclosed_to_another_member(): void {
		$id = $this->make( $this->owner, 'private' );

		$this->assertSame( 404, $this->group_request( $id, $this->other )->get_status() );
	}

	public function test_members_only_media_is_not_disclosed_to_anonymous_callers(): void {
		$id = $this->make( $this->owner, 'members' );

		$this->assertSame( 404, $this->group_request( $id, 0 )->get_status() );
	}

	public function test_the_owner_and_public_items_still_work(): void {
		$private = $this->make( $this->owner, 'private' );
		$public  = $this->make( $this->owner, 'public' );

		$this->assertSame( 200, $this->group_request( $private, $this->owner )->get_status() );
		$this->assertSame( 200, $this->group_request( $public, 0 )->get_status() );
	}

	public function test_block_css_units_cannot_break_out_of_the_style_element(): void {
		\WPMediaVerse\Blocks\MVS_CSS::add(
			'probe',
			array(
				'padding'      => array(
					'top'    => 1,
					'right'  => 1,
					'bottom' => 1,
					'left'   => 1,
				),
				'fontSize'     => 12,
				'paddingUnit'  => 'px} </style><script>alert(1)</script><style>x{',
				'fontSizeUnit' => 'px;} body{display:none} x{',
			)
		);

		$html = $this->block_css_output();

		$this->assertStringNotContainsStringIgnoringCase( '<script', $html );
		$this->assertSame( 0, substr_count( $html, '<' ) + substr_count( $html, '>' ), 'No angle bracket can reach the style element.' );
		$this->assertStringContainsString( 'padding: 1px 1px 1px 1px;', $html );
	}

	public function test_block_text_styles_cannot_add_rules(): void {
		$css = \WPMediaVerse\Blocks\MVS_CSS::generate(
			'probe-text',
			array(
				'fontFamily'    => 'a;} body{display:none!important} .x{',
				'fontWeight'    => '700;} body{display:none} x{',
				'textTransform' => 'uppercase;} body{background:url(https://evil.example/t.gif)} x{',
				'boxShadow'     => true,
				'shadowColor'   => 'red;} body{display:none} x{',
			)
		);

		$this->assertSame( 1, substr_count( (string) $css, '{' ), 'A block style value opened its own CSS rule (QA, 2.6.0).' );
		$this->assertSame( 1, substr_count( (string) $css, '}' ) );
		$this->assertStringNotContainsString( 'display:none', (string) $css );
		$this->assertStringNotContainsString( 'url(', (string) $css );
	}

	public function test_legitimate_text_styles_still_render(): void {
		$css = (string) \WPMediaVerse\Blocks\MVS_CSS::generate(
			'probe-text-ok',
			array(
				'fontFamily'    => 'var(--wp--preset--font-family--inter)',
				'fontWeight'    => '600',
				'textTransform' => 'uppercase',
				'boxShadow'     => true,
				'shadowColor'   => 'rgba(0, 0, 0, 0.2)',
			)
		);

		$this->assertStringContainsString( 'font-family: var(--wp--preset--font-family--inter);', $css );
		$this->assertStringContainsString( 'font-weight: 600;', $css );
		$this->assertStringContainsString( 'text-transform: uppercase;', $css );
		$this->assertStringContainsString( 'rgba(0, 0, 0, 0.2)', $css );
	}

	public function test_a_legitimate_unit_still_renders(): void {
		\WPMediaVerse\Blocks\MVS_CSS::add(
			'probe-legit',
			array(
				'fontSize'     => 2,
				'fontSizeUnit' => 'rem',
			)
		);

		$html = $this->block_css_output();

		$this->assertStringContainsString( 'font-size: 2rem;', $html );
	}

	/**
	 * A viewable album does not make its contents viewable.
	 *
	 * Found by the route-authority guard on its first run: a public album can
	 * hold a private item (add one, or flip a private album public - the
	 * privacy clamp only tightens), and every member was formatted and
	 * returned regardless.
	 */
	public function test_a_public_album_does_not_disclose_its_private_items(): void {
		$albums = \WPMediaVerse\Core\Plugin::container()->get( 'albums' );

		$public_media  = $this->make( $this->owner, 'public' );
		$private_media = $this->make( $this->owner, 'private' );

		$album = (int) $albums->create(
			$this->owner,
			array(
				'title'   => 'Holiday',
				'privacy' => 'public',
			)
		);
		// A public album still holding a private photo: the shape upgraded sites keep
		// (v40 never loosens) and the mvs_album_inherit_privacy escape hatch makes.
		// The 2.6.0 album rule would publish the photo, so switch it off here.
		add_filter( 'mvs_album_inherit_privacy', '__return_false' );
		$albums->add_items( $album, array( $public_media, $private_media ) );
		remove_filter( 'mvs_album_inherit_privacy', '__return_false' );

		wp_set_current_user( 0 );

		$items = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/albums/' . $album . '/items' ) );
		$body  = (string) wp_json_encode( $items->get_data() );

		$this->assertSame( 200, $items->get_status(), 'The public album itself should still open.' );
		$this->assertStringNotContainsString( 'Group probe private', $body, 'A private item leaked through the album items route.' );
		$this->assertCount( 1, (array) $items->get_data() );
		$this->assertSame( '1', (string) ( $items->get_headers()['X-WP-Total'] ?? '' ), 'The total counted items the caller cannot see.' );

		$single = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/albums/' . $album ) );
		$data   = (array) $single->get_data();

		$this->assertSame( 1, (int) ( $data['media_count'] ?? 0 ), 'media_count counted a hidden item.' );
		$this->assertNotContains( $private_media, (array) ( $data['items'] ?? array() ), 'The private item id was enumerable.' );

		wp_set_current_user( $this->owner );
		$owner_items = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/albums/' . $album . '/items' ) );
		$this->assertCount( 2, (array) $owner_items->get_data(), 'The owner should still see their own private item.' );
	}

	/**
	 * The CSS the block collector hands WordPress as inline style on its handle.
	 *
	 * @return string
	 */
	private function block_css_output(): string {
		wp_deregister_style( 'mvs-block-styles' );
		wp_dequeue_style( 'mvs-block-styles' );
		\WPMediaVerse\Blocks\MVS_CSS::output();
		return implode( "\n", (array) wp_styles()->get_data( 'mvs-block-styles', 'after' ) );
	}
}
