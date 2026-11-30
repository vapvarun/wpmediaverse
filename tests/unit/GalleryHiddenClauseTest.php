<?php
/**
 * The gallery-hiding clause costs nothing on a site without galleries.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class GalleryHiddenClauseTest extends WP_UnitTestCase {

	/**
	 * No gallery on the site: every grid and its count run without the multi-join subquery.
	 */
	public function test_no_gallery_means_no_subquery(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}mvs_media_meta WHERE meta_key = 'media_group'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		list( $sql, $params ) = Plugin::container()->get( 'media_repository' )->gallery_hidden_clause( 'm' );

		$this->assertSame( '1 = 1', $sql );
		$this->assertSame( array(), $params );
	}

	/**
	 * One gallery on the site: the members behind the cover are still hidden.
	 */
	public function test_a_gallery_still_hides_its_later_members(): void {
		$repo = Plugin::container()->get( 'media_repository' );
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$a    = $repo->insert(
			array(
				'title'       => 'Cover',
				'post_author' => $user,
				'media_type'  => 'image',
			)
		);
		$b    = $repo->insert(
			array(
				'title'       => 'Second',
				'post_author' => $user,
				'media_type'  => 'image',
			)
		);
		foreach ( array( $a => 0, $b => 1 ) as $id => $pos ) {
			$repo->set( $id, 'media_group', 'g-test' );
			$repo->set( $id, 'group_position', (string) $pos );
		}

		list( $sql ) = $repo->gallery_hidden_clause( 'm' );

		$this->assertStringContainsString( 'NOT IN', $sql );
	}
}
