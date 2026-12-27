<?php
/**
 * Reactions on already-delivered messages surface through the poll.
 *
 * Regression cover: a reaction never moves a message's
 * created_at, so poll() (which filters on created_at) skipped it and the other
 * participant saw nothing until a full reload. poll_reaction_updates() is the
 * companion query that closes that gap.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class MessagingReactionUpdatesTest extends WP_UnitTestCase {

	/**
	 * @var \WPMediaVerse\Messaging\MessagingService
	 */
	private $service;

	/**
	 * @var int Message author / one participant.
	 */
	private int $author;

	/**
	 * @var int The other participant, who reacts.
	 */
	private int $reactor;

	/**
	 * @var int A message from $author in the shared conversation.
	 */
	private int $message_id;

	public function set_up(): void {
		parent::set_up();

		$this->service = \WPMediaVerse\Core\Plugin::container()->get( 'messaging' );
		$this->author  = self::factory()->user->create();
		$this->reactor = self::factory()->user->create();

		$conversation     = $this->service->find_or_create_conversation( $this->author, $this->reactor );
		$conversation_id  = (int) $conversation['conversation_id'];
		$message          = $this->service->send_message( $conversation_id, $this->author, array( 'content' => 'hello' ) );
		$this->message_id = (int) $message['message_id'];

		// Make the fixture a genuinely ALREADY-DELIVERED message: backdate it
		// well past POLL_OVERLAP. poll() and poll_reaction_updates() split the
		// timeline at the swept cursor — messages created inside the sweep
		// window ship through poll() (with their reactions), so a just-created
		// message can never legitimately appear in reaction_updates. The
		// original tests created the message "now" and then asked
		// reaction_updates about it, which asserts a client state that cannot
		// exist; they only passed before the 2.2.0 disjointness bound landed.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}mvs_messages
				SET created_at = DATE_SUB( created_at, INTERVAL 10 MINUTE ),
					updated_at = DATE_SUB( updated_at, INTERVAL 10 MINUTE )
				WHERE id = %d",
				$this->message_id
			)
		);
	}

	/**
	 * A reaction on an already-seen message appears in reaction_updates.
	 *
	 * @return void
	 */
	public function test_reaction_add_surfaces_for_the_other_participant(): void {
		// The client's live cursor — well after the message was delivered.
		$since = gmdate( 'Y-m-d H:i:s' );

		// Nothing has changed yet.
		$this->assertSame( array(), $this->service->poll_reaction_updates( $this->author, $since ) );

		$this->service->add_reaction( $this->message_id, $this->reactor, 'love' );

		$updates = $this->service->poll_reaction_updates( $this->author, $since );

		$this->assertCount( 1, $updates );
		$this->assertSame( $this->message_id, $updates[0]['id'] );
		$this->assertSame( 'love', $updates[0]['reactions'][0]['emoji'] );
		$this->assertSame( array( $this->reactor ), $updates[0]['reactions'][0]['user_ids'] );
	}

	/**
	 * A reaction landing in the SAME SECOND as the cursor still surfaces.
	 *
	 * This is the 2.2.0 live-reaction loss. `updated_at` is a second-precision
	 * DATETIME and the client's cursor is the previous response's server_time, so
	 * when a reaction landed inside that same second the strict `updated_at >
	 * $since` comparison skipped it — and because the client then advanced its
	 * cursor, it was skipped FOREVER, leaving the reaction invisible until a full
	 * page reload. With a ~5s poll that lost roughly one reaction in five,
	 * reproduced live two-actor before the fix.
	 *
	 * Note the sibling test above sleeps 1s to "guard the 1s clock grain" — it
	 * worked AROUND this bug rather than catching it. This test deliberately does
	 * not sleep: `since` is the reaction's own second.
	 *
	 * @return void
	 */
	public function test_reaction_in_the_same_second_as_the_cursor_still_surfaces(): void {
		// The cursor a client would hold: the very second the reaction lands.
		$since = gmdate( 'Y-m-d H:i:s' );
		$this->service->add_reaction( $this->message_id, $this->reactor, 'love' );

		$updates = $this->service->poll_reaction_updates( $this->author, $since );

		$this->assertCount( 1, $updates, 'A same-second reaction must not be skipped by the cursor.' );
		$this->assertSame( $this->message_id, $updates[0]['id'] );
		$this->assertSame( 'love', $updates[0]['reactions'][0]['emoji'] );
	}

	/**
	 * A reaction REMOVAL also surfaces — the case a reactions-table scan misses.
	 *
	 * Removal is a hard delete with no timestamp of its own, so only the parent
	 * message's updated_at can carry it. The update reports an empty reaction set.
	 *
	 * @return void
	 */
	public function test_reaction_removal_surfaces_with_empty_set(): void {
		global $wpdb;
		$created = (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $this->message_id )
		);

		$this->service->add_reaction( $this->message_id, $this->reactor, 'love' );

		sleep( 1 );
		$since = gmdate( 'Y-m-d H:i:s' ); // after the add, before the remove
		sleep( 1 );
		$this->service->remove_reaction( $this->message_id, $this->reactor );

		$updates = $this->service->poll_reaction_updates( $this->author, $since );

		$this->assertCount( 1, $updates, 'A removal must be caught, not only an add.' );
		$this->assertSame( $this->message_id, $updates[0]['id'] );
		$this->assertSame( array(), $updates[0]['reactions'], 'The message reports no reactions after removal.' );

		// Sanity: the message itself was created before all of this.
		$this->assertLessThan( $since, $created );
	}

	/**
	 * A brand-new message is NOT double-reported here.
	 *
	 * New messages arrive through poll()'s own list (with their reactions); this
	 * companion query is only for messages created on or before `since`, so a
	 * message created after `since` must be excluded even if it has a reaction.
	 *
	 * @return void
	 */
	public function test_new_message_is_not_in_reaction_updates(): void {
		$since = gmdate( 'Y-m-d H:i:s' );
		sleep( 1 );

		$conversation = $this->service->find_or_create_conversation( $this->author, $this->reactor );
		$fresh        = $this->service->send_message( (int) $conversation['conversation_id'], $this->author, array( 'content' => 'new' ) );
		$this->service->add_reaction( (int) $fresh['message_id'], $this->reactor, 'wow' );

		$updates = $this->service->poll_reaction_updates( $this->author, $since );
		$ids     = array_map( static fn( array $u ): int => $u['id'], $updates );

		$this->assertNotContains( (int) $fresh['message_id'], $ids, 'A message created after `since` belongs in poll(), not reaction_updates.' );
	}

	/**
	 * A non-participant never sees another conversation's reaction updates.
	 *
	 * @return void
	 */
	public function test_non_participant_sees_nothing(): void {
		$outsider = self::factory()->user->create();
		global $wpdb;
		$created  = (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $this->message_id )
		);

		sleep( 1 );
		$this->service->add_reaction( $this->message_id, $this->reactor, 'love' );

		$this->assertSame(
			array(),
			$this->service->poll_reaction_updates( $outsider, $created ),
			'An outsider must not receive reaction updates for a conversation they are not in.'
		);
	}

	/**
	 * A deleted or unsent message is one note: no reactions, no quote, and no new reaction, in the
	 * thread and in the live poll.
	 *
	 * @dataProvider ways_to_remove
	 *
	 * @param string $remove Service method.
	 * @return void
	 */
	public function test_a_removed_message_has_no_reactions_or_quote( string $remove ): void {
		$thread = (int) $this->service->find_or_create_conversation( $this->author, $this->reactor )['conversation_id'];
		$reply  = (int) $this->service->send_message( $thread, $this->author, array( 'content' => 'a reply', 'parent_id' => $this->message_id ) )['message_id'];
		$this->assertTrue( $this->service->add_reaction( $reply, $this->reactor, 'like' ) );
		$this->service->$remove( $reply, $this->author );

		foreach ( array( $this->service->get_messages( $thread, $this->reactor ), $this->service->poll( $this->reactor, gmdate( 'Y-m-d H:i:s', time() - 60 ) ) ) as $rows ) {
			$row = array_column( $rows, null, 'id' )[ $reply ];
			$this->assertSame( '', $row->content );
			$this->assertSame( array(), $row->reactions );
			$this->assertObjectNotHasProperty( 'parent_preview', $row );
		}
		$this->assertFalse( $this->service->add_reaction( $reply, $this->reactor, 'love' ) );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function ways_to_remove(): array {
		return array(
			'delete' => array( 'delete_message' ),
			'unsend' => array( 'unsend_message' ),
		);
	}

	/**
	 * Both addresses answer with the same list.
	 *
	 * @return void
	 */
	public function test_conversations_answer_at_both_addresses(): void {
		wp_set_current_user( $this->author );
		$mine = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/me/conversations' ) );
		$list = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/conversations' ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertCount( 1, $list->get_data() );
		$this->assertEquals( $mine->get_data(), $list->get_data() );
	}

	/**
	 * The emoji and the name of one reaction are the same reaction: one from an app and one from the
	 * website count as 2, in the thread and in the live poll. The emoji row is written straight to the
	 * table, as sites have it from before 2.8.2.
	 *
	 * @return void
	 */
	public function test_an_emoji_and_its_name_are_one_reaction(): void {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s' );
		$this->service->add_reaction( $this->message_id, $this->reactor, 'like' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'mvs_message_reactions',
			array(
				'message_id' => $this->message_id,
				'user_id'    => $this->author,
				'emoji'      => "\u{1F44D}",
				'created_at' => $since,
			)
		);

		$conversation = $this->service->find_or_create_conversation( $this->author, $this->reactor );
		$messages     = $this->service->get_messages( (int) $conversation['conversation_id'], $this->author );
		$updates      = $this->service->poll_reaction_updates( $this->author, $since );

		foreach ( array( $messages[0]->reactions, $updates[0]['reactions'] ) as $reactions ) {
			$this->assertCount( 1, $reactions );
			$this->assertSame( 'like', $reactions[0]['emoji'] );
			$this->assertSame( 2, $reactions[0]['count'] );
			$this->assertEqualsCanonicalizing( array( $this->author, $this->reactor ), $reactions[0]['user_ids'] );
		}
	}

	/**
	 * What a client may send, and what every client gets back.
	 *
	 * @dataProvider reactions_sent
	 *
	 * @param string $sent     Value from the client.
	 * @param string $expected Value returned.
	 * @return void
	 */
	public function test_a_reaction_comes_back_by_name( string $sent, string $expected ): void {
		$this->assertTrue( $this->service->add_reaction( $this->message_id, $this->reactor, $sent ) );
		$this->assertSame( $expected, $this->service->get_message_reactions( $this->message_id )[0]['emoji'] );
	}

	/**
	 * @return array<string,array{string,string}>
	 */
	public static function reactions_sent(): array {
		return array(
			'heart'                 => array( "\u{2764}\u{FE0F}", 'love' ),
			'heart without variant' => array( "\u{2764}", 'love' ),
			'angry'                 => array( "\u{1F621}", 'angry' ),
			'a name'                => array( 'haha', 'haha' ),
			'an add-on reaction'    => array( 'celebrate', 'celebrate' ),
			'an emoji with no name' => array( "\u{1F64F}", "\u{1F64F}" ),
		);
	}
}
