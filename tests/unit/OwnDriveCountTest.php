<?php
/**
 * The My documents count is the My documents list (card 10638555680).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

class OwnDriveCountTest extends \WP_UnitTestCase {

	public function test_a_document_on_another_drive_is_not_counted_as_the_members_own(): void {
		$repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$member = self::factory()->user->create();
		foreach ( array( array( 'user', $member ), array( 'user', $member ), array( 'space', 7 ) ) as $i => $drive ) {
			$repo->insert(
				array(
					'title'       => 'Doc ' . $i,
					'post_author' => $member,
					'status'      => 'publish',
					'media_type'  => 'document',
					'file_type'   => 'application/pdf',
					'drive_type'  => $drive[0],
					'drive_id'    => $drive[1],
				)
			);
		}
		$listed = $repo->drive_documents(
			array(
				'author'     => $member,
				'any_folder' => true,
			)
		);
		$this->assertSame( 2, (int) $listed['total'] );
		$this->assertSame(
			2,
			$repo->count_documents(
				false,
				array(
					'drive'  => $member,
					'status' => 'publish',
				)
			)
		);
		$this->assertSame(
			3,
			$repo->count_documents(
				false,
				array(
					'author' => $member,
					'status' => 'publish',
				)
			)
		);
	}
}
