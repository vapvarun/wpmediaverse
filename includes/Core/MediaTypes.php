<?php
/**
 * The canonical media_type vocabulary.
 *
 * `mvs_media_index` holds every library item, and `media_type` is the column that
 * says which library an item belongs to. This class is the single source for that
 * vocabulary — admin, REST and the services all read it here rather than each
 * carrying its own list.
 *
 * @package WPMediaVerse
 * @since   2.4.0
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical media_type groups.
 *
 * @since 2.4.0
 */
final class MediaTypes {

	/**
	 * Types that belong to the media library.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const MEDIA = array( 'image', 'video', 'audio' );

	/**
	 * Types that belong to the document library.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const DOCUMENTS = array( 'document' );

	/**
	 * Every type this plugin recognises.
	 *
	 * Anything not listed here — an empty string, or the `legacy_document` rows the
	 * pre-1.2.3 catch-all produced — belongs to NEITHER library. That is deliberate:
	 * an untyped row is a data defect, not content, and a surface that shows it is
	 * showing a bug to a member.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const ALL = array( 'image', 'video', 'audio', 'document' );

	/**
	 * Rows the pre-1.2.3 catch-all classified by elimination.
	 *
	 * `UploadService::get_media_type()` used to return `'document'` for anything that
	 * was not image/video/audio — the inverse of an allowlist. Migrator v26 re-types
	 * those rows to this value so they can be told apart from documents a member
	 * deliberately uploaded. They stay readable at their permalink and appear in no
	 * library listing.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const LEGACY_DOCUMENT = 'legacy_document';

	/**
	 * What the MEDIA LIBRARY shows. Media, and only media.
	 *
	 * **OWNER DECISION: "documents type will never display at media grid."**
	 * This constant does not carry `legacy_document`: hiding those rows can look
	 * like removing content a member can see, but the quarantined PDF renders
	 * in Explore as a **broken image tile** — a dark rectangle with a
	 * missing-image glyph. A grid is a grid of pictures. A PDF has no picture,
	 * so "keeping it visible" does not keep anything visible; it publishes a
	 * defect.
	 *
	 * **Absent beats broken.** These rows stay fully readable at their permalink,
	 * stay in the database, and stay countable — they simply stop being offered to
	 * surfaces that can only draw them wrong.
	 *
	 * They are still NOT in `DOCUMENTS`: they never passed
	 * `DocumentTypes::resolve()`, have no folder and no extraction, so the
	 * document library must not claim them either. Adopting one is a deliberate,
	 * owner-initiated migration, never an upgrade side effect. `legacy_document`
	 * is a quarantine, and a quarantine belongs to neither library.
	 *
	 * Production Rule 3 is satisfied by `library_types()`, not by keeping the old
	 * behaviour: a site that wants those rows back in its grids adds one filter.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const MEDIA_LIBRARY = array( 'image', 'video', 'audio' );

	/**
	 * What the DOCUMENT LIBRARY's public listing shows.
	 *
	 * Wider than `DOCUMENTS` on purpose, and this is what resolves the problem the
	 * broken Explore tile exposed. Two different questions were being answered by
	 * one constant:
	 *
	 *   - *"whose drive is this in?"* — `DOCUMENTS`, real documents only. A
	 *     `legacy_document` has no folder and no extraction, so no drive claims it.
	 *   - *"what does the document page list?"* — this, which includes the legacy
	 *     rows, because a document listing renders a **row with a type chip**, not
	 *     an image tile. A quarantined PDF draws perfectly here and drew a broken
	 *     rectangle in the media grid.
	 *
	 * So the legacy rows are not hidden, they are relocated: out of the surface
	 * that could only render them wrong, into the one built for exactly their
	 * shape. That is a better answer than either of the two this replaced —
	 * keeping them in the media grid (broken) or dropping them entirely (content
	 * a member can see today, gone).
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const DOCUMENT_LIBRARY = array( 'document', 'legacy_document' );

	/**
	 * The media-library type group, filtered.
	 *
	 * Production Rule 3 escape hatch for the exclusion above. A site that ran
	 * pre-1.2.3 with PDFs enabled and would rather show those rows than hide them
	 * can restore the previous behaviour in one line:
	 *
	 *     add_filter(
	 *         'mvs_media_library_types',
	 *         fn( $types ) => array_merge( $types, array( \WPMediaVerse\Core\MediaTypes::LEGACY_DOCUMENT ) )
	 *     );
	 *
	 * The trade it re-accepts is the broken tile, so the docblock says so rather
	 * than presenting it as a neutral preference.
	 *
	 * Values outside the known vocabulary are dropped — a filter cannot widen a
	 * listing into rows this plugin has no idea how to render.
	 *
	 * @since 2.4.0
	 *
	 * @return string[]
	 */
	public static function library_types(): array {
		/**
		 * Filters the media_type group that media listings show.
		 *
		 * @since 2.4.0
		 *
		 * @param string[] $types Default MediaTypes::MEDIA_LIBRARY.
		 */
		$types = (array) apply_filters( 'mvs_media_library_types', self::MEDIA_LIBRARY );

		$known = array_merge( self::ALL, array( self::LEGACY_DOCUMENT ) );
		$types = array_values( array_intersect( $types, $known ) );

		return $types ?: self::MEDIA_LIBRARY;
	}

