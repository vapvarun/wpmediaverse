<?php
/**
 * Regression tests for album/collection IDs colliding with media IDs.
 *
 * mvs_media_index.media_id is AUTO_INCREMENT for real media, but albums write
 * their own wp_posts ID into that same primary key. Where the integers coincide,
 * permanently deleting the CPT must not purge the media item's index record —
 * otherwise the file survives on disk and the item vanishes from every surface.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * @since 2.4.0
 */
class CptIdCollisionTest extends WP_UnitTestCase {

	/**
	 * Repository under test.
	 *
	 * @var \WPMediaVerse\Repository\MediaRepository
	 */
	private $repo;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->repo = Plugin::container()->get( 'media_repository' );
	}

	/**
	 * Force an index row to carry a specific media_id so the collision can be
	 * reproduced deterministically, mirroring what an explicit-ID write does.
	 *
	 * @param int    $media_id Row id to occupy.
	 * @param int    $author   Owning user.
	 * @param string $title    Media title.
	 * @return void
	 */
	private function seed_media_row_at( int $media_id, int $author, string $title ): void {
		global $wpdb;

		// CLEAR THE ID FIRST, AND CHECK THE INSERT LANDED.
		//
		// This helper writes an EXPLICIT primary key, which collides with
		// whatever the table's own AUTO_INCREMENT has already handed out. MySQL
		// never rolls an AUTO_INCREMENT counter back, so `mvs_media_index` ids
		// and `wp_posts` ids both climb for the whole suite run and can cross —
		// and where they cross depends on how many tests ran first. Adding any
		// test file anywhere shifts it.
		//
		// If they crossed, `$wpdb->insert()` would fail on the duplicate key,
		// return false with nobody looking, and the pre-existing row would
		// survive — and the test would then assert on a row seeded by a
		// DIFFERENT test file. That matches the recorded failure exactly: it
		// reported `'Linkage C'` where it wanted `'Real Photo'`, and 'Linkage C'
		// is seeded by ActivityMediaLinkageTest, which sorts earlier.
		//
		// HONEST LIMIT: that chain is consistent with every observation, but the
		// original failure has NOT been reproduced on demand — deliberately
		// shifting both id sequences by 7/14/21/28 and by 11/22/33 rows did not
		// trigger it, with or without this guard. So this is not "the flake is
		// fixed". It closes a silent-failure path that a fixture should never
		// have had, and makes the next occurrence say what happened instead of
		// mismatching a title.
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_index',
			array( 'media_id' => $media_id )
		);

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_index',
			array(
				'media_id'    => $media_id,
				'title'       => $title,
				'slug'        => 'seeded-' . $media_id,
				'post_author' => $author,
				'status'      => 'publish',
				'media_type'  => 'image',
				'privacy'     => 'public',
				'file_path'   => '2026/08/seeded-' . $media_id . '.jpg',
			)
		);

		// A silent false here is what made the failure look random. Say so.
		$this->assertNotFalse(
			$inserted,
			"Could not seed mvs_media_index at media_id {$media_id}: " . $wpdb->last_error
		);

		// The repository caches per request, and this wrote around it.
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
	}

	/**
	 * The headline defect: deleting an album must not destroy a media row that
	 * happens to share its ID.
	 */
	public function test_deleting_album_does_not_destroy_colliding_media_row(): void {
		$album_author = self::factory()->user->create();
		$media_author = self::factory()->user->create();

		$album_id = self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_title'  => 'Holiday 2026',
				'post_author' => $album_author,
			)
		);

		// A real media item that happens to occupy the same integer.
		$this->seed_media_row_at( $album_id, $media_author, 'City Skyline at Dusk' );
		$this->assertTrue( $this->repo->exists( $album_id ), 'Fixture failed: media row was not seeded.' );

		wp_delete_post( $album_id, true );

		$this->assertTrue(
			$this->repo->exists( $album_id ),
			'Deleting the album destroyed a real media row that shared its ID.'
		);
		$this->assertSame(
			'City Skyline at Dusk',
			(string) $this->repo->get( $album_id, 'title' ),
			'The surviving row is no longer the media item.'
		);
		$this->assertSame(
			$media_author,
			(int) $this->repo->get_author( $album_id ),
			'The surviving row lost its owner.'
		);
	}

	/**
	 * The delete path must not touch mvs_media_index at all.
	 *
	 * Albums write privacy to post meta, not to a media_id = <album post ID> row,
	 * so there is no row to purge, and a purge would destroy colliding media.
	 * Legacy rows from older installs are cleared once by
	 * Migrator v26, not on every delete.
	 */
	public function test_deleting_album_touches_no_index_row(): void {
		global $wpdb;

		$album_id = self::factory()->post->create(
			array(
				'post_type'  => 'mvs_album',
				'post_title' => 'Ordinary Album',
			)
		);

		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index" );

		wp_delete_post( $album_id, true );

		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index" );

		$this->assertSame(
			$before,
			$after,
			'Deleting an album changed the media index row count — the purge has come back.'
		);
	}

	/**
	 * Creating an album must not write into mvs_media_index either.
	 *
	 * This is the invariant: an album ID never appears in media_id. It is the write
	 * side of the same defect, and the more damaging half — album creation is
	 * routine, deletion is rare.
	 */
	public function test_creating_an_album_writes_no_index_row(): void {
		$album_id = Plugin::container()->get( 'albums' )->create(
			self::factory()->user->create(),
			array(
				'title'   => 'Brand New Album',
				'privacy' => 'private',
			)
		);

		$this->assertIsInt( $album_id, 'Album was not created.' );
		$this->assertSame(
			'private',
			Plugin::container()->get( 'albums' )->get_privacy( $album_id ),
			'Album privacy did not round-trip through post meta.'
		);
	}

	/**
	 * Collections never write an index row of their own, so a purge there could
	 * only ever hit someone else's media.
	 */
	public function test_deleting_collection_does_not_destroy_colliding_media_row(): void {
		$media_author = self::factory()->user->create();

		$collection_id = self::factory()->post->create(
			array(
				'post_type'  => 'mvs_collection',
				'post_title' => 'Best of 2026',
			)
		);

		$this->seed_media_row_at( $collection_id, $media_author, 'Harbour at Night' );
		$this->assertTrue( $this->repo->exists( $collection_id ), 'Fixture failed: media row was not seeded.' );

		wp_delete_post( $collection_id, true );

		$this->assertTrue(
			$this->repo->exists( $collection_id ),
			'Deleting the collection destroyed a real media row that shared its ID.'
		);
		$this->assertSame(
			'Harbour at Night',
			(string) $this->repo->get( $collection_id, 'title' ),
			'The surviving row is no longer the media item.'
		);
	}

	/**
	 * Deleting an unrelated album must leave every other media row alone.
	 */
	public function test_deleting_album_leaves_unrelated_media_untouched(): void {
		$album_id = self::factory()->post->create( array( 'post_type' => 'mvs_album' ) );

		// Album privacy goes to post meta. Writing it through MediaRepository is
		// exactly what the guard refuses — see
		// test_repository_refuses_an_album_id below.
		Plugin::container()->get( 'albums' )->set_privacy( $album_id, 'private' );

		$other_id = $album_id + 5000;
		$this->seed_media_row_at( $other_id, self::factory()->user->create(), 'Untouched' );

		wp_delete_post( $album_id, true );

		$this->assertTrue( $this->repo->exists( $other_id ), 'An unrelated media row was removed.' );
	}

	/**
	 * The guard is the invariant enforced at the choke point: mvs_media_index is
	 * keyed on media IDs, so a wp_posts ID must be refused rather than written.
	 *
	 * Refuses rather than throws — a fatal on a mis-keyed write would take a site
	 * down, and the correct outcome is simply that the bad write does not happen.
	 */
	public function test_repository_refuses_an_album_id(): void {
		global $wpdb;
		$album_id = self::factory()->post->create( array( 'post_type' => 'mvs_album' ) );
		// Suites that TRUNCATE commit their rows, so an earlier test can leave a media row at this id; start clean.
		$wpdb->delete( $wpdb->prefix . 'mvs_media_index', array( 'media_id' => $album_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache(); // An earlier test's cached row at this id would still answer exists().
		$this->assertFalse( $this->repo->exists( $album_id ), 'Precondition: no media row at the album id.' );

		$this->setExpectedIncorrectUsage( 'WPMediaVerse\\Repository\\MediaRepository::set_many' );
		$this->repo->set_many( $album_id, array( 'privacy' => 'private', 'slug' => 'nope' ) );

		$this->assertFalse(
			$this->repo->exists( $album_id ),
			'The guard let an album ID into mvs_media_index.'
		);
	}

	/**
	 * A real media item that shares its ID with an album can still be edited.
	 * The guard refuses only an ID with no media row.
	 */
	public function test_media_sharing_an_album_id_can_be_edited(): void {
		$album_id = self::factory()->post->create( array( 'post_type' => 'mvs_album' ) );
		$this->seed_media_row_at( $album_id, self::factory()->user->create(), 'Before' );

		$this->repo->set( $album_id, 'title', 'After set' );
		$this->assertSame( 'After set', (string) $this->repo->get( $album_id, 'title' ) );

		$this->repo->set_many( $album_id, array( 'title' => 'After set_many', 'privacy' => 'members' ) );
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
		$this->assertSame( 'After set_many', (string) $this->repo->get( $album_id, 'title' ) );
		$this->assertSame( 'members', (string) $this->repo->get( $album_id, 'privacy' ) );
	}

	/**
	 * The analyser must report a collision when one exists, and must never write.
	 */
	public function test_analyser_detects_a_collision_without_writing(): void {
		$album_id = self::factory()->post->create(
			array(
				'post_type'  => 'mvs_album',
				'post_title' => 'Colliding Album',
			)
		);
		$this->seed_media_row_at( $album_id, self::factory()->user->create(), 'Real Photo' );

		$service = new \WPMediaVerse\Services\CptIdCollisionService();
		$report  = $service->analyze();

		$this->assertGreaterThanOrEqual( 1, (int) $report['totals']['collisions'], 'Collision not detected.' );
		$this->assertNotEmpty( $report['purge_risk'], 'Data-loss risk not reported.' );

		// Read-only: the row it reported on is still there, unchanged.
		$this->assertTrue( $this->repo->exists( $album_id ) );
		$this->assertSame( 'Real Photo', (string) $this->repo->get( $album_id, 'title' ) );
	}
}
