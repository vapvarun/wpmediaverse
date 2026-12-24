<?php
/**
 * Card 10634707698: the category and tag names stored on a media item follow a renamed or deleted term.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Taxonomies\StoredTermNames;

class StoredTermNamesTest extends WP_UnitTestCase {

	private function media( string $taxonomy, string $field, array $terms, ?array $stored = null ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'media_type'  => 'image',
				'post_author' => 1,
				'title'       => 'Named',
				'slug'        => 'named-' . wp_rand(),
				'file_url'    => 'https://example.com/p.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
		wp_set_object_terms( $id, $terms, $taxonomy );
		$repo->set( $id, $field, wp_json_encode( $stored ?? wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'names' ) ) ) );
		return $id;
	}

	private function names( int $media_id, string $field ): array {
		return (array) json_decode( (string) Plugin::container()->get( 'media_repository' )->get( $media_id, $field ), true );
	}

	public function test_a_renamed_then_deleted_category(): void {
		$cats  = self::factory()->term->create(
			array(
				'taxonomy' => 'mvs_category',
				'name'     => 'Cats',
			)
		);
		$dogs  = self::factory()->term->create(
			array(
				'taxonomy' => 'mvs_category',
				'name'     => 'Dogs',
			)
		);
		$both  = $this->media( 'mvs_category', 'category', array( $cats, $dogs ) );
		$other = $this->media( 'mvs_category', 'category', array( $dogs ) );

		wp_update_term( $cats, 'mvs_category', array( 'name' => 'Kittens' ) );
		$this->assertEqualsCanonicalizing( array( 'Kittens', 'Dogs' ), $this->names( $both, 'category' ) );

		wp_delete_term( $cats, 'mvs_category' );
		$this->assertSame( array( 'Dogs' ), $this->names( $both, 'category' ) );
		$this->assertSame( array( 'Dogs' ), $this->names( $other, 'category' ) );

		wp_delete_term( $dogs, 'mvs_category' );
		$this->assertSame( array(), $this->names( $other, 'category' ) );
	}

	public function test_a_renamed_tag(): void {
		$id  = $this->media( 'mvs_tag', 'tags', array( 'sea', 'sun' ) );
		$tag = get_term_by( 'name', 'sea', 'mvs_tag' );
		wp_update_term( $tag->term_id, 'mvs_tag', array( 'name' => 'ocean' ) );
		$this->assertEqualsCanonicalizing( array( 'ocean', 'sun' ), $this->names( $id, 'tags' ) );
	}

	/** An edit of the description touches no media: on a big category that would be a job per 200 items for nothing. */
	public function test_an_edit_that_keeps_the_name_changes_nothing(): void {
		$cat = self::factory()->term->create(
			array(
				'taxonomy' => 'mvs_category',
				'name'     => 'Birds',
			)
		);
		$id  = $this->media( 'mvs_category', 'category', array( $cat ), array( 'Left as it is' ) );
		wp_update_term( $cat, 'mvs_category', array( 'description' => 'New text' ) );
		$this->assertSame( array( 'Left as it is' ), $this->names( $id, 'category' ) );
	}

	/** Every item of a big category follows: the first 200 at once, the rest by the job. */
	public function test_a_big_category(): void {
		$cat = self::factory()->term->create(
			array(
				'taxonomy' => 'mvs_category',
				'name'     => 'Big',
			)
		);
		$ids = array();
		for ( $i = 0; $i < 205; $i++ ) {
			$ids[] = $this->media( 'mvs_category', 'category', array( $cat ) );
		}
		wp_update_term( $cat, 'mvs_category', array( 'name' => 'Bigger' ) );

		$queued = \WPMediaVerse\Core\Jobs::pending_args( StoredTermNames::REFRESH_HOOK );
		foreach ( $queued as $args ) {
			do_action_ref_array( StoredTermNames::REFRESH_HOOK, array_values( $args ) );
		}
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ StoredTermNames::REFRESH_HOOK ] ?? array() as $event ) {
				do_action_ref_array( StoredTermNames::REFRESH_HOOK, $event['args'] );
			}
		}
		foreach ( $ids as $id ) {
			$this->assertSame( array( 'Bigger' ), $this->names( $id, 'category' ) );
		}
	}

	public function test_the_repair_corrects_old_items_and_keeps_right_ones(): void {
		$cat   = self::factory()->term->create(
			array(
				'taxonomy' => 'mvs_category',
				'name'     => 'Now',
			)
		);
		$wrong = $this->media( 'mvs_category', 'category', array( $cat ), array( 'Before' ) );
		$gone  = $this->media( 'mvs_category', 'category', array(), array( 'Deleted long ago' ) );
		$tags  = $this->media( 'mvs_tag', 'tags', array(), array( 'only stored' ) );

		StoredTermNames::repair( 0 );
		$this->assertSame( array( 'Now' ), $this->names( $wrong, 'category' ) );
		$this->assertSame( array(), $this->names( $gone, 'category' ) );
		$this->assertSame( array( 'only stored' ), $this->names( $tags, 'tags' ), 'Tags are not touched.' );
	}
}
