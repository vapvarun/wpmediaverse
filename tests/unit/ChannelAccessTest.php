<?php
/**
 * A place's channel: the place decides on every request who reads, writes, reacts and moderates.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Messaging\Channels;

class ChannelAccessTest extends WP_UnitTestCase {

	/** @var \WPMediaVerse\Messaging\MessagingService */
	private $service;

	/** @var array<int,string[]> user id => what the place allows. */
	private array $allowed = array();

	private int $ann;
	private int $bob;
	private int $eve;
	private int $channel;

	public function set_up(): void {
		parent::set_up();
		$this->service                        = Plugin::container()->get( 'messaging' );
		list( $this->ann, $this->bob, $this->eve ) = self::factory()->user->create_many( 3 );
		$this->allowed                        = array(
			$this->ann => array( 'read', 'write', 'react' ),
			$this->bob => array( 'read', 'write', 'react' ),
		);
		add_filter( 'mvs_channel_access', array( $this, 'answer' ), 10, 4 );
		$this->channel = Channels::open( 'test_place', 7, $this->ann, 'Garden' );
		Channels::open( 'test_place', 7, $this->bob, 'Garden' );
	}

	public function answer( $access, $type, $id, $user_id ): array {
		return 'test_place' === $type && 7 === $id ? array_fill_keys( $this->allowed[ $user_id ] ?? array(), true ) + $access : $access;
	}

	private function say( int $user_id, string $text, int $parent = 0 ): array {
		return $this->service->send_message( $this->channel, $user_id, array( 'content' => $text, 'parent_id' => $parent ) );
	}

	private function read( int $user_id ): array {
		return wp_list_pluck( $this->service->get_messages( $this->channel, $user_id ), 'content' );
	}

	public function test_one_channel_for_the_place_and_nobody_else_gets_in(): void {
		$this->assertGreaterThan( 0, $this->channel );
		$this->assertSame( $this->channel, Channels::open( 'test_place', 7, $this->bob ) );
		$this->assertSame( 0, Channels::open( 'test_place', 7, $this->eve ), 'an outsider cannot open it' );
		$this->assertNull( $this->service->get_conversation( $this->channel, $this->eve ) );
		$this->assertSame( 'not_participant', $this->say( $this->eve, 'hi' )['error'] );

		remove_filter( 'mvs_channel_access', array( $this, 'answer' ) );
		$this->assertNull( $this->service->get_conversation( $this->channel, $this->ann ), 'with the place plugin off, nobody reads it' );
	}

	public function test_losing_the_place_closes_every_door_at_once(): void {
		$id = $this->say( $this->ann, 'secret plan' )['message_id'];
		$this->assertTrue( $this->service->can_read_conversation( $this->channel, $this->bob ) );

		unset( $this->allowed[ $this->bob ] );
		$this->assertNull( $this->service->get_conversation( $this->channel, $this->bob ) );
		$this->assertFalse( $this->service->can_read_conversation( $this->channel, $this->bob ) );
		$this->assertSame( '', $this->service->get_participant_role( $this->channel, $this->bob ) );
		$this->assertFalse( $this->service->add_reaction( $id, $this->bob, 'like' ) );
		$this->assertSame( 'not_participant', $this->say( $this->bob, 'still here' )['error'] );
		$this->assertSame( array(), $this->service->get_conversations( $this->bob, 'channels' ) );
		$this->assertSame( 0, $this->service->count_conversations( $this->bob, 'channels' ) );
		$this->assertStringNotContainsString( 'secret plan', $this->poll( $this->bob ) );
	}

	/**
	 * The poll route's answer, as JSON.
	 */
	private function poll( int $user_id ): string {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'GET', '/mvs/v1/messages/poll' );
		$request->set_param( 'since', gmdate( 'c', time() - 60 ) );
		$request->set_param( 'conversation_id', $this->channel );
		return (string) wp_json_encode( rest_do_request( $request )->get_data() );
	}

	public function test_a_photo_sent_in_it_closes_with_the_place(): void {
		global $wpdb;
		$media = self::factory()->post->create( array( 'post_type' => 'mvs_media', 'post_author' => $this->ann ) );
		$repo  = Plugin::container()->get( 'media_repository' );
		if ( (int) $repo->get( $media, 'post_author' ) !== $this->ann ) {
			$wpdb->insert( $wpdb->prefix . 'mvs_media_index', array( 'media_id' => $media, 'post_author' => $this->ann ) );
		}
		$id = $this->say( $this->ann, 'look' )['message_id'];
		$wpdb->update( $wpdb->prefix . 'mvs_messages', array( 'media_id' => $media ), array( 'id' => $id ) );

		$this->assertTrue( $this->service->user_received_media( $this->bob, $media ) );
		unset( $this->allowed[ $this->bob ] );
		$this->assertFalse( $this->service->user_received_media( $this->bob, $media ) );
	}

	public function test_a_reader_reads_and_reacts_but_does_not_write(): void {
		$this->allowed[ $this->bob ] = array( 'read', 'react' );
		$id                          = $this->say( $this->ann, 'news' )['message_id'];
		$this->assertSame( array( 'news' ), $this->read( $this->bob ) );
		$this->assertSame( 'channel_read_only', $this->say( $this->bob, 'me too' )['error'] );
		$this->assertTrue( $this->service->add_reaction( $id, $this->bob, 'like' ) );

		$this->allowed[ $this->bob ] = array( 'read' );
		$this->assertFalse( $this->service->add_reaction( $id, $this->bob, 'like' ), 'an archived place takes no reaction' );
	}

	public function test_only_a_moderator_of_the_place_removes_someone_elses_message(): void {
		$id = $this->say( $this->ann, 'rude words' )['message_id'];
		$this->assertSame( 'not_sender', $this->service->delete_message( $id, $this->bob )['error'] );
		$this->assertSame( 'not_found', $this->service->delete_message( $id, $this->eve )['error'] );

		$this->allowed[ $this->bob ][] = 'moderate';
		$this->assertTrue( $this->service->delete_message( $id, $this->bob )['success'] );
		$this->assertSame( array( '' ), $this->read( $this->ann ) );

		// The right is the channel's only: a private conversation stays its sender's.
		$direct = (int) $this->service->find_or_create_conversation( $this->ann, $this->bob )['conversation_id'];
		$dm     = $this->service->send_message( $direct, $this->ann, array( 'content' => 'private' ) )['message_id'];
		$this->assertSame( 'not_sender', $this->service->delete_message( $dm, $this->bob )['error'] );
	}

	public function test_it_stays_out_of_the_inbox_the_unread_number_and_the_plain_poll(): void {
		$since = gmdate( 'c', time() - 60 );
		$told  = null;
		$grab  = static function ( $message_id, $conversation_id, $sender_id, $recipients ) use ( &$told ) {
			$told = $recipients;
		};
		add_action( 'mvs_message_sent', $grab, 10, 4 );
		$this->say( $this->ann, 'busy chat' );
		remove_action( 'mvs_message_sent', $grab );

		$this->assertSame( array(), $told, 'nobody is rung for every line' );
		$this->assertSame( 0, $this->service->get_total_unread( $this->bob ) );
		$this->assertSame( array(), $this->service->get_conversations( $this->bob ) );
		$this->assertSame( array(), $this->service->poll( $this->bob, $since ) );

		$rows = $this->service->get_conversations( $this->bob, 'channels' );
		$this->assertSame( array( $this->channel ), array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		$this->assertStringContainsString( 'busy chat', $this->poll( $this->bob ) );
	}

	public function test_blocked_members_do_not_see_each_other_but_a_moderator_sees_all(): void {
		$first = $this->say( $this->ann, 'from ann' )['message_id'];
		$this->say( $this->ann, 'more from ann' );
		$reply = $this->say( $this->bob, 'from bob', $first )['message_id'];
		$this->assertGreaterThan( 0, $reply );
		Plugin::container()->get( 'reports' )->block_user( $this->bob, $this->ann );

		$this->assertSame( array( 'from bob' ), $this->read( $this->bob ) );
		$this->assertStringNotContainsString( 'from ann', (string) wp_json_encode( $this->service->get_messages( $this->channel, $this->bob ) ), 'nor in the quote' );
		$this->assertStringNotContainsString( 'from ann', $this->poll( $this->bob ) );
		$this->assertSame( array(), $this->service->search_messages( $this->channel, $this->bob, 'ann' ) );

		$this->allowed[ $this->bob ][] = 'moderate';
		$this->assertContains( 'from ann', $this->read( $this->bob ) );
	}

	public function test_a_newcomer_reads_the_history_without_it_counting_as_unread(): void {
		$this->say( $this->ann, 'old news' );
		$this->allowed[ $this->eve ] = array( 'read', 'write' );
		$this->assertSame( $this->channel, Channels::open( 'test_place', 7, $this->eve, 'Garden' ) );
		$this->assertSame( array( 'old news' ), $this->read( $this->eve ) );
		$this->assertSame( 0, $this->service->get_conversation_unread_count( $this->channel, $this->eve ) );

		// Hiding it from the list and coming back keeps the history: it is the place's.
		$this->service->leave_conversation( $this->channel, $this->eve );
		$this->assertNull( $this->service->get_conversation( $this->channel, $this->eve ) );
		Channels::open( 'test_place', 7, $this->eve, 'Garden' );
		$this->assertSame( array( 'old news' ), $this->read( $this->eve ) );
	}

	public function test_deleting_the_place_removes_its_chat_only(): void {
		global $wpdb;
		$this->service->add_reaction( $this->say( $this->ann, 'bye' )['message_id'], $this->bob, 'like' );
		$direct = (int) $this->service->find_or_create_conversation( $this->ann, $this->bob )['conversation_id'];
		$this->service->send_message( $direct, $this->ann, array( 'content' => 'keep me' ) );

		Channels::delete( 'test_place', 7 );
		$this->assertSame( 0, Channels::find( 'test_place', 7 ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_messages WHERE conversation_id = %d", $this->channel ) ) );
		$this->assertCount( 1, $this->service->get_messages( $direct, $this->bob ) );
	}
}
