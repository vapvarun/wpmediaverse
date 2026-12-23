<?php
/**
 * A profile's post count matches its grid: a multi-photo post counts once.
 *
 * The profile answer (app header), the website profile and the BuddyPress tab
 * counted every photo of a multi-photo post, while the grids show one tile.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class ProfilePostCountTest extends WP_UnitTestCase {

	private int $author;

	private function add( string $title, ?string $group = null, int $pos = 0 ): void {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'title'             => $title,
				'post_author'       => $this->author,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'public',
			)
		);
		if ( $group ) {
			$repo->set( $id, 'media_group', $group );
			$repo->set( $id, 'group_position', $pos );
		}
	}

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		$group        = 'grp_trip_' . uniqid();
		$this->add( 'Harbour at dawn', $group, 0 );
		$this->add( 'Fishing boats', $group, 1 );
		$this->add( 'Lighthouse', $group, 2 );
		$this->add( 'Market stall' );
		do_action( 'rest_api_init' );
		wp_set_current_user( $this->author );
	}

	public function test_profile_count_matches_the_grid(): void {
		$profile = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/users/' . $this->author ) )->get_data();
		$grid    = new WP_REST_Request( 'GET', '/mvs/v1/me/media' );
		$grid->set_query_params( array( 'group_covers' => 1, 'per_page' => 30 ) );
		$total = (int) ( rest_do_request( $grid )->get_headers()['X-WP-Total'] ?? -1 );

		$this->assertSame( 2, $total, 'Grid: one tile for the 3-photo post, one for the single photo.' );
		$this->assertSame( $total, (int) $profile['media_count'] );
	}

	public function test_repository_counts_a_multi_photo_post_once_when_asked(): void {
		$repo = Plugin::container()->get( 'media_repository' );
		$this->assertSame( 4, $repo->count_visible_by_author( $this->author ), 'Every photo, the default.' );
		$this->assertSame( 2, $repo->count_visible_by_author( $this->author, null, array( 'exclude_non_cover_group' => true ) ) );
	}
}
