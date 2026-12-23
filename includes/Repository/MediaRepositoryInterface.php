<?php
/**
 * Free/Pro boundary contract for MediaRepository.
 *
 * Pro accesses Free's media data layer exclusively through this interface,
 * resolved via `Plugin::free_service('media_repository')`. Direct
 * `use WPMediaVerse\Repository\MediaRepository` imports in Pro are
 * forbidden by CI (Phase 1e guard).
 *
 * @package WPMediaVerse
 * @since   1.2.0
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Centralised data-access contract for media items.
 *
 * Mirrors the public surface of {@see MediaRepository}. Every Free + Pro
 * caller that reads or writes media via this layer depends on this
 * interface — never on the concrete class — so the implementation can
 * evolve (caching layer, repository pattern, sharding) without touching
 * call sites.
 */
interface MediaRepositoryInterface {

	/**
	 * Get a single field for a media item.
	 *
	 * URL fields (`file_url`, `thumb_large`/`thumb_medium`/`thumb_thumb`) are
	 * always returned as signed URLs. Internal callers that need the raw stored
	 * value MUST use `get_raw()`.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name.
	 * @return mixed Value or null when not found. Signed string for URL fields.
	 */
	public function get( int $media_id, string $key );

	/**
	 * Get the raw stored value of a field — bypasses URL signing.
	 *
	 * INTERNAL USE ONLY (signing service, filesystem readers, find_by_url).
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name.
	 * @return mixed Raw value or null if not found.
	 */
	public function get_raw( int $media_id, string $key );

	/**
	 * Reverse-lookup a media_id from a stored file_url.
	 *
	 * @param string $url Raw URL.
	 * @return int Media ID, or 0 when the URL doesn't match any indexed media.
	 */
	public function find_by_url( string $url ): int;

	/**
	 * Long-lived signed URL for "broadcast" surfaces (BP activity feed,
	 * notification emails, embeds).
	 *
	 * @param int $media_id Media ID.
	 * @return string Signed URL valid for ~1 year, or empty string.
	 */
	public function get_broadcast_url( int $media_id ): string;

	/**
	 * Long-lived signed thumbnail URL for "broadcast" surfaces.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     'thumb_large' | 'thumb_medium' | 'thumb_thumb' or SignedUrlService size.
	 * @return string Signed URL valid for ~1 year, or empty string.
	 */
	public function get_broadcast_thumbnail_url( int $media_id, string $size = 'thumb_large' ): string;

	/**
	 * Viewer-aware signed thumbnail URL.
	 *
	 * Returns a signed thumbnail URL when the given viewer may see the media
	 * (owner / admin / permitted audience), else ''. Unlike
	 * get_broadcast_thumbnail_url() (anonymous, '' for any non-public media),
	 * this authorizes against a specific viewer so app-layer consumers can show
	 * the real poster for Members/Friends/Only-Me media to allowed viewers.
	 * Privacy is enforced at sign time and re-verified by /serve.
	 *
	 * @since 1.8.1
	 *
	 * @param int      $media_id  Media ID.
	 * @param string   $size      'thumb_large' | 'thumb_medium' | 'thumb_thumb' or SignedUrlService size.
	 * @param int|null $viewer_id Viewer to authorize against. Null = current user.
	 * @return string Signed URL when the viewer may view the media, else ''.
	 */
	public function get_thumbnail_url_for_viewer( int $media_id, string $size = 'thumb_large', ?int $viewer_id = null ): string;

	/**
	 * Viewer-aware signed URL for the FULL / original media file.
	 *
	 * The full-file analogue of get_thumbnail_url_for_viewer(): returns a signed
	 * `/serve` URL for the original when the viewer may see the media, else ''.
	 * Privacy is enforced at sign time and re-verified by /serve per request.
	 * Part of the Free<->Pro<->BuddyNext contract: BuddyNext's private-media
	 * lightbox resolves the full file strictly through this interface method
	 * (BN 1.0.7 MediaUrlResolver::descriptor()), so it must live on the contract,
	 * not just the concrete class.
	 *
	 * @since 2.0.0
	 *
	 * @param int      $media_id  Media ID.
	 * @param int|null $viewer_id Viewer to authorize against. Null = current user.
	 * @return string Signed full-file URL when the viewer may view the media, else ''.
	 */
	public function get_url_for_viewer( int $media_id, ?int $viewer_id = null ): string;

