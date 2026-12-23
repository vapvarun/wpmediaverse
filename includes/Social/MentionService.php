<?php
/**
 * Mention service.
 *
 * Parses @mentions from text, stores records, and triggers hooks.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Parses @mentions and stores records in the mentions table.
 */
class MentionService {

	/**
	 * Regex pattern for @mentions.
	 *
	 * Handles may contain dots and hyphens (maya-chen, first.last) but never
	 * end with one, so "@maya." at the end of a sentence still matches maya.
	 * The lookbehind skips the @ inside an email address.
	 *
	 * @var string
	 */
	const MENTION_PATTERN = '/(?<![\w.@])@([A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9_])?)/';

	/**
	 * Parse text for @mentions and store them.
	 *
	 * @param string   $text       Text to parse.
	 * @param int      $media_id   Media post ID.
	 * @param string   $context    Context: 'comment' or 'description'.
	 * @param int|null $comment_id Comment ID if context is comment.
	 * @return int[] Array of mentioned user IDs.
	 */
	public function parse_and_store( string $text, int $media_id, string $context = 'description', ?int $comment_id = null ): array {
		$usernames     = $this->extract_usernames( $text );
		$mentioned_ids = array();

		foreach ( $usernames as $username ) {
			$user = $this->resolve_user( $username );
			if ( ! $user ) {
				continue;
			}

			$this->store_mention( $media_id, $user->ID, $context, $comment_id );
			$mentioned_ids[] = $user->ID;
		}

		if ( ! empty( $mentioned_ids ) ) {
			/**
			 * Fires after mentions are parsed and stored.
			 *
			 * @since 1.0.0
			 *
			 * @param int   $media_id      Media post ID.
			 * @param int[] $mentioned_ids  User IDs that were mentioned.
			 * @param string $context       Context: 'comment' or 'description'.
			 * @param int|null $comment_id  Comment ID if applicable.
			 */
			do_action( 'mvs_mentions_created', $media_id, $mentioned_ids, $context, (int) $comment_id );
		}

		return $mentioned_ids;
	}

	/**
	 * Record @mentions in a media item's current description.
	 *
	 * Called after an upload and after an edit that changes the description.
	 * Only members not already recorded for this description are stored and
	 * notified, so re-saving an edit does not notify the same people again.
	 * The 'description' context existed but nothing ever called it (2.6.0).
	 * A story notifies nobody: its caption is not a published post.
	 *
	 * @since 2.6.0
	 *
	 * @param int $media_id Media ID.
	 * @return int[] Newly mentioned user IDs.
	 */
	public function sync_description( int $media_id ): array {
		global $wpdb;

		if ( 'story' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'status' ) ) {
			return array();
		}

		$description = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'description' );
		$author      = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'post_author' );
		$known       = array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT mentioned_user_id FROM {$wpdb->prefix}mvs_mentions WHERE media_id = %d AND context = 'description'",
					$media_id
				)
			)
		);

		$new = array();
		foreach ( $this->extract_usernames( wp_strip_all_tags( $description ) ) as $username ) {
			$user = $this->resolve_user( $username );
			// Mentioning yourself in your own description is not a mention.
			if ( ! $user || $author === (int) $user->ID || in_array( (int) $user->ID, $known, true ) ) {
				continue;
			}
			$this->store_mention( $media_id, (int) $user->ID, 'description', null );
			$new[] = (int) $user->ID;
		}

		if ( ! empty( $new ) ) {
			/** This action is documented in includes/Social/MentionService.php */
			do_action( 'mvs_mentions_created', $media_id, $new, 'description', 0 );
		}

		return $new;
	}

	/**
	 * The member a mention names: login, then profile handle (nicename).
	 *
	 * @since 2.6.3
	 *
	 * @param string $name Mentioned name, without the @.
	 * @return \WP_User|null
	 */
	private function resolve_user( string $name ): ?\WP_User {
		$user = get_user_by( 'login', $name ) ?: get_user_by( 'slug', $name );

		/**
		 * Filters the member a typed name or @handle resolves to, so a
		 * community plugin with its own handles (custom profile slugs) can
		 * answer. Also used by Pro document sharing.
		 *
		 * @since 2.6.3
		 *
		 * @param \WP_User|null $user  The member found so far, or null.
		 * @param string        $typed What was typed, without a leading @.
		 */
		$user = apply_filters( 'mvs_resolve_user', $user ?: null, $name );

		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * Extract @usernames from text.
	 *
	 * @param string $text Text to parse.
	 * @return string[] Array of usernames (without @ prefix).
	 */
	public function extract_usernames( string $text ): array {
		preg_match_all( self::MENTION_PATTERN, $text, $matches );
		return array_unique( $matches[1] );
	}

	/**
	 * Store a mention record.
	 *
	 * @param int      $media_id         Media post ID.
	 * @param int      $mentioned_user_id Mentioned user ID.
	 * @param string   $context          Context.
	 * @param int|null $comment_id       Comment ID.
	 */
	private function store_mention( int $media_id, int $mentioned_user_id, string $context, ?int $comment_id ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_mentions',
			array(
				'media_id'          => $media_id,
				'mentioned_user_id' => $mentioned_user_id,
				'context'           => $context,
				'comment_id'        => $comment_id,
				'created_at'        => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%d', '%s' )
		);
	}

	/**
	 * Get mentions for a user.
	 *
	 * @param int $user_id  User ID.
	 * @param int $per_page Items per page.
	 * @param int $page     Page number.
	 * @return array{items: array, total: int}
	 */
	public function get_for_user( int $user_id, int $per_page = 20, int $page = 1 ): array {
		global $wpdb;
		$table  = $wpdb->prefix . 'mvs_mentions';
		$offset = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE mentioned_user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id
			)
		);

		$items = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id, context, comment_id, created_at FROM {$table} WHERE mentioned_user_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
