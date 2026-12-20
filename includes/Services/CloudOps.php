<?php
/**
 * Cloud operations service.
 *
 * Per-row helpers for cloud-storage migrations, thumbnail backfill, and
 * local cleanup. Both the CLI commands and the Pro admin UI call these
 * methods to keep the implementation in one place.
 *
 * @package WPMediaVerse
 * @since   1.2.1
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic per-media cloud operations + queue/status helpers.
 */
class CloudOps {

	/**
	 * How many times a failed delete on the old storage is tried before it is recorded as left behind.
	 */
	private const DELETE_TRIES = 3;

	/**
	 * The media repository.
	 *
	 * @return \WPMediaVerse\Repository\MediaRepository
	 */
	private static function repo() {
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
	}

	/**
	 * The one row a per-media cloud operation needs, or null if it cannot act.
	 *
	 * `migrate_one()` and `backfill_one()` each opened with the same query and
	 * the same four conditions — a published-or-draft row that actually has a
	 * file. Two copies of "which rows may we touch" is two chances to widen one
	 * of them by accident, and widening THIS one means a cloud operation acting
	 * on a row it was never meant to.
	 *
	 * A trashed row is acted on only when the caller is bringing its files home
	 * ($with_trashed): a trashed public photo must stop being served from the CDN,
	 * but nothing may push a trashed item up to the cloud.
	 *
	 * @param int  $media_id     Media id.
	 * @param bool $with_trashed Also accept a trashed row (cloud to local only).
	 * @return array|null Row with media_id, file_path and privacy, or null.
	 */
	private static function actionable_row( int $media_id, bool $with_trashed = false ): ?array {
		$rows = self::repo()->query(
			array(
				'media_ids'   => array( $media_id ),
				'status'      => '',
				'status_in'   => $with_trashed ? array( 'publish', 'draft', 'story', 'trash' ) : array( 'publish', 'draft', 'story' ),
				'has_file'    => true,
				// No type predicate: storage is a property of the file. Not
				// `MediaTypes::ALL`, which omits `legacy_document` and would
				// make a per-media cloud operation refuse a row it was handed
				// with "media row not found".
				'media_types' => null,
				'limit'       => 1,
			)
		);

		return $rows ? (array) $rows[0] : null;
	}

	/**
	 * The refusal for a row whose files sit in a local-only tree, or null.
	 *
	 * Local-only trees (`mvs_local_only_path_prefixes`, e.g. Pro documents) are
	 * uploads-relative and deny-protected, and never belong on a media cloud
	 * driver: a public bucket would publish them, and the private path segment
	 * would leak in every request. So a cloud operation refuses them outright,
	 * before any copy, URL rewrite or delete — in either direction. The
	 * candidate queries already exclude them; this is the net for a caller
	 * that hands one in by id (CLI, repair, repatriation).
	 *
	 * @since 2.5.1
	 *
	 * @param string[] $paths Every stored path of the media.
	 * @return array|null Result array for the caller, or null to proceed.
	 */
	private static function local_only_refusal( array $paths ): ?array {
		foreach ( $paths as $path ) {
			if ( '' !== LocalDriver::local_only_prefix( (string) $path ) ) {
				return array(
					'ok'     => false,
					'status' => 'skipped-local-only',
					'error'  => 'file lives in a local-only storage tree (e.g. documents) and never moves between storage drivers',
				);
			}
		}

		return null;
	}

	/**
	 * Status option key. Stores the most recent admin-triggered job state.
	 *
	 * @var string
	 */
	const STATUS_OPTION = 'mvs_cloud_ops_status';