	/**
	 * Resolve the absolute filesystem path for a media file.
	 *
	 * INTERNAL USE ONLY. Frontend / template / REST callers MUST use
	 * `get($id, 'file_url')` so URLs flow through SignedUrlService.
	 *
	 * @param int $media_id Media ID.
	 * @return string|null Absolute path, or null when no valid file is reachable.
	 */
	public function get_filesystem_path( int $media_id ): ?string;

	/**
	 * Set a single field for a media item.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name.
	 * @param mixed  $value    Value to store.
	 */
	public function set( int $media_id, string $key, $value ): void;

	/**
	 * Set multiple fields atomically.
	 *
	 * @param int   $media_id Media ID.
	 * @param array $data     Field => value map.
	 */
	public function set_many( int $media_id, array $data ): void;

	/**
	 * What a media edit can change, read before the edit for announce_edit().
	 *
	 * @since 2.8.0
	 *
	 * @param int $media_id Media ID.
	 * @return array<string, string> Field => value.
	 */
	public function edit_snapshot( int $media_id ): array;

	/**
	 * Fire mvs_media_updated when an edit changed anything since the snapshot.
	 *
	 * @since 2.8.0
	 *
	 * @param int                   $media_id Media ID.
	 * @param array<string, string> $before   edit_snapshot() taken before the edit.
	 * @param int                   $actor    User who made the edit.
	 * @return string[] Fields that changed.
	 */
	public function announce_edit( int $media_id, array $before, int $actor ): array;

	/**
	 * Delete a single field.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name.
	 */
	public function delete( int $media_id, string $key ): void;

	/**
	 * Get every field (index columns + meta) for a media item.
	 *
	 * @param int $media_id Media ID.
	 * @return array Row data; empty array when not found.
	 */
	public function get_all( int $media_id ): array;

	/**
	 * Whether a media row exists.
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function exists( int $media_id ): bool;

	/**
	 * Look up a media row by slug.
	 *
	 * @param string $slug   Slug.
	 * @param string $status Status filter (default 'publish').
	 * @return array|null Row data or null.
	 */
	public function get_by_slug( string $slug, string $status = 'publish' ): ?array;

	/**
	 * The published item a /media/{name}/ link names: link name first, then a media number.
	 *
	 * @param string $name Link name or media number.
	 * @return array<string, mixed>|null
	 */
	public function find_by_link( string $name ): ?array;

	/**
	 * Bulk-load media rows.
	 *
	 * @param array $media_ids Media IDs.
	 * @return array Map of media_id → row data.
	 */
	public function get_batch( array $media_ids ): array;

	/**
	 * Look up a media_id by an arbitrary meta key/value pair.
	 *
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Meta value.
	 * @return int|null Media ID or null.
	 */
	public function find_by_meta( string $meta_key, string $meta_value ): ?int;

	/**
	 * Count published media items.
	 */
	public function count_published(): int;

	/**
	 * Count media items authored by a user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $status  Status filter.
	 */
	public function count_by_author( int $user_id, string $status = 'publish' ): int;

	/**
	 * Count every media row these members own, whatever its status or type.
	 *
	 * @since 2.8.2
	 *
	 * @param int[] $user_ids User IDs.
	 */
	public function count_by_authors( array $user_ids ): int;

	/**
	 * Count media items in a moderation status.
	 *
	 * @param string $status Moderation status.
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function count_by_moderation( string $status ): int;

	/**
	 * Get moderation counts grouped by status.
	 *
	 * @return array<string,int>
	 */
	public function get_moderation_counts(): array;