	/**
	 * Build a `media_type IN (…)` fragment and its parameters.
	 *
	 * ALWAYS a positive list. Never `!= ''`, never `NOT IN`.
	 *
	 * The difference is not stylistic. `MediaController`'s feed constrained with
	 * `media_type != ''` — an exclusion — which passed every future type straight
	 * through, and the same shape caused the trashed-media leak (`68113454`), whose
	 * query also carried a `media_type` predicate and still served trashed items to
	 * the feed and the mobile app. An exclusion answers "what do I not want today";
	 * an inclusion answers "what is this surface for", which is the question that
	 * stays correct when a new type is added.
	 *
	 * @since 2.4.0
	 *
	 * @param string[] $types  One of the group constants, or an explicit subset.
	 * @param string   $column Qualified column name, e.g. 'm.media_type'.
	 * @return array{0:string,1:string[]} SQL fragment and its ordered parameters.
	 */
	public static function in_clause( array $types, string $column = 'media_type' ): array {
		// Validate against every value this plugin may legitimately store, which
		// includes the legacy quarantine value — otherwise MEDIA_LIBRARY would be
		// silently narrowed back to MEDIA here and the promise above broken again.
		$known = array_merge( self::ALL, array( self::LEGACY_DOCUMENT ) );
		$types = array_values( array_intersect( $types, $known ) );

		if ( empty( $types ) ) {
			// An empty group must match nothing, never everything — failing open
			// here would undo the whole point of the class.
			return array( '1 = 0', array() );
		}

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		return array( "{$column} IN ({$placeholders})", $types );
	}

	/**
	 * Whether a stored value is a type this plugin recognises.
	 *
	 * @since 2.4.0
	 *
	 * @param string $type Stored media_type value.
	 * @return bool
	 */
	public static function is_known( string $type ): bool {
		return in_array( $type, self::ALL, true );
	}

	/**
	 * The MIME type of a file's bytes: finfo when the fileinfo extension is loaded, otherwise WordPress's own check
	 * (real image bytes, the original file name for the rest), so a host without fileinfo still accepts uploads.
	 *
	 * @since 2.7.0
	 *
	 * @param string $path File on disk (an upload's tmp_name).
	 * @param string $name The file's original name.
	 * @return string MIME type, or '' when unknown.
	 */
	public static function sniff( string $path, string $name = '' ): string {
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$mime  = $finfo ? finfo_file( $finfo, $path ) : false;
			return is_string( $mime ) ? self::audio_only_container( $mime, $path ) : '';
		}

