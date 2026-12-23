<?php
/**
 * A media link name of only digits (camera files) opens its own item (card 10632357234).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class MediaDigitLinkTest extends WP_UnitTestCase {

	private int $author;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'mvs_media_index' ) ) ) {
			( new \WPMediaVerse\Core\Migrator() )->run();
		}
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	private function repo() {
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
	}

	private function make( array $overrides = array() ): int {
		return (int) $this->repo()->insert(
			array_merge(
				array(
					'title'             => 'Item ' . wp_generate_password( 6, false ),
					'post_author'       => $this->author,
					'media_type'        => 'image',
					'status'            => 'publish',
					'moderation_status' => 'approved',
					'privacy'           => 'public',
				),
				$overrides
			)
		);
	}

	/** Stored rows keep their name: set it as an older upload has it. */
	private function set_slug( int $id, string $slug ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'mvs_media_index', array( 'slug' => $slug ), array( 'media_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();
	}

	public function test_a_new_upload_never_gets_a_name_of_only_digits(): void {
		$id = $this->make( array( 'title' => '1000136963' ) );
		$this->assertSame( 'media-1000136963', (string) $this->repo()->get( $id, 'slug' ) );
		$this->assertSame( 'hello-1', $this->repo()->generate_unique_slug( 'hello 1' ), 'names with letters are unchanged' );
	}

	/** Case 1 on the card: an old item named only digits was a dead page. */
	public function test_an_old_digit_name_opens_its_item(): void {
		$id = $this->make();
		$this->set_slug( $id, '1000136963' );
		$row = $this->repo()->find_by_link( '1000136963' );
		$this->assertSame( $id, (int) ( $row['media_id'] ?? 0 ) );
		$this->assertSame( $id, $this->repo()->id_from_permalink( home_url( '/media/1000136963/' ) ) );
	}

	/** Case 2 on the card: a digit name equal to another item's number opened that other item. */
	public function test_the_name_wins_over_another_items_number(): void {
		$other = $this->make();
		$mine  = $this->make();
		$this->set_slug( $mine, (string) $other );

		$this->assertSame( $mine, (int) ( $this->repo()->find_by_link( (string) $other )['media_id'] ?? 0 ) );
		$this->assertSame( $mine, $this->repo()->id_from_permalink( home_url( '/media/' . $other . '/' ) ) );

		wp_set_current_user( $this->author );
		$req = new \WP_REST_Request( 'GET', '/mvs/v1/media' );
		$req->set_param( 'slug', (string) $other );
		$data = rest_get_server()->dispatch( $req )->get_data();
		$this->assertSame( $mine, (int) ( $data[0]['id'] ?? $data[0]['media_id'] ?? 0 ), 'REST ?slug= agrees with the page' );
	}

	/** A number no item uses as a name still opens that numbered item, and only a published one. */
	public function test_a_number_without_a_name_still_opens_by_number(): void {
		$id = $this->make();
		$this->assertSame( $id, (int) ( $this->repo()->find_by_link( (string) $id )['media_id'] ?? 0 ) );

		$trashed = $this->make( array( 'status' => 'trash' ) );
		$this->assertNull( $this->repo()->find_by_link( (string) $trashed ) );
	}
}
