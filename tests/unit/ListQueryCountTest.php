<?php
/**
 * Listing query counts do not grow with the page size (QA 2.7.1, 100k media).
 *
 * - GET /albums: AlbumService::prime_list() answers every card's count, cover
 *   and cover thumbnail for the page, and the answers match the per-album path.
 * - CommentService::get_previews_for_media(): one batch for a page of card
 *   previews, the same comments get_for_media() returns per card.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Repository\MediaRepository;
use WPMediaVerse\Services\AlbumService;

/**
 * Listing query counts do not grow with the page size.
 */
class ListQueryCountTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		do_action( 'rest_api_init' );
	}

	private function media( int $author, string $privacy = 'public', string $type = 'image/jpeg' ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'title'       => 'QC ' . wp_generate_password( 8, false, false ),
				'post_author' => $author,
				'media_type'  => 0 === strpos( $type, 'video' ) ? 'video' : 'image',
				'file_type'   => $type,
				'file_path'   => '2026/11/qc.jpg',
				'privacy'     => $privacy,
			)
		);
		// Per-row thumbnail meta, as on a real site: the cover reads thumb_large.
		foreach ( array( 'large', 'medium' ) as $size ) {
			$repo->set_meta_many( 'thumb_' . $size, array( $id => 'http://example.test/qc-' . $id . '-' . $size . '.jpg' ) );
			$repo->set_meta_many( 'thumb_' . $size . '_path', array( $id => '2026/11/qc-' . $id . '-' . $size . '.jpg' ) );
		}
		return $id;
	}

	/**
	 * Albums by several owners: an image album, a pinned cover, a video-only
	 * album (cover fallback pass), an empty one, and another member's private
	 * photo inside an owner's album.
	 *
	 * @return int[] Album ids.
	 */
	private function albums( int $count, array $owners, int $stranger ): array {
		$svc = Plugin::container()->get( 'albums' );
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$owner = $owners[ $i % count( $owners ) ];
			$album = (int) $svc->create(
				$owner,
				array(
					'title'   => 'QC album ' . $i,
					'privacy' => 'public',
				)
			);
			wp_set_current_user( 0 ); // A system caller may file anyone's media.
			switch ( $i % 4 ) {
				case 0:
					$svc->add_items( $album, array( $this->media( $owner ), $this->media( $owner ) ) );
					break;
				case 1:
					$a = $this->media( $owner );
					$b = $this->media( $owner );
					$svc->add_items( $album, array( $a, $b ) );
					$svc->set_cover( $album, $b );
					break;
				case 2:
					$svc->add_items( $album, array( $this->media( $owner, 'public', 'video/mp4' ) ) );
					break;
				default:
					$hidden = $this->media( $stranger );
					$svc->add_items( $album, array( $this->media( $owner ), $hidden ) );
					Plugin::container()->get( 'media_repository' )->set( $hidden, 'privacy', 'private' );
			}
			$ids[] = $album;
		}
		Plugin::container()->get( 'privacy' )->flush_cache();
		return $ids;
	}

	/**
	 * Queries for one cold GET /albums page, plus the response.
	 *
	 * @return array{0:int,1:array}
	 */
	private function list_albums( int $per_page, int $viewer ): array {
		global $wpdb;
		wp_set_current_user( $viewer );
		// Cold per run: AlbumService keeps a request cache (the REST controller holds the container's instance).
		\Closure::bind( fn() => $this->flush_request_cache(), Plugin::container()->get( 'albums' ), AlbumService::class )();
		MediaRepository::reset_test_cache();
		wp_cache_flush();

		$req = new WP_REST_Request( 'GET', '/mvs/v1/albums' );
		$req->set_query_params( array( 'per_page' => $per_page ) );
		$before = $wpdb->num_queries;
		$data   = rest_do_request( $req )->get_data();
		return array( $wpdb->num_queries - $before, $data );
	}

	public function test_album_list_query_count_does_not_grow_per_album(): void {
		$owners   = array(
			self::factory()->user->create( array( 'role' => 'author' ) ),
			self::factory()->user->create( array( 'role' => 'author' ) ),
		);
		$stranger = self::factory()->user->create( array( 'role' => 'author' ) );
		$member   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->albums( 16, $owners, $stranger );

		// A visitor, an album owner, and a member who owns none of them.
		foreach ( array( 0, $owners[0], $member ) as $viewer ) {
			list( $small, $four ) = $this->list_albums( 4, $viewer );
			list( $large, $all )  = $this->list_albums( 16, $viewer );
			$this->assertCount( 16, $all );
			// 4 vs 16 albums: the old path spent 3-6 queries per album (36+ more).
			$this->assertLessThanOrEqual( 3, $large - $small, "GET /albums grew from {$small} to {$large} queries for 12 more albums (viewer {$viewer})." );
		}
	}

	public function test_primed_album_cards_match_the_per_album_answers(): void {
		$owners   = array(
			self::factory()->user->create( array( 'role' => 'author' ) ),
			self::factory()->user->create( array( 'role' => 'author' ) ),
		);
		$stranger = self::factory()->user->create( array( 'role' => 'author' ) );
		$ids      = $this->albums( 8, $owners, $stranger );

		foreach ( array( 0, $owners[0], $stranger ) as $viewer ) {
			wp_set_current_user( $viewer );
			$plain  = new AlbumService();
			$primed = new AlbumService();
			$primed->prime_list( $ids );
			foreach ( $ids as $album ) {
				$this->assertSame( $plain->viewable_item_count( $album ), $primed->viewable_item_count( $album ), "count, album {$album}, viewer {$viewer}" );
				$this->assertSame( $plain->viewable_item_ids( $album ), $primed->viewable_item_ids( $album ), "ids, album {$album}, viewer {$viewer}" );
				$this->assertSame( $plain->get_cover_media_id( $album ), $primed->get_cover_media_id( $album ), "pin, album {$album}" );
				$this->assertSame( $plain->get_resolved_cover_media_id( $album ), $primed->get_resolved_cover_media_id( $album ), "cover pick, album {$album}" );
				$this->assertSame( $plain->get_cover_url( $album ), $primed->get_cover_url( $album ), "cover url, album {$album}" );
			}
		}
	}

	public function test_comment_previews_batch_matches_per_media_and_is_constant(): void {
		global $wpdb;
		$author    = self::factory()->user->create( array( 'role' => 'author' ) );
		$commenter = self::factory()->user->create( array( 'role' => 'author' ) );
		$comments  = Plugin::container()->get( 'comments' );
		$ids       = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$id    = $this->media( $author );
			$ids[] = $id;
			for ( $c = 0; $c < $i % 4; $c++ ) {
				$comments->add( $id, $commenter, "Comment {$c} on {$i}" );
			}
		}

		$batch = $comments->get_previews_for_media( $ids, 2 );
		foreach ( $ids as $id ) {
			$expected = $comments->get_for_media( $id, 2, 1 )['comments'];
			$got      = $batch[ $id ] ?? array();
			$this->assertSame( array_column( $expected, 'id' ), array_column( $got, 'id' ), "media {$id}" );
			$this->assertSame( array_column( $expected, 'content' ), array_column( $got, 'content' ) );
		}

		// Someone hidden from this viewer is left out, and the ones behind them move up.
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$comments->add( $ids[3], $other, 'Hidden from a visitor' );
		$hide = static fn( array $hidden ): array => array_merge( $hidden, array( $other ) );
		add_filter( 'mvs_blocked_either_way_ids', $hide );
		$this->assertContains( 'Hidden from a visitor', array_column( $comments->get_previews_for_media( $ids, 2 )[ $ids[3] ], 'content' ) );
		$seen = array_column( $comments->get_previews_for_media( $ids, 2, 0 )[ $ids[3] ], 'content' );
		$this->assertCount( 2, $seen );
		$this->assertNotContains( 'Hidden from a visitor', $seen );
		remove_filter( 'mvs_blocked_either_way_ids', $hide );

		wp_cache_flush();
		$before = $wpdb->num_queries;
		$comments->get_previews_for_media( array_slice( $ids, 0, 3 ), 2 );
		$small = $wpdb->num_queries - $before;
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$comments->get_previews_for_media( $ids, 2 );
		$large = $wpdb->num_queries - $before;
		$this->assertLessThanOrEqual( 1, $large - $small, "Previews grew from {$small} to {$large} queries for 9 more media." );
	}
}
