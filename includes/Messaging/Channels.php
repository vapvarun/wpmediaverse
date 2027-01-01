<?php
/**
 * Channels: the one chat of a place another plugin owns.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Messaging;

use WPMediaVerse\Core\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * A conversation that belongs to a place (a BuddyNext Space), not to its members.
 *
 * The place decides, on every request, who may read, write, react and moderate. A participant row
 * is only that member's own state (read position, mute, pin): it is made when they first open the
 * channel and never grants access by itself. So leaving the place closes the channel at once and
 * a place of any size needs no roster copied here.
 *
 * @since 2.8.3
 */
final class Channels {

	/**
	 * Value of mvs_conversations.type.
	 */
	public const TYPE = 'channel';

	/**
	 * What a member may do in a place's channel.
	 *
	 * @param string $container_type Place namespace, e.g. bn_space.
	 * @param int    $container_id   Place id.
	 * @param int    $user_id        Member.
	 * @return array{read:bool,write:bool,react:bool,moderate:bool}
	 */
	public static function access( string $container_type, int $container_id, int $user_id ): array {
		$none = array(
			'read'     => false,
			'write'    => false,
			'react'    => false,
			'moderate' => false,
		);
		if ( $user_id <= 0 || '' === $container_type || $container_id <= 0 ) {
			return $none;
		}

		/**
		 * Filters what a member may do in the channel of a place your plugin owns.
		 *
		 * Closed by default: a channel whose owner plugin is off can be opened by nobody.
		 *
		 * @since 2.8.3
		 *
		 * @param array{read:bool,write:bool,react:bool,moderate:bool} $access         Default all false.
		 * @param string                                               $container_type Place namespace.
		 * @param int                                                  $container_id   Place id.
		 * @param int                                                  $user_id        Member.
		 */
		$access = array_map( 'boolval', array_intersect_key( (array) apply_filters( 'mvs_channel_access', $none, $container_type, $container_id, $user_id ), $none ) ) + $none;

		return $access['read'] ? $access : $none;
	}

	/**
	 * The place a conversation belongs to, or null when it is not a channel.
	 *
	 * @param int $conversation_id Conversation id.
	 * @return array{type:string,id:int}|null
	 */
	public static function place_of( int $conversation_id ): ?array {
		return Plugin::container()->get( 'message_repository' )->channel_place( $conversation_id );
	}

	/**
	 * Channels this member has opened and may still read.
	 *
	 * @param int $user_id Member.
	 * @return int[] Conversation ids.
	 */
	public static function readable_ids( int $user_id ): array {
		$ids  = array();
		$rows = Plugin::container()->get( 'message_repository' )->channels_of_member( $user_id );

		/**
		 * Fires before a member's channels are checked one by one, so the plugin that owns the places can load
		 * what its `mvs_channel_access` answer needs for all of them at once.
		 *
		 * @since 2.8.3
		 *
		 * @param object[] $rows    Rows with id, container_type and container_id.
		 * @param int      $user_id Member.
		 */
		do_action( 'mvs_prime_channel_access', $rows, $user_id );

		foreach ( $rows as $row ) {
			if ( self::access( (string) $row->container_type, (int) $row->container_id, $user_id )['read'] ) {
				$ids[] = (int) $row->id;
			}
		}
		return $ids;
	}

	/**
	 * Members whose messages this member does not see in a channel: a block either way, unless they moderate it.
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $user_id         Member.
	 * @return int[] Empty for every other kind of conversation.
	 */
	public static function hidden_senders( int $conversation_id, int $user_id ): array {
		$place = self::place_of( $conversation_id );
		if ( ! $place || self::access( $place['type'], $place['id'], $user_id )['moderate'] ) {
			return array();
		}
		return array_map( 'intval', (array) Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $user_id ) );
	}

	/**
	 * The channel of a place, or 0 when nobody has opened it yet.
	 *
	 * @param string $container_type Place namespace.
	 * @param int    $container_id   Place id.
	 * @return int
	 */
	public static function find( string $container_type, int $container_id ): int {
		return Plugin::container()->get( 'message_repository' )->channel_id( sanitize_key( $container_type ), $container_id );
	}

	/**
	 * Open a place's channel as a member: made on the first visit, joined on each member's first visit.
	 *
	 * @param string $container_type Place namespace.
	 * @param int    $container_id   Place id.
	 * @param int    $user_id        Member opening it.
	 * @param string $title          Name to show in the conversation list; kept current.
	 * @return int Conversation id, 0 when this member may not read it.
	 */
	public static function open( string $container_type, int $container_id, int $user_id, string $title = '' ): int {
		$container_type = sanitize_key( $container_type );
		if ( ! self::access( $container_type, $container_id, $user_id )['read'] ) {
			return 0;
		}

		$repo  = Plugin::container()->get( 'message_repository' );
		$title = sanitize_text_field( $title );
		$id    = $repo->channel_id( $container_type, $container_id );
		if ( ! $id ) {
			// Two members opening it at the same moment must share one channel.
			$locks = new \WPMediaVerse\Repository\LockRepository();
			$lock  = 'mvs_channel_' . md5( $container_type . ':' . $container_id );
			if ( '0' === $locks->acquire( $lock, 5 ) ) {
				return 0;
			}
			$id = $repo->channel_id( $container_type, $container_id );
			if ( ! $id ) {
				$id = $repo->create_channel( $container_type, $container_id, $user_id, $title );
			}
			$locks->release( $lock );
		}
		if ( $id ) {
			$repo->join_channel( $id, $user_id, $title );
		}
		return $id;
	}

	/**
	 * Remove a place's channel with its messages, when the place itself is deleted.
	 *
	 * Files sent in it stay with the member who sent them, private to them.
	 *
	 * @param string $container_type Place namespace.
	 * @param int    $container_id   Place id.
	 */
	public static function delete( string $container_type, int $container_id ): void {
		$id = self::find( $container_type, $container_id );
		if ( $id ) {
			Plugin::container()->get( 'message_repository' )->delete_conversation( $id );
		}
	}
}
