<?php
/**
 * The wp-admin album and collection meta boxes write the values the front end
 * and the API write, through the same services.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\AlbumMetaBox;
use WPMediaVerse\Admin\CollectionMetaBox;
use WPMediaVerse\Core\Plugin;

/**
 * Album privacy and collection privacy are editable in wp-admin. Without a
 * control for either, a value both other entry points write could not be edited
 * by the site owner.
 */
class AdminMetaBoxSaveTest extends WP_UnitTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	public function test_album_box_saves_privacy_type_and_cover(): void {
		$albums   = Plugin::container()->get( 'albums' );
		$album_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_author' => $this->admin,
			)
		);

		$_POST = array(
			'mvs_album_settings_nonce' => wp_create_nonce( 'mvs_album_settings' ),
			'mvs_album_privacy'        => 'members',
			'mvs_album_type'           => 'Travel',
			'mvs_album_cover'          => '0',
		);
		( new AlbumMetaBox( $albums ) )->save( $album_id, get_post( $album_id ) );

		$this->assertSame( 'members', $albums->get_privacy( $album_id ) );
		$this->assertSame( 'Travel', $albums->get_album_type( $album_id ) );
	}

	public function test_album_box_ignores_a_request_without_its_nonce(): void {
		$albums   = Plugin::container()->get( 'albums' );
		$album_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_author' => $this->admin,
			)
		);

		$_POST = array( 'mvs_album_privacy' => 'private' );
		( new AlbumMetaBox( $albums ) )->save( $album_id, get_post( $album_id ) );

		$this->assertNotSame( 'private', $albums->get_privacy( $album_id ) );
	}

	public function test_album_box_will_not_write_a_level_the_picker_does_not_offer(): void {
		$albums   = Plugin::container()->get( 'albums' );
		$album_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_author' => $this->admin,
			)
		);

		$_POST = array(
			'mvs_album_settings_nonce' => wp_create_nonce( 'mvs_album_settings' ),
			'mvs_album_privacy'        => 'dm',
		);
		( new AlbumMetaBox( $albums ) )->save( $album_id, get_post( $album_id ) );

		$this->assertNotSame( 'dm', $albums->get_privacy( $album_id ) );
	}

	public function test_collection_box_saves_privacy_for_any_type(): void {
		$collections = Plugin::container()->get( 'collections' );
		$id          = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_collection',
				'post_author' => $this->admin,
			)
		);

		$_POST = array(
			'mvs_collection_rules_nonce' => wp_create_nonce( 'mvs_collection_rules' ),
			'mvs_collection_type'        => 'manual',
			'mvs_collection_privacy'     => 'members',
		);
		( new CollectionMetaBox( $collections ) )->save( $id, get_post( $id ) );

		$this->assertSame( 'members', $collections->get_privacy( $id ) );
	}

	/**
	 * On Free (no Save button), an EXISTING collection with no stored type is manual, and the box keeps it manual:
	 * opening and saving it unchanged must not turn it into an empty Smart collection.
	 */
	public function test_an_existing_untyped_collection_stays_manual_on_free(): void {
		add_filter( 'mvs_collections_enabled', '__return_false' );
		$collections = Plugin::container()->get( 'collections' );
		$id          = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_collection',
				'post_author' => $this->admin,
			)
		);
		$box         = new CollectionMetaBox( $collections );

		ob_start();
		$box->render( get_post( $id ) );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/value="manual"\s+checked/', $html, 'The Manual choice is shown and selected.' );

		$_POST = array(
			'mvs_collection_rules_nonce' => wp_create_nonce( 'mvs_collection_rules' ),
			'mvs_collection_type'        => 'manual',
		);
		$box->save( $id, get_post( $id ) );
		$this->assertSame( 'manual', $collections->get_type( $id ) );
	}

	public function test_a_brand_new_collection_on_free_starts_smart(): void {
		add_filter( 'mvs_collections_enabled', '__return_false' );
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_collection',
				'post_status' => 'auto-draft',
			)
		);
		ob_start();
		( new CollectionMetaBox( Plugin::container()->get( 'collections' ) ) )->render( get_post( $id ) );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'value="manual"', $html );
		$this->assertMatchesRegularExpression( '/value="smart"\s+checked/', $html );
	}

	public function test_an_unknown_type_is_not_stored(): void {
		$collections = Plugin::container()->get( 'collections' );
		$id          = (int) self::factory()->post->create( array( 'post_type' => 'mvs_collection' ) );
		update_post_meta( $id, '_mvs_collection_type', 'smart' );
		$_POST = array(
			'mvs_collection_rules_nonce' => wp_create_nonce( 'mvs_collection_rules' ),
			'mvs_collection_type'        => 'bogus',
		);
		( new CollectionMetaBox( $collections ) )->save( $id, get_post( $id ) );
		$this->assertSame( 'smart', $collections->get_type( $id ) );
	}
}
