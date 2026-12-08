<?php
/**
 * Storage service — driver factory.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Storage service with configurable driver pattern.
 */
class StorageService {

	/**
	 * Cached driver instance.
	 *
	 * @var StorageDriverInterface|null
	 */
	private $driver;

	/**
	 * Deleted files waiting for their CDN purge, by driver slug; queued together at shutdown (flush_purges()).
	 *
	 * @var array<string, string[]>
	 */
	private $pending_purges = array();

	/**
	 * Get the configured storage driver.
	 *
	 * @return StorageDriverInterface
	 */
	public function get_driver(): StorageDriverInterface {
		if ( null === $this->driver ) {
			$driver_name = get_option( 'mvs_storage_driver', 'local' );

			/**
			 * Filter the storage driver instance.
			 *
			 * @since 1.0.0
			 *
			 * @param StorageDriverInterface|null $driver      Current driver.
			 * @param string                      $driver_name Configured driver name.
			 */
			$this->driver = apply_filters( 'mvs_storage_driver', null, $driver_name );

			if ( ! $this->driver instanceof StorageDriverInterface ) {
				$this->driver = new LocalDriver();
			}
		}

		return $this->driver;
	}

	/**
	 * The local-disk driver, regardless of the active driver setting.
	 *
	 * @return StorageDriverInterface
	 */
	public function get_local_driver(): StorageDriverInterface {
		return new LocalDriver();
	}

	/**
	 * Delete a relative path from BOTH local disk and the active cloud driver.
	 *
	 * Location-based storage routes public bytes to cloud and private bytes to
	 * local, and migrations move files between them, so a delete that only hit
	 * the active driver could strand the file on the other tier. Deleting from
	 * both (each driver's delete() no-ops when the file is absent) guarantees
	 * the bytes are reclaimed wherever they actually live.
	 *
	 * Drivers report failure by returning false (the interface never throws),
	 * so the result is returned to the caller — StorageCleanupService re-queues
	 * failed paths for retry instead of silently orphaning them (a swallowed cloud failure would
	 * leave the file on R2 forever).
	 *
	 * @since 1.6.0
	 *
	 * @param string $rel_path Driver-agnostic relative path.
	 * @return bool True when every tier deleted (or had nothing to delete).
	 */
	public function delete_everywhere( string $rel_path ): bool {
		$rel_path = ltrim( (string) $rel_path, '/' );
		if ( '' === $rel_path ) {
			return true;
		}

		$ok = $this->get_local_driver()->delete( $rel_path );

		// Local-only trees (Pro documents) never reach a cloud bucket, so asking
		// the cloud driver is a wasted HTTP call that sends the private per-install
		// path segment to the provider — and an unconfigured driver's false would
		// retry the batch over nothing.
		if ( '' !== LocalDriver::local_only_prefix( $rel_path ) ) {
			return $ok;
		}

		$active = $this->get_driver();
		if ( ! $active instanceof LocalDriver ) {
			$deleted = (bool) $active->delete( $rel_path );
			if ( $deleted ) {
				$this->queue_purge( (string) get_option( 'mvs_storage_driver', 'local' ), $active, $rel_path );
			}
			$ok = $deleted && $ok;
		}

		return $ok;
	}

	/**
	 * The driver that should STORE a media of the given privacy.
	 *
	 * Private/restricted media never leaves the local server — only public
	 * media is eligible for cloud storage. This is the single enforcement point
	 * for that policy: every write path (upload, thumbnails, variant publish)
	 * resolves its driver here instead of calling get_driver() directly, so a
	 * private upload can never land on a public cloud bucket. Mirrors the
	 * public-only filter already used by the migration flows.
	 *
	 * @param string $privacy Media privacy (public|members|friends|private|group|custom).
	 * @return StorageDriverInterface Active driver for public media, else local.
	 */
	public function get_driver_for_privacy( string $privacy ): StorageDriverInterface {
		return 'public' === $privacy ? $this->get_driver() : $this->get_local_driver();
	}

