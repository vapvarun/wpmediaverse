<?php
/**
 * The site's word check on what members write about their media.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

use WPMediaVerse\Messaging\MessagingService;

defined( 'ABSPATH' ) || exit;

/**
 * One question before a caption, name or comment is saved, and one announcement after, for every
 * kind of item. Messages have their own pair: mvs_message_content_check and mvs_message_sent.
 *
 * @since 2.8.3
 */
final class MemberText {

	/**
	 * Characters the title column of a media item or document holds.
	 */
	public const TITLE_LENGTH = 255;

	/**
	 * Refuse a title longer than the column holds, counted as it is stored: a "<" is kept as "&lt;", four characters.
	 *
	 * @param string $title Title as typed or as stored (title_to_save() twice changes nothing).
	 * @return \WP_Error|null
	 */
	public static function title_too_long( string $title ): ?\WP_Error {
		if ( mb_strlen( \WPMediaVerse\Core\TemplateHelpers::title_to_save( $title ) ) <= self::TITLE_LENGTH ) {
			return null;
		}
		return new \WP_Error( 'mvs_title_too_long', self::title_too_long_message(), array( 'status' => 400 ) );
	}

	/**
	 * What a member is told when a title is too long.
	 *
	 * @return string
	 */
	public static function title_too_long_message(): string {
		/* translators: %d: number of characters. */
		return sprintf( __( 'That title is too long. Use up to %d characters, and put the rest in the description. A < sign counts as 4 characters.', 'wpmediaverse' ), self::TITLE_LENGTH );
	}

	/**
	 * Why these words may not be saved, or null when they may.
	 *
	 * Call after every other refusal and before the write.
	 *
	 * @param string                $kind      media, document, album, collection, folder or comment.
	 * @param int                   $object_id Item being edited, 0 for a new one.
	 * @param int                   $user_id   Member writing.
	 * @param array<string, string> $fields    Field name (title, description, content) => new text.
	 * @param array<string, mixed>  $context   Where it goes: space_id, media_id, drive_type, drive_id, created_at.
	 * @param array<string, string> $before    Stored text of the same fields; an unchanged field is not asked about.
	 * @return \WP_Error|null
	 */
	public static function refusal( string $kind, int $object_id, int $user_id, array $fields, array $context = array(), array $before = array() ): ?\WP_Error {
		$too_long = in_array( $kind, array( 'media', 'document' ), true ) ? self::title_too_long( (string) ( $fields['title'] ?? '' ) ) : null;
		if ( $too_long ) {
			return $too_long;
		}

		$asked = array();
		foreach ( $fields as $field => $text ) {
			$text = MessagingService::moderation_text( (string) $text );
			if ( '' !== $text && MessagingService::moderation_text( (string) ( $before[ $field ] ?? '' ) ) !== $text ) {
				$asked[ $field ] = $text;
			}
		}
		if ( ! $asked ) {
			return null;
		}

		/**
		 * Filters whether a member's words about their media may be saved.
		 *
		 * Return a WP_Error to refuse them; its message is shown to the member. Fires for a new item
		 * and for an edit, before anything is written.
		 *
		 * @since 2.8.3
		 *
		 * @param true|\WP_Error        $result    Default true.
		 * @param array<string, string> $asked     Field name => text as a reader sees it, then each link's address. New or changed fields only.
		 * @param string                $kind      media, document, album, collection, folder or comment.
		 * @param int                   $object_id Item being edited, 0 for a new one.
		 * @param int                   $user_id   Member writing.
		 * @param array<string, mixed>  $context   Where it goes: space_id, media_id, drive_type, drive_id, created_at.
		 */
		$result = apply_filters( 'mvs_member_text_check', true, $asked, $kind, $object_id, $user_id, $context );

		return is_wp_error( $result ) ? $result : null;
	}

	/**
	 * Announce that words refusal() allowed are saved.
	 *
	 * @param string $kind      Same kind as in refusal().
	 * @param int    $object_id Saved item.
	 * @param int    $user_id   Member who wrote.
	 */
	public static function saved( string $kind, int $object_id, int $user_id ): void {
		/**
		 * Fires after a member's words about their media are saved.
		 *
		 * @since 2.8.3
		 *
		 * @param string $kind      media, document, album, collection, folder or comment.
		 * @param int    $object_id Saved item.
		 * @param int    $user_id   Member who wrote.
		 */
		do_action( 'mvs_member_text_saved', $kind, $object_id, $user_id );
	}
}