	/**
	 * Migrate ONE media row from one driver to another — original PLUS every
	 * stored variant (thumbnails, WebP/AVIF siblings, video/audio posters).
	 *
	 * Atomic per media: the destination receives the full file set before
	 * `mvs_media_index.file_url` is flipped and any source copy is deleted.
	 * If any file fails to reach the destination, nothing is flipped and
	 * nothing is deleted, so the media stays fully served from the source and
	 * the row can be retried on the next run. This is what keeps the
	 * location-based serving contract (`StorageService::get_driver_for_location()`,
	 * which derives a media's driver from the original's `file_url`) honest:
	 * after a successful migration the original AND its thumbnails all live on
	 * the destination, so thumbnails resolve to the same place as the original
	 * instead of 404ing on a CDN they were never copied to.
	 *
	 * Stages:
	 *   1. Validate row + privacy gate + resolve drivers.
	 *   2. Phase 1 — copy original + every variant to the destination (verify
	 *      each). Files already present are skipped; files missing from BOTH
	 *      source and destination are skipped (stale meta, nothing to move).
	 *   3. Phase 2 (only if Phase 1 fully succeeded AND the original is now
	 *      verified on the destination) — refresh `file_url` to the
	 *      destination's URL for the original, then optionally delete the
	 *      source copy of every file the destination was verified to hold.
	 *      A file that was "skipped" because neither side had it is never
	 *      deleted, and an original neither side has fails the row: flipping
	 *      the URL and deleting on the strength of an exists() that answered
	 *      "missing" is how a document lost its only copy (2.5.1).
	 *
	 * Rows in a local-only tree (Pro documents) are refused up front with
	 * status `skipped-local-only`.
	 *
	 * @param int    $media_id    Media ID.
	 * @param string $from        Source driver slug.
	 * @param string $to          Destination driver slug.
	 * @param bool   $keep_source If true, source files are kept after a verified upload.
	 * @return array { ok: bool, status: 'migrated'|'skipped'|'failed'|'skipped-non-public'|'skipped-local-only', error?: string }
	 */
	public static function migrate_one( int $media_id, string $from, string $to, bool $keep_source ): array {
		global $wpdb;

		$row = self::actionable_row( $media_id, 'local' === $to );
		if ( ! $row ) {
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'media row not found',
			);
		}

		// Full file set for this media — original + every recorded variant.
		// Same authoritative enumerator the orphan-cleanup path uses, so a
		// migration moves exactly what an uninstall would remove (no thumbnail
		// left behind on the old driver). Falls back to the original alone if
		// the repository is unavailable.
		$rel_path = (string) $row['file_path'];
		$paths    = self::stored_paths( $media_id, $rel_path );

		$refusal = self::local_only_refusal( $paths );
		if ( $refusal ) {
			return $refusal;
		}

		// Defense in depth: the one placement rule (StorageService::is_cloud_eligible) also covers a caller that forgot
		// to gate its query. It honours mvs_cloudops_allow_non_public_to_cloud for owners with a private bucket, and
		// refuses a held, rejected, flagged or draft item. Bringing an item HOME is always allowed.
		if ( 'local' !== $to && ! \WPMediaVerse\Core\Plugin::container()->get( 'storage' )->is_cloud_eligible( $media_id ) ) {
			$non_public = 'public' !== (string) $row['privacy'];
			return array(
				'ok'     => false,
				'status' => $non_public ? 'skipped-non-public' : 'skipped-not-eligible',
				'error'  => $non_public ? 'non-public media is not sent to a public bucket; set the mvs_cloudops_allow_non_public_to_cloud filter if your bucket is private' : 'item is not published and approved; it stays on this server',
			);
		}

		$source_driver = self::resolve_driver( $from );
		$dest_driver   = self::resolve_driver( $to );

