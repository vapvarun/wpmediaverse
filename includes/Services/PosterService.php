<?php
/**
 * Owns every write to `uploads/wpmediaverse/posters/` — a video's embedded
 * getID3 cover atom, audio ID3 art, and client-side canvas-captured frames.
 * No ffmpeg: MediaVerse embeds media, it does not process it, so a cover-less
 * video keeps the play-icon placeholder / default poster rather than being
 * frame-grabbed with a shell-out.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * PosterService is the single home for the `wpmediaverse/posters` directory
 * and the four code paths that put bytes there. Public methods are intentionally
 * narrow — one per source — so callers don't reimplement the directory choice
 * or filename convention.
 *
 * Filename convention (2.6.1+): `posters/YYYY/MM/<random>.<ext>` for source
 * bytes; size variants (`<random>-WxH.jpg`) are produced by the standard
 * `generate_thumbnails` pipeline against the staged source. Posters made before
 * 2.6.1 keep their `posters/<media_id>.<ext>` names and paths (stored in meta),
 * and stay on the signed /serve route because their names are guessable.
 *
 * @since 1.5.0
 */
class PosterService {

	/**
	 * Path relative to the WordPress uploads basedir, without trailing slash.
	 * Single source of truth for the posters subdirectory. The relative shape
	 * (no leading slash) is what `LocalDriver` / `BunnyCDN` / `R2` drivers
	 * accept.
	 */
	public const REL_DIR = 'wpmediaverse/posters';

	/**
	 * Absolute filesystem path to the posters directory; ensures it exists.
	 * Returns null when the uploads dir itself is unavailable or `mkdir` fails.
	 */
	public function dir(): ?string {
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			return null;
		}
		// Dated like every other upload, so the folder never collects every poster
		// the site has ever made.
		$dir = trailingslashit( $upload_dir['basedir'] ) . self::REL_DIR . '/' . gmdate( 'Y/m' );
		return wp_mkdir_p( $dir ) ? $dir : null;
	}

	/**
	 * A random file stem for a new poster.
	 *
	 * Posters named after the media id would let anyone guess the
	 * poster of any video, private ones included. A random stem (the same 16 hex
	 * characters FilenameStrategy gives originals) makes a poster reachable only
	 * through a URL MediaVerse handed out.
	 *
	 * @return string
	 */
	private function random_stem(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Persist a video / audio embedded cover (Path A — getID3 / ID3 art).
	 *
	 * @param int   $media_id Media ID (for log context).
	 * @param array $image    `image` array from wp_read_video_metadata() / ID3 reader.
	 *                        Must contain `data` (raw bytes) and optionally `mime`.
	 * @return string|null Absolute path of the staged poster, or null on failure.
	 */
	public function stage_bytes( int $media_id, array $image ): ?string {
		if ( empty( $image['data'] ) || ! is_string( $image['data'] ) ) {
			return null;
		}

		$mime = isset( $image['mime'] ) ? (string) $image['mime'] : 'image/jpeg';
		$ext  = 'image/png' === $mime ? 'png' : ( 'image/webp' === $mime ? 'webp' : 'jpg' );

		$dir = $this->dir();
		if ( null === $dir ) {
			LoggerService::warning(
				'upload',
				sprintf( 'Could not create posters directory for media #%d', $media_id ),
				array( 'media_id' => $media_id )
			);
			return null;
		}

		$path = trailingslashit( $dir ) . $this->random_stem() . '.' . $ext;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$bytes = file_put_contents( $path, $image['data'] );

		if ( false === $bytes || 0 === $bytes ) {
			LoggerService::warning(
				'upload',
				sprintf( 'Failed to write video poster for media #%d', $media_id ),
				array( 'media_id' => $media_id )
			);
			return null;
		}

		$this->record_source( $media_id, $path );
		return $path;
	}

	/**
	 * Stage a client-captured video thumbnail (JS canvas first-frame) into
	 * the posters directory. Caller is expected to feed the returned path
	 * back into `UploadService::generate_thumbnails()` for size variants.
	 *
	 * The source `$tmp_path` is moved (copy + unlink) into place.
	 *
	 * @param int    $media_id Media ID (records the source path).
	 * @param string $tmp_path Absolute path to the uploaded tmpfile.
	 * @return string|null Absolute path of the staged poster, or null on failure.
	 */
	public function stage_client_frame( int $media_id, string $tmp_path ): ?string {
		// A client-supplied cover is still a file from a member: it must be a small image by CONTENT. It used to be
		// copied into the media tree as random.jpg whatever it held (a PDF, an executable, a huge blob).
		$mime = \WPMediaVerse\Core\MediaTypes::sniff( $tmp_path );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return null;
		}
		if ( null !== \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->reject_hostile_image( $tmp_path, $mime ) ) {
			return null;
		}
		$size = filesize( $tmp_path );
		if ( false === $size || $size > min( 5 * MB_IN_BYTES, \WPMediaVerse\Core\SettingsHelper::get_max_upload_size() ) ) {
			return null;
		}

		$dir = $this->dir();
		if ( null === $dir ) {
			return null;
		}
		$dest = trailingslashit( $dir ) . $this->random_stem() . '.jpg';
		if ( ! copy( $tmp_path, $dest ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		@unlink( $tmp_path );
		$this->record_source( $media_id, $dest );
		return $dest;
	}

	/**
	 * Record the cover's source image as one of the item's files.
	 *
	 * The sizes made from it are recorded under thumb_*_path, but the source
	 * itself was recorded nowhere, so deleting a video left it on disk forever
	 * and no rename or cloud move could find it. A `*_path` key puts it in
	 * MediaRepository::get_stored_file_paths(), which every one of those uses.
	 *
	 * @param int    $media_id Media id.
	 * @param string $abs      Absolute path of the staged source.
	 * @return void
	 */
	private function record_source( int $media_id, string $abs ): void {
		$base = trailingslashit( wp_upload_dir()['basedir'] ) . 'wpmediaverse/';
		if ( 0 === strpos( $abs, $base ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'poster_source_path', substr( $abs, strlen( $base ) ) );
		}
	}
}