	/**
	 * The driver that should store a given media's bytes, by its stored privacy.
	 *
	 * @param int $media_id Media ID.
	 * @return StorageDriverInterface
	 */
	public function get_driver_for_media( int $media_id ): StorageDriverInterface {
		// The same rule as everywhere else (is_cloud_eligible): a held, rejected, flagged or draft item, and anything
		// narrower than public, gets its new bytes (a replacement, a new size) on this server, not on the CDN.
		return $this->is_cloud_eligible( $media_id ) ? $this->get_driver() : $this->get_local_driver();
	}

	/**
	 * The driver where a media's bytes ACTUALLY live right now — as opposed to
	 * get_driver_for_media(), which says where NEW bytes would be stored by
	 * privacy. Read paths must use this so a public file that is still on local
	 * disk (e.g. a cloud driver was enabled but the file has not been migrated
	 * yet) is served locally instead of from a fabricated cloud URL that 404s.
	 *
	 * Location is inferred from the stored `file_url` — the same signal the
	 * Storage Management counters use. Migration updates `file_url`, so this
	 * stays correct after a "Move to cloud". A `/wp-content/uploads/` URL (or no
	 * URL) means local; anything else means it lives on the active cloud driver.
	 *
	 * @param int $media_id Media ID.
	 * @return StorageDriverInterface
	 */
	/**
	 * Whether a media item may live on cloud storage: open to all (PrivacyService::is_open_to_all), or published and
	 * approved on a private bucket the owner opted in for (mvs_cloudops_allow_non_public_to_cloud).
	 *
	 * The one rule. A held, rejected or flagged item, a draft and anything narrower than public stays on the server
	 * (served through the signed route), so the CDN only ever holds what anyone may see.
	 *
	 * @since 2.7.1
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function is_cloud_eligible( int $media_id ): bool {
		if ( $this->is_local_only( $media_id ) ) {
			return false;
		}
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( $container->get( 'privacy' )->is_open_to_all( $media_id ) ) {
			return true;
		}
		// An owner with a PRIVATE bucket may allow narrower privacy there (documented filter); a held, rejected,
		// flagged or draft item still never goes up.
		$repo    = $container->get( 'media_repository' );
		$privacy = (string) $repo->get_raw( $media_id, 'privacy' );
		/**
		 * Whether media narrower than public may live on cloud storage.
		 *
		 * For an owner whose bucket is private. A held, rejected, flagged or draft item still stays
		 * on the server.
		 *
		 * @since 1.2.1
		 *
		 * @param bool   $allow       Default false.
		 * @param int    $media_id    Media ID.
		 * @param string $privacy     Privacy level.
		 * @param string $driver_slug Target cloud driver slug; '' when no move is in progress.
		 */
		return 'publish' === (string) $repo->get_raw( $media_id, 'status' )
			&& 'approved' === (string) $repo->get_raw( $media_id, 'moderation_status' )
			&& (bool) apply_filters( 'mvs_cloudops_allow_non_public_to_cloud', false, $media_id, $privacy, '' );
	}

	/**
	 * Whether the item's files are on a cloud driver now (its URL points off this server).
	 *
	 * @since 2.7.1
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function is_on_cloud( int $media_id ): bool {
		return ! $this->is_local_only( $media_id ) && ! $this->get_driver_for_location( $media_id ) instanceof LocalDriver;
	}

	/**
	 * Whether the item's file sits in a local-only tree (`mvs_local_only_path_prefixes`, e.g. documents). Such a
	 * file never moves to a cloud driver, whatever its privacy or recorded URL, so it is never eligible and never
	 * "on cloud" for the reconcile jobs.
	 *
	 * @since 2.8.0
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function is_local_only( int $media_id ): bool {
		$path = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'file_path' );
		return '' !== LocalDriver::local_only_prefix( $path );
	}

	/**
	 * Whether a stored URL points at this site's own uploads folder (the file is on this server).
	 *
	 * The one answer, over wp_upload_dir(): a site with a custom uploads path or URL (UPLOADS, upload_url_path) is
	 * judged by where its uploads really are, not by a hard-coded /wp-content/uploads/. Scheme-insensitive, so an
	 * http/https switch does not turn local files into "cloud" ones.
	 *
	 * @since 2.7.1
	 *
	 * @param string $url Stored file or thumbnail URL.
	 * @return bool True for no URL or a URL under the uploads folder.
	 */
	public static function is_local_url( string $url ): bool {
		if ( '' === $url ) {
			return true;
		}
		$base = (string) preg_replace( '#^https?://#i', '', wp_upload_dir()['baseurl'] );
		return '' !== $base && 0 === strpos( (string) preg_replace( '#^https?://#i', '', $url ), $base );
	}

	/**
	 * The SQL LIKE pattern for is_local_url(), from the same source: a column holding a local URL matches it.
	 *
	 * @since 2.7.1
	 *
	 * @return string Pattern for $wpdb->prepare( '... LIKE %s' ).
	 */
	public static function local_url_like(): string {
		global $wpdb;
		return 'http%://' . $wpdb->esc_like( (string) preg_replace( '#^https?://#i', '', wp_upload_dir()['baseurl'] ) ) . '%';
	}

	public function get_driver_for_location( int $media_id ): StorageDriverInterface {
		$file_url = (string) \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->get_raw( $media_id, 'file_url' );

		// Still on local disk (or no URL recorded) — serve locally.
		if ( self::is_local_url( $file_url ) ) {
			return $this->get_local_driver();
		}

		// Lives on a cloud — resolve the driver for the host it ACTUALLY sits on,
		// not the active driver. This keeps existing files serving from their real
		// home after the owner switches the active driver (e.g. BunnyCDN -> S3)
		// until they run "Migrate all"; otherwise we'd build S3 URLs for files
		// still on Bunny and 404. Unknown hosts (e.g. a custom CDN domain we can't
		// map) fall back to the active driver, which knows its own base URL.
		$name = self::driver_name_for_url( $file_url );
		if ( '' !== $name ) {
			/** This filter is documented in includes/Services/StorageService.php */
			$driver = apply_filters( 'mvs_storage_driver', null, $name );
			if ( $driver instanceof StorageDriverInterface ) {
				return $driver;
			}
		}

		return $this->get_driver();
	}

	/**
	 * The host of a stored URL, or '' when it cannot be read safely.
	 *
	 * The one place storage-trust checks read a host from, so they cannot
	 * disagree with each other or with the browser.
	 *
	 * @param string $url Stored URL.
	 * @return string Lower-case host, or '' when absent or ambiguous.
	 */
	public static function host_of( string $url ): string {
		// Parsers disagree on these, so a URL carrying one is refused rather than
		// read: PHP reads https://evil.com\@x.b-cdn.net/ as host x.b-cdn.net, a
		// browser treats the backslash as a slash and goes to evil.com. Userinfo (user@host) is never part of a storage URL.
		if ( preg_match( '/[\\\\\s\x00-\x1f\x7f]/', $url ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		return strtolower( (string) $parts['host'] );
	}

	/**
	 * Infer the storage driver name from a stored URL's host.
	 *
	 * Matches the default cloud hostnames each driver emits. Custom CDN domains
	 * are not covered here (return '') - callers fall back to the active driver.
	 *
	 * @param string $url Stored public URL.
	 * @return string Driver slug (s3|bunnycdn|r2|dospaces) or '' when unknown/local.
	 */
	public static function driver_name_for_url( string $url ): string {
		// Match the parsed HOST by suffix, never the whole URL: a substring match
		// trusted https://oldsite.example/x/.r2.dev/a.jpg and ?x=.b-cdn.net/ as
		// storage and emitted them on public pages.
		$host = self::host_of( $url );
		if ( '' === $host ) {
			return '';
		}

		$suffixes = array(
			's3'       => array( '.amazonaws.com' ),
			'bunnycdn' => array( '.b-cdn.net' ),
			'r2'       => array( '.r2.cloudflarestorage.com', '.r2.dev' ),
			'dospaces' => array( '.digitaloceanspaces.com' ),
		);
		foreach ( $suffixes as $name => $list ) {
			foreach ( $list as $suffix ) {
				if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
					return $name;
				}
			}
		}
		return '';
	}

	/**
	 * Localize a media row's stored URLs after privacy escalates from public
	 * to a restricted level.
	 *
	 * Fresh non-public uploads always route through `get_driver_for_privacy()`
	 * (LocalDriver), so their URLs are local from the start. The reproducible
	 * failure is the PRIVACY-CHANGE path: when an item uploaded as public on a
	 * cloud driver (e.g. BunnyCDN, S3) is later flipped to members/friends/
	 * private/group/custom, the `file_url` and `thumb_*` meta values stay as
	 * cloud URLs. `SignedUrlService::serve_thumbnail()` then rejects every
	 * read with a 403 because the cloud URL fails the `realpath()` containment
	 * check against `{uploads}/wpmediaverse/`.
	 *
	 * The Free upload pipeline already mirrors the original bytes to the
	 * canonical local path via the copy at `UploadService::handle()` (the
	 * `$local_source` guard), and `generate_thumbnails()` writes each variant
	 * locally before any cloud push — so the files we point at here are
	 * guaranteed to exist on disk.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $media_id    Media ID.
	 * @param string $new_privacy New privacy slug.
	 * @param string $old_privacy Previous privacy slug.
	 */
	public function sync_urls_on_privacy_change( int $media_id, string $new_privacy, string $old_privacy ): void {
		if ( 'public' !== $old_privacy || 'public' === $new_privacy ) {
			return;
		}

		// An album of thousands made private must not rewrite every row inside the request. Past the first few,
		// leave the rows to the repatriation job queued at priority 6: CloudOps::migrate_one() re-points file_url
		// and every variant URL as it brings the files home. Same test queue_cloud_repatriation() uses.
		if ( self::$relocalized_inline >= self::INLINE_RELOCALIZE
			&& 'local' !== (string) get_option( 'mvs_storage_driver', 'local' )
			&& ! $this->is_local_only( $media_id ) ) {
			return;
		}

		++self::$relocalized_inline;
		$this->relocalize_media_urls( $media_id );
	}

	/**
	 * Rows one request re-points on a privacy change before leaving the rest to the repatriation job.
	 *
	 * @since 2.8.0
	 */
	public const INLINE_RELOCALIZE = 25;

	/**
	 * Job that clears a deleted file's CDN edge copy.
	 *
	 * @since 2.8.0
	 */
	public const PURGE_HOOK = 'mvs_purge_edge_copy';

	/**
	 * Note a file a driver deleted, for its CDN edge purge.
	 *
	 * The one purge path for every cloud delete (delete_everywhere() and CloudOps). Each purge is an outside call of
	 * up to 15 s, so it never runs inside the delete: the request's paths are collected and, at shutdown, queued as
	 * one PURGE_HOOK job per chunk Action Scheduler accepts. A mass delete writes a few jobs, not one per file. A
	 * driver that cannot purge, or whose purge is not set up, is not asked.
	 *
	 * @since 2.8.0
	 *
	 * @param string                 $slug   Driver slug, to resolve the driver again in the job.
	 * @param StorageDriverInterface $driver Driver that deleted the file.
	 * @param string                 $path   Relative path.
	 */
	public function queue_purge( string $slug, StorageDriverInterface $driver, string $path ): void {
		if ( ! $driver instanceof EdgePurgeInterface || ! $driver->can_purge() ) {
			return;
		}
		if ( ! $this->pending_purges ) {
			// After StorageCleanupService::flush() (priority 10), which can delete inline on shutdown.
			add_action( 'shutdown', array( $this, 'flush_purges' ), 20 );
		}
		$this->pending_purges[ $slug ][] = ltrim( $path, '/' );
	}

	/**
	 * Queue the collected purges, one job per chunk; purge now only when no scheduler takes the job.
	 *
	 * @since 2.8.0
	 */
	public function flush_purges(): void {
		$pending              = $this->pending_purges;
		$this->pending_purges = array();
		remove_action( 'shutdown', array( $this, 'flush_purges' ), 20 );
		foreach ( $pending as $slug => $paths ) {
			foreach ( \WPMediaVerse\Core\Jobs::pack( array_values( array_unique( $paths ) ) ) as $chunk ) {
				if ( ! \WPMediaVerse\Core\Jobs::async( self::PURGE_HOOK, array( $chunk, (string) $slug ) ) ) {
					$this->purge_edge( $chunk, (string) $slug );
				}
			}
		}
	}

	/**
	 * Clear deleted files' CDN edge copies (the PURGE_HOOK job). A purge the CDN refuses is logged as a warning:
	 * the old links keep working until the edge cache expires them.
	 *
	 * @since 2.8.0
	 *
	 * @param string[] $paths Relative paths.
	 * @param string   $slug  Driver slug that deleted them.
	 */
	public function purge_edge( array $paths, string $slug ): void {
		$driver = CloudOps::resolve_driver( $slug );
		if ( ! $driver instanceof EdgePurgeInterface || ! $driver->can_purge() || ! $paths ) {
			return;
		}
		if ( ! $driver->purge( array_values( array_map( 'strval', $paths ) ) ) ) {
			LoggerService::warning(
				'storage',
				sprintf( 'The CDN did not clear %d deleted file(s); their old links work until the edge cache expires.', count( $paths ) ),
				array(
					'driver' => $slug,
					'paths'  => array_values( $paths ),
				)
			);
		}
	}

	/**
	 * Rows re-pointed inline in this request.
	 *
	 * @var int
	 */
	private static int $relocalized_inline = 0;

	/**
	 * Start the inline count again (tests, long-running workers).
	 *
	 * @return void
	 */
	public static function reset_inline_relocalize(): void {
		self::$relocalized_inline = 0;
	}

	/**
	 * Re-point a media row's URL meta to its local copies.
	 *
	 * Driver-agnostic: walks `file_url`, `thumb_<size>`, sibling `_webp`/
	 * `_avif`, and `original_webp`/`original_avif`. Cloud URLs are rewritten
	 * to local-driver equivalents when the file exists on disk; otherwise
	 * the meta is set to either the canonical original URL (for JPEG
	 * thumbnails — same shape `ensure_fallback_thumbs()` uses) or cleared
	 * (for WebP/AVIF siblings — `<picture>` falls back to the JPEG).
	 *
	 * Used by the privacy-change action handler AND by the
	 * `wp mvs relocalize-private` cleanup command for legacy rows uploaded
	 * before the 1.4.x privacy-change listener shipped.
	 *
	 * @since 1.4.0
	 *
	 * @param int $media_id Media ID.
	 * @return bool True when at least one meta value was changed.
	 */
	public function relocalize_media_urls( int $media_id ): bool {
		$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$file_path = (string) $repo->get_raw( $media_id, 'file_path' );
		// Local-only trees (Pro documents) never reach a cloud driver, so there
		// is no cloud URL to bring home — and rewriting file_url to a
		// uploads/wpmediaverse/ link would point at a file that is not there.
		if ( '' === $file_path || '' !== LocalDriver::local_only_prefix( $file_path ) ) {
			return false;
		}

		$changed      = false;
		$local        = $this->get_local_driver();
		$upload_dir   = wp_upload_dir();
		$wpmv_basedir = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/';
		$wpmv_baseurl = trailingslashit( $upload_dir['baseurl'] ) . 'wpmediaverse/';
		$rel_dir      = dirname( $file_path );
		$rel_prefix   = ( '.' === $rel_dir || '' === $rel_dir ) ? '' : trailingslashit( $rel_dir );

		// file_url — canonical local URL via LocalDriver.
		$desired_file_url = $local->url( $file_path );
		$current_file_url = (string) $repo->get_raw( $media_id, 'file_url' );
		if ( $current_file_url !== $desired_file_url ) {
			$repo->set( $media_id, 'file_url', $desired_file_url );
			$changed = true;
		}

		// thumb_<size> JPEG variants. The local file is at the same basename
		// as the cloud URL but inside `wpmediaverse/{dirname(file_path)}/`.
		foreach ( array( 'large', 'medium', 'thumb' ) as $size ) {
			$key     = 'thumb_' . $size;
			$current = (string) $repo->get_raw( $media_id, $key );
			if ( '' === $current ) {
				continue;
			}
			if ( 0 === strpos( $current, $wpmv_baseurl ) ) {
				continue; // Already local.
			}

			$filename = basename( (string) wp_parse_url( $current, PHP_URL_PATH ) );
			if ( '' === $filename ) {
				continue;
			}

			$local_path = $wpmv_basedir . $rel_prefix . $filename;
			if ( file_exists( $local_path ) ) {
				$repo->set( $media_id, $key, $wpmv_baseurl . $rel_prefix . $filename );
				$changed = true;
			} elseif ( file_exists( $wpmv_basedir . $file_path ) ) {
				// Variant missing locally (rare: cloud-only WebP/AVIF cleanup
				// path) — fall back to the canonical original so the read
				// path serves SOMETHING rather than emitting a stale CDN URL
				// that 403s. ensure_fallback_thumbs() uses the same shape.
				$repo->set( $media_id, $key, $desired_file_url );
				$changed = true;
			}
		}

		// WebP/AVIF siblings: `UploadService` unlinks the local sibling after
		// pushing it to cloud (see `generate_thumbnails()` lines ~946/961).
		// On privacy escalation the bytes are stranded on the cloud bucket,
		// so the only safe action is to clear the meta and let `<picture>`
		// fall back to the JPEG. The next thumbnail regeneration will rewrite.
		foreach ( array( 'large', 'medium', 'thumb' ) as $size ) {
			foreach ( array( '_webp', '_avif' ) as $suffix ) {
				$key     = 'thumb_' . $size . $suffix;
				$current = (string) $repo->get_raw( $media_id, $key );
				if ( '' === $current || 0 === strpos( $current, $wpmv_baseurl ) ) {
					continue;
				}
				$local_path = $wpmv_basedir . $rel_prefix . basename( (string) wp_parse_url( $current, PHP_URL_PATH ) );
				if ( file_exists( $local_path ) ) {
					$repo->set( $media_id, $key, $wpmv_baseurl . $rel_prefix . basename( $local_path ) );
				} else {
					$repo->set( $media_id, $key, '' );
				}
				$changed = true;
			}
		}

		// Original WebP/AVIF: same treatment.
		foreach ( array( 'original_webp', 'original_avif' ) as $key ) {
			$current = (string) $repo->get_raw( $media_id, $key );
			if ( '' === $current || 0 === strpos( $current, $wpmv_baseurl ) ) {
				continue;
			}
			$local_path = $wpmv_basedir . $rel_prefix . basename( (string) wp_parse_url( $current, PHP_URL_PATH ) );
			if ( file_exists( $local_path ) ) {
				$repo->set( $media_id, $key, $wpmv_baseurl . $rel_prefix . basename( $local_path ) );
			} else {
				$repo->set( $media_id, $key, '' );
			}
			$changed = true;
		}

		return $changed;
	}
}
