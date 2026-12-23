<?php
/**
 * Free/Pro boundary contract for TemplateHelpers.
 *
 * Pro accesses Free's template-rendering utilities exclusively through
 * this interface, resolved via `Plugin::free_service('template_helpers')`.
 * Direct `use WPMediaVerse\Core\TemplateHelpers` imports in Pro are
 * forbidden by CI (Phase 1e guard).
 *
 * @package WPMediaVerse
 * @since   1.2.0
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Shared template-rendering primitives reused across templates, blocks,
 * shortcodes, BuddyPress integrations, and Pro feed cards.
 */
interface TemplateHelpersInterface {

	/**
	 * Query parameter Explore searches with. See explore_search().
	 *
	 * On the interface so Pro can name it without touching a Free class.
	 *
	 * @since 2.6.0
	 *
	 * @var string
	 */
	public const EXPLORE_SEARCH_PARAM = 'q';

	/**
	 * Get a signed thumbnail URL for a media item at the requested size.
	 *
	 * @param int      $media_id Media ID.
	 * @param string   $size     'large' | 'medium' | 'thumbnail'.
	 * @param int      $ttl      Optional TTL override. 0 = signing service default.
	 * @param int|null $user_id  Optional viewer override; null = current user.
	 * @return string Signed URL or empty string.
	 */
	public function get_thumb_url( int $media_id, string $size = 'large', int $ttl = 0, ?int $user_id = null ): string;

	/**
	 * Get the lightbox URL respecting the admin-chosen image source setting.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $file_url Legacy parameter — ignored; resolution happens from $media_id.
	 * @return string Signed URL or empty string.
	 */
	public function get_lightbox_url( int $media_id, string $file_url = '' ): string;

	/**
	 * Get the canonical media type ('image' | 'video' | 'audio' | 'document').
	 *
	 * @param int $media_id Media ID.
	 */
	public function get_media_type( int $media_id ): string;

	/**
	 * Get the public profile URL for a user.
	 *
	 * @param int $user_id User ID.
	 */
	public function get_user_profile_url( int $user_id ): string;

	/**
	 * Get the display name for a user with sensible fallbacks.
	 *
	 * @param int $user_id User ID.
	 */
	public function get_display_name( int $user_id ): string;

	/**
	 * Render a media thumbnail (image / video poster / audio card / placeholder).
	 *
	 * @param int   $media_id Media ID.
	 * @param array $args     Render arguments (size, alt, class, etc.).
	 * @return string Rendered HTML.
	 */
	public function media_thumbnail( int $media_id, array $args = array() ): string;

	/**
	 * The review marker ("Under review", "Not approved") for a grid tile.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $media_row Media index row (needs moderation_status).
	 * @return string Escaped markup, or ''.
	 */
	public function review_badge( array $media_row ): string;

	/**
	 * The <track> for a video's captions, or '' when it has none.
	 *
	 * @param int $media_id Media ID.
	 * @return string Escaped <track> markup, or ''.
	 */
	public function captions_track( int $media_id ): string;

	/**
	 * SVG icon — play indicator overlaid on video thumbnails.
	 */
	public function icon_play_svg(): string;

	/**
	 * SVG icon — music note for audio cards.
	 */
	public function icon_music_svg(): string;

	/**
	 * SVG icon — image placeholder for empty states.
	 */
	public function icon_image_svg(): string;

	/**
	 * SVG icon — image-with-plus for upload affordances.
	 */
	public function icon_image_plus_svg(): string;

	/**
	 * Echo a grid thumbnail directly (template-friendly).
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     Size token.
	 * @param string $alt      Alt text.
	 */
	public function render_grid_thumbnail( int $media_id, string $size = 'large', string $alt = '' ): void;

	/**
	 * Echo a full grid card (thumbnail + stats + caption).
	 *
	 * @param int   $media_id Media ID.
	 * @param array $stats    Pre-fetched stats payload (avoids N+1).
	 * @param array $options  Render options.
	 */
	public function render_grid_item( int $media_id, array $stats = array(), array $options = array() ): void;

	/**
	 * Bulk-load engagement stats for a list of media IDs.
	 *
	 * @param array $media_ids Media IDs.
	 * @return array Map keyed by media_id.
	 */
	public function bulk_get_stats( array $media_ids ): array;

	/**
	 * Resolve the parent route (back-link target) for a given context.
	 *
	 * @param string $context Context slug.
	 * @param array  $args    Context-specific args.
	 * @return array|null { url, label } or null.
	 */
	public function get_parent_route( string $context, array $args = array() ): ?array;

	/**
	 * Echo the `← Back to {parent}` link for a given context.
	 *
	 * @param string $context Context slug.
	 * @param array  $args    Context-specific args.
	 */
	public function render_back_link( string $context, array $args = array() ): void;

	/**
	 * Return a canonical frontend/block empty-state panel (Coding Rule #11).
	 *
	 * @param array $args { icon, title, message, actions[], class }
	 * @return string Escaped HTML.
	 */
	public function render_block_empty_state( array $args = array() ): string;

	/**
	 * Return a canonical admin empty-state panel (Coding Rule #11).
	 *
	 * @param array $args { icon, title, message, tone ('' or 'success'), actions (caller-escaped HTML) }
	 * @return string Escaped HTML.
	 */
	public function render_admin_empty_state( array $args = array() ): string;

	/**
	 * Return the shared MediaVerse admin page header, ending in `.wp-header-end`.
	 *
	 * @param array<string,string> $args { title (required), icon, badge, description, actions (caller-escaped HTML) }
	 * @return string Escaped HTML.
	 */
	public function render_admin_page_header( array $args ): string;

	/**
	 * Return the toolbar that sits above a panel's list or grid.
	 *
	 * On the interface so Pro's document drive renders the SAME toolbar as
	 * Free's dashboard panels rather than its own private one — which is how
	 * five list surfaces ended up with five different answers to "how do I find
	 * one of these".
	 *
	 * @since 2.4.0
	 *
	 * @param array $args { id, form, hidden[], search[], count, filters[], sort[], order[], submit, class }
	 * @return string Escaped HTML.
	 */
	public function render_panel_toolbar( array $args = array() ): string;

	/**
	 * Where Explore lives: the mapped Explore page, else /media/.
	 *
	 * @since 2.6.0
	 *
	 * @return string
	 */
	public function explore_url(): string;

	/**
	 * The Explore search term (`q`, or a legacy `s`) from the current request.
	 *
	 * @since 2.6.0
	 *
	 * @return string
	 */
	public function explore_search(): string;

	/**
	 * The empty Explore feed panel, saying why it is empty. See TemplateHelpers::render_explore_empty_state().
	 *
	 * @since 2.8.2
	 *
	 * @param array<string,mixed> $args archive_url, search, filter_tag, filter_cat, invalid_tag, invalid_cat.
	 * @return string Escaped HTML.
	 */
	public function render_explore_empty_state( array $args ): string;
}
