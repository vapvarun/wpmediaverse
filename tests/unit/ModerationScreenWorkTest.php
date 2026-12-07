<?php
/**
 * The Moderation screen opens where the work is, shows reasons as words, and can take reported media down.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\ModerationQueue;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Social\ReportService;

/**
 * ModerationQueue::default_tab(), ReportService::reason_label() and take_down().
 */
class ModerationScreenWorkTest extends WP_UnitTestCase {

	public function test_the_screen_opens_on_the_tab_with_work(): void {
		$tabs = array(
			'pending'      => array( 'count' => 0 ),
			'resolved'     => array( 'count' => 9 ),
			'user-reports' => array( 'count' => 3 ),
		);
		$this->assertSame( 'user-reports', ModerationQueue::default_tab( $tabs ), 'The badge says 3 but the screen opens on an empty tab.' );

		$tabs['user-reports']['count'] = 0;
		$this->assertSame( 'pending', ModerationQueue::default_tab( $tabs ) );
	}

	public function test_a_reason_shows_as_its_label(): void {
		$this->assertSame( 'Copyright infringement', ReportService::reason_label( 'copyright' ) );
		$this->assertSame( 'legacy-value', ReportService::reason_label( 'legacy-value' ) );
	}

	public function test_take_down_trashes_the_media_and_resolves_every_report_on_it(): void {
		$repo     = Plugin::container()->get( 'media_repository' );
		$reports  = Plugin::container()->get( 'reports' );
		$owner    = self::factory()->user->create();
		$media_id = (int) $repo->insert(
			array(
				'title'       => 'Take down',
				'slug'        => 'take-down-' . wp_rand( 100000, 999999 ),
				'post_author' => $owner,
				'status'      => 'publish',
				'privacy'     => 'public',
				'media_type'  => 'image',
				'file_path'   => '2026/12/takedown.jpg',
			)
		);
		$first  = $reports->report( self::factory()->user->create(), 'media', $media_id, 'copyright', 'My photo.' );
		$second = $reports->report( self::factory()->user->create(), 'media', $media_id, 'spam' );
		$this->assertIsInt( $first );

		$this->assertTrue( $reports->take_down( (int) $first ) );

		$this->assertSame( 'trash', (string) $repo->get( $media_id, 'status' ) );
		$this->assertSame( 0, $reports->count_by_status( 'pending' ), 'Reports on removed media stayed open.' );
		$this->assertIsInt( $second );
	}
}
