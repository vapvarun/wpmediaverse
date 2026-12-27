<?php
/**
 * Global grids page by looking one row ahead instead of counting the whole
 * library: no COUNT query on GET /mvs/v1/media without an author, correct
 * X-WP-TotalPages on every page (last, past the end, empty), the same set
 * for each viewer, and an exact count kept for one member's listing.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Repository\MediaRepository;

class GlobalGridLookAheadTest extends WP_UnitTestCase {

	/** @var string[] SQL seen while capturing. */
	private array $sql = array();

	/** @var array<string,int[]> Seeded ids by privacy. */
	private array $ids = array();

	private int $owner = 0;

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

		$this->owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$plan        = array(
			'public'  => 3,
			'members' => 2,
			'private' => 1,
		);
		foreach ( $plan as $privacy => $n ) {
			for ( $i = 0; $i < $n; $i++ ) {
				$this->ids[ $privacy ][] = $this->seed( $privacy );
			}
		}
	}

	private function seed( string $privacy ): int {
		$id = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Look-ahead ' . wp_generate_password( 6, false, false ),
				'post_author'       => $this->owner,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => $privacy,
				'file_path'         => '2026/12/lookahead.jpg',
				'file_type'         => 'image/jpeg',
				'slug'              => 'lookahead-' . wp_generate_password( 10, false, false ),
			)
		);
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private function get( array $query ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/mvs/v1/media' );
		$request->set_query_params( $query );
		$this->sql = array();
		add_filter( 'query', array( $this, 'capture' ) );
		$response = rest_get_server()->dispatch( $request );
		remove_filter( 'query', array( $this, 'capture' ) );
		$this->assertSame( 200, $response->get_status() );
		return $response;
	}

	public function capture( $sql ) {
		$this->sql[] = (string) $sql;
		return $sql;
	}

	private function counted_index(): bool {
		foreach ( $this->sql as $q ) {
			if ( preg_match( '/SELECT\s+COUNT\(\*\)\s+FROM\s+\S*mvs_media_index/i', $q ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Walk every page as the current viewer; return ids in order and the
	 * TotalPages header of each page.
	 */
	private function walk( int $per_page ): array {
		$seen  = array();
		$pages = array();
		for ( $page = 1; $page <= 10; $page++ ) {
			$response          = $this->get(
				array(
					'per_page' => $per_page,
					'page'     => $page,
				)
			);
			$this->assertFalse( $this->counted_index(), 'the global feed ran a COUNT over the media index' );
			$pages[ $page ]    = (int) $response->get_headers()['X-WP-TotalPages'];
			$batch             = wp_list_pluck( $response->get_data(), 'id' );
			$seen              = array_merge( $seen, $batch );
			if ( $pages[ $page ] <= $page ) {
				break;
			}
		}
		return array( $seen, $pages );
	}

	/**
	 * @dataProvider viewers
	 */
	public function test_each_viewer_walks_exactly_their_set_without_a_count( string $viewer, array $visible ): void {
		if ( 'member' === $viewer ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		} elseif ( 'moderator' === $viewer ) {
			$mod = self::factory()->user->create( array( 'role' => 'editor' ) );
			get_user_by( 'id', $mod )->add_cap( 'moderate_mvs_media' );
			wp_set_current_user( $mod );
		} else {
			wp_set_current_user( 0 );
		}

		$expected = array();
		foreach ( $visible as $privacy ) {
			$expected = array_merge( $expected, $this->ids[ $privacy ] );
		}

		list( $seen, $pages ) = $this->walk( 2 );

		$this->assertSame( count( $seen ), count( array_unique( $seen ) ), 'an item repeated across pages' );
		sort( $seen );
		sort( $expected );
		$this->assertSame( $expected, array_map( 'intval', $seen ) );

		// Every page but the last promises one more; the last promises none.
		$last = (int) ceil( count( $expected ) / 2 );
		foreach ( $pages as $page => $total_pages ) {
			$this->assertSame( $page < $last ? $page + 1 : $last, $total_pages, "X-WP-TotalPages on page {$page}" );
		}
	}

	public function viewers(): array {
		return array(
			'visitor'   => array( 'visitor', array( 'public' ) ),
			'member'    => array( 'member', array( 'public', 'members' ) ),
			'moderator' => array( 'moderator', array( 'public', 'members', 'private' ) ),
		);
	}

	public function test_page_past_the_end_and_an_empty_result(): void {
		wp_set_current_user( 0 );

		$past = $this->get(
			array(
				'per_page' => 2,
				'page'     => 5,
			)
		);
		$this->assertSame( array(), $past->get_data() );
		$this->assertSame( 4, (int) $past->get_headers()['X-WP-TotalPages'], 'past the end points back at the page before' );

		$empty = $this->get( array( 'media_type' => 'audio' ) );
		$this->assertSame( array(), $empty->get_data() );
		$this->assertSame( 0, (int) $empty->get_headers()['X-WP-TotalPages'] );
		$this->assertFalse( $this->counted_index() );
	}

	/**
	 * The site feed is not counted, so it states no total; the ability still says whether more follows.
	 */
	public function test_an_uncounted_listing_sends_no_total(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 1, 2 ) as $page ) {
			$args = array(
				'per_page' => 1,
				'page'     => $page,
			);
			$this->assertArrayNotHasKey( 'X-WP-Total', $this->get( $args )->get_headers() );
			$list = wp_get_ability( 'wpmediaverse/list-media' )->execute( $args );
			$this->assertTrue( $list['has_more'] );
			$this->assertSame( $page + 1, $list['total'] );
		}
	}

	public function test_one_members_listing_keeps_its_exact_count(): void {
		wp_set_current_user( 0 );
		$response = $this->get(
			array(
				'author'   => $this->owner,
				'per_page' => 2,
			)
		);
		$this->assertTrue( $this->counted_index(), 'the per-author listing should count exactly' );
		$this->assertSame( 3, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 2, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	public function test_listing_page_and_capped_count(): void {
		$repo = Plugin::container()->get( 'media_repository' );
		$args = array(
			'status'            => 'publish',
			'moderation_status' => 'approved',
			'privacy'           => 'explore',
			'viewer_id'         => 0,
			'limit'             => 2,
			'offset'            => 0,
		);

		$this->sql = array();
		add_filter( 'query', array( $this, 'capture' ) );
		$page = $repo->listing_page( $args );
		remove_filter( 'query', array( $this, 'capture' ) );

		$this->assertCount( 2, $page['items'] );
		$this->assertTrue( $page['has_more'] );
		$this->assertTrue( $page['capped'] );
		$this->assertSame( 3, $page['total'] );
		$this->assertFalse( $this->counted_index(), 'count_up_to must count a LIMITed subquery, not the index' );

		$this->assertSame( 2, $repo->count_up_to( $args, 1 ), 'above the cap the count is cap + 1' );
		$this->assertFalse( $repo->listing_page( array_merge( $args, array( 'offset' => 2 ) ) )['has_more'] );

		$own = $repo->listing_page( array_merge( $args, array( 'author_id' => $this->owner ) ) );
		$this->assertFalse( $own['capped'] );
		$this->assertTrue( $own['has_more'] );
		$this->assertSame( 3, $own['total'] );
	}

	public function test_toolbar_reads_plus_above_the_cap_only_when_capped(): void {
		$helpers = Plugin::container()->get( 'template_helpers' );
		$over    = MediaRepository::LISTING_COUNT_CAP + 1;

		$this->assertStringContainsString( number_format_i18n( MediaRepository::LISTING_COUNT_CAP ) . '+ items', $helpers->render_explore_sort_toolbar( $over, array(), true ) );
		$this->assertStringContainsString( number_format_i18n( $over ) . ' items', $helpers->render_explore_sort_toolbar( $over, array(), false ) );
		$this->assertStringContainsString( '3 items', $helpers->render_explore_sort_toolbar( 3, array(), true ) );
	}
}
