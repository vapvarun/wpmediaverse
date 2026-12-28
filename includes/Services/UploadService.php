<?php
/**
 * Upload service.
 *
 * Handles file validation, storage, and media record creation in custom tables.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

use WPMediaVerse\Core\MediaTypes;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Handles file uploads, validation, and media post creation.
 */
class UploadService {

	/**
	 * Storage service.
	 *
	 * @var StorageService
	 */
	private $storage;

	/**
	 * Existing media ID when the most recent upload tripped the "warn" duplicate action.
	 * Reset at the start of every handle() call. Consumed by the REST controller
	 * so the response can surface a duplicate notice to the client.
	 *
	 * @var int
	 */
	private $last_duplicate_warning = 0;

	/**
	 * Constructor.
	 *
	 * @param StorageService $storage Storage service instance.
	 */
	public function __construct( StorageService $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Get the existing media ID from the most recent warn-mode duplicate detection.
	 *
	 * @return int Existing media ID, or 0 when no duplicate was detected.
	 */
	public function get_last_duplicate_warning(): int {
		return $this->last_duplicate_warning;
	}

	/**
	 * Decide the privacy an upload is stored with, or refuse it.
	 *
	 * Resolved BEFORE store() because the destination driver depends on it. Moved out of handle() unchanged in 2.7.1
	 * so the length rule holds.
	 *
	 * @since 2.7.1
	 *
	 * @param array<string,mixed> $args handle() args (privacy).
	 * @param int                 $user_id Uploader.
	 * @param bool                $is_dm   True when the server set chat scope.
	 * @return string|WP_Error Privacy level, or a 400 error.
	 */
	private function resolve_privacy( array $args, int $user_id, bool $is_dm ) {
		// Privacy — honour the user's choice only when the admin setting allows
		// it. When mvs_allow_user_privacy is off, every upload is forced to the
		// configured default, so a client cannot bypass the admin control by
		// sending a crafted privacy field directly to the REST API. Resolved
		// BEFORE store() because the destination driver depends on it: private
		// and other restricted media must never leave the local server.
		$allow_user_privacy = PrivacyService::user_may_choose_privacy( $user_id );
		$default_privacy    = \WPMediaVerse\Core\SettingsHelper::get_default_privacy();
		$requested_privacy  = isset( $args['privacy'] ) ? sanitize_text_field( $args['privacy'] ) : '';

		// 'dm' is conversation-scoped media (DM attachments) — a system-level
		// scope set by the messaging flow, not a user privacy preference. It must
		// be honoured even when mvs_allow_user_privacy is off; otherwise DM
		// uploads would be forced to the public default and become viewable by
		// anyone. It is the most restrictive level (participants + owner only),
		// so honouring it can never widen access.
		// The SITE default is not user input and must never break an upload. It
		// comes from an option plus the mvs_default_privacy filter, neither of
		// which is validated, so a bogus stored value or a filter typo would
		// otherwise 400 every upload on the site. It falls back to the tightest
		// level instead - the same call Pro's document sanitizer makes.
		if ( ! in_array( $default_privacy, PrivacyService::supported_levels(), true ) ) {
			$default_privacy = 'private';
		}

		if ( 'dm' === $requested_privacy && ! $is_dm ) { // Fail closed: chat scope is set by the server, not the client.
			return new WP_Error( 'mvs_invalid_privacy', __( 'Chat attachments are uploaded through the messages route.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		if ( 'dm' === $requested_privacy ) {
			$privacy = 'dm';
		} elseif ( $allow_user_privacy && '' !== $requested_privacy ) {
			$privacy = $requested_privacy;
		} else {
			$privacy = $default_privacy;
		}
		// Reject unknown privacy values so a typo or hostile input cannot slip
		// through. The vocabulary is PrivacyService's, not a second copy here —
		// the copy was the bug on the update route, which had no list at all.
		//
		// FAIL CLOSED, not to the site default. Substituting the default meant an
		// unrecognised level was stored as whatever the site publishes with -
		// usually 'public' - so a safety field guessed toward the most open
		// setting and said nothing. Pro already states the principle for exactly
		// this decision, in Sanitizers::sanitize_documents_default_privacy():
		// "Falls back to the tightest value, not the nearest one: guessing wrong
		// here publishes a file somebody expected to be private."
		//
		// The update route (MediaController::update_item) has always answered a
		// bad level with a 400 rather than guessing. Create now matches it: a
		// client sending a level this site does not support has a bug, and the
		// honest answer is to say so, not to publish.
		if ( ! in_array( $privacy, PrivacyService::supported_levels(), true ) ) {
			// Only ever reached for a level the CLIENT sent - the site default is
			// already sanitised above - so answering 400 blames the right party.
			return new \WP_Error(
				'mvs_privacy_unsupported',
				__( 'That privacy level is not available on this site.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		return $privacy;
	}

	/**
	 * Handle a file upload.
	 *
	 * @param array $file    $_FILES array element (tmp_name, name, size, type).
	 * @param int   $user_id Uploading user ID.
	 * @param array $args    Optional. title, privacy, description.
	 * @return int|WP_Error Media post ID on success.
	 */
	public function handle( array $file, int $user_id, array $args = array() ) {
		// Reset the duplicate warning flag at the start of every call.
		$this->last_duplicate_warning = 0;

		// Chat scope is set by the messaging flow through a server-side flag, never by the client's privacy field.
		$is_dm = ! empty( $args['_dm_context'] );

		$mvs_refusal = $this->host_refusal( $file, $user_id, $args );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		$mime   = $this->admit( $file, $user_id, $is_dm );
		$normal = is_wp_error( $mime ) ? $mime : HeicConverter::normalise( $file, $mime );
		if ( is_wp_error( $normal ) ) {
			return $normal;
		}
		list( $file, $mime ) = $normal;

		// Measured on the server (not client-reported); admit() already refused an oversized file.
		$actual_size = filesize( $file['tmp_name'] );

		// Compute SHA-256 hash.
		$hash = hash_file( 'sha256', $file['tmp_name'] );

		// Duplicate detection.
		$duplicate_action = get_option( 'mvs_duplicate_action', 'warn' );
		if ( 'allow' !== $duplicate_action && ! $is_dm ) {
			$existing = $this->find_by_hash( $hash, $user_id );
			if ( $existing ) {
				if ( 'skip' === $duplicate_action ) {
					return new WP_Error(
						'mvs_duplicate',
						__( 'This file has already been uploaded.', 'wpmediaverse' ),
						array(
							'status'            => 409,
							'existing_media_id' => $existing,
						)
					);
				}
				// 'warn' — upload proceeds, but record the existing ID so the
				// REST response can surface a warning via $upload_service->get_last_duplicate_warning().
				$this->last_duplicate_warning = (int) $existing;
			}
		}

		// Normalise orientation BEFORE anything reads or rewrites the pixels.
		// Everything downstream — the EXIF strip below, the watermark stamp,
		// the optimiser, the WebP/AVIF siblings, generate_thumbnails() and the
		// getimagesize() that records width/height — assumes the bytes are
		// already upright, so this has to happen first or each of them bakes
		// the rotation in differently.
		$this->apply_exif_orientation( $file['tmp_name'], $mime );

		// Strip GPS (nothing is kept). A file no decoder can clean comes back empty: refuse it, never store it with its location.
		if ( get_option( 'mvs_strip_exif', true ) && $this->is_image( $mime ) ) {
			$this->strip_exif( $file['tmp_name'] );
		}
		$refused = $this->is_image( $mime ) ? ImageMetadataStripper::refusal( $file['tmp_name'], $mime ) : null;
		if ( $refused ) {
			return $refused;
		}

		// MP4/MOV with its index at the end: move it to the front so playback starts before the whole
		// file arrives, even where a host cache keeps Range requests from PHP. Pure PHP, no ffmpeg.
		Mp4Faststart::apply( $file['tmp_name'], $mime );

		// Determine media type from MIME.
		$media_type = $this->get_media_type( $mime );

		/**
		 * Filters the upload arguments before processing.
		 *
		 * The storage limit (StorageLimitService) refuses here, as can any
		 * add-on. Return a WP_Error to reject.
		 *
		 * @since 1.0.0
		 *
		 * @param array $upload_args {
		 *     @type string $mime       Detected MIME type.
		 *     @type string $media_type High-level type (image|video|audio|document).
		 *     @type int    $file_size  File size in bytes.
		 *     @type string $file_name  Original file name.
		 *     @type string $context    Optional. 'replace' when an existing item's
		 *                              file is being swapped, in which case
		 *                              `file_size` is the byte DELTA and no new
		 *                              item is created - consumers must not apply
		 *                              per-item caps. Absent on a fresh upload.
		 * }
		 * @param int $user_id Uploading user ID.
		 */
		$upload_args = apply_filters(
			'mvs_upload_args',
			array(
				'mime'       => $mime,
				'media_type' => $media_type,
				'file_size'  => $actual_size,
				'file_name'  => $file['name'],
			),
			$user_id
		);

		if ( is_wp_error( $upload_args ) ) {
			return $upload_args;
		}

		// Generate storage path.
		/**
		 * Filters the upload destination subdirectory.
		 *
		 * @since 1.0.0
		 *
		 * @param string $subdir    Subdirectory path (default: Y/m date format).
		 * @param int    $user_id   Uploading user ID.
		 * @param string $media_type Media type (image|video|audio|document).
		 */
		$dest_subdir = apply_filters( 'mvs_upload_directory', gmdate( 'Y/m' ), $user_id, $media_type );

		// Filename strategy — controlled by `mvs_filename_strategy` setting.
		// Fresh installs default to `hashed` (security + storage robustness);
		// upgrade installs default to `original_sanitized` (preserves prior
		// behaviour). Existing on-disk files are NEVER renamed.
		$filename_pick = FilenameStrategy::pick(
			(string) $file['name'],
			wp_upload_dir()['basedir'] . '/wpmediaverse/' . $dest_subdir,
			$user_id
		);
		$filename      = $filename_pick['stored'];
		$dest_path     = $dest_subdir . '/' . $filename;

		// Image optimization pass — runs on the temp file BEFORE store() so
		// cloud drivers receive the optimized bytes (no double upload). Also
		// dispatches the `mvs_optimize_image` filter so external compressors
		// (EWWW/Imagify/Smush/ShortPixel) can hook in. See spec:
		// docs/architecture/specs/2026-05-17-image-optimization-pipeline.md.
		// $hash above (line 123) intentionally stays pre-optimization — dup
		// detection should match on the user's source, not on the post-encode
		// bytes which can differ run-to-run on already-optimized inputs.
		$webp_local   = null;
		$avif_local   = null;
		$bytes_before = (int) $actual_size;
		if ( 0 === strpos( $mime, 'image/' ) ) {
			// Admin watermark: stamped into the ORIGINAL in place, before
			// optimization, so every derivative (webp/avif/thumbnails) inherits it
			// from a single draw. WatermarkService::stamp_new_upload() owns the
			// image guard, the scope check, the filter, and the fail-open log —
			// it is the one place the stamp is fired from. `$hash` above stays
			// pre-stamp on purpose: dup detection matches the user's source.
			$watermark = \WPMediaVerse\Core\Plugin::container()->get( 'watermark' );
			if ( $watermark->stamp_new_upload( $file['tmp_name'], $mime, $user_id ) ) {
				// The stamp rewrote the file in place. Re-measure so the optimizer
				// below records its before/after byte counts against the real size.
				clearstatcache( true, $file['tmp_name'] );
				$actual_size  = (int) filesize( $file['tmp_name'] );
				$bytes_before = (int) $actual_size;
			}

			$image_opt   = \WPMediaVerse\Core\Plugin::container()->get( 'image_optimization' );
			$opt_context = array(
				'media_id' => 0, // not yet assigned — set after media insert.
				'variant'  => 'original',
				'mime'     => $mime,
				'user_id'  => $user_id,
			);
			$image_opt->optimize( $file['tmp_name'], $opt_context );
			clearstatcache( true, $file['tmp_name'] );
			$actual_size = (int) filesize( $file['tmp_name'] );
			$webp_local  = $image_opt->emit_webp_sibling( $file['tmp_name'], $opt_context );
			$avif_local  = $image_opt->emit_avif_sibling( $file['tmp_name'], $opt_context );
		}

		$privacy = $this->resolve_privacy( $args, $user_id, $is_dm );
		if ( is_wp_error( $privacy ) ) {
			return $privacy;
		}

		// WHICH DRIVE this lands on. Resolved BEFORE the file is stored so a
		// refusal below costs nothing to undo.
		list( $mvs_drive_type, $mvs_drive_id ) = PrivacyService::resolve_drive_for_user( $user_id, $args );

		// `space` means "the members of the Space this lives on". On a personal
		// drive there is no such Space, so the level cannot be honoured — and an
		// accepted-then-ignored level is the defect this card exists for
		// Say no instead of storing a value that will
		// silently read as private forever.
		if ( 'space' === $privacy && ( 'user' === $mvs_drive_type || $mvs_drive_id <= 0 ) ) {
			return new WP_Error(
				'mvs_privacy_space_requires_drive',
				__( 'This media is not in a Space, so it cannot be limited to a Space\'s members.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		// Store LOCALLY first, always — the cloud copy is queued, not awaited.
		//
		// Pushing to the cloud on the request path cost the member ~7.7s and six
		// extra HTTP round trips per upload (measured 2026-08-31 on a 2000x1500
		// JPEG: 11.7s with a cloud driver vs 4.0s local). Uploads also run one
		// after another, so five photos meant roughly a minute of staring at
		// "Uploading 5 files...", with no way to tell a slow upload from a dead
		// one. None of that work has to happen before the member sees their own
		// photo: the bytes are on disk and servable the moment this returns.
		//
		// Nothing downstream needs to know the file is "not yet on cloud".
		// get_driver_for_location() already resolves a media's driver from the
		// host of its recorded file_url, so the URL IS the sync flag — when the
		// queued job finishes and rewrites the URLs, serving flips to the CDN on
		// its own. Until then (or forever, if the cloud is misconfigured or
		// down) the local file serves correctly.
		$target_driver = $this->storage->get_driver_for_privacy( $privacy );
		$local_driver  = $this->storage->get_local_driver();

		// get_local_driver() hands back a NEW instance each call, so compare by
		// class rather than identity — `$a !== $b` is true even when both are
		// local, which would queue a pointless local-to-local migration.
		$defer_cloud = get_class( $target_driver ) !== get_class( $local_driver );

		$driver = $local_driver;
		$stored = $driver->store( $file['tmp_name'], $dest_path );

		if ( ! $stored ) {
			LoggerService::error(
				'upload',
				'Storage write failed',
				array(
					'path'    => $dest_path,
					'user_id' => $user_id,
				)
			);
			return new WP_Error(
				'mvs_storage_failed',
				__( 'Failed to store the uploaded file.', 'wpmediaverse' ),
				array( 'status' => 500 )
			);
		}

		// Store the WebP sibling, if optimization produced one. Same dir as
		// the original, same basename, .webp extension. Failure here is non
		// fatal — original is already stored, we just won't have a WebP URL.
		$webp_url  = '';
		$webp_dest = '';
		if ( null !== $webp_local && file_exists( $webp_local ) ) {
			$webp_dest = dirname( $dest_path ) . '/' . pathinfo( $dest_path, PATHINFO_FILENAME ) . '.webp';
			if ( $driver->store( $webp_local, $webp_dest ) ) {
				$webp_url = (string) $driver->url( $webp_dest );
			} else {
				$webp_dest = '';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $webp_local );
		}

		// AVIF sibling — same pattern, gated on the mvs_generate_avif setting
		// (default off). Failure is non-fatal.
		$avif_url  = '';
		$avif_dest = '';
		if ( null !== $avif_local && file_exists( $avif_local ) ) {
			$avif_dest = dirname( $dest_path ) . '/' . pathinfo( $dest_path, PATHINFO_FILENAME ) . '.avif';
			if ( $driver->store( $avif_local, $avif_dest ) ) {
				$avif_url = (string) $driver->url( $avif_dest );
			} else {
				$avif_dest = '';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $avif_local );
		}

		$file_url = $driver->url( $dest_path );

		$title = ! empty( $args['title'] ) ? \WPMediaVerse\Core\TemplateHelpers::title_to_save( $args['title'] ) : FilenameStrategy::title_from( (string) $file['name'] );

		// Determine status. MediaVerse is a community/engagement platform: any
		// logged-in member's upload publishes immediately by default.
		$status = 'publish';
		if ( ! empty( $args['status'] ) && in_array( $args['status'], array( 'draft', 'publish', 'story' ), true ) ) {
			$status = $args['status'];
		}

		/**
		 * Filter: hold ALL new uploads for manual moderation before they go live.
		 *
		 * Default false - members publish immediately (the engagement-first
		 * default for this community platform; the only standing limit on a
		 * member is their Pro storage/upload quota). A site running a curated
		 * community returns true to hold every new upload as draft +
		 * moderation_status=pending, where it appears in the moderation queue for
		 * an admin/moderator to approve. This is a deliberate, site-wide opt-in,
		 * NOT the default flow. Reactive moderation of
		 * reported content (community-guideline violations) is separate and
		 * always available via the reports + moderation queue.
		 *
		 * @since 1.6.0
		 *
		 * @param bool $hold    Whether to hold uploads for pre-moderation. Default false.
		 * @param int  $user_id Uploading user ID.
		 */
		$held_for_moderation = (bool) apply_filters( 'mvs_hold_uploads_for_moderation', false, $user_id );
		$moderation_status   = 'approved';
		if ( $held_for_moderation ) {
			$status            = 'story' === $status ? 'story' : 'draft'; // A held story stays out of listings as a story.
			$moderation_status = 'pending';
		}

		// No scheduled publishing: the old publish_at branch stored a 'scheduled'
		// row that nothing ever published. An importer may pass the source time.
		$created_at = \WPMediaVerse\Core\Dates::resolve_backdate( isset( $args['created_at'] ) ? (string) $args['created_at'] : null ) ?? current_time( 'mysql', true );

		$description = ! empty( $args['description'] ) ? \WPMediaVerse\Core\TemplateHelpers::description_to_save( $args['description'] ) : '';

		/**
		 * Fires just before the media record is created.
		 *
		 * @since 1.0.0
		 */
		do_action( 'mvs_before_media_insert' );

		// Insert directly into mvs_media_index — the authoritative media record.
		$media_id = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => $title,
				'description'       => $description,
				'post_author'       => $user_id,
				'status'            => $status,
				'media_type'        => $media_type,
				'privacy'           => $privacy,
				'moderation_status' => $moderation_status,
				'file_url'          => $file_url,
				'file_path'         => $dest_path,
				'file_type'         => $mime,
				'file_size'         => (int) $actual_size,
				'file_hash'         => $hash,
				'created_at'        => $created_at,
				'drive_type'        => $mvs_drive_type,
				'drive_id'          => $mvs_drive_id,
			)
		);

		if ( ! $media_id ) {
			$driver->delete( $dest_path );
			LoggerService::error( 'upload', 'Database insert failed', array( 'user_id' => $user_id ) );
			return new WP_Error(
				'mvs_insert_failed',
				__( 'Failed to create media record.', 'wpmediaverse' ),
				array( 'status' => 500 )
			);
		}

		// Persist optimization outcome on the media row. Done here (after the
		// media insert) because the meta keys need a media_id. The original
		// optimization itself already ran on the temp file pre-store().
		// URL meta is the legacy shape (kept populated for ≥2 release
		// backcompat per the Production Rules deprecation policy); the new
		// `_path` keys are driver-agnostic and what the read side prefers.
		if ( '' !== $avif_url ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set(
				$media_id,
				\WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_AVIF,
				$avif_url
			);
		}
		if ( '' !== $avif_dest ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set(
				$media_id,
				\WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_AVIF_PATH,
				$avif_dest
			);
		}

		if ( '' !== $webp_url ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set(
				$media_id,
				\WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP,
				$webp_url
			);
		}
		if ( '' !== $webp_dest ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set(
				$media_id,
				\WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP_PATH,
				$webp_dest
			);
		}
		if ( 0 === strpos( $mime, 'image/' ) ) {
			$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_OPTIMIZED_AT, time() );
			$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_BYTES_BEFORE, $bytes_before );
			$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_BYTES_AFTER, (int) $actual_size );
		}

		// Preserve the user-facing filename for display + Content-Disposition
		// when the strategy hashed the on-disk name. Old uploads (pre-1.2.1
		// or strategy=original_sanitized) skip this — readers fall back to
		// file_path basename when the meta is absent.
		if ( 'hashed' === $filename_pick['strategy'] && '' !== $filename_pick['original'] ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set(
				$media_id,
				'original_filename',
				$filename_pick['original']
			);
		}

		// Ensure a local copy of the source exists at the canonical uploads
		// path before metadata extraction + thumbnail generation. Cloud
		// storage drivers (BunnyCDN, S3) push the original to the CDN via
		// $driver->store() and may not retain a local copy — without this
		// guard, generate_thumbnails() finds no source file and the row
		// ends up with no thumb_* meta, no thumb_*_webp, and no dimensions.
		// The local copy is whatever the temp file holds at this point
		// (post-optimization, post-WebP-emit), so the thumb pipeline reads
		// the optimized bytes. cleanup-local CLI removes these locals later
		// if the admin opts in.
		$upload_dir   = wp_upload_dir();
		$local_source = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/' . $dest_path;
		if ( ! file_exists( $local_source ) && file_exists( $file['tmp_name'] ) ) {
			wp_mkdir_p( dirname( $local_source ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			@copy( $file['tmp_name'], $local_source );
		}

		// Run the shared post-store processing pipeline: metadata extraction,
		// thumbnail generation (+ video poster / audio cover art), and WebP/AVIF
		// variant production. Delegated to process_stored_file() so the replace
		// endpoint can reuse the identical pipeline without duplicating logic.
		$this->process_stored_file( $media_id, $dest_path, $media_type, $mime );

		// Initialize stats row — fresh upload only; replace must NOT reset counts.
		$this->init_stats( $media_id );

		// Hand the cloud copy to the queue only now: the sizes and WebP/AVIF siblings exist, so the job
		// moves the whole set. Queued before them, a runner that claimed it straight away (server cron, a
		// busy site) moved the original alone, flipped file_url to the CDN mid-upload and left the original's
		// WebP behind. Fire-and-forget: a failure to ENQUEUE never fails an upload that has already
		// succeeded; if Action Scheduler is absent the media stays local, which is a working state.
		if ( $defer_cloud && $this->storage->is_cloud_eligible( $media_id ) ) {
			self::queue_cloud_sync( $media_id );
		}

		// Carousel / gallery-post membership, recorded BEFORE mvs_media_uploaded
		// fires. Written by the REST controller *after* the upload
		// call returned, it would leave every listener — the BuddyPress activity
		// recorder above all — seeing a media item that does not yet know it belongs
		// to a group, and a 3-image carousel would produce 3 separate activity
		// entries instead of one.
		$media_group = isset( $args['media_group'] ) ? sanitize_text_field( (string) $args['media_group'] ) : '';
		if ( '' !== $media_group ) {
			$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$repo->set( $media_id, 'media_group', $media_group );
			$group_position = isset( $args['group_position'] ) ? absint( $args['group_position'] ) : 0;
			$repo->set( $media_id, 'group_position', $group_position );
			if ( 0 === $group_position ) {
				$repo->set( $media_id, 'group_cover', 1 );
			}
		}

		// is_first is computed once per upload — cheap COUNT, gates "first upload" badges
		// in gamification/notification adapters without forcing every listener to repeat the query.
		$is_first_upload = 1 === \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->count_by_author( $user_id );

		if ( 'dm' === $privacy ) {
			// A chat attachment is not an upload: no feed, points, streaks, AI,
			// captions or export, as in any messenger. Only the storage count moves.
			\WPMediaVerse\Core\Plugin::container()->get( 'storage_limit' )->forget_usage( $user_id );
			return $media_id;
		}
		/**
		 * Fires after a media file has been uploaded and processed.
		 *
		 * Positional args 3 + 4 ($user_id, $media_type) were added in 1.2.3 so
		 * gamification / activity-feed / external adapters can receive the actor
		 * and media-type directly instead of looking them up. Existing listeners
		 * registered with accepted_args=1 or =2 continue to work unchanged.
		 *
		 * @since 1.0.0
		 * @since 1.2.3 Added $user_id and $media_type positional args, and
		 *              user_id/is_first/mime keys on $file_data.
		 *
		 * @param int    $media_id   The created media post ID.
		 * @param array  $file_data  File metadata. Keys: file_url, file_path,
		 *                           file_size, file_type, file_hash, media_type,
		 *                           privacy, mime, user_id, is_first.
		 * @param int    $user_id    Uploader user ID.
		 * @param string $media_type Resolved media type ('photo' | 'video' | 'audio' | 'document').
		 */
		do_action(
			'mvs_media_uploaded',
			$media_id,
			array(
				'file_url'   => $file_url,
				'file_path'  => $dest_path,
				'file_size'  => $actual_size,
				'file_type'  => $mime,
				'file_hash'  => $hash,
				'media_type' => $media_type,
				'privacy'    => $privacy,
				'mime'       => $mime,
				'user_id'    => $user_id,
				'is_first'   => $is_first_upload,
			),
			$user_id,
			$media_type
		);

		return $media_id;
	}

	/**
	 * Run the post-store processing pipeline for a stored media file.
	 *
	 * This is the shared tail that runs identically for a fresh upload
	 * (handle()) and for a file replacement (MediaController::replace_file()).
	 * It covers:
	 *   - Local-source guarantee for cloud drivers (so WP_Image_Editor can open
	 *     the file regardless of which storage driver is active).
	 *   - Metadata extraction: dimensions / duration / codec via
	 *     extract_and_store_metadata(), which internally calls generate_thumbnails()
	 *     for images and generate_video_poster_thumbnails() for video/audio.
	 *
	 * What is intentionally EXCLUDED here (caller's responsibility):
	 *   - Image optimization + WebP/AVIF variant emit — those run on the temp
	 *     file BEFORE store(), so they must stay in handle() / replace_file().
	 *   - init_stats() — must only fire on a fresh upload, never on replace.
	 *   - mvs_media_uploaded / mvs_media_replaced — callers fire their own hook
	 *     so each context carries the right semantic (quota increment vs. regen).
	 *
	 * @since 1.7.1
	 *
	 * @param int    $media_id   Media ID (must already exist in mvs_media_index).
	 * @param string $dest_path  Relative storage path (e.g. "2026/06/abc.jpg"),
	 *                           as stored in the file_path column.
	 * @param string $media_type High-level type: 'image' | 'video' | 'audio' | 'document'.
	 * @param string $mime       Detected MIME type (e.g. "image/jpeg").
	 */
	public function process_stored_file( int $media_id, string $dest_path, string $media_type, string $mime ): void {
		$driver = $this->storage->get_driver_for_privacy(
			(string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'privacy' ) ?: 'public'
		);

		// Ensure a local working copy exists so metadata extraction and thumbnail
		// generation can open the file via WP_Image_Editor / wp_read_video_metadata,
		// neither of which supports remote URIs. Cloud drivers push bytes to the CDN
		// during store() and do not keep a local copy; this guard compensates.
		$upload_dir   = wp_upload_dir();
		$local_source = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/' . $dest_path;
		if ( ! file_exists( $local_source ) ) {
			$remote_path = $driver->get_full_path( $dest_path );
			if ( $remote_path && file_exists( $remote_path ) ) {
				wp_mkdir_p( dirname( $local_source ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
				@copy( $remote_path, $local_source );
			}
		}

		// Prefer the guaranteed local copy; fall back to whatever the driver
		// considers its full path (works on local-only installs).
		$meta_source_path = file_exists( $local_source ) ? $local_source : $driver->get_full_path( $dest_path );

		// Extract dimensions / duration / codec and run the thumbnail pipeline
		// (images → generate_thumbnails(); video → generate_video_poster_thumbnails();
		// audio → embedded-art thumbnail).
		$this->extract_and_store_metadata( $media_id, $meta_source_path, $media_type, $mime );
	}

	/**
	 * Pull an external source file into the WPMediaVerse library as a RELATIVE
	 * path and run the canonical variant pipeline — the single entry point for
	 * bringing outside files (plugin-migration imports, storage repair) into MVS
	 * storage so they serve, migrate, and clean up exactly like an upload.
	 *
	 * Every row in `mvs_media_index` MUST reference its file by a path relative
	 * to `uploads/wpmediaverse/`; the local driver resolves `base_dir . file_path`
	 * and the migrate/cleanup flows assume relative paths. An absolute path (what
	 * `get_attached_file()` returns) resolves nowhere and 404s.
	 *
	 * Routing: the file is stored on the SAME driver an upload of this privacy
	 * would use (`get_driver_for_privacy()` — public + active cloud → cloud;
	 * private/restricted, or local driver → local). The variant pipeline follows
	 * the identical routing, so the original AND every variant land together and
	 * `get_driver_for_location()` resolves them all from one place (no split).
	 *
	 * Placement: a source already under `uploads/wpmediaverse/` keeps its
	 * existing relative location; anything else is copied under
	 * `imported/YYYY/MM/`. The source file is only ever read (copied), never
	 * moved or deleted — the caller's original (e.g. a WP attachment owned by
	 * another plugin) is left intact.
	 *
	 * @since 1.8.0
	 *
	 * @param int    $media_id    Media id (the row must already exist).
	 * @param string $source_path Absolute path to the source file on disk.
	 * @param string $media_type  High-level type: image|video|audio|document.
	 * @param string $mime        Detected MIME type.
	 * @return string Relative dest path on success, '' on failure.
	 */
	public function sideload_external_file( int $media_id, string $source_path, string $media_type, string $mime ): string {
		if ( '' === $source_path || ! file_exists( $source_path ) ) {
			return '';
		}

		$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$wpmv_base = trailingslashit( (string) ( wp_upload_dir()['basedir'] ?? '' ) ) . 'wpmediaverse/';
		$privacy   = (string) $repo->get_raw( $media_id, 'privacy' );
		$privacy   = '' !== $privacy ? $privacy : 'public';

		// Thumbnails follow the ORIGINAL's current location, not the privacy
		// level's eventual destination. Resolving by privacy pushed all six
		// rungs to the cloud one blocking round trip at a time — measured at
		// ~7.6s of the upload request — while the original they are derived
		// from was still sitting on local disk, leaving one media split across
		// two tiers until the deferred sync caught up.
		//
		// get_driver_for_location() reads the recorded file_url's host, so
		// thumbnails land beside the original: local now, cloud after the
		// queued CloudOps::migrate_one() moves the set and rewrites the URLs
		// (it calls refresh_variant_urls(), so the rungs are carried too).
		$driver = $this->storage->get_driver_for_location( $media_id );

		// Reuse the existing relative location when the source already lives
		// under wpmediaverse/ (e.g. a row whose file_path was stored absolute but
		// points inside the library); otherwise place it under imported/YYYY/MM/.
		$real_src  = realpath( $source_path );
		$real_base = realpath( $wpmv_base );
		if ( $real_src && $real_base && 0 === strpos( $real_src, trailingslashit( $real_base ) ) ) {
			$dest_path = ltrim( substr( $real_src, strlen( trailingslashit( $real_base ) ) ), '/' );
		} else {
			$subdir = 'imported/' . gmdate( 'Y/m' );
			if ( ! wp_mkdir_p( $wpmv_base . $subdir ) ) {
				return '';
			}
			// Random stem, like every upload: '<media_id>-<original name>' was
			// guessable, which matters now media can be served without /serve.
			$import_ext = strtolower( (string) pathinfo( $source_path, PATHINFO_EXTENSION ) );
			$dest_path  = $subdir . '/' . bin2hex( random_bytes( 8 ) ) . ( '' !== $import_ext ? '.' . sanitize_key( $import_ext ) : '' );
		}

		$local_full = $wpmv_base . $dest_path;

		// Store to the privacy-routed driver. Skip ONLY a local copy-onto-self
		// (source already IS the local dest) — copying a file onto itself can
		// truncate it. A cloud driver always uploads (source local, dest remote).
		$skip_store = ( $driver instanceof LocalDriver ) && $real_src && ( $real_src === realpath( $local_full ) );
		if ( ! $skip_store && ! $driver->store( $source_path, $dest_path ) ) {
			return '';
		}

		// Cloud store() keeps no local copy, but variant/metadata generation must
		// read the file locally. Stage a working copy from the source we hold.
		if ( ! file_exists( $local_full ) ) {
			wp_mkdir_p( dirname( $local_full ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- staging a local working copy for metadata extraction; WP_Filesystem isn't initialized in this CLI/admin-batch path.
			@copy( $source_path, $local_full );
		}

		$repo->set( $media_id, 'file_path', $dest_path );
		$repo->set( $media_id, 'file_url', $driver->url( $dest_path ) );
		// Downloads name the file from original_filename; keep the source's name
		// now that the stored one is random (never overwrite one already set).
		if ( '' === (string) $repo->get_raw( $media_id, 'original_filename' ) ) {
			$repo->set( $media_id, 'original_filename', sanitize_file_name( basename( $source_path ) ) );
		}
		$this->process_stored_file( $media_id, $dest_path, $media_type, $mime );

		return $dest_path;
	}

	/**
	 * Get allowed MIME types (public accessor for other controllers).
	 *
	 * @return string[]
	 */
	public function get_allowed_types_public(): array {
		return $this->get_allowed_types();
	}

	/**
	 * Resolve the high-level media type for a MIME (public accessor).
	 *
	 * @since 1.6.0
	 *
	 * @param string $mime MIME type.
	 * @return string 'image' | 'video' | 'audio', or '' when the MIME is unrecognised.
	 */
	public function get_media_type_public( string $mime ): string {
		return $this->get_media_type( $mime );
	}

	/**
	 * Refuse an empty file with its own message (an empty file has no detectable type, so it would
	 * otherwise be called "not supported"). One check for a new upload and for replace.
	 *
	 * @param array<string,mixed> $file Uploaded file ($_FILES shape).
	 * @return WP_Error|null Refusal, or null to proceed.
	 */
	public function reject_empty_file( array $file ): ?WP_Error {
		// An empty file has no detectable MIME, so without this it is refused as
		// "This file type is not supported" - untrue, and unactionable for the
		// usual cause: an interrupted or failed file selection. `false` (missing
		// temp file) deliberately falls through to the existing handling.
		if ( 0 === @filesize( $file['tmp_name'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error(
				'mvs_empty_file',
				__( 'That file is empty. Try selecting it again.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * The ONE type check for any file going in (new upload, replace, chat): refused outright, or not on the
	 * owner's list (chat uses its own list).
	 *
	 * @param string $mime    Detected MIME type.
	 * @param int    $user_id Acting user, for the log.
	 * @param bool   $is_dm   True for a chat attachment.
	 * @return WP_Error|null Refusal, or null to proceed.
	 */
	public function reject_disallowed_type( string $mime, int $user_id, bool $is_dm = false ): ?WP_Error {
		// Hard guard: PDF and unrecognised uploads are refused (owner decision). This is the real enforcement — it fires even
		// when a legacy site still has `application/pdf` in its stored
		// `mvs_allowed_file_types` option (1.2.3 dropped it from the default but
		// did not strip it from existing installs) or when the
		// `mvs_allowed_file_types` filter re-adds it. The read/display side
		// (pdf-viewer block, legacy_document rows, /serve content-type
		// whitelist) is intentionally left intact so historical PDF media keeps
		// rendering. We only block NEW uploads here.
		$allowed     = $is_dm ? \WPMediaVerse\Messaging\MessagingController::allowed_attachment_types() : $this->get_allowed_types();
		$mvs_refusal = $this->reject_unsupported_mime( $mime );
		if ( $mvs_refusal ) {
			LoggerService::error(
				'upload',
				'Unsupported upload rejected',
				array(
					'mime'    => $mime,
					'code'    => $mvs_refusal->get_error_code(),
					'user_id' => $user_id,
				)
			);
			return $mvs_refusal;
		}

		// A sound-only WebM (a browser recording) is the owner's WebM choice, as it was before it was told apart from video.
		$listed = in_array( $mime, $allowed, true ) || ( 'audio/webm' === $mime && in_array( 'video/webm', $allowed, true ) );
		if ( ! $listed ) {
			LoggerService::error(
				'upload',
				'Invalid file type rejected',
				array(
					'mime'    => $mime,
					'user_id' => $user_id,
				)
			);
			return new WP_Error(
				'mvs_invalid_type',
				__( 'This file type is not allowed.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * Extensions a server could run or obey. Refused anywhere in a name (image.php.jpg too), whatever the bytes are.
	 */
	public const BLOCKED_EXTENSIONS = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phar', 'cgi', 'pl', 'py', 'jsp', 'asp', 'aspx', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com', 'htaccess', 'htpasswd' );

	/**
	 * The one extension check, for every door that takes a file (upload, replace, Pro documents). Runs before any
	 * step rewrites the file.
	 *
	 * @param string $name File name as the browser sent it.
	 * @return WP_Error|null Refusal, or null to proceed.
	 */
	public static function reject_blocked_extension( string $name ): ?WP_Error {
		$parts = array_map( 'strtolower', array_slice( explode( '.', $name ), 1 ) );
		if ( ! array_intersect( $parts, self::BLOCKED_EXTENSIONS ) ) {
			return null;
		}
		return new WP_Error( 'mvs_blocked_extension', __( 'This file extension is not allowed.', 'wpmediaverse' ), array( 'status' => 400 ) );
	}

	/**
	 * The one reading of PHP's upload outcome, for every door that takes a file. A body over post_max_size reaches
	 * PHP with no file at all, so a missing file on such a request is "too big", not "no file".
	 *
	 * @param array<string,mixed>|null $file Uploaded file ($_FILES shape), or null when none arrived.
	 * @return WP_Error|null Refusal, or null when a file arrived whole.
	 */
	public static function reject_upload_error( ?array $file ): ?WP_Error {
		$error   = $file ? (int) ( $file['error'] ?? UPLOAD_ERR_OK ) : UPLOAD_ERR_NO_FILE;
		$post    = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) : 0;
		$length  = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		$too_big = in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) || ( ! $file && $post > 0 && $length > $post );
		if ( $too_big ) {
			return new WP_Error(
				'mvs_upload_error',
				/* translators: %s: the server's maximum upload size, e.g. 2 MB. */
				sprintf( __( 'This file is larger than the server allows (%s). Choose a smaller file.', 'wpmediaverse' ), size_format( wp_max_upload_size() ) ),
				array( 'status' => 413 )
			);
		}
		if ( ! $file || ( UPLOAD_ERR_OK === $error && empty( $file['tmp_name'] ) ) ) {
			return new WP_Error( 'mvs_no_file', __( 'No file was uploaded.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}
		if ( UPLOAD_ERR_PARTIAL === $error || UPLOAD_ERR_NO_FILE === $error ) {
			return new WP_Error( 'mvs_upload_error', __( 'The upload was interrupted. Please try again.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}
		if ( UPLOAD_ERR_OK !== $error ) {
			return new WP_Error( 'mvs_upload_error', __( 'File upload error.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * The ONE admission check for a new file: not empty, a type the owner allows (chat has its own list),
	 * and not over the size limit. Returns the detected MIME, or the refusal to hand back unchanged.
	 *
	 * @param array<string,mixed> $file    Uploaded file ($_FILES shape).
	 * @param int                 $user_id Uploading user.
	 * @param bool                $is_dm   True for a chat attachment (server-set, never client input).
	 * @return string|WP_Error Detected MIME type, or the error.
	 */
	private function admit( array $file, int $user_id, bool $is_dm ) {
		$mvs_refusal = self::reject_blocked_extension( (string) ( $file['name'] ?? '' ) ) ?? $this->reject_empty_file( $file );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		// Validate MIME type. A chat attachment ('dm', conversation-scoped) follows
		// the message rules, not the media library's.
		// Chat scope is set by the messaging flow through a server-side flag, never by the client's privacy field:
		// a member who sent privacy=dm to POST /media used to swap the owner's type list and size limit for the
		// chat ones.
		$mime = $this->detect_mime( $file['tmp_name'], (string) ( $file['name'] ?? '' ) );

		$mvs_refusal = $this->reject_disallowed_type( $mime, $user_id, $is_dm );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		// Check file size using server-side measurement (not client-reported).
		// One reader for the limit, shared with Pro's document ingest.
		$actual_size = filesize( $file['tmp_name'] );
		$mvs_refusal = $is_dm ? null : $this->reject_oversized_file( $actual_size, $user_id );
		if ( $is_dm && ( false === $actual_size || $actual_size > \WPMediaVerse\Messaging\MessagingController::max_attachment_size() ) ) {
			$mvs_refusal = new WP_Error( 'mvs_file_too_large', \WPMediaVerse\Messaging\MessagingController::attachment_too_large_message(), array( 'status' => 400 ) );
		}
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		if ( 0 === strpos( $mime, 'image/' ) ) {
			$mvs_refusal = $this->reject_hostile_image( $file['tmp_name'], $mime );
			if ( $mvs_refusal ) {
				return $mvs_refusal;
			}
		}

		return $mime;
	}

	/**
	 * Width and height of an image from its header, without a log line for a slightly malformed file.
	 *
	 * A JPEG with a few stray bytes makes the header reader complain (Corrupt JPEG data). The file is still a photo,
	 * and a warning per upload is noise in a site's log.
	 *
	 * @param string $path Image file.
	 * @param string $mime Sniffed MIME type of the file.
	 * @return array<int|string, mixed>|false The header information, or false.
	 */
	private static function image_size( string $path, string $mime ) {
		return self::quiet(
			static function () use ( $path, $mime ) {
				$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : getimagesize( $path );
				if ( $size || ! in_array( $mime, HeicConverter::MIMES, true ) || ! class_exists( 'Imagick' ) ) {
					return $size;
				}
				// PHP before 8.5 cannot size a HEIC; reading the header only keeps the pixel limits ahead of any decode.
				// Any other type PHP cannot size stays away from ImageMagick's parsers.
				try {
					$image = new \Imagick();
					$image->pingImage( $path );
					return array( $image->getImageWidth(), $image->getImageHeight() );
				} catch ( \Exception $e ) {
					return false;
				}
			}
		);
	}

	/**
	 * Run a callback with PHP warnings and notices from it kept out of the log.
	 *
	 * Core's image functions complain about a slightly malformed photo (Corrupt JPEG data, an unreadable EXIF tag)
	 * under WP_DEBUG even though the file is fine. Errors and fatals still surface; the handler is always restored.
	 *
	 * @since 2.7.1
	 *
	 * @param callable $callback What to run.
	 * @return mixed What the callback returns.
	 */
	public static function quiet( callable $callback ) {
		set_error_handler( static fn(): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting
		try {
			return $callback();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Ask the host plugin whether this member may put a file on the site right now.
	 *
	 * One door for every way a member sends bytes: a new upload, a replacement, an avatar. Fires before the file is
	 * read. A WP_Error from the host keeps its own code and sentence.
	 *
	 * @since 2.7.1
	 *
	 * @param array<string, mixed> $file    The $_FILES entry.
	 * @param int                  $user_id Member sending the file.
	 * @param array<string, mixed> $args    Context: upload args (title, privacy, description), `_dm_context` for chat, `_replace`,
	 *                                      `_avatar` or `_document` for those routes.
	 * @return WP_Error|null Null when allowed.
	 */
	public function host_refusal( array $file, int $user_id, array $args = array() ): ?WP_Error {
		/**
		 * Filters whether a member may upload media right now.
		 *
		 * A seam for a host plugin that has stopped a member (a suspension): it can only deny. Return false
		 * for the stock refusal, or a WP_Error to give the member the host's own sentence. Fires before the
		 * file is read, for every file a member sends: the media route, the dashboard, the composer, chat
		 * attachments ($args['_dm_context'] is true for those), a replacement ($args['_replace']) and an avatar
		 * ($args['_avatar']), so a stopped member leaves no orphan file and cannot swap one in.
		 *
		 * @since 2.7.1
		 *
		 * @param bool|\WP_Error $allowed Default true.
		 * @param int            $user_id Member sending the file.
		 * @param array          $file    The $_FILES entry.
		 * @param array          $args    Context.
		 */
		$allowed = apply_filters( 'mvs_can_upload', true, $user_id, $file, $args );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! $allowed ) {
			return new WP_Error(
				'mvs_upload_forbidden',
				__( 'You cannot upload right now.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}
		return null;
	}

	/**
	 * Refuse an image that is too large to decode safely, or that carries a PHP tag.
	 *
	 * Size is read from the header, before anything decodes the pixels: a 65000 x 65000 file is a few KB on disk and
	 * needs gigabytes to open. The defaults (64 megapixels, 20000 px a side) pass every phone and camera photo; a
	 * site with the memory for more raises them with mvs_max_image_pixels / mvs_max_image_side.
	 * A PHP opening tag in an image is never legitimate, so it is refused rather than stored; ImageGuard says where
	 * each kind of tag is looked for (a short tag inside compressed pixels is chance, not a payload).
	 *
	 * @since 2.7.1
	 *
	 * @param string $path Temp file.
	 * @param string $mime Sniffed MIME type of the file.
	 * @return WP_Error|null
	 */
	public function reject_hostile_image( string $path, string $mime = 'image/jpeg' ): ?WP_Error {
		if ( \WPMediaVerse\Core\ImageGuard::has_too_many_segments( $path, $mime ) ) {
			return new WP_Error(
				'mvs_invalid_image',
				__( 'This image is not a normal photo file. Save it again from a photo editor and try again.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		$size = self::image_size( $path, $mime );
		if ( ! $size && in_array( $mime, HeicConverter::MIMES, true ) ) {
			if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/heic' ) ) ) {
				return HeicConverter::unsupported(); // Nothing here reads HEIC: give the JPEG steps, not "broken file".
			}
			return new WP_Error(
				'mvs_invalid_image',
				__( 'This image is not a normal photo file. Save it again from a photo editor and try again.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		if ( is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
			/**
			 * Filters the largest image, in pixels, an upload may have.
			 *
			 * @since 2.7.1
			 *
			 * @param int $pixels Default 64,000,000.
			 */
			$max_pixels = (int) apply_filters( 'mvs_max_image_pixels', 64000000 );
			/**
			 * Filters the longest side, in pixels, an uploaded image may have.
			 *
			 * @since 2.7.1
			 *
			 * @param int $side Default 20000.
			 */
			$max_side = (int) apply_filters( 'mvs_max_image_side', 20000 );
			$too_long = $max_side > 0 && max( (int) $size[0], (int) $size[1] ) > $max_side;
			$too_big  = $max_pixels > 0 && (int) $size[0] * (int) $size[1] > $max_pixels;
			if ( $too_long || $too_big ) {
				$message = $too_big
					? sprintf(
						/* translators: 1: width, 2: height, 3: megapixels allowed */
						__( 'This image is %1$d x %2$d pixels, which is too large to process. Resize it to under %3$d megapixels and try again.', 'wpmediaverse' ),
						(int) $size[0],
						(int) $size[1],
						(int) floor( $max_pixels / 1000000 )
					)
					: sprintf(
						/* translators: 1: width, 2: height, 3: longest side allowed in pixels */
						__( 'This image is %1$d x %2$d pixels, and its longest side is too long to process. Resize it to under %3$s pixels on a side and try again.', 'wpmediaverse' ),
						(int) $size[0],
						(int) $size[1],
						number_format_i18n( $max_side )
					);
				return new WP_Error( 'mvs_image_too_large', $message, array( 'status' => 400 ) );
			}
		}

		if ( \WPMediaVerse\Core\ImageGuard::carries_php_tag( $path, $mime ) ) {
			return new WP_Error(
				'mvs_invalid_image',
				__( 'This image contains data that is not allowed. Save it again from a photo editor and try again.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * Get allowed MIME types from settings.
	 *
	 * @return string[]
	 */
	private function get_allowed_types(): array {
		return \WPMediaVerse\Core\SettingsHelper::get_allowed_file_types();
	}

	/**
	 * Detect real MIME type of a file.
	 *
	 * @param string $file_path File path.
	 * @param string $name      Original file name (used when fileinfo is missing).
	 * @return string MIME type.
	 */
	public function detect_mime( string $file_path, string $name = '' ): string {
		$mime = MediaTypes::sniff( $file_path, $name );
		return '' !== $mime ? MediaTypes::canonical_mime( $mime ) : '';
	}

	/**
	 * Check if MIME type is an image.
	 *
	 * @param string $mime MIME type.
	 * @return bool
	 */
	private function is_image( string $mime ): bool {
		return 0 === strpos( $mime, 'image/' );
	}

	/**
	 * Determine high-level media type from MIME.
	 *
	 * @param string $mime MIME type.
	 * @return string image|video|audio|document.
	 */
	private function get_media_type( string $mime ): string {
		$type = '';

		if ( 0 === strpos( $mime, 'image/' ) ) {
			$type = 'image';
		} elseif ( 0 === strpos( $mime, 'video/' ) ) {
			$type = 'video';
		} elseif ( 0 === strpos( $mime, 'audio/' ) ) {
			$type = 'audio';
		}

		/**
		 * Resolve a MIME type to a media_type.
		 *
		 * Production Rule 3 escape hatch for the behaviour change in 2.4.0: this
		 * used to return 'document' for anything unrecognised, so a site relying
		 * on that can restore it with a one-line filter. A filter that returns a
		 * value outside MediaTypes::ALL is ignored — an unknown string here would
		 * defeat every positive type predicate downstream.
		 *
		 * @since 2.4.0
		 *
		 * @param string $type Resolved type, or '' when the MIME is unrecognised.
		 * @param string $mime Detected MIME type.
		 */
		$filtered = (string) apply_filters( 'mvs_media_type_for_mime', $type, $mime );

		return MediaTypes::is_known( $filtered ) ? $filtered : $type;
	}

	/**
	 * Reject a MIME this plugin will not ingest.
	 *
	 * ONE guard, called by both ingest paths. There were two copies — `handle()`
	 * and `MediaController::replace_file()` — and the second existed only because
	 * a double-verifier caught replace_file bypassing the first.
	 * Two copies of a security guard is the shape that produced that bypass, and
	 * this change would have needed both edited in lockstep to stay correct.
	 *
	 * The unsupported test is an UNKNOWN test, not a NAME test
	 * (`'document' === type`): a name test works only when unknown MIMEs are
	 * *named* 'document' by elimination, and would let unrecognised files
	 * through now that unknown resolves to ''.
	 *
	 * @since 2.4.0
	 *
	 * @param string $mime Detected MIME type.
	 * @return \WP_Error|null Error when the file must be refused, null to proceed.
	 */
	public function reject_unsupported_mime( string $mime ): ?\WP_Error {
		// PDF stays its own case: it is explicitly blocked by owner decision
		// and keeps its established error code, which clients
		// already branch on.
		if ( in_array( $mime, self::hard_refused_mimes(), true ) ) {
			return new WP_Error(
				'mvs_document_not_supported',
				// Post-2.4.0 the old copy ("PDF uploads are not supported.") was
				// simply untrue: the site DOES support PDF, through the document
				// library, where it is the flagship type with a native inline
				// preview. The member's goal was reasonable and they were one
				// surface away, so the message points there instead of telling
				// them to give up. The CODE is deliberately unchanged — clients
				// branch on it, and changing it is a Production Rule 2 problem.
				__( 'PDFs are uploaded to your Documents library rather than to media.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $this->get_media_type( $mime ) ) {
			return new WP_Error(
				'mvs_unsupported_file_type',
				__( 'This file type is not supported.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * The SAME max-size guard as a fresh upload, callable from any write path.
	 *
	 * Extracted so `MediaController::replace_file()` can run the identical
	 * check `handle()` runs — a size cap the owner sets has to hold on every
	 * write path, not just fresh uploads; a replace()
	 * that skipped it would let the cap be bypassed by
	 * replacing an existing item's file.
	 *
	 * @since 2.6.0
	 *
	 * @param int|false $actual_size Server-side measured file size, or false
	 *                                when it could not be measured.
	 * @param int       $user_id     Acting user, for the per-user limit reader.
	 * @return \WP_Error|null Error when the file must be refused, null to proceed.
	 */
	public function reject_oversized_file( $actual_size, int $user_id ): ?\WP_Error {
		$max_size = \WPMediaVerse\Core\SettingsHelper::get_max_upload_size( $user_id );

		if ( false === $actual_size || $actual_size > $max_size ) {
			LoggerService::error(
				'upload',
				'File too large',
				array(
					'size'    => $actual_size,
					'max'     => $max_size,
					'user_id' => $user_id,
				)
			);
			return new WP_Error(
				'mvs_file_too_large',
				sprintf(
					/* translators: %s: maximum file size, e.g. "10 MB". */
					__( 'This file is larger than %s, the most this site accepts.', 'wpmediaverse' ),
					\WPMediaVerse\Core\SettingsHelper::max_upload_size_label( $user_id )
				),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * MIME types the MEDIA path refuses no matter what the settings say.
	 *
	 * The single authority for "the server will never accept this here", so the
	 * surfaces that must agree with it can ask instead of restating it:
	 *
	 * - the dashboard `accept` attribute (do not offer what we will refuse),
	 * - `Sanitizers::sanitize_file_types()` (do not preserve it as a custom type),
	 * - `Migrator` v27 (strip it from installs that stored it before 1.2.3).
	 *
	 * That agreement matters: if this list says no while the stored
	 * `mvs_allowed_file_types` still offers PDF in the picker, members on every
	 * pre-1.2.3 install are shown a type the server then refuses — and the
	 * owner cannot stop it, because PDF is absent from the settings grid and
	 * the sanitizer preserves it on every save.
	 *
	 * NOT filterable, and deliberately so: a site that wants PDFs has the
	 * document library, which accepts them properly.
	 *
	 * @since 2.4.0
	 *
	 * @return string[]
	 */
	public static function hard_refused_mimes(): array {
		return array( 'application/pdf' );
	}

	/**
	 * MIME type to file-extension(s) for the accepted media types.
	 *
	 * The ONE source for this mapping, so the dashboard input and the FAB modal
	 * cannot advertise different extensions for the same type. Values are the
	 * comma-separated extension list a file input's `accept` attribute expects
	 * (with the leading dot).
	 *
	 * @since 2.4.0
	 *
	 * @return array<string,string>
	 */
	public static function mime_extension_map(): array {
		return array(
			'image/jpeg'                              => '.jpg,.jpeg',
			'image/png'                               => '.png',
			'image/gif'                               => '.gif',
			'image/webp'                              => '.webp',
			'video/mp4'                               => '.mp4,.m4v',
			'video/webm'                              => '.webm',
			'audio/mpeg'                              => '.mp3',
			'audio/ogg'                               => '.ogg',
			'audio/mp4'                               => '.m4a',
			'image/heic'                              => '.heic,.heif',
			// Documents, for the chat picker when Pro adds them.
			'application/pdf'                         => '.pdf',
			'application/msword'                      => '.doc',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => '.docx',
			'application/vnd.ms-excel'                => '.xls',
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => '.xlsx',
			'application/vnd.ms-powerpoint'           => '.ppt',
			'application/vnd.openxmlformats-officedocument.presentationml.presentation' => '.pptx',
			'application/vnd.oasis.opendocument.text' => '.odt',
			'application/vnd.oasis.opendocument.spreadsheet' => '.ods',
			'application/vnd.oasis.opendocument.presentation' => '.odp',
			'text/plain'                              => '.txt',
			'text/markdown'                           => '.md',
			'text/csv'                                => '.csv',
			'application/rtf'                         => '.rtf',
		);
	}

	/**
	 * Whether QuickTime files (.mov, and phone recordings) upload under this allowed list.
	 *
	 * They upload wherever MP4 does (MediaTypes::canonical_mime) while WordPress itself allows
	 * video/quicktime, so every surface that lists or checks the allowed types asks here.
	 *
	 * @since 2.7.1
	 *
	 * @param string[] $mimes Allowed MIME types.
	 * @return bool
	 */
	public static function allows_quicktime( array $mimes ): bool {
		return in_array( 'video/mp4', $mimes, true ) && in_array( 'video/quicktime', get_allowed_mime_types(), true );
	}

	/**
	 * The allowed MIME types as a client sees them: QuickTime added where MP4 is allowed.
	 *
	 * @since 2.7.1
	 *
	 * @param string[] $mimes Allowed MIME types.
	 * @return string[]
	 */
	public static function client_mimes( array $mimes ): array {
		// Browsers report a voice memo and some iPhone photos under these other names.
		$aliases = array(
			'audio/mp4'  => 'audio/x-m4a',
			'image/heic' => 'image/heif',
		);
		$also    = array_intersect_key( $aliases, array_flip( $mimes ) );
		if ( self::allows_quicktime( $mimes ) ) {
			$also[] = 'video/quicktime';
		}
		return array_values( array_unique( array_merge( $mimes, array_values( $also ) ) ) );
	}

	/**
	 * Use the browser-captured first frame as the video's poster.
	 *
	 * The fallback when the file has no embedded cover. Shared by upload and
	 * replace-file and chat, so no video is left without a poster.
	 *
	 * @param int                 $media_id Media id.
	 * @param array<string,mixed> $files    Request file params; reads `thumbnail`.
	 * @return void
	 */
	public function apply_client_poster( int $media_id, array $files ): void {
		if ( empty( $files['thumbnail'] ) || ! empty( $files['thumbnail']['error'] ) ) {
			return;
		}

		$existing_thumb = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'thumb_large' );

		// Regenerate when there is no thumb yet OR the stored value is not an image URL
		// (a prior write could have stored the video file URL itself).
		if ( is_string( $existing_thumb ) && '' !== $existing_thumb && preg_match( '#\.(jpe?g|png|gif|webp|avif)(?:[?\#].*)?$#i', $existing_thumb ) ) {
			return;
		}

		$staged_path = \WPMediaVerse\Core\Plugin::container()->get( 'poster' )->stage_client_frame( $media_id, $files['thumbnail']['tmp_name'] );
		if ( $staged_path ) {
			$this->generate_thumbnails( $media_id, $staged_path, 'image/jpeg' );
		}
	}

	/**
	 * What a media picker offers: the owner's types minus those every upload refuses.
	 *
	 * @since 2.8.0
	 *
	 * @return string[]
	 */
	public static function picker_mimes(): array {
		return array_values( array_diff( \WPMediaVerse\Core\SettingsHelper::get_allowed_file_types(), self::hard_refused_mimes() ) );
	}

	/**
	 * The `accept` value for a media picker.
	 *
	 * @since 2.8.0
	 *
	 * @return string
	 */
	public static function picker_accept(): string {
		return self::accept_attribute( self::picker_mimes() );
	}

	/**
	 * Build a file input's `accept` value from a list of allowed MIME types.
	 *
	 * Emits BOTH the MIME types and their file extensions. A MIME-only `accept`
	 * greys out files the plugin actually accepts, because the OS file picker
	 * matches on the extension it can see rather than on a MIME it may report
	 * differently (or not at all) for the same file — so a `.jpg` the server
	 * would take could be unselectable. Listing extensions alongside the MIMEs
	 * lets the picker match either way. Callers pass the EFFECTIVE list (option
	 * minus `hard_refused_mimes()`), so nothing is offered that the server
	 * refuses.
	 *
	 * @since 2.4.0
	 *
	 * @param string[] $mimes Allowed MIME types.
	 * @return string Comma-separated `accept` value (MIME types then extensions).
	 */
	public static function accept_attribute( array $mimes ): string {
		$map  = self::mime_extension_map();
		$exts = array();

		foreach ( $mimes as $mime ) {
			if ( isset( $map[ $mime ] ) ) {
				$exts[] = $map[ $mime ];
			}
		}

		if ( self::allows_quicktime( $mimes ) ) {
			$exts[] = 'video/quicktime';
			$exts[] = '.mov';
		}

		return implode( ',', array_unique( array_merge( $mimes, $exts ) ) );
	}

	/**
	 * Compute and store the placeholder colour for one image from a local file.
	 *
	 * The public entry point behind `wp mvs backfill-placeholder-color`. Shares
	 * the exact compute-then-store the upload path uses, so a backfilled colour
	 * is identical to one written at upload time. Writes nothing when the image
	 * cannot be decoded (returns '').
	 *
	 * @since 2.4.0
	 *
	 * @param int    $media_id   Media row id.
	 * @param string $local_path Absolute path to a local copy of the image.
	 * @return string The stored '#rrggbb', or '' when nothing was written.
	 */
	public function record_placeholder_color( int $media_id, string $local_path ): string {
		$color = self::placeholder_color( $local_path );
		if ( '' !== $color ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'placeholder_color', $color );
		}
		return $color;
	}

	/**
	 * The dominant colour of an image, as '#rrggbb'.
	 *
	 * The cheap lazy-load placeholder alternative to a blurhash. It is the
	 * DOMINANT colour, not the average: a two-tone image (say half red, half
	 * blue) averages to a purple that appears nowhere in it, so we downscale, quantise into coarse colour buckets, and
	 * return the most-populated bucket's own mean — a colour the image actually
	 * contains. Tries Imagick first because a managed-WordPress host commonly
	 * ships Imagick without GD; falls back to GD. Returns '' when neither editor
	 * can decode the file — the placeholder is a nicety, never a hard dependency.
	 *
	 * @since 2.4.0
	 *
	 * @param string $path Absolute image path.
	 * @return string '#rrggbb', or '' on failure.
	 */
	private static function placeholder_color( string $path ): string {
		if ( class_exists( 'Imagick' ) ) {
			$color = self::dominant_color_imagick( $path );
			if ( '' !== $color ) {
				return $color;
			}
		}
		if ( function_exists( 'imagecreatefromstring' ) && function_exists( 'imagecreatetruecolor' ) ) {
			return self::dominant_color_gd( $path );
		}
		return '';
	}

	/**
	 * Dominant colour via Imagick's quantised histogram.
	 *
	 * @param string $path Absolute image path.
	 * @return string '#rrggbb', or '' on failure.
	 */
	private static function dominant_color_imagick( string $path ): string {
		try {
			$img = new \Imagick( $path );
			if ( ! $img->getImageWidth() ) {
				$img->clear();
				return '';
			}
			// Downscale so the histogram is cheap, then reduce to a handful of
			// colours so near-identical shades collapse into one bucket; the
			// most frequent of those is the dominant colour.
			$img->setImageColorspace( \Imagick::COLORSPACE_SRGB );
			$img->thumbnailImage( 64, 64, true );
			$img->quantizeImage( 8, \Imagick::COLORSPACE_SRGB, 0, false, false );
			$best      = null;
			$best_seen = -1;
			foreach ( $img->getImageHistogram() as $pixel ) {
				$count = $pixel->getColorCount();
				if ( $count > $best_seen ) {
					$best_seen = $count;
					$best      = $pixel;
				}
			}
			if ( null === $best ) {
				$img->clear();
				return '';
			}
			// getColorValue returns 0..1 across bit depths, unlike getColor().
			$r = (int) round( $best->getColorValue( \Imagick::COLOR_RED ) * 255 );
			$g = (int) round( $best->getColorValue( \Imagick::COLOR_GREEN ) * 255 );
			$b = (int) round( $best->getColorValue( \Imagick::COLOR_BLUE ) * 255 );
			$img->clear();
			return sprintf( '#%02x%02x%02x', $r & 0xFF, $g & 0xFF, $b & 0xFF );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/**
	 * Dominant colour via GD: downscale to a small grid, quantise into coarse
	 * buckets, and return the most-populated bucket's mean.
	 *
	 * @param string $path Absolute image path.
	 * @return string '#rrggbb', or '' on failure.
	 */
	private static function dominant_color_gd( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- raw bytes for GD; WP_Filesystem returns a string too but adds no safety for a local read here.
		$bytes = @file_get_contents( $path );
		if ( false === $bytes || '' === $bytes ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a corrupt/unsupported image returns false, handled below.
		$src = @imagecreatefromstring( $bytes );
		if ( false === $src ) {
			return '';
		}
		// 16x16 = 256 samples is enough to find the dominant hue cheaply.
		$grid  = 16;
		$small = imagecreatetruecolor( $grid, $grid );
		imagecopyresampled( $small, $src, 0, 0, 0, 0, $grid, $grid, imagesx( $src ), imagesy( $src ) );
		// $src and $small are function-scoped GD handles, freed on return (and
		// imagedestroy() is a no-op on PHP 8+), so no explicit free is needed.

		$buckets = array();
		for ( $y = 0; $y < $grid; $y++ ) {
			for ( $x = 0; $x < $grid; $x++ ) {
				$rgb = imagecolorat( $small, $x, $y );
				$r   = ( $rgb >> 16 ) & 0xFF;
				$g   = ( $rgb >> 8 ) & 0xFF;
				$b   = $rgb & 0xFF;
				// Quantise to 6 levels per channel (~43-wide buckets) so shades
				// of one colour collapse together instead of splitting the vote.
				$key = ( intdiv( $r, 43 ) << 8 ) | ( intdiv( $g, 43 ) << 4 ) | intdiv( $b, 43 );
				if ( ! isset( $buckets[ $key ] ) ) {
					$buckets[ $key ] = array( 0, 0, 0, 0 );
				}
				++$buckets[ $key ][0];
				$buckets[ $key ][1] += $r;
				$buckets[ $key ][2] += $g;
				$buckets[ $key ][3] += $b;
			}
		}
		// The 16x16 sample loop always populates at least one bucket, so no
		// empty guard is needed here.
		$best = null;
		foreach ( $buckets as $bucket ) {
			if ( null === $best || $bucket[0] > $best[0] ) {
				$best = $bucket;
			}
		}
		return sprintf(
			'#%02x%02x%02x',
			intdiv( $best[1], $best[0] ),
			intdiv( $best[2], $best[0] ),
			intdiv( $best[3], $best[0] )
		);
	}

	/**
	 * Rewrite an image so its pixels are upright, then clear the EXIF flag.
	 *
	 * Phones store rotation as an EXIF Orientation tag rather than rotating the
	 * pixels. Browsers honour that tag, so an iPhone portrait looks correct
	 * until something re-encodes the file without applying it — at which point
	 * the raw landscape pixels are all that is left and every portrait lands
	 * sideways. That is exactly what this pipeline did: strip_exif()
	 * removes the JPEG APP1 segment (where Orientation lives), the watermarker
	 * uses raw GD, and the optimiser, the WebP/AVIF siblings and
	 * generate_thumbnails() all save through WP_Image_Editor without rotating.
	 *
	 * Avatars (ProfileService) and DM attachments (MessagingController) were
	 * always correct because they go through wp_handle_upload() +
	 * wp_generate_attachment_metadata(), which rotates in core. Member media
	 * never touches that path — it writes straight to mvs_media_index.
	 *
	 * Idempotent: maybe_exif_rotate() is a no-op once Orientation is 1 or
	 * absent, so re-running (regenerate thumbnails, WP-CLI) cannot double-rotate.
	 *
	 * @since 2.3.0
	 *
	 * PUBLIC because MediaController::replace_file() reimplements the ingest
	 * pipeline (watermark, optimise, WebP/AVIF, store) rather than calling
	 * handle(), so it has to reach this seam explicitly. That duplication is
	 * tracked separately; until it is collapsed, both
	 * paths must call the SAME rotation, not two copies of it.
	 *
	 * @param string $file_path Absolute path to the image, rewritten in place.
	 * @param string $mime      Detected MIME type.
	 * @return bool True when the file was rotated and rewritten.
	 */
	public function apply_exif_orientation( string $file_path, string $mime ): bool {
		if ( ! $this->is_image( $mime ) ) {
			return false;
		}

		/**
		 * Filters whether EXIF orientation is applied on upload.
		 *
		 * Escape hatch for sites that already normalise orientation upstream
		 * (some CDNs and phone-upload apps do) and would otherwise pay for the
		 * re-encode twice.
		 *
		 * @since 2.3.0
		 *
		 * @param bool   $apply     Whether to rotate. Default true.
		 * @param string $file_path Absolute file path.
		 * @param string $mime      Detected MIME type.
		 */
		if ( ! apply_filters( 'mvs_apply_exif_orientation', true, $file_path, $mime ) ) {
			return false;
		}

		$editor = wp_get_image_editor( $file_path );
		if ( is_wp_error( $editor ) || ! method_exists( $editor, 'maybe_exif_rotate' ) ) {
			return false;
		}

		$rotated = $editor->maybe_exif_rotate();
		if ( is_wp_error( $rotated ) || true !== $rotated ) {
			// false === "nothing to do" (Orientation 1 or absent). Not an error.
			return false;
		}

		$saved = $editor->save( $file_path );
		if ( is_wp_error( $saved ) ) {
			LoggerService::error(
				'upload',
				'EXIF orientation rewrite failed',
				array(
					'file'  => wp_basename( $file_path ),
					'error' => $saved->get_error_message(),
				)
			);
			return false;
		}

		// WP_Image_Editor::save() rewrites the extension to match the output
		// MIME, so it does NOT necessarily write back to the path it was given.
		// This is not an edge case: PHP hands uploads to us as
		// $_FILES['tmp_name'] = /tmp/phpXXXXXX with no extension at all, so
		// save() writes a sibling /tmp/phpXXXXXX.jpg and the original — still
		// un-rotated — is what the rest of the pipeline would carry on using.
		// Move the rewritten file back over the path everything downstream holds.
		// $saved is the success shape by here — the WP_Error branch returned
		// above — so 'path' is always present and isset() would be dead weight.
		$written = (string) $saved['path'];
		if ( '' !== $written && $written !== $file_path && file_exists( $written ) ) {
			// Moving a temp file we just created; WP_Filesystem is not initialised this early in the upload path.
			if ( ! @rename( $written, $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
				if ( ! copy( $written, $file_path ) ) {
					LoggerService::error(
						'upload',
						'EXIF orientation rewrite could not be moved into place',
						array(
							'from' => wp_basename( $written ),
							'to'   => wp_basename( $file_path ),
						)
					);
					wp_delete_file( $written );
					return false;
				}
				wp_delete_file( $written );
			}
		}

		return true;
	}

	/**
	 * Strip GPS and other sensitive EXIF from an image file.
	 *
	 * Nothing is returned to the caller for storage: keeping the extracted block as
	 * `exif_raw` meta would be pointless, since no surface reads it.
	 *
	 * Public for the same reason apply_exif_orientation() is: the REST
	 * replace-file path runs its own ingest and must reuse this seam rather
	 * than grow a second copy - or skip it entirely.
	 *
	 * @param string $file_path File path.
	 * @return bool True when the file carried GPS and was rewritten.
	 */
	public function strip_exif( string $file_path ): bool {
		// exif_read_data() reads JPEG and TIFF only: PNG and WebP keep their GPS in their own chunks.
		$container = ImageMetadataStripper::strip_location( $file_path );
		if ( null !== $container ) {
			return $container;
		}

		if ( ! function_exists( 'exif_read_data' ) ) {
			return false;
		}

		$exif = @exif_read_data( $file_path, 'ANY_TAG', true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $exif ) ) {
			return false;
		}

		// The only thing still read out of the block: whether the FILE needs
		// rewriting to drop its GPS tags.
		$has_gps = isset( $exif['GPS'] );

		// Strip GPS/EXIF from the stored file.
		//
		// JPEG: remove the APP1 (EXIF/XMP) marker segment WITHOUT decoding the
		// image. The previous approach decoded and
		// re-encoded via GD at quality 95 — a lossy generation on every
		// GPS-tagged photo, on top of the separate optimize pass, so a phone
		// photo was re-encoded twice before it was ever stored. It also dropped
		// the ICC colour profile. Segment removal rewrites only the metadata
		// header; the compressed scan data is copied byte-for-byte, so there is
		// zero quality loss and non-APP1 segments (ICC profile, JFIF) survive.
		// Falls back to the old GD re-encode only if the JPEG structure will not
		// parse — a privacy control must never fail open and leave GPS in place.
		if ( $has_gps ) {
			$info = @getimagesize( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$type = is_array( $info ) ? $info['mime'] : '';

			if ( 'image/jpeg' === $type ) {
				// Try the surgical removal first: drop the GPS IFD and leave the
				// rest of the EXIF alone. Taking the whole APP1 segment also took
				// the camera, lens and exposure a photographer wants kept, and
				// the XMP/IPTC block where copyright and credit live - on a photo
				// platform, destroying an author's byline to hide their location
				// is a bad trade when only one of the two is a privacy problem.
				if ( $this->strip_gps_ifd( $file_path ) ) {
					return true;
				}

				if ( ! $this->strip_jpeg_app1_segments( $file_path ) && extension_loaded( 'gd' ) ) {
					// PHP 8.4+ deprecated imagedestroy — GdImage instances are
					// first-class objects and GC'd when $img goes out of scope.
					$img = imagecreatefromjpeg( $file_path );
					if ( $img ) {
						imagejpeg( $img, $file_path, 95 );
					}
				}
			}
		}

		return $has_gps;
	}

	/**
	 * Remove ONLY the GPS block from a JPEG's EXIF, in place.
	 *
	 * Unlinks the GPS IFD pointer (tag 0x8825) from IFD0 and zeroes the GPS
	 * directory it pointed at, so neither `exif_read_data()` nor a raw scan of
	 * the bytes finds coordinates. Everything else in the segment - camera make
	 * and model, lens, exposure, orientation, the thumbnail IFD - is untouched,
	 * and so is every other segment, including the XMP/IPTC block that carries
	 * copyright.
	 *
	 * The IFD is rewritten in place at its original offset and padded back to
	 * its original length, because every other value in a TIFF header is an
	 * absolute offset from the start of the header: shrinking the directory
	 * would silently invalidate all of them.
	 *
	 * FAILS CLOSED. Any structure this does not understand returns false, and
	 * the caller then removes the whole APP1 segment as before. A privacy
	 * control must never fail open and leave the coordinates in place.
	 *
	 * @since 2.5.1
	 *
	 * @param string $file_path Absolute path to a JPEG file.
	 * @return bool True when GPS was removed and the file rewritten.
	 */
	private function strip_gps_ifd( string $file_path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$bytes = @file_get_contents( $file_path );

		if ( ! is_string( $bytes ) || strlen( $bytes ) < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return false;
		}

		// XMP can carry its own GPS copy; this routine only understands the
		// EXIF one, so hand those files to the whole-segment path.
		if ( false !== strpos( $bytes, 'http://ns.adobe.com/xap/1.0/' ) && false !== stripos( $bytes, 'GPS' ) ) {
			return false;
		}

		// Locate the EXIF APP1 segment by walking the marker chain.
		$pos     = 2;
		$len     = strlen( $bytes );
		$tiff_at = 0;

		while ( $pos + 4 <= $len && "\xFF" === $bytes[ $pos ] ) {
			$marker = ord( $bytes[ $pos + 1 ] );
			$size   = unpack( 'n', substr( $bytes, $pos + 2, 2 ) )[1];

			if ( 0xDA === $marker || $size < 2 ) {
				break; // Start of scan: no metadata beyond here.
			}

			if ( 0xE1 === $marker && "Exif\x00\x00" === substr( $bytes, $pos + 4, 6 ) ) {
				$tiff_at = $pos + 10;
				break;
			}

			$pos += 2 + $size;
		}

		if ( ! $tiff_at || $tiff_at + 8 > $len ) {
			return false;
		}

		$order = substr( $bytes, $tiff_at, 2 );

		if ( 'II' === $order ) {
			$u16 = 'v';
			$u32 = 'V';
		} elseif ( 'MM' === $order ) {
			$u16 = 'n';
			$u32 = 'N';
		} else {
			return false;
		}

		$read16 = static function ( $at ) use ( $bytes, $u16, $len ) {
			return ( $at + 2 <= $len ) ? unpack( $u16, substr( $bytes, $at, 2 ) )[1] : null;
		};
		$read32 = static function ( $at ) use ( $bytes, $u32, $len ) {
			return ( $at + 4 <= $len ) ? unpack( $u32, substr( $bytes, $at, 4 ) )[1] : null;
		};

		$ifd0_at = $tiff_at + $read32( $tiff_at + 4 );
		$count   = $read16( $ifd0_at );

		if ( null === $count || $count < 1 || $ifd0_at + 2 + ( $count * 12 ) + 4 > $len ) {
			return false;
		}

		// Find the GPS pointer among IFD0's entries.
		$gps_entry_at = 0;
		$gps_ifd_at   = 0;

		for ( $i = 0; $i < $count; $i++ ) {
			$entry_at = $ifd0_at + 2 + ( $i * 12 );

			if ( 0x8825 === $read16( $entry_at ) ) {
				$gps_entry_at = $entry_at;
				$gps_ifd_at   = $tiff_at + $read32( $entry_at + 8 );
				break;
			}
		}

		if ( ! $gps_entry_at || $gps_ifd_at + 2 > $len ) {
			return false;
		}

		// Zero the GPS directory itself, so the coordinates are not merely
		// unreferenced but gone from the bytes. Value data living outside the
		// entry (rationals, which is what coordinates are) is zeroed too.
		$gps_count = $read16( $gps_ifd_at );

		if ( null === $gps_count || $gps_ifd_at + 2 + ( $gps_count * 12 ) + 4 > $len ) {
			return false;
		}

		$sizes = array(
			1  => 1,
			2  => 1,
			3  => 2,
			4  => 4,
			5  => 8,
			7  => 1,
			9  => 4,
			10 => 8,
		);

		for ( $i = 0; $i < $gps_count; $i++ ) {
			$entry_at = $gps_ifd_at + 2 + ( $i * 12 );
			$type     = $read16( $entry_at + 2 );
			$n        = $read32( $entry_at + 4 );
			$width    = isset( $sizes[ $type ] ) ? $sizes[ $type ] * $n : 0;

			if ( $width > 4 ) {
				$data_at = $tiff_at + $read32( $entry_at + 8 );

				if ( $data_at > 0 && $data_at + $width <= $len ) {
					$bytes = substr_replace( $bytes, str_repeat( "\x00", $width ), $data_at, $width );
				}
			}
		}

		$gps_block = 2 + ( $gps_count * 12 ) + 4;
		$bytes     = substr_replace( $bytes, str_repeat( "\x00", $gps_block ), $gps_ifd_at, $gps_block );

		// Rewrite IFD0 without the pointer, padded back to its original length
		// so every absolute offset in the header stays valid.
		$entries = '';

		for ( $i = 0; $i < $count; $i++ ) {
			$entry_at = $ifd0_at + 2 + ( $i * 12 );

			if ( $entry_at !== $gps_entry_at ) {
				$entries .= substr( $bytes, $entry_at, 12 );
			}
		}

		$next_ifd = substr( $bytes, $ifd0_at + 2 + ( $count * 12 ), 4 );
		$new_ifd0 = pack( $u16, $count - 1 ) . $entries . $next_ifd . str_repeat( "\x00", 12 );
		$old_len  = 2 + ( $count * 12 ) + 4;

		// The 12 bytes of padding replace the entry that was removed, so the
		// directory occupies exactly the space it did before and nothing after
		// it moves. Never write a different length.
		if ( strlen( $new_ifd0 ) !== $old_len ) {
			return false;
		}

		$bytes = substr_replace( $bytes, $new_ifd0, $ifd0_at, $old_len );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === @file_put_contents( $file_path, $bytes ) ) {
			return false;
		}

		// Trust nothing: confirm the coordinates are actually gone before
		// reporting success, or the caller will not fall back.
		$check = @exif_read_data( $file_path, 'ANY_TAG', true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return is_array( $check ) && ! isset( $check['GPS'] );
	}

	/**
	 * Remove APP1 (EXIF/XMP) marker segments from a JPEG in place, without
	 * decoding the image. Lossless: the entropy-coded scan data is copied
	 * verbatim, so no quality is lost and non-APP1 segments (ICC colour profile,
	 * JFIF header) survive. Walks the marker structure defined by ITU-T T.81.
	 *
	 * @param string $file_path Absolute path to a JPEG file.
	 * @return bool True if an APP1 segment was removed and the file rewritten;
	 *              false if the structure could not be parsed or held no APP1
	 *              (caller falls back to a guaranteed GD strip).
	 */
	private function strip_jpeg_app1_segments( string $file_path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$data = @file_get_contents( $file_path );
		if ( ! is_string( $data ) ) {
			return false;
		}

		$len = strlen( $data );
		// Must begin with SOI (0xFFD8).
		if ( $len < 4 || "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
			return false;
		}

		$out     = "\xFF\xD8";
		$i       = 2;
		$removed = false;

		while ( $i + 1 < $len ) {
			// Every marker starts with 0xFF.
			if ( "\xFF" !== $data[ $i ] ) {
				return false;
			}
			$marker = ord( $data[ $i + 1 ] );

			// Standalone markers with no length payload: fill byte, TEM, RSTn.
			if ( 0xFF === $marker || 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$out .= substr( $data, $i, 2 );
				$i   += 2;
				continue;
			}

			// Start-of-scan / end-of-image: entropy-coded data has no length
			// field, so copy everything from here to EOF verbatim.
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				$out .= substr( $data, $i );
				return $removed ? $this->overwrite_file( $file_path, $out ) : false;
			}

			// Length-bearing segment: FFxx marker + 2 length bytes (length
			// counts itself) + payload.
			if ( $i + 3 >= $len ) {
				return false;
			}
			$seg_len = ( ord( $data[ $i + 2 ] ) << 8 ) | ord( $data[ $i + 3 ] );
			$advance = 2 + $seg_len;
			if ( $seg_len < 2 || $i + $advance > $len ) {
				return false;
			}

			if ( 0xE1 === $marker ) {
				$removed = true; // APP1 (EXIF / XMP) — drop it.
			} else {
				$out .= substr( $data, $i, $advance );
			}
			$i += $advance;
		}

		return false;
	}

	/**
	 * Atomically overwrite a file with new bytes (temp write + rename).
	 *
	 * @param string $file_path Destination path.
	 * @param string $bytes     New file contents.
	 * @return bool True on success.
	 */
	private function overwrite_file( string $file_path, string $bytes ): bool {
		$tmp = $file_path . '.mvs-exif.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === @file_put_contents( $tmp, $bytes ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		if ( @rename( $tmp, $file_path ) ) {
			clearstatcache( true, $file_path );
			return true;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $tmp );
		return false;
	}

	/**
	 * Extract metadata from the uploaded file and store as post meta.
	 *
	 * Uses WordPress core functions: wp_read_video_metadata() for video,
	 * wp_read_audio_metadata() for audio, getimagesize() for images.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $media_id   Media post ID.
	 * @param string $file_path  Absolute file path.
	 * @param string $media_type Media type (image|video|audio|document).
	 * @param string $mime       MIME type.
	 */
	private function extract_and_store_metadata( int $media_id, string $file_path, string $media_type, string $mime ): void {
		if ( ! file_exists( $file_path ) ) {
			return;
		}

		$metadata = array();

		switch ( $media_type ) {
			case 'video':
				if ( ! function_exists( 'wp_read_video_metadata' ) ) {
					require_once ABSPATH . 'wp-admin/includes/media.php';
				}
				$video_meta = wp_read_video_metadata( $file_path );
				if ( $video_meta ) {
					if ( ! empty( $video_meta['length'] ) ) {
						$metadata['duration'] = (float) $video_meta['length'];
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'duration', $metadata['duration'] );
					}
					if ( ! empty( $video_meta['width'] ) ) {
						$metadata['width'] = (int) $video_meta['width'];
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'width', $metadata['width'] );
					}
					if ( ! empty( $video_meta['height'] ) ) {
						$metadata['height'] = (int) $video_meta['height'];
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'height', $metadata['height'] );
					}
					if ( ! empty( $video_meta['bitrate'] ) ) {
						$metadata['bitrate'] = (int) $video_meta['bitrate'];
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'bitrate', $metadata['bitrate'] );
					}
					if ( ! empty( $video_meta['codec'] ) ) {
						$metadata['codec'] = sanitize_text_field( $video_meta['codec'] );
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'codec', $metadata['codec'] );
					}
				}

				// Extract + save the embedded poster frame (phone-shot MP4s/MOVs
				// usually embed one). Falls back silently when the video has no
				// cover atom — MediaDisplayHelper renders the play-icon placeholder.
				$this->generate_video_poster_thumbnails( $media_id, $file_path, $video_meta );
				break;

			case 'audio':
				if ( ! function_exists( 'wp_read_audio_metadata' ) ) {
					require_once ABSPATH . 'wp-admin/includes/media.php';
				}
				$audio_meta = wp_read_audio_metadata( $file_path );
				if ( $audio_meta ) {
					if ( ! empty( $audio_meta['length'] ) ) {
						$metadata['duration'] = (float) $audio_meta['length'];
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'duration', $metadata['duration'] );
					}
					if ( ! empty( $audio_meta['bitrate'] ) ) {
						$metadata['bitrate'] = (int) $audio_meta['bitrate'];
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'bitrate', $metadata['bitrate'] );
					}
					if ( ! empty( $audio_meta['codec'] ) ) {
						$metadata['codec'] = sanitize_text_field( $audio_meta['codec'] );
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'codec', $metadata['codec'] );
					}
					// ID3 tags.
					if ( ! empty( $audio_meta['artist'] ) ) {
						$metadata['artist'] = sanitize_text_field( $audio_meta['artist'] );
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'artist', $metadata['artist'] );
					}
					if ( ! empty( $audio_meta['album'] ) ) {
						$metadata['album_name'] = sanitize_text_field( $audio_meta['album'] );
						\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'album_name', $metadata['album_name'] );
					}

					// Embedded album art (MP3 ID3v2 APIC, OGG METADATA_BLOCK_PICTURE).
					// Feed through the same thumbnail pipeline as videos so the
					// audio card in grids/feeds gets a real cover image plus
					// WebP siblings, instead of the music-note placeholder.
					if ( ! empty( $audio_meta['image']['data'] ) ) {
						$poster_path = \WPMediaVerse\Core\Plugin::container()->get( 'poster' )->stage_bytes( $media_id, $audio_meta['image'] );
						if ( $poster_path && file_exists( $poster_path ) ) {
							$this->generate_thumbnails(
								$media_id,
								$poster_path,
								(string) ( $audio_meta['image']['mime'] ?? 'image/jpeg' )
							);
						}
					}
				}
				break;

			case 'image':
				$size = self::image_size( $file_path, $mime );
				if ( $size ) {
					$metadata['width']  = (int) $size[0];
					$metadata['height'] = (int) $size[1];
					\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'width', $metadata['width'] );
					\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'height', $metadata['height'] );
				}

				// Generate thumbnails via image editor.
				$this->generate_thumbnails( $media_id, $file_path, $mime );
				break;
		}

		/**
		 * Filters the extracted media metadata before storage.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $metadata   Extracted metadata.
		 * @param string $file_path  Absolute file path.
		 * @param int    $media_id   Media post ID.
		 */
		$metadata = apply_filters( 'mvs_media_metadata', $metadata, $file_path, $media_id );
	}

	/**
	 * Generate thumbnail sizes for an image and store URLs in mvs_media_meta.
	 *
	 * THIS RUNS INLINE ON PURPOSE — do not "optimise" it onto the queue without
	 * re-measuring first. Measured 2026-08-31 on a 12MP (4032x3024) photo, after
	 * the cloud push moved to Action Scheduler:
	 *
	 *   whole upload request   705 ms
	 *   this method            263 ms  (37%)
	 *
	 * Deferring it would buy about a quarter of a second and cost every member a
	 * placeholder where their photo should be until the queue catches up. The
	 * "uploads spend seconds making image sizes" figure that would justify
	 * deferring this was really the six blocking cloud round trips, which are
	 * gone.
	 *
	 * There is also nothing wasteful to cut: exactly four rungs are produced
	 * (full, large, medium, thumbnail, each with a WebP sibling) and all four
	 * are used - `large` in 84 places, `medium` 47, `thumbnail` 29, `full` 14.
	 * WordPress's medium_large / 1536x1536 / 2048x2048 and any theme sizes are
	 * NOT generated here, because MediaVerse media are not WP attachments.
	 *
	 * @param int    $media_id  Media ID.
	 * @param string $file_path Absolute path to the uploaded file.
	 * @param string $mime      MIME type.
	 */
	public function generate_thumbnails( int $media_id, string $file_path, string $mime ): bool {
		// Videos/audio never produce image thumbnails here. MediaDisplayHelper
		// renders a dark play-icon placeholder for videos, and audio renders
		// as a card — no fallback meta to write.
		if ( ! str_starts_with( $mime, 'image/' ) ) {
			return false;
		}

		if ( ! file_exists( $file_path ) ) {
			LoggerService::warning(
				'upload',
				sprintf( 'Thumbnail source missing for media #%d', $media_id ),
				array(
					'media_id'  => $media_id,
					'file_path' => $file_path,
				)
			);
			return $this->ensure_fallback_thumbs( $media_id );
		}

		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
			require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
			require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		// Repair path. handle() normalises orientation for every NEW upload,
		// but this method is also the entry point for the admin "Regenerate
		// thumbnails" row action (Admin\MediaListPage) and `wp mvs` CLI regen,
		// which is how a library uploaded before 2.3.0 gets healed. Idempotent
		// — a no-op once Orientation is 1 or absent, so it cannot double-rotate
		// a file handle() already fixed.
		$this->apply_exif_orientation( $file_path, $mime );

		// Re-record dimensions from the file on disk, unconditionally. Rotating
		// swaps width/height, and the index row was written from a
		// getimagesize() taken before the rotation ran — left stale, a healed
		// image renders inside a wrongly-shaped aspect-ratio box even though the
		// pixels are now correct. Doing this unconditionally rather than only
		// when we just rotated also repairs any other source of drift between
		// the row and the file. This is not a hot path: it runs on upload and
		// on explicit regeneration only.
		$fixed = @getimagesize( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_array( $fixed ) && ! empty( $fixed[0] ) && ! empty( $fixed[1] ) ) {
			// The container always returns a repository here, so no null guard.
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set_many(
				$media_id,
				array(
					'width'  => (int) $fixed[0],
					'height' => (int) $fixed[1],
				)
			);
		}

		// Dominant colour for the app's lazy-load placeholder — the cheap
		// alternative to a blurhash. Computed once here (on upload and on
		// explicit regeneration), stored as meta, and surfaced as
		// `placeholder_color` in the media REST response. Backfill an existing
		// library with `wp mvs backfill-placeholder-color`.
		$mvs_placeholder = self::placeholder_color( $file_path );
		if ( '' !== $mvs_placeholder ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'placeholder_color', $mvs_placeholder );
		}

		$editor = wp_get_image_editor( $file_path );
		if ( is_wp_error( $editor ) ) {
			LoggerService::warning(
				'upload',
				sprintf( 'Image editor unavailable for media #%d - using file_url fallback', $media_id ),
				array(
					'media_id' => $media_id,
					'error'    => $editor->get_error_message(),
				)
			);
			return $this->ensure_fallback_thumbs( $media_id );
		}

		$sizes = self::get_thumbnail_sizes();

		/**
		 * Fires before thumbnail generation begins.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $media_id  Media ID.
		 * @param string $file_path Absolute path to the source image.
		 * @param array  $sizes     Thumbnail size definitions.
		 */
		do_action( 'mvs_before_thumbnail_generation', $media_id, $file_path, $sizes );

		$generated = $editor->multi_resize( $sizes );
		if ( empty( $generated ) ) {
			LoggerService::warning(
				'upload',
				sprintf( 'multi_resize returned empty for media #%d - using file_url fallback', $media_id ),
				array( 'media_id' => $media_id )
			);
			return $this->ensure_fallback_thumbs( $media_id );
		}

		$upload_dir = wp_upload_dir();
		$rel_dir    = str_replace( $upload_dir['basedir'] . '/', '', dirname( $file_path ) );
		$base_url   = $upload_dir['baseurl'] . '/' . $rel_dir;
		$repo       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Cloud-thumbnail strategy. When the active driver is non-local AND
		// the customer hasn't overridden via the filter (e.g. to delegate
		// thumbnail resizing to a CDN URL-parameter service like BunnyCDN
		// Optimizer), upload each size variant to cloud at a sibling path
		// next to the original (`2026/05/foo-large.jpg` etc). The stored
		// thumb_<size> meta then points at the CDN URL, not the local URL,
		// so the size-aware direct-CDN read path can short-circuit /serve.
		// Only PUBLIC media is eligible for cloud thumbnails. Restricted media
		// keeps every variant on local disk (same policy as the original file),
		// so private bytes never reach a public CDN.
		$driver_slug  = (string) get_option( 'mvs_storage_driver', 'local' );
		$is_public    = ( 'public' === (string) $repo->get_raw( $media_id, 'privacy' ) );
		$cloud_driver = null;

		// ...and only once the ORIGINAL is actually on that cloud.
		//
		// This block pushed every rung, plus the WebP and AVIF siblings, to the
		// CDN inline — six blocking round trips, ~7s of the upload request,
		// measured 2026-08-31. Uploads now write locally and queue the cloud
		// copy (see handle()), so doing this here both slowed the member down
		// and split a media across two tiers: thumbnails on the CDN while the
		// original was still local.
		//
		// The queued CloudOps::migrate_one() carries the variants across via
		// refresh_variant_urls(), so nothing is lost by waiting. When the
		// original already lives on cloud — a re-generate, a backfill, a
		// migrated library — the original's location says so and the push
		// happens here exactly as before.
		$original_on_cloud = ! ( $this->storage->get_driver_for_location( $media_id ) instanceof LocalDriver );

		if ( 'local' !== $driver_slug && $is_public && $original_on_cloud ) {
			/** This filter is documented in includes/Services/StorageService.php */
			$candidate = apply_filters( 'mvs_storage_driver', null, $driver_slug );
			if ( $candidate instanceof StorageDriverInterface ) {
				$cloud_driver = $candidate;
			}
		}
		// Cloud destination dir for variant siblings. MUST come from the
		// MEDIA's stable file_path column (e.g. "2026/05") — NOT from the
		// local $file_path. Backfill flows pass a temp-dir source path
		// (`/var/folders/.../T/.../foo.jpg`) which would otherwise produce
		// nonsense cloud paths like `wpmediaverse/var/folders/.../foo-300x179.jpg`.
		// Driver itself prepends `wpmediaverse/` so we don't include it here.
		$media_rel_path = (string) $repo->get_raw( $media_id, 'file_path' );
		$cloud_rel_dir  = dirname( $media_rel_path );
		if ( '.' === $cloud_rel_dir || '' === $cloud_rel_dir ) {
			$cloud_rel_dir = '';
		}

		// Variant write surface — single writer for every thumb_*/_webp/_avif
		// meta key. See `MediaVariantWriter` for the path-meta gate and
		// `VariantSpec::compute_rel_path` for the relative-path computation.
		$writer    = \WPMediaVerse\Core\Plugin::container()->get( 'variant_writer' );
		$image_opt = \WPMediaVerse\Core\Plugin::container()->get( 'image_optimization' );

		foreach ( $generated as $size_name => $data ) {
			$local_thumb_url  = $base_url . '/' . $data['file'];
			$local_thumb_path = trailingslashit( dirname( $file_path ) ) . $data['file'];
			$rel_variant_path = VariantSpec::compute_rel_path( $rel_dir, $cloud_rel_dir, $data['file'] );

			// Per-variant optimization pass — dispatches mvs_optimize_image so
			// external compressors can process the thumbnail. The internal
			// re-compression pass skips variants (they're already minimal).
			$variant_ctx = array(
				'media_id' => $media_id,
				'variant'  => $size_name,
				'mime'     => $mime,
				'user_id'  => (int) $repo->get_raw( $media_id, 'post_author' ),
			);
			$image_opt->optimize( $local_thumb_path, $variant_ctx );
			$variant_webp_local = $image_opt->emit_webp_sibling( $local_thumb_path, $variant_ctx );
			$variant_avif_local = $image_opt->emit_avif_sibling( $local_thumb_path, $variant_ctx );

			$primary_spec = VariantSpec::for_image_variant( $media_id, $size_name, $rel_variant_path, $local_thumb_path );
			$stored_url   = $local_thumb_url;

			if ( $cloud_driver ) {
				/**
				 * Filter the thumbnail URL when on a cloud driver.
				 *
				 * Returning a non-empty string SHORT-CIRCUITS the per-size
				 * cloud upload — the URL you return is stored as the thumb
				 * meta directly. Use this to delegate resizing to a CDN
				 * URL-parameter service (BunnyCDN Optimizer, Cloudflare
				 * Images, CloudFront with Lambda@Edge resize, Imgix, etc.).
				 *
				 * @since 1.2.1
				 *
				 * @param string $url      Empty string by default (= upload size variant).
				 * @param string $size     Size key: large / medium / thumb.
				 * @param int    $media_id Media ID.
				 */
				$filtered = (string) apply_filters( 'mvs_cloud_thumbnail_url', '', $size_name, $media_id );

				if ( '' !== $filtered ) {
					$stored_url = $filtered;
				} elseif ( $cloud_driver->store( $local_thumb_path, $rel_variant_path ) ) {
					$stored_url = (string) $cloud_driver->url( $rel_variant_path );
				} else {
					LoggerService::warning(
						'upload',
						sprintf( 'Cloud thumbnail upload failed for media #%d size %s - falling back to local URL', $media_id, $size_name ),
						array(
							'media_id' => $media_id,
							'size'     => $size_name,
							'driver'   => $driver_slug,
						)
					);
				}
			}

			$writer->record( $primary_spec, $stored_url );

			// WebP sibling — same dir + basename, .webp ext. Sibling rel path
			// is derived from the primary spec so it can never diverge.
			// Failure to push to cloud is non-fatal.
			if ( null !== $variant_webp_local && file_exists( $variant_webp_local ) ) {
				$webp_spec     = VariantSpec::for_webp_sibling( $primary_spec, $variant_webp_local );
				$webp_filename = basename( $webp_spec->rel_path() );
				if ( $cloud_driver ) {
					if ( $cloud_driver->store( $webp_spec->local_path(), $webp_spec->rel_path() ) ) {
						$writer->record( $webp_spec, (string) $cloud_driver->url( $webp_spec->rel_path() ) );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					@unlink( $webp_spec->local_path() );
				} else {
					$writer->record( $webp_spec, $base_url . '/' . $webp_filename );
				}
			}

			// AVIF sibling — same plumbing as WebP, gated on mvs_generate_avif.
			if ( null !== $variant_avif_local && file_exists( $variant_avif_local ) ) {
				$avif_spec     = VariantSpec::for_avif_sibling( $primary_spec, $variant_avif_local );
				$avif_filename = basename( $avif_spec->rel_path() );
				if ( $cloud_driver ) {
					if ( $cloud_driver->store( $avif_spec->local_path(), $avif_spec->rel_path() ) ) {
						$writer->record( $avif_spec, (string) $cloud_driver->url( $avif_spec->rel_path() ) );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					@unlink( $avif_spec->local_path() );
				} else {
					$writer->record( $avif_spec, $base_url . '/' . $avif_filename );
				}
			}
		}

		// WP's multi_resize() skips sizes that would upscale the source. For
		// example a 500px image never gets a 1024px "large" variant. That
		// leaves thumb_large meta empty, forcing every consumer to walk the
		// fallback chain. Backfill any missing size with the original file
		// URL — it IS the largest available version of the image.
		// Storage-internal: must be the raw stored URL — persisting a
		// signed URL into the meta table would freeze the token.
		// For videos/audio the media's file_url is the source media file (e.g.
		// an .mp4), NOT an image — using it as a thumbnail fallback is what wrote
		// a video URL into thumb_* and broke video thumbnails on My Media and
		// Activity. When file_url is not an image, fall back to the image source
		// we actually resized ($file_path — the staged poster frame) instead.
		// Images keep using file_url so cloud/CDN originals are preserved.
		$file_url          = $repo->get_raw( $media_id, 'file_url' );
		$file_url_is_image = is_string( $file_url ) && '' !== $file_url
			&& preg_match( '#\.(jpe?g|png|gif|webp|avif)(?:[?\#].*)?$#i', $file_url );

		$fallback_url = $file_url_is_image
			? $file_url
			: trailingslashit( $base_url ) . basename( $file_path );
		$fallback_rel = $file_url_is_image
			? $media_rel_path
			: VariantSpec::compute_rel_path( $rel_dir, $cloud_rel_dir, basename( $file_path ) );

		if ( $fallback_url ) {
			foreach ( array_keys( $sizes ) as $size_name ) {
				if ( ! isset( $generated[ $size_name ] ) ) {
					// Fallback for an unreachable size. Re-use the writer so the
					// legacy URL meta + _path meta stay in lockstep with the loop
					// above.
					$fallback_spec = VariantSpec::for_image_variant(
						$media_id,
						$size_name,
						$fallback_rel,
						$file_path // best on-disk source we have for this size
					);
					$writer->record( $fallback_spec, $fallback_url );
				}
			}
		}

		/**
		 * Fires after thumbnails have been generated and stored.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $media_id  Media ID.
		 * @param array  $generated Array of generated thumbnail data keyed by size name.
		 * @param string $file_path Absolute path to the source image.
		 */
		do_action( 'mvs_after_thumbnail_generation', $media_id, $generated, $file_path );

		return true;
	}

	/**
	 * Thumbnail size specification — single source of truth for Free + Pro.
	 *
	 * Filterable via `mvs_thumbnail_sizes` so themes/add-ons can tune the sizes
	 * without patching core. Keys become the meta suffix (`thumb_large` etc.);
	 * values are `width`, `height`, `crop` as consumed by WP_Image_Editor::multi_resize().
	 *
	 * The `large` rung is the primary display/feed size and is owner-configurable
	 * via the "Large image size" setting (`mvs_large_image_size`, default 1024px),
	 * so a site can pick a custom display dimension (e.g. 800px) with no code. It
	 * is the single point every generator (fresh upload, CLI regenerate, admin
	 * "Repair thumb") reads, so changing it stays consistent everywhere. `medium`
	 * (grid) and `thumb` remain fixed. The value is clamped here as a second guard
	 * so a legacy/direct option write that bypassed the sanitizer can never emit
	 * an absurd rung.
	 *
	 * @since 1.1.3
	 *
	 * @return array<string,array{width:int,height:int,crop:bool}>
	 */
	public static function get_thumbnail_sizes(): array {
		$large = (int) get_option( 'mvs_large_image_size', 1024 );
		if ( $large <= 0 ) {
			$large = 1024;
		}
		$large = max( 100, min( 4096, $large ) );

		$sizes = array(
			'large'  => array(
				'width'  => $large,
				'height' => $large,
				'crop'   => false,
			),
			'medium' => array(
				'width'  => 300,
				'height' => 300,
				'crop'   => false,
			),
			'thumb'  => array(
				'width'  => 150,
				'height' => 150,
				'crop'   => true,
			),
		);

		/**
		 * Filters the thumbnail sizes generated during upload and import.
		 *
		 * @since 1.1.3
		 *
		 * @param array<string,array{width:int,height:int,crop:bool}> $sizes Size spec.
		 */
		return (array) apply_filters( 'mvs_thumbnail_sizes', $sizes );
	}

	/**
	 * Guarantee at least one thumbnail meta row exists for a media item.
	 *
	 * Called when `multi_resize()` fails, when GD/Imagick are unavailable, or
	 * when the source file is missing. Persists `file_url` as `thumb_large` so
	 * grids, BuddyPress activity, and the lightbox always resolve to a usable
	 * URL. Image mime only — video/audio URLs must never be written here.
	 *
	 * @param int $media_id Media ID.
	 * @return bool True if a fallback was written, false otherwise.
	 */
	private function ensure_fallback_thumbs( int $media_id ): bool {
		$media_type = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'media_type' );
		if ( 'image' !== $media_type ) {
			return false;
		}

		// Presence check — raw read, not URL emission.
		if ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'thumb_large' ) ) {
			return false;
		}

		// Storage-internal: backfill thumb_large with the raw stored
		// file_url so the read-side signs both consistently. Must be the
		// raw value — storing a signed URL here would persist a token in
		// the meta table and break re-signing on the next request.
		$file_url = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'file_url' );
		if ( '' === $file_url ) {
			return false;
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'thumb_large', $file_url );
		$media_rel = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'file_path' );
		// Only persist `_path` when `file_path` is a clean relative shape —
		// imported records may carry absolute filesystem paths there. See
		// the `$path_meta_ok` gate in generate_thumbnails() for the rationale.
		if ( '' !== $media_rel && 0 !== strpos( $media_rel, '/' ) && ! preg_match( '#^[A-Za-z]:[\\\\/]#', $media_rel ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'thumb_large_path', $media_rel );
		}
		return true;
	}

	/**
	 * Extract a video's embedded poster frame and run the thumbnail pipeline.
	 *
	 * Shared by the Free upload path and Pro importers so Free uploads and Pro
	 * migrations/CLI imports behave identically. Uses WP core's getID3-powered
	 * `wp_read_video_metadata()` — no ffmpeg, no shell. Videos without an
	 * embedded cover (screen recordings, some webm) fall through to the
	 * play-icon placeholder in MediaDisplayHelper.
	 *
	 * @since 1.1.3
	 *
	 * @param int        $media_id    Media ID.
	 * @param string     $file_path   Absolute path to the video file.
	 * @param array|null $video_meta  Optional pre-fetched wp_read_video_metadata() result.
	 * @return bool True when real thumbnails were generated, false otherwise.
	 */
	public function generate_video_poster_thumbnails( int $media_id, string $file_path, ?array $video_meta = null ): bool {
		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		if ( null === $video_meta ) {
			if ( ! function_exists( 'wp_read_video_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}
			$video_meta = wp_read_video_metadata( $file_path );
			if ( ! is_array( $video_meta ) ) {
				return false;
			}
		}

		$poster = \WPMediaVerse\Core\Plugin::container()->get( 'poster' );

		// Path A — video has an embedded cover atom (phone-shot footage
		// usually does). Save the bytes to disk and feed through the normal
		// thumbnail pipeline.
		if ( ! empty( $video_meta['image']['data'] ) ) {
			$poster_path = $poster->stage_bytes( $media_id, $video_meta['image'] );
			if ( $poster_path && file_exists( $poster_path ) ) {
				return $this->generate_thumbnails(
					$media_id,
					$poster_path,
					(string) ( $video_meta['image']['mime'] ?? 'image/jpeg' )
				);
			}
		}

		// No embedded cover atom. MediaVerse embeds media, it does not process it
		// — there is no ffmpeg frame-grab (that shell-out was host-dependent and
		// tripped security scanners). A cover-less video keeps the play-icon
		// placeholder / default poster; the browser can also stage a first frame
		// client-side via stage_client_frame().
		return false;
	}

	// Video Path B (ffmpeg), Path A (getID3 cover atom), client frame staging,
	// and ffmpeg-binary resolution all moved to `Services\PosterService` in
	// 1.5.0 — there is now one owner of every write to wpmediaverse/posters/.
	// Callers above resolve `Plugin::container()->get('poster')`.

	/**
	 * Find existing media by file hash.
	 *
	 * @param string $hash SHA-256 hash.
	 * @return int|null Existing media ID or null.
	 */
	private function find_by_hash( string $hash, int $user_id ): ?int {
		$media_id = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->find_by_hash( (string) $hash, $user_id );

		return $media_id ? (int) $media_id : null;
	}

	/**
	 * Initialize a stats row for a media item.
	 *
	 * @param int $media_id Media post ID.
	 */
	private function init_stats( int $media_id ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
	}

	/**
	 * Queue the cloud copy of a freshly uploaded media.
	 *
	 * The upload itself always writes to local disk (see handle()), so this is
	 * pure catch-up work: copy the original and its variants to the configured
	 * cloud and rewrite the stored URLs. CloudOps::migrate_one() already does
	 * exactly that, including refreshing every variant URL and refusing to push
	 * non-public media to a public bucket, so this only has to schedule it.
	 *
	 * Falls back to running inline when Action Scheduler is absent, matching
	 * how the AI pipeline degrades (Plugin::queue_ai_processing). Inline is the
	 * old, slow behaviour rather than a broken one.
	 *
	 * @since 2.4.0
	 *
	 * @param int $media_id Media ID.
	 * @return void
	 */
	public static function queue_cloud_sync( int $media_id ): void {
		if ( $media_id <= 0 ) {
			return;
		}

		if ( ! \WPMediaVerse\Core\Jobs::async( 'mvs_cloud_sync_media', array( 'media_id' => $media_id ) ) ) {
			self::run_cloud_sync( $media_id );
		}
	}

	/**
	 * Queue the reverse trip: pull a demoted media's bytes back from cloud.
	 *
	 * @since 2.5.1
	 *
	 * @param int $media_id Media ID.
	 * @return void
	 */
	public static function queue_cloud_repatriation( int $media_id, bool $rotate = false ): void {
		// Same test run_cloud_repatriation() starts with: on local storage there
		// is no cloud copy to bring home, so do not queue a job per photo that
		// would only return (an album of thousands made private queued
		// thousands of no-op jobs,
		$source = (string) get_option( 'mvs_storage_driver', 'local' );
		if ( $media_id <= 0 || '' === $source || 'local' === $source ) {
			return;
		}
		// A local-only file (documents) never had a cloud copy. Not is_on_cloud(): on a privacy change the URLs are
		// localized first (priority 5), so the row already reads "local" while the CDN still holds the bytes.
		if ( \WPMediaVerse\Core\Plugin::container()->get( 'storage' )->is_local_only( $media_id ) ) {
			return;
		}

		// The paths as they are NOW: the local rotation that follows in this request renames the local files and
		// rewrites the stored paths, so the job could not otherwise tell which objects the CDN actually holds.
		$paths = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_stored_file_paths( $media_id );

		// A privacy flipped twice before the job runs needs one trip home, not two.
		$args = array(
			'media_id' => $media_id,
			'paths'    => array_values( array_map( 'strval', $paths ) ),
			'rotate'   => $rotate,
		);
		if ( ! \WPMediaVerse\Core\Jobs::async_once( 'mvs_cloud_repatriate_media', array( $args ) ) ) {
			self::run_cloud_repatriation( $media_id, $args['paths'], $rotate );
		}
	}

	/**
	 * The four values of a repatriation job, whichever way the scheduler delivered them.
	 *
	 * Current jobs carry ONE array (media_id, paths, rotate, attempt). A job queued by an earlier 2.7.1 build
	 * carried the same four values as separate arguments, because Action Scheduler and WP-Cron both spread a
	 * payload into the hook's arguments; those still run.
	 *
	 * @since 2.7.1
	 *
	 * @param mixed $first   The array, or the media id of an older job.
	 * @param mixed $paths   Older job: original paths.
	 * @param mixed $rotate  Older job: whether to rotate the local names.
	 * @param mixed $attempt Older job: attempt number.
	 * @return array{media_id:int,paths:string[],rotate:bool,attempt:int,exact:bool}
	 */
	public static function repatriation_job_args( $first, $paths = null, $rotate = null, $attempt = null ): array {
		$job = is_array( $first )
			? $first
			: array(
				'media_id' => $first,
				'paths'    => $paths,
				'rotate'   => $rotate,
				'attempt'  => $attempt,
			);

		return array(
			'media_id' => (int) ( $job['media_id'] ?? 0 ),
			'paths'    => array_values( array_map( 'strval', (array) ( $job['paths'] ?? array() ) ) ),
			'rotate'   => ! empty( $job['rotate'] ),
			'attempt'  => max( 1, (int) ( $job['attempt'] ?? 1 ) ),
			'exact'    => ! empty( $job['exact'] ),
		);
	}

	/**
	 * Bring a no-longer-public media home and delete the cloud copy.
	 *
	 * Public media lives on the CDN; everything else is local-only
	 * (StorageService::get_driver_for_privacy()). A media that was public and
	 * is made private had only half of that enforced: its URLs were re-pointed
	 * at the local copies, so the plugin stopped serving the CDN - but the
	 * object stayed in the bucket, readable by anyone still holding its URL.
	 * Free's listener comment described "Pro listeners (Bunny purge, S3 delete)"
	 * that were never written, so nothing deleted it. Revoking access left the
	 * old link working.
	 *
	 * Reuses the same seam as the forward trip rather than growing per-driver
	 * cleanup: migrate_one() moves the original and every recorded variant, and
	 * with $keep_source false it deletes them from the cloud once the local
	 * copies verify. Cloud to local is explicitly allowed by its privacy gate.
	 *
	 * @since 2.5.1
	 *
	 * Two things beyond the move home, both found by the 2.7.1 audit:
	 *
	 * - The objects the CDN really holds are the ones named in $original_paths (read when the change happened).
	 *   Local rotation may have renamed the local files since, so deleting by the current paths alone left the
	 *   original CDN objects public. Once the files are verified home, every original path that differs from a
	 *   current one is deleted from the cloud too.
	 * - A take-down ($rotate) also rotates the local copies now: at the end of the request the item still looked
	 *   cloud-backed, so the rotation had nothing to rename.
	 *
	 * @param int      $media_id       Media ID.
	 * @param string[] $original_paths Stored paths when the change happened (empty: current paths only).
	 * @param bool     $rotate         Rotate the local files after the move (take-downs).
	 * @param int      $attempt        1-based attempt, for the retry on failure.
	 * @return void
	 */
	public static function run_cloud_repatriation( int $media_id, array $original_paths = array(), bool $rotate = false, int $attempt = 1, bool $exact = false ): void {
		$source = (string) get_option( 'mvs_storage_driver', 'local' );

		if ( '' === $source || 'local' === $source ) {
			return;
		}

		$paths = array_values( array_map( 'strval', $original_paths ) );

		// A retry that only has deletes left: delete exactly these objects, nothing else.
		if ( $exact ) {
			$failed = array();
			CloudOps::delete_stale_objects( $source, $paths, $failed );
			if ( $failed ) {
				self::retry_repatriation( $media_id, $failed, false, $attempt, true );
			}
			return;
		}

		// Deleted since the job was queued: the delete handed every stored path to the storage cleanup, which removes
		// it from every driver, cloud included. Nothing is left to bring home, so no retries and no "may still be
		// reachable" warning.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return;
		}

		$result = CloudOps::migrate_one( (int) $media_id, $source, 'local', false );

		// A local-only file (documents) never went to the cloud: nothing to bring home. Also ends jobs queued for one
		// before reconcile_cloud() learned to skip them.
		if ( 'skipped-local-only' === ( $result['status'] ?? '' ) ) {
			return;
		}

		if ( ! empty( $result['ok'] ) ) {
			$current = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_stored_file_paths( $media_id );
			$failed  = array();
			CloudOps::delete_stale_objects( $source, array_diff( $paths, array_map( 'strval', $current ) ), $failed );
			if ( $rotate ) {
				MediaFileRotator::rotate( $media_id );
			}
			// A delete the old storage refused is not done: the object keeps serving the old link. Keep trying, later.
			$failed = array_values( array_unique( array_merge( $failed, array_map( 'strval', (array) ( $result['leftover'] ?? array() ) ) ) ) );
			if ( $failed ) {
				self::retry_repatriation( $media_id, $failed, false, $attempt, true );
			}
			return;
		}

		// Try again a few times before giving up: a cloud that is briefly down must not leave the copy public.
		self::retry_repatriation( $media_id, $paths, $rotate, $attempt, false );

		LoggerService::warning(
			'storage',
			'Could not bring a now-private media back from cloud; its bytes may still be reachable at the old CDN URL.',
			array(
				'media_id' => (int) $media_id,
				'source'   => $source,
				'status'   => $result['status'] ?? 'unknown',
				'error'    => $result['error'] ?? '',
			)
		);
	}

	/**
	 * Delays before each later try of a repatriation: 5 and 10 minutes, then 1 hour, 6 hours and a day.
	 * Six tries in all; after the last one the failure stays in the log for the owner.
	 *
	 * @var int[]
	 */
	private const REPATRIATION_DELAYS = array( 300, 600, 3600, 21600, 86400 );

	/**
	 * Schedule the next try of a repatriation, unless the tries are used up.
	 *
	 * @param int      $media_id Media id.
	 * @param string[] $paths    Original paths (or, for an exact retry, the objects still to delete).
	 * @param bool     $rotate   Rotate the local names when the job succeeds.
	 * @param int      $attempt  The try that just ran.
	 * @param bool     $exact    Delete exactly $paths and do nothing else.
	 * @return void
	 */
	private static function retry_repatriation( int $media_id, array $paths, bool $rotate, int $attempt, bool $exact ): void {
		$delay = self::REPATRIATION_DELAYS[ $attempt - 1 ] ?? 0;
		if ( $delay <= 0 ) {
			LoggerService::warning(
				'storage',
				'A cloud copy of a now-private media could not be removed after every retry; it may still be reachable at its old CDN URL.',
				array(
					'media_id' => $media_id,
					'paths'    => $paths,
				)
			);
			return;
		}

		\WPMediaVerse\Core\Jobs::at(
			time() + $delay,
			'mvs_cloud_repatriate_media',
			// One array, wrapped: Action Scheduler and WP-Cron both hand a payload to the hook as separate
			// arguments, so a bare associative array would reach the handler as its first value only.
			array(
				array(
					'media_id' => $media_id,
					'paths'    => $paths,
					'rotate'   => $rotate,
					'attempt'  => $attempt + 1,
					'exact'    => $exact,
				),
			)
		);
	}

	/**
	 * Put one item where the rule says: eligible and local goes to the cloud, ineligible and on the cloud comes home.
	 *
	 * Called after a restore, an approval and a change back to public, which used to leave the item where it was
	 * (a restored or re-approved item stayed local until an admin ran Migrate all; a held item synced at upload kept
	 * its public CDN copy).
	 *
	 * @since 2.7.1
	 *
	 * @param int $media_id Media ID.
	 * @return void
	 */
	public static function reconcile_cloud( int $media_id ): void {
		$driver = (string) get_option( 'mvs_storage_driver', 'local' );
		if ( $media_id <= 0 || '' === $driver || 'local' === $driver ) {
			return;
		}
		$storage  = \WPMediaVerse\Core\Plugin::container()->get( 'storage' );
		$eligible = $storage->is_cloud_eligible( $media_id );
		$on_cloud = $storage->is_on_cloud( $media_id );
		if ( $eligible && ! $on_cloud ) {
			self::queue_cloud_sync( $media_id );
		} elseif ( ! $eligible && $on_cloud ) {
			self::queue_cloud_repatriation( $media_id, true );
		}
	}

	/**
	 * Push one media's bytes to the configured cloud. The Action Scheduler
	 * callback for `mvs_cloud_sync_media`.
	 *
	 * Silent on failure BY DESIGN: the local file is already serving, so a
	 * cloud that is down, throttled or misconfigured costs the member nothing.
	 * The outcome is logged so an owner can see why media is still local.
	 *
	 * @since 2.4.0
	 *
	 * @param int $media_id Media ID.
	 * @return void
	 */
	public static function run_cloud_sync( int $media_id ): void {
		$target = (string) get_option( 'mvs_storage_driver', 'local' );

		// The owner may have switched back to local, or switched clouds, between
		// the upload and this job running. Re-read rather than trusting the
		// value captured at enqueue time.
		if ( '' === $target || 'local' === $target ) {
			return;
		}

		$result = CloudOps::migrate_one( (int) $media_id, 'local', $target, true );

		// A local-only file stays on this server by design; that is not a failed sync.
		if ( empty( $result['ok'] ) && 'skipped-local-only' !== ( $result['status'] ?? '' ) ) {
			LoggerService::warning(
				'storage',
				'Deferred cloud sync did not complete; media stays on local disk and continues to serve.',
				array(
					'media_id' => (int) $media_id,
					'target'   => $target,
					'status'   => $result['status'] ?? 'unknown',
					'error'    => $result['error'] ?? '',
				)
			);
		}
	}
}
