<?php
/**
 * The authors_not_in and search_tags arguments on query(), query_count() and count_up_to().
 *
 * A host (BuddyNext) leaves out members it hides and searches tags too. Both are filtered in SQL so the list
 * and the two counts read the same rows and paging stays exact; before this the host fetched 200 rows and
 * filtered them in PHP.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class MediaQueryAuthorsTagsTest extends WP_UnitTestCase {

	/**
	 * Repository.
	 *
	 * @return \WPMediaVerse\Repository\MediaRepository
	 */
	private function repo() {
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
	}

	public function set_up(): void {
		parent::set_up();

		global $wpdb;

		$index = $wpdb->prefix . 'mvs_media_index';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $index ) ) ) {
			( new \WPMediaVerse\Core\Migrator() )->run();
		}
	}

	/**
	 * Media rows made by this test, removed after it.
	 *
	 * @var int[]
	 */
	private array $made = array();

	/**
	 * FULLTEXT sees committed rows only, and search uses it as the REST feed does: commit for these tests and
	 * remove the rows after (as MediaRepositoryQueryTest does).
	 *
	 * @return string A word no other row holds.
	 */
	private function committed_word(): string {
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'SET autocommit = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 'zq' . strtolower( preg_replace( '/[^a-z]/i', '', wp_generate_password( 12, false ) ) );
	}

	public function tear_down(): void {
		foreach ( $this->made as $id ) {
			$this->repo()->delete_cascade( $id );
		}
		$this->made = array();
		parent::tear_down();
	}

	/**
	 * Insert a media row.
	 *
	 * @param int    $author  Author.
	 * @param string $title   Title.
	 * @param string $privacy Privacy.
	 * @return int
	 */
	private function make( int $author, string $title, string $privacy = 'public' ): int {
		$id           = (int) $this->repo()->insert(
			array(
				'title'             => $title,
				'post_author'       => $author,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => $privacy,
				'file_path'         => '2026/12/file.jpg',
			)
		);
		$this->made[] = $id;
		return $id;
	}

	/**
	 * Ids from a query() result.
	 *
	 * @param array $args Query args.
	 * @return int[]
	 */
	private function ids( array $args ): array {
		return array_map( static fn( $row ): int => (int) ( is_array( $row ) ? $row['media_id'] : $row->media_id ), $this->repo()->query( $args ) );
	}

	/**
	 * Hidden authors are left out of the list, both counts and every page, in date and trending order.
	 *
	 * @return void
	 */
	public function test_authors_not_in_keeps_list_counts_and_pages_exact(): void {
		$word   = $this->committed_word();
		$kept   = self::factory()->user->create();
		$hidden = self::factory()->user->create();
		$mine   = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$mine[] = $this->make( $kept, "{$word} walk {$i}" );
			$this->make( $hidden, "{$word} hidden {$i}" );
		}
		$base = array(
			'search'         => $word,
			'authors_not_in' => array( $hidden ),
			'limit'          => 3,
		);

		$page1 = $this->ids( $base );
		$page2 = $this->ids( array_merge( $base, array( 'offset' => 3 ) ) );
		$this->assertCount( 3, $page1, 'Page 1 is full of kept items.' );
		$this->assertCount( 2, $page2, 'Page 2 holds the rest, no hidden item took a slot.' );
		$this->assertEqualsCanonicalizing( $mine, array_merge( $page1, $page2 ), 'The pages together are exactly the kept author\'s items.' );
		$this->assertSame( 5, $this->repo()->query_count( $base ), 'query_count() equals the list.' );
		$this->assertSame( 5, $this->repo()->count_up_to( $base, 100 ), 'count_up_to() equals the list.' );

		$trending = $this->ids(
			array_merge(
				$base,
				array(
					'orderby' => 'trending',
					'limit'   => 20,
				)
			)
		);
		$this->assertEqualsCanonicalizing( $mine, $trending, 'The trending order leaves the author out too.' );
	}

	/**
	 * An empty or junk list changes nothing; duplicates and non-positive ids are ignored.
	 *
	 * @return void
	 */
	public function test_authors_not_in_empty_or_junk_changes_nothing(): void {
		$word   = $this->committed_word();
		$author = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$this->make( $author, "{$word} one" );
		$this->make( $other, "{$word} two" );
		$plain = array(
			'search' => $word,
			'limit'  => 20,
		);

		foreach ( array( array(), array( 0 ), array( -3, 0 ) ) as $junk ) {
			$args = array_merge( $plain, array( 'authors_not_in' => $junk ) );
			$this->assertSame( $this->ids( $plain ), $this->ids( $args ), 'No clause for ' . wp_json_encode( $junk ) . '.' );
			$this->assertSame( 2, $this->repo()->query_count( $args ) );
		}
		$this->assertSame( 1, $this->repo()->query_count( array_merge( $plain, array( 'authors_not_in' => array( $other, $other, -1 ) ) ) ), 'Duplicates and negatives are dropped.' );
	}

	/**
	 * With search_tags a search finds tagged items, once each, counts them, and keeps privacy; without it, as today.
	 *
	 * @return void
	 */
	public function test_search_tags_finds_tagged_items_and_keeps_privacy(): void {
		$word    = $this->committed_word();
		$other   = $this->committed_word();
		$author  = self::factory()->user->create();
		$viewer  = self::factory()->user->create();
		$tagged  = $this->make( $author, "{$other} by the water" );
		$both    = $this->make( $author, "{$word} boats at dawn" );
		$private = $this->make( $author, 'My own notes', 'private' );
		foreach ( array( $tagged, $both, $private ) as $id ) {
			wp_set_object_terms( $id, array( $word ), 'mvs_tag' );
		}
		$args = array(
			'search'      => $word,
			'search_tags' => true,
			'privacy'     => 'visible',
			'viewer_id'   => $viewer,
			'limit'       => 20,
		);

		$found = $this->ids( $args );
		$this->assertEqualsCanonicalizing( array( $tagged, $both ), $found, 'Tagged items are found, the one matching by title and tag only once.' );
		$this->assertNotContains( $private, $found, 'A tagged item the viewer may not see stays out of the list.' );
		$this->assertSame( 2, $this->repo()->query_count( $args ), 'And out of the count: count equals list.' );
		$this->assertSame( 2, $this->repo()->count_up_to( $args, 100 ) );

		$plain = $args;
		unset( $plain['search_tags'] );
		$this->assertSame( array( $both ), $this->ids( $plain ), 'Without search_tags, today\'s title and description search.' );

		$no_tag = array_merge( $args, array( 'search' => $other ) );
		$this->assertSame( array( $tagged ), $this->ids( $no_tag ), 'A search that is no tag is today\'s search.' );
	}
}