	/**
	 * Count media items in a BP group.
	 *
	 * @param string $group_id Group ID (string for compatibility).
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function count_by_group( string $group_id ): int;

	/**
	 * Get aggregated statistics for a media item.
	 *
	 * @param int $media_id Media ID.
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function get_stats( int $media_id ): ?array;

	/**
	 * Get aggregated statistics for a user across all their media.
	 *
	 * @param int $user_id User ID.
	 */
	public function get_user_stats( int $user_id ): array;

	/**
	 * Initialise the stats row for a new media item.
	 *
	 * @param int $media_id Media ID.
	 */
	public function init_stats( int $media_id ): bool;

	/**
	 * Increment a stats column.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $column   Column name.
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function increment_stat( int $media_id, string $column ): bool;

	/**
	 * Set a stats column to an absolute value.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $column   Column name.
	 * @param int    $value    New value.
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function set_stat( int $media_id, string $column, int $value ): bool;

	/**
	 * Record a per-viewer event row.
	 *
	 * @param int    $media_id   Media ID.
	 * @param int    $user_id    User ID.
	 * @param string $ip_hash    Hashed IP for de-duplication.
	 * @param string $event_type 'view' | 'play' | 'download' | …
	 */
	public function record_event( int $media_id, int $user_id, string $ip_hash, string $event_type = 'view' ): void;

	/**
	 * Prune events older than $days_old.
	 *
	 * @param int $days_old Retention days.
	 * @return int Rows deleted.
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function prune_events( int $days_old = 90 ): int;

	/**
	 * Get a media item's author ID.
	 *
	 * @param int $media_id Media ID.
	 */
	public function get_author( int $media_id ): int;

	/**
	 * Get the public permalink for a media item.
	 *
	 * @param int $media_id Media ID.
	 */
	public function get_permalink( int $media_id ): string;

	/**
	 * Insert a media row.
	 *
	 * @param array $data Field map.
	 * @return int|false Inserted ID or false.
	 */
	public function insert( array $data );

	/**
	 * Generate a unique slug from a title.
	 *
	 * @param string $title            Title.
	 * @param int    $exclude_media_id Optional. media_id to exclude from
	 *                                 the collision check (use when
	 *                                 re-slugging an existing media so its
	 *                                 own row doesn't trigger a suffix).
	 */
	public function generate_unique_slug( string $title, int $exclude_media_id = 0 ): string;

	/**
	 * Hard-delete a media row plus its meta + stats.
	 *
	 * @param int $media_id Media ID.
	 */
	public function delete_all( int $media_id ): void;

	/**
	 * Move a media row to the trash status.
	 *
	 * @param int $media_id Media ID.
	 */
	public function trash( int $media_id ): bool;

	/**
	 * Restore a media row from trash.
	 *
	 * @param int $media_id Media ID.
	 */
	public function restore( int $media_id ): bool;

	/**
	 * Cascading delete (row + meta + stats + downstream tables).
	 *
	 * @param int $media_id Media ID.
	 */
	public function delete_cascade( int $media_id ): bool;

	/**
	 * Delete rows in a media-keyed table whose media no longer exists.
	 *
	 * @since 2.4.2
	 *
	 * @param string $table Unprefixed table with a `media_id` column.
	 * @return int Rows deleted.
	 */
	public function delete_rows_without_media( string $table ): int;

	/**
	 * Purge the mvs_media_index + mvs_media_meta rows for an id and drop its row
	 * cache. Targeted row/meta cleanup for album/collection privacy rows on
	 * delete (they never touch the downstream tables delete_cascade() clears).
	 *
	 * @param int $media_id The mvs_media_index PK.
	 *
	 * @deprecated 2.6.2 Removal planned for 4.0.0.
	 */
	public function purge_index_record( int $media_id ): void;

