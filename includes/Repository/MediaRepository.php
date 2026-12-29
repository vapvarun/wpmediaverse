<?php
/**
 * Centralized media data repository.
 *
 * Reads/writes media attributes from custom tables instead of wp_postmeta.
 * Core fields go to mvs_media_index (one row per media).
 * Optional/sparse fields go to mvs_media_meta (key-value).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Repository;

use WPMediaVerse\Core\MediaTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Centralized media data access layer.
 *
 * Resolved via the service container under the `media_repository` key.
 * Pro callers obtain the instance through `Plugin::free_service('media_repository')`.
 * Phase 1c of the 1.2.0 refactor flipped this from static utilities to an
 * instance-methods class implementing MediaRepositoryInterface so the
 * implementation can evolve (caching, instrumentation, decorator wrappers)
 * without touching call sites.
 */
class MediaRepository implements MediaRepositoryInterface {

	/**
	 * Tables holding rows keyed by `media_id` that die with the media.
	 *
	 * Every delete purges these through delete_cascade(), and Migrator v32 uses
	 * the same list to clear rows left behind before the cascade covered them -
	 * one list, so the two cannot drift. `mvs_messages` is deliberately absent: a
	 * conversation keeps its message when the shared file goes, and the chat
	 * shows it as no longer available.
	 *
	 * @var string[]
	 */
	public const MEDIA_CHILD_TABLES = array(
		'mvs_media_stats',
		'mvs_media_views',
		'mvs_media_meta',
		'mvs_reactions',
		'mvs_favorites',
		'mvs_mentions',
		'mvs_album_items',
		'mvs_notifications',
		'mvs_activity',
		// Deleted by media_id alone. Safe only while every grant targets media:
		// the column is shared with Pro folder grants (target_type 'folder', where
		// media_id holds a FOLDER id), which nothing writes today. If folder
		// sharing is ever built, filter this delete on target_type first, or
		// deleting document N wipes the grants on folder N.
		'mvs_access_grants',
		'mvs_media_spaces',
	);

	/**
	 * Columns that live in mvs_media_index (core, queried frequently).
	 *
	 * @var string[]
	 */
	private static array $index_columns = array(
		'title',
		'slug',
		'description',
		'post_author',
		'status',
		'media_type',
		'privacy',
		'moderation_status',
		'file_url',
		'file_path',
		'file_type',
		'file_size',
		'file_hash',
		'width',
		'height',
		'duration',
		'album_id',
		// Added by Migrator v27 for the document library. It MUST be listed here:
		// without it `set( $id, 'folder_id', … )` writes to mvs_media_meta
		// instead of the column, so the column stays 0, `KEY doc_listing`
		// matches nothing, and every drive listing and privacy cascade silently
		// finds no documents. Caught by the P3.8 cascade tests.
		'folder_id',
		// Added by Migrator v29 for Space drives (Phase 11 G1), and listed here
		// for exactly the reason the comment above gives: without it,
		// `set( $id, 'drive_id', … )` would write to mvs_media_meta instead of
		// the column, `KEY drive_listing` would match nothing, and every
		// drive-scoped listing would silently come back empty.
		'drive_type',
		'drive_id',
		'view_count',
		'reaction_count',
		'is_featured',
		'created_at',
		'updated_at',
	);

	/**
	 * Map of thumbnail meta keys to SignedUrlService size names.
	 *
	 * @var array<string,string>
	 */
	private static array $thumb_size_map = array(
		'thumb_large'  => 'large',
		'thumb_medium' => 'medium',
		'thumb_thumb'  => 'thumbnail',
	);

	/**
	 * Per-request value cache — `[media_id => [key => value]]`.
	 *
	 * Populated lazily by `get_raw()` and eagerly by `prefetch()`. Cleared
	 * for a given media_id whenever `set()` / `set_many()` / `delete()`
	 * mutates that row. NOT a cross-request cache — request lifetime only,
	 * so process restarts and CLI invocations always read fresh.
	 *
	 * Why this matters: render paths (BP activity, lightbox, dashboard
	 * cards) call `get($id, 'title')`, then `get($id, 'file_url')`, then
	 * `get($id, 'privacy')` — three round-trips per media. At 20 activities
	 * × 6 media each that's 360 queries. With this cache, each media is
	 * one query for the index columns + one for any meta lookups, regardless
	 * of how many times it's read in the same request.
	 *
	 * @since 1.2.1
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $row_cache = array();

	/**
	 * Request-scope gallery badge counts, viewer|filter => media_id => count (gallery_tile_counts()).
	 *
	 * @var array<string,array<int,int>>
	 */
	private static array $tile_counts = array();

	/**
	 * Request-scope gallery badge kinds, viewer|filter => cover media_id => distinct media types (gallery_tile_kinds()).
	 *
	 * @var array<string,array<int,string[]>>
	 */
	private static array $tile_kinds = array();

	/**
	 * Blocked-author ids per viewer, for this request only.
	 *
	 * Both query() and query_count() build through build_query_parts(), so a
	 * single listing asked ReportService for the same block list twice. It is
	 * an indexed lookup and cheap, but it is also the same answer both times.
	 *
	 * @since 2.5.0
	 *
	 * @var array<int, int[]>
	 */
	private static array $blocked_cache = array();

	/**
	 * Tracks media_ids that have had ALL their meta loaded via prefetch.
	 * Without this, a meta-miss in `$row_cache` could mean either "not
	 * loaded yet" or "loaded and confirmed absent." Indexed columns are
	 * fully covered by the row insert in `prefetch_index()`, so the gap
	 * is meta-only.
	 *
	 * @since 1.2.1
	 *
	 * @var array<int, true>
	 */
	private static array $meta_fully_loaded = array();

	/**
	 * Clear the in-process row/meta caches.
	 *
	 * WordPress's normal request lifecycle never needs this — one PHP process
	 * serves one request, so a stale row is never possible. PHPUnit is
	 * different: `WP_UnitTestCase` runs every test in a class in ONE process,
	 * and several test classes `TRUNCATE TABLE mvs_media_index` in their own
	 * `tear_down()` to reset state between tests. `TRUNCATE` resets
	 * `AUTO_INCREMENT`, so a later test can legitimately get the SAME
	 * `media_id` an earlier test used and already deleted — but `$row_cache`
	 * and `$meta_fully_loaded` are keyed by that id and were never told the
	 * row is gone, so the later test silently reads the EARLIER test's
	 * cached data (wrong author, wrong media_type, etc.) instead of its own.
	 *
	 * Found 2026-08-11 chasing `ChallengeServiceTest` failures that looked
	 * like real validation bugs (a valid submission refused as
	 * `mvs_challenge_invalid_media`) but reproduced as correct in every
	 * standalone repro — only failing inside the full test class, after an
	 * earlier test (`test_submit_entry_with_others_media_returns_error`)
	 * had already populated the cache for a media_id a later test's insert
	 * went on to reuse. See plan/2026-08-11-pro-competitions-test-triage-plan.md.
	 *
	 * Call from a test class's `tear_down()`, after truncating
	 * `mvs_media_index`, not before — order doesn't matter to the cache
	 * itself, but calling it after keeps the two "reset everything" steps
	 * adjacent and easy to read as one unit.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function reset_test_cache(): void {
		self::$row_cache         = array();
		self::$meta_fully_loaded = array();
		self::$blocked_cache     = array();
		self::$tile_counts       = array();
		self::$tile_kinds        = array();
		self::$cpt_id_memo       = array();
	}

	/**
	 * Get a single field for a media item.
	 *
	 * Checks mvs_media_index first (core fields), then mvs_media_meta (sparse fields).
	 *
	 * URL fields are special-cased to return SIGNED URLs via SignedUrlService:
	 * - `file_url` — signed full-file URL via `SignedUrlService::generate`.
	 * - `thumb_large` / `thumb_medium` / `thumb_thumb` — signed thumbnail URLs
	 *   via `SignedUrlService::generate_thumbnail` (skip-privacy at sign time;
	 *   serve endpoint re-applies access control).
	 *
	 * Every caller (REST controllers, templates, BP integration, blocks)
	 * automatically receives token-bearing URLs that flow through the gated
	 * uploads serve endpoint. Returns empty string when the signing service
	 * is unavailable.
	 *
	 * Internal callers that need the raw stored URL (the signing service
	 * itself, the upload pipeline backfilling thumb_large, presence checks,
	 * find_by_url reverse-lookup) MUST use `get_raw()`.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name (without _mvs_ prefix).
	 * @return mixed|null Value or null if not found. For URL fields: signed URL string or empty string.
	 */
	public function get( int $media_id, string $key ) {
		if ( 'file_url' === $key ) {
			return $this->sign_file_url( $media_id );
		}

		if ( isset( self::$thumb_size_map[ $key ] ) ) {
			return $this->sign_thumbnail_url( $media_id, self::$thumb_size_map[ $key ] );
		}

		return $this->get_raw( $media_id, $key );
	}