		if ( ! $source_driver || ! $dest_driver ) {
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'driver not available',
			);
		}

		// Phase 1 — copy every file to the destination and verify. Track which
		// tmp dirs we created so we can clean them all up at the end.
		$tmp_dirs    = array();
		$moved_any   = false;
		$failed_path = '';
		$on_dest     = array(); // Paths the destination is verified to hold.

		foreach ( $paths as $path ) {
			$result = self::copy_to_dest( $source_driver, $dest_driver, $path, $tmp_dirs );
			if ( 'failed' === $result ) {
				$failed_path = $path;
				break;
			}
			if ( 'moved' === $result ) {
				$moved_any = true;
			}
			if ( 'absent' !== $result ) {
				$on_dest[] = $path;
			}
		}

		// Any hard failure → abort without flipping file_url or deleting
		// sources. The media stays fully served from the source; the row is
		// retried next run (already-copied files short-circuit via exists()).
		if ( '' !== $failed_path ) {
			self::cleanup_tmp_dirs( $tmp_dirs );
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'transfer failed for ' . $failed_path,
			);
		}

		// The original is what file_url points at. If the destination does not
		// hold it, there is nothing to repoint the row at and nothing proven
		// safe to delete — leave the row exactly as it is.
		if ( ! in_array( $rel_path, $on_dest, true ) ) {
			self::cleanup_tmp_dirs( $tmp_dirs );
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'original not found on source or destination; nothing moved, file_url and source left untouched',
			);
		}

		// Phase 2 — destination now holds the full set. Flip file_url to the
		// destination's URL for the ORIGINAL (that is the signal
		// get_driver_for_location() reads), then optionally delete sources.
		$new_url = $dest_driver->url( $rel_path );
		if ( '' !== $new_url ) {
			// Through the repository, and that is a fix rather than a
			// relocation. The raw UPDATE wrote the row and left
			// MediaRepository's per-request row cache holding the OLD url, so
			// anything that had already read this media in the same request —
			// the CLI's own progress line, the admin migrate handler's response
			// — kept resolving it to the driver it had just been moved off.
			// `set()` invalidates on write, which is the entire reason writes are
			// supposed to go through it.
			self::repo()->set( $media_id, 'file_url', $new_url );
		}

		// Phase 2b — repoint every stored variant URL meta at the destination.
		// The variant FILES already moved (stored_paths() collects every
		// `%_path` meta, which includes the WebP/AVIF siblings), but their URL
		// metas keep the old base unless refreshed. On a CDN migration that leaves `thumb_*_webp`
		// pointing into wp-content/uploads/wpmediaverse/ — the directory
		// MediaVerse locks with `Deny from all` — so admin links to them 403.
		// The read side does not trust these metas when a `_path` exists
		// (MediaUrl::variant_url), so this is hygiene;
		// it keeps the stored data honest.
		self::refresh_variant_urls( $media_id, $dest_driver, $on_dest );

		// Only files the destination verifiably holds. A variant skipped as
		// "absent on both sides" is never deleted on the source's word alone.
		$leftover = $keep_source ? array() : self::remove_from_source( $media_id, $from, $source_driver, $on_dest );

		self::cleanup_tmp_dirs( $tmp_dirs );

		return array(
			'ok'       => true,
			'status'   => $moved_any ? 'migrated' : 'skipped',
			'leftover' => $leftover,
		);
	}

	/**
	 * Delete the files a destination verifiably holds from the old storage.
	 *
	 * A delete that fails is tried again (a cloud that is briefly down) and then recorded; it is never reported as
	 * done, because an object left on the source keeps serving the old link.
	 *
	 * @param int                    $media_id Media id (for the log line).
	 * @param string                 $slug     The old storage's driver slug.
	 * @param StorageDriverInterface $driver   The old storage.
	 * @param string[]               $paths    Files the destination holds.
	 * @return string[] Paths that could not be deleted.
	 */
	private static function remove_from_source( int $media_id, string $slug, $driver, array $paths ): array {
		$leftover = array();
		foreach ( $paths as $path ) {
			$gone = false;
			for ( $try = 0; $try < self::DELETE_TRIES && ! $gone; $try++ ) {
				$gone = self::remove_object( $slug, $driver, (string) $path );
			}
			if ( ! $gone ) {
				$leftover[] = (string) $path;
			}
		}

		if ( $leftover ) {
			LoggerService::warning(
				'storage',
				sprintf( 'Media #%d moved, but %d file(s) could not be deleted from the old storage after %d tries.', $media_id, count( $leftover ), self::DELETE_TRIES ),
				array( 'paths' => $leftover )
			);
		}

		return $leftover;
	}

	/**
	 * Delete one object from a cloud driver and queue its CDN edge purge (StorageService::queue_purge()).
	 *
	 * @since 2.7.1
	 * @since 2.8.0 The purge is queued with the request's other deletes, not called inline per file.
	 *
	 * @param string                 $slug   Driver slug.
	 * @param StorageDriverInterface $driver Driver holding the object.
	 * @param string                 $path   Relative path.
	 * @return bool Whether the object was deleted.
	 */
	private static function remove_object( string $slug, $driver, string $path ): bool {
		$deleted = (bool) $driver->delete( $path );
		if ( $deleted ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'storage' )->queue_purge( $slug, $driver, $path );
		}
		return $deleted;
	}

	/**
	 * Delete objects from a cloud driver by path, after their bytes are verified home.
	 *
	 * @since 2.7.1
	 *
	 * @param string   $slug   Driver slug the objects live on.
	 * @param string[] $paths  Relative paths to delete.
	 * @param string[] $failed Filled with the paths that could not be deleted after the retries.
	 * @return int Number deleted.
	 */
	public static function delete_stale_objects( string $slug, array $paths, array &$failed = array() ): int {
		$driver = self::resolve_driver( $slug );
		if ( ! $driver ) {
			$failed = array_values( array_filter( array_map( 'strval', $paths ) ) );
			return 0;
		}
		$deleted = 0;
		$failed  = array();
		foreach ( $paths as $path ) {
			$path = (string) $path;
			if ( '' === $path || '/' === $path[0] ) {
				continue;
			}
			$gone = false;
			for ( $try = 0; $try < self::DELETE_TRIES && ! $gone; $try++ ) {
				$gone = self::remove_object( $slug, $driver, $path );
			}
			if ( $gone ) {
				++$deleted;
			} else {
				$failed[] = $path;
			}
		}

		if ( $failed ) {
			LoggerService::warning(
				'storage',
				sprintf( '%d cloud file(s) could not be deleted after %d tries; a later retry is scheduled.', count( $failed ), self::DELETE_TRIES ),
				array( 'paths' => $failed )
			);
		}
		return $deleted;
	}

	/**
	 * Repoint stored variant URL metas at a driver after a migration.
	 *
	 * Walks every `<key>_path` meta and rewrites its sibling `<key>` URL meta
	 * to the destination driver's URL. Generic on purpose: it covers
	 * `thumb_<size>`, `thumb_<size>_webp`, `thumb_<size>_avif`, `original_webp`
	 * and `original_avif` without enumerating them, so a future variant format
	 * is handled the day it is added.
	 *
	 * Only rewrites keys that already hold a URL — an absent URL meta means the
	 * variant was never recorded on the legacy path and does not need one.
	 *
	 * @since 2.3.1
	 *
	 * A variant takes the destination URL only when the destination is verified
	 * to hold it ($on_dest). A variant missing from both sides keeps the URL it
	 * had, so a CDN URL is never handed out for a file that is not on the CDN
	 * (a feed rendering that size would show a broken image).
	 *
	 * @param int                    $media_id    Media ID.
	 * @param StorageDriverInterface $dest_driver Driver the files now live on.
	 * @param string[]               $on_dest     Relative paths the destination is verified to hold.
	 * @return int Number of URL metas rewritten.
	 */
	private static function refresh_variant_urls( int $media_id, $dest_driver, array $on_dest ): int {
		if ( $media_id <= 0 || ! is_object( $dest_driver ) || ! method_exists( $dest_driver, 'url' ) ) {
			return 0;
		}

		// Includes a variant left on local disk by a failed cloud upload: its path record is blank, so its path
		// is read back from its URL, and it takes the destination's URL once it has been moved.
		$repo  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$paths = $repo->get_variant_paths( $media_id );
		if ( empty( $paths ) ) {
			return 0;
		}

		$updated = 0;
		foreach ( $paths as $meta_key => $rel_path ) {
			// `thumb_large_webp_path` -> `thumb_large_webp`. `file_path` has no
			// sibling URL meta of this shape (file_url lives on the index row
			// and was flipped above), so skip it.
			$url_key = (string) preg_replace( '/_path$/', '', (string) $meta_key );
			if ( '' === $url_key || 'file' === $url_key ) {
				continue;
			}

			if ( '' === (string) $repo->get_raw( $media_id, $url_key ) || ! in_array( $rel_path, $on_dest, true ) ) {
				continue;
			}

			$new_url = (string) $dest_driver->url( $rel_path );
			if ( '' !== $new_url ) {
				$repo->set( $media_id, $url_key, $new_url );
				++$updated;
			}
		}

		return $updated;
	}

	/**
	 * Copy ONE relative path to the destination driver and verify it landed.
	 *
	 * Idempotent: a file already on the destination is reported as 'present'.
	 * A file missing from BOTH source and destination is 'absent' (stale meta —
	 * there is nothing to move). The two must not share one 'skipped', which would let
	 * migrate_one() treat "not there" as "safely there" and delete the source.
	 * Only a genuine download/upload/verify failure is 'failed'.
	 *
	 * @param StorageDriverInterface $source_driver Source driver.
	 * @param StorageDriverInterface $dest_driver   Destination driver.
	 * @param string                 $rel_path      Relative path to copy.
	 * @param array                  $tmp_dirs      Collected tmp dirs (by reference).
	 * @return string 'moved'|'present'|'absent'|'failed'
	 */
	private static function copy_to_dest( $source_driver, $dest_driver, string $rel_path, array &$tmp_dirs ): string {
		if ( '' === $rel_path ) {
			return 'absent';
		}

		if ( $dest_driver->exists( $rel_path ) ) {
			return 'present';
		}

		// Not on the destination — must be readable on the source to move it.
		// If it is absent from the source too, the variant is already gone
		// (stale meta); skip rather than fail the whole media.
		if ( ! $source_driver->exists( $rel_path ) ) {
			return 'absent';
		}

		$tmp_path   = trailingslashit( get_temp_dir() ) . 'mvs-cloudops-' . uniqid() . '/' . ltrim( $rel_path, '/' );
		$tmp_dirs[] = dirname( $tmp_path );

		if ( ! $source_driver->download( $rel_path, $tmp_path ) ) {
			return 'failed';
		}
		if ( ! $dest_driver->store( $tmp_path, $rel_path ) ) {
			return 'failed';
		}
		if ( ! $dest_driver->exists( $rel_path ) ) {
			return 'failed';
		}

		return 'moved';
	}

	/**
	 * Best-effort removal of the temp files/dirs created during a migration.
	 *
	 * @param array $tmp_dirs Tmp directory paths.
	 * @return void
	 */
	private static function cleanup_tmp_dirs( array $tmp_dirs ): void {
		foreach ( array_unique( $tmp_dirs ) as $tmp_dir ) {
			if ( ! is_dir( $tmp_dir ) ) {
				continue;
			}
			$files = glob( trailingslashit( $tmp_dir ) . '*' ) ?: array();
			foreach ( $files as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- best-effort cleanup of a plugin-controlled tmp dir; WP_Filesystem isn't initialized in this CLI/cron path and would add a credentials prompt for an internal-only path.
			@rmdir( $tmp_dir );
		}
	}

	/**
	 * Resolve the full set of stored relative paths for a media (original +
	 * every recorded variant), via the shared repository enumerator.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $rel_path Original relative path (fallback).
	 * @return string[] Unique non-empty relative paths.
	 */
	private static function stored_paths( int $media_id, string $rel_path ): array {
		$paths = array();

		if ( class_exists( '\WPMediaVerse\Core\Plugin' ) ) {
			$container = \WPMediaVerse\Core\Plugin::container();
			$repo      = $container ? $container->get( 'media_repository' ) : null;
			if ( $repo && method_exists( $repo, 'get_stored_file_paths' ) ) {
				$paths = (array) $repo->get_stored_file_paths( $media_id );
			}
		}

		if ( '' !== $rel_path ) {
			$paths[] = $rel_path;
		}

		$paths = array_filter(
			array_map( 'strval', $paths ),
			static function ( $p ) {
				return '' !== $p;
			}
		);

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Delete the local copy of ONE public media after verifying it exists on
	 * the active cloud driver. Includes sibling thumbnail variants unless
	 * `$keep_thumbs` is true. Idempotent — already-clean media returns
	 * `status='skipped-already-clean'`.
	 *
	 * NEVER processes non-public media (privacy != public) — those still
	 * route through the gated /serve proxy which only reads
	 * from local disk.
	 *
	 * @param int  $media_id    Media ID.
	 * @param bool $keep_thumbs If true, only the original is deleted.
	 * @return array { ok: bool, status: ..., thumbs_removed: int, error?: string }
	 */
	public static function cleanup_local_one( int $media_id, bool $keep_thumbs ): array {
		global $wpdb;

		$driver_slug = (string) get_option( 'mvs_storage_driver', 'local' );
		if ( 'local' === $driver_slug ) {
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'active driver is local',
			);
		}

		$driver = self::resolve_driver( $driver_slug );
		if ( ! $driver ) {
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'driver not available',
			);
		}

		$row = self::actionable_row( $media_id );
		if ( ! $row ) {
			return array(
				'ok'     => false,
				'status' => 'failed',
				'error'  => 'media row not found',
			);
		}

		$refusal = self::local_only_refusal( array( (string) $row['file_path'] ) );
		if ( $refusal ) {
			return $refusal;
		}

		if ( 'public' !== (string) $row['privacy'] ) {
			return array(
				'ok'     => false,
				'status' => 'skipped-non-public',
				'error'  => 'private media keeps local copy until cloud-aware /serve ships',
			);
		}

		$upload_basedir = (string) ( wp_upload_dir()['basedir'] ?? '' );
		$wpmv_local_dir = trailingslashit( $upload_basedir ) . 'wpmediaverse';
		$rel_path       = (string) $row['file_path'];
		$local_full     = trailingslashit( $wpmv_local_dir ) . $rel_path;

		if ( ! file_exists( $local_full ) ) {
			return array(
				'ok'     => true,
				'status' => 'skipped-already-clean',
			);
		}

		if ( ! $driver->exists( $rel_path ) ) {
			return array(
				'ok'     => false,
				'status' => 'skipped-not-on-cloud',
				'error'  => 'cloud verify failed; local kept as safety',
			);
		}

		wp_delete_file( $local_full );

		$thumbs_removed = 0;
		$thumbs_kept    = 0;
		if ( ! $keep_thumbs ) {
			// Delete each recorded variant's local copy ONLY when that exact
			// file is verified on the cloud. Globbing sibling files and deleting them,
			// gated solely on the ORIGINAL being on the cloud, would be wrong: after a
			// migration that moved only the original, "Free up server space" would
			// permanently delete thumbnails that were never uploaded, turning every
			// thumbnail into a 404. Verify each file on its own; keep any the cloud
			// can't confirm.
			foreach ( self::stored_paths( $media_id, $rel_path ) as $path ) {
				if ( $path === $rel_path ) {
					continue; // Original handled above.
				}
				$variant_full = trailingslashit( $wpmv_local_dir ) . $path;
				if ( ! is_file( $variant_full ) ) {
					continue;
				}
				if ( ! $driver->exists( $path ) ) {
					++$thumbs_kept;
					continue;
				}
				wp_delete_file( $variant_full );
				++$thumbs_removed;
			}
		}

		return array(
			'ok'             => true,
			'status'         => 'cleaned',
			'thumbs_removed' => $thumbs_removed,
			'thumbs_kept'    => $thumbs_kept,
		);
	}

	/**
	 * Count media that need each kind of operation.
	 *
	 * Called by the admin UI to render the storage-management stat tiles
	 * (in cloud / on server / private kept) + button enabled/disabled state.
	 * All counts respect the same WHERE clauses the admin handlers use, so
	 * the numbers match what the buttons will actually process.
	 *
	 * @return array{total:int, needs_migration:int, non_public_kept:int}
	 */
	public static function count_candidates(): array {
		$repo = self::repo();

		// The filter set every tile on this panel shares. NO type predicate:
		// storage is a property of the file, and these tiles have to add up to
		// what the migrate buttons will actually process. `MediaTypes::ALL`
		// omits `legacy_document`, so it would under-count the total while the
		// button still moved those files — the panel would report a backlog
		// that never reached zero.
		//
		// Local-only rows (Pro documents) are left out of every tile, the same
		// way the candidate list leaves them out: they never go to a cloud
		// driver, so counting them in the total made the tiles fall short of it.
		$base = array(
			'status'             => '',
			'status_in'          => array( 'publish', 'draft', 'story' ),
			'has_file'           => true,
			'media_types'        => null,
			'exclude_local_only' => true,
		);

		$total = $repo->query_count( $base );

		// The list and its count are one method with one predicate: restating
		// `query_public_cloud_candidates( $limit, true )`'s predicate by hand is not
		// matching, it is hoping, and the two drift in the direction where the
		// backlog never reaches zero and the migrate button never goes quiet.
		$still_local = $repo->count_public_cloud_candidates( true );

		$non_public = $repo->query_count( array_merge( $base, array( 'privacy_not_in' => array( 'public' ) ) ) );

		// Counted from the index, NOT derived as `total - needs_migration`.
		// That subtraction over-reported: `total` spans every privacy level
		// while `needs_migration` filters to privacy='public', so private rows
		// fell out of the subtrahend and were silently reported as "in cloud"
		// — while the private tile counted them a second time. On a library of
		// 64 with 4 private rows the panel showed "4 in cloud" against 0 files
		// actually on the CDN, and the three tiles summed past the total.
		//
		// This is the exact complement of `needs_migration` inside the public
		// set, so on_cloud + needs_migration == public rows, by construction —
		// which is why it is the same method with the LIKE inverted rather than
		// a fifth predicate written out again.
		$on_cloud = $repo->count_public_cloud_candidates( true, true );

		return array(
			'total'           => $total,
			'needs_migration' => $still_local,
			'non_public_kept' => $non_public,
			'on_cloud'        => $on_cloud,
		);
	}

	/**
	 * Per-service media distribution — how many files (and total bytes) live on
	 * each storage backend, inferred from the stored `file_url` host. Drives the
	 * admin Storage Overview so an operator can see where media is before/after
	 * switching the active driver.
	 *
	 * Local is matched by the uploads-dir URL; each cloud service by its
	 * provider host pattern plus any configured custom/CDN domain. Anything that
	 * matches none is bucketed as `other` (legacy/imported/external URLs).
	 *
	 * @since 1.4.0
	 *
	 * @return array<string,array{label:string,count:int,bytes:int}>
	 */
	public static function counts_by_service(): array {
		return \WPMediaVerse\Core\Plugin::container()->get( 'admin_aggregates' )->media_counts_by_service();
	}

	/**
	 * Resolve a driver slug to a driver instance via the canonical filter.
	 *
	 * @param string $slug Driver slug.
	 * @return StorageDriverInterface|null
	 */
	public static function resolve_driver( string $slug ): ?StorageDriverInterface {
		/** This filter is documented in includes/Services/StorageService.php */
		$driver = apply_filters( 'mvs_storage_driver', null, $slug );

		if ( $driver instanceof StorageDriverInterface ) {
			return $driver;
		}

		if ( 'local' === $slug ) {
			return new LocalDriver();
		}

		return null;
	}

	/**
	 * Read the current job status (set by admin UI). Used by the admin
	 * page to display "Migration in progress: 42/100" between page loads.
	 *
	 * @return array { state, op, processed, total, started_at, finished_at, last_error }
	 */
	public static function get_status(): array {
		$default = array(
			'state'       => 'idle',
			'op'          => '',
			'processed'   => 0,
			'total'       => 0,
			'started_at'  => 0,
			'finished_at' => 0,
			'last_error'  => '',
		);
		$saved   = get_option( self::STATUS_OPTION, array() );
		return array_merge( $default, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Persist the current job status. Called by the admin handlers between
	 * batches so the UI can show progress on the next page load.
	 *
	 * @param array $patch Fields to update — merged with current status.
	 */
	public static function set_status( array $patch ): void {
		$current = self::get_status();
		update_option( self::STATUS_OPTION, array_merge( $current, $patch ), false );
	}
}