	/**
	 * Tighten the privacy of every document sitting in the given folders.
	 *
	 * On the boundary interface because Pro's FolderService drives the T2
	 * cascade and must reach this WITHOUT writing `mvs_media_index` itself —
	 * Free owns that table (architecture invariant 6).
	 *
	 * Tightening only: rows already at or beyond the target are left alone, so
	 * an explicit `private` on one file outranks its container.
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $folder_ids Folder ids whose documents are affected.
	 * @param string $privacy    Target privacy.
	 * @param int    $limit      0 for no limit; above 0 caps the update for batching.
	 * @return int Rows changed.
	 */
	public function tighten_document_privacy_in_folders( array $folder_ids, string $privacy, int $limit = 0 ): int;

	/**
	 * How many documents a privacy tightening would change.
	 *
	 * Backs the confirmation copy, counted the same way the UPDATE selects so the
	 * number a member is shown is the number that moves.
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $folder_ids Folder ids.
	 * @param string $privacy    Target privacy.
	 * @return int
	 */
	public function count_documents_to_tighten( array $folder_ids, string $privacy ): int;

	/**
	 * How closed a privacy value is. Higher is more restrictive; -1 if unknown.
	 *
	 * @since 2.4.0
	 *
	 * @param string $privacy Privacy value.
	 * @return int
	 */
	public function privacy_level( string $privacy ): int;

	/**
	 * Every privacy value strictly looser than the given one.
	 *
	 * Exposed so a caller can tighten its OWN table with the same definition of
	 * "looser" this repository uses. Without it Pro would have to re-implement
	 * the ordering, and two copies of a privacy comparison drifting apart is a
	 * security bug rather than an inconsistency.
	 *
	 * @since 2.4.0
	 *
	 * @param string $privacy Privacy value.
	 * @return string[] Empty when nothing is looser, or the value is unknown.
	 */
	public function privacy_levels_looser_than( string $privacy ): array;

	/**
	 * Documents in one drive, optionally inside one folder.
	 *
	 * On the boundary interface because Pro's document REST surface lists a drive
	 * and must not query `mvs_media_index` itself (architecture invariant 6).
	 *
	 * Applies NO document permissions — the caller resolves a whole page through
	 * PermissionService in two queries, which is the only way that stays within
	 * budget. Filtering per row here would reintroduce the N+1 the design avoids.
	 *
	 * @since 2.4.0
	 *
	 * The one exception is `visible_to` (since 2.5.1): a plain-array viewer spec
	 * Pro's PermissionService builds, applied in SQL so a listing of someone
	 * else's drive counts and pages what the viewer can see in two queries.
	 *
	 * @param array $args author, folder_id, per_page, page, visible_to.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function drive_documents( array $args = array() ): array;

	/**
	 * Distinct drives (of `space`-privacy rows), folders and linked spaces in a
	 * drive listing — the bounded inputs Pro resolves to build `visible_to`.
	 *
	 * @since 2.5.1
	 *
	 * @param array    $args        drive_documents() args.
	 * @param string[] $want        Any of `drives`, `folders`, `spaces`.
	 * @param int      $skip_author Viewer whose own rows need no facet (the spec's
	 *                              `author` rung admits them); 0 for none.
	 * @return array{drives: array[], folders: int[], spaces: int[]}
	 */
	public function drive_document_facets( array $args, array $want = array( 'drives', 'folders', 'spaces' ), int $skip_author = 0 ): array;

	/**
	 * Published document ids whose TITLE matches a phrase, in title order.
	 *
	 * On the boundary interface for the same reason as `drive_documents()`: Pro
	 * owns document SEARCH and must not query `mvs_media_index` itself
	 * (architecture invariant 6). Pro's `SearchService` combines these
	 * candidates with its own FULLTEXT hits over extracted text — a file whose
	 * text is empty, which every PDF is by design, is findable only by name.
	 *
	 * @since 2.4.0
	 *
	 * @param string $query Search phrase. Escaped for LIKE by the implementation.
	 * @param int    $limit Maximum ids to return.
	 * @return int[]
	 */
	public function document_title_candidates( string $query, int $limit = 50 ): array;

