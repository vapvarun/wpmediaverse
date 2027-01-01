<?php
/**
 * The Stats figures: downloads are counted, and no figure is older than the screen says.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\AdminAggregatesService;
use WPMediaVerse\Services\CacheService;

/**
 * AdminAggregatesService's engagement figures, and the badge a shared document carries.
 */
class StatsFreshnessTest extends WP_UnitTestCase {

	/**
	 * A cache that holds nothing and notes how long each figure asked to be kept.
	 */
	private function recorder(): CacheService {
		return new class() extends CacheService {
			/** @var array<string, int> */
			public array $kept = array();

			public function remember_persistent( string $key, callable $callback, int $ttl = DAY_IN_SECONDS ) {
				$this->kept[ $key ] = $ttl;
				return $callback();
			}
		};
	}

	public function test_downloads_are_totalled(): void {
		global $wpdb;
		$stats  = new AdminAggregatesService( $this->recorder() );
		$before = $stats->engagement_totals()['total_downloads'] ?? null;
		$this->assertIsInt( $before );

		$wpdb->replace(
			$wpdb->prefix . 'mvs_media_stats',
			array(
				'media_id'  => 987654,
				'downloads' => 7,
			)
		);
		$this->assertSame( $before + 7, $stats->engagement_totals()['total_downloads'] );
	}

	public function test_no_figure_is_kept_longer_than_the_screen_says(): void {
		$cache = $this->recorder();
		$stats = new AdminAggregatesService( $cache );
		$stats->engagement_totals();
		$stats->top_media_by_views();
		$stats->total_views();
		$stats->total_reactions();
		$stats->total_favorites();

		$this->assertCount( 5, $cache->kept );
		$this->assertSame( array( 5 * MINUTE_IN_SECONDS ), array_values( array_unique( $cache->kept ) ) );
	}

	public function test_a_private_document_reads_differently_to_each_reader(): void {
		$this->assertSame( 'Only the owner', Plugin::document_privacy_labels( 'owner' )['private'] );
		$this->assertSame( 'Shared with you', Plugin::document_privacy_labels( 'shared' )['private'] );
	}
}
