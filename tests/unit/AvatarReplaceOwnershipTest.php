<?php
/**
 * Replacing or removing an avatar deletes the old file only when it is the member's own attachment on this site.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Services\ProfileService;

/**
 * Fails on the old code: upload_avatar() deleted whatever attachment the avatar meta named.
 */
class AvatarReplaceOwnershipTest extends WP_UnitTestCase {

	public function test_only_the_members_own_attachment_is_deleted(): void {
		$member = self::factory()->user->create();
		$owner  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$theirs = self::factory()->attachment->create( array( 'post_author' => $owner ) );
		$page   = self::factory()->post->create( array( 'post_author' => $member ) );
		$own    = self::factory()->attachment->create( array( 'post_author' => $member ) );

		$this->assertFalse( ProfileService::delete_avatar_file( $theirs, $member ) );
		$this->assertNotNull( get_post( $theirs ), 'Someone else\'s file stays.' );
		$this->assertFalse( ProfileService::delete_avatar_file( $page, $member ) );
		$this->assertNotNull( get_post( $page ), 'Only an attachment can be an avatar file.' );
		$this->assertFalse( ProfileService::delete_avatar_file( 0, $member ) );
		$this->assertTrue( ProfileService::delete_avatar_file( $own, $member ) );
		$this->assertNull( get_post( $own ) );
	}

	public function test_removing_an_avatar_that_names_someone_elses_file_keeps_the_file(): void {
		$member = self::factory()->user->create();
		$theirs = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_update_post(
			array(
				'ID'          => $theirs,
				'post_author' => self::factory()->user->create(),
			)
		);
		update_user_meta( $member, ProfileService::AVATAR_META_KEY, $theirs );

		$this->assertTrue( \WPMediaVerse\Core\Plugin::container()->get( 'profile' )->delete_avatar( $member ) );
		$this->assertNotNull( get_post( $theirs ) );
		$this->assertSame( '', get_user_meta( $member, ProfileService::AVATAR_META_KEY, true ) );
	}
}
