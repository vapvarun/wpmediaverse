<?php
/**
 * One answer to "may this item be seen by everyone, and so live on a CDN".
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * PrivacyService::is_open_to_all() and StorageService::is_cloud_eligible().
 */
class OpenToAllRuleTest extends WP_UnitTestCase {

	private function item( array $over = array() ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array_merge(
				array(
					'title'             => 'Rule ' . wp_generate_password( 5, false ),
					'post_author'       => 1,
					'status'            => 'publish',
					'privacy'           => 'public',
					'moderation_status' => 'approved',
					'media_type'        => 'image',
					'file_type'         => 'image/jpeg',
					'file_path'         => '2026/11/rule.jpg',
				),
				$over
			)
		);
	}

	public function test_only_public_published_approved_is_open_to_all(): void {
		$privacy = Plugin::container()->get( 'privacy' );

		$this->assertTrue( $privacy->is_open_to_all( $this->item() ) );
		$this->assertFalse( $privacy->is_open_to_all( $this->item( array( 'privacy' => 'members' ) ) ) );
		$this->assertFalse( $privacy->is_open_to_all( $this->item( array( 'status' => 'draft' ) ) ) );
		$this->assertFalse( $privacy->is_open_to_all( $this->item( array( 'moderation_status' => 'pending' ) ) ) );
		$this->assertFalse( $privacy->is_open_to_all( $this->item( array( 'moderation_status' => 'flagged' ) ) ) );
		$this->assertFalse( $privacy->is_open_to_all( $this->item( array( 'moderation_status' => 'rejected' ) ) ) );
	}

	public function test_the_cloud_follows_the_rule_and_a_private_bucket_opt_in_never_admits_held_items(): void {
		$storage = Plugin::container()->get( 'storage' );
		$members = $this->item( array( 'privacy' => 'members' ) );
		$held    = $this->item(
			array(
				'privacy'           => 'members',
				'moderation_status' => 'pending',
			)
		);

		$this->assertTrue( $storage->is_cloud_eligible( $this->item() ) );
		$this->assertFalse( $storage->is_cloud_eligible( $members ), 'Narrower than public stays on the server by default.' );

		add_filter( 'mvs_cloudops_allow_non_public_to_cloud', '__return_true' );
		$this->assertTrue( $storage->is_cloud_eligible( $members ), 'An owner with a private bucket can opt in.' );
		$this->assertFalse( $storage->is_cloud_eligible( $held ), 'A held item never goes up, whatever the owner allows.' );
		remove_filter( 'mvs_cloudops_allow_non_public_to_cloud', '__return_true' );
	}

	public function test_an_album_cover_is_picked_only_from_items_open_to_all(): void {
		global $wpdb;
		$repo    = Plugin::container()->get( 'media_repository' );
		$album   = (int) wp_insert_post(
			array(
				'post_type'   => 'mvs_album',
				'post_status' => 'publish',
				'post_title'  => 'Cover rule',
			)
		);
		$friends = $this->item( array( 'privacy' => 'friends' ) );
		$held    = $this->item( array( 'moderation_status' => 'pending' ) );
		$open    = $this->item();
		foreach ( array( $friends, $held, $open ) as $position => $media_id ) {
			$wpdb->insert(
				$wpdb->prefix . 'mvs_album_items',
				array(
					'album_id' => $album,
					'media_id' => $media_id,
					'position' => $position,
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$rows = $repo->album_items(
			$album,
			array(
				'open_to_all' => true,
				'limit'       => 1,
			)
		);

		$this->assertSame( $open, (int) $rows[0]['media_id'], 'The first item is friends-only and the second is held: the cover is the open one.' );
		$this->assertCount( 3, $repo->album_items( $album ), 'Without the option the list is unchanged.' );
	}
}