	/**
	 * Get the raw stored value of a field — bypasses URL signing.
	 *
	 * INTERNAL USE ONLY. Reserved for callers that need the literal stored
	 * value: SignedUrlService (signs URLs and serves files), filesystem-path
	 * resolution, find_by_url reverse lookup. Frontend / template / block /
	 * REST callers MUST use `get()` so URLs flow through SignedUrlService.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name (without _mvs_ prefix).
	 * @return mixed|null Raw value or null if not found.
	 */
	public function get_raw( int $media_id, string $key ) {
		// Tier 1: per-request cache hit.
		if ( isset( self::$row_cache[ $media_id ] ) && array_key_exists( $key, self::$row_cache[ $media_id ] ) ) {
			return self::$row_cache[ $media_id ][ $key ];
		}

		// Tier 1b: prefetch()/get_all() loaded ALL meta for this media, so a
		// meta key absent from the cache is confirmed-absent — return null with
		// no query. Without this, absent-key reads (e.g. has_resolvable_thumbnail
		// probing thumb_*_path sizes that were never generated) re-query once per
		// key per tile and defeat the prefetch. Index columns are excluded: they
		// are fully covered by the cached index row, so a missing index key means
		// the row genuinely isn't cached yet and must fall through to the query.
		if ( isset( self::$meta_fully_loaded[ $media_id ] ) && ! in_array( $key, self::$index_columns, true ) ) {
			return null;
		}

		global $wpdb;

		if ( in_array( $key, self::$index_columns, true ) ) {
			// Index miss for this media → load the whole row at once. Reads
			// of subsequent index columns become free.
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$media_id
				),
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				// Don't cache the absent state — a subsequent insert under
				// the same media_id (rare but valid) would see stale.
				return null;
			}
			if ( ! isset( self::$row_cache[ $media_id ] ) ) {
				self::$row_cache[ $media_id ] = array();
			}
			foreach ( $row as $col => $val ) {
				self::$row_cache[ $media_id ][ $col ] = $val;
			}
			return self::$row_cache[ $media_id ][ $key ] ?? null;
		}

		// Meta miss — single key fetch. Caching the result skips repeat
		// fetches in the same request without firing a wasted query for
		// keys that genuinely don't exist.
		$value = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->prefix}mvs_media_meta WHERE media_id = %d AND meta_key = %s",
				$media_id,
				$key
			)
		);
		if ( ! isset( self::$row_cache[ $media_id ] ) ) {
			self::$row_cache[ $media_id ] = array();
		}
		self::$row_cache[ $media_id ][ $key ] = $value;
		return $value;
	}

	/**
	 * Eagerly load index rows + ALL meta for a list of media IDs.
	 *
	 * Render paths (BP activity stream, lightbox, dashboard) typically need
	 * 4-6 keys per media item across N items. Without prefetch that's 4N-6N
	 * queries (one per key per item). With prefetch it's 2 queries total:
	 * one for index columns, one for meta — both keyed `WHERE media_id IN
	 * (…)`. Subsequent `get()` calls hit the request cache (free).
	 *
	 * Idempotent — re-prefetching already-cached IDs is a no-op.
	 * Safe to call with mixed (cached + uncached) IDs; the SQL filters down
	 * to the uncached subset.
	 *
	 * @since 1.2.1
	 *
	 * @param int[] $media_ids Media IDs to prefetch.
	 */
	public function prefetch( array $media_ids ): void {
		if ( empty( $media_ids ) ) {
			return;
		}

		$ids = array();
		foreach ( $media_ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			// Index already cached AND meta already fully loaded? Skip.
			if ( isset( self::$row_cache[ $id ] ) && isset( self::$meta_fully_loaded[ $id ] ) ) {
				continue;
			}
			$ids[ $id ] = true;
		}
		if ( empty( $ids ) ) {
			return;
		}
		$id_list      = array_keys( $ids );
		$placeholders = implode( ',', array_fill( 0, count( $id_list ), '%d' ) );

		global $wpdb;

		// Pull every index row in one query.
		$index_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}mvs_media_index WHERE media_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$id_list
			),
			ARRAY_A
		);
		foreach ( $index_rows as $row ) {
			$mid = (int) $row['media_id'];
			if ( ! isset( self::$row_cache[ $mid ] ) ) {
				self::$row_cache[ $mid ] = array();
			}
			foreach ( $row as $col => $val ) {
				self::$row_cache[ $mid ][ $col ] = $val;
			}
		}

		// Pull every meta row for these media in one query.
		$meta_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id, meta_key, meta_value FROM {$wpdb->prefix}mvs_media_meta WHERE media_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$id_list
			),
			ARRAY_A
		);
		foreach ( $meta_rows as $row ) {
			$mid = (int) $row['media_id'];
			if ( ! isset( self::$row_cache[ $mid ] ) ) {
				self::$row_cache[ $mid ] = array();
			}
			self::$row_cache[ $mid ][ $row['meta_key'] ] = $row['meta_value'];
		}

		// Mark every requested ID as fully loaded — even those with zero
		// meta rows. Subsequent get() calls for absent keys can return null
		// without an extra DB hit.
		foreach ( $id_list as $mid ) {
			self::$meta_fully_loaded[ $mid ] = true;
		}
	}


	/**
	 * Point every stored path and URL of one media item at renamed files.
	 *
	 * Used after its files were renamed on disk (MediaFileRotator). Matches whole
	 * relative paths, as an exact value or as the end of a URL, never a fragment,
	 * so a short legacy name such as `posters/12.jpg` cannot touch
	 * `posters/112.jpg` or anything else.
	 *
	 * @since 2.6.1
	 *
	 * @param int                   $media_id Media id.
	 * @param array<string, string> $map      Old relative path => new relative path.
	 * @return void
	 */
	public function replace_file_paths( int $media_id, array $map ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $map as $old => $new ) {
			$len  = mb_strlen( (string) $old );
			$tail = '%/' . $wpdb->esc_like( (string) $old );
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}mvs_media_index
					    SET file_path = IF( file_path = %s, %s, file_path ),
					        file_url  = IF( file_url LIKE %s, CONCAT( LEFT( file_url, CHAR_LENGTH( file_url ) - %d ), %s ), file_url )
					  WHERE media_id = %d",
					$old,
					$new,
					$tail,
					$len,
					$new,
					$media_id
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}mvs_media_meta
					    SET meta_value = CONCAT( LEFT( meta_value, CHAR_LENGTH( meta_value ) - %d ), %s )
					  WHERE media_id = %d AND ( meta_value = %s OR meta_value LIKE %s )",
					$len,
					$new,
					$media_id,
					$old,
					$tail
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::invalidate_row_cache( $media_id );
	}

	/**
	 * Media ids below a cursor, newest first (keyset pagination).
	 *
	 * @since 2.6.1
	 *
	 * @param int $cursor Exclusive upper bound on media_id; 0 starts at the newest.
	 * @param int $limit  Maximum ids to return.
	 * @return int[]
	 */
	public function media_ids_before( int $cursor, int $limit = 50 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE media_id < %d ORDER BY media_id DESC LIMIT %d",
				$cursor > 0 ? $cursor : PHP_INT_MAX,
				max( 1, min( 500, $limit ) )
			)
		);
		return array_map( 'intval', $ids );
	}


	/**
	 * Drop a media's cached row. Called on every set / set_many / delete.
	 *
	 * @since 1.2.1
	 */
	private static function invalidate_row_cache( int $media_id ): void {
		unset( self::$row_cache[ $media_id ], self::$meta_fully_loaded[ $media_id ] );
		self::$tile_counts = array(); // Any write can change a gallery's count.
		self::$tile_kinds  = array();
	}

	/**
	 * Purge the mvs_media_index + mvs_media_meta rows for an id and drop its
	 * request-scope row cache.
	 *
	 * Albums and collections get an mvs_media_index row purely to store their
	 * privacy (media_type left empty). This is the targeted row/meta purge their
	 * delete handlers call on `before_delete_post` so a deleted album/collection
	 * doesn't leave a dead tile on Explore. Media items use
	 * delete_cascade() instead — it also clears the downstream reaction / stat /
	 * view / album-item tables that albums and collections never touch.
	 *
	 * @param int $media_id The mvs_media_index PK (media / album / collection id).
	 * @return void
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function purge_index_record( int $media_id ): void {
		_deprecated_function( __METHOD__, '2.6.2' );
		if ( $media_id <= 0 ) {
			return;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'mvs_media_index', array( 'media_id' => $media_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'mvs_media_meta', array( 'media_id' => $media_id ), array( '%d' ) );
		// phpcs:enable
		self::invalidate_row_cache( $media_id );
	}

	/**
	 * Reverse-lookup a media_id from a stored file_url.
	 *
	 * Used by callers that have a raw URL string but no media_id — typically
	 * activity-feed integrations parsing legacy HTML, or schema migrations
	 * backfilling FK columns. Skips URLs outside the gated uploads directory
	 * (avatars, theme images, external CDN assets).
	 *
	 * @param string $url Raw URL.
	 * @return int Media ID, or 0 when the URL doesn't match any indexed media.
	 */
	public function find_by_url( string $url ): int {
		if ( '' === $url ) {
			return 0;
		}
		// Pass-through guard: only URLs inside the gated uploads dir map to media.
		if ( false === strpos( $url, '/wp-content/uploads/wpmediaverse/' ) ) { // CI: storage-internal - a guard on the stored path, not an emitted URL.
			return 0;
		}

		global $wpdb;
		$index = $wpdb->prefix . 'mvs_media_index';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT media_id FROM {$index} WHERE file_url = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$url
			)
		);
		// phpcs:enable

		return (int) $id;
	}

	/**
	 * Long-lived signed URL for "broadcast" surfaces (BP activity feed,
	 * notification emails, embeds) where the URL is baked into HTML that
	 * may be read days or months after emission.
	 *
	 * Bypasses the short `mvs_signed_url_ttl` (default 1h) which would make
	 * activity feeds older than 1 hour render with broken images. Signed
	 * with `user_id = 0` (anonymous viewer) so the URL works for everyone
	 * who can see the activity — privacy is enforced at sign time
	 * (`PrivacyService::can_view`) so private media silently returns ''
	 * and the caller falls back to no image, which is correct: private
	 * media should not be broadcast in a public feed.
	 *
	 * @param int $media_id Media ID.
	 * @return string Signed URL valid for ~1 year, or empty string when the
	 *                media is non-public or signing service is unavailable.
	 */
	public function get_broadcast_url( int $media_id ): string {
		if ( $media_id <= 0 ) {
			return '';
		}
		$signed = $this->signed_urls_service();
		if ( ! $signed ) {
			return '';
		}
		$url = $signed->generate( $media_id, 0, YEAR_IN_SECONDS );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Long-lived signed thumbnail URL for "broadcast" surfaces.
	 *
	 * Same TTL + user_id semantics as `get_broadcast_url`. Privacy is
	 * enforced at sign time so private media never gets a broadcast URL.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     Thumbnail meta key: 'thumb_large' | 'thumb_medium' | 'thumb_thumb'.
	 *                         Or the SignedUrlService size: 'large' | 'medium' | 'thumbnail'.
	 * @return string Signed URL with a short TTL, or empty string.
	 */
	public function get_broadcast_thumbnail_url( int $media_id, string $size = 'thumb_large' ): string {
		if ( $media_id <= 0 ) {
			return '';
		}
		$signed = $this->signed_urls_service();
		if ( ! $signed ) {
			return '';
		}
		// Accept either thumb_* meta key or the SignedUrlService size name.
		$svc_size = self::$thumb_size_map[ $size ] ?? $size;
		/**
		 * Filter the broadcast thumbnail TTL (seconds).
		 *
		 * Default 1 hour, not a year: year-long URLs are a stale bearer-token
		 * horizon for thumbnails embedded in BP activity, notifications, RSS,
		 * etc. The serve() path already re-checks privacy at request time for
		 * non-public media, but minting year-long URLs would leave an
		 * unnecessarily long credential lifetime after a privacy downgrade.
		 * Filter to widen for high-cache sites.
		 *
		 * @since 1.5.0
		 *
		 * @param int $ttl      TTL in seconds.
		 * @param int $media_id Media ID.
		 * @param string $size  Thumbnail size key.
		 */
		$ttl = (int) apply_filters( 'mvs_broadcast_thumbnail_ttl', HOUR_IN_SECONDS, $media_id, $size );
		if ( $ttl <= 0 ) {
			$ttl = HOUR_IN_SECONDS;
		}
		// $skip_privacy_check = false — broadcast emission MUST verify privacy
		// at sign time so private media never gets a broadcast URL.
		$url = $signed->generate_thumbnail( $media_id, 0, $svc_size, $ttl, false );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Viewer-aware signed thumbnail URL.
	 *
	 * Unlike get_broadcast_thumbnail_url() — which resolves anonymously for
	 * broadcast emission and therefore returns '' for any non-public media —
	 * this resolves against a specific viewer: it returns a signed thumbnail URL
	 * when that viewer is allowed to see the media (owner / admin / permitted
	 * audience) and '' otherwise. Lets app-layer consumers (BuddyNext galleries,
	 * profile feeds) show the real poster to authorized viewers of
	 * Members/Friends/Only-Me media instead of falling back to a generic poster.
	 *
	 * Privacy is enforced at sign time via the same viewer-aware access model
	 * query_by_author() uses (PrivacyService::can_view( $media_id, $viewer_id ))
	 * and re-verified at request time by the /serve endpoint, so the minted URL
	 * is never a bearer token past a privacy downgrade.
	 *
	 * @since 1.8.1
	 *
	 * @param int      $media_id  Media ID.
	 * @param string   $size      Thumbnail meta key ('thumb_large'|'thumb_medium'|'thumb_thumb')
	 *                            or SignedUrlService size ('large'|'medium'|'thumbnail').
	 * @param int|null $viewer_id Viewer to authorize against. Null = current user.
	 * @return string Signed URL when the viewer may view the media, else ''.
	 */
	public function get_thumbnail_url_for_viewer( int $media_id, string $size = 'thumb_large', ?int $viewer_id = null ): string {
		if ( $media_id <= 0 ) {
			return '';
		}
		$signed = $this->signed_urls_service();
		if ( ! $signed ) {
			return '';
		}
		$viewer_id = ( null === $viewer_id ) ? get_current_user_id() : (int) $viewer_id;
		// Accept either thumb_* meta key or the SignedUrlService size name.
		$svc_size = self::$thumb_size_map[ $size ] ?? $size;
		/**
		 * Filter the viewer-aware thumbnail TTL (seconds). Default 1 hour; the
		 * /serve endpoint re-checks privacy per request, so this is only a cache
		 * horizon, not a credential lifetime.
		 *
		 * @since 1.9.0
		 *
		 * @param int    $ttl       TTL in seconds.
		 * @param int    $media_id  Media ID.
		 * @param int    $viewer_id Viewer the URL is minted for.
		 * @param string $size      Thumbnail size key.
		 */
		$ttl = (int) apply_filters( 'mvs_viewer_thumbnail_ttl', HOUR_IN_SECONDS, $media_id, $viewer_id, $size );
		if ( $ttl <= 0 ) {
			$ttl = HOUR_IN_SECONDS;
		}
		// $skip_privacy_check = false — SignedUrlService verifies can_view( $media_id,
		// $viewer_id ) at sign time; an unauthorized viewer gets '' from here.
		$url = $signed->generate_thumbnail( $media_id, $viewer_id, $svc_size, $ttl, false );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Signed, viewer-aware URL for the FULL / original media file.
	 *
	 * The counterpart to get_thumbnail_url_for_viewer() for the original file
	 * rather than a thumbnail size. Non-public media (Members / Friends / Only Me)
	 * has no anonymous broadcast URL, so a caller that needs to DISPLAY the full
	 * media to an authorized viewer — a lightbox, a single-media stage — had no
	 * URL to render and showed a broken slot. Privacy is enforced at sign time
	 * (SignedUrlService::generate() returns false unless PrivacyService::can_view(
	 * $media_id, $viewer_id )) and re-verified per request by the /serve endpoint,
	 * so the minted URL is never a bearer token past a privacy downgrade.
	 *
	 * For public media on a cloud driver this returns the direct CDN URL (same as
	 * the broadcast path); for local/non-public media it returns the gated /serve
	 * URL. Returns '' when the viewer may not view the media.
	 *
	 * @since 2.0.0
	 *
	 * @param int      $media_id  Media ID.
	 * @param int|null $viewer_id Viewer to authorize against. Null = current user.
	 * @return string Signed URL when the viewer may view the media, else ''.
	 */
	public function get_url_for_viewer( int $media_id, ?int $viewer_id = null ): string {
		if ( $media_id <= 0 ) {
			return '';
		}
		$signed = $this->signed_urls_service();
		if ( ! $signed ) {
			return '';
		}
		$viewer_id = ( null === $viewer_id ) ? get_current_user_id() : (int) $viewer_id;
		/**
		 * Filter the viewer-aware full-file URL TTL (seconds). Default 1 hour; the
		 * /serve endpoint re-checks privacy per request, so this is only a cache
		 * horizon, not a credential lifetime.
		 *
		 * @since 2.0.0
		 *
		 * @param int $ttl       TTL in seconds.
		 * @param int $media_id  Media ID.
		 * @param int $viewer_id Viewer the URL is minted for.
		 */
		$ttl = (int) apply_filters( 'mvs_viewer_url_ttl', HOUR_IN_SECONDS, $media_id, $viewer_id );
		if ( $ttl <= 0 ) {
			$ttl = HOUR_IN_SECONDS;
		}
		// $download = false — display URL; privacy is verified inside generate().
		$url = $signed->generate( $media_id, $viewer_id, $ttl, false );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Resolve the absolute filesystem path for a media file.
	 *
	 * Internal API for callers that need to read the source file directly:
	 * Whisper transcription, watermark generation, EXIF strip, video
	 * transcoding, thumbnail regeneration, the signed-URL serve endpoint.
	 * Frontend / template / REST callers MUST use `get($id, 'file_url')` so
	 * URLs flow through SignedUrlService — `get_filesystem_path` returns the
	 * raw on-disk path with no signing applied.
	 *
	 * Stored `file_path` is normally relative to `{uploads}/wpmediaverse/`,
	 * but legacy / imported records may store an absolute path; both are
	 * handled. Path-traversal containment ensures the resolved path stays
	 * inside the uploads tree — returns null on out-of-tree paths or missing
	 * files. Cloud-stored media (S3, BunnyCDN) returns null because there is
	 * no local file; callers must handle that case explicitly.
	 *
	 * @param int $media_id Media ID.
	 * @return string|null Absolute filesystem path, or null when no valid file is reachable.
	 */
	public function get_filesystem_path( int $media_id ): ?string {
		if ( $media_id <= 0 ) {
			return null;
		}
		$rel = (string) $this->get_raw( $media_id, 'file_path' );
		if ( '' === $rel ) {
			return null;
		}

		$upload_dir = wp_upload_dir();
		$base_dir   = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse';

		// Stored path may be absolute (legacy) or relative-to-{uploads}/wpmediaverse/.
		if ( 0 === strpos( $rel, ABSPATH ) || 0 === strpos( $rel, '/' ) ) {
			$full = $rel;
		} else {
			$full = $base_dir . '/' . ltrim( $rel, '/' );
		}

		if ( ! file_exists( $full ) ) {
			return null;
		}

		// Containment: resolved path must stay inside the uploads tree.
		$real_path = realpath( $full );
		$real_base = realpath( $base_dir );
		if ( false === $real_path || false === $real_base
			|| 0 !== strpos( $real_path, $real_base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return $real_path;
	}

	/**
	 * Resolve the SignedUrlService instance from the container.
	 *
	 * Returns null during early bootstrap or in unit tests without an
	 * initialized container — callers fail-quiet by returning empty string.
	 *
	 * @return \WPMediaVerse\Services\SignedUrlService|null
	 */
	private function signed_urls_service() {
		if ( ! class_exists( '\\WPMediaVerse\\Core\\Plugin' ) ) {
			return null;
		}
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( ! $container->has( 'signed_urls' ) ) {
			return null;
		}
		return $container->get( 'signed_urls' );
	}

	/**
	 * Sign the file URL for a media item via SignedUrlService.
	 *
	 * Returns empty string when signing service is unavailable. Fail-quiet
	 * semantics — callers that emit the URL into HTML render empty src
	 * rather than a 403-bound raw URL.
	 *
	 * @param int $media_id Media ID.
	 * @return string Signed URL or empty string.
	 */
	private function sign_file_url( int $media_id ): string {
		if ( $media_id <= 0 ) {
			return '';
		}
		$signed = $this->signed_urls_service();
		if ( ! $signed ) {
			return '';
		}
		$url = $signed->generate( $media_id, get_current_user_id() );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Sign a thumbnail URL for a media item via SignedUrlService.
	 *
	 * Skip-privacy at sign time: grid queries already filter by privacy
	 * upstream and the serve endpoint re-applies access control regardless.
	 * Long-lived broadcast emissions (BP activity feed, notification emails)
	 * use `get_broadcast_thumbnail_url()` which enforces privacy at sign
	 * time — that helper is the right tool when the URL is baked into
	 * persisted HTML read days or months later.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     SignedUrlService size: 'large' | 'medium' | 'thumbnail'.
	 * @return string Signed URL or empty string.
	 */
	private function sign_thumbnail_url( int $media_id, string $size ): string {
		if ( $media_id <= 0 ) {
			return '';
		}
		// One signing rule (MediaUrl::thumb()): a visitor gets '' for media they
		// cannot see, so callers show a placeholder instead of a link that 403s.
		return \WPMediaVerse\Core\MediaUrl::thumb( $media_id, $size, 0, get_current_user_id() );
	}

	/**
	 * Per-request memo of IDs refuses_cpt_id() has allowed, so the common case
	 * costs one lookup per ID.
	 *
	 * @since 2.4.0
	 * @var array<int,bool>
	 */
	private static $cpt_id_memo = array();

	/**
	 * Refuse a write keyed on a wp_posts ID.
	 *
	 * THE INVARIANT: mvs_media_index holds media, one row per media item, and an
	 * album or collection ID must never appear in media_id. Albums are wp_posts rows
	 * that media POINT AT via the album_id column; their own attributes (privacy,
	 * type, import markers) belong in post meta.
	 *
	 * Storing album privacy through set()/set_many() keyed on the album's post
	 * ID corrupts data. media_id is AUTO_INCREMENT for media, so on any site where uploads have
	 * outrun post IDs — most of them, since members upload far more than a site
	 * publishes — that write lands on a real photo and overwrites its slug and
	 * privacy. It is a silent corruption on every album creation, which is why the
	 * refusal lives here at the choke point rather than at each caller.
	 *
	 * Refuses rather than throws: a fatal on a mis-keyed write would take a site
	 * down, and the correct outcome is simply that the bad write does not happen.
	 *
	 * @since 2.4.0
	 *
	 * @param int    $media_id Candidate row key.
	 * @param string $context  Calling method, for the notice.
	 * @return bool True when the write must be refused.
	 */
	private function refuses_cpt_id( int $media_id, string $context ): bool {
		if ( $media_id <= 0 ) {
			return false;
		}

		// Only "allowed" is remembered: a media row created later in the same
		// request (insert, then set_many) turns a refusal into an allow.
		if ( isset( self::$cpt_id_memo[ $media_id ] ) || ! empty( $this->media_ids_only( array( $media_id ) ) ) ) {
			self::$cpt_id_memo[ $media_id ] = true;
			return false;
		}

		_doing_it_wrong(
			esc_html( $context ),
			'mvs_media_index is keyed on media IDs. Album and collection attributes belong in post meta — see AlbumService::set_privacy().',
			'2.4.0'
		);

		return true;
	}

	/**
	 * Would this privacy change cross the 'dm' boundary?
	 *
	 * A chat file ('dm') is uploaded by the message rules (types, size, no
	 * moderation hook), so it may never become another level, and nothing may
	 * become 'dm' after upload. Every privacy write in this class honours it.
	 *
	 * @param mixed $old Current privacy (null for a new row).
	 * @param mixed $new Requested privacy.
	 * @return bool
	 */
	private static function crosses_dm( $old, $new ): bool {
		return null !== $old && (string) $old !== (string) $new && ( 'dm' === (string) $old || 'dm' === (string) $new );
	}

	/**
	 * Set a single field for a media item.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name (without _mvs_ prefix).
	 * @param mixed  $value    Value to store.
	 */
	public function set( int $media_id, string $key, $value ): void {
		global $wpdb;

		if ( $this->refuses_cpt_id( $media_id, __METHOD__ ) ) {
			return;
		}

		if ( in_array( $key, self::$index_columns, true ) ) {
			$old_privacy = null;
			if ( 'privacy' === $key ) {
				$old_privacy = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT privacy FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d",
						$media_id
					)
				);
				if ( self::crosses_dm( $old_privacy, $value ) ) {
					return;
				}
			}

			$exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d",
					$media_id
				)
			);

			// A write for a row that is gone is a write-after-delete, not a
			// row to create: a queued cloud-upload job finishing after the
			// member deleted the media called set( $id, 'file_url', ... ).
			// Inserting a stub carrying one column would leave a
			// ghost with an empty slug, title, author and media_type - and
			// because `slug` is NOT NULL UNIQUE, the SECOND such ghost would fail
			// on a duplicate-key database error instead. Rows are created by
			// insert(), which supplies the whole shape.
			if ( ! $exists ) {
				return;
			}

			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'mvs_media_index',
				array(
					$key         => $value,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'media_id' => $media_id )
			);

			// Drop the cached row BEFORE announcing: listeners re-read the item, and a
			// warm cache handed them the old privacy, so the BuddyPress activity
			// always carried the previous value.
			self::invalidate_row_cache( $media_id );

			// Fire only on UPDATE (old value existed) and when value actually changes.
			// Inserts skip — uploaders set privacy at activity-creation time directly.
			if ( 'privacy' === $key && null !== $old_privacy && (string) $old_privacy !== (string) $value ) {
				/**
				 * Fires when a media item's privacy changes.
				 *
				 * @since 1.2.1
				 *
				 * @param int    $media_id    Media ID.
				 * @param string $new_privacy New privacy value.
				 * @param string $old_privacy Previous privacy value.
				 */
				do_action( 'mvs_media_privacy_changed', $media_id, (string) $value, (string) $old_privacy );
			}
			return;
		}

		// Meta table: upsert via composite primary key (media_id, meta_key).
		// `$wpdb->replace()` handles the INSERT-or-UPDATE atomically without needing
		// a non-existent `meta_id` column — the table's composite primary key is the
		// natural uniqueness constraint.
		$serialized = is_array( $value ) || is_object( $value ) ? wp_json_encode( $value ) : $value;

		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_meta',
			array(
				'media_id'   => $media_id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $serialized, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			),
			array( '%d', '%s', '%s' )
		);

		self::invalidate_row_cache( $media_id );
	}

	/**
	 * Privacy levels ordered from most open to most closed.
	 *
	 * Used to decide what "tightening" means. `dm` is absent deliberately — it is
	 * a messaging scope, not a position on this scale.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const PRIVACY_ORDER = array( 'public', 'members', 'loggedin', 'followers', 'friends', 'space', 'group', 'private' );

	/**
	 * How closed a privacy value is. Higher is more restrictive.
	 *
	 * @since 2.4.0
	 *
	 * @param string $privacy Privacy value.
	 * @return int -1 when unrecognised.
	 */
	public static function privacy_rank( string $privacy ): int {
		$index = array_search( $privacy, self::PRIVACY_ORDER, true );

		return false === $index ? -1 : (int) $index;
	}

	/**
	 * Media carrying a set of meta conditions, paginated, with a total.
	 *
	 * DOMAIN-NEUTRAL ON PURPOSE. Pro's stories bar is the first caller and needs
	 * "media whose `is_story` meta is 1 and whose `story_expires_at` is still in
	 * the future" — but `mvs_media_index` is this class's to query (architecture
	 * invariant 6) and Free has no business knowing what a story IS. So the
	 * caller supplies the meta keys and this supplies the join, the privacy
	 * scoping and the paging.
	 *
	 * Each condition is INNER JOINed, so they are ANDed: media missing any one
	 * of them does not appear.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type array $meta      List of {key, compare, value, select_as}. `compare`
	 *                            is allowlisted to = != > >= < <=; anything else
	 *                            becomes `=`. `select_as` returns that condition's
	 *                            meta_value in the row under the given name.
	 *     @type int[] $authors   Restrict to these authors. Empty means any.
	 *     @type int   $viewer_id Apply privacy for this viewer. 0 = public only.
	 *     @type bool  $privacy   Whether to apply privacy at all. Default true.
	 *     @type array $types     media_type allowlist. Default the media library.
	 *     @type int   $per_page  1-100. Default 20.
	 *     @type int   $page      1-based. Default 1.
	 *     @type string[] $statuses Row statuses to list. Default array( 'publish' ).
	 * }
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function media_with_meta( array $args = array() ): array {
		global $wpdb;

		$meta_args = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();

		if ( empty( $meta_args ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		$index    = $wpdb->prefix . 'mvs_media_index';
		$meta_tbl = $wpdb->prefix . 'mvs_media_meta';
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

		$allowed_compare = array( '=', '!=', '>', '>=', '<', '<=' );

		$joins = array();
		// Published AND approved: a flagged, rejected or pending story is not listed (stories bar, REST, block).
		$statuses = array_values( array_intersect( (array) ( $args['statuses'] ?? array( 'publish' ) ), array( 'publish', 'story' ) ) );
		$statuses = $statuses ? $statuses : array( 'publish' );
		$where    = array( "idx.status IN ('" . implode( "','", $statuses ) . "')", "idx.moderation_status = 'approved'" );
		$params   = array();
		$selects  = array( 'idx.media_id', 'idx.post_author', 'idx.title', 'idx.media_type', 'idx.privacy', 'idx.created_at' );

		foreach ( array_values( $meta_args ) as $i => $condition ) {
			$alias   = 'm' . (int) $i;
			$key     = isset( $condition['key'] ) ? (string) $condition['key'] : '';
			$compare = isset( $condition['compare'] ) && in_array( $condition['compare'], $allowed_compare, true )
				? (string) $condition['compare']
				: '=';

			if ( '' === $key ) {
				continue;
			}

			// The alias is ours, the key and value are the caller's and both are
			// bound. The COMPARE cannot be bound — hence the allowlist above.
			$joins[]  = $wpdb->prepare( "INNER JOIN {$meta_tbl} {$alias} ON {$alias}.media_id = idx.media_id AND {$alias}.meta_key = %s", $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$where[]  = "{$alias}.meta_value {$compare} %s";
			$params[] = (string) ( $condition['value'] ?? '' );

			if ( ! empty( $condition['select_as'] ) ) {
				$as        = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $condition['select_as'] );
				$selects[] = "{$alias}.meta_value AS {$as}";
			}
		}

		if ( empty( $joins ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		$types                          = isset( $args['types'] ) && is_array( $args['types'] ) ? $args['types'] : MediaTypes::MEDIA_LIBRARY;
		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'idx.media_type' );
		$where                          = array_merge( $where, array( $type_sql ) );
		$params                         = array_merge( $params, $type_params );

		$authors = isset( $args['authors'] ) && is_array( $args['authors'] ) ? array_map( 'intval', $args['authors'] ) : array();

		if ( $authors ) {
			$where[] = 'idx.post_author IN (' . implode( ',', array_fill( 0, count( $authors ), '%d' ) ) . ')';
			$params  = array_merge( $params, $authors );
		}

		$apply_privacy = ! isset( $args['privacy'] ) || (bool) $args['privacy'];

		if ( $apply_privacy ) {
			$viewer_id = isset( $args['viewer_id'] ) ? (int) $args['viewer_id'] : 0;

			if ( $viewer_id > 0 ) {
				// The shared member rule, so followers-only stories reach followers
				// Not explore_privacy_clause(): its moderator
				// override would fill a moderator's stories bar with private stories.
				list( $mvs_privacy_sql, $mvs_privacy_params ) = $this->member_privacy_clause( 'idx', $viewer_id );
				$where[]                                      = $mvs_privacy_sql;
				$params                                       = array_merge( $params, $mvs_privacy_params );

			} else {
				$where[] = "idx.privacy = 'public'";
			}

			// Lists hide media both ways across a block; the stories bar is a list.
			list( $hidden_sql, $hidden_params ) = $this->hidden_authors_clause( 'idx', $viewer_id );
			if ( '' !== $hidden_sql ) {
				$where[] = $hidden_sql;
				$params  = array_merge( $params, $hidden_params );
			}
		}

		$from = "FROM {$index} idx " . implode( ' ', $joins ) . ' WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", ...$params ) );

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ' . implode( ', ', $selects ) . " {$from} ORDER BY idx.created_at DESC, idx.media_id DESC LIMIT %d OFFSET %d",
				...array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'items' => $rows,
			'total' => $total,
		);
	}

	/**
	 * Distinct viewers per media since a per-media timestamp held in meta.
	 *
	 * The owner is never counted: a member refreshing their own upload would
	 * otherwise inflate its view count, which is the number other people are
	 * shown.
	 *
	 * The "since" bound is per media rather than global — it comes from each
	 * row's own meta value, so items that started at different times are each
	 * counted from their own start. Domain-neutral for the same reason as
	 * `media_with_meta()`: Pro's stories bar passes `story_started_at`, and this
	 * class does not need to know why.
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $media_ids      Media to count.
	 * @param string $since_meta_key Meta key holding each row's start timestamp.
	 * @return array<int, int> media_id => distinct viewers. Absent means zero.
	 */
	public function viewer_counts_since_meta( array $media_ids, string $since_meta_key ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) );

		if ( empty( $ids ) || '' === $since_meta_key ) {
			return array();
		}

		$views        = $wpdb->prefix . 'mvs_media_views';
		$meta_tbl     = $wpdb->prefix . 'mvs_media_meta';
		$index        = $wpdb->prefix . 'mvs_media_index';
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.media_id, COUNT(DISTINCT v.user_id) AS c
				   FROM {$views} v
			 INNER JOIN {$meta_tbl} sm ON sm.media_id = v.media_id AND sm.meta_key = %s
			 INNER JOIN {$index} idx ON idx.media_id = v.media_id
				  WHERE v.media_id IN ({$placeholders})
				    AND v.event_type = 'view'
				    AND v.user_id IS NOT NULL
				    AND v.user_id > 0
				    AND v.user_id != idx.post_author
				    AND v.created_at >= sm.meta_value
			   GROUP BY v.media_id",
				...array_merge( array( $since_meta_key ), $ids )
			),
			ARRAY_A
		);

		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (int) $row['media_id'] ] = (int) $row['c'];
		}

		return $counts;
	}

	/**
	 * The condition every author-ranking query shares.
	 *
	 * Public, approved, published media with a real author, narrowed to the
	 * MEDIA library and optionally to a recent window. Built once so the page
	 * query, its total, and a single member's rank cannot drift apart — three
	 * queries that must agree on what "ranked" means or the rank a member is
	 * shown does not match the board they are looking at.
	 *
	 * @since 2.4.0
	 *
	 * @since 2.8.3 Leaves out members hidden from everyone; the board is one shared list.
	 *
	 * @param string $window all|30d|7d.
	 * @param int    $keep   Member whose own rank is asked for: always counted, 0 for the board.
	 * @return string SQL condition against alias `i`.
	 */
	private function ranking_condition( string $window, int $keep = 0 ): string {
		global $wpdb;

		$cond = "i.status = 'publish' AND i.moderation_status = 'approved' AND i.privacy = 'public' AND i.post_author > 0";

		// The board ranks the MEDIA library. Documents are cheap to produce in
		// bulk, so counting them would let a member top a public ranking by
		// uploading a few hundred files nobody browses.
		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::MEDIA_LIBRARY, 'i.media_type' );

		$cond .= ' AND ' . (string) $wpdb->prepare( $type_sql, $type_params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		list( $hidden_sql, $hidden_ids ) = $this->hidden_authors_clause( 'i', 0 );
		if ( '' !== $hidden_sql ) {
			$cond .= $wpdb->prepare( " AND ( {$hidden_sql} OR i.post_author = %d )", array_merge( $hidden_ids, array( $keep ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		}

		$days = array(
			'30d' => 30,
			'7d'  => 7,
		);

		if ( isset( $days[ $window ] ) ) {
			$cond .= $wpdb->prepare( ' AND i.created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )', $days[ $window ] );
		}

		return $cond;
	}

	/**
	 * One page of the author leaderboard, plus how many members are ranked.
	 *
	 * `$metric` and `$window` are ALLOWLISTED here rather than interpolated:
	 * both reach this method from a URL. Anything unrecognised falls back to the
	 * safe default instead of being passed to SQL.
	 *
	 * @since 2.4.0
	 *
	 * @param string $metric   reactions|media_count.
	 * @param string $window   all|30d|7d.
	 * @param int    $per_page Rows per page (1-100).
	 * @param int    $page     1-based page.
	 * @return array{rows: array<int, array{user_id:int, score:int}>, total: int}
	 */
	public function author_leaderboard( string $metric, string $window, int $per_page = 20, int $page = 1 ): array {
		global $wpdb;

		$metric   = 'media_count' === $metric ? 'media_count' : 'reactions';
		$window   = in_array( $window, array( 'all', '30d', '7d' ), true ) ? $window : 'all';
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		$index = $wpdb->prefix . 'mvs_media_index';
		$cond  = $this->ranking_condition( $window );

		if ( 'media_count' === $metric ) {
			$score_expr = 'COUNT(*)';
			$having     = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- gate-ok: $index is the prefixed table name; $cond is ranking_condition(), fixed text plus prepare()
			$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT i.post_author) FROM {$index} i WHERE {$cond}" );
		} else {
			$score_expr = 'SUM(i.reaction_count)';
			// A member with zero reactions is not ON the board; without this they
			// would appear at the bottom with a score of 0 and inflate the total.
			$having = ' HAVING score > 0';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM ( SELECT i.post_author FROM {$index} i WHERE {$cond} GROUP BY i.post_author HAVING SUM(i.reaction_count) > 0 ) t"
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.post_author AS user_id, {$score_expr} AS score
				   FROM {$index} i
				  WHERE {$cond}
			   GROUP BY i.post_author{$having}
			   ORDER BY score DESC, i.post_author ASC
				  LIMIT %d OFFSET %d",
				$per_page,
				$offset
			),
			ARRAY_A
		);

		$clean = array();

		foreach ( $rows as $row ) {
			$clean[] = array(
				'user_id' => (int) ( $row['user_id'] ?? 0 ),
				'score'   => (int) ( $row['score'] ?? 0 ),
			);
		}

		return array(
			'rows'  => $clean,
			'total' => $total,
		);
	}

	/**
	 * Where one member stands on that same board.
	 *
	 * Rank is "how many members score HIGHER, plus one" rather than a row offset,
	 * so it does not require paging to the member to find them, and ties share a
	 * rank instead of depending on which row the database returned first.
	 *
	 * @since 2.4.0
	 *
	 * @param string $metric  reactions|media_count.
	 * @param string $window  all|30d|7d.
	 * @param int    $user_id Member to locate.
	 * @return array{rank: int|null, score: int} Rank is null when they are not ranked at all.
	 */
	public function author_leaderboard_rank( string $metric, string $window, int $user_id ): array {
		global $wpdb;

		$none = array(
			'rank'  => null,
			'score' => 0,
		);

		if ( $user_id <= 0 ) {
			return $none;
		}

		$metric = 'media_count' === $metric ? 'media_count' : 'reactions';
		$window = in_array( $window, array( 'all', '30d', '7d' ), true ) ? $window : 'all';

		$index = $wpdb->prefix . 'mvs_media_index';
		$cond  = $this->ranking_condition( $window, $user_id );

		if ( 'media_count' === $metric ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$score = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$index} i WHERE {$cond} AND i.post_author = %d", $user_id )
			);

			if ( $score <= 0 ) {
				return $none;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$higher = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM ( SELECT i.post_author, COUNT(*) c FROM {$index} i WHERE {$cond} GROUP BY i.post_author HAVING c > %d ) t",
					$score
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$score = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT SUM(i.reaction_count) FROM {$index} i WHERE {$cond} AND i.post_author = %d", $user_id )
			);

			if ( $score <= 0 ) {
				return $none;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$higher = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM ( SELECT i.post_author, SUM(i.reaction_count) s FROM {$index} i WHERE {$cond} GROUP BY i.post_author HAVING s > %d ) t",
					$score
				)
			);
		}

		return array(
			'rank'  => $higher + 1,
			'score' => $score,
		);
	}

	/**
	 * SQL that keeps a document search inside a scope: one author, folder and/or drive.
	 *
	 * Document search narrows inside its own query with this, so a member's file
	 * is found however many matches the rest of the site has, and however many
	 * documents the scope holds. A space drive also holds the documents linked
	 * into it from other drives.
	 *
	 * @since 2.6.2
	 *
	 * @param string                                                             $column Column holding the media id in the caller's query.
	 * @param array{author?:int,folder_id?:int,drive_type?:string,drive_id?:int} $scope  Filters, all applied together.
	 * @return array{0:string,1:array<int,scalar>} Fragment and params; '1 = 0' when no filter is given.
	 */
	public function document_scope_clause( string $column, array $scope ): array {
		global $wpdb;

		$where  = array();
		$params = array();
		if ( ! empty( $scope['author'] ) ) {
			$where[]  = 'post_author = %d';
			$params[] = (int) $scope['author'];
		}
		if ( ! empty( $scope['folder_id'] ) ) {
			$where[]  = 'folder_id = %d';
			$params[] = (int) $scope['folder_id'];
		}
		if ( ! empty( $scope['drive_type'] ) ) {
			$drive = '( drive_type = %s AND drive_id = %d )';
			array_push( $params, (string) $scope['drive_type'], (int) ( $scope['drive_id'] ?? 0 ) );
			if ( 'space' === $scope['drive_type'] && ! empty( $scope['drive_id'] ) ) {
				$drive   .= " OR media_id IN ( SELECT media_id FROM {$wpdb->prefix}mvs_media_spaces WHERE space_id = %d )";
				$params[] = (int) $scope['drive_id'];
			}
			$where[] = "( {$drive} )";
		}
		if ( ! $where ) {
			return array( '1 = 0', array() );
		}

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENTS );
		$column                         = preg_replace( '/[^a-z_.]/i', '', $column );

		return array(
			"{$column} IN ( SELECT media_id FROM {$this->index_table()} WHERE {$type_sql} AND status = 'publish' AND " . implode( ' AND ', $where ) . ' )',
			array_merge( $type_params, $params ),
		);
	}

	/**
	 * Which of the given documents are inside a search scope, in their order.
	 *
	 * @since 2.6.2
	 *
	 * @param array{author?:int,folder_id?:int,drive_type?:string,drive_id?:int} $scope Filters (see document_scope_clause()).
	 * @param int[]                                                              $among Candidate ids (one search page, bounded).
	 * @return int[]
	 */
	public function document_scope_ids( array $scope, array $among ): array {
		global $wpdb;

		$among = array_values( array_unique( array_filter( array_map( 'intval', $among ) ) ) );
		if ( ! $among ) {
			return array();
		}
		list( $scope_sql, $scope_params ) = $this->document_scope_clause( 'media_id', $scope );
		$in                               = implode( ',', array_fill( 0, count( $among ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT media_id FROM {$this->index_table()} WHERE media_id IN ({$in}) AND {$scope_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( $among, $scope_params )
				)
			)
		);

		return array_values( array_intersect( $among, $found ) );
	}

	/**
	 * Published document ids whose TITLE matches a phrase, in title order.
	 *
	 * For the names an extractor never sees. Document search runs FULLTEXT over
	 * extracted text, and a file whose text is empty — a PDF, an image-only
	 * scan, anything not yet extracted — is findable only by what it is called.
	 *
	 * A `LIKE '%term%'` cannot use an index and is deliberately bounded by
	 * `$limit` for that reason: it is a candidate list feeding a ranked search,
	 * not a listing anyone pages through.
	 *
	 * @since 2.4.0
	 *
	 * @param string                                                             $query Search phrase. Escaped for LIKE here, not by callers.
	 * @param int                                                                $limit Maximum ids to return.
	 * @param array{author?:int,folder_id?:int,drive_type?:string,drive_id?:int} $scope Search scope (document_scope_clause()); empty = site-wide.
	 * @return int[]
	 */
	public function document_title_candidates( string $query, int $limit = 50, array $scope = array() ): array {
		global $wpdb;

		$query = trim( $query );

		if ( '' === $query ) {
			return array();
		}

		$limit = max( 1, min( 1000, $limit ) );
		$like  = '%' . $wpdb->esc_like( $query ) . '%';

		$not_chat = self::not_dm_sql( '' );

		if ( $scope ) {
			list( $scope_sql, $scope_params ) = $this->document_scope_clause( 'media_id', $scope );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT media_id FROM {$wpdb->prefix}mvs_media_index
					  WHERE media_type = 'document' AND status = 'publish' AND title LIKE %s AND {$scope_sql} AND {$not_chat}
					  ORDER BY title ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( array( $like ), $scope_params, array( $limit ) )
				)
			);
			return array_map( 'intval', $ids );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT media_id
				   FROM {$wpdb->prefix}mvs_media_index
				  WHERE media_type = 'document'
				    AND status = 'publish'
				    AND title LIKE %s
				    AND {$not_chat}
				  ORDER BY title ASC
				  LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$like,
				$limit
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Documents of ONE owner whose mvs_tag matches, for in-drive search.
	 *
	 * Tags are set in wp-admin and read here, so an admin who tags a contract
	 * "signed" can find it in a search.
	 *
	 * Deliberately owner-scoped, and the caller must pass the searching member's
	 * own id. A tag is an organiser's label, often internal ("contracts",
	 * "signed", a client name); matching it in a site-wide or public search would
	 * turn those labels into terms anyone could guess to surface documents.
	 * Inside your own drive there is no such exposure - you set them.
	 *
	 * Matches the term NAME or SLUG, so "contract" finds the "contracts" tag.
	 * Bounded like `document_title_candidates()` for the same reason: this feeds
	 * a ranked candidate list, not a listing anyone pages through.
	 *
	 * @since 2.5.1
	 *
	 * @param string $query     Search phrase. Escaped for LIKE here, not by callers.
	 * @param int    $author_id Owner whose documents may match. Required.
	 * @param int    $limit     Maximum ids to return.
	 * @return int[]
	 */
	public function document_tag_candidates( string $query, int $author_id, int $limit = 50 ): array {
		global $wpdb;

		$query     = trim( $query );
		$author_id = (int) $author_id;

		if ( '' === $query || $author_id <= 0 ) {
			return array();
		}

		$limit = max( 1, min( 500, $limit ) );
		$like  = '%' . $wpdb->esc_like( $query ) . '%';

		$not_chat = self::not_dm_sql( 'm.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.media_id
				   FROM {$wpdb->term_relationships} tr
				   INNER JOIN {$wpdb->term_taxonomy} tt
				           ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'mvs_tag'
				   INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				   INNER JOIN {$wpdb->prefix}mvs_media_index m ON m.media_id = tr.object_id
				  WHERE m.media_type = 'document'
				    AND m.status = 'publish'
				    AND m.post_author = %d
				    AND ( t.name LIKE %s OR t.slug LIKE %s )
				    AND {$not_chat}
				  ORDER BY m.created_at DESC
				  LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$author_id,
				$like,
				$like,
				$limit
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Document ids after a cursor, in id order.
	 *
	 * Keyset pagination for background sweeps: an `OFFSET` walk over a large
	 * library re-reads everything it has already passed, and drifts when rows
	 * are inserted mid-run. A cursor on the primary key does neither.
	 *
	 * @since 2.4.0
	 *
	 * @param int $cursor Exclusive lower bound on media_id.
	 * @param int $limit  Maximum ids to return.
	 * @return int[]
	 */
	public function document_ids_after( int $cursor, int $limit = 100 ): array {
		global $wpdb;

		$limit = max( 1, min( 1000, $limit ) );

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENTS );

		$index     = $wpdb->prefix . 'mvs_media_index';
		$params    = array_merge( $type_params, array( $cursor, $limit ) );
		$type_sql .= ' AND ' . self::not_dm_sql( '' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT media_id FROM {$index}
				  WHERE {$type_sql} AND media_id > %d
				  ORDER BY media_id ASC
				  LIMIT %d",
				...$params
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * How many documents exist.
	 *
	 * A dedicated `COUNT(*)`, never `count()` of a listing — the number is used
	 * to say how much of the library has been indexed, and a count taken from a
	 * page would understate it on every site with more than one page.
	 *
	 * UNSCOPED BY DEFAULT, and that is right for its original caller: the
	 * extraction health check asks how much of the SITE's library is indexed.
	 * It is wrong for anything drawn beside a member's own name — the dashboard
	 * rail read 6 next to "Media 0" for a member who owned three documents,
	 * because one counter answered "on this site" and the one above it answered
	 * "yours". Two numbers in one list have to answer the same question.
	 *
	 * @since 2.4.0
	 * @since 2.4.0 `$args` adds author and status scoping.
	 *
	 * @param bool  $include_legacy Whether quarantined legacy documents count.
	 * @param array $args {
	 *     @type int    $author Owner to scope to, or 0 for the whole site.
	 *     @type string $status publish|trash|any. Default publish.
	 *     @type int    $drive  Member whose own drive to count, the same rows drive_documents() lists. 2.8.3.
	 * }
	 * @return int
	 */
	public function count_documents( bool $include_legacy = false, array $args = array() ): int {
		global $wpdb;

		$types = $include_legacy ? MediaTypes::DOCUMENT_LIBRARY : MediaTypes::DOCUMENTS;

		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types );

		$where  = array( $type_sql, self::not_dm_sql( '' ) );
		$params = $type_params;

		$author = isset( $args['author'] ) ? (int) $args['author'] : 0;

		if ( $author > 0 ) {
			$where[]  = 'post_author = %d';
			$params[] = $author;
		}

		$drive = isset( $args['drive'] ) ? (int) $args['drive'] : 0;
		if ( $drive > 0 ) {
			list( $drive_sql, $drive_params ) = self::own_drive_clause( $drive, $drive );
			$where[]                          = $drive_sql;
			$params                           = array_merge( $params, $drive_params );
		}

		// `any` is the pre-existing behaviour — trashed rows included — kept as
		// the default so the health check keeps counting what it always counted.
		$status = ( isset( $args['status'] ) && in_array( $args['status'], array( 'publish', 'trash', 'any' ), true ) )
			? (string) $args['status']
			: 'any';

		if ( 'publish' === $status && ! empty( $args['held_for'] ) ) {
			// The same rows drive_documents() lists for this member.
			$where[]  = "( status = 'publish' OR ( status = 'draft' AND moderation_status = 'pending' AND post_author = %d ) )";
			$params[] = (int) $args['held_for'];
		} elseif ( 'any' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$index     = $wpdb->prefix . 'mvs_media_index';
		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE {$where_sql}", ...$params )
		);
	}

	/**
	 * Fetch documents by id, preserving the order they were asked for.
	 *
	 * Search hands back ids ranked by relevance; re-sorting them by date here
	 * would throw that ranking away, and a second query per id would be the N+1
	 * the whole design avoids.
	 *
	 * @since 2.4.0
	 *
	 * @param int[] $ids Document ids.
	 * @return array<int, array<string, mixed>>
	 */
	public function documents_by_ids( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( ! $ids ) {
			return array();
		}

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENTS );

		$index        = $wpdb->prefix . 'mvs_media_index';
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$params       = array_merge( $type_params, $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				// `drive_type` / `drive_id` for the same reason as
				// `drive_documents()`: Pro's privacy ladder cannot place a
				// document at a drive root without them, and search feeds that
				// ladder directly.
				"SELECT media_id, title, slug, post_author, media_type, file_type, file_size, privacy, status, folder_id, drive_type, drive_id, created_at
				   FROM {$index}
				  WHERE {$type_sql} AND media_id IN ( {$placeholders} )",
				...$params
			),
			ARRAY_A
		);

		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['media_id'] ] = $row;
		}

		$ordered = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$ordered[] = $by_id[ $id ];
			}
		}

		return $ordered;
	}

	/**
	 * Direct document counts for a set of folders, in ONE query.
	 *
	 * The display contract is specific about this: "counts are direct children —
	 * one GROUP BY per page, never recursive". Both halves matter. A count per
	 * folder row would be an N+1 on the one surface a member opens most, and a
	 * RECURSIVE count would need the subtree on every row — which on a drive
	 * with 30k documents is the whole table, to render a number.
	 *
	 * Folders absent from the result have no documents; the caller defaults to 0
	 * rather than this padding the array with zeroes.
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $folder_ids Folder ids.
	 * @param string $status     `publish` (default) or `trash`.
	 * @return array<int, int> folder_id => direct document count.
	 */
	public function count_documents_in_folders( array $folder_ids, string $status = 'publish' ): array {
		global $wpdb;

		$folder_ids = array_values( array_unique( array_filter( array_map( 'intval', $folder_ids ) ) ) );

		if ( ! $folder_ids ) {
			return array();
		}

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENTS );

		$index        = $wpdb->prefix . 'mvs_media_index';
		$placeholders = implode( ', ', array_fill( 0, count( $folder_ids ), '%d' ) );
		$params       = array_merge( $type_params, $folder_ids, array( 'trash' === $status ? 'trash' : 'publish' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT folder_id, COUNT(*) AS total
				   FROM {$index}
				  WHERE {$type_sql} AND folder_id IN ( {$placeholders} ) AND status = %s
				  GROUP BY folder_id",
				...$params
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row['folder_id'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Document ids filed in any of a set of folders, in id order.
	 *
	 * The row-set behind a folder-level lifecycle step: trashing, restoring or
	 * purging a folder's contents, and asking whether a folder holds anyone
	 * else's files. Callers page with `after_id` so a large folder is walked in
	 * bounded batches, never loaded whole.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $folder_ids Folder ids.
	 * @param array $args {
	 *     @type string $status         `publish`, `trash` or `any`. Default `publish`.
	 *     @type int    $limit          Row cap. Default 200.
	 *     @type int    $after_id       Keyset cursor. Default 0.
	 *     @type int    $exclude_author Skip documents this user uploaded. Default 0.
	 *     @type string $meta_key       Only documents carrying this meta key. Default ''.
	 * }
	 * @return int[]
	 */
	public function document_ids_in_folders( array $folder_ids, array $args = array() ): array {
		global $wpdb;

		$folder_ids = array_values( array_unique( array_filter( array_map( 'intval', $folder_ids ) ) ) );

		if ( ! $folder_ids ) {
			return array();
		}

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENTS );

		$index  = $wpdb->prefix . 'mvs_media_index';
		$meta   = $wpdb->prefix . 'mvs_media_meta';
		$where  = array( $type_sql, 'i.folder_id IN ( ' . implode( ', ', array_fill( 0, count( $folder_ids ), '%d' ) ) . ' )', 'i.media_id > %d' );
		$params = array_merge( $type_params, $folder_ids, array( (int) ( $args['after_id'] ?? 0 ) ) );
		$status = (string) ( $args['status'] ?? 'publish' );

		if ( 'any' !== $status ) {
			$where[]  = 'i.status = %s';
			$params[] = 'trash' === $status ? 'trash' : 'publish';
		}

		if ( ! empty( $args['exclude_author'] ) ) {
			$where[]  = 'i.post_author <> %d';
			$params[] = (int) $args['exclude_author'];
		}

		if ( ! empty( $args['meta_key'] ) ) {
			$where[]  = "EXISTS ( SELECT 1 FROM {$meta} m WHERE m.media_id = i.media_id AND m.meta_key = %s )";
			$params[] = (string) $args['meta_key'];
		}

		$params[] = max( 1, (int) ( $args['limit'] ?? 200 ) );

		// `media_type` inside MediaTypes::in_clause() is unqualified; the index is
		// the only table in FROM that has it, so it resolves without the alias.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT i.media_id FROM {$index} i WHERE " . implode( ' AND ', $where ) . ' ORDER BY i.media_id ASC LIMIT %d',
				...$params
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Which document types are actually present, and how many of each.
	 *
	 * A filter row built from every type this plugin CAN store offers chips that
	 * are guaranteed to return nothing — a site with three PDFs still showed
	 * PowerPoint, ODF Slides and RTF, each one a dead end. The media tag cloud
	 * has always worked the other way round: it lists the tags in use. This is
	 * the same idea for documents.
	 *
	 * One grouped query. The MIME-to-type fold happens in PHP because the
	 * mapping lives in `DocumentTypes` and duplicating it in SQL would give the
	 * database its own opinion about what a Word file is.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type bool   $public_only Restrict to publicly visible documents.
	 *     @type int    $author      Restrict to one uploader, 0 for all.
	 *     @type bool   $legacy      Include quarantined legacy documents.
	 * }
	 * @return array<string, int> Named type => count, highest first, no zeroes.
	 */
	public function document_type_counts( array $args = array() ): array {
		global $wpdb;

		$public_only = ! empty( $args['public_only'] );
		$author      = isset( $args['author'] ) ? (int) $args['author'] : 0;
		$types       = ! empty( $args['legacy'] ) ? MediaTypes::DOCUMENT_LIBRARY : MediaTypes::DOCUMENTS;

		list( $type_sql, $params ) = MediaTypes::in_clause( $types );

		$where    = array( $type_sql, 'status = %s', self::not_dm_sql( '' ) );
		$params[] = 'publish';

		if ( $public_only ) {
			$where[]                         = 'privacy = %s';
			$params[]                        = 'public';
			$where[]                         = 'moderation_status = %s';
			$params[]                        = 'approved';
			list( $hidden_sql, $hidden_ids ) = $this->hidden_authors_clause( '', (int) ( $args['viewer_id'] ?? 0 ) );
			if ( '' !== $hidden_sql ) {
				$where[] = $hidden_sql;
				$params  = array_merge( $params, $hidden_ids );
			}
		}

		if ( $author > 0 ) {
			$where[]  = 'post_author = %d';
			$params[] = $author;
		}

		$index     = $wpdb->prefix . 'mvs_media_index';
		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT file_type, COUNT(*) AS total
				   FROM {$index}
				  WHERE {$where_sql}
				  GROUP BY file_type",
				...$params
			),
			ARRAY_A
		);

		$counts = array();

		foreach ( $rows as $row ) {
			$group = \WPMediaVerse\Core\DocumentTypes::group_for_mime( (string) $row['file_type'] );

			if ( null === $group ) {
				// A stored MIME this build does not name. Counting it under a
				// chip nobody could click would be worse than leaving it out.
				continue;
			}

			$counts[ $group ] = ( $counts[ $group ] ?? 0 ) + (int) $row['total'];
		}

		arsort( $counts );

		return $counts;
	}

	/**
	 * SQL clause narrowing a document listing to one named type.
	 *
	 * A `doc_type` is a display group, not a stored column — `file_type` holds
	 * the validated MIME. So the filter expands to the MIME types that map to
	 * that group, which keeps the clause a positive list on an indexed column
	 * instead of a `LIKE` that no index can serve.
	 *
	 * An unknown type matches NOTHING rather than everything. Failing open would
	 * show every document under a label the caller chose in order to narrow.
	 *
	 * @since 2.4.0
	 *
	 * @param string $doc_type Named document type.
	 * @return array{0: string, 1: array<int, string>} Clause and its params.
	 */
	private function document_type_clause( string $doc_type ): array {
		if ( ! class_exists( '\WPMediaVerse\Core\DocumentTypes' ) ) {
			return array( '1 = 0', array() );
		}

		$mimes = array();
		foreach ( \WPMediaVerse\Core\DocumentTypes::allowed_mimes() as $mime ) {
			if ( \WPMediaVerse\Core\DocumentTypes::group_for_mime( $mime ) === $doc_type ) {
				$mimes[] = $mime;
			}
		}

		if ( ! $mimes ) {
			return array( '1 = 0', array() );
		}

		return array(
			'file_type IN ( ' . implode( ', ', array_fill( 0, count( $mimes ), '%s' ) ) . ' )',
			$mimes,
		);
	}

	/**
	 * Every document on the site, for the admin screen.
	 *
	 * The site owner's view, so it is NOT privacy-scoped — unlike every
	 * member-facing document query. It is still paginated, still counted with a
	 * dedicated `COUNT(*)`, and still filtered and sorted on indexed columns:
	 * an admin screen is exactly where a site with 50,000 documents shows up.
	 *
	 * Sorting is restricted to a fixed allowlist because the column name cannot
	 * be a prepared parameter — anything outside it falls back to recency rather
	 * than being interpolated.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type int    $per_page Rows per page. Default 20, max 100.
	 *     @type int    $page     1-based page. Default 1.
	 *     @type string $doc_type Optional named-type filter.
	 *     @type string $privacy  Optional privacy filter.
	 *     @type int    $author   Optional author filter.
	 *     @type string $search   Optional title search.
	 *     @type string $status   live (everything but the trash)|trash. Default both.
	 *     @type string $orderby  created_at|title|file_size. Default created_at.
	 *     @type string $order    ASC|DESC. Default DESC.
	 * }
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function admin_documents( array $args = array() ): array {
		global $wpdb;

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$doc_type = isset( $args['doc_type'] ) ? (string) $args['doc_type'] : '';
		$privacy  = isset( $args['privacy'] ) ? (string) $args['privacy'] : '';
		$author   = isset( $args['author'] ) ? (int) $args['author'] : 0;
		$search   = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENT_LIBRARY );

		$where  = array( $type_sql, self::not_dm_sql( '' ) );
		$params = $type_params;

		if ( '' !== $doc_type ) {
			list( $mime_sql, $mime_params ) = $this->document_type_clause( $doc_type );

			$where[] = $mime_sql;
			$params  = array_merge( $params, $mime_params );
		}

		if ( '' !== $privacy ) {
			$where[]  = 'privacy = %s';
			$params[] = $privacy;
		}

		if ( $author > 0 ) {
			$where[]  = 'post_author = %d';
			$params[] = $author;
		}

		if ( '' !== $search ) {
			$where[]  = 'title LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$status = isset( $args['status'] ) ? (string) $args['status'] : '';
		if ( 'live' === $status ) {
			$where[] = "status != 'trash'";
		} elseif ( 'trash' === $status ) {
			$where[] = "status = 'trash'";
		}

		// The column cannot be prepared, so it comes from a fixed allowlist.
		$sortable = array( 'created_at', 'title', 'file_size' );
		$orderby  = isset( $args['orderby'] ) && in_array( $args['orderby'], $sortable, true )
			? (string) $args['orderby']
			: 'created_at';
		$order    = isset( $args['order'] ) && 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';

		$index     = $wpdb->prefix . 'mvs_media_index';
		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE {$where_sql}", ...$params ) );

		$page_params   = $params;
		$page_params[] = $per_page;
		$page_params[] = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT media_id, title, slug, post_author, media_type, file_type, file_size, privacy, status, created_at, folder_id, drive_type, drive_id
				   FROM {$index}
				  WHERE {$where_sql}
				  ORDER BY {$orderby} {$order}, media_id {$order}
				  LIMIT %d OFFSET %d",
				...$page_params
			),
			ARRAY_A
		);

		return array(
			'items' => $rows,
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Public documents, for the document listing page.
	 *
	 * Uses `MediaTypes::DOCUMENT_LIBRARY`, so quarantined `legacy_document` rows
	 * appear here — this is the surface that renders them correctly, as a row with
	 * a type chip rather than a picture that does not exist.
	 *
	 * PUBLIC ONLY. Private documents belong to a member's drive, which is a
	 * different surface with a grants-first permission model; this page never
	 * tries to answer "what may this viewer see", it lists what is already public.
	 * That keeps it a simple indexed read and keeps the ACL in one place.
	 *
	 * Served by `KEY type_file` when filtered by type, and returns an honest total
	 * from a dedicated COUNT(*) — never `count()` of the page, which would be
	 * wrong past page 1.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type int    $per_page Rows per page. Default 20.
	 *     @type int    $page     1-based page. Default 1.
	 *     @type string $doc_type Optional MIME-group filter, e.g. 'pdf'.
	 *     @type int    $viewer_id Viewer; members hidden from them are left out. 0 for a visitor (since 2.8.3).
	 * }
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function public_documents( array $args = array() ): array {
		global $wpdb;

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$doc_type = isset( $args['doc_type'] ) ? (string) $args['doc_type'] : '';

		// SORT IS AN ALLOWLIST, never the caller's string. `orderby` is the one
		// argument here that reaches SQL as an identifier rather than a bound
		// value, so an unknown key falls back to the default instead of being
		// escaped and hoped for.
		$sortable = array(
			'created_at' => 'created_at',
			'title'      => 'title',
			'file_size'  => 'file_size',
		);
		$orderby  = isset( $args['orderby'], $sortable[ $args['orderby'] ] ) ? $sortable[ $args['orderby'] ] : 'created_at';
		$order    = ( isset( $args['order'] ) && 'ASC' === strtoupper( (string) $args['order'] ) ) ? 'ASC' : 'DESC';

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENT_LIBRARY );

		$where  = array( $type_sql, 'privacy = %s', 'status = %s', 'moderation_status = %s' );
		$params = array_merge( $type_params, array( 'public', 'publish', 'approved' ) );

		list( $hidden_sql, $hidden_ids ) = $this->hidden_authors_clause( '', (int) ( $args['viewer_id'] ?? 0 ) );
		if ( '' !== $hidden_sql ) {
			$where[] = $hidden_sql;
			$params  = array_merge( $params, $hidden_ids );
		}

		if ( '' !== $doc_type ) {
			list( $mime_sql, $mime_params ) = $this->document_type_clause( $doc_type );

			$where[] = $mime_sql;
			$params  = array_merge( $params, $mime_params );
		}

		// Title search on the public listing. Deliberately NOT the full-text
		// index: that one is permission-scoped and covers file CONTENTS, which
		// is not something an anonymous visitor gets to search.
		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';

		if ( '' !== $search ) {
			$where[]  = '( title LIKE %s OR description LIKE %s )';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		$index     = $wpdb->prefix . 'mvs_media_index';
		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE {$where_sql}", ...$params ) );

		$page_params   = $params;
		$page_params[] = $per_page;
		$page_params[] = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT media_id, title, slug, description, post_author, media_type, file_type, file_size, created_at
				   FROM {$index}
				  WHERE {$where_sql}
				  ORDER BY {$orderby} {$order}, media_id {$order}
				  LIMIT %d OFFSET %d",
				...$page_params
			),
			ARRAY_A
		);

		return array(
			'items' => $rows,
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Has Migrator v29's drive backfill finished stamping every row?
	 *
	 * The cursor option holds the highest stamped `media_id` while the backfill
	 * runs, and `-1` once a pass finds nothing left to do. So `-1` — and only
	 * `-1` — means every row carries a real drive, which is what lets
	 * `drive_documents()` drop its legacy `post_author` branch and become an
	 * index-shaped query.
	 *
	 * ABSENT IS NOT FINISHED. A site that has never run v29 has no option at
	 * all, and reading that as "done" would scope its listings by a column
	 * nothing has written — every drive would look empty. The default is
	 * therefore 0, which reads as "still running", and that is the safe answer
	 * for the never-migrated and the half-migrated case alike.
	 *
	 * Memoised per request: the drive query runs several times a page, and this
	 * cannot change mid-request in a way any caller would want to see.
	 *
	 * @since 2.4.0
	 *
	 * @return bool
	 */
	private static function drive_backfill_finished(): bool {
		static $finished = null;

		if ( null === $finished ) {
			$finished = -1 === (int) get_option( \WPMediaVerse\Core\Migrator::DRIVE_BACKFILL_OPTION, 0 );
		}

		return $finished;
	}

	/**
	 * Documents in one drive, optionally inside one folder.
	 *
	 * The drive query from design §4, verbatim, so an index serves it left to
	 * right in both of its shapes — `KEY doc_listing` inside a folder,
	 * `KEY drive_listing` at the drive root. Which one, and why both are needed,
	 * is worked through at the `INDEX REALITY` comment in the body.
	 *
	 * The DRIVE scopes the root listing, not the author (Phase 11 G1). Inside a
	 * folder the scope is dropped, because the folder already scoped the drive —
	 * carrying it would add columns the index cannot use at that position and
	 * change nothing.
	 *
	 * Returns rows plus an honest total from a dedicated `COUNT(*)`. It does NOT
	 * apply document permissions: the caller holds `PermissionService` and
	 * resolves a whole page in two queries, which is the only way that stays
	 * within budget. A repository that filtered per row would reintroduce the
	 * N+1 this design exists to avoid.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type int    $author    Drive owner. Required for a root listing.
	 *     @type int    $folder_id Folder, or 0 for the drive root.
	 *     @type int    $per_page  Default 50.
	 *     @type int    $page      Default 1.
	 *     @type string $status    publish|trash. Default publish.
	 *     @type int    $held_for  With publish: also list this member's own uploads that wait for approval.
	 *     @type array  $visible_to Optional viewer spec from Pro's PermissionService
	 *                              (see document_visibility_clause()). When given,
	 *                              rows AND total are limited to what that viewer
	 *                              may see, in the same two queries.
	 * }
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function drive_documents( array $args = array() ): array {
		global $wpdb;

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 50;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

		list( $where, $params ) = $this->drive_documents_scope( $args );

		if ( isset( $args['visible_to'] ) && is_array( $args['visible_to'] ) ) {
			list( $visible_sql, $visible_params ) = $this->document_visibility_clause( $args['visible_to'] );

			$where[] = $visible_sql;
			$params  = array_merge( $params, $visible_params );
		}

		$sortable = array( 'created_at', 'title', 'file_size' );
		$orderby  = ( isset( $args['orderby'] ) && in_array( $args['orderby'], $sortable, true ) )
			? (string) $args['orderby']
			: 'created_at';
		$order    = ( isset( $args['order'] ) && 'ASC' === strtoupper( (string) $args['order'] ) ) ? 'ASC' : 'DESC';

		$index     = $wpdb->prefix . 'mvs_media_index';
		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE {$where_sql}", ...$params ) );

		$page_params   = $params;
		$page_params[] = $per_page;

		// `offset` OVERRIDES the page-derived offset when given.
		//
		// The drive root pages folders and documents as ONE ordered set, folders
		// first. Once the folders on a page are placed, the documents that follow
		// start at an offset that is not a multiple of per_page — page 2 of a
		// 22-folder drive with 25 rows per page begins at document 3, not 25. A
		// page number cannot express that, so the caller passes the offset it
		// computed. Absent, behaviour is exactly as before.
		$page_params[] = isset( $args['offset'] )
			? max( 0, (int) $args['offset'] )
			: ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				// `drive_type` / `drive_id` are selected because this method
				// FILTERS on them (above) — a row set scoped by a column it does
				// not return forces every consumer to re-derive the drive, and
				// the one that did guessed "the folder it is in, else its
				// author's drive". That guess is right for every foldered
				// document and wrong for a document at a Space drive ROOT, which
				// has no folder and is not its author's. Pro's privacy ladder
				// reads them.
				"SELECT media_id, title, slug, description, post_author, media_type, file_type, file_size, privacy, folder_id, drive_type, drive_id, created_at, moderation_status
				   FROM {$index}
				  WHERE {$where_sql}
				  ORDER BY {$orderby} {$order}, media_id {$order}
				  LIMIT %d OFFSET %d",
				...$page_params
			),
			ARRAY_A
		);

		return array(
			'items' => $rows,
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * The WHERE parts that pick a drive listing's rows, before any viewer filter.
	 *
	 * Shared by drive_documents() and drive_document_facets() so the facets are
	 * computed over exactly the rows the listing pages through.
	 *
	 * @since 2.5.1
	 *
	 * @param array $args drive_documents() args.
	 * @return array{0: string[], 1: array} WHERE parts and their params, in placeholder order.
	 */
	private function drive_documents_scope( array $args ): array {
		global $wpdb;

		$author    = isset( $args['author'] ) ? (int) $args['author'] : 0;
		$folder_id = isset( $args['folder_id'] ) ? (int) $args['folder_id'] : 0;

		// `status` is an ALLOWLIST, not a passthrough — it lands in an indexed
		// column of a query a member controls through the URL. The trash view is
		// the only caller that asks for anything but `publish`, and it asks for a
		// listing the member can restore from: without one, trashing is a one-way
		// door and the row is simply gone from every surface they have.
		$status = ( isset( $args['status'] ) && in_array( $args['status'], array( 'publish', 'trash' ), true ) )
			? (string) $args['status']
			: 'publish';

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::DOCUMENTS );

		// `any_folder` spans the whole drive rather than one folder — what a
		// "Recent" view needs, since recency is a property of the document and
		// not of where it happens to be filed.
		//
		// INDEX REALITY, measured on a 30,000-document fixture.
		//
		// TWO INDEXES, AND WHICH ONE RUNS DEPENDS ON THE SHAPE OF THE QUERY.
		//
		// INSIDE A FOLDER there is no drive predicate — the folder already
		// scoped the drive — so the query is `media_type`, `folder_id`,
		// `status`, `created_at`, which is `KEY doc_listing` verbatim. That is
		// why doc_listing is NOT redundant now that drive_listing exists, and
		// must not be dropped: drive_listing has `drive_type`/`drive_id` at
		// positions 2 and 3, so a folder listing that does not name a drive
		// cannot use it past `media_type`.
		//
		// AT THE DRIVE ROOT the drive predicate makes the query `media_type`,
		// `drive_type`, `drive_id`, `folder_id`, `status`, `created_at` —
		// `KEY drive_listing` verbatim. Measured: 234 rows examined at 100%
		// filtered, against 8,032 at 1.38% before.
		//
		// `any_folder` (the Recent view) drops `folder_id`, so it reads
		// drive_listing's first three columns and then stops — indexed, but not
		// the clean left-to-right read the other two get. That is the remaining
		// soft spot and it is a much smaller one: the drive scope is applied by
		// the index rather than by a post-filter over the whole document table.
		$any_folder = ! empty( $args['any_folder'] );
		$drive_type = isset( $args['drive_type'] ) ? (string) $args['drive_type'] : 'user';
		$drive_id   = isset( $args['drive_id'] ) ? (int) $args['drive_id'] : $author;

		// A SPACE ROOT carries its folder predicate INSIDE the drive clause below,
		// not here: a document LINKED into the space keeps the `folder_id` of its
		// HOME drive, so a global `folder_id = 0` dropped every linked file that
		// happens to be filed in a folder at home — listed nowhere in the space,
		// yet openable there by id.
		$space_root = ! $any_folder && 0 === $folder_id && 'space' === $drive_type && $drive_id > 0;
		$where      = ( $any_folder || $space_root )
			? array( $type_sql, 'status = %s', self::not_dm_sql( '' ) )
			: array( $type_sql, 'folder_id = %d', 'status = %s', self::not_dm_sql( '' ) );
		$params     = ( $any_folder || $space_root )
			? array_merge( $type_params, array( $status ) )
			: array_merge( $type_params, array( $folder_id, $status ) );

		// A held upload is a draft, so its owner would not find what they just added. Asked for only when they have one:
		// every other listing keeps the plain `status =` the index is built for.
		$held_for = 'publish' === $status ? (int) ( $args['held_for'] ?? 0 ) : 0;
		$held     = $held_for > 0 ? $this->query_count(
			array(
				'author_id'         => $held_for,
				'status'            => 'draft',
				'moderation_status' => 'pending',
				'privacy'           => 'any',
				'media_types'       => MediaTypes::DOCUMENTS,
			)
		) : 0;
		if ( $held > 0 ) {
			$where[ (int) array_search( 'status = %s', $where, true ) ] = "( status = %s OR ( status = 'draft' AND moderation_status = 'pending' AND post_author = " . $held_for . ' ) )';
		}

		// For a change of who may see a drive's files, never for a listing: one waiting for approval, rejected or in the
		// trash can be published again. 2.8.3.
		if ( ! empty( $args['unpublished'] ) ) {
			$where[ (int) array_search( 'status = %s', $where, true ) ] = "( status = %s OR status IN ( 'draft', 'trash' ) )";
		}

		// ROOT SCOPING IS THE DRIVE, NOT THE AUTHOR.
		//
		// Scoping on `post_author = %d` would work only because a
		// personal drive's owner and its documents' uploader are the same person.
		// That coincidence makes a Space-root upload impossible:
		// filed by a member, it would list under THEM rather than under the
		// Space. `post_author` means only "who uploaded this".
		//
		// `drive_id = 0` is carried alongside for rows Migrator v29's bounded
		// backfill has not reached yet — on those the author IS the drive, so
		// falling back to it is correct rather than merely tolerant, and a
		// half-migrated site lists exactly what it listed before.
		if ( ( $any_folder || 0 === $folder_id ) && $drive_id > 0 ) {
			// THE `OR` IS TEMPORARY, AND IT COSTS THE INDEX WHILE IT LASTS.
			//
			// Measured 2026-08-19 on a 30,000-document fixture: with the OR in
			// place the optimiser SEES `drive_listing` in `possible_keys` and
			// refuses it, falling back to `doc_listing` — 8,032 rows examined
			// at 1.38% filtered for one page at OFFSET 1000. An OR cannot
			// satisfy positions 2 and 3 of a composite index, so the six-column
			// index v29 added was paying write cost on the hottest table in the
			// product and serving nothing.
			//
			// The second branch exists only for rows Migrator v29's bounded
			// backfill has not stamped yet. Once the backfill reports finished
			// there are none, so the predicate collapses to the drive alone and
			// `drive_listing` matches left-to-right — which is what §12 has
			// claimed all along.
			//
			// Rows the backfill SKIPS are not lost by this: it skips only
			// `post_author <= 0`, and the legacy branch could never match those
			// either (it needs `post_author = %d` with a real author). An
			// ownerless row belongs to no personal drive, so listing it under
			// one was never right.
			if ( 'space' === $drive_type ) {
				list( $space_sql, $space_params ) = $this->space_drive_clause( $drive_id, $space_root, $status );
				$where[]                          = $space_sql;
				$params                           = array_merge( $params, $space_params );
			} else {
				list( $drive_sql, $drive_params ) = self::own_drive_clause( $drive_id, $author > 0 ? $author : $drive_id, $drive_type );
				$where[]                          = $drive_sql;
				$params                           = array_merge( $params, $drive_params );
			}
		}

		// A drive with 2,000 documents is unusable without a way to narrow it and
		// a way to reorder it — big-site checklist item 5. Both run on indexed
		// columns, and the sort column comes from a fixed allowlist because a
		// column name cannot be a prepared parameter.
		// A trash view hides documents that went to the trash WITH their folder:
		// they come back when the folder does, and restoring one alone would put
		// it inside a folder nobody can open.
		if ( ! empty( $args['exclude_meta'] ) ) {
			$meta_tbl = $wpdb->prefix . 'mvs_media_meta';
			$where[]  = "NOT EXISTS ( SELECT 1 FROM {$meta_tbl} xm WHERE xm.media_id = {$wpdb->prefix}mvs_media_index.media_id AND xm.meta_key = %s )";
			$params[] = (string) $args['exclude_meta'];
		}

		if ( ! empty( $args['doc_type'] ) ) {
			list( $mime_sql, $mime_params ) = $this->document_type_clause( (string) $args['doc_type'] );

			$where[] = $mime_sql;
			$params  = array_merge( $params, $mime_params );
		}

		return array( $where, $params );
	}

	/**
	 * SQL for the documents a space drive lists: those whose home is the space, plus those linked into it.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $space_id   Space drive id.
	 * @param bool   $space_root Listing the space root (native rows filed in no folder).
	 * @param string $status     Listing status; linked files join the live listing only.
	 * @return array{0: string, 1: array} WHERE part and its params.
	 */
	private function space_drive_clause( int $space_id, bool $space_root, string $status ): array {
		global $wpdb;

		// A SPACE DRIVE LISTS TWO SETS AS ONE: the documents whose HOME is
		// this space, plus documents linked in from another home drive via
		// mvs_media_spaces (a member adding an existing file to this space).
		// The link is what lets one file appear in several spaces without a
		// copy — see Migrator v33 / MediaSpaceRepository.
		//
		// The subquery costs the drive index the same way the legacy OR
		// in drive_documents_scope() does, and for the same reason (an OR/IN can't satisfy the
		// composite left-to-right). Accepted here: a space drive is a
		// bounded, human-sized library (one community's files), not the
		// whole-site personal-drive hot path the index comment agonises
		// over. mvs_media_spaces.space_id is indexed, so the inner lookup
		// is a key read.
		// ponytail: correlated subquery per space-root listing; denormalise
		// a space_id column onto the index if a single space ever grows past
		// what this comfortably scans.
		//
		// The folder predicate applies to the NATIVE set only (see
		// $space_root in drive_documents_scope()): a linked file sits at the space root
		// whatever folder it is filed in at home.
		//
		// Linked files join the LIVE listing only. The `status` predicate already
		// keeps a linked file its owner trashed out of the live view; the
		// trash view is the space's OWN bin, and a file trashed on its
		// owner's drive is theirs to restore there, not the space's.
		$native = $space_root
			? '( drive_type = %s AND drive_id = %d AND folder_id = 0 )'
			: '( drive_type = %s AND drive_id = %d )';
		if ( 'publish' !== $status ) {
			return array( $native, array( 'space', $space_id ) );
		}
		$spaces_tbl = $wpdb->prefix . 'mvs_media_spaces';
		return array( "( {$native} OR media_id IN ( SELECT media_id FROM {$spaces_tbl} WHERE space_id = %d ) )", array( 'space', $space_id, $space_id ) );
	}

	/**
	 * SQL for the documents that live on one drive. The list and its count both use it.
	 *
	 * Until the backfill has stamped every row, one without a drive belongs to its author.
	 *
	 * @param int    $drive_id   Drive.
	 * @param int    $author     Author of the rows without a drive.
	 * @param string $drive_type Drive kind.
	 * @return array{0:string,1:array<int,scalar>} Fragment and params.
	 */
	private static function own_drive_clause( int $drive_id, int $author, string $drive_type = 'user' ): array {
		return self::drive_backfill_finished()
			? array( 'drive_type = %s AND drive_id = %d', array( $drive_type, $drive_id ) )
			: array( '( ( drive_type = %s AND drive_id = %d ) OR ( drive_id = 0 AND post_author = %d ) )', array( $drive_type, $drive_id, $author ) );
	}

	/**
	 * SQL for "the drive a row's `space` privacy is judged against".
	 *
	 * Mirrors Pro's PermissionService::drive_from_row(): the row's own drive
	 * columns when both are set, else (folder_id, post_author) so the caller can
	 * resolve the folder's drive, or the author's personal drive when the folder
	 * is gone. Four columns so the caller's answer is matched as a tuple.
	 *
	 * @since 2.5.1
	 *
	 * @return string Comma-separated select list / row-constructor body.
	 */
	private static function space_drive_tuple_sql(): string {
		$has = "( drive_type <> '' AND drive_id > 0 )";

		return "CASE WHEN {$has} THEN drive_type ELSE '' END, CASE WHEN {$has} THEN drive_id ELSE 0 END, CASE WHEN {$has} THEN 0 ELSE folder_id END, CASE WHEN {$has} THEN 0 ELSE post_author END";
	}

	/**
	 * Viewer-visibility WHERE clause for drive_documents().
	 *
	 * Free applies it; Pro decides it. Every input is a plain value Pro's
	 * PermissionService computed for ONE viewer on ONE listing, so the privacy
	 * ladder stays in Pro and this only turns its answer into an OR of indexed
	 * or bounded predicates. A row matches when ANY of these holds:
	 *
	 * - `author`   the viewer uploaded it;
	 * - `privacy`  its privacy value is open to this viewer on its own;
	 * - `drives`   its privacy is `space` and the drive it is judged against
	 *              (space_drive_tuple_sql()) is one of these tuples;
	 * - `grantee`  the viewer, or one of their roles, holds a live document grant;
	 * - `folders`  it sits in a folder whose ancestor chain carries a grant;
	 * - `spaces`   it is linked into a space the viewer is a member of;
	 * - `media`    it is one of these ids (a presented share link).
	 *
	 * An empty spec matches nothing: fail closed.
	 *
	 * @since 2.5.1
	 *
	 * @param array $spec {
	 *     @type int      $author  Viewer id, 0 for none.
	 *     @type string[] $privacy Privacy values visible without anything else.
	 *     @type array[]  $drives  [drive_type, drive_id, folder_id, author] tuples.
	 *     @type array    $grantee { @type int $user_id, @type string[] $roles }.
	 *     @type int[]    $folders Folder ids.
	 *     @type int[]    $spaces  Space ids.
	 *     @type int[]    $media   Media ids.
	 * }
	 * @return array{0: string, 1: array} SQL fragment and params.
	 */
	private function document_visibility_clause( array $spec ): array {
		global $wpdb;

		$index  = $wpdb->prefix . 'mvs_media_index';
		$or     = array();
		$params = array();

		$in = static function ( array $values, string $format ): string {
			return implode( ', ', array_fill( 0, count( $values ), $format ) );
		};

		if ( ! empty( $spec['author'] ) ) {
			$or[]     = 'post_author = %d';
			$params[] = (int) $spec['author'];
		}

		$privacy = array_values( array_filter( array_map( 'strval', (array) ( $spec['privacy'] ?? array() ) ) ) );
		if ( $privacy ) {
			$or[]   = 'privacy IN ( ' . $in( $privacy, '%s' ) . ' )';
			$params = array_merge( $params, $privacy );
		}

		$drives = array_values( (array) ( $spec['drives'] ?? array() ) );
		if ( $drives ) {
			$or[] = "( privacy = 'space' AND ( " . self::space_drive_tuple_sql() . ' ) IN ( ' . $in( $drives, '( %s, %d, %d, %d )' ) . ' ) )';
			foreach ( $drives as $drive ) {
				$drive    = array_values( (array) $drive );
				$params[] = (string) ( $drive[0] ?? '' );
				$params[] = (int) ( $drive[1] ?? 0 );
				$params[] = (int) ( $drive[2] ?? 0 );
				$params[] = (int) ( $drive[3] ?? 0 );
			}
		}

		$grantee_id = (int) ( $spec['grantee']['user_id'] ?? 0 );
		if ( $grantee_id > 0 ) {
			$grants = $wpdb->prefix . 'mvs_access_grants';

			list( $grantee_sql, $grantee_params ) = $this->grantee_clause( $grantee_id, (array) ( $spec['grantee']['roles'] ?? array() ) );

			// `target` (target_type, media_id) serves the correlated lookup.
			$or[]   = "EXISTS ( SELECT 1 FROM {$grants} g WHERE g.target_type = 'media' AND g.media_id = {$index}.media_id AND {$grantee_sql} AND g.revoked_at IS NULL AND ( g.expires_at IS NULL OR g.expires_at > %s ) )";
			$params = array_merge( $params, $grantee_params, array( current_time( 'mysql', true ) ) );
		}

		$folders = array_values( array_filter( array_map( 'intval', (array) ( $spec['folders'] ?? array() ) ) ) );
		if ( $folders ) {
			$or[]   = 'folder_id IN ( ' . $in( $folders, '%d' ) . ' )';
			$params = array_merge( $params, $folders );
		}

		$spaces = array_values( array_filter( array_map( 'intval', (array) ( $spec['spaces'] ?? array() ) ) ) );
		if ( $spaces ) {
			$links  = $wpdb->prefix . 'mvs_media_spaces';
			$or[]   = "{$index}.media_id IN ( SELECT l.media_id FROM {$links} l WHERE l.space_id IN ( " . $in( $spaces, '%d' ) . ' ) )';
			$params = array_merge( $params, $spaces );
		}

		$media = array_values( array_filter( array_map( 'intval', (array) ( $spec['media'] ?? array() ) ) ) );
		if ( $media ) {
			$or[]   = "{$index}.media_id IN ( " . $in( $media, '%d' ) . ' )';
			$params = array_merge( $params, $media );
		}

		return array( $or ? '( ' . implode( ' OR ', $or ) . ' )' : '1 = 0', $params );
	}

	/**
	 * What a viewer's permission on a drive listing depends on, in bounded form.
	 *
	 * Pro cannot decide `space` privacy or a space link in SQL: both ask the
	 * BuddyNext bridge per drive. So it asks per DISTINCT drive, folder and
	 * linked space among the listing's rows — a handful however large the drive
	 * is — and hands the answers back to drive_documents() as `visible_to`.
	 * One DISTINCT query per facet asked for, over the same scope the listing uses.
	 *
	 * @since 2.5.1
	 *
	 * `$skip_author` leaves out the viewer's own rows: the spec's `author` rung
	 * already admits them, so they widen nothing, and on the viewer's own drive
	 * (all theirs, the common case) every facet then comes back empty.
	 *
	 * @param array    $args        drive_documents() args.
	 * @param string[] $want        Any of `drives`, `folders`, `spaces`.
	 * @param int      $skip_author Viewer whose own rows need no facet; 0 for none.
	 * @return array{drives: array[], folders: int[], spaces: int[]}
	 */
	public function drive_document_facets( array $args, array $want = array( 'drives', 'folders', 'spaces' ), int $skip_author = 0 ): array {
		global $wpdb;

		$index = $wpdb->prefix . 'mvs_media_index';
		$out   = array(
			'drives'  => array(),
			'folders' => array(),
			'spaces'  => array(),
		);

		list( $where, $params ) = $this->drive_documents_scope( $args );

		if ( $skip_author > 0 ) {
			$where[]  = 'post_author <> %d';
			$params[] = $skip_author;
		}

		$where_sql = implode( ' AND ', $where );

		if ( in_array( 'drives', $want, true ) ) {
			// The values are bound; only the table name and the placeholder
			// fragment built above are interpolated.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$mvs_drive_sql = $wpdb->prepare( 'SELECT DISTINCT ' . self::space_drive_tuple_sql() . " FROM {$index} WHERE {$where_sql} AND privacy = 'space'", ...$params );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$rows = (array) $wpdb->get_results( $mvs_drive_sql, ARRAY_N );

			foreach ( $rows as $row ) {
				$out['drives'][] = array( (string) $row[0], (int) $row[1], (int) $row[2], (int) $row[3] );
			}
		}

		if ( in_array( 'folders', $want, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$out['folders'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT folder_id FROM {$index} WHERE {$where_sql} AND folder_id > 0", ...$params ) ) );
		}

		if ( in_array( 'spaces', $want, true ) ) {
			$links = $wpdb->prefix . 'mvs_media_spaces';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$out['spaces'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT space_id FROM {$links} WHERE media_id IN ( SELECT media_id FROM {$index} WHERE {$where_sql} )", ...$params ) ) );
		}

		return $out;
	}

	/**
	 * The WHERE clause and bound params for "documents shared with this member".
	 *
	 * Extracted so the listing and its COUNT ask the same question. The
	 * predicate is subtle — grantee type, role membership, revocation, expiry,
	 * target type, and the owner exclusion — and two hand-written copies of it
	 * would drift the moment one gained a clause. The count is the one that
	 * would drift silently: a tab reading "12" beside a list of 8 is not an
	 * obvious bug, it is just wrong.
	 *
	 * @since 2.4.0
	 *
	 * @param int      $user_id Viewer.
	 * @param string[] $roles   The viewer's roles.
	 * @return array{0:string,1:array} WHERE fragment and its params, in placeholder order.
	 */
	private function shared_with_scope( int $user_id, array $roles ): array {
		// Params are appended in PLACEHOLDER ORDER. Building them out of order and
		// splicing one back into position works right up until somebody adds a
		// clause, and a misaligned prepare() is a silent wrong-answer bug.
		list( $grantee_sql, $params ) = $this->grantee_clause( $user_id, $roles );

		// "Shared with me" means things OTHER PEOPLE gave me. A role grant is
		// legitimately made to a role, and the uploader usually holds that role
		// too — so sharing to "Subscriber" put your own document into your own
		// Shared-with-me band. The scope is what was
		// missing, not the grant: `PermissionService::grant()` correctly refuses
		// a DIRECT grant to the owner (`mvs_grant_redundant`) and must keep
		// accepting the role grant, which is not redundant for its other holders.
		$where = "{$grantee_sql}
		           AND g.revoked_at IS NULL
		           AND ( g.expires_at IS NULL OR g.expires_at > %s )
		           AND g.target_type = %s
		           AND m.media_type = %s
		           AND m.status = %s
		           AND m.post_author <> %d";

		$params[] = current_time( 'mysql', true );
		$params[] = 'media';
		$params[] = 'document';
		$params[] = 'publish';
		$params[] = $user_id;

		return array( $where, $params );
	}

	/**
	 * "This grant row is held by this viewer": the user directly, or a role they hold.
	 *
	 * Grants table alias `g`. Shared by "shared with me" and the drive listing's
	 * visibility clause so the two cannot disagree about who a grant belongs to.
	 *
	 * @since 2.5.1
	 *
	 * @param int      $user_id Viewer.
	 * @param string[] $roles   The viewer's roles.
	 * @return array{0: string, 1: array} SQL fragment and params.
	 */
	private function grantee_clause( int $user_id, array $roles ): array {
		$roles  = array_values( array_map( 'strval', $roles ) );
		$sql    = '( ( g.grantee_type = %s AND g.user_id = %d )';
		$params = array( 'user', $user_id );

		if ( $roles ) {
			$sql   .= ' OR ( g.grantee_type = %s AND g.grantee_role IN ( ' . implode( ', ', array_fill( 0, count( $roles ), '%s' ) ) . ' ) )';
			$params = array_merge( $params, array( 'role' ), $roles );
		}

		return array( $sql . ' )', $params );
	}

	/**
	 * How many documents are shared with this member.
	 *
	 * `COUNT(DISTINCT media_id)`, not `count()` of a page of rows — the drive's
	 * "Shared with me" tab states the size of the set, and the set is larger
	 * than any page of it.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args { @type int $user_id, @type string[] $roles }.
	 * @return int
	 */
	public function count_documents_shared_with( array $args = array() ): int {
		global $wpdb;

		$user_id = isset( $args['user_id'] ) ? (int) $args['user_id'] : 0;
		$roles   = isset( $args['roles'] ) && is_array( $args['roles'] ) ? array_values( $args['roles'] ) : array();

		if ( $user_id <= 0 ) {
			return 0;
		}

		$grants = $wpdb->prefix . 'mvs_access_grants';
		$index  = $wpdb->prefix . 'mvs_media_index';

		list( $where, $params ) = $this->shared_with_scope( $user_id, $roles );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(DISTINCT m.media_id) FROM {$grants} g INNER JOIN {$index} m ON m.media_id = g.media_id WHERE {$where}", ...$params )
		);
	}

	/**
	 * Documents shared WITH a viewer, by direct grant.
	 *
	 * Here rather than in Pro because it JOINS `mvs_media_index`, and Free owns
	 * that table. Pro's `/me/shared` route built this query itself at first —
	 * assigning the table name to a variable and joining it, which is precisely
	 * the shape the P1.1 audit records as a grep blind spot ("Pro assigns the
	 * table to a variable and queries that"). It survived the architecture check
	 * and the duplication gate, and was found only by a self-audit that went
	 * looking for that exact pattern.
	 *
	 * Direct DOCUMENT grants only. A folder grant surfaces as the folder,
	 * navigable in its owner's tree; flattening its contents here would list the
	 * same document twice with no way to tell why (design §5).
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type int      $user_id  Viewer. Required.
	 *     @type string[] $roles    Viewer's roles, for role grants.
	 *     @type int      $per_page Default 50.
	 *     @type int      $page     Default 1.
	 * }
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public function documents_shared_with( array $args = array() ): array {
		global $wpdb;

		$user_id  = isset( $args['user_id'] ) ? (int) $args['user_id'] : 0;
		$roles    = isset( $args['roles'] ) && is_array( $args['roles'] ) ? array_values( $args['roles'] ) : array();
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 50;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

		$empty = array(
			'items' => array(),
			'total' => 0,
			'pages' => 0,
		);

		if ( $user_id <= 0 ) {
			return $empty;
		}

		$grants = $wpdb->prefix . 'mvs_access_grants';
		$index  = $wpdb->prefix . 'mvs_media_index';

		list( $where, $params ) = $this->shared_with_scope( $user_id, $roles );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(DISTINCT m.media_id) FROM {$grants} g INNER JOIN {$index} m ON m.media_id = g.media_id WHERE {$where}", ...$params )
		);

		$page_params   = $params;
		$page_params[] = $per_page;
		$page_params[] = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT m.media_id, m.title, m.slug, m.description, m.post_author, m.media_type,
				        m.file_type, m.file_size, m.privacy, m.folder_id, m.created_at
				   FROM {$grants} g
				   INNER JOIN {$index} m ON m.media_id = g.media_id
				  WHERE {$where}
				  ORDER BY m.created_at DESC
				  LIMIT %d OFFSET %d",
				...$page_params
			),
			ARRAY_A
		);

		return array(
			'items' => $rows,
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * How closed a privacy value is. Instance form, for the boundary interface.
	 *
	 * @since 2.4.0
	 *
	 * @param string $privacy Privacy value.
	 * @return int
	 */
	public function privacy_level( string $privacy ): int {
		return self::privacy_rank( $privacy );
	}

	/**
	 * Every privacy value strictly looser than the given one.
	 *
	 * @since 2.4.0
	 *
	 * @param string $privacy Privacy value.
	 * @return string[]
	 */
	public function privacy_levels_looser_than( string $privacy ): array {
		$rank = self::privacy_rank( $privacy );

		if ( $rank <= 0 ) {
			return array();
		}

		return array_slice( self::PRIVACY_ORDER, 0, $rank );
	}

	/**
	 * Tighten the privacy of every document sitting in the given folders.
	 *
	 * ONE indexed UPDATE, not a row-by-row walk: a Space drive folder can hold
	 * tens of thousands of documents and this runs while somebody waits.
	 *
	 * TIGHTENING ONLY. Rows already at or beyond the target are left alone, so an
	 * explicit `private` on a single file outranks its container and a later
	 * loosening of the folder cannot silently re-expose it. That asymmetry is the
	 * whole point of T2: the dangerous direction is blocked, the safe one is not.
	 *
	 * Lives in Free because Free owns this table — Pro calls it rather than
	 * writing `mvs_media_index` directly (architecture invariant 6).
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $folder_ids Folder ids whose direct documents are affected.
	 * @param string $privacy    Target privacy.
	 * @param int    $limit      0 for no limit; above 0 the update is capped so a
	 *                           caller can batch a very large subtree.
	 * @return int Rows changed.
	 */
	public function tighten_document_privacy_in_folders( array $folder_ids, string $privacy, int $limit = 0 ): int {
		global $wpdb;

		$folder_ids = array_values( array_unique( array_filter( array_map( 'intval', $folder_ids ), static fn( $id ) => $id >= 0 ) ) );
		$target     = self::privacy_rank( $privacy );

		if ( ! $folder_ids || $target < 0 ) {
			return 0;
		}

		// Only values strictly LOOSER than the target move. `public` is the
		// loosest level there is, so nothing can be looser than it and a
		// "tightening" to public moves nothing by definition.
		if ( 0 === $target ) {
			return 0;
		}

		$looser = array_slice( self::PRIVACY_ORDER, 0, $target );

		$index = $wpdb->prefix . 'mvs_media_index';

		$folder_placeholders  = implode( ', ', array_fill( 0, count( $folder_ids ), '%d' ) );
		$privacy_placeholders = implode( ', ', array_fill( 0, count( $looser ), '%s' ) );

		$params = array_merge(
			array( $privacy ),
			$folder_ids,
			$looser,
			array( 'document' )
		);

		$sql = "UPDATE {$index}
		           SET privacy = %s
		         WHERE folder_id IN ({$folder_placeholders})
		           AND privacy IN ({$privacy_placeholders})
		           AND media_type = %s";

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d';
			$params[] = $limit;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$changed = (int) $wpdb->query( $wpdb->prepare( $sql, ...$params ) );

		if ( $changed > 0 ) {
			// A bulk UPDATE bypasses the per-id invalidation every other write
			// goes through, so the whole request cache goes rather than guessing
			// which ids moved — a stale `privacy` here is a stale ACCESS answer.
			self::$row_cache         = array();
			self::$meta_fully_loaded = array();
		}

		return $changed;
	}

	/**
	 * How many documents a privacy tightening would change.
	 *
	 * Backs the confirmation copy — "47 documents inside will also become
	 * private" — so the number the member is shown is the number that will move,
	 * counted the same way the UPDATE selects.
	 *
	 * @since 2.4.0
	 *
	 * @param int[]  $folder_ids Folder ids.
	 * @param string $privacy    Target privacy.
	 * @return int
	 */
	public function count_documents_to_tighten( array $folder_ids, string $privacy ): int {
		global $wpdb;

		$folder_ids = array_values( array_unique( array_filter( array_map( 'intval', $folder_ids ), static fn( $id ) => $id >= 0 ) ) );
		$target     = self::privacy_rank( $privacy );

		if ( ! $folder_ids || $target < 0 ) {
			return 0;
		}

		// Nothing is looser than `public`, so counting a tightening to it is 0.
		if ( 0 === $target ) {
			return 0;
		}

		$looser = array_slice( self::PRIVACY_ORDER, 0, $target );

		$index = $wpdb->prefix . 'mvs_media_index';

		$folder_placeholders  = implode( ', ', array_fill( 0, count( $folder_ids ), '%d' ) );
		$privacy_placeholders = implode( ', ', array_fill( 0, count( $looser ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$index}
				  WHERE folder_id IN ({$folder_placeholders})
				    AND privacy IN ({$privacy_placeholders})
				    AND media_type = %s",
				...array_merge( $folder_ids, $looser, array( 'document' ) )
			)
		);
	}

	/**
	 * Rows written per statement by the batch writers below.
	 *
	 * @since 2.6.0
	 */
	private const BATCH_CHUNK = 500;

	/**
	 * Set one privacy on many media items.
	 *
	 * The batch form of set( $id, 'privacy', ... ): one read and one UPDATE per
	 * 500 rows instead of three queries per row, for album-wide changes on
	 * albums of thousands of photos. Only rows whose
	 * privacy actually changes are written, and each of them still fires
	 * `mvs_media_privacy_changed`, so file placement, cloud repatriation and
	 * activity privacy follow exactly as they do for a single write.
	 *
	 * @since 2.6.0
	 *
	 * @param int[]  $media_ids Media IDs.
	 * @param string $privacy   Privacy slug.
	 * @return int[] IDs whose privacy changed.
	 */
	public function set_privacy_many( array $media_ids, string $privacy ): array {
		global $wpdb;

		$changed = array();
		if ( 'dm' === $privacy ) {
			return $changed; // See crosses_dm().
		}
		foreach ( array_chunk( $this->media_ids_only( $media_ids ), self::BATCH_CHUNK ) as $chunk ) {
			$in  = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$old = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT media_id, privacy FROM {$wpdb->prefix}mvs_media_index WHERE media_id IN ({$in}) AND ( privacy <> %s OR privacy IS NULL ) AND ( privacy IS NULL OR privacy <> 'dm' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( $chunk, array( $privacy ) )
				),
				ARRAY_A
			);
			if ( empty( $old ) ) {
				continue;
			}

			$ids = array_map( 'intval', wp_list_pluck( $old, 'media_id' ) );
			$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}mvs_media_index SET privacy = %s, updated_at = %s WHERE media_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( array( $privacy, current_time( 'mysql', true ) ), $ids )
				)
			);

			$now = current_time( 'mysql', true );
			foreach ( $old as $row ) {
				$mid = (int) $row['media_id'];
				// Keep a prefetched row warm with the new values instead of
				// dropping it, so listeners reading the row cost no query.
				if ( isset( self::$row_cache[ $mid ] ) ) {
					self::$row_cache[ $mid ]['privacy']    = $privacy;
					self::$row_cache[ $mid ]['updated_at'] = $now;
				}
				$changed[] = $mid;
				// Same as set(): a row with no stored privacy is written, not announced.
				if ( null !== $row['privacy'] ) {
					/** This action is documented in includes/Repository/MediaRepository.php */
					do_action( 'mvs_media_privacy_changed', $mid, $privacy, (string) $row['privacy'] );
				}
			}
		}

		return $changed;
	}

	/**
	 * Point many media items at one album (0 = no album).
	 *
	 * The batch form of set( $id, 'album_id', ... ): one UPDATE per 500 rows.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $media_ids Media IDs.
	 * @param int   $album_id  Album post ID, or 0.
	 * @return void
	 */
	public function set_album_pointer_many( array $media_ids, int $album_id ): void {
		global $wpdb;

		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $this->media_ids_only( $media_ids ), self::BATCH_CHUNK ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}mvs_media_index SET album_id = %d, updated_at = %s WHERE media_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( array( $album_id, $now ), $chunk )
				)
			);
			foreach ( $chunk as $mid ) {
				if ( isset( self::$row_cache[ $mid ] ) ) {
					self::$row_cache[ $mid ]['album_id']   = $album_id;
					self::$row_cache[ $mid ]['updated_at'] = $now;
				}
			}
		}
	}

	/**
	 * Write one meta key for many media items, each with its own value.
	 *
	 * One multi-row upsert per 500 rows instead of one REPLACE per row.
	 *
	 * @since 2.6.0
	 *
	 * @param string            $key    Meta key.
	 * @param array<int,string> $values Media ID => value.
	 * @return void
	 */
	public function set_meta_many( string $key, array $values ): void {
		global $wpdb;

		$allowed = array_flip( $this->media_ids_only( array_keys( $values ) ) );
		$values  = array_intersect_key( $values, $allowed );

		foreach ( array_chunk( $values, self::BATCH_CHUNK, true ) as $chunk ) {
			$rows = array();
			$args = array();
			foreach ( $chunk as $mid => $value ) {
				$rows[] = '(%d, %s, %s)';
				array_push( $args, (int) $mid, $key, (string) $value );
				self::invalidate_row_cache( (int) $mid );
			}
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}mvs_media_meta (media_id, meta_key, meta_value) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					...$args
				)
			);
		}
	}

	/**
	 * Delete one meta key from many media items.
	 *
	 * @since 2.6.0
	 *
	 * @param string $key       Meta key.
	 * @param int[]  $media_ids Media IDs.
	 * @return void
	 */
	public function delete_meta_many( string $key, array $media_ids ): void {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $media_ids ), self::BATCH_CHUNK ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}mvs_media_meta WHERE meta_key = %s AND media_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( array( $key ), $chunk )
				)
			);
			array_map( array( self::class, 'invalidate_row_cache' ), $chunk );
		}
	}

	/**
	 * Drop album and collection ids, which set() refuses (refuses_cpt_id()),
	 * with one query for the whole list instead of one get_post_type() each.
	 *
	 * The two ID spaces overlap: a real media item can share its ID with an
	 * album. Its row is in the index and an album's never is, so an ID is
	 * dropped only when it has no media row; otherwise edits to such a media
	 * item would be silently thrown away.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $media_ids Candidate IDs.
	 * @return int[]
	 */
	private function media_ids_only( array $media_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$cpt = array();
		foreach ( array_chunk( $ids, self::BATCH_CHUNK ) as $chunk ) {
			$in  = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$cpt = array_merge(
				$cpt,
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->prefix}mvs_media_index i ON i.media_id = p.ID WHERE p.ID IN ({$in}) AND p.post_type IN ('mvs_album', 'mvs_collection') AND i.media_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						...$chunk
					)
				)
			);
		}

		return array_values( array_diff( $ids, array_map( 'intval', $cpt ) ) );
	}

	/**
	 * Set multiple fields at once for a media item.
	 *
	 * @param int   $media_id Media ID.
	 * @param array $data     Key-value pairs.
	 */
	public function set_many( int $media_id, array $data ): void {
		global $wpdb;

		if ( $this->refuses_cpt_id( $media_id, __METHOD__ ) ) {
			return;
		}

		$index_data = array();
		$meta_data  = array();

		foreach ( $data as $key => $value ) {
			if ( in_array( $key, self::$index_columns, true ) ) {
				$index_data[ $key ] = $value;
			} else {
				$meta_data[ $key ] = $value;
			}
		}

		// Bulk update index columns in one query.
		if ( ! empty( $index_data ) ) {
			$old_privacy = null;
			if ( array_key_exists( 'privacy', $index_data ) ) {
				$old_privacy = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT privacy FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d",
						$media_id
					)
				);
				if ( self::crosses_dm( $old_privacy, $index_data['privacy'] ) ) {
					unset( $index_data['privacy'] );
					$old_privacy = null;
				}
			}

			$exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d",
					$media_id
				)
			);

			$index_data['updated_at'] = current_time( 'mysql', true );

			if ( $exists ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prefix . 'mvs_media_index',
					$index_data,
					array( 'media_id' => $media_id )
				);
			} else {
				$index_data['media_id']   = $media_id;
				$index_data['created_at'] = current_time( 'mysql', true );
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prefix . 'mvs_media_index',
					$index_data
				);
			}

			// Before the hook, as in set(): listeners must read the new row.
			self::invalidate_row_cache( $media_id );

			if ( array_key_exists( 'privacy', $index_data ) && null !== $old_privacy && (string) $old_privacy !== (string) $index_data['privacy'] ) {
				/** This action is documented in includes/Repository/MediaRepository.php */
				do_action( 'mvs_media_privacy_changed', $media_id, (string) $index_data['privacy'], (string) $old_privacy );
			}
		}

		// Meta fields one by one (upsert). Each set() call self-invalidates.
		foreach ( $meta_data as $key => $value ) {
			$this->set( $media_id, $key, $value );
		}
	}

	/**
	 * What a media edit can change, read for announce_edit().
	 *
	 * Call before the edit writes anything, then hand the result to announce_edit()
	 * once it is done. Tags and categories are read from the taxonomies, because
	 * not every edit path keeps the cached `tags` / `category` fields current.
	 *
	 * @since 2.8.0
	 *
	 * @param int $media_id Media ID.
	 * @return array<string, string> Field => value.
	 */
	public function edit_snapshot( int $media_id ): array {
		$snapshot = array();
		foreach ( array( 'title', 'slug', 'description', 'privacy', 'allow_download', 'allow_comments', 'folder_id' ) as $field ) {
			$snapshot[ $field ] = (string) $this->get_raw( $media_id, $field );
		}
		$taxonomies = array(
			'tags'       => 'mvs_tag',
			'categories' => 'mvs_category',
		);
		foreach ( $taxonomies as $field => $taxonomy ) {
			$ids = wp_get_object_terms( $media_id, $taxonomy, array( 'fields' => 'ids' ) );
			$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
			sort( $ids );
			$snapshot[ $field ] = implode( ',', $ids );
		}

		return $snapshot;
	}

	/**
	 * Announce a finished media edit, when it changed anything.
	 *
	 * The one place mvs_media_updated fires, for every edit path (the REST update,
	 * the admin document screen, bulk edits, AI review, Pro's document update), so
	 * a save that changed nothing announces nothing.
	 *
	 * @since 2.8.0
	 *
	 * @param int                   $media_id Media ID.
	 * @param array<string, string> $before   edit_snapshot() taken before the edit.
	 * @param int                   $actor    User who made the edit.
	 * @return string[] Fields that changed.
	 */
	public function announce_edit( int $media_id, array $before, int $actor ): array {
		$changed = array_keys( array_diff_assoc( $this->edit_snapshot( $media_id ), $before ) );

		if ( $changed ) {
			/**
			 * Fires after an edit changed a media item.
			 *
			 * Media live in MediaVerse's own table, so no core post hook fires for
			 * them: this is the hook a search index or an activity mirror refreshes
			 * on. Not fired for a save that changed nothing.
			 *
			 * @since 2.8.0
			 *
			 * @param int      $media_id Media ID.
			 * @param string[] $changed  Fields that changed: title, slug, description, privacy,
			 *                           allow_download, allow_comments, folder_id, tags, categories.
			 * @param int      $actor    User who made the edit (0 when none is signed in).
			 */
			do_action( 'mvs_media_updated', $media_id, $changed, $actor );
		}

		return $changed;
	}

	/**
	 * Delete a field for a media item.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $key      Field name.
	 */
	public function delete( int $media_id, string $key ): void {
		global $wpdb;

		if ( in_array( $key, self::$index_columns, true ) ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'mvs_media_index',
				array( $key => null ),
				array( 'media_id' => $media_id )
			);
			self::invalidate_row_cache( $media_id );
			return;
		}

		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_meta',
			array(
				'media_id' => $media_id,
				'meta_key' => $key,
			), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			array( '%d', '%s' )
		);

		self::invalidate_row_cache( $media_id );
	}

	/**
	 * Get all fields for a media item (index + meta merged).
	 *
	 * @param int $media_id Media ID.
	 * @return array All fields as key-value pairs.
	 */
	public function get_all( int $media_id ): array {
		// Serve from the per-request cache when prefetch() (or a prior get_all())
		// already loaded this media's full row. This is what lets a page call
		// prefetch() once and then render N tiles with zero per-tile queries.
		if ( isset( self::$row_cache[ $media_id ] ) && isset( self::$meta_fully_loaded[ $media_id ] ) ) {
			return self::$row_cache[ $media_id ];
		}

		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d",
				$media_id
			),
			ARRAY_A
		);

		$data = $row ?: array();

		$metas = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->prefix}mvs_media_meta WHERE media_id = %d",
				$media_id
			)
		);

		foreach ( $metas as $meta ) {
			$data[ $meta->meta_key ] = $meta->meta_value;
		}

		// Prime the per-request cache so subsequent get()/get_raw() on this media
		// — within this tile and across the page — are free, and mark meta fully
		// loaded so absent-key reads short-circuit (see get_raw Tier 1b). Only
		// when the row actually exists; absent media stays uncached so a later
		// insert under the same id isn't masked.
		if ( ! empty( $data ) ) {
			if ( ! isset( self::$row_cache[ $media_id ] ) ) {
				self::$row_cache[ $media_id ] = array();
			}
			foreach ( $data as $col => $val ) {
				self::$row_cache[ $media_id ][ $col ] = $val;
			}
			self::$meta_fully_loaded[ $media_id ] = true;
		}

		return $data;
	}

	/**
	 * May this item be downloaded? The one answer every Download control asks (single page, player block, REST
	 * response, the download route), so a surface cannot ship a working button the setting promised was hidden.
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function downloads_allowed( int $media_id ): bool {
		return self::download_rule( (string) $this->get( $media_id, 'media_type' ), (string) $this->get( $media_id, 'allow_download' ), $media_id );
	}

	/**
	 * Has the owner left comments on for this item? Absent means on; '0' is the
	 * owner's per-item switch. Existing comments stay visible either way.
	 *
	 * @since 2.8.1
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function comments_allowed( int $media_id ): bool {
		return '0' !== (string) $this->get( $media_id, 'allow_comments' );
	}

	/**
	 * The download rule from values already read. Photos, video and audio follow the site's Allow Downloads switch
	 * and the owner's per-item opt-out (absent means allow). Documents are a different flow: they follow their own
	 * switch, answered by `mvs_document_downloads_allowed` (MediaVerse Pro's Documents settings), and ignore both.
	 *
	 * @since 2.8.0
	 *
	 * @param string $media_type         Item type.
	 * @param string $allow_download_raw Stored per-item flag ('' when absent).
	 * @param int    $media_id           Media ID.
	 * @return bool
	 */
	public static function download_rule( string $media_type, string $allow_download_raw, int $media_id ): bool {
		if ( in_array( $media_type, \WPMediaVerse\Core\MediaTypes::DOCUMENTS, true ) ) {
			/**
			 * Whether documents may be downloaded by the people who can open them.
			 *
			 * @since 2.8.0
			 *
			 * @param bool $allowed  Default true.
			 * @param int  $media_id Document id.
			 */
			return (bool) apply_filters( 'mvs_document_downloads_allowed', true, $media_id );
		}

		return (bool) get_option( 'mvs_allow_downloads', true ) && '0' !== $allow_download_raw;
	}

	/**
	 * Which of these media ids exist in mvs_media_index, in one query.
	 *
	 * @since 2.7.0
	 *
	 * @param int[] $media_ids Media ids.
	 * @return int[] The ids that exist.
	 */
	public function existing_ids( array $media_ids ): array {
		$media_ids = array_values( array_filter( array_unique( array_map( 'intval', $media_ids ) ) ) );
		if ( ! $media_ids ) {
			return array();
		}

		global $wpdb;

		return array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE media_id IN (" . implode( ',', $media_ids ) . ')' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are ints.
			)
		);
	}

	/**
	 * Check if a media item exists in mvs_media_index.
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function exists( int $media_id ): bool {
		// A prefetched/cached index row means the media exists — skip the query.
		// can_view() calls exists() once per tile; without this, a prefetched
		// grid still fires one existence query per tile. (1.7.0)
		if ( isset( self::$row_cache[ $media_id ]['media_id'] ) ) {
			return true;
		}

		global $wpdb;

		return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d",
				$media_id
			)
		);
	}

	/**
	 * The published item a /media/{name}/ link names: its link name first, then, for a name of only digits
	 * that no item uses, the media number. Pages, REST ?slug= and permalink resolution share this one rule.
	 *
	 * @param string $name Link name or media number.
	 * @return array<string, mixed>|null
	 */
	public function find_by_link( string $name ): ?array {
		$row = $this->get_by_slug( $name );
		if ( ! $row && \WPMediaVerse\Core\Text::is_digits( $name ) ) {
			$row = $this->get_batch( array( (int) $name ) )[ (int) $name ] ?? null;
			if ( $row && 'publish' !== (string) ( $row['status'] ?? '' ) ) {
				$row = null;
			}
		}
		return $row ? (array) $row : null;
	}

	/**
	 * Look up a media item by its slug.
	 *
	 * @param string $slug   Media slug.
	 * @param string $status Post status to match.
	 * @return array|null Row as associative array or null.
	 */
	public function get_by_slug( string $slug, string $status = 'publish' ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}mvs_media_index WHERE slug = %s AND status = %s LIMIT 1",
				$slug,
				$status
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Fetch multiple media items by their IDs.
	 *
	 * @param array $media_ids Array of media IDs.
	 * @return array Associative array keyed by media_id.
	 */
	public function get_batch( array $media_ids ): array {
		global $wpdb;

		if ( empty( $media_ids ) ) {
			return array();
		}

		$media_ids    = array_map( 'absint', $media_ids );
		$placeholders = implode( ',', array_fill( 0, count( $media_ids ), '%d' ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}mvs_media_index WHERE media_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$media_ids
			),
			ARRAY_A
		);

		$result = array();
		foreach ( $rows as $row ) {
			$result[ $row['media_id'] ] = $row;
		}

		return $result;
	}

	/**
	 * Count distinct media that have a given meta key (and optional value).
	 *
	 * Used by Pro's transcode admin queue for "how many videos have
	 * transcode_status = queued/processing/done". Joins mvs_media_index to
	 * skip orphaned meta rows where the index entry was deleted.
	 *
	 * @since 1.3.0
	 *
	 * @param string      $meta_key   Required meta key.
	 * @param string|null $meta_value Optional value. Null = match any value.
	 * @return int Distinct media count.
	 */
	public function count_by_meta( string $meta_key, ?string $meta_value = null ): int {
		global $wpdb;

		if ( null === $meta_value ) {
			return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT mi.media_id) FROM {$wpdb->prefix}mvs_media_index mi INNER JOIN {$wpdb->prefix}mvs_media_meta mm ON mi.media_id = mm.media_id WHERE mm.meta_key = %s",
					$meta_key
				)
			);
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT mi.media_id) FROM {$wpdb->prefix}mvs_media_index mi INNER JOIN {$wpdb->prefix}mvs_media_meta mm ON mi.media_id = mm.media_id WHERE mm.meta_key = %s AND mm.meta_value = %s",
				$meta_key,
				$meta_value
			)
		);
	}

	/**
	 * Query media that have a given meta key (and optional value), with the
	 * small set of index columns Pro's transcode admin needs (id/title/author).
	 *
	 * Sister method of count_by_meta(). Same join + filter shape, paginated.
	 *
	 * @since 1.3.0
	 *
	 * @param string      $meta_key   Required meta key.
	 * @param string|null $meta_value Optional value. Null = match any value.
	 * @param int         $limit      Max rows.
	 * @param int         $offset     Pagination offset.
	 * @return array<int, array{media_id:int,title:string,post_author:int}>
	 */
	public function query_by_meta( string $meta_key, ?string $meta_value, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, $limit );
		$offset = max( 0, $offset );

		if ( null === $meta_value ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT mi.media_id, mi.title, mi.post_author FROM {$wpdb->prefix}mvs_media_index mi INNER JOIN {$wpdb->prefix}mvs_media_meta mm ON mi.media_id = mm.media_id WHERE mm.meta_key = %s ORDER BY mi.media_id DESC LIMIT %d OFFSET %d",
					$meta_key,
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT mi.media_id, mi.title, mi.post_author FROM {$wpdb->prefix}mvs_media_index mi INNER JOIN {$wpdb->prefix}mvs_media_meta mm ON mi.media_id = mm.media_id WHERE mm.meta_key = %s AND mm.meta_value = %s ORDER BY mi.media_id DESC LIMIT %d OFFSET %d",
					$meta_key,
					$meta_value,
					$limit,
					$offset
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Image rows that carry no value for a given meta key — the target set for
	 * a backfill (e.g. `placeholder_color` on a library uploaded before it
	 * existed). LEFT JOIN + NULL is the "meta absent" test.
	 *
	 * Keyset-paginated on `media_id` rather than OFFSET: as the caller writes
	 * the meta on each processed row it leaves this set, so an OFFSET would skip
	 * rows as the set shrinks, and a row that can never get a value (undecodable
	 * image) would loop forever at OFFSET 0. Walking `media_id > $after` visits
	 * each row once regardless of what the caller writes, and stays index-driven
	 * on a 2000+ item library.
	 *
	 * @since 2.4.0
	 *
	 * @param string $meta_key Meta key to test for absence.
	 * @param int    $limit    Max rows this page.
	 * @param int    $after    Return rows with media_id greater than this.
	 * @return array<int, array{media_id:int, file_path:string, file_type:string, privacy:string}>
	 */
	public function query_images_missing_meta( string $meta_key, int $limit, int $after = 0 ): array {
		global $wpdb;

		$limit = max( 1, $limit );
		$after = max( 0, $after );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT mi.media_id, mi.file_path, mi.file_type, mi.privacy
				FROM {$wpdb->prefix}mvs_media_index mi
				LEFT JOIN {$wpdb->prefix}mvs_media_meta mm
					ON mm.media_id = mi.media_id AND mm.meta_key = %s
				WHERE mi.media_id > %d
					AND mi.file_type LIKE %s
					AND mi.status = 'publish'
					AND mm.media_id IS NULL
				ORDER BY mi.media_id ASC
				LIMIT %d",
				$meta_key,
				$after,
				$wpdb->esc_like( 'image/' ) . '%',
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find public-privacy media rows for cloud operations (migrate / cleanup).
	 *
	 * Returns rows with the small set of columns CloudOps actually reads
	 * (media_id, file_path, file_url). Filters to status IN ('publish',
	 * 'draft') AND privacy = 'public'. Optional `local_url_only` flag adds a
	 * `file_url LIKE 'http%/wp-content/uploads/%'` filter for the migration
	 * scan (find media still pointing at local URLs); the cleanup scan omits
	 * it because cleanup wants all public media with local files regardless
	 * of where the public URL currently resolves.
	 *
	 * @since 1.3.0
	 *
	 * @param int  $limit          Max rows to return.
	 * @param bool $local_url_only When true, restrict to rows whose file_url
	 *                              still points at the local uploads dir.
	 * @param int  $after_id       Only rows with a larger media id: the cursor that lets a batch screen walk the
	 *                              whole library instead of re-reading the same first rows.
	 * @return array<int, array{media_id:int,file_path:string,file_url:string}>
	 */
	public function query_public_cloud_candidates( int $limit, bool $local_url_only = false, int $after_id = 0 ): array {
		global $wpdb;

		list( $where, $params ) = $this->public_cloud_candidate_where( $local_url_only, false );
		if ( $after_id > 0 ) {
			$where[]  = 'media_id > %d';
			$params[] = $after_id;
		}
		$params[] = max( 1, $limit );

		$sql = "SELECT media_id, file_path, file_url FROM {$wpdb->prefix}mvs_media_index WHERE " . implode( ' AND ', $where ) . ' ORDER BY media_id ASC LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The one predicate behind the cloud-candidate list and its count.
	 *
	 * Excludes local-only trees (`mvs_local_only_path_prefixes`, e.g. Pro
	 * documents): they never go to a media cloud driver, and listing them made
	 * "Migrate all" hand a public document to CloudOps, which rewrote its URL
	 * to the CDN and deleted its only copy (2.5.1). A prefix NOT LIKE is a
	 * residual filter on rows the status/privacy predicate already selected,
	 * so the keyed walk stays index-driven.
	 *
	 * @since 2.5.1
	 *
	 * @param bool $local_url_only Restrict to rows still pointing at local uploads.
	 * @param bool $invert         With $local_url_only, rows NOT pointing there.
	 * @return array{0:string[],1:array} WHERE fragments and bound params.
	 */
	private function public_cloud_candidate_where( bool $local_url_only, bool $invert ): array {
		// The same rule as StorageService::is_cloud_eligible(): public, published AND approved. A draft or a held,
		// rejected or flagged item is never a cloud candidate.
		$where  = array( "status = 'publish'", "moderation_status = 'approved'", 'file_path IS NOT NULL', "file_path != ''", 'privacy = %s' );
		$params = array( 'public' );

		foreach ( self::local_only_like_patterns() as $pattern ) {
			$where[]  = 'file_path NOT LIKE %s';
			$params[] = $pattern;
		}

		if ( $local_url_only ) {
			$where[]  = $invert ? 'file_url NOT LIKE %s' : 'file_url LIKE %s';
			$params[] = \WPMediaVerse\Services\StorageService::local_url_like();
		}

		return array( $where, $params );
	}

	/**
	 * LIKE patterns matching every local-only tree, one per declared prefix.
	 *
	 * Shared by the cloud-candidate predicate and query()'s
	 * `exclude_local_only`, so the list and the panel total cannot disagree
	 * about what a document path looks like.
	 *
	 * @since 2.5.1
	 *
	 * @return string[] e.g. array( 'wpmediaverse-documents/%' ).
	 */
	private static function local_only_like_patterns(): array {
		global $wpdb;

		return array_map(
			static function ( $prefix ) use ( $wpdb ) {
				return $wpdb->esc_like( $prefix . '/' ) . '%';
			},
			\WPMediaVerse\Services\LocalDriver::local_only_prefixes()
		);
	}

	/**
	 * How many rows `query_public_cloud_candidates()` would return, unlimited.
	 *
	 * The sibling that should have existed from the start. `CloudOps::count_candidates()`
	 * carried its own COUNT with the predicate copied out by hand, under a
	 * comment reading "Must match query_public_cloud_candidates( $limit, true )
	 * exactly" — which is a comment asking a human to keep two SQL strings in
	 * step, and the admin panel's progress bar is what breaks when they drift.
	 * It already had: the count kept a privacy filter the list did not, so the
	 * backlog never reached zero and the migrate button never went quiet.
	 *
	 * `$local_url_only` means the same thing here as there: rows whose public URL
	 * still points at the local uploads directory, i.e. the ones with work left.
	 * Its inverse (`false` for the total, then subtract) is deliberately NOT how
	 * the caller derives "already on cloud" — see the note in
	 * `CloudOps::count_candidates()` about the subtraction that double-counted
	 * private rows.
	 *
	 * @since 2.4.0
	 *
	 * @param bool $local_url_only Restrict to rows still pointing at local uploads.
	 * @param bool $invert         Count rows NOT pointing at local uploads instead.
	 * @return int
	 */
	public function count_public_cloud_candidates( bool $local_url_only = false, bool $invert = false ): int {
		global $wpdb;

		list( $where, $params ) = $this->public_cloud_candidate_where( $local_url_only, $invert );

		$sql = "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index WHERE " . implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) );
	}

	/**
	 * Run the REST feed query — ids for one page, plus the total.
	 *
	 * THE ONE METHOD HERE THAT TAKES SQL FRAGMENTS, and it is worth saying why
	 * rather than leaving it looking like a lapse. `MediaController` assembles
	 * `$where` / `$params` and then hands them to the **public filter**
	 * `mvs_feed_query_args`, documented since 1.1.0, which lets a site or Pro
	 * add its own predicates. Those fragments ARE the published contract;
	 * re-expressing the feed as named arguments would break every integration
	 * using it, which Production Rules 1 and 3 do not allow.
	 *
	 * So the fragments stay with the caller and the EXECUTION moves here: the
	 * table name, the stats join, the trending formula, the pagination and the
	 * prepare. That is the part Rule 7 is actually protecting — the controller
	 * no longer names `mvs_media_index`, and a change to how this table is read
	 * happens in one file.
	 *
	 * `$orderby` is matched against fixed branches, never interpolated. Every
	 * caller value is bound.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type string[] $where    WHERE fragments, already filtered.
	 *     @type array    $params   Bound parameters for those fragments.
	 *     @type string   $join     Extra JOIN fragments, or ''.
	 *     @type string   $orderby  date|trending|popular|created_at|title|views.
	 *     @type string   $order    asc|desc (created_at/title/views). Default desc.
	 *     @type int      $per_page Page size.
	 *     @type int      $offset   Page offset.
	 *     @type bool     $with_total Run the exact COUNT (default true). False
	 *                              fetches one row past the page instead and
	 *                              reports `has_more` (@since 2.8.0).
	 * }
	 * @return array{ids: int[], total: int, has_more: bool} Without the count,
	 *         `total` is the items up to this page plus one when more follow.
	 */
	public function feed_page( array $args ): array {
		global $wpdb;

		$where    = isset( $args['where'] ) && is_array( $args['where'] ) ? $args['where'] : array( '1=1' );
		$params   = isset( $args['params'] ) && is_array( $args['params'] ) ? $args['params'] : array();
		$join     = isset( $args['join'] ) ? (string) $args['join'] : '';
		$orderby  = isset( $args['orderby'] ) ? (string) $args['orderby'] : '';
		$order    = ( isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$offset   = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$where_sql = $where ? implode( ' AND ', $where ) : '1=1';
		$index     = $wpdb->prefix . 'mvs_media_index';
		$stats     = $wpdb->prefix . 'mvs_media_stats';

		$with_total = ! isset( $args['with_total'] ) || (bool) $args['with_total'];
		$fetch      = $with_total ? $per_page : $per_page + 1;
		$total      = 0;

		if ( $with_total ) {
			// The COUNT deliberately does NOT join stats — it does not need them,
			// and the join would change the row count if a media ever had more than
			// one stats row.
			$count_sql = "SELECT COUNT(*) FROM {$index} i{$join} WHERE {$where_sql}";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, ...$params ) : $count_sql );
		}

		// trending/popular recompute a score across the WHOLE filtered set on
		// every call (no index can back "score DESC") — expensive at 50k+ rows
		// and identical for every viewer hitting the same filter combination
		// within the cache window. Rank once, cache briefly, paginate by slicing.
		if ( 'trending' === $orderby || 'popular' === $orderby ) {
			return $this->feed_page_result( $this->ranked_feed_page( $orderby, $where_sql, $join, $params, $fetch, $offset ), $with_total, $total, $per_page, $offset );
		}

		$page_params   = $params;
		$page_params[] = $fetch;
		$page_params[] = $offset;

		if ( 'views' === $orderby ) {
			$data_sql = "SELECT i.media_id
				FROM {$index} i
				LEFT JOIN {$stats} s ON i.media_id = s.media_id{$join}
				WHERE {$where_sql}
				ORDER BY COALESCE(s.views, 0) {$order}, i.media_id {$order}
				LIMIT %d OFFSET %d";
		} elseif ( 'title' === $orderby ) {
			$data_sql = "SELECT i.media_id FROM {$index} i{$join} WHERE {$where_sql} ORDER BY i.title {$order}, i.media_id {$order} LIMIT %d OFFSET %d";
		} else {
			// date (the default) and created_at: newest first unless asc is asked for.
			$data_sql = "SELECT i.media_id FROM {$index} i{$join} WHERE {$where_sql} ORDER BY i.created_at {$order}, i.media_id {$order} LIMIT %d OFFSET %d";
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = (array) $wpdb->get_col( $wpdb->prepare( $data_sql, ...$page_params ) );

		return $this->feed_page_result( array_map( 'intval', $ids ), $with_total, $total, $per_page, $offset );
	}

	/**
	 * Shape feed_page()'s answer: with the count, the exact total; without it,
	 * the extra look-ahead row dropped and the total those rows prove.
	 *
	 * @param int[] $ids        Fetched ids (one past the page when counting is off).
	 * @param bool  $with_total Whether $total is an exact COUNT.
	 * @param int   $total      Exact count, or 0.
	 * @param int   $per_page   Page size.
	 * @param int   $offset     Page offset.
	 * @return array{ids: int[], total: int, has_more: bool}
	 */
	private function feed_page_result( array $ids, bool $with_total, int $total, int $per_page, int $offset ): array {
		if ( $with_total ) {
			return array(
				'ids'      => $ids,
				'total'    => $total,
				'has_more' => $offset + $per_page < $total,
			);
		}
		$has_more = count( $ids ) > $per_page;
		$ids      = array_slice( $ids, 0, $per_page );

		return array(
			'ids'      => $ids,
			'total'    => $offset + count( $ids ) + ( $has_more ? 1 : 0 ),
			'has_more' => $has_more,
		);
	}

	/**
	 * Paginate a trending/popular feed from a short-lived cached ranking.
	 *
	 * Caches the top `$cache_cap` ranked media IDs for this exact filter
	 * combination (keyed off the WHERE/JOIN/params that already fully identify
	 * the query) for 5 minutes, then serves pages by slicing the cached array —
	 * no SQL at all for cache hits within the window. A page that reaches past
	 * the cached window (deep pagination into "Trending") falls back to a
	 * direct, single-page query rather than growing the cache unbounded.
	 *
	 * ponytail: TTL-only invalidation, no cardinality cap beyond the per-key TTL.
	 * Fine for trending/popular (score, not correctness, and it settles within
	 * 5 minutes); would need a write-time bust if a "must reflect instantly"
	 * ranked sort is added later.
	 *
	 * @since 2.6.0
	 *
	 * @param string $orderby   'trending' or 'popular'.
	 * @param string $where_sql Already-built WHERE clause (identifies the filter).
	 * @param string $join      Extra JOIN fragment, or ''.
	 * @param array  $params    Bound parameters for $where_sql.
	 * @param int    $per_page  Page size.
	 * @param int    $offset    Page offset.
	 * @param string $alias     Index alias the WHERE fragments use: 'i' (REST feed) or 'm' (query()). @since 2.6.1
	 * @return int[] Media IDs for this page, in rank order.
	 */
	private function ranked_feed_page( string $orderby, string $where_sql, string $join, array $params, int $per_page, int $offset, string $alias = 'i' ): array {
		global $wpdb;

		$alias = 'm' === $alias ? 'm' : 'i';
		$index = $wpdb->prefix . 'mvs_media_index ' . $alias;
		$stats = $wpdb->prefix . 'mvs_media_stats';

		$score_expr = 'trending' === $orderby
			? "((COALESCE(s.reactions, 0) * 3 + COALESCE(s.comments, 0) * 5 + COALESCE(s.views, 0)) / POWER(GREATEST(TIMESTAMPDIFF(HOUR, {$alias}.created_at, UTC_TIMESTAMP()), 1), 1.5))"
			: 'COALESCE(s.views, 0)';

		$cache_cap    = 300;
		$cache_key    = 'ranked_feed_' . $orderby . '_' . md5( $alias . '|' . $where_sql . '|' . $join . '|' . wp_json_encode( $params ) );
		$cache_args   = $params;
		$cache_args[] = $cache_cap;

		$ranked_ids = \WPMediaVerse\Core\Plugin::container()->get( 'cache' )->remember(
			$cache_key,
			static function () use ( $wpdb, $index, $stats, $where_sql, $join, $score_expr, $cache_args, $alias ) {
				$sql = "SELECT {$alias}.media_id FROM {$index} LEFT JOIN {$stats} s ON {$alias}.media_id = s.media_id{$join} WHERE {$where_sql} ORDER BY {$score_expr} DESC LIMIT %d";
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$cache_args ) );
				return array_map( 'intval', $rows );
			},
			\WPMediaVerse\Services\CacheService::TTL_MEDIUM
		);

		if ( $offset + $per_page <= $cache_cap ) {
			return array_slice( $ranked_ids, $offset, $per_page );
		}

		// Deep page beyond the cached window: direct query for just this page.
		$page_params   = $params;
		$page_params[] = $per_page;
		$page_params[] = $offset;
		$sql           = "SELECT {$alias}.media_id FROM {$index} LEFT JOIN {$stats} s ON {$alias}.media_id = s.media_id{$join} WHERE {$where_sql} ORDER BY {$score_expr} DESC LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$page_params ) ) );
	}

	/**
	 * Query the most recent published media rows since a given datetime.
	 *
	 * Returns full mvs_media_index rows in created_at DESC order. Used by
	 * stories-bar templates and other "recent activity" surfaces.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $limit          Max rows to return. Default 20.
	 * @param string $since_datetime Optional ISO datetime ("Y-m-d H:i:s")
	 *                               cutoff. Default '' = no cutoff.
	 * @return array<int, array> Numerically-indexed list of media rows.
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function query_recent( int $limit = 20, string $since_datetime = '' ): array {
		_deprecated_function( __METHOD__, '2.6.2' );
		return $this->query(
			array(
				'status'  => 'publish',
				'since'   => $since_datetime,
				'limit'   => $limit,
				'offset'  => 0,
				'privacy' => 'any',
			)
		);
	}

	/**
	 * Get media IDs belonging to a gallery group, ordered by group_position.
	 *
	 * Sister method to `count_by_group()`. The gallery group is identified by
	 * the `media_group` meta value (a generated key shared across all items
	 * in one gallery upload; UploadService writes `group_position` with it).
	 * Group items are ordered by the `group_position` meta cast to UNSIGNED so
	 * positions sort numerically rather than lexically.
	 *
	 * @since 1.3.0
	 * @since 2.8.3 `$status` '' means any status; `$author_id` limits to one author.
	 *
	 * @param string $media_group Group key (from `media_group` meta).
	 * @param string $status      Status filter on mvs_media_index, '' for any. Default 'publish'.
	 * @param int    $author_id   Only this author's items; 0 for any. Default 0.
	 * @return array<int> Media IDs in group-position order.
	 */
	public function get_group_media_ids( string $media_group, string $status = 'publish', int $author_id = 0 ): array {
		global $wpdb;

		if ( '' === $media_group ) {
			return array();
		}

		$where = '';
		$args  = array( $media_group );
		if ( '' !== $status ) {
			$where .= ' AND mi.status = %s';
			$args[] = $status;
		}
		if ( $author_id > 0 ) {
			$where .= ' AND mi.post_author = %d';
			$args[] = $author_id;
		}

		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only placeholders.
				"SELECT mm1.media_id FROM {$wpdb->prefix}mvs_media_meta mm1
				INNER JOIN {$wpdb->prefix}mvs_media_meta mm2 ON mm1.media_id = mm2.media_id AND mm2.meta_key = 'group_position'
				INNER JOIN {$wpdb->prefix}mvs_media_index mi ON mm1.media_id = mi.media_id
				WHERE mm1.meta_key = 'media_group' AND mm1.meta_value = %s{$where}
				ORDER BY CAST(mm2.meta_value AS UNSIGNED) ASC",
				$args
			)
		);

		return array_map( 'absint', (array) $rows );
	}

	/**
	 * Every item of the post a media item belongs to: its gallery (`media_group`)
	 * members by the same author, in any status, or just the item itself.
	 *
	 * Deleting a post deletes all of it (owner rule, 2.8.3): a gallery is one
	 * post on the website grid and in the app, so deleting its cover alone left
	 * the other photos, and their activity, behind.
	 *
	 * @since 2.8.3
	 *
	 * @param int $media_id Any item of the post.
	 * @return int[] Media ids, the given one included.
	 */
	public function post_media_ids( int $media_id ): array {
		$group  = (string) $this->get( $media_id, 'media_group' );
		$author = (int) $this->get_author( $media_id );
		$ids    = $author > 0 ? $this->get_group_media_ids( $group, '', $author ) : array();
		return array_values( array_unique( array_merge( array( $media_id ), $ids ) ) );
	}

	/**
	 * Status and moderation limits for listing one author's media to a viewer.
	 *
	 * The ONE place, used by query_by_author(), count_visible_by_author() and the profile grids so a count can never
	 * exceed the tiles. PUBLISHED items are listed; an ordinary draft never is. The author and moderators also see
	 * published items that are pending, flagged or rejected, and uploads held for review (`with_held`: draft AND
	 * pending); everyone else sees only the approved ones. A caller that names a moderation status keeps it.
	 * Public so a template that builds its own query() args (the profile grid) asks this instead of repeating it.
	 *
	 * @since 2.7.1
	 *
	 * @param int    $user_id    Author.
	 * @param int    $viewer     Viewer (0 = visitor).
	 * @param string $status     Requested status (BuddyNext passes publish).
	 * @param string $moderation Requested moderation status, '' for the default.
	 * @return array{status:string, moderation_status:string, with_held:bool}
	 */
	public function author_listing_scope( int $user_id, int $viewer, string $status, string $moderation ): array {
		$sees_all = $viewer > 0 && ( $viewer === $user_id || user_can( $viewer, 'moderate_mvs_media' ) );

		/**
		 * Whether the author and moderators see the author's uploads held for review.
		 *
		 * A held upload is a draft awaiting approval; its author must see it, marked
		 * pending, instead of an empty tab. Return false to list published items only.
		 *
		 * @since 2.8.0
		 *
		 * @param bool $with_held Default true for the author and moderators.
		 * @param int  $user_id   Author.
		 * @param int  $viewer    Viewer.
		 */
		$with_held = $sees_all && 'publish' === $status && in_array( $moderation, array( '', 'pending' ), true )
			&& (bool) apply_filters( 'mvs_list_held_uploads', true, $user_id, $viewer );

		return array(
			'status'            => $status,
			'moderation_status' => '' !== $moderation ? $moderation : ( $sees_all ? '' : 'approved' ),
			'with_held'         => $with_held,
		);
	}

	/**
	 * Query media rows filtered by author, with optional status + moderation
	 * + pagination. Returns full mvs_media_index rows in created_at DESC order.
	 *
	 * Used by profile/feed templates, which would otherwise run direct $wpdb
	 * against the index table. Centralizes the "show me this user's published feed"
	 * query so per-template direct $wpdb calls go away.
	 *
	 * @since 1.3.0
	 *
	 * @param int   $user_id Author user ID.
	 * @param array $args    {
	 *     @type string $status            Status filter. Default 'publish'.
	 *                                     Pass '' to skip the filter.
	 *     @type string $moderation_status Moderation status filter. Default ''
	 *                                     (no filter). Pass 'approved' to
	 *                                     hide flagged/pending items.
	 *     @type int    $limit             Max rows. Default 20.
	 *     @type int    $offset            Pagination offset. Default 0.
	 *     @type array  $media_types       Which library. Default null, meaning
	 *                                     query()'s own default. Pass
	 *                                     MediaTypes::DOCUMENTS for a document
	 *                                     listing.
	 * }
	 * @return array<int, array> Numerically-indexed list of media rows.
	 */
	public function query_by_author( int $user_id, array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'status'                  => 'publish',
				'moderation_status'       => '',
				'limit'                   => 20,
				'offset'                  => 0,
				'orderby'                 => 'created_at',
				'order'                   => 'DESC',
				'viewer_id'               => null,  // null => get_current_user_id()
				'include_private'         => false, // owner/admin opt-in to see ALL
				// null => let query() apply its own default (MEDIA_LIBRARY).
				// It must be present: when absent, a caller asking for
				// documents is handed images instead - silently, because an
				// unknown key is dropped on the way to query(). Measured:
				// query_by_author( media_types => ['document'] ) returned one
				// row, of type image.
				'media_types'             => null,
				// One tile per gallery, as Explore lists them.
				'exclude_non_cover_group' => false,
			)
		);

		$viewer = null === $args['viewer_id']
			? get_current_user_id()
			: (int) $args['viewer_id'];

		// Privacy mode selection. 1.3.0 closed the private-leak case
		// with 'hide_private'; 1.6.0 tightens it to
		// the viewer-aware 'profile' mode because members/friends-level items
		// were still listed to viewers outside those audiences — including
		// logged-out visitors. Owner / admin /
		// explicit-opt-in callers still see everything; sites can restore the
		// old discoverability via the `mvs_profile_privacy_levels` filter.
		$privacy = $this->resolve_profile_privacy_mode( $user_id, $viewer, ! empty( $args['include_private'] ) );
		$scope   = $this->author_listing_scope( $user_id, $viewer, (string) $args['status'], (string) $args['moderation_status'] );

		$query_args = array(
			'author_id'               => $user_id,
			'status'                  => $scope['status'],
			'moderation_status'       => $scope['moderation_status'],
			'with_held'               => $scope['with_held'],
			'limit'                   => (int) $args['limit'],
			'offset'                  => (int) $args['offset'],
			'orderby'                 => (string) $args['orderby'],
			'order'                   => (string) $args['order'],
			'privacy'                 => $privacy,
			'viewer_id'               => $viewer,
			'exclude_non_cover_group' => ! empty( $args['exclude_non_cover_group'] ),
		);

		// Only when asked, so a caller that says nothing lists exactly what it
		// listed before. count_visible_by_author() forwards it on the same
		// terms - that is what keeps the two agreeing.
		if ( null !== $args['media_types'] ) {
			$query_args['media_types'] = (array) $args['media_types'];
		}

		return $this->query( $query_args );
	}

	/**
	 * Privacy mode for listing an author's media to the current (or given)
	 * viewer: 'any' for the owner or a moderator, the viewer-aware 'profile'
	 * gate for everyone else.
	 *
	 * Public so templates that build their own query() args (the Pro Flickr /
	 * Dribbble profiles, which also need exclude_non_cover_group) apply the
	 * same gate as query_by_author(). Without it query() defaults to 'any',
	 * and those profiles listed the author's private items to everyone.
	 *
	 * @since 2.4.2
	 *
	 * @param int      $author_id Listing author.
	 * @param int|null $viewer_id Viewer. Null = current user.
	 * @return string Privacy mode for query()/query_count().
	 */
	public function profile_privacy_mode( int $author_id, ?int $viewer_id = null ): string {
		return $this->resolve_profile_privacy_mode( $author_id, null === $viewer_id ? get_current_user_id() : (int) $viewer_id );
	}

	/**
	 * Pick the privacy mode for a single-author profile listing.
	 *
	 * Owner / admin / explicit opt-in see everything; everyone else gets the
	 * viewer-aware 'profile' gate. Shared by query_by_author() and
	 * count_visible_by_author() so listing and pagination count always agree.
	 *
	 * @param int  $author_id       Listing author.
	 * @param int  $viewer          Current viewer (0 = anonymous).
	 * @param bool $include_private Caller opt-in to bypass the gate.
	 * @return string Privacy mode for query()/query_count().
	 */
	private function resolve_profile_privacy_mode( int $author_id, int $viewer, bool $include_private = false ): string {
		$is_owner_self = ( $author_id === $viewer ) && $viewer > 0;
		$is_admin      = \WPMediaVerse\Services\PrivacyService::staff_sees( $viewer );

		if ( $is_owner_self || $include_private || $is_admin ) {
			return 'any';
		}

		// HAS THE AUTHOR BLOCKED THIS VIEWER?
		//
		// build_query_parts() drops authors on either side of a block with the
		// viewer, so listings cover both pairs. This check keeps the profile
		// grid and its count answering from one place for the pair where the
		// AUTHOR blocked the viewer (the direction can_view() also refuses).
		//
		// It lives in this method because it is the ONE place query_by_author()
		// and count_visible_by_author() both consult, so the grid and the "14
		// items" above it can never disagree - and the count is itself
		// information about content the viewer is barred from.
		//
		// PrivacyService::can_view() already refuses the item. That is the item;
		// this is the list that advertises it.
		if ( $viewer > 0 && $author_id > 0 ) {
			$mvs_container = \WPMediaVerse\Core\Plugin::container();
			// has() before get(): the container throws on an unregistered key,
			// and it never returns null - so a null check here would be dead.
			// Same shape as the item-level guard in PrivacyService.php:326.
			if ( $mvs_container->has( 'reports' )
				&& $mvs_container->get( 'reports' )->is_blocked( $author_id, $viewer ) ) {
				return 'none';
			}
		}

		return 'profile';
	}

	/**
	 * Count what a viewer is shown on an uploader's listing.
	 *
	 * "author" here is the MEMBER WHO UPLOADED, not a WP post author - the
	 * whole index is keyed on post_author for storage reasons, and the name
	 * follows the column. Renaming it is a public-surface change and belongs
	 * in its own pass.
	 *
	 * Mirrors query_by_author()'s privacy-mode selection so profile tabs
	 * count exactly the rows they list (a profile media tab running its own
	 * raw SQL would count and list members-only items for logged-out
	 * visitors).
	 *
	 * PRIVACY WAS THE ONLY THING IT MIRRORED. Every other filter the caller
	 * gave its list - moderation above all - was absent here, so the number
	 * above a grid counted rows the grid then dropped. Measured with two rows
	 * held for moderation: count 23, list 21. It reads $args now, applies the
	 * same defaults through the same parse as query_by_author(), and hands
	 * them to the same query_count(). Pass the list's args and the two agree
	 * by construction rather than by everyone remembering.
	 *
	 * @since 1.6.0
	 * @since 2.4.2 Accepts $args, mirroring query_by_author().
	 *
	 * @param int      $user_id   Uploader user ID.
	 * @param int|null $viewer_id Viewer user ID. Null = current user.
	 * @param array    $args      Same shape as query_by_author()'s $args; the
	 *                            filters that narrow WHICH rows are counted
	 *                            (status, moderation_status, media_types,
	 *                            include_private, exclude_non_cover_group) are honoured. Paging and
	 *                            ordering are meaningless for a count and are
	 *                            ignored.
	 * @return int
	 */
	public function count_visible_by_author( int $user_id, ?int $viewer_id = null, array $args = array() ): int {
		$viewer = null === $viewer_id ? get_current_user_id() : (int) $viewer_id;

		$args = wp_parse_args(
			$args,
			array(
				'status'                  => 'publish',
				'moderation_status'       => '',
				'media_types'             => null,
				'include_private'         => false,
				'exclude_non_cover_group' => false,
			)
		);

		$scope      = $this->author_listing_scope( $user_id, $viewer, (string) $args['status'], (string) $args['moderation_status'] );
		$count_args = array(
			'author_id'               => $user_id,
			'status'                  => $scope['status'],
			'moderation_status'       => $scope['moderation_status'],
			'with_held'               => $scope['with_held'],
			'privacy'                 => $this->resolve_profile_privacy_mode(
				$user_id,
				$viewer,
				! empty( $args['include_private'] )
			),
			'viewer_id'               => $viewer,
			'exclude_non_cover_group' => ! empty( $args['exclude_non_cover_group'] ),
		);

		// Only when asked. Omitted, query_count() applies its own default, so
		// a caller that says nothing keeps counting exactly what it counted
		// before this parameter existed.
		if ( null !== $args['media_types'] ) {
			$count_args['media_types'] = (array) $args['media_types'];
		}

		return $this->query_count( $count_args );
	}

	/**
	 * Highest number a global listing counts to exactly; above it the toolbar
	 * reads "1,000+ items" ({@see count_up_to()}).
	 *
	 * @since 2.8.0
	 */
	public const LISTING_COUNT_CAP = 1000;

	/**
	 * ORDER BY columns query() / query_count() will accept.
	 *
	 * This allowlist is the SQL-injection guard: `orderby` is interpolated
	 * into the statement (it cannot be a prepare placeholder), so any value
	 * outside this set is rejected and falls back to `created_at`.
	 *
	 * @var array<string>
	 */
	private const QUERY_ORDERBY_ALLOWED = array( 'created_at', 'media_id', 'title', 'reaction_count', 'views' );

	/**
	 * General media-index listing query — the single place feed/profile/explore
	 * listing SQL is built.
	 *
	 * Replaces hand-written $wpdb in `templates/explore.php` and the Pro feed /
	 * profile templates. Returns full `mvs_media_index` rows (same shape as
	 * `get_batch()`), numerically indexed in `orderby`/`order` sequence.
	 *
	 * @since 1.4.0
	 *
	 * @param array $args Filter set — see {@see normalize_query_args()} for keys
	 *                    and defaults.
	 * @return array<int, array> Media rows.
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$args  = $this->normalize_query_args( $args );
		$parts = $this->build_query_parts( $args );

		// Trending: the REST feed's ranked, cached path, so Explore and the app
		// rank the same way and a big site does not score every row per view.
		if ( 'trending' === $args['orderby'] ) {
			$ids  = $this->ranked_feed_page( 'trending', $parts['where'], $parts['join'], $parts['params'], max( 1, (int) $args['limit'] ), max( 0, (int) $args['offset'] ), 'm' );
			$rows = $this->get_batch( $ids );
			return array_values( array_filter( array_map( static fn( $id ) => $rows[ $id ] ?? null, $ids ) ) );
		}

		$orderby = in_array( $args['orderby'], self::QUERY_ORDERBY_ALLOWED, true ) ? $args['orderby'] : 'created_at';
		$order   = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';

		$params   = $parts['params'];
		$params[] = max( 1, (int) $args['limit'] );
		$params[] = max( 0, (int) $args['offset'] );

		// Views live in mvs_media_stats; mvs_media_index.view_count is not kept
		// up to date (0 on every row here), so a views sort must join the stats.
		// Falling back to created_at silently would make the Grid's
		// "Views" option sort by date.
		$sort_join = '';
		$sort_sql  = "m.{$orderby} {$order}";
		if ( 'views' === $orderby ) {
			$sort_join = " LEFT JOIN {$wpdb->prefix}mvs_media_stats mvs_sort_st ON mvs_sort_st.media_id = m.media_id";
			$sort_sql  = "COALESCE(mvs_sort_st.views, 0) {$order}";
		}

		// $parts['join']/['where'] and $orderby/$order are built from internal
		// allowlists + fixed fragments; all caller values flow through $params.
		// media_id breaks ties so equal titles / view counts never repeat or
		// skip an item between pages.
		$sql = "SELECT m.* FROM {$wpdb->prefix}mvs_media_index m {$parts['join']}{$sort_join} WHERE {$parts['where']} ORDER BY {$sort_sql}, m.media_id {$order} LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( $sql, ...$params ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Narrow a listing to one BuddyPress group's media.
	 *
	 * The group's members also see its 'group' items; everyone else keeps the
	 * listing's own privacy rule, and gets nothing from a private or hidden
	 * group (or without BuddyPress). Used by query() and the GET /media feed, so the
	 * group tab, its Load More and the app list a group the same way.
	 *
	 * @since 2.6.2
	 *
	 * @param string            $alias          Media index alias ('m', 'i').
	 * @param int               $group_id       Group ID; 0 returns the privacy clause unchanged.
	 * @param int               $viewer_id      Viewer (0 = visitor).
	 * @param string            $privacy_sql    The listing's privacy clause ('' for none).
	 * @param array<int,scalar> $privacy_params Its params.
	 * @return array{0:string,1:array<int,scalar>} Clause replacing the privacy clause, and its params.
	 */
	public function group_scope_clause( string $alias, int $group_id, int $viewer_id, string $privacy_sql = '', array $privacy_params = array() ): array {
		global $wpdb;

		if ( $group_id <= 0 ) {
			return array( $privacy_sql, array_values( $privacy_params ) );
		}

		$alias     = preg_replace( '/[^a-z_]/i', '', $alias );
		$is_member = $viewer_id > 0 && function_exists( 'groups_is_user_member' ) && groups_is_user_member( $viewer_id, $group_id );

		// A private or hidden group's media is for its members, as on the group's
		// own pages; anyone else learns nothing, not even which items it holds.
		$group = function_exists( 'groups_get_group' ) ? (array) groups_get_group( $group_id ) : array();
		if ( ! $is_member && ! user_can( $viewer_id, 'bp_moderate' ) && ( empty( $group['id'] ) || 'public' !== ( $group['status'] ?? '' ) ) ) {
			return array( '1 = 0', array() );
		}

		if ( '' !== $privacy_sql && $is_member ) {
			$privacy_sql = "( {$privacy_sql} OR {$alias}.privacy = 'group' )";
		}

		$sql = "{$alias}.media_id IN ( SELECT media_id FROM {$wpdb->prefix}mvs_media_meta WHERE meta_key = 'group_id' AND meta_value = %s )";

		return array(
			'' !== $privacy_sql ? "{$sql} AND {$privacy_sql}" : $sql,
			array_merge( array( (string) $group_id ), array_values( $privacy_params ) ),
		);
	}

	/**
	 * Row count for the same filter set as {@see query()}.
	 *
	 * Uses COUNT(DISTINCT m.media_id) when a taxonomy join is present (a media
	 * can match multiple term rows) and COUNT(*) otherwise.
	 *
	 * @since 1.4.0
	 *
	 * @param array $args Same args as query().
	 * @return int Matching media count.
	 */
	public function query_count( array $args = array() ): int {
		global $wpdb;

		$args  = $this->normalize_query_args( $args );
		$parts = $this->build_query_parts( $args );

		$count_expr = $parts['distinct'] ? 'COUNT(DISTINCT m.media_id)' : 'COUNT(*)';

		$sql = "SELECT {$count_expr} FROM {$wpdb->prefix}mvs_media_index m {$parts['join']} WHERE {$parts['where']}";

		if ( ! empty( $parts['params'] ) ) {
			$sql = $wpdb->prepare( $sql, ...$parts['params'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * One page of a listing and whether another page follows, without counting
	 * the whole listing.
	 *
	 * Fetches limit + 1 rows and uses the extra row as the "more" signal, so a
	 * Load More grid costs the same on a 100-item site and a 100,000-item one.
	 * A whole-library COUNT(*) is linear in the library and was the most
	 * expensive query on the global grids.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string, mixed> $args Same args as query().
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool}
	 */
	public function query_page( array $args ): array {
		$limit = max( 1, (int) ( $args['limit'] ?? 20 ) );
		$rows  = $this->query( array_merge( $args, array( 'limit' => $limit + 1 ) ) );

		return array(
			'items'    => array_slice( $rows, 0, $limit ),
			'has_more' => count( $rows ) > $limit,
		);
	}

	/**
	 * Everything a listing template needs for one page: the rows, whether a
	 * Load More follows, and the number its toolbar shows.
	 *
	 * One member's listing (`author_id` set) keeps its exact count, indexed by
	 * author. Any wider listing looks one row ahead and counts up to
	 * LISTING_COUNT_CAP, so its cost does not grow with the library.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string, mixed> $args Same args as query().
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool, total: int, capped: bool}
	 */
	public function listing_page( array $args ): array {
		if ( ! empty( $args['author_id'] ) ) {
			$total = $this->query_count( $args );

			return array(
				'items'    => $total > 0 ? $this->query( $args ) : array(),
				'has_more' => (int) ( $args['offset'] ?? 0 ) + max( 1, (int) ( $args['limit'] ?? 20 ) ) < $total,
				'total'    => $total,
				'capped'   => false,
			);
		}

		return $this->query_page( $args ) + array(
			'total'  => $this->count_up_to( $args ),
			'capped' => true,
		);
	}

	/**
	 * The number a global listing's toolbar shows: exact up to $cap, and $cap + 1
	 * for anything larger ("1,000+ items").
	 *
	 * Counts over a LIMITed subquery, so the cost stops at $cap + 1 rows however
	 * big the library grows. One member's listing keeps its exact query_count().
	 *
	 * @since 2.8.0
	 *
	 * @param array<string, mixed> $args Same args as query().
	 * @param int                  $cap  Highest exact number.
	 * @return int Count, at most $cap + 1.
	 */
	public function count_up_to( array $args, int $cap = self::LISTING_COUNT_CAP ): int {
		global $wpdb;

		$args  = $this->normalize_query_args( $args );
		$parts = $this->build_query_parts( $args );

		$select = $parts['distinct'] ? 'DISTINCT m.media_id' : 'm.media_id';
		$sql    = "SELECT COUNT(*) FROM ( SELECT {$select} FROM {$wpdb->prefix}mvs_media_index m {$parts['join']} WHERE {$parts['where']} LIMIT %d ) mvs_capped";
		$params = array_merge( $parts['params'], array( max( 0, $cap ) + 1 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) );
	}

	private function normalize_query_args( array $args ): array {
		return wp_parse_args(
			$args,
			array(
				'status'                   => 'publish',
				'moderation_status'        => '',
				'author_id'                => 0,
				// 'explore' only: keep the viewer's own non-public items (a gallery's own members), as an author scope does.
				'explore_own'              => false,
				'search'                   => '',
				'tag_tt_id'                => 0,
				'category_tt_id'           => 0,
				'privacy'                  => 'any',
				'viewer_id'                => 0,
				'exclude_non_cover_group'  => false,
				// A BuddyPress group's media; its members also see 'group' items.
				'group_id'                 => 0,
				'exclude_empty_media_type' => false,
				'media_types'              => MediaTypes::MEDIA_LIBRARY,
				// ── Maintenance-walk args (2.4.0) ─────────────────────────────
				//
				// Added so the CLI and the storage services stop hand-writing
				// `SELECT ... FROM mvs_media_index WHERE ...` (architecture
				// invariant 6 / Rule 7). Eleven of those call sites were the same
				// query with different columns: "walk the table in media_id order,
				// optionally narrowed by type, status, privacy or whether the row
				// has a file at all". Expressed here once, they become arguments
				// rather than SQL, and every one of them inherits the type
				// predicate, the privacy handling and the prepare discipline this
				// builder already gets right.
				//
				// `id_after` is a KEYSET cursor, not an offset. A batch walk that
				// pages with OFFSET re-scans everything it has already read and,
				// worse, skips rows whenever the set shifts underneath it — which
				// it does, because these commands are usually writing to the rows
				// they are walking.
				'id_after'                 => 0,
				'media_ids'                => array(),
				'status_in'                => array(),
				// With status 'publish': also list uploads held for review
				// (draft AND pending), never an ordinary composer draft. Set by
				// author_listing_scope() for the author and moderators.
				'with_held'                => false,
				// The NEGATION, and it exists rather than being expressed as a
				// positive list on purpose. `relocalize-private` wants "every
				// privacy level except public"; spelled positively that list has
				// to track the privacy vocabulary forever, and the first value it
				// fell behind on would be silently skipped rather than reported.
				// `dm` is already such a value — deliberately absent from
				// PRIVACY_ORDER because it is a messaging scope, not a position
				// on the scale — so a positive list built from that constant
				// would strand exactly the media nobody is watching.
				'privacy_not_in'           => array(),
				// EXACT mime match, ANDed with `mime_like_in` rather than
				// replacing it. `optimize-bulk` narrows within images: the LIKE
				// establishes "an image", the IN narrows to the mimes the
				// operator named. Folding them into one arg would turn an AND
				// into an OR, and `--mime=video/mp4` would start optimising
				// videos through the image pipeline instead of correctly
				// matching nothing.
				'file_types_in'            => array(),
				// null = do not care. TRUE = the row has a stored file, which is
				// what every storage command means by "a row worth looking at";
				// FALSE is accepted for symmetry and finds index rows whose file
				// went missing.
				'has_file'                 => null,
				// TRUE drops rows whose file sits in a local-only tree
				// (`mvs_local_only_path_prefixes`, e.g. Pro documents) — rows
				// no storage-driver operation may act on. The cloud panel
				// counts with it so its tiles add up to its total.
				'exclude_local_only'       => false,
				'authors_in'               => array(),
				// Authors to leave out (a host's hidden members). Filtered in SQL, so the list, query_count() and
				// count_up_to() agree and paging stays exact. Empty adds no clause.
				'authors_not_in'           => array(),
				// TRUE: a search also finds items carrying the tag of that name (whole phrase, as the tag chips).
				'search_tags'              => false,
				'privacy_in'               => array(),
				'mime_like_in'             => array(),
				'tax_terms'                => array(),
				'since'                    => '',
				'until'                    => '',
				'orderby'                  => 'created_at',
				'order'                    => 'DESC',
				'limit'                    => 20,
				'offset'                   => 0,
			)
		);
	}

	/**
	 * Build an OR-set predicate for one column: `(col op %x OR col op %x …)`.
	 *
	 * @since 2.4.0
	 *
	 * @param string $column      Qualified column.
	 * @param string $placeholder '%d' or '%s'.
	 * @param mixed  $values      Values; non-arrays and empties yield no clause.
	 * @param string $operator    Comparison operator, '=' or 'LIKE'.
	 * @return array{0:string,1:array} Fragment (empty when nothing to add) and params.
	 */
	private function or_set( string $column, string $placeholder, $values, string $operator = '=' ): array {
		$values = array_values(
			array_filter(
				(array) $values,
				static function ( $v ) {
					return '' !== $v && null !== $v;
				}
			)
		);

		if ( empty( $values ) ) {
			return array( '', array() );
		}

		$operator = 'LIKE' === strtoupper( $operator ) ? 'LIKE' : '=';
		$ors      = array_fill( 0, count( $values ), "{$column} {$operator} {$placeholder}" );

		if ( '%d' === $placeholder ) {
			$values = array_map( 'intval', $values );
		}

		return array( '(' . implode( ' OR ', $ors ) . ')', $values );
	}

	/**
	 * The status and moderation clauses of build_query_parts().
	 *
	 * `with_held` widens a publish listing to uploads held for review (draft AND pending), for their author and
	 * moderators (see author_listing_scope()).
	 *
	 * @param array<string,mixed> $args      Normalised query args.
	 * @param bool                $status_in Whether `status_in` is set; it replaces `status`.
	 * @return array{0:string[],1:array<int,mixed>} WHERE fragments and bound params.
	 */
	private function lifecycle_where( array $args, bool $status_in ): array {
		$where  = array();
		$params = array();
		if ( ! $status_in && 'publish' === (string) $args['status'] && ! empty( $args['with_held'] ) ) {
			$where[] = "( m.status = 'publish' OR ( m.status = 'draft' AND m.moderation_status = 'pending' ) )";
		} elseif ( ! $status_in && '' !== (string) $args['status'] ) {
			$where[]  = 'm.status = %s';
			$params[] = (string) $args['status'];
		}
		if ( '' !== (string) $args['moderation_status'] ) {
			$where[]  = 'm.moderation_status = %s';
			$params[] = (string) $args['moderation_status'];
		}
		return array( $where, $params );
	}

	/**
	 * The maintenance-walk predicates of build_query_parts(): id cursor, id list, status set, has-file and
	 * local-only exclusion, in that order.
	 *
	 * @since 2.8.2 Split out of build_query_parts().
	 *
	 * @param array<string, mixed> $args          Normalised query args.
	 * @param string[]             $mvs_status_in Status set that replaces `status` (empty = none).
	 * @return array{0: string[], 1: array<int, int|string>} WHERE fragments and their params.
	 */
	private function walk_predicates( array $args, array $mvs_status_in ): array {
		$where  = array();
		$params = array();

		if ( (int) $args['id_after'] > 0 ) {
			$where[]  = 'm.media_id > %d';
			$params[] = (int) $args['id_after'];
		}

		$mvs_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $args['media_ids'] ) ) ) );
		if ( $mvs_ids ) {
			$where[] = 'm.media_id IN (' . implode( ',', array_fill( 0, count( $mvs_ids ), '%d' ) ) . ')';
			$params  = array_merge( $params, $mvs_ids );
		}

		list( $or_where, $or_params ) = $this->or_set( 'm.status', '%s', $mvs_status_in );
		if ( '' !== $or_where ) {
			$where[] = $or_where;
			$params  = array_merge( $params, $or_params );
		}

		if ( null !== $args['has_file'] ) {
			// Both halves are needed and neither is redundant: the column is
			// nullable AND legacy rows carry the empty string. Testing only NULL
			// hands a caller rows with no file to act on, which for the storage
			// commands means a migrate loop that reports work it did not do.
			$where[] = $args['has_file']
				? "( m.file_path IS NOT NULL AND m.file_path != '' )"
				: "( m.file_path IS NULL OR m.file_path = '' )";
		}

		if ( ! empty( $args['exclude_local_only'] ) ) {
			foreach ( self::local_only_like_patterns() as $pattern ) {
				$where[]  = 'm.file_path NOT LIKE %s';
				$params[] = $pattern;
			}
		}

		return array( $where, $params );
	}

	/**
	 * Assemble the JOIN + WHERE + bound params for query()/query_count().
	 *
	 * Pure: builds strings and a params array, runs no query. Every
	 * caller-supplied value becomes a prepare placeholder; only fixed SQL
	 * fragments and the privacy literals are interpolated.
	 *
	 * @param array $args Normalized args.
	 * @return array{join:string,where:string,params:array,distinct:bool}
	 */
	private function build_query_parts( array $args ): array {
		global $wpdb;

		$join        = '';
		$join_params = array();
		$distinct    = false;

		// `status_in` REPLACES `status` rather than joining it. `status` defaults
		// to 'publish', so ANDing the two would turn a request for
		// publish-or-draft into publish-only — the maintenance commands would
		// silently skip every draft and report success having walked half the
		// table. Asserted by MediaQueryWalkArgsTest.
		$mvs_status_in = array_values( array_filter( array_map( 'strval', (array) $args['status_in'] ) ) );

		list( $where, $params ) = $this->lifecycle_where( $args, (bool) $mvs_status_in );

		if ( (int) $args['author_id'] > 0 ) {
			$where[]  = 'm.post_author = %d';
			$params[] = (int) $args['author_id'];
		}

		$search = trim( (string) $args['search'] );
		$tag    = '' !== $search && ! empty( $args['search_tags'] ) ? get_term_by( 'slug', sanitize_title( $search ), 'mvs_tag' ) : false;
		if ( $tag instanceof \WP_Term ) {
			// Words or the tag. A JOIN on the UNION keeps the FULLTEXT index and the term_taxonomy_id index; an OR of
			// the two in the WHERE loses the FULLTEXT index and runs MATCH on every row. The UNION counts each item once.
			list( $hit_sql, $hit_params ) = $this->search_clause( $search, 's' );
			$join                        .= " INNER JOIN ( SELECT s.media_id FROM {$wpdb->prefix}mvs_media_index s WHERE {$hit_sql}"
				. " UNION SELECT trs.object_id FROM {$wpdb->term_relationships} trs WHERE trs.term_taxonomy_id = %d ) mvs_hits ON mvs_hits.media_id = m.media_id";
			$join_params                  = array_merge( $join_params, $hit_params, array( (int) $tag->term_taxonomy_id ) );
		} elseif ( '' !== $search ) {
			// The same search rule as the REST feed, so Load More continues page 1.
			list( $search_sql, $search_params ) = $this->search_clause( $search, 'm' );
			$where[]                            = $search_sql;
			$params                             = array_merge( $params, $search_params );
		}

		if ( (int) $args['tag_tt_id'] > 0 ) {
			$join    .= " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = m.media_id";
			$where[]  = 'tr.term_taxonomy_id = %d';
			$params[] = (int) $args['tag_tt_id'];
			$distinct = true;
		}

		if ( (int) $args['category_tt_id'] > 0 ) {
			$join    .= " INNER JOIN {$wpdb->term_relationships} trc ON trc.object_id = m.media_id";
			$where[]  = 'trc.term_taxonomy_id = %d';
			$params[] = (int) $args['category_tt_id'];
			$distinct = true;
		}

		// ── Multi-value (OR-within-key) filters ───────────────────────────────
		//
		// Smart collections group rule values by key and combine SAME-key values
		// with OR, different keys with AND. A flat AND made same-key rules
		// mutually exclusive — two media_type rules became `file_type LIKE
		// '%image%' AND file_type LIKE '%video%'`, which no single file can
		// satisfy, so the collection resolved to zero and rendered the broken
		// placeholder cover. These args carry that semantic, so the
		// collection service no longer needs SQL of its own to express it.
		list( $or_where, $or_params ) = $this->or_set( 'm.post_author', '%d', $args['authors_in'] );
		if ( '' !== $or_where ) {
			$where[] = $or_where;
			$params  = array_merge( $params, $or_params );
		}

		$mvs_not_authors = array_values( array_unique( array_filter( array_map( 'intval', (array) $args['authors_not_in'] ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( $mvs_not_authors ) {
			// A row filter on what the driving index finds; post_author's own key cannot serve an exclusion.
			$where[] = 'm.post_author NOT IN (' . implode( ', ', array_fill( 0, count( $mvs_not_authors ), '%d' ) ) . ')';
			$params  = array_merge( $params, $mvs_not_authors );
		}

		// ── Maintenance-walk predicates ───────────────────────────────────────
		list( $walk_where, $walk_params ) = $this->walk_predicates( $args, $mvs_status_in );
		$where                            = array_merge( $where, $walk_where );
		$params                           = array_merge( $params, $walk_params );

		$mvs_privacy_not = array_values( array_filter( array_map( 'strval', (array) $args['privacy_not_in'] ) ) );
		if ( $mvs_privacy_not ) {
			$where[] = 'm.privacy NOT IN (' . implode( ', ', array_fill( 0, count( $mvs_privacy_not ), '%s' ) ) . ')';
			$params  = array_merge( $params, $mvs_privacy_not );
		}

		list( $or_where, $or_params ) = $this->or_set( 'm.privacy', '%s', $args['privacy_in'] );
		if ( '' !== $or_where ) {
			$where[] = $or_where;
			$params  = array_merge( $params, $or_params );
		}

		list( $or_where, $or_params ) = $this->or_set( 'm.file_type', '%s', $args['mime_like_in'], 'LIKE' );
		if ( '' !== $or_where ) {
			$where[] = $or_where;
			$params  = array_merge( $params, $or_params );
		}

		list( $or_where, $or_params ) = $this->or_set( 'm.file_type', '%s', $args['file_types_in'] );
		if ( '' !== $or_where ) {
			$where[] = $or_where;
			$params  = array_merge( $params, $or_params );
		}

		// Taxonomy sets: TERM IDs within one taxonomy, OR'd. Each taxonomy gets its
		// own aliased pair of joins so different taxonomies AND together.
		//
		// This joins term_taxonomy and matches `tt.term_id`, NOT
		// `tr.term_taxonomy_id`. The two are different columns and are only equal
		// by coincidence on simple installs — comparing a term_id against a
		// term_taxonomy_id silently returns the wrong rows. The `tt.taxonomy`
		// constraint matters for the same reason: without it a tag and a category
		// that happen to share a term_id cross-match.
		$tax_idx = 0;
		foreach ( (array) $args['tax_terms'] as $set ) {
			$taxonomy = isset( $set['taxonomy'] ) ? (string) $set['taxonomy'] : '';
			$term_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $set['term_ids'] ?? array() ) ) ) ) );

			if ( '' === $taxonomy || empty( $term_ids ) ) {
				continue;
			}

			$tr_alias = 'trx' . $tax_idx;
			$tt_alias = 'ttx' . $tax_idx;
			$ph       = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );

			$join .= " INNER JOIN {$wpdb->term_relationships} AS {$tr_alias} ON {$tr_alias}.object_id = m.media_id";
			$join .= " INNER JOIN {$wpdb->term_taxonomy} AS {$tt_alias} ON {$tt_alias}.term_taxonomy_id = {$tr_alias}.term_taxonomy_id AND {$tt_alias}.taxonomy = %s AND {$tt_alias}.term_id IN ({$ph})";

			// Join params precede WHERE params in the final SQL, so they are held
			// separately and merged join-first below.
			$join_params[] = $taxonomy;
			$join_params   = array_merge( $join_params, $term_ids );

			$distinct = true;
			++$tax_idx;
		}

		if ( '' !== (string) $args['until'] ) {
			$where[]  = 'm.created_at <= %s';
			$params[] = (string) $args['until'];
		}

		list( $privacy_where, $privacy_params ) = $this->build_privacy_where( (string) $args['privacy'], (int) $args['viewer_id'], ! empty( $args['explore_own'] ) ? (int) $args['viewer_id'] : (int) $args['author_id'] );
		list( $privacy_where, $privacy_params ) = $this->group_scope_clause( 'm', (int) $args['group_id'], (int) $args['viewer_id'], $privacy_where, $privacy_params );
		if ( '' !== $privacy_where ) {
			$where[] = $privacy_where;
			$params  = array_merge( $params, $privacy_params );
		}

		// Blocked members are excluded from every multi-author listing, here
		// rather than in each caller, so Explore page 1 (rendered here) and the
		// REST pages after it give the same answer.
		//
		// query() and query_count() both build from these parts, so the list and
		// the count can never disagree - which is the other half of that problem.
		//
		// A visitor (viewer 0) is asked for too, since a hidden member is hidden from everyone. Not for 'any':
		// that is no viewer's list but a job, a command or an admin screen, which must see every item. Single
		// author listings DO reach this clause and depend on it: it is what
		// empties the profile of an author the viewer themselves blocked, list
		// and count alike (ProfileBlockListingTest). Since 2.6.0 it also drops
		// authors who blocked the viewer, so Explore and feeds hide both ways.
		$mvs_viewer = (int) $args['viewer_id'];
		if ( $mvs_viewer > 0 || 'any' !== (string) $args['privacy'] ) {
			list( $hidden_sql, $hidden_params ) = $this->hidden_authors_clause( 'm', $mvs_viewer );
			if ( '' !== $hidden_sql ) {
				$where[] = $hidden_sql;
				$params  = array_merge( $params, $hidden_params );
			}
		}

		if ( '' !== (string) $args['since'] ) {
			$where[]  = 'm.created_at >= %s';
			$params[] = (string) $args['since'];
		}

		if ( ! empty( $args['exclude_non_cover_group'] ) ) {
			list( $gallery_sql, $gallery_params ) = $this->listing_gallery_clause( $args );
			$where[]                              = $gallery_sql;
			$params                               = array_merge( $params, $gallery_params );
		}

		// Every listing this repository serves — explore, the BuddyPress profile
		// and group tabs, the Pro layout feeds — states the library it is for.
		// This is the one place that has to be right: query(), query_count() and
		// query_by_author() all funnel through here, and only ONE caller
		// (explore.php) ever passed the old exclude_empty_media_type flag, so
		// every other listing ran with no type predicate at all.
		//
		// That flag was `m.media_type != ''`, an exclusion written to drop the
		// privacy-only stub rows from album creation. It is superseded
		// twice over: those stubs no longer exist (albums do not write to
		// the index and Migrator v26 removed the rows), and an exclusion passes
		// every type added later — including documents — straight through.
		//
		// The arg is still accepted and still does what its name says, because it
		// is public API on the repository interface (Production Rule 2). It is now
		// simply redundant: a positive list already excludes the empty string.
		// EXPLICIT null = no type predicate at all. Reserved for whole-table
		// maintenance walks and deliberately not the same thing as an empty
		// array, which still means "match nothing".
		//
		// This is not a reopening of the fail-open hole the comment above
		// describes. That hole was an OMISSION — listings that passed no types
		// and silently matched everything, so documents surfaced in photo grids.
		// This has to be asked for by name, and the reason it exists is
		// `wp mvs reindex`, whose entire job is to find rows that are wrong. A
		// row whose `media_type` is corrupt or empty is precisely what it must
		// see, and a positive IN-list is exactly what would hide it. An
		// integrity command that skips the broken rows reports a clean table.
		$mvs_types = $args['media_types'];

		if ( null !== $mvs_types ) {
			if ( ! is_array( $mvs_types ) ) {
				$mvs_types = MediaTypes::MEDIA_LIBRARY;
			}

			list( $mvs_type_sql, $mvs_type_params ) = MediaTypes::in_clause( $mvs_types, 'm.media_type' );
			$where[]                                = $mvs_type_sql;
			$params                                 = array_merge( $params, $mvs_type_params );
		}

		// No `1 = 1` fallback below this point: the type clause above is
		// unconditional, so $where can no longer be empty. in_clause() also
		// guarantees a real predicate — an empty type set yields `1 = 0`, which
		// matches nothing rather than everything.
		// Join placeholders appear BEFORE where placeholders in the assembled SQL,
		// so their params must lead. Getting this backwards misaligns every value
		// after the first join param — the same class of bug the collection
		// service's own comment records from when it built this by hand.
		return array(
			'join'     => $join,
			'where'    => implode( ' AND ', $where ),
			'params'   => array_merge( $join_params, $params ),
			'distinct' => $distinct,
		);
	}

	/**
	 * The single source of truth for the media-index privacy WHERE fragment.
	 *
	 * Centralized here (rather than copy-pasted across explore and Pro feed
	 * templates) so a privacy-policy change happens in exactly one place. Lives in the
	 * Repository (never up-calls PrivacyService — that would invert the layer
	 * order).
	 *
	 * @param string $mode      'any' (no filter), 'public' (anon), 'visible'
	 *                          (logged-in non-moderator: public + members + own),
	 *                          or 'profile' (single-author listing, per-viewer levels).
	 * @param int    $viewer_id Current viewer, used by 'visible' and 'profile'.
	 * @param int    $author_id Listing author, used only by 'profile' (friendship check).
	 * @return array{0:string,1:array} [ where-fragment, params ].
	 */
	private function build_privacy_where( string $mode, int $viewer_id, int $author_id = 0 ): array {
		switch ( $mode ) {
			case 'public':
				return array( "m.privacy = 'public'", array() );
			case 'explore':
				// The explore/feed-layout rule, which is NOT the same as 'visible':
				// it grants moderators everything except chat files, so the Pro
				// layouts get this mode rather than being quietly remapped onto
				// 'visible' and narrowing what a moderator sees.
				return $this->explore_privacy_clause( 'm', $viewer_id, $author_id );
			case 'visible':
				// A signed-in member's list: the one member rule (public, members,
				// own, followers, friends; never chat files). A visitor gets public.
				return $viewer_id > 0 ? $this->member_privacy_clause( 'm', $viewer_id ) : array( "m.privacy = 'public'", array() );
			case 'profile':
				// Single-author (profile) listing — per-viewer privacy levels.
				// Members- and friends-level items must NOT be listed for
				// viewers outside those audiences (otherwise members-only media
				// renders for logged-out visitors).
				// `group` / `custom` need per-item membership checks, so they
				// stay owner-only in listings. Owner/admin callers get 'any'
				// upstream (query_by_author), so this branch is non-owner only.
				$levels = array( 'public' );
				if ( $viewer_id > 0 ) {
					$levels[] = 'members';
					$levels[] = 'loggedin';
					if (
						$author_id > 0
						&& \WPMediaVerse\Services\PrivacyService::are_friends( $author_id, $viewer_id )
					) {
						$levels[] = 'friends';
					}
					// A follower sees the owner's followers-only items in the
					// profile listing, as a friend sees friends-only ones.
					if (
						$author_id > 0
						&& \WPMediaVerse\Core\Plugin::container()->get( 'follows' )->is_following( $viewer_id, $author_id )
					) {
						$levels[] = 'followers';
					}
				}

				/**
				 * Filters the privacy levels a viewer may see in a single-author
				 * profile listing.
				 *
				 * Restore the legacy "everything except private" discoverability:
				 * add_filter( 'mvs_profile_privacy_levels', function () {
				 *     return array( 'public', 'members', 'loggedin', 'friends', 'group', 'custom' );
				 * } );
				 *
				 * @since 1.6.0
				 *
				 * @param string[] $levels    Allowed privacy slugs.
				 * @param int      $author_id Profile owner user ID.
				 * @param int      $viewer_id Current viewer user ID (0 = anonymous).
				 */
				$levels = (array) apply_filters( 'mvs_profile_privacy_levels', $levels, $author_id, $viewer_id );

				$placeholders = implode( ',', array_fill( 0, count( $levels ), '%s' ) );
				if ( $viewer_id > 0 ) {
					return array(
						"(m.privacy IN ({$placeholders}) OR ( m.post_author = %d AND m.privacy != 'dm' ))",
						array_merge( array_values( $levels ), array( $viewer_id ) ),
					);
				}
				return array( "m.privacy IN ({$placeholders})", array_values( $levels ) );
			case 'hide_private':
				// DEPRECATED since 1.6.0 — superseded by 'profile' (this mode
				// listed members/friends items to any visitor). Kept because mode strings reach the public
				// query()/query_count() args surface (Production Rule #2).
				return array(
					"((m.privacy != 'private' OR m.post_author = %d) AND m.privacy != 'dm')",
					array( $viewer_id ),
				);
			case 'none':
				// Yields nothing, for a viewer who must not see this author's
				// listing at all. Distinct from every other mode here: the rest
				// narrow WHICH rows are visible, this one answers "none of
				// them" without the caller having to skip the query and keep a
				// separate count in step.
				return array( '1 = 0', array() );
			case 'any':
			default:
				// 'any' applies no audience filter (owner-self profile, admin /
				// moderation grids), but conversation-scoped 'dm' attachments are
				// never library media and must stay out of every listing.
				return array( "m.privacy != 'dm'", array() );
		}
	}

	/**
	 * Resolve the privacy mode for a SITE-WIDE explore listing, matching the
	 * canonical gate in MediaController::get_items (the REST /media endpoint):
	 * anonymous → public only; logged-in non-moderator → public + members +
	 * own; moderator → everything. Callers pass the result as the `privacy`
	 * arg to query()/query_count() (plus `moderation_status => 'approved'`),
	 * so server-rendered explore surfaces show exactly what the REST feed and
	 * its Load More return — no SSR-vs-REST divergence that leaks private or
	 * unmoderated media (audit 2026-06-04).
	 *
	 * @since 1.6.0
	 *
	 * @param int $viewer_id Current viewer (0 = anonymous).
	 * @return string 'public' | 'visible' | 'any'
	 *
	 * @deprecated 2.6.2 Pass `'privacy' => 'explore'` with the viewer id. Removal planned for 4.0.0.
	 */
	public function resolve_explore_privacy_mode( int $viewer_id ): string {
		_deprecated_function( __METHOD__, '2.6.2', "query( array( 'privacy' => 'explore' ) )" );
		if ( ! $viewer_id ) {
			return 'public';
		}
		if ( \WPMediaVerse\Services\PrivacyService::staff_sees( $viewer_id ) ) {
			return 'any';
		}
		return 'visible';
	}

	/**
	 * Chat files no message uses, uploaded before a cut-off.
	 *
	 * A file attached in a chat uploads at once; when the member removes it or
	 * closes the tab before sending, no message ever points at it.
	 *
	 * @since 2.6.2
	 *
	 * @param string $before UTC datetime; only older uploads are returned.
	 * @param int    $limit  Batch size.
	 * @return int[] Media ids.
	 */
	public function unsent_chat_media_ids( string $before, int $limit = 100 ): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT mi.media_id FROM {$this->index_table()} mi
					 WHERE mi.privacy = 'dm' AND mi.created_at < %s
					 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}mvs_messages m WHERE m.media_id = mi.media_id )
					 ORDER BY mi.media_id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$before,
					max( 1, $limit )
				)
			)
		);
	}

	/**
	 * Author, status and moderation status for many media rows, in one query.
	 *
	 * For callers that decide access for a whole page (PrivacyService::safety_refuses()
	 * takes these values) without reading each row.
	 *
	 * @since 2.6.2
	 *
	 * @param int[] $media_ids Media ids.
	 * @return array<int, array{author_id:int, status:string, moderation_status:string}>
	 */
	public function status_columns_many( array $media_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id, post_author, status, moderation_status FROM {$this->index_table()} WHERE media_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$ids
			)
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->media_id ] = array(
				'author_id'         => (int) $row->post_author,
				'status'            => (string) $row->status,
				'moderation_status' => (string) $row->moderation_status,
			);
		}
		return $out;
	}

	/**
	 * One page of the admin All-Media list, its total, and the status tab counts.
	 *
	 * Its own method because `query()` cannot express this screen, and forcing it
	 * to would bend a member-facing listing into an admin one:
	 *
	 * - `query()`'s `privacy` argument is a MODE (`any`, `profile`, …), not a
	 *   column filter, so it cannot answer "privacy = members".
	 * - the screen's default is `status != 'trash'`, which is neither "any
	 *   status" nor "one status".
	 * - the tab counts are deliberately NOT narrowed by search, privacy or
	 *   status — they are global per-status totals, the way WP's own post-list
	 *   status links stay global while the table below them is filtered — but
	 *   they ARE narrowed by type, because tabs that count a library the screen
	 *   never renders would advertise "Published (100)" over a table that can
	 *   only show 70.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type string $search   Title/description LIKE.
	 *     @type string $type     One known media type; '' means the media library.
	 *     @type string $status   Exact status; '' means everything except trash and stories.
	 *     @type string $privacy  Exact privacy level; '' means any.
	 *     @type bool   $open_only Only items open to members or awaiting a decision (since 2.8.3).
	 *     @type int    $per_page Page size.
	 *     @type int    $offset   Offset.
	 * }
	 * @return array{items:array<int,array<string,mixed>>, total:int, status_counts:array<string,int>}
	 */
	public function admin_media_list( array $args ): array {
		global $wpdb;

		$search   = (string) ( $args['search'] ?? '' );
		$type     = (string) ( $args['type'] ?? '' );
		$status   = (string) ( $args['status'] ?? '' );
		$privacy  = (string) ( $args['privacy'] ?? '' );
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$offset   = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$table  = $wpdb->prefix . 'mvs_media_index';
		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $search ) {
			// Indexed FULLTEXT where it can help, LIKE where it cannot (search_clause()).
			list( $mvs_search_sql, $mvs_search_params ) = $this->search_clause( $search );
			$where[]                                    = $mvs_search_sql;
			$params                                     = array_merge( $params, $mvs_search_params );
		}

		// An explicit type filter wins — that is how an owner asks this screen for
		// one library. With no filter chosen it shows the MEDIA library, because
		// that is what "All Media" means; documents get their own screen, where
		// the columns suit them.
		if ( '' !== $type && \WPMediaVerse\Core\MediaTypes::is_known( $type ) ) {
			$type_sql    = 'media_type = %s';
			$type_params = array( $type );
		} else {
			list( $type_sql, $type_params ) = \WPMediaVerse\Core\MediaTypes::in_clause( \WPMediaVerse\Core\MediaTypes::MEDIA_LIBRARY );
		}

		$where[] = $type_sql;
		$params  = array_merge( $params, $type_params );

		if ( '' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		} else {
			$where[] = "status NOT IN ( 'trash', 'story' )"; // Stories have their own tab.
		}

		// Chat files live only in their conversation, never in a media list.
		$listable = "privacy != 'dm'";
		if ( ! empty( $args['open_only'] ) ) {
			$listable .= " AND ( privacy IN ( 'public', 'members', 'loggedin' ) OR moderation_status IN ( 'pending', 'flagged', 'rejected' ) )";
		}
		$where[] = $listable;
		if ( '' !== $privacy ) {
			$where[]  = 'privacy = %s';
			$params[] = $privacy;
		}

		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = $params
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) )
			: (int) $wpdb->get_var( $count_sql );

		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY created_at DESC, media_id DESC LIMIT %d OFFSET %d",
				...array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS cnt FROM {$table} WHERE {$type_sql} AND {$listable} GROUP BY status", ...$type_params ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching

		$status_counts = array();
		foreach ( (array) $rows as $row ) {
			$status_counts[ (string) $row['status'] ] = (int) $row['cnt'];
		}

		return array(
			'items'         => is_array( $items ) ? $items : array(),
			'total'         => $total,
			'status_counts' => $status_counts,
		);
	}

	/**
	 * One page of the moderation queue, plus its total.
	 *
	 * EVERY media type, EVERY privacy level, EVERY lifecycle status — a
	 * moderation queue that hides rows is not a moderation queue.
	 *
	 * Its own method rather than `query()`/`query_count()` for a measured reason,
	 * not a stylistic one: those default `media_types` to
	 * `MediaTypes::MEDIA_LIBRARY`, which EXCLUDES documents. Asked for the
	 * `approved` bucket on a site with both, `query_count()` answers 64 where the
	 * table holds 161 — every document silently absent from the queue a moderator
	 * is using to decide what has been reviewed. The same shape of trap as
	 * `query_by_author()` on the compliance paths: a listing helper carries
	 * listing defaults, and an admin surface needs none of them.
	 *
	 * @since 2.4.0
	 *
	 * @param string $moderation_status pending|approved|flagged|rejected.
	 * @param int    $per_page          Page size.
	 * @param int    $offset            Offset.
	 * @return array{items:int[], total:int}
	 */
	public function moderation_queue( string $moderation_status, int $per_page, int $offset = 0 ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_media_index';

		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE moderation_status = %s", $moderation_status )
		);

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT media_id FROM {$table}
				  WHERE moderation_status = %s
				  ORDER BY created_at DESC
				  LIMIT %d OFFSET %d",
				$moderation_status,
				max( 1, $per_page ),
				max( 0, $offset )
			)
		);

		return array(
			'items' => array_map( 'intval', (array) $ids ),
			'total' => $total,
		);
	}

	/**
	 * How many items sit in each moderation bucket.
	 *
	 * Same unfiltered scope as `moderation_queue()`, and the same reason.
	 *
	 * @since 2.4.0
	 *
	 * @param string[] $statuses Buckets to count.
	 * @return array<string, int>
	 */
	public function moderation_counts( array $statuses ): array {
		global $wpdb;

		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );

		if ( ! $statuses ) {
			return array();
		}

		$table        = $wpdb->prefix . 'mvs_media_index';
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT moderation_status AS status, COUNT(*) AS count
				   FROM {$table}
				  WHERE moderation_status IN ({$placeholders})
				  GROUP BY moderation_status",
				...$statuses
			)
		);

		$out = array_fill_keys( $statuses, 0 );

		foreach ( (array) $rows as $row ) {
			$out[ (string) $row->status ] = (int) $row->count;
		}

		return $out;
	}

	/**
	 * Find a media id by an exact match on one INDEX COLUMN.
	 *
	 * The column name cannot be a prepare placeholder, so the allowlist IS the
	 * injection guard — and it belongs here, with the table, rather than in each
	 * caller. `ActivityContentIntegration` was carrying its own copy of the same
	 * list beside its own copy of the query.
	 *
	 * Deliberately NOT `find_by_url()`: that one refuses any URL outside the
	 * gated uploads directory, which is right for its caller and wrong for a
	 * cloud-hosted file, whose CDN URL contains no such path. Swapping the two
	 * would have quietly stopped resolving media on every CDN-backed site — the
	 * 2.3.1 bug class exactly.
	 *
	 * @since 2.4.0
	 *
	 * @param string $column Index column; anything outside the allowlist returns 0.
	 * @param string $value  Value to match.
	 * @return int Media id, or 0.
	 */
	public function find_by_indexed_column( string $column, string $value ): int {
		global $wpdb;

		if ( ! in_array( $column, self::$index_columns, true ) ) {
			return 0;
		}

		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE `{$column}` = %s LIMIT 1",
				$value
			)
		);

		return $id ? (int) $id : 0;
	}

	/**
	 * Every media id filed under an album.
	 *
	 * @since 2.4.0
	 *
	 * @param int $album_id Album id.
	 * @return int[]
	 */
	public function media_ids_in_album( int $album_id ): array {
		global $wpdb;

		if ( $album_id <= 0 ) {
			return array();
		}

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE album_id = %d",
				$album_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Find a media id by its stored file hash.
	 *
	 * A composer draft (status draft, not held for moderation) is not a finished upload, so it never counts: a file
	 * that uploaded while the composer failed to show it must be selectable again. Held uploads still count.
	 *
	 * @since 2.4.0
	 *
	 * @param string $hash      sha256 of the stored file.
	 * @param int    $author_id Only this member's media (0 = anyone's). An
	 *                          upload passes the uploader: another member's
	 *                          file, private or not, is none of their business
	 * @since 2.6.1
	 * @return int|null
	 */
	public function find_by_hash( string $hash, int $author_id = 0 ): ?int {
		global $wpdb;

		if ( '' === $hash ) {
			return null;
		}

		$sql  = "SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE file_hash = %s AND status <> 'story' AND NOT ( status = 'draft' AND moderation_status <> 'pending' )";
		$args = array( $hash );
		if ( $author_id > 0 ) {
			$sql   .= ' AND post_author = %d';
			$args[] = $author_id;
		}

		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( $sql . ' LIMIT 1', ...$args ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		return $id ? (int) $id : null;
	}

	/**
	 * EVERY media row a member authored — no privacy filter, no status filter.
	 *
	 * FOR COMPLIANCE PATHS ONLY: the GDPR exporter, the GDPR eraser and account
	 * deletion. Those must see everything the person authored, and
	 * `query_by_author()` deliberately applies a viewer-aware privacy mode — using
	 * it here would silently under-export and under-delete, which is precisely
	 * the failure a data-subject request cannot have. The unfiltered scope is the
	 * whole point of this method, and the reason it is named for the caller's
	 * question rather than reusing the listing one.
	 *
	 * Ordered by `media_id` so a paginated caller sees a stable sequence while it
	 * deletes rows underneath itself.
	 *
	 * @since 2.4.0
	 *
	 * @param int $user_id Author.
	 * @param int $limit   0 for no limit.
	 * @param int $offset  Offset.
	 * @return int[] Media ids.
	 */
	public function author_media_ids( int $user_id, int $limit = 0, int $offset = 0 ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		$sql    = "SELECT media_id FROM {$wpdb->prefix}mvs_media_index WHERE post_author = %d ORDER BY media_id ASC";
		$params = array( $user_id );

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $limit;
			$params[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, ...$params ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Hand a member's media to another member, the way WordPress hands over posts.
	 *
	 * Used when an account is deleted with "Attribute all content to". Privacy is untouched. A personal drive IS its owner, so a
	 * `user` drive that named the old author now names the new one; team drives
	 * keep their drive. DM attachments are left out: they belong to the
	 * sender's messages, which stay from a deleted account without their files,
	 * so the erase job deletes them (owner decisions 2026-09-27, 2026-12-29). Stories are
	 * left out too: they are the departing member's own 24 hour posts, so the
	 * author cascade deletes them.
	 *
	 * @since 2.6.0
	 *
	 * @param int $from Author being removed.
	 * @param int $to   Author receiving the media.
	 * @return int[] Media ids that moved.
	 */
	public function reassign_author_media( int $from, int $to ): array {
		global $wpdb;

		if ( $from <= 0 || $to <= 0 || $from === $to ) {
			return array();
		}

		$table = $wpdb->prefix . 'mvs_media_index';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT media_id FROM {$table} WHERE post_author = %d AND privacy <> 'dm' AND status <> 'story'", $from ) ) );

		if ( ! $ids ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET drive_id = %d WHERE post_author = %d AND privacy <> 'dm' AND status <> 'story' AND drive_type = 'user' AND drive_id = %d", $to, $from, $from ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET post_author = %d, updated_at = %s WHERE post_author = %d AND privacy <> 'dm' AND status <> 'story'", $to, current_time( 'mysql', true ), $from ) );
		// phpcs:enable

		foreach ( $ids as $id ) {
			self::invalidate_row_cache( $id );
		}

		return $ids;
	}

	/**
	 * Every row a member authored that lives on somebody ELSE'S drive.
	 *
	 * The rows a departing member must NOT take with them (§15 T1). A document
	 * uploaded into a Space belongs to that Space; the member is its author, not
	 * its owner, and deleting the account has been taking the team's files with
	 * it because the erasure cascade reads `post_author` alone.
	 *
	 * THE TEST IS THE DRIVE TYPE, not `drive_id > 0`. That was the first version
	 * and it was exactly backwards: it read `drive_id = 0` as "personal", when
	 * `0` actually means "Migrator v29 has not reached this row yet". A personal
	 * document is stamped `drive_type = user, drive_id = <author id>` by both the
	 * v29 backfill and `DocumentIngestService`, so the author id — always > 0 —
	 * made every personal file look like a team file. Measured on a real drive:
	 * 58 of 58 personal documents were classified as team, which on account
	 * deletion would have handed the lot to an administrator instead of erasing
	 * them. The inverse of T1, and a GDPR erasure failure.
	 *
	 * An unstamped row (`drive_id = 0`, or a `drive_type` this build does not
	 * know) therefore stays PERSONAL and is purged with its author. That is the
	 * safe direction: erasure stays complete, and nothing is silently retained
	 * because a migration was mid-flight.
	 *
	 * Deliberately unfiltered, for the same reason as `author_media_ids()`.
	 *
	 * @since 2.4.0
	 *
	 * @param int $user_id Author.
	 * @return array<int, array<string, mixed>> Rows of media_id, drive_type, drive_id.
	 */
	public function author_team_drive_media( int $user_id ): array {
		$rows = $this->author_scoped_rows(
			array( 'media_id', 'drive_type', 'drive_id' ),
			$user_id,
			"AND drive_type <> '' AND drive_type <> 'user' AND drive_id > 0"
		);

		return array_map(
			static function ( $row ) {
				return array(
					'media_id'   => (int) $row['media_id'],
					'drive_type' => (string) $row['drive_type'],
					'drive_id'   => (int) $row['drive_id'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * The exportable columns of every media row a member authored.
	 *
	 * Same unfiltered scope and the same reasoning as `author_media_ids()` — see
	 * that docblock. Returns the columns a data export carries, not whole rows:
	 * an export should be a deliberate list of what is disclosed rather than
	 * whatever happens to be in the table.
	 *
	 * @since 2.4.0
	 *
	 * @param int $user_id Author.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function author_media_export_rows( int $user_id, int $limit, int $offset = 0 ): array {
		return $this->author_scoped_rows(
			array( 'media_id', 'title', 'description', 'media_type', 'privacy', 'file_url', 'created_at' ),
			$user_id,
			'',
			max( 1, $limit ),
			$offset
		);
	}

	/**
	 * Rows a member authored, unfiltered, in a stable order.
	 *
	 * The shared body of the erasure and export reads. They ask for different
	 * columns and different extra conditions but must never differ in SCOPE —
	 * both exist precisely because the listing methods apply privacy and status
	 * filters that a data-subject request must not inherit, and two hand-written
	 * copies of that scope are two chances to quietly reintroduce one.
	 *
	 * `$columns` and `$where_extra` are code-supplied constants at every call
	 * site, never request data; `$user_id`, `$limit` and `$offset` are bound.
	 *
	 * @since 2.4.0
	 *
	 * @param string[] $columns     Columns to select.
	 * @param int      $user_id     Author.
	 * @param string   $where_extra Extra SQL appended to the WHERE, or ''.
	 * @param int      $limit       0 for no limit.
	 * @param int      $offset      Offset.
	 * @return array<int, array<string, mixed>>
	 */
	private function author_scoped_rows( array $columns, int $user_id, string $where_extra = '', int $limit = 0, int $offset = 0 ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		// Guarded even though every caller is internal: a column list reaching
		// SQL unchecked is the kind of thing a later caller turns into a hole.
		$columns = array_values( array_intersect( $columns, self::selectable_columns() ) );

		if ( empty( $columns ) ) {
			return array();
		}

		$sql = 'SELECT ' . implode( ', ', $columns )
			. " FROM {$wpdb->prefix}mvs_media_index WHERE post_author = %d "
			. ( '' !== $where_extra ? $where_extra . ' ' : '' )
			. 'ORDER BY media_id ASC';

		$params = array( $user_id );

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $limit;
			$params[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Columns `author_scoped_rows()` will select.
	 *
	 * @since 2.4.0
	 *
	 * @return string[]
	 */
	private static function selectable_columns(): array {
		return array_merge( array( 'media_id' ), self::$index_columns );
	}

	/**
	 * Whether the FULLTEXT search index exists on the media table.
	 *
	 * Schema introspection rather than a data read, and it belongs here for the
	 * same reason the data reads do: the table is this class's to know about.
	 * Callers use it to decide between MATCH…AGAINST and a LIKE fallback, so a
	 * wrong answer silently changes how every search behaves.
	 *
	 * @since 2.4.0
	 *
	 * @return bool
	 */
	public function has_fulltext_index(): bool {
		global $wpdb;

		// Schema does not change within a request; one SHOW INDEX is enough.
		static $has = null;
		if ( null !== $has ) {
			return $has;
		}

		$table = $wpdb->prefix . 'mvs_media_index';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has = (bool) $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Key_name = 'media_search_ft'" );
		return $has;
	}

	/**
	 * InnoDB's built-in FULLTEXT stopwords. MySQL never indexes these, so a
	 * required `+the*` matches no row at all.
	 *
	 * @since 2.6.0
	 */
	private const FULLTEXT_STOPWORDS = array( 'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www' );

	/**
	 * Turn a free-text search term into a MySQL BOOLEAN MODE query.
	 *
	 * Every usable word becomes a required prefix match (`+word*`), so "sun
	 * set" narrows the list rather than broadening it. Boolean-mode operator
	 * characters are stripped first so search text is never read as syntax.
	 *
	 * Words FULLTEXT never indexes (shorter than 3 characters, InnoDB's
	 * default minimum, or a stopword) are left out: required, they matched
	 * nothing, so an exact title such as "Mountain Peak at Sunrise" or
	 * "QA Load 17" found no rows (QA, 2.6.0). When a word is left out the
	 * caller should also require the whole phrase with LIKE, which keeps the
	 * result exact while FULLTEXT still does the narrowing.
	 *
	 * Shared by the admin media list and the REST media search.
	 *
	 * @since 2.6.0
	 *
	 * @param string $term Raw search term.
	 * @return array{query:string, dropped:bool} Query ('' when nothing usable
	 *         remains, so the caller falls back to LIKE) and whether any word
	 *         was left out.
	 */
	public static function fulltext_boolean_query( string $term ): array {
		$term  = preg_replace( '/[+\-><()~*"@\x00]+/', ' ', $term );
		$words = preg_split( '/\s+/u', trim( (string) $term ), -1, PREG_SPLIT_NO_EMPTY );
		$kept  = array();

		foreach ( (array) $words as $word ) {
			if ( mb_strlen( $word, 'UTF-8' ) < 3 || in_array( \WPMediaVerse\Core\Text::lower( $word ), self::FULLTEXT_STOPWORDS, true ) ) {
				continue;
			}
			$kept[] = '+' . $word . '*';
		}

		return array(
			'query'   => implode( ' ', $kept ),
			'dropped' => count( $kept ) < count( (array) $words ),
		);
	}

	/**
	 * WHERE fragment + params for a title/description search.
	 *
	 * FULLTEXT when the index exists and the term has indexable words; the
	 * whole phrase is also required with LIKE when a word had to be left out;
	 * LIKE alone when FULLTEXT cannot help.
	 *
	 * @since 2.6.0
	 *
	 * @param string $search Raw search term.
	 * @param string $alias  Media index alias, or '' for unqualified columns.
	 * @return array{0:string, 1:array<int,string>} SQL fragment and its params.
	 */
	public function search_clause( string $search, string $alias = '' ): array {
		global $wpdb;

		$alias = preg_replace( '/[^a-z_]/i', '', $alias );
		$t     = '' !== $alias ? $alias . '.title' : 'title';
		$d     = '' !== $alias ? $alias . '.description' : 'description';
		$like  = '%' . $wpdb->esc_like( $search ) . '%';
		$ft    = $this->has_fulltext_index() ? self::fulltext_boolean_query( $search ) : array(
			'query'   => '',
			'dropped' => true,
		);

		if ( '' === $ft['query'] ) {
			return array( "({$t} LIKE %s OR {$d} LIKE %s)", array( $like, $like ) );
		}
		if ( $ft['dropped'] ) {
			return array( "(MATCH({$t}, {$d}) AGAINST (%s IN BOOLEAN MODE) AND ({$t} LIKE %s OR {$d} LIKE %s))", array( $ft['query'], $like, $like ) );
		}
		return array( "MATCH({$t}, {$d}) AGAINST (%s IN BOOLEAN MODE)", array( $ft['query'] ) );
	}

	/**
	 * The media-index table name, for callers that JOIN to it from their own.
	 *
	 * NARROW ON PURPOSE, and not a way around Rule 7. It is for the case where
	 * the DRIVING table belongs to somebody else — favourites, activity,
	 * term_relationships — and the index is only the joined side. Pulling those
	 * queries in here would move favourites, activity and taxonomy logic into
	 * the media repository and make it the thing Rule 7 exists to prevent: one
	 * class that knows everything.
	 *
	 * The same reasoning already produced `explore_privacy_clause()`, which hands
	 * a SQL fragment to exactly these callers rather than swallowing their query.
	 *
	 * NOT for: reading, writing or counting media. Those have methods, and a
	 * caller reaching for this to run `SELECT … FROM index WHERE media_id = …`
	 * is working around the rule rather than within it.
	 *
	 * @since 2.4.0
	 *
	 * @return string Prefixed table name.
	 */
	public function index_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'mvs_media_index';
	}

	/**
	 * SQL that drops the authors hidden from a viewer: a block either way, or hidden from everyone by a community plugin.
	 *
	 * @since 2.8.3
	 *
	 * @param string $alias     Table alias holding post_author, '' for none.
	 * @param int    $viewer_id Viewer, 0 for a visitor.
	 * @return array{0:string,1:int[]} Fragment without a leading AND ('' when nobody is hidden) and its params.
	 */
	public function hidden_authors_clause( string $alias, int $viewer_id ): array {
		if ( ! isset( self::$blocked_cache[ $viewer_id ] ) ) {
			self::$blocked_cache[ $viewer_id ] = \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer_id );
		}
		$hidden = self::$blocked_cache[ $viewer_id ];
		if ( ! $hidden ) {
			return array( '', array() );
		}
		$alias = preg_replace( '/[^a-zA-Z0-9_]/', '', $alias );

		return array( ( '' !== $alias ? $alias . '.' : '' ) . 'post_author NOT IN (' . implode( ',', array_fill( 0, count( $hidden ), '%d' ) ) . ')', $hidden );
	}

	/**
	 * The same explore gate as resolve_explore_privacy_mode(), but as a raw
	 * SQL fragment for callers that can't route through query() because they
	 * join extra tables (story meta, Pro feed layouts). Returns
	 * [ where_fragment, params ] using the supplied column alias.
	 *
	 * Mirrors build_privacy_where()'s 'public'/'visible' cases; kept in lockstep
	 * with resolve_explore_privacy_mode() so every explore surface honours one
	 * rule. `moderation_status = 'approved'` is the caller's responsibility
	 * (it varies by table alias).
	 *
	 * @since 1.6.0
	 *
	 * A member's own non-public items (Only me, followers, connections) are not
	 * listed in the shared feed; they find them in My Media. A listing scoped to
	 * the viewer's own media ($author_id = viewer) keeps them (owner, 2026-12-16).
	 *
	 * @param string $alias     Table alias holding the privacy + post_author columns (e.g. 'idx').
	 * @param int    $viewer_id Current viewer (0 = anonymous).
	 * @param int    $author_id Author the listing is scoped to, 0 for none.
	 * @return array{0:string,1:array} [ SQL fragment (no leading AND), bound params ].
	 */
	public function explore_privacy_clause( string $alias, int $viewer_id, int $author_id = 0 ): array {
		// Alias is caller-supplied code, never user input; still constrain it.
		// Empty alias → bare column names (callers that query a single table
		// without an alias, e.g. the Pro feed layouts).
		$alias  = preg_replace( '/[^a-zA-Z0-9_]/', '', $alias );
		$prefix = '' !== $alias ? $alias . '.' : '';

		if ( ! $viewer_id ) {
			return array( "{$prefix}privacy = 'public'", array() );
		}
		if ( \WPMediaVerse\Services\PrivacyService::staff_sees( $viewer_id ) ) {
			// Everything but chat files, which live only in their conversation.
			return array( self::not_dm_sql( $prefix ), array() );
		}
		return $this->member_privacy_clause( $alias, $viewer_id, $author_id === $viewer_id );
	}

	/**
	 * What a logged-in member may see in a list, with no moderator override:
	 * public and members items, their own, and followers-only items of people
	 * they follow.
	 *
	 * Social surfaces such as the stories bar use this for everyone, moderators
	 * included: a moderator's stories bar shows what any member's would, not
	 * every private story on the site.
	 *
	 * @since 2.6.1
	 *
	 * @param string $alias       Table alias ('' for bare columns).
	 * @param int    $viewer_id   Logged-in viewer (> 0).
	 * @param bool   $include_own Whether the viewer's own non-public items are listed.
	 * @return array{0:string,1:array} SQL fragment and its params.
	 */
	public function member_privacy_clause( string $alias, int $viewer_id, bool $include_own = true ): array {
		$alias  = preg_replace( '/[^a-zA-Z0-9_]/', '', $alias );
		$prefix = '' !== $alias ? $alias . '.' : '';
		// Followers-only items are listed for the author's followers, the same
		// rule PrivacyService::can_view() applies to the single item; without it
		// every list failed closed. Served by the
		// follower_following unique key.
		// A chat file is never listed, not even to its sender: it lives only in
		// the conversation, as in any messenger.
		// Friends-only items for the author's friends, from the same friendship
		// answer can_view() uses (PrivacyService::friend_ids()).
		global $wpdb;
		$friends     = \WPMediaVerse\Services\PrivacyService::friend_ids( $viewer_id );
		$friends_sql = $friends
			? " OR ( {$prefix}privacy = 'friends' AND {$prefix}post_author IN ( " . implode( ',', array_fill( 0, count( $friends ), '%d' ) ) . ' ) )'
			: '';
		$own_sql     = $include_own ? " OR {$prefix}post_author = %d" : '';
		$own_params  = $include_own ? array( $viewer_id ) : array();
		return array(
			"({$prefix}privacy IN ( 'public', 'members', 'loggedin' )" . $own_sql
				. " OR ( {$prefix}privacy = 'followers' AND {$prefix}post_author IN ( SELECT following_id FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND status = 'active' ) )"
				. $friends_sql . ')'
				. ' AND ' . self::not_dm_sql( $prefix ),
			array_merge( $own_params, array( $viewer_id ), $friends ),
		);
	}

	/**
	 * SQL that keeps chat ('dm') files out of a listing; NULL privacy stays listed.
	 *
	 * @param string $prefix Column prefix ('' or 'alias.').
	 */
	private static function not_dm_sql( string $prefix ): string {
		return "( {$prefix}privacy IS NULL OR {$prefix}privacy <> 'dm' )";
	}

	/**
	 * Remove the notifications a deleted media comment raised.
	 *
	 * Filtered on media_id first (indexed), then the comment.
	 *
	 * @since 2.6.2
	 *
	 * @param int $media_id   Media the comment was on.
	 * @param int $comment_id Deleted comment.
	 * @return int Rows removed.
	 */
	public function delete_comment_notifications( int $media_id, int $comment_id ): int {
		global $wpdb;
		return (int) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_notifications',
			array(
				'media_id'   => $media_id,
				'comment_id' => $comment_id,
			),
			array( '%d', '%d' )
		);
	}

	/**
	 * Delete a member's notifications of one type about one item and object, and
	 * refresh their unread count. Used when the thing a notification announced is
	 * undone (a withdrawn challenge entry).
	 *
	 * @since 2.8.1
	 *
	 * @param int    $user_id   Recipient.
	 * @param string $type      Notification type.
	 * @param int    $media_id  Media the notification is about.
	 * @param int    $object_id Object stored in the notification's comment_id column.
	 * @return int Rows deleted.
	 */
	public function delete_notifications_for( int $user_id, string $type, int $media_id, int $object_id ): int {
		global $wpdb;
		$deleted = (int) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_notifications',
			array(
				'user_id'    => $user_id,
				'type'       => $type,
				'media_id'   => $media_id,
				'comment_id' => $object_id,
			),
			array( '%d', '%s', '%d', '%d' )
		);
		if ( $deleted ) {
			wp_cache_delete( 'mvs_notif_count_' . $user_id, 'mvs' );
		}
		return $deleted;
	}

	/**
	 * Mark a member's unread notifications of one type from given actors as read.
	 *
	 * @since 2.6.2
	 *
	 * @param int    $user_id   Recipient.
	 * @param string $type      Notification type.
	 * @param int[]  $actor_ids Actors.
	 * @return int Rows marked.
	 */
	public function mark_notifications_read_from( int $user_id, string $type, array $actor_ids ): int {
		global $wpdb;
		$actor_ids = array_values( array_filter( array_map( 'intval', $actor_ids ) ) );
		if ( ! $user_id || ! $actor_ids ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $actor_ids ), '%d' ) );
		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders are built above.
				"UPDATE {$wpdb->prefix}mvs_notifications SET read_at = %s WHERE user_id = %d AND read_at IS NULL AND type = %s AND actor_id IN ({$in})",
				...array_merge( array( current_time( 'mysql', true ), $user_id, $type ), $actor_ids )
			)
		);
	}

	/**
	 * Query args for a listing's filter, from its public parameters.
	 *
	 * The one translation of `media_type`, `tag`, `category`, `s` and `group`
	 * (the GET /media names) into query() args, so a listing, its gallery
	 * badges and the lightbox's /media/{id}/group apply the same filter.
	 *
	 * @since 2.6.2
	 *
	 * @param array<string,mixed> $params Public filter parameters.
	 * @return array<string,mixed> query() args; empty for no filter.
	 */
	public function gallery_filter_args( array $params ): array {
		$args = array();
		$type = sanitize_key( (string) ( $params['media_type'] ?? '' ) );
		if ( MediaTypes::is_known( $type ) ) {
			$args['media_types'] = array( $type );
		}
		foreach ( array(
			'tag'      => array( 'mvs_tag', 'tag_tt_id' ),
			'category' => array( 'mvs_category', 'category_tt_id' ),
		) as $param => $map ) {
			$slug = sanitize_title( (string) ( $params[ $param ] ?? '' ) );
			if ( '' !== $slug ) {
				$term            = get_term_by( 'slug', $slug, $map[0] );
				$args[ $map[1] ] = $term ? (int) $term->term_taxonomy_id : -1;
			}
		}
		$search = trim( sanitize_text_field( (string) ( $params['s'] ?? '' ) ) );
		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		if ( absint( $params['group'] ?? 0 ) > 0 ) {
			$args['group_id'] = absint( $params['group'] );
		}
		return $args;
	}

	/**
	 * Gallery members a viewer may see under a listing filter, by group.
	 *
	 * The single rule behind the badge (gallery_tile_counts()) and the lightbox
	 * (gallery_members()): the same members the listing would show, so the
	 * front tile, its count and the steps always agree.
	 *
	 * @param string[]            $groups Gallery ids.
	 * @param int                 $viewer Viewer.
	 * @param array<string,mixed> $filter gallery_filter_args() output.
	 * @return array<string,array<int,int>> group => media ids in position order.
	 */
	private function gallery_rows( array $groups, int $viewer, array $filter ): array {
		global $wpdb;

		if ( ! $groups ) {
			return array();
		}
		$parts = $this->build_query_parts(
			$this->normalize_query_args(
				array_merge(
					$filter,
					array(
						'privacy'           => 'explore',
						'viewer_id'         => $viewer,
						// A gallery's own members always count for its owner, in Explore too.
						'explore_own'       => true,
						'status'            => 'publish',
						'moderation_status' => 'approved',
					)
				)
			)
		);
		$meta  = $wpdb->prefix . 'mvs_media_meta';
		$ph    = implode( ',', array_fill( 0, count( $groups ), '%s' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names, the listing's own parts and placeholders are built above.
				"SELECT mg.meta_value AS grp, m.media_id, CAST( mp.meta_value AS UNSIGNED ) AS pos FROM {$this->index_table()} m {$parts['join']}
					INNER JOIN {$meta} mg ON mg.media_id = m.media_id AND mg.meta_key = 'media_group'
					LEFT JOIN {$meta} mp ON mp.media_id = m.media_id AND mp.meta_key = 'group_position'
					WHERE {$parts['where']} AND mg.meta_value IN ({$ph})",
				...array_merge( $parts['params'], $groups )
			)
		);
		$by = array();
		foreach ( (array) $rows as $row ) {
			$by[ (string) $row->grp ][ (int) $row->media_id ] = (int) $row->pos;
		}
		foreach ( $by as $grp => $members ) {
			uksort(
				$members,
				static fn( $x, $y ) => array( $members[ $x ], $x ) <=> array( $members[ $y ], $y )
			);
			$by[ $grp ] = array_keys( $members );
		}
		return $by;
	}

	/**
	 * How many items each listed tile stands for, for its gallery badge.
	 *
	 * The front item of a gallery (the first member, by position then id, that
	 * this viewer may see under the listing's filter) counts every such member:
	 * the set gallery_hidden_clause() hides behind it and the lightbox opens
	 * (gallery_members()). Any other item gets 0: a member listed on its own
	 * shows no badge and opens alone. Cached for the request per viewer and
	 * filter; any repository write clears it.
	 *
	 * @since 2.6.2
	 *
	 * @param int[]               $media_ids Listed media IDs (one page).
	 * @param int|null            $viewer_id Viewer; null for the current user.
	 * @param array<string,mixed> $filter    gallery_filter_args() of the listing.
	 * @return array<int,int> media_id => count; 0 for a non-cover.
	 */
	public function gallery_tile_counts( array $media_ids, ?int $viewer_id = null, array $filter = array() ): array {
		global $wpdb;

		$viewer  = null === $viewer_id ? get_current_user_id() : $viewer_id;
		$key     = $viewer . '|' . md5( (string) wp_json_encode( $filter ) );
		$cache   = self::$tile_counts[ $key ] ?? array();
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) );
		$missing = array_values( array_diff( $ids, array_keys( $cache ) ) );

		if ( $missing ) {
			foreach ( $missing as $id ) {
				$cache[ $id ] = 0;
			}
			$in     = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
			$covers = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders are built above.
					"SELECT media_id, meta_value AS grp FROM {$wpdb->prefix}mvs_media_meta WHERE meta_key = 'media_group' AND media_id IN ({$in})",
					...$missing
				)
			);
			$by       = $this->gallery_rows( array_values( array_unique( array_map( static fn( $c ) => (string) $c->grp, (array) $covers ) ) ), $viewer, $filter );
			$of_cover = array();
			foreach ( (array) $covers as $cover ) {
				$members = $by[ (string) $cover->grp ] ?? array();
				if ( $members && (int) $cover->media_id === $members[0] ) {
					$cache[ (int) $cover->media_id ]    = count( $members );
					$of_cover[ (int) $cover->media_id ] = $members;
				}
			}
			self::$tile_counts[ $key ] = $cache;
			self::$tile_kinds[ $key ]  = ( self::$tile_kinds[ $key ] ?? array() ) + $this->member_kinds( $of_cover );
		}

		return array_intersect_key( $cache, array_flip( $ids ) );
	}

	/**
	 * The kinds of media inside each gallery tile on a page, so a badge can say a song and a video are in it.
	 *
	 * Filled by the same pass as gallery_tile_counts(), with one more query for the members' types.
	 *
	 * @since 2.8.0
	 *
	 * @param int[]               $media_ids Listed media IDs (one page).
	 * @param int|null            $viewer_id Viewer; null for the current user.
	 * @param array<string,mixed> $filter    gallery_filter_args() of the listing.
	 * @return array<int,string[]> cover media_id => distinct media types in position order; absent for a non-cover.
	 */
	public function gallery_tile_kinds( array $media_ids, ?int $viewer_id = null, array $filter = array() ): array {
		$this->gallery_tile_counts( $media_ids, $viewer_id, $filter );
		$viewer = null === $viewer_id ? get_current_user_id() : $viewer_id;
		$key    = $viewer . '|' . md5( (string) wp_json_encode( $filter ) );
		return array_intersect_key( self::$tile_kinds[ $key ] ?? array(), array_flip( array_map( 'intval', $media_ids ) ) );
	}

	/**
	 * Distinct media types per gallery, one query for every member on the page.
	 *
	 * @param array<int,int[]> $of_cover Cover media_id => member ids in position order.
	 * @return array<int,string[]>
	 */
	private function member_kinds( array $of_cover ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_merge( array(), ...array_values( $of_cover ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$type = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders are built above.
				"SELECT media_id, media_type FROM {$wpdb->prefix}mvs_media_index WHERE media_id IN ({$in})",
				...$ids
			),
			OBJECT_K
		);
		$out = array();
		foreach ( $of_cover as $cover => $members ) {
			$out[ $cover ] = array_values( array_unique( array_filter( array_map( static fn( $id ) => (string) ( $type[ $id ]->media_type ?? '' ), $members ) ) ) );
		}
		return $out;
	}

	/**
	 * The gallery a tile opens: its members this viewer may see under the filter.
	 *
	 * @since 2.6.2
	 *
	 * @param int                 $media_id  Any member of the gallery.
	 * @param int|null            $viewer_id Viewer; null for the current user.
	 * @param array<string,mixed> $filter    gallery_filter_args() of the listing.
	 * @return int[] Media ids in position order; empty when not in a gallery.
	 */
	public function gallery_members( int $media_id, ?int $viewer_id = null, array $filter = array() ): array {
		$group = (string) $this->get( $media_id, 'media_group' );
		if ( '' === $group ) {
			return array();
		}
		$viewer = null === $viewer_id ? get_current_user_id() : $viewer_id;
		return $this->gallery_rows( array( $group ), $viewer, $filter )[ $group ] ?? array();
	}

	/**
	 * The gallery rule for one listing, matched against the listing's own filters.
	 *
	 * A sibling counts when this listing would show it; the page window
	 * (cursor, date range, id page) is not a filter.
	 *
	 * @param array<string,mixed> $args Normalized query args.
	 * @return array{0:string,1:array<int,scalar>}
	 */
	private function listing_gallery_clause( array $args ): array {
		$sib = $this->build_query_parts(
			array_merge(
				$args,
				array(
					'exclude_non_cover_group' => false,
					'id_after'                => 0,
					'until'                   => '',
					'since'                   => '',
					'media_ids'               => array(),
				)
			)
		);
		return $this->gallery_hidden_clause( 'm', $sib['join'], $sib['where'], $sib['params'] );
	}

	/**
	 * Gallery rule for a listing: one tile per gallery.
	 *
	 * A gallery member is hidden while a sibling in front of it (lower
	 * group_position, then lower id) is one this listing shows. So a gallery
	 * whose cover is private, deleted, held for review or of another type is
	 * fronted by its first member the viewer can see, instead of vanishing.
	 *
	 * The sibling is matched by the listing's own conditions: `$sibling_where`
	 * and `$sibling_join` are written against `$alias`, the same alias the
	 * outer query uses for the media index, which the subquery rebinds to the
	 * sibling. Items with no gallery are never hidden.
	 *
	 * One uncorrelated set, not a correlated NOT EXISTS: MariaDB flattens the
	 * correlated form and took seconds at 12k media; this runs under ~50 ms on
	 * MySQL 8.4 and MariaDB with the meta_value_lookup index (Migrator v42).
	 *
	 * @since 2.6.2
	 *
	 * @param string            $alias          Media index alias of the outer query ('m', 'i').
	 * @param string            $sibling_join   JOIN SQL of the listing (prepared or with params below).
	 * @param string            $sibling_where  WHERE SQL of the listing, without this clause.
	 * @param array<int,scalar> $sibling_params Params for the join, then the where.
	 * @return array{0:string,1:array<int,scalar>} NOT IN clause and its params.
	 */
	public function gallery_hidden_clause( string $alias, string $sibling_join = '', string $sibling_where = '1 = 1', array $sibling_params = array() ): array {
		global $wpdb;

		$alias = preg_replace( '/[^a-z_]/i', '', $alias );
		$meta  = $wpdb->prefix . 'mvs_media_meta';
		$where = '' !== trim( $sibling_where ) ? $sibling_where : '1 = 1';

		// A site with no gallery has nothing to hide. One indexed lookup (meta_key) answers that, and it spares
		// every global grid and its COUNT(*) the multi-join subquery below, which grows with the table: 63 to
		// 69 ms of a 63 to 86 ms page at 100,000 media.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: $meta is the prefixed table name; the rest is a literal
		if ( ! $wpdb->get_var( "SELECT 1 FROM {$meta} WHERE meta_key = 'media_group' LIMIT 1" ) ) {
			return array( '1 = 1', array() );
		}

		$sql = "{$alias}.media_id NOT IN (
			SELECT g1.media_id FROM {$meta} g1
			INNER JOIN {$meta} p1 ON p1.media_id = g1.media_id AND p1.meta_key = 'group_position'
			INNER JOIN {$meta} g2 ON g2.meta_key = 'media_group' AND g2.meta_value = g1.meta_value AND g2.media_id <> g1.media_id
			INNER JOIN {$meta} p2 ON p2.media_id = g2.media_id AND p2.meta_key = 'group_position'
			INNER JOIN {$this->index_table()} {$alias} ON {$alias}.media_id = g2.media_id
			{$sibling_join}
			WHERE g1.meta_key = 'media_group'
			AND ( CAST( p2.meta_value AS UNSIGNED ) < CAST( p1.meta_value AS UNSIGNED )
				OR ( CAST( p2.meta_value AS UNSIGNED ) = CAST( p1.meta_value AS UNSIGNED ) AND g2.media_id < g1.media_id ) )
			AND {$where}
		)";

		return array( $sql, array_values( $sibling_params ) );
	}

	/**
	 * Old gallery rule: hides every member at a non-zero position.
	 *
	 * @since 2.6.0
	 * @deprecated 2.6.2 Use gallery_hidden_clause(), which keeps a gallery listed when its cover cannot be shown. Removal planned for 4.0.0.
	 *
	 * @param string $cover_type Media type the listing is narrowed to, or '' for none.
	 * @return string Subquery SQL (no surrounding parentheses).
	 */
	public function gallery_exclude_subquery( string $cover_type = '' ): string {
		global $wpdb;

		_deprecated_function( __METHOD__, '2.6.2', __CLASS__ . '::gallery_hidden_clause()' );

		$meta = $wpdb->prefix . 'mvs_media_meta';
		$sql  = "SELECT mm1.media_id FROM {$meta} mm1
			INNER JOIN {$meta} mm2 ON mm1.media_id = mm2.media_id
			WHERE mm1.meta_key = 'media_group'
			AND mm2.meta_key = 'group_position'
			AND mm2.meta_value != '0'";

		if ( '' === $cover_type || ! MediaTypes::is_known( $cover_type ) ) {
			return $sql;
		}

		return $sql . " AND EXISTS (
				SELECT 1 FROM {$meta} c1
				INNER JOIN {$meta} c2 ON c2.media_id = c1.media_id AND c2.meta_key = 'group_position' AND c2.meta_value = '0'
				INNER JOIN {$this->index_table()} ci ON ci.media_id = c1.media_id
				WHERE c1.meta_key = 'media_group' AND c1.meta_value = mm1.meta_value
				AND ci.media_type = '" . esc_sql( $cover_type ) . "'
			)";
	}

	/**
	 * How many tags WOULD qualify for the cloud, ignoring its limit.
	 *
	 * The cloud is capped deliberately - core's own wp_tag_cloud() caps at 45,
	 * and 121 chips above the grid buries the media. But a cap with no way to
	 * reach past it reads as "tags are missing", which is exactly how it was
	 * reported. The caller uses this to decide whether to offer a route to the
	 * rest.
	 *
	 * @since 2.4.2
	 *
	 * @param array|null $types     Media types to count against, null for the library default.
	 * @param int        $author_id Count only this member's media (a profile). 0 for the whole library.
	 * @return int
	 */
	public function tag_cloud_total( ?array $types = null, int $author_id = 0 ): int {
		global $wpdb;

		$types                          = null === $types ? MediaTypes::MEDIA_LIBRARY : $types;
		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'm.media_type' );
		// The cloud is one cached list for every viewer, so it counts only what
		// anyone may see: a tag used only on private items is not shown.
		list( $public_sql ) = $this->explore_privacy_clause( 'm', 0 );
		// The site-wide cloud leaves out members hidden from everyone; a profile's own tags stay as they are.
		list( $hidden_sql, $hidden_ids ) = $author_id > 0 ? array( '', array() ) : $this->hidden_authors_clause( 'm', 0 );
		$hidden_sql                      = '' !== $hidden_sql ? "AND {$hidden_sql}" : '';
		// One member's tags (author_date index), for a profile.
		$author_sql    = $author_id > 0 ? 'AND m.post_author = %d' : '';
		$author_params = $author_id > 0 ? array( $author_id ) : array();

		$sql = "SELECT COUNT(*) FROM (
				SELECT t.term_id
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				INNER JOIN {$wpdb->prefix}mvs_media_index m ON m.media_id = tr.object_id
				WHERE {$type_sql}
				  AND tt.taxonomy = 'mvs_tag'
				  AND m.status = 'publish'
				  AND m.moderation_status = 'approved'
				  AND {$public_sql}
				  {$hidden_sql}
				  {$author_sql}
				GROUP BY t.term_id
			) AS qualifying";

		$type_params = array_merge( $type_params, $hidden_ids, $author_params );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var( $type_params ? $wpdb->prepare( $sql, $type_params ) : $sql );
	}

	/**
	 * Tag terms that actually have media a listing can render.
	 *
	 * `get_terms( 'mvs_tag' )` orders by `wp_term_taxonomy.count`, which counts
	 * EVERY object on the term — documents included. The Explore feed queries
	 * `MediaTypes::MEDIA_LIBRARY` (image/video/audio) and excludes documents by
	 * design, so a tag carried only by documents was rendered as a chip that can
	 * never match: click it, get zero items. A filter
	 * control that offers a value with no results is worse than not offering it.
	 *
	 * So the cloud is counted against the same table and the same type group the
	 * feed reads, plus the status/moderation gates the feed requires. Privacy is
	 * deliberately NOT applied: the previous cloud applied none either, and the
	 * public/members split is per-viewer — narrowing it belongs with a change to
	 * the privacy model, not with this fix.
	 *
	 * Callers that want the document tags ask for `MediaTypes::DOCUMENTS`.
	 *
	 * @since 2.4.0
	 *
	 * @param int      $limit     Maximum terms to return. Clamped to 1..200.
	 * @param string[] $types     Media types the listing renders. Default MEDIA_LIBRARY.
	 * @param int      $author_id Only tags this member's media carries (a profile). 0 for the whole library.
	 * @return array<int, object> Term rows: term_id, name, slug, media_count.
	 */
	public function tag_cloud( int $limit = 20, ?array $types = null, int $author_id = 0 ): array {
		global $wpdb;

		$limit = max( 1, min( 200, $limit ) );
		$types = null === $types ? MediaTypes::MEDIA_LIBRARY : $types;

		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'm.media_type' );
		// The cloud is one cached list for every viewer, so it counts only what
		// anyone may see: a tag used only on private items is not shown.
		list( $public_sql ) = $this->explore_privacy_clause( 'm', 0 );
		// The site-wide cloud leaves out members hidden from everyone; a profile's own tags stay as they are.
		list( $hidden_sql, $hidden_ids ) = $author_id > 0 ? array( '', array() ) : $this->hidden_authors_clause( 'm', 0 );
		$hidden_sql                      = '' !== $hidden_sql ? "AND {$hidden_sql}" : '';
		$author_sql                      = $author_id > 0 ? 'AND m.post_author = %d' : '';

		$sql = "SELECT t.term_id, t.name, t.slug, COUNT(*) AS media_count
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->term_taxonomy} tt
				ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'mvs_tag'
			INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			INNER JOIN {$wpdb->prefix}mvs_media_index m ON m.media_id = tr.object_id
			WHERE {$type_sql}
			AND m.status = 'publish'
			AND m.moderation_status = 'approved'
			AND {$public_sql}
			{$hidden_sql}
			{$author_sql}
			GROUP BY t.term_id, t.name, t.slug
			ORDER BY media_count DESC, MAX(m.created_at) DESC, t.name ASC
			LIMIT %d";

		$params   = array_merge( $type_params, $hidden_ids, $author_id > 0 ? array( $author_id ) : array() );
		$params[] = $limit;

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Read every meta_value for a media_id + meta_key (multi-value meta).
	 *
	 * The repository's `get()` / `get_raw()` collapse repeated rows to the
	 * first match. This helper returns ALL rows for callers that store
	 * multi-row meta (legacy tag-id-per-row, multi-author lists, etc.).
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id Media ID.
	 * @param string $meta_key Meta key to fetch.
	 * @return array<string>   All meta_value strings in storage order.
	 */
	public function get_meta_values( int $media_id, string $meta_key ): array {
		global $wpdb;

		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->prefix}mvs_media_meta WHERE media_id = %d AND meta_key = %s",
				$media_id,
				$meta_key
			)
		);

		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	/**
	 * Find all media IDs matching a meta key/value, with optional author scope.
	 *
	 * Media that do NOT have a meta key set — the anti-join.
	 *
	 * The shape `query()` cannot express and should not learn to: every other
	 * filter on that builder narrows a set of index rows, while this one asks
	 * about the ABSENCE of a row in another table. A LEFT JOIN … IS NULL is a
	 * different query, not another predicate.
	 *
	 * `NULL or empty` is one condition here, not two, and the distinction
	 * matters to the caller that needed it: `backfill_ai` marks its work with
	 * `ai_status`, and a media that completed with an empty description must not
	 * be retried forever. Treating only NULL as "not done" would re-run the AI
	 * over the same images on every invocation, which costs the site owner money
	 * per run.
	 *
	 * @since 2.4.0
	 *
	 * @param string $meta_key Meta key whose absence is being tested.
	 * @param array  $args     {
	 *     @type array  $media_types Type allowlist. Default the media library.
	 *     @type string $status      Index status. Default 'publish'.
	 *     @type int    $limit       Row cap. 0 = unbounded.
	 *     @type int    $after_id    Keyset cursor; only ids above this. Default 0.
	 * }
	 * @return int[] Media ids, ascending.
	 */
	public function media_ids_missing_meta( string $meta_key, array $args = array() ): array {
		global $wpdb;

		$types  = isset( $args['media_types'] ) && is_array( $args['media_types'] ) ? $args['media_types'] : MediaTypes::MEDIA_LIBRARY;
		$status = isset( $args['status'] ) ? (string) $args['status'] : 'publish';
		$limit  = isset( $args['limit'] ) ? max( 0, (int) $args['limit'] ) : 0;
		$after  = isset( $args['after_id'] ) ? max( 0, (int) $args['after_id'] ) : 0;

		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'm.media_type' );

		$where  = array( $type_sql, "( s.meta_value IS NULL OR s.meta_value = '' )" );
		$params = array_merge( array( $meta_key ), $type_params );

		if ( '' !== $status ) {
			$where[]  = 'm.status = %s';
			$params[] = $status;
		}

		// A KEYSET CURSOR, and it is not optional for every caller. A walk that
		// relies on rows LEAVING this set as it works — because the meta gets
		// written — repeats forever the moment nothing is written, which is
		// exactly what `--dry-run` does. Found by running the backfill twice.
		if ( $after > 0 ) {
			$where[]  = 'm.media_id > %d';
			$params[] = $after;
		}

		$meta      = $wpdb->prefix . 'mvs_media_meta';
		$index     = $wpdb->prefix . 'mvs_media_index';
		$where_sql = implode( ' AND ', $where );
		$limit_sql = $limit > 0 ? ' LIMIT %d' : '';

		if ( $limit > 0 ) {
			$params[] = $limit;
		}

		$sql = "SELECT m.media_id
		          FROM {$index} m
		     LEFT JOIN {$meta} s ON s.media_id = m.media_id AND s.meta_key = %s
		         WHERE {$where_sql}
		      ORDER BY m.media_id ASC{$limit_sql}";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$params ) ) );
	}

	/**
	 * Sister method to find_by_meta() which returns only the first match.
	 * Use this for one-to-many meta keys (connector links, external IDs,
	 * legacy multi-row meta) or when an author filter is needed.
	 *
	 * @since 1.3.0
	 *
	 * @param string $meta_key   Meta key to match.
	 * @param string $meta_value Meta value to match.
	 * @param array  $args       {
	 *     @type int $author_id Optional author filter (joins to index).
	 *                          Default 0 = no filter.
	 *     @type int $after_id  Optional keyset cursor — only IDs greater than
	 *                          this value are returned. Default 0 = no cursor.
	 *     @type int $limit     Optional row cap, ordered by media_id ASC so the
	 *                          cursor above is stable. Default 0 = unbounded.
	 * }
	 * @return array<int> Media IDs matching the criteria.
	 */
	public function find_ids_by_meta( string $meta_key, string $meta_value, array $args = array() ): array {
		global $wpdb;

		$author_id = isset( $args['author_id'] ) ? (int) $args['author_id'] : 0;
		$after_id  = isset( $args['after_id'] ) ? (int) $args['after_id'] : 0;
		$limit     = isset( $args['limit'] ) ? (int) $args['limit'] : 0;

		$limit_sql = $limit > 0 ? $wpdb->prepare( ' ORDER BY m.media_id ASC LIMIT %d', $limit ) : '';

		if ( $author_id > 0 ) {
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT m.media_id
					 FROM {$wpdb->prefix}mvs_media_meta m
					 INNER JOIN {$wpdb->prefix}mvs_media_index i ON i.media_id = m.media_id
					 WHERE m.meta_key = %s AND m.meta_value = %s AND i.post_author = %d AND m.media_id > %d"
					. $limit_sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $limit_sql is itself a $wpdb->prepare() fragment (line above); the %d is already bound.
					$meta_key,
					$meta_value,
					$author_id,
					$after_id
				)
			);
		} else {
			// Aliased as `m` (matching the author_id branch above) so $limit_sql's
			// `ORDER BY m.media_id` resolves correctly in both branches.
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT m.media_id FROM {$wpdb->prefix}mvs_media_meta m WHERE m.meta_key = %s AND m.meta_value = %s AND m.media_id > %d"
					. $limit_sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $limit_sql is itself a $wpdb->prepare() fragment (line above); the %d is already bound.
					$meta_key,
					$meta_value,
					$after_id
				)
			);
		}

		return array_map( 'absint', (array) $rows );
	}

	/**
	 * Find a media ID by a specific meta key-value pair.
	 *
	 * @param string $meta_key   Meta key to search.
	 * @param string $meta_value Meta value to match.
	 * @return int|null Media ID or null if not found.
	 */
	public function find_by_meta( string $meta_key, string $meta_value ): ?int {
		global $wpdb;

		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id FROM {$wpdb->prefix}mvs_media_meta WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				$meta_key,
				$meta_value
			)
		);

		return $id ? (int) $id : null;
	}

	/*
	---------------------------------------------------------------
	 * Count Methods
	 * ------------------------------------------------------------- */

	/**
	 * Count all published media items.
	 *
	 * @return int
	 */
	public function count_published(): int {
		return $this->query_count(
			array(
				'status'  => 'publish',
				'privacy' => 'any',
			)
		);
	}

	/**
	 * Count media items by a specific author.
	 *
	 * @param int    $user_id User ID.
	 * @param string $status  Post status to match.
	 * @return int
	 */
	public function count_by_author( int $user_id, string $status = 'publish', string $moderation_status = '' ): int {
		return $this->query_count(
			array(
				'author_id'         => $user_id,
				'status'            => $status,
				'moderation_status' => $moderation_status,
				'privacy'           => 'any',
			)
		);
	}

	/**
	 * Count every media row these members own, whatever its status or type
	 * (the demo state counts the demo members' uploads this way).
	 *
	 * @since 2.8.2
	 *
	 * @param int[] $user_ids User IDs.
	 * @return int
	 */
	public function count_by_authors( array $user_ids ): int {
		$user_ids = array_values( array_filter( array_map( 'intval', $user_ids ) ) );
		if ( ! $user_ids ) {
			return 0;
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index WHERE post_author IN ({$in})", ...$user_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Count media items by moderation status.
	 *
	 * @param string $status Moderation status.
	 * @return int
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function count_by_moderation( string $status ): int {
		_deprecated_function( __METHOD__, '2.6.2' );
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index WHERE moderation_status = %s",
				$status
			)
		);
	}

	/**
	 * Get counts grouped by moderation status.
	 *
	 * @return array Associative array of status => count.
	 */
	public function get_moderation_counts(): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT moderation_status, COUNT(*) as cnt FROM {$wpdb->prefix}mvs_media_index GROUP BY moderation_status",
			ARRAY_A
		);

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ $row['moderation_status'] ] = (int) $row['cnt'];
		}

		return $counts;
	}

	/**
	 * Count published media items belonging to a BuddyPress group.
	 *
	 * @param string $group_id Group ID stored in meta.
	 * @return int
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function count_by_group( string $group_id ): int {
		_deprecated_function( __METHOD__, '2.6.2' );
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';
		$meta_table  = $wpdb->prefix . 'mvs_media_meta';

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$index_table} mi
				JOIN {$meta_table} mm ON mi.media_id = mm.media_id
				WHERE mm.meta_key = 'group_id' AND mm.meta_value = %s AND mi.status = 'publish'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$group_id
			)
		);
	}

	/*
	---------------------------------------------------------------
	 * Stats Methods
	 * ------------------------------------------------------------- */

	/**
	 * Get aggregated statistics for a media item.
	 *
	 * @param int $media_id Media ID.
	 * @return array|null Stats row or null.
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function get_stats( int $media_id ): ?array {
		_deprecated_function( __METHOD__, '2.6.2' );
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT views, downloads, reactions, comments, shares, updated_at FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d",
				$media_id
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Get aggregated statistics for a user across all their published media.
	 *
	 * @param int $user_id User ID.
	 * @return array Stats with total_media, total_views, total_downloads, total_reactions, total_comments, total_shares.
	 */
	public function get_user_stats( int $user_id ): array {
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';
		$stats_table = $wpdb->prefix . 'mvs_media_stats';

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT
					COUNT(*) as total_media,
					COALESCE(SUM(s.views), 0) as total_views,
					COALESCE(SUM(s.downloads), 0) as total_downloads,
					COALESCE(SUM(s.reactions), 0) as total_reactions,
					COALESCE(SUM(s.comments), 0) as total_comments,
					COALESCE(SUM(s.shares), 0) as total_shares
				FROM {$index_table} i
				LEFT JOIN {$stats_table} s ON i.media_id = s.media_id
				WHERE i.post_author = %d AND i.status = 'publish'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id
			),
			ARRAY_A
		);

		$defaults = array(
			'total_media'     => 0,
			'total_views'     => 0,
			'total_downloads' => 0,
			'total_reactions' => 0,
			'total_comments'  => 0,
			'total_shares'    => 0,
		);

		return $row ? array_map( 'intval', $row ) : $defaults;
	}

	/**
	 * Initialize a stats row for a media item with all zeros.
	 *
	 * @param int $media_id Media ID.
	 * @return bool True on success.
	 */
	public function init_stats( int $media_id ): bool {
		global $wpdb;

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_stats',
			array(
				'media_id'   => $media_id,
				'views'      => 0,
				'downloads'  => 0,
				'reactions'  => 0,
				'comments'   => 0,
				'shares'     => 0,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%d', '%d', '%d', '%s' )
		);

		return false !== $result;
	}

	/**
	 * Increment a single stat column by 1.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $column   Column name (views, downloads, reactions, comments, shares).
	 * @return bool True on success.
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function increment_stat( int $media_id, string $column ): bool {
		_deprecated_function( __METHOD__, '2.6.2' );
		global $wpdb;

		$allowed = array( 'views', 'downloads', 'reactions', 'comments', 'shares' );
		if ( ! in_array( $column, $allowed, true ) ) {
			return false;
		}

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}mvs_media_stats SET `{$column}` = `{$column}` + 1, updated_at = %s WHERE media_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'mysql', true ),
				$media_id
			)
		);

		return false !== $result;
	}

	/**
	 * Set a single stat column to a specific value.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $column   Column name (views, downloads, reactions, comments, shares).
	 * @param int    $value    Value to set.
	 * @return bool True on success.
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function set_stat( int $media_id, string $column, int $value ): bool {
		_deprecated_function( __METHOD__, '2.6.2' );
		global $wpdb;

		$allowed = array( 'views', 'downloads', 'reactions', 'comments', 'shares' );
		if ( ! in_array( $column, $allowed, true ) ) {
			return false;
		}

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}mvs_media_stats SET `{$column}` = %d, updated_at = %s WHERE media_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$value,
				current_time( 'mysql', true ),
				$media_id
			)
		);

		return false !== $result;
	}

	/**
	 * Record a view/event for analytics tracking.
	 *
	 * @param int    $media_id   Media ID.
	 * @param int    $user_id    User ID (0 for guests).
	 * @param string $ip_hash    Hashed IP address.
	 * @param string $event_type Event type (default: 'view').
	 */
	public function record_event( int $media_id, int $user_id, string $ip_hash, string $event_type = 'view' ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_views',
			array(
				'media_id'   => $media_id,
				'user_id'    => $user_id,
				'ip_hash'    => $ip_hash,
				'event_type' => $event_type,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Prune old view/event records beyond a given age.
	 *
	 * @param int $days_old Number of days to retain (default: 90).
	 * @return int Number of deleted rows.
	 *
	 * @deprecated 2.6.2 Nothing calls it. Removal planned for 4.0.0.
	 */
	public function prune_events( int $days_old = 90 ): int {
		_deprecated_function( __METHOD__, '2.6.2' );
		global $wpdb;

		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}mvs_media_views WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
				$days_old
			)
		);

		return (int) $deleted;
	}

	/**
	 * Bytes a member's files take: every item they own that is not trashed.
	 *
	 * Backs the fair-use storage limit (StorageLimitService). Read live, so a
	 * delete or a trash frees the space at once. Uses the post_author index.
	 *
	 * @since 2.6.0
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	public function storage_used_by( int $user_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COALESCE( SUM( file_size ), 0 ) FROM {$wpdb->prefix}mvs_media_index WHERE post_author = %d AND status <> 'trash'",
				$user_id
			)
		);
	}

	/**
	 * Get the author (owner) of a media item.
	 *
	 * @param int $media_id Media ID.
	 * @return int User ID or 0 if not found.
	 */
	public function get_author( int $media_id ): int {
		$author = $this->get( $media_id, 'post_author' );
		return $author ? (int) $author : 0;
	}

	/**
	 * Reaction type for each of a set of users on one media item.
	 *
	 * One query for a whole page of people (the "Seen by" list on a story).
	 *
	 * @param int   $media_id Media ID.
	 * @param int[] $user_ids User IDs.
	 * @return array<int,string> Map of user_id => reaction_type. Absent key = no reaction.
	 */
	public function reaction_types_for_users( int $media_id, array $user_ids ): array {
		$user_ids = array_values( array_filter( array_map( 'absint', $user_ids ) ) );
		if ( ! $user_ids ) {
			return array();
		}
		global $wpdb;
		$table        = $wpdb->prefix . 'mvs_reactions';
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, reaction_type FROM {$table} WHERE media_id = %d AND user_id IN ({$placeholders})",
				array_merge( array( $media_id ), $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['user_id'] ] = (string) $row['reaction_type'];
		}
		return $map;
	}

	/**
	 * Build a permalink for a media item.
	 *
	 * @param int $media_id Media ID.
	 * @return string Full URL to the media single page.
	 */
	public function get_permalink( int $media_id ): string {
		$slug = $this->get( $media_id, 'slug' );
		$url  = $slug ? home_url( '/media/' . $slug . '/' ) : home_url( '/media/' . $media_id . '/' );

		/**
		 * Filters a media item's permalink.
		 *
		 * @since 2.6.2
		 *
		 * @param string $url      Permalink.
		 * @param int    $media_id Media id.
		 */
		return (string) apply_filters( 'mvs_media_permalink', $url, $media_id );
	}

	/**
	 * The media id a permalink points at: the reverse of get_permalink().
	 *
	 * For plugins that hold links to media (notifications, imported posts) and
	 * need the item back, instead of matching the URL shape themselves.
	 *
	 * @since 2.6.2
	 *
	 * @param string $url Absolute or root-relative URL.
	 * @return int Media id, 0 when the URL is not a media permalink.
	 */
	public function id_from_permalink( string $url ): int {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = (string) wp_parse_url( home_url( '/media/' ), PHP_URL_PATH );
		$id   = 0;

		if ( '' !== $path && 0 === strpos( trailingslashit( $path ), $base ) ) {
			$rest = rawurldecode( trim( substr( $path, strlen( $base ) ), '/' ) );
			if ( '' !== $rest && false === strpos( $rest, '/' ) && '@' !== $rest[0] ) {
				$row = $this->find_by_link( $rest );
				$id  = $row ? (int) ( $row['media_id'] ?? 0 ) : 0;
				if ( ! $id && \WPMediaVerse\Core\Text::is_digits( $rest ) && $this->exists( (int) $rest ) ) {
					$id = (int) $rest; // An item that is not published still resolves to its own number, as before.
				}
			}
		}

		/**
		 * Filters the media id resolved from a permalink.
		 *
		 * @since 2.6.2
		 *
		 * @param int    $id  Media id, 0 for none.
		 * @param string $url The URL asked about.
		 */
		return (int) apply_filters( 'mvs_media_id_from_permalink', $id, $url );
	}

	/**
	 * Move a media item or document to another drive (and folder).
	 *
	 * The one writer of the drive columns for other plugins: moving a space's
	 * file back to its owner, filing an upload into a space. It moves only the
	 * location; privacy is changed through PrivacyService::apply_requested_privacy()
	 * so the album and chat-file rules still apply.
	 *
	 * @since 2.6.2
	 *
	 * @param int    $media_id   Media id.
	 * @param string $drive_type 'user', 'space' or another registered drive type.
	 * @param int    $drive_id   Owner id for 'user', the drive's id otherwise.
	 * @param int    $folder_id  Folder inside that drive, 0 for its root.
	 * @return bool Whether the item moved.
	 */
	public function move_to_drive( int $media_id, string $drive_type, int $drive_id, int $folder_id = 0 ): bool {
		$drive_type = sanitize_key( $drive_type );
		if ( ! $this->exists( $media_id ) || '' === $drive_type || $drive_id <= 0 ) {
			return false;
		}
		$from = array(
			'drive_type' => (string) $this->get( $media_id, 'drive_type' ),
			'drive_id'   => (int) $this->get( $media_id, 'drive_id' ),
		);

		/**
		 * Filters whether a media item may move to a drive.
		 *
		 * @since 2.6.2
		 *
		 * @param bool   $allowed    Default true.
		 * @param int    $media_id   Media id.
		 * @param string $drive_type Target drive type.
		 * @param int    $drive_id   Target drive id.
		 * @param int    $folder_id  Target folder.
		 */
		if ( ! apply_filters( 'mvs_can_move_to_drive', true, $media_id, $drive_type, $drive_id, $folder_id ) ) {
			return false;
		}

		$this->set_many(
			$media_id,
			array(
				'drive_type' => $drive_type,
				'drive_id'   => $drive_id,
				'folder_id'  => max( 0, $folder_id ),
			)
		);

		/**
		 * Fires after a media item moved to another drive.
		 *
		 * @since 2.6.2
		 *
		 * @param int    $media_id   Media id.
		 * @param string $drive_type New drive type.
		 * @param int    $drive_id   New drive id.
		 * @param array  $from       Previous `drive_type` and `drive_id`.
		 */
		do_action( 'mvs_media_moved_to_drive', $media_id, $drive_type, $drive_id, $from );
		return true;
	}

	/**
	 * Insert a new media item and return the auto-generated media_id.
	 *
	 * @param array $data Column-value pairs for mvs_media_index.
	 * @return int|false New media_id on success, false on failure.
	 */
	public function insert( array $data ) {
		global $wpdb;

		$defaults = array(
			'status'            => 'publish',
			'privacy'           => 'public',
			'moderation_status' => 'approved',
			'created_at'        => current_time( 'mysql', true ),
		);

		$data = array_merge( $defaults, $data );

		// Drive ownership belongs with the other defaults, not with each caller.
		// It was left to callers, so anything inserting without it landed on the
		// column default `drive_id = 0` — 13 rows on the QA baseline (11 images,
		// 1 document, 1 junk row), every one created AFTER the drive backfill had
		// finished, i.e. a live path and not legacy drift.
		//
		// Nothing looked broken because `PermissionService::drive_of()` falls back
		// to `post_author` when `drive_id` is 0. That fallback is a mask: it holds
		// only while a row's author and its drive are the same person, which is
		// exactly what stops being true on a Space drive.
		//
		// A personal drive IS its owner, so the author is the correct default. A
		// caller placing a document on a Space passes both keys explicitly and is
		// untouched by this.
		if ( ! isset( $data['drive_type'] ) ) {
			$data['drive_type'] = 'user';
		}

		if ( ! isset( $data['drive_id'] ) && isset( $data['post_author'] ) ) {
			$data['drive_id'] = (int) $data['post_author'];
		}

		// Generate slug if not provided.
		$generated = empty( $data['slug'] ) && ! empty( $data['title'] );
		if ( $generated ) {
			$data['slug'] = $this->generate_unique_slug( $data['title'] );
		}

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_index',
			$data
		);

		// Two parallel uploads with the same title (every iPhone photo is
		// "Image") can probe the same free slug; the second insert then hits the
		// unique key and the upload failed, deleting the file. Retry once with a
		// random suffix.
		if ( false === $result && $generated && false !== stripos( (string) $wpdb->last_error, 'duplicate' ) ) {
			$data['slug'] = self::random_slug_suffix( (string) $data['slug'] );
			$result       = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'mvs_media_index',
				$data
			);
		}

		if ( false === $result ) {
			return false;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Generate a unique slug from a title.
	 *
	 * Pass `$exclude_media_id` when re-slugging an existing media item — the
	 * uniqueness check then ignores that media's current row, so saving the
	 * same title twice doesn't bump `unite-4-india` → `unite-4-india-1`.
	 * Without the exclude, an edit-then-save loop steadily appends suffixes
	 * to the slug on every save and the URL the user just left in their
	 * address bar 404s on the next page-load.
	 *
	 * @param string $title            Media title.
	 * @param int    $exclude_media_id Optional. media_id to exclude from the
	 *                                 collision check. Default 0 (no exclude;
	 *                                 used for inserts).
	 * @return string Unique slug.
	 */
	public function generate_unique_slug( string $title, int $exclude_media_id = 0 ): string {
		global $wpdb;

		$base = sanitize_title( $title );
		if ( empty( $base ) ) {
			return 'media-' . strtolower( wp_generate_password( 8, false ) );
		}
		// A link name of only digits (camera files such as 1000136963.jpg) reads as a media number in /media/{x}/.
		if ( \WPMediaVerse\Core\Text::is_digits( $base ) ) {
			$base = 'media-' . $base;
		}

		// At most two queries: the plain slug, then -1 to -4 together. Past that
		// a random suffix, instead of one query per existing duplicate (a site
		// with thousands of "image" uploads ran thousands per upload).
		$candidates = array( $base, $base . '-1', $base . '-2', $base . '-3', $base . '-4' );
		foreach ( array( array( $base ), array_slice( $candidates, 1 ) ) as $round ) {
			$in    = implode( ',', array_fill( 0, count( $round ), '%s' ) );
			$taken = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
					"SELECT slug FROM {$wpdb->prefix}mvs_media_index WHERE slug IN ({$in}) AND media_id != %d",
					...array_merge( $round, array( $exclude_media_id ) )
				)
			);
			$free = array_values( array_diff( $round, $taken ) );
			if ( $free ) {
				return $free[0];
			}
		}

		return self::random_slug_suffix( $base );
	}

	/**
	 * A slug with a short random suffix, for a base that is already crowded.
	 *
	 * @param string $base Slug.
	 */
	private static function random_slug_suffix( string $base ): string {
		return $base . '-' . strtolower( wp_generate_password( 6, false ) );
	}


	/**
	 * Delete all data for a media item (delegates to delete_cascade).
	 *
	 * @param int $media_id Media ID.
	 */
	public function delete_all( int $media_id ): void {
		$this->delete_cascade( $media_id );
	}

	/*
	---------------------------------------------------------------
	 * Lifecycle Methods
	 * ------------------------------------------------------------- */

	/**
	 * Write a media row's status and drop its cached copy.
	 *
	 * The shared half of trash() and restore(), which are otherwise the same
	 * statement twice. Each of those keeps its own `do_action` rather than
	 * passing a hook name in here: a `do_action( $hook, … )` with a variable name
	 * is invisible to every hook-documentation tool and to anyone grepping for
	 * where an event is fired.
	 *
	 * 1.2.1 cache layer: row_cache holds the pre-write status, so without the
	 * invalidation a following get_raw() returns the stale value — caught by
	 * test_trash_then_restore_round_trip.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $status   New status.
	 * @return bool True if the write succeeded.
	 */
	private function write_status( int $media_id, string $status ): bool {
		global $wpdb;

		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_index',
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'media_id' => $media_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		self::invalidate_row_cache( $media_id );

		return false !== $result;
	}

	/**
	 * Published photos, videos and audio held on one space's drive.
	 *
	 * For a community plugin deleting a space: documents on the same drive are the
	 * document engine's own to clear, so only the media types are returned. Rides
	 * KEY drive_listing, so a space with thousands of items costs one indexed read.
	 *
	 * @since 2.7.0
	 *
	 * Pass the last id of the previous page as $after_id to walk the drive: a caller
	 * that leaves some items in place still reaches the ones after them.
	 *
	 * @param int  $space_id    Space id.
	 * @param int  $limit       Rows to return, 1 to 500.
	 * @param int  $after_id    Return only ids greater than this (0 = from the oldest).
	 * @param bool $unpublished 2.8.3: also the ones waiting for approval, rejected or in the trash, which can all be published
	 *                          again. For a change of who may see the space's files.
	 * @return int[] Media ids, oldest first.
	 */
	public function space_drive_media_ids( int $space_id, int $limit = 100, int $after_id = 0, bool $unpublished = false ): array {
		global $wpdb;

		if ( $space_id <= 0 ) {
			return array();
		}

		list( $type_sql, $type_params ) = MediaTypes::in_clause( MediaTypes::MEDIA );

		$status_sql = $unpublished ? '' : "AND status = 'publish'";

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id FROM {$this->index_table()} WHERE drive_type = 'space' AND drive_id = %d {$status_sql} AND {$type_sql} AND media_id > %d ORDER BY media_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( $space_id ), $type_params, array( max( 0, $after_id ), max( 1, min( 500, $limit ) ) ) )
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Soft-delete a media item by setting its status to 'trash'.
	 *
	 * @param int $media_id Media ID.
	 * @return bool True on success.
	 */
	public function trash( int $media_id ): bool {
		if ( ! $this->write_status( $media_id, 'trash' ) ) {
			return false;
		}

		/**
		 * Fires after a media item has been moved to the trash.
		 *
		 * Trash is the ordinary delete a member performs; permanent delete is
		 * the rare one. An integration mirroring media — a BuddyNext activity
		 * card — needs this event to stop advertising a trashed item, linking to a URL
		 * that now 404s. `mvs_document_trashed` already exists for the document
		 * half of the same lifecycle; this is its twin.
		 *
		 * Same three arguments as `mvs_media_deleted`, deliberately: a listener
		 * that withdraws a mirror keyed on the URL can handle both events with
		 * one method rather than resolving the permalink itself for a row that
		 * is now trashed.
		 *
		 * Paired with `mvs_media_restored`.
		 *
		 * @since 2.4.0
		 *
		 * @param int    $media_id  The trashed media ID.
		 * @param int    $author_id The author user ID.
		 * @param string $permalink The media's public permalink.
		 */
		do_action( 'mvs_media_trashed', $media_id, (int) $this->get_author( $media_id ), $this->get_permalink( $media_id ) );

		return true;
	}

	/**
	 * Restore a trashed media item back to 'publish' status.
	 *
	 * @param int $media_id Media ID.
	 * @return bool True on success.
	 */
	public function restore( int $media_id ): bool {
		/**
		 * Filters the status a trashed media item is restored to.
		 *
		 * A live story-only item goes back to 'story' so listings keep hiding it.
		 *
		 * @since 2.8.2
		 *
		 * @param string $status   Target status. Default 'publish'.
		 * @param int    $media_id The media being restored.
		 */
		$status = (string) apply_filters( 'mvs_media_restore_status', 'publish', $media_id );
		if ( ! $this->write_status( $media_id, in_array( $status, array( 'publish', 'story' ), true ) ? $status : 'publish' ) ) {
			return false;
		}

		/**
		 * Fires after a media item has been restored from the trash.
		 *
		 * Paired with `mvs_media_trashed` so an integration can re-add a
		 * reference it withdrew — without this, trashing and restoring is a
		 * one-way trip for every mirror.
		 *
		 * @since 2.4.0
		 *
		 * @param int    $media_id  The restored media ID.
		 * @param int    $author_id The author user ID.
		 * @param string $permalink The media's public permalink.
		 */
		do_action( 'mvs_media_restored', $media_id, (int) $this->get_author( $media_id ), $this->get_permalink( $media_id ) );

		return true;
	}

	/**
	 * Delete rows in a media-keyed table whose media no longer exists.
	 *
	 * The one orphan rule, shared by Free's Migrator v32 and Pro's v16 so the
	 * two cannot disagree. Album and collection ids share the numeric space with
	 * media ids, and their stats/activity rows are keyed by post id in the same
	 * `media_id` column, so an id that is a live album or collection is NOT an
	 * orphan. Runs in bounded chunks so a large table is never held under one
	 * long lock.
	 *
	 * @param string $table Unprefixed table with a `media_id` column, e.g. 'mvs_play_events'.
	 * @return int Rows deleted.
	 */
	public function delete_rows_without_media( string $table ): int {
		global $wpdb;

		// The name is interpolated into SQL, so only a plugin table shape is accepted.
		if ( ! preg_match( '/^mvs_[a-z_]+$/', $table ) ) {
			return 0;
		}

		$t     = $wpdb->prefix . $table;
		$index = $wpdb->prefix . 'mvs_media_index';
		$total = 0;

		// A migration that runs before the table it names exists is not an
		// error: the cascade list grows with the schema, so v32 sweeps a table
		// v33 creates, and a fresh install logs a database error on activation
		// for a sweep that has nothing to do anyway (2.5.1).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return 0;
		}

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted = (int) $wpdb->query(
				"DELETE FROM {$t} WHERE {$t}.media_id > 0
				AND NOT EXISTS ( SELECT 1 FROM {$index} m WHERE m.media_id = {$t}.media_id )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = {$t}.media_id AND p.post_type IN ( 'mvs_album', 'mvs_collection' ) )
				LIMIT 5000"
			);
			$total  += $deleted;
		} while ( 5000 === $deleted );

		return $total;
	}

	/**
	 * Permanently delete a media item and all related data.
	 *
	 * Removes the media's rows from every MEDIA_CHILD_TABLES table, then its
	 * comments, term relationships and finally the index row.
	 *
	 * @param int $media_id Media ID.
	 * @return bool Always true.
	 */
	public function delete_cascade( int $media_id ): bool {
		global $wpdb;

		/**
		 * Fires before a media item and its meta are deleted, while every field
		 * can still be read (mvs_media_deleted fires after the rows are gone).
		 *
		 * @since 2.6.2
		 *
		 * @param int $media_id Media ID about to be deleted.
		 */
		do_action( 'mvs_media_before_delete', $media_id );

		// Author + permalink captured before the index row is deleted, so the
		// mvs_media_deleted hook (fired at the end, once the slug row is gone)
		// can still carry them. The permalink is slug-based, so a listener CANNOT
		// reconstruct it from the id after delete — a consumer that mirrors this
		// media elsewhere (e.g. a BuddyNext feed card keyed on the URL) needs the
		// exact pre-delete permalink to withdraw its copy.
		$author_id = (int) $this->get_author( $media_id );
		$permalink = $this->get_permalink( $media_id );

		// Capture every stored file path BEFORE the meta/index rows are deleted,
		// then hand them to the async storage-cleanup cycle. Both delete paths
		// funnel through here (REST delete + account deletion), so this is the
		// single point that reclaims the original + every variant (thumbnails,
		// WebP/AVIF, posters) from local + cloud.
		$orphaned_files = $this->get_stored_file_paths( $media_id );
		if ( ! empty( $orphaned_files ) ) {
			/**
			 * Fires with every relative file path owned by a media item that is
			 * about to be torn down, so a cleanup listener can delete the bytes
			 * from disk and cloud asynchronously.
			 *
			 * @since 1.6.0
			 *
			 * @param int      $media_id       Media ID being deleted.
			 * @param string[] $orphaned_files Relative paths (original + variants).
			 */
			do_action( 'mvs_media_files_orphaned', $media_id, $orphaned_files );
		}

		$where  = array( 'media_id' => $media_id );
		$format = array( '%d' );

		foreach ( self::MEDIA_CHILD_TABLES as $child_table ) {
			$wpdb->delete( $wpdb->prefix . $child_table, $where, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		\WPMediaVerse\Social\CommentService::delete_all_of_media( $media_id );

		// Taxonomy term relationships are keyed by media_id as the object id
		// (mvs_tag / mvs_category are registered against the media object type,
		// not a WP post) and are NOT covered by any of the wpdb deletes above —
		// moved here from MediaController::delete_item() so every delete path
		// (REST single, REST bulk, admin single, admin bulk) gets it for free,
		// matching this method's "single funnel for EVERY delete path" contract.
		wp_delete_object_term_relationships( $media_id, array( 'mvs_tag', 'mvs_category' ) );

		$wpdb->delete( $wpdb->prefix . 'mvs_media_index', $where, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// 1.7.0 cache layer: row_cache still holds the now-deleted index row, and
		// exists() short-circuits to true when row_cache[$id]['media_id'] is set.
		// Without this invalidation exists()/get_raw() report the media as still
		// present after delete (caught by MediaRepositoryTest::test_delete_all and
		// MediaRepositoryCoverageTest::test_delete_cascade_removes_index_row).
		self::invalidate_row_cache( $media_id );

		/**
		 * Fires after a media item has been permanently deleted. delete_cascade
		 * is the single funnel for EVERY delete path (REST single + bulk, admin
		 * MediaListPage, GDPR erase, account deletion), so firing here — rather
		 * than in each caller — guarantees Pro listeners (quota decrement,
		 * collection-membership purge, competition-entry cleanup) run no matter
		 * how the media was deleted. Firing only from the two REST paths would
		 * leave those rows orphaned after admin/GDPR/user-deletion.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $media_id  The deleted media ID.
		 * @param int    $author_id The author user ID.
		 * @param string $permalink The media's public permalink, captured before
		 *                          the slug row was deleted (added 1.9.0) — so a
		 *                          listener can withdraw a mirror keyed on the URL.
		 */
		do_action( 'mvs_media_deleted', $media_id, $author_id, $permalink );

		return true;
	}

	/**
	 * Every relative file path stored for a media item: the original plus every
	 * driver-agnostic variant path (thumbnails, WebP/AVIF siblings, video
	 * posters). Read before a delete so the storage-cleanup cycle can reclaim
	 * the bytes. Every variant path lives under a `*_path` meta key (1.4.0+).
	 *
	 * @since 1.6.0
	 *
	 * @param int $media_id Media ID.
	 * @return string[] Unique, non-empty relative paths.
	 */
	public function get_stored_file_paths( int $media_id ): array {
		global $wpdb;

		$paths = array();

		$file_path = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT file_path FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$media_id
			)
		);
		if ( $file_path ) {
			$paths[] = (string) $file_path;
		}

		foreach ( $this->get_variant_paths( $media_id ) as $variant_path ) {
			$paths[] = $variant_path;
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Every variant's relative path, keyed by its path meta key (`thumb_medium_path` => `2026/11/photo-300.jpg`).
	 *
	 * A variant whose cloud upload failed keeps its local file under a recorded URL, but its path record is blank
	 * (MediaVariantWriter::record() blanks it, because a path would make the URL builder invent a CDN URL for a file
	 * that is not there). The file is still on disk, so its path is read back from that URL, the way the 2.5 path
	 * backfill reads it: everything after `/wpmediaverse/`, without a query string. Delete, the storage clean-up
	 * and a move to the cloud all list a media's files from here, and used to skip such a variant: the file stayed
	 * on disk after the media was deleted and was never moved.
	 *
	 * @since 2.7.0
	 *
	 * @param int $media_id Media id.
	 * @return array<string,string> Path meta key => relative path, blank paths with no recorded URL left out.
	 */
	public function get_variant_paths( int $media_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->prefix}mvs_media_meta WHERE media_id = %d AND meta_key LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$media_id,
				'%_path'
			)
		);

		$marker = '/wpmediaverse/';
		$paths  = array();
		foreach ( (array) $rows as $row ) {
			$meta_key = (string) $row->meta_key;
			$path     = (string) $row->meta_value;

			if ( '' === $path ) {
				// `file_path` is the index row's own column, not a variant with a URL meta of its name.
				$url_key = (string) preg_replace( '/_path$/', '', $meta_key );
				$url     = ( '' !== $url_key && 'file' !== $url_key ) ? (string) $this->get_raw( $media_id, $url_key ) : '';
				$at      = '' === $url ? false : strpos( $url, $marker );
				if ( false !== $at ) {
					$path = ltrim( (string) strtok( substr( $url, $at + strlen( $marker ) ), '?#' ), '/' );
				}
			}

			if ( '' !== $path ) {
				$paths[ $meta_key ] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Build the shared album-items JOIN.
	 *
	 * `AlbumService` had four copies of this join — the item list, the count, and
	 * the cover picker's image pass and its fallback. They had already drifted
	 * once: the list and count excluded trash while the render path asserted
	 * publish, so an album reported twelve items and rendered nine. One builder
	 * means the count cannot disagree with the list again.
	 *
	 * @since 2.4.0
	 *
	 * @param int|int[] $album_id Album post id, or several (2.7.1, album_items_for_albums()).
	 * @param array     $args     status, types, mime_like, author / exclude_author (user id).
	 * @return array{0:string,1:array} WHERE fragment (after the JOIN) and its params.
	 */
	private function album_items_parts( $album_id, array $args ): array {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'         => 'publish',
				'types'          => MediaTypes::MEDIA_LIBRARY,
				'mime_like'      => '',
				'author'         => 0,
				'exclude_author' => 0,
				'open_to_all'    => false,
			)
		);

		if ( (int) $args['author'] > 0 ) {
			$where_author = array( 'idx.post_author = %d', (int) $args['author'] );
		} elseif ( (int) $args['exclude_author'] > 0 ) {
			$where_author = array( 'idx.post_author <> %d', (int) $args['exclude_author'] );
		}

		$album_ids = array_map( 'intval', (array) $album_id );
		$where     = array( 1 === count( $album_ids ) ? 'ai.album_id = %d' : 'ai.album_id IN (' . implode( ',', array_fill( 0, count( $album_ids ), '%d' ) ) . ')' );
		$params    = $album_ids;

		if ( '' !== (string) $args['status'] ) {
			$where[]  = 'idx.status = %s';
			$params[] = (string) $args['status'];
		}

		if ( '' !== (string) $args['mime_like'] ) {
			$where[]  = 'idx.file_type LIKE %s';
			$params[] = (string) $args['mime_like'];
		}

		// Only items anyone may see (the SQL twin of PrivacyService::is_open_to_all). For a cover: it is shown to every
		// viewer, so it must never be a friends-only, held or flagged item.
		if ( ! empty( $args['open_to_all'] ) ) {
			$where[] = "idx.privacy = 'public' AND idx.moderation_status = 'approved'";
		}

		$types                          = is_array( $args['types'] ) ? $args['types'] : MediaTypes::MEDIA_LIBRARY;
		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'idx.media_type' );
		$where[]                        = $type_sql;
		$params                         = array_merge( $params, $type_params );

		if ( isset( $where_author ) ) {
			$where[]  = $where_author[0];
			$params[] = $where_author[1];
		}

		unset( $wpdb );

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * A member's aggregate media totals.
	 *
	 * `total_media` counts MEDIA (Coding Rule 13). Documents get their own
	 * counters; folding them in here would silently change every existing
	 * member's headline number on upgrade.
	 *
	 * NOTE — deliberately no status filter, preserving the behaviour this
	 * replaces: trashed items still count toward a member's totals. That is a
	 * real discrepancy against every other count in the plugin, but correcting it
	 * changes a number members already see, so it needs its own decision rather
	 * than a quiet ride-along on a relocation.
	 *
	 * @since 2.4.0
	 *
	 * @param int   $user_id Author user id.
	 * @param array $args    types (default MediaTypes::MEDIA_LIBRARY).
	 * @return array{total_media:int, total_views:int, total_downloads:int, total_reactions:int, total_comments:int, total_shares:int}
	 */
	public function user_media_totals( int $user_id, array $args = array() ): array {
		global $wpdb;

		$zero = array(
			'total_media'     => 0,
			'total_views'     => 0,
			'total_downloads' => 0,
			'total_reactions' => 0,
			'total_comments'  => 0,
			'total_shares'    => 0,
		);

		$types                          = isset( $args['types'] ) && is_array( $args['types'] ) ? $args['types'] : MediaTypes::MEDIA_LIBRARY;
		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'i.media_type' );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT
					COUNT(*) as total_media,
					COALESCE(SUM(s.views), 0) as total_views,
					COALESCE(SUM(s.downloads), 0) as total_downloads,
					COALESCE(SUM(s.reactions), 0) as total_reactions,
					COALESCE(SUM(s.comments), 0) as total_comments,
					COALESCE(SUM(s.shares), 0) as total_shares
				FROM {$wpdb->prefix}mvs_media_index i
				INNER JOIN {$wpdb->prefix}mvs_media_stats s ON i.media_id = s.media_id
				WHERE i.post_author = %d AND i.status <> 'story' AND {$type_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				...$type_params
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return $zero;
		}

		foreach ( $zero as $key => $unused ) {
			$zero[ $key ] = isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
		}

		return $zero;
	}

	/**
	 * Author ids ranked by how much public media they have.
	 *
	 * Feeds "who to follow". The type group is what keeps that honest: ranked by
	 * COUNT(*), a member could otherwise earn a place in a discovery feed by
	 * bulk-uploading documents, which are cheap to produce and are not what
	 * anyone is browsing there.
	 *
	 * `privacy = 'public'` is intentional and must NOT become the viewer-aware
	 * clause — this ranks people by their PUBLIC output only.
	 *
	 * @since 2.4.0
	 *
	 * @param int   $limit Max authors.
	 * @param array $args  types (default MediaTypes::MEDIA_LIBRARY).
	 * @return int[]
	 */
	public function top_author_ids( int $limit, array $args = array() ): array {
		global $wpdb;

		$types                          = isset( $args['types'] ) && is_array( $args['types'] ) ? $args['types'] : MediaTypes::MEDIA_LIBRARY;
		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types );

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_author
				FROM {$wpdb->prefix}mvs_media_index
				WHERE status = 'publish' AND moderation_status = 'approved' AND privacy = 'public' AND post_author > 0 AND {$type_sql}
				GROUP BY post_author ORDER BY COUNT(*) DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...array_merge( $type_params, array( max( 1, $limit ) ) )
			)
		);

		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Which of the given authors have public media in the given taxonomy terms.
	 *
	 * Takes term_taxonomy_ids, NOT term_ids — the caller resolves them, because
	 * it already knows the taxonomy. The two columns are different and equal only
	 * by coincidence, so the distinction is kept explicit in the method name.
	 *
	 * @since 2.4.0
	 *
	 * @param int[] $author_ids Candidate authors.
	 * @param int[] $tt_ids     term_taxonomy_ids.
	 * @param array $args       types (default MediaTypes::MEDIA_LIBRARY).
	 * @return int[] Author ids with a match.
	 */
	public function authors_with_term_taxonomy_ids( array $author_ids, array $tt_ids, array $args = array() ): array {
		global $wpdb;

		$author_ids = array_values( array_filter( array_map( 'intval', $author_ids ) ) );
		$tt_ids     = array_values( array_filter( array_map( 'intval', $tt_ids ) ) );

		if ( empty( $author_ids ) || empty( $tt_ids ) ) {
			return array();
		}

		$types                          = isset( $args['types'] ) && is_array( $args['types'] ) ? $args['types'] : MediaTypes::MEDIA_LIBRARY;
		list( $type_sql, $type_params ) = MediaTypes::in_clause( $types, 'i.media_type' );

		$cand_ph = implode( ',', array_fill( 0, count( $author_ids ), '%d' ) );
		$tt_ph   = implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) );

		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT i.post_author
				FROM {$wpdb->prefix}mvs_media_index i
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = i.media_id AND tr.term_taxonomy_id IN ({$tt_ph})
				WHERE i.status = 'publish' AND i.privacy = 'public' AND i.moderation_status = 'approved' AND i.post_author IN ({$cand_ph}) AND {$type_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...array_merge( $tt_ids, $author_ids, $type_params )
			)
		);

		return array_values( array_filter( array_map( 'intval', (array) $rows ) ) );
	}

	/**
	 * Media rows belonging to an album, in album order.
	 *
	 * @since 2.4.0
	 *
	 * @param int   $album_id Album post id.
	 * @param array $args     status (default 'publish'), types (default
	 *                        MediaTypes::MEDIA_LIBRARY), mime_like, limit.
	 * @return array<int, array{media_id:int, position:int}>
	 */
	public function album_items( int $album_id, array $args = array() ): array {
		global $wpdb;

		list( $where, $params ) = $this->album_items_parts( $album_id, $args );

		$limit = isset( $args['limit'] ) ? max( 0, (int) $args['limit'] ) : 0;
		$sql   = "SELECT ai.media_id, ai.position
			FROM {$wpdb->prefix}mvs_album_items ai
			INNER JOIN {$wpdb->prefix}mvs_media_index idx ON idx.media_id = ai.media_id
			WHERE {$where}
			ORDER BY ai.position ASC";

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d';
			$params[] = $limit;
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( $sql, ...$params ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Which of these (album, media) pairs exist in album_items: one query for every pinned cover on a page.
	 *
	 * @since 2.7.1
	 *
	 * @param array<int, int> $pairs album_id => media_id.
	 * @return array<string, bool> "album_id:media_id" => true for each pair that is in the album.
	 */
	public function album_membership( array $pairs ): array {
		global $wpdb;

		if ( ! $pairs ) {
			return array();
		}

		$in   = implode( ',', array_fill( 0, count( $pairs ), '(%d,%d)' ) );
		$args = array();
		foreach ( $pairs as $album_id => $media_id ) {
			array_push( $args, (int) $album_id, (int) $media_id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- pair placeholders built above.
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT album_id, media_id FROM {$wpdb->prefix}mvs_album_items WHERE (album_id, media_id) IN ({$in})", $args ), ARRAY_A );

		$out = array();
		foreach ( (array) $found as $row ) {
			$out[ (int) $row['album_id'] . ':' . (int) $row['media_id'] ] = true;
		}
		return $out;
	}

	/**
	 * The newest approved top-level comments of each media in a list, as comment id => media id.
	 *
	 * One bounded "newest N per media" query: a LIMIT per media glued with UNION ALL (no window functions, so it
	 * runs on every MySQL WordPress supports).
	 *
	 * @since 2.7.1
	 *
	 * @param int[]  $media_ids Media ids (a page of cards).
	 * @param int    $per_media Comments per media.
	 * @param string $meta_key  Comment meta key that holds the media id.
	 * @param string $type      Comment type.
	 * @return array<int, int> comment_ID => media_id, newest first within each media.
	 */
	public function newest_comment_ids_per_media( array $media_ids, int $per_media, string $meta_key, string $type ): array {
		global $wpdb;

		$parts  = array();
		$params = array();
		foreach ( $media_ids as $id ) {
			$parts[] = "(SELECT c.comment_ID, cm.meta_value AS media_id FROM {$wpdb->comments} c INNER JOIN {$wpdb->commentmeta} cm ON cm.comment_id = c.comment_ID WHERE cm.meta_key = %s AND cm.meta_value = %s AND c.comment_type = %s AND c.comment_approved = '1' AND c.comment_parent = 0 ORDER BY c.comment_date_gmt DESC, c.comment_ID DESC LIMIT %d)";
			array_push( $params, $meta_key, (string) (int) $id, $type, $per_media );
		}
		if ( ! $parts ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- every part is a placeholder template built above.
		$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $parts ), $params ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['comment_ID'] ] = (int) $row['media_id'];
		}
		return $out;
	}

	/**
	 * album_items() for a page of albums in one query.
	 *
	 * Same filter as album_items() (one builder), keyed by album and in album
	 * order, so a listing of twenty albums reads their items with one query
	 * instead of one per album. No limit: callers that want "the first match"
	 * take the first row of each album.
	 *
	 * @since 2.7.1
	 *
	 * @param int[]                $album_ids Album post ids.
	 * @param array<string, mixed> $args Same args as album_items(), minus limit.
	 * @return array<int, array<int, array{media_id:int, position:int}>> album_id => rows; albums with no match are absent.
	 */
	public function album_items_for_albums( array $album_ids, array $args = array() ): array {
		global $wpdb;

		$album_ids = array_values( array_unique( array_filter( array_map( 'intval', $album_ids ) ) ) );
		if ( ! $album_ids ) {
			return array();
		}

		list( $where, $params ) = $this->album_items_parts( $album_ids, $args );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ai.album_id, ai.media_id, ai.position
				FROM {$wpdb->prefix}mvs_album_items ai
				INNER JOIN {$wpdb->prefix}mvs_media_index idx ON idx.media_id = ai.media_id
				WHERE {$where}
				ORDER BY ai.album_id ASC, ai.position ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$params
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['album_id'] ][] = array(
				'media_id' => $row['media_id'],
				'position' => $row['position'],
			);
		}
		return $out;
	}

	/**
	 * Count of an album's media, using the SAME filter as {@see album_items()}.
	 *
	 * @since 2.4.0
	 *
	 * @param int   $album_id Album post id.
	 * @param array $args     Same args as album_items(), minus limit.
	 * @return int
	 */
	public function count_album_items( int $album_id, array $args = array() ): int {
		global $wpdb;

		list( $where, $params ) = $this->album_items_parts( $album_id, $args );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM {$wpdb->prefix}mvs_album_items ai
				INNER JOIN {$wpdb->prefix}mvs_media_index idx ON idx.media_id = ai.media_id
				WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$params
			)
		);
	}
}
