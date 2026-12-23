<?php
/**
 * MVA-PF-08 (owner decision 5): a retried create with the same key returns the first result.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * The app's outbox resends a post, comment or message when the first try timed out. Before 2.8.2 each resend
 * made another row; now the same key from the same member returns the first one with 200.
 */
class IdempotencyKeyTest extends WP_UnitTestCase {

	private int $member;
	private int $media;
	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->media  = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'media_type'  => 'image',
				'post_author' => $this->member,
				'title'       => 'Idem',
				'slug'        => 'idem-' . wp_rand(),
				'file_url'    => 'https://example.com/p.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
		wp_set_current_user( $this->member );
		add_filter( 'mvs_comment_rate_limit', static fn() => 1000 );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		$this->tmp_dir = get_temp_dir() . 'mvs-idem-' . wp_generate_password( 6, false );
		wp_mkdir_p( $this->tmp_dir );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		parent::tear_down();
	}

	private function comment( string $key = '', string $header = '', string $text = 'Retried comment' ): \WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/mvs/v1/media/' . $this->media . '/comments' );
		$req->set_param( 'content', $text );
		if ( '' !== $key ) {
			$req->set_param( 'client_request_id', $key );
		}
		if ( '' !== $header ) {
			$req->set_header( 'Idempotency-Key', $header );
		}
		return rest_do_request( $req );
	}

	private function comment_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->commentmeta} WHERE meta_key = 'mvs_media_id' AND meta_value = %d", $this->media ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_server_that_refuses_named_locks_still_creates_and_replays(): void {
		// NULL is what such a server answers. A lock another request holds ('0') is still refused.
		$answer = static fn( string $value ) => static fn( $sql ) => str_contains( $sql, 'GET_LOCK(' ) ? "SELECT $value" : $sql;
		$null   = $answer( 'NULL' );
		add_filter( 'query', $null );
		$first  = $this->comment( 'no-locks-here-1' );
		$second = $this->comment( 'no-locks-here-1' );
		remove_filter( 'query', $null );
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( 1, $this->comment_count() );

		$busy = $answer( '0' );
		add_filter( 'query', $busy );
		$refused = $this->comment( 'someone-holds-it' );
		remove_filter( 'query', $busy );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 1, $this->comment_count() );
	}

	public function test_a_repeated_comment_is_stored_once_and_returns_the_first(): void {
		$first  = $this->comment( 'retry-key-0001' );
		$second = $this->comment( 'retry-key-0001' );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( $first->get_data()['id'], $second->get_data()['id'] );
		$this->assertSame( 1, $this->comment_count() );

		// The header form is the same key; a new key is a new comment.
		$this->assertSame( 200, $this->comment( '', 'retry-key-0001' )->get_status() );
		$this->assertSame( 201, $this->comment( 'retry-key-0002', '', 'A different comment' )->get_status() );
		$this->assertSame( 2, $this->comment_count() );
	}

	public function test_no_key_behaves_as_before_and_a_bad_header_is_refused(): void {
		$this->assertSame( 201, $this->comment( '', '', 'One' )->get_status() );
		$this->assertSame( 201, $this->comment( '', '', 'Two' )->get_status() );
		$this->assertSame( 2, $this->comment_count() );
		$this->assertSame( 400, $this->comment( '', 'bad key!' )->get_status() );
	}

	public function test_a_retry_after_the_first_was_deleted_creates_it_again(): void {
		$first = $this->comment( 'retry-key-0003' );
		wp_delete_comment( (int) $first->get_data()['id'], true );

		$again = $this->comment( 'retry-key-0003' );
		$this->assertSame( 201, $again->get_status() );
		$this->assertNotSame( $first->get_data()['id'], $again->get_data()['id'] );
	}

	public function test_a_repeated_message_is_sent_once(): void {
		$other = self::factory()->user->create();
		$conv  = (int) Plugin::container()->get( 'messaging' )->find_or_create_conversation( $this->member, $other )['conversation_id'];
		$send  = function () use ( $conv ) {
			$req = new WP_REST_Request( 'POST', '/mvs/v1/conversations/' . $conv . '/messages' );
			$req->set_param( 'content', 'Retried message' );
			$req->set_header( 'Idempotency-Key', 'msg-retry-0001' );
			return rest_do_request( $req );
		};

		$first  = $send();
		$second = $send();
		$this->assertSame( 201, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( (int) $first->get_data()->id, (int) $second->get_data()->id );
		$this->assertSame( 'Retried message', $first->get_data()->content, 'The send returns the message just sent.' );
		$this->assertCount( 1, Plugin::container()->get( 'messaging' )->get_messages( $conv, $this->member ) );
	}

	public function test_a_repeated_upload_makes_one_media_item(): void {
		$upload = function () {
			$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
			imagejpeg( imagecreatetruecolor( 30, 20 ), $tmp );
			$req = new WP_REST_Request( 'POST', '/mvs/v1/media' );
			$req->set_param( 'client_request_id', 'upload-retry-0001' );
			$req->set_file_params(
				array(
					'file' => array(
						'name'     => 'p.jpg',
						'tmp_name' => $tmp,
						'type'     => 'image/jpeg',
						'error'    => UPLOAD_ERR_OK,
						'size'     => filesize( $tmp ),
					),
				)
			);
			return rest_do_request( $req );
		};

		$first = $upload();
		$this->assertSame( 201, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$second = $upload();
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( (int) $first->get_data()['id'], (int) $second->get_data()['id'] );
	}
}
