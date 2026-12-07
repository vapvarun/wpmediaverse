<?php
/**
 * 2.8.0 extension points: each new hook fires where its docblock says, and only then.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\MediaListPage;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\EmailService;

class ExtensionPointsTest extends WP_UnitTestCase {

	private int $owner;

	/**
	 * Calls each hook got, by hook name.
	 *
	 * @var array<string, array[]>
	 */
	private array $calls = array();

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->owner );
	}

	public function tear_down(): void {
		$_GET        = array();
		$_REQUEST    = array();
		$this->calls = array();
		parent::tear_down();
	}

	private function record( string $hook ): void {
		add_action(
			$hook,
			function ( ...$args ) use ( $hook ) {
				$this->calls[ $hook ][] = $args;
				return $args[0] ?? null;
			},
			10,
			5
		);
	}

	private function media( string $title = 'Original' ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => $title,
				'post_author' => $this->owner,
				'media_type'  => 'image',
				'status'      => 'publish',
				'privacy'     => 'public',
			)
		);
	}

	private function edit( int $id, array $params ): int {
		$req = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $id );
		foreach ( $params as $key => $value ) {
			$req->set_param( $key, $value );
		}
		return rest_do_request( $req )->get_status();
	}

	// ------------------------------------------------------- media edit --

	public function test_a_media_edit_announces_what_changed_and_a_no_op_save_announces_nothing(): void {
		$id = $this->media();
		$this->record( 'mvs_media_updated' );

		$this->assertSame( 200, $this->edit( $id, array( 'title' => 'Renamed' ) ) );
		$this->assertSame( array( array( $id, array( 'title' ), $this->owner ) ), $this->calls['mvs_media_updated'] ?? array() );

		$this->assertSame( 200, $this->edit( $id, array( 'title' => 'Renamed' ) ) );
		$this->assertCount( 1, $this->calls['mvs_media_updated'], 'Saving the same title again changed nothing and must not announce.' );
	}

	public function test_a_bulk_tag_edit_announces_each_changed_item(): void {
		$a = $this->media( 'A' );
		$b = $this->media( 'B' );
		$this->record( 'mvs_media_updated' );

		$req = new \WP_REST_Request( 'POST', '/mvs/v1/media/bulk' );
		$req->set_param( 'action', 'add_tags' );
		$req->set_param( 'media_ids', array( $a, $b ) );
		$req->set_param( 'tags', array( 'sunset' ) );
		$this->assertSame( 200, rest_do_request( $req )->get_status() );

		$this->assertSame(
			array( array( $a, array( 'tags' ), $this->owner ), array( $b, array( 'tags' ), $this->owner ) ),
			$this->calls['mvs_media_updated'] ?? array()
		);
	}

	// ----------------------------------------------------------- albums --

	public function test_removing_and_reordering_album_items_fire_their_actions_only_on_a_change(): void {
		$albums = Plugin::container()->get( 'albums' );
		$album  = (int) $albums->create( $this->owner, array( 'title' => 'Hooks album' ) );
		$a      = $this->media( 'A' );
		$b      = $this->media( 'B' );
		$albums->add_items( $album, array( $a, $b ) );
		$this->record( 'mvs_album_items_removed' );
		$this->record( 'mvs_album_items_reordered' );

		$albums->reorder( $album, array( $b, $a ) );
		$this->assertSame( array( array( $album, $this->owner, array( $b, $a ) ) ), $this->calls['mvs_album_items_reordered'] ?? array() );
		$albums->reorder( $album, array( $b, $a ) );
		$this->assertCount( 1, $this->calls['mvs_album_items_reordered'], 'The same order again is not a reorder.' );

		$albums->remove_item( $album, $a );
		$this->assertSame( array( array( $album, $this->owner, array( $a ), 1 ) ), $this->calls['mvs_album_items_removed'] ?? array() );
		$albums->remove_item( $album, $a );
		$this->assertCount( 1, $this->calls['mvs_album_items_removed'], 'An item no longer in the album was not removed.' );
	}

	// ------------------------------------------------------------ email --

	public function test_the_email_gate_can_skip_one_email_and_headers_can_be_added(): void {
		reset_phpmailer_instance();
		$member = self::factory()->user->create( array( 'user_email' => 'hooks-member@example.org' ) );
		$emails = Plugin::container()->get( 'emails' );
		update_option( EmailService::TYPES['battle_invite'], '1' );

		$skip = static fn( $send, $user_id, $type ) => 'battle_invite' === $type ? false : $send;
		add_filter( 'mvs_should_send_email', $skip, 10, 3 );
		$this->assertFalse( $emails->send_member_email( $member, 'battle_invite', 'S', 'B' ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent, 'The gate said no; nothing may be sent.' );
		remove_filter( 'mvs_should_send_email', $skip, 10 );

		add_filter(
			'mvs_email_headers',
			static function ( $headers, $type, $user_id ) use ( $member ) {
				if ( 'battle_invite' === $type && $member === $user_id ) {
					$headers[] = 'Reply-To: owner@example.org';
				}
				return $headers;
			},
			10,
			3
		);
		$this->assertTrue( $emails->send_member_email( $member, 'battle_invite', 'S', 'B' ) );
		$this->assertStringContainsString( 'owner@example.org', tests_retrieve_phpmailer_instance()->get_sent()->header );
	}

	// --------------------------------------------------------- comments --

	public function test_every_comment_response_passes_through_the_filter(): void {
		$id = $this->media();
		add_filter(
			'mvs_comment_response',
			static function ( $data, $comment_id ) {
				$data['badge'] = 'b' . $comment_id;
				return $data;
			},
			10,
			2
		);

		$req = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $id . '/comments' );
		$req->set_param( 'content', 'Lovely' );
		$created = rest_do_request( $req )->get_data();
		$this->assertSame( 'b' . $created['id'], $created['badge'] ?? null, 'A new comment.' );

		$list = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/media/' . $id . '/comments' ) )->get_data();
		$this->assertSame( 'b' . $created['id'], $list[0]['badge'] ?? null, 'A listed comment.' );
	}

	// ------------------------------------------------------- admin list --

	public function test_the_all_media_list_takes_columns_row_actions_and_bulk_actions(): void {
		$id = $this->media( 'Listed' );
		add_filter( 'mvs_media_list_columns', static fn( $c ) => $c + array( 'licence' => 'Licence' ) );
		add_action(
			'mvs_media_list_custom_column',
			static function ( $column, $media_id ) {
				echo esc_html( $column . '-cell-' . $media_id );
			},
			10,
			2
		);
		add_filter( 'mvs_media_row_actions', static fn( $html, $media_id ) => $html . ' | <span class="export">export-' . $media_id . '</span>', 10, 2 );
		add_filter( 'mvs_media_bulk_actions', static fn( $a ) => $a + array( 'export' => 'Export' ) );

		$_GET = array( 'page' => 'mvs-media' );
		ob_start();
		MediaListPage::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'column-licence">Licence</th>', $html );
		$this->assertStringContainsString( 'licence-cell-' . $id, $html );
		$this->assertStringContainsString( 'export-' . $id, $html );
		$this->assertStringContainsString( '<option value="export">Export</option>', $html );
		$this->assertStringContainsString( '<option value="bulk_trash">', $html, 'The built-in action is still offered.' );
	}

	public function test_an_added_bulk_action_reaches_its_handler_after_the_nonce_check(): void {
		$a = $this->media( 'A' );
		$b = $this->media( 'B' );
		$this->record( 'mvs_media_bulk_action' );
		add_filter(
			'wp_redirect',
			static function () {
				throw new \RuntimeException( 'mvs-test-redirect' );
			}
		);

		$_GET     = array(
			'page'           => 'mvs-media',
			'do_bulk'        => '1',
			'bulk_action'    => 'export',
			'media_ids'      => array( $a, $b ),
			'mvs_bulk_nonce' => wp_create_nonce( 'mvs_bulk_media' ),
		);
		$_REQUEST = $_GET;
		try {
			MediaListPage::handle_bulk_actions();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'mvs-test-redirect', $e->getMessage() );
		}
		$this->assertSame( array( array( 'export', array( $a, $b ) ) ), $this->calls['mvs_media_bulk_action'] ?? array() );

		$this->calls         = array();
		$_GET['bulk_action'] = 'bulk_trash';
		$_REQUEST            = $_GET;
		try {
			MediaListPage::handle_bulk_actions();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$this->assertArrayNotHasKey( 'mvs_media_bulk_action', $this->calls, 'A built-in action is handled by the list, not announced.' );
	}
}