		$check = wp_check_filetype_and_ext( $path, '' !== $name ? $name : basename( $path ) );
		return is_string( $check['type'] ) ? $check['type'] : '';
	}

	/**
	 * finfo names the container, not what is in it: a voice note recorded in the browser (WebM with only an Opus
	 * track, or Safari's MP4 with only an AAC track) comes back as video/webm or video/mp4. Read the track list in
	 * the file's header and call a file with sound and no picture audio, so it is checked and stored as audio.
	 *
	 * @since 2.8.0
	 *
	 * @param string $mime Type finfo gave.
	 * @param string $path File on disk.
	 * @return string
	 */
	public static function audio_only_container( string $mime, string $path ): string {
		if ( 'video/webm' !== $mime && 'video/mp4' !== $mime ) {
			return $mime;
		}
		// The track list must sit whole in the first 256 KB; any doubt (cut off, unreadable, a video codec) keeps it video.
		$head  = (string) file_get_contents( $path, false, null, 0, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$is_mp4 = 'video/mp4' === $mime;
		$tracks = $is_mp4 ? self::mp4_moov( $head ) : self::webm_tracks( $head );
		if ( null === $tracks ) {
			return $mime;
		}
		if ( $is_mp4 ) {
			// Each track's hdlr box names its kind: 'soun' for sound; anything else ('vide', 'pict', ...) is a picture.
			// 'mdir' and 'ID32' are the metadata box's own hdlr, not a track.
			preg_match_all( '/hdlr.{8}(.{4})/s', $tracks, $kinds );
			$kinds = array_values( array_diff( array_unique( $kinds[1] ), array( 'mdir', 'ID32' ) ) );
			return array( 'soun' ) === $kinds ? 'audio/mp4' : $mime;
		}
		// Matroska codec ids: V_ is any video codec, A_ an audio one.
		return str_contains( $tracks, 'A_' ) && ! str_contains( $tracks, 'V_' ) ? 'audio/webm' : $mime;
	}

	/**
	 * The whole moov box of an MP4 header (walking the top-level boxes), or null when it is not all there.
	 *
	 * @param string $head File's first bytes.
	 * @return string|null
	 */
	private static function mp4_moov( string $head ): ?string {
		$at  = 0;
		$end = strlen( $head );
		while ( $at + 8 <= $end ) {
			$size = (int) unpack( 'N', substr( $head, $at, 4 ) )[1];
			$type = substr( $head, $at + 4, 4 );
			if ( 1 === $size && $at + 16 <= $end ) {
				$size = (int) unpack( 'J', substr( $head, $at + 8, 8 ) )[1];
			}
			if ( $size < 8 ) {
				return null;
			}
			if ( 'moov' === $type ) {
				return $at + $size <= $end ? substr( $head, $at, $size ) : null;
			}
			$at += $size;
		}
		return null;
	}

	/**
	 * The whole Tracks element of a WebM header, or null when it is not all there.
	 *
	 * @param string $head File's first bytes.
	 * @return string|null
	 */
	private static function webm_tracks( string $head ): ?string {
		$at = strpos( $head, "\x16\x54\xAE\x6B" );
		if ( false === $at || ! isset( $head[ $at + 4 ] ) ) {
			return null;
		}
		// EBML size: the first byte's leading zeros give the length, the rest of its bits start the value.
		$first = ord( $head[ $at + 4 ] );
		$len   = 1;
		while ( $len <= 8 && ! ( $first & ( 0x80 >> ( $len - 1 ) ) ) ) {
			++$len;
		}
		if ( $len > 8 || $at + 4 + $len > strlen( $head ) ) {
			return null;
		}
		$size = $first & ( 0xFF >> $len );
		for ( $k = 1; $k < $len; $k++ ) {
			$size = ( $size << 8 ) | ord( $head[ $at + 4 + $k ] );
		}
		$start = $at + 4 + $len;
		return $start + $size <= strlen( $head ) ? substr( $head, $start, $size ) : null;
	}

	/**
	 * The MIME type the allowed lists use for a sniffed type.
	 *
	 * PHP's finfo reports an MP4 whose container brand is M4V (Apple, HandBrake, many
	 * stock clips) as video/x-m4v, and one branded QuickTime (iPhone, screen
	 * recorders, several editors; a .mov or a .mp4) as video/quicktime. Both are the
	 * same ISO container family as MP4, so they are checked against video/mp4:
	 * allowed when the owner allows MP4, refused when not. QuickTime follows
	 * WordPress: it counts only while WordPress itself allows video/quicktime
	 * (it does by default), so a site that removes .mov from upload_mimes keeps
	 * refusing it. M4A audio and both HEIF brands have one name each too.
	 *
	 * @since 2.6.2
	 *
	 * @param string $mime Sniffed MIME type.
	 * @return string
	 */
	public static function canonical_mime( string $mime ): string {
		if ( 'video/x-m4v' === $mime ) {
			return 'video/mp4';
		}
		// A voice memo (.m4a) sniffs as audio/x-m4a; an iPhone photo can be either HEIF brand.
		$aliases = array(
			'audio/x-m4a' => 'audio/mp4',
			'image/heif'  => 'image/heic',
		);
		if ( isset( $aliases[ $mime ] ) ) {
			return $aliases[ $mime ];
		}
		if ( 'video/quicktime' === $mime && in_array( 'video/quicktime', get_allowed_mime_types(), true ) ) {
			return 'video/mp4';
		}
		return $mime;
	}
}