	/**
	 * One page of the author leaderboard, plus how many members are ranked.
	 *
	 * On the boundary interface because Pro owns the leaderboard SURFACE while
	 * `mvs_media_index` stays this class's to query (architecture invariant 6).
	 * The page query, its total and `author_leaderboard_rank()` share one
	 * condition here, which is what stops a member's rank being computed against
	 * a different population from the board it is shown beside.
	 *
	 * @since 2.4.0
	 *
	 * @param string $metric   reactions|media_count.
	 * @param string $window   all|30d|7d.
	 * @param int    $per_page Rows per page (1-100).
	 * @param int    $page     1-based page.
	 * @return array{rows: array<int, array{user_id:int, score:int}>, total: int}
	 */
	public function author_leaderboard( string $metric, string $window, int $per_page = 20, int $page = 1 ): array;

	/**
	 * Where one member stands on that same board.
	 *
	 * @since 2.4.0
	 *
	 * @param string $metric  reactions|media_count.
	 * @param string $window  all|30d|7d.
	 * @param int    $user_id Member to locate.
	 * @return array{rank: int|null, score: int} Rank is null when unranked.
	 */
	public function author_leaderboard_rank( string $metric, string $window, int $user_id ): array;

	/**
	 * Media carrying a set of meta conditions, paginated, with a total.
	 *
	 * DOMAIN-NEUTRAL ON PURPOSE. Pro's stories bar is the first caller, but Free
	 * has no business knowing what a story is — the caller supplies the meta
	 * keys and this supplies the join, the privacy scoping and the paging.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args meta, authors, viewer_id, privacy, types, per_page, page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function media_with_meta( array $args = array() ): array;

	/**
	 * Distinct viewers per media since a per-media timestamp held in meta.
	 *
	 * The owner is never counted. Domain-neutral for the same reason as
	 * `media_with_meta()`.
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $media_ids      Media to count.
	 * @param string $since_meta_key Meta key holding each row's start timestamp.
	 * @return array<int, int> media_id => distinct viewers.
	 */
	public function viewer_counts_since_meta( array $media_ids, string $since_meta_key ): array;

	/**
	 * Public documents, for the public document listing page.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args per_page, page, doc_type.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function public_documents( array $args = array() ): array;

	/**
	 * Documents shared WITH a viewer, by direct grant.
	 *
	 * On the interface because it JOINS `mvs_media_index`, which Free owns. Pro's
	 * `/me/shared` route built this query itself at first, assigning the table to
	 * a variable — the documented grep blind spot, which survived both the
	 * architecture check and the duplication gate.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args user_id, roles, per_page, page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function documents_shared_with( array $args = array() ): array;

	/**
	 * Author, status and moderation status for many media rows, in one query.
	 *
	 * @since 2.6.2
	 *
	 * @param int[] $media_ids Media ids.
	 * @return array<int, array{author_id:int, status:string, moderation_status:string}>
	 */
	public function status_columns_many( array $media_ids ): array;

	/**
	 * The media id a permalink points at: the reverse of get_permalink().
	 *
	 * @since 2.6.2
	 *
	 * @param string $url URL.
	 * @return int Media id, 0 for none.
	 */
	public function id_from_permalink( string $url ): int;

	/**
	 * Move a media item to another drive (and folder).
	 *
	 * @since 2.6.2
	 *
	 * @param int    $media_id   Media id.
	 * @param string $drive_type Drive type.
	 * @param int    $drive_id   Drive id.
	 * @param int    $folder_id  Folder, 0 for the root.
	 * @return bool
	 */
	public function move_to_drive( int $media_id, string $drive_type, int $drive_id, int $folder_id = 0 ): bool;

	/**
	 * Chat files no message uses, uploaded before a cut-off.
	 *
	 * @since 2.6.2
	 *
	 * @param string $before UTC datetime.
	 * @param int    $limit  Batch size.
	 * @return int[]
	 */
	public function unsent_chat_media_ids( string $before, int $limit = 100 ): array;
}
