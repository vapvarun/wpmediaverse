<?php
/**
 * Template helper functions.
 *
 * Shared rendering utilities used by all templates and BuddyPress integration
 * to ensure consistent thumbnail resolution, placeholders, and grid markup.
 *
 * All media lookups go through mvs_media_index / MediaRepository -- never get_post().
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;


/**
 * Instance helper methods for template rendering.
 *
 * Resolved via the service container under the `template_helpers` key.
 * Pro callers obtain the instance through `Plugin::free_service('template_helpers')`.
 * Phase 1b of the 1.2.0 refactor flipped this from static utilities to an
 * instance-methods class implementing TemplateHelpersInterface so the
 * implementation can evolve (caching, instrumentation, decorator wrappers)
 * without touching call sites.
 */
class TemplateHelpers implements TemplateHelpersInterface {

	/**
	 * Resolve the best thumbnail URL for a media item.
	 *
	 * Priority: custom thumbnail meta (thumb_large/thumb_medium/thumb_thumb) >
	 * fallback to larger sizes > file_url (images only).
	 *
	 * @param int    $media_id Media ID (mvs_media_index.media_id).
	 * @param string $size     WordPress image size.
	 * @param int    $ttl      Optional TTL override in seconds. 0 = use the
	 *                         `mvs_signed_url_ttl` option default (typically 1h).
	 *                         Pass `YEAR_IN_SECONDS` for "broadcast" surfaces
	 *                         (BP activity feed, notification emails) where the
	 *                         URL is baked into HTML read days/months later.
	 * @param int    $user_id  Optional user_id override. Default
	 *                         `get_current_user_id()`. Pass `0` for broadcast
	 *                         surfaces — privacy is still enforced at sign
	 *                         time so private media silently returns ''.
	 * @return string Thumbnail URL or empty string.
	 */
	public function get_thumb_url( int $media_id, string $size = 'large', int $ttl = 0, ?int $user_id = null ): string {
		// Single read-side facade — see `Core\MediaUrl` for the privacy /
		// skip-privacy / broadcast-surface logic and the choke-point comment
		// referenced at the top of this method. The link is chosen by the item's nature (SignedUrlService):
		// a CDN link or a plain file link for media open to all (public, published, approved), a signed /serve
		// link for everything else. Callers never choose.
		return \WPMediaVerse\Core\MediaUrl::thumb( $media_id, $size, $ttl, $user_id );
	}

	/**
	 * Resolve the lightbox image URL, honoring the admin `mvs_lightbox_image_source` setting.
	 *
	 * Returns the original file URL, a specific thumbnail size, or an auto-chosen URL
	 * depending on the setting. Falls back to file_url when the requested size is missing
	 * so the lightbox never shows a smaller-than-expected image.
	 *
	 * @param int    $media_id      Media ID.
	 * @param string $file_url      Original file URL (may be empty).
	 * @return string Lightbox image URL (empty string for video/audio).
	 */
	public function get_lightbox_url( int $media_id, string $file_url = '' ): string {
		$media_type = $this->get_media_type( $media_id );
		if ( 'image' !== $media_type ) {
			return '';
		}

		// Every return path routes through MediaUrl so the .htaccess deny-all
		// in /wp-content/uploads/wpmediaverse/ doesn't 403 the lightbox image.
		// $file_url parameter is ignored — the helper resolves the right URL
		// from $media_id alone, signed.
		$source = (string) get_option( 'mvs_lightbox_image_source', 'large' );
		if ( 'auto' === $source ) {
			$source = wp_is_mobile() ? 'large' : 'original';
		}

		// Original = signed full-file URL. Otherwise = signed sized thumbnail.
		if ( 'original' === $source ) {
			$signed = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_url' );
			if ( '' !== $signed ) {
				return $signed;
			}
		}

		// Sized lightbox: try the requested size, fall back to large, fall
		// back to full file.
		$size_url = $this->get_thumb_url( $media_id, $source );
		if ( $size_url ) {
			return $size_url;
		}
		return (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_url' );
	}

	/**
	 * Resolve the WebP sibling for the lightbox image, matching the size
	 * choice made by get_lightbox_url(). Returns '' when no WebP variant
	 * exists or when the JPEG URL routes through the gated /serve endpoint.
	 *
	 * Used by the REST media payload so the Interactivity-API lightbox can
	 * bind a `<picture><source>` element and serve WebP to capable browsers
	 * without changing the canonical fallback URL.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id     Media ID.
	 * @param string $lightbox_url The resolved JPEG/PNG lightbox URL.
	 * @return string WebP variant URL or empty string.
	 */
	public function get_lightbox_webp_url( int $media_id, string $lightbox_url ): string {
		if ( $media_id <= 0 || '' === $lightbox_url ) {
			return '';
		}
		if ( 'image' !== $this->get_media_type( $media_id ) ) {
			return '';
		}

		$source = (string) get_option( 'mvs_lightbox_image_source', 'large' );
		if ( 'auto' === $source ) {
			$source = wp_is_mobile() ? 'large' : 'original';
		}

		// Map the lightbox source choice to the size key understood by
		// get_webp_variant_url(). 'original' → '' (full), everything else
		// passes through as-is (large/medium/thumb).
		$size = ( 'original' === $source ) ? '' : $source;

		return $this->get_webp_variant_url( $media_id, $size, $lightbox_url );
	}

	/**
	 * Resolve the AVIF sibling for the lightbox image, matching the size choice
	 * made by `get_lightbox_url()`. Returns '' when no AVIF variant exists or
	 * when the JPEG URL routes through the gated /serve endpoint.
	 *
	 * Used by the REST media payload so the Interactivity-API lightbox can
	 * bind an `<source type="image/avif">` element above the WebP source.
	 * AVIF-capable browsers will pick this and skip the WebP/JPEG fallback.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id     Media ID.
	 * @param string $lightbox_url The resolved JPEG/PNG lightbox URL.
	 * @return string AVIF variant URL or empty string.
	 */
	public function get_lightbox_avif_url( int $media_id, string $lightbox_url ): string {
		if ( $media_id <= 0 || '' === $lightbox_url ) {
			return '';
		}
		if ( 'image' !== $this->get_media_type( $media_id ) ) {
			return '';
		}

		$source = (string) get_option( 'mvs_lightbox_image_source', 'large' );
		if ( 'auto' === $source ) {
			$source = wp_is_mobile() ? 'large' : 'original';
		}

		$size = ( 'original' === $source ) ? '' : $source;

		return $this->get_avif_variant_url( $media_id, $size, $lightbox_url );
	}

	/**
	 * Get the media type (image, video, audio, document) for a media item.
	 *
	 * @param int $media_id Media ID (mvs_media_index.media_id).
	 * @return string One of: image, video, audio, document.
	 */
	public function get_media_type( int $media_id ): string {
		$media_type = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'media_type' );
		if ( $media_type ) {
			return $media_type;
		}

		// Fallback: derive from MIME type.
		$file_type = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_type' );
		if ( $file_type ) {
			if ( strpos( $file_type, 'image/' ) === 0 ) {
				return 'image';
			}
			if ( strpos( $file_type, 'video/' ) === 0 ) {
				return 'video';
			}
			if ( strpos( $file_type, 'audio/' ) === 0 ) {
				return 'audio';
			}
		}

		return 'document';
	}

	/**
	 * Get the profile URL for a user.
	 *
	 * Filterable via `mvs_user_profile_url` so BuddyPress, BuddyNext,
	 * or any 3rd-party profile plugin can override.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string Profile URL.
	 */
	public function get_user_profile_url( int $user_id ): string {
		// Standalone default: the plugin's own @handle profile route. Core is
		// platform-agnostic — no bp_* calls here. Social platforms (BuddyPress,
		// BuddyNext) override this via the filter below; the BuddyPress
		// integration's ProfileTabIntegration::filter_user_profile_url() returns
		// the BP member URL when BP is active.
		//
		// SECURITY: use user_nicename, never user_login. user_login is the
		// wp-login.php credential and must never be exposed in a public URL —
		// it enables username enumeration for brute-force/credential-stuffing
		// attacks. user_nicename is already public (WP core exposes it via
		// /author/{nicename}/ author archives), so this carries no new exposure.
		$user_nicename = get_the_author_meta( 'user_nicename', $user_id );
		$url           = home_url( '/media/@' . $user_nicename . '/' );

		/**
		 * Filter the user profile URL.
		 *
		 * @since 1.0.0
		 *
		 * @param string $url     Profile URL (standalone default).
		 * @param int    $user_id User ID.
		 */
		return (string) apply_filters( 'mvs_user_profile_url', $url, $user_id );
	}

	/**
	 * Get the display name for a user with optional badge/decoration.
	 *
	 * Use on surfaces that have room for the badge: the single-media page
	 * (author header) and the lightbox sidebar. Compact surfaces — grid
	 * cards, profile lists — should use `get_display_name_plain()` so the
	 * badge stays a deliberate identity signal rather than visual noise on
	 * every thumbnail.
	 *
	 * @param int $user_id User ID.
	 * @return string Display name (may contain HTML from filters).
	 */
	public function get_display_name( int $user_id ): string {
		$name = get_the_author_meta( 'display_name', $user_id );
		/**
		 * Filter the user display name for media contexts.
		 *
		 * @since 1.0.0
		 *
		 * @param string $name    Display name.
		 * @param int    $user_id User ID.
		 */
		return (string) apply_filters( 'mvs_user_display_name', $name, $user_id );
	}

	/**
	 * Plain display name with all decoration stripped.
	 *
	 * `get_the_author_meta( 'display_name' )` flows through BuddyPress's
	 * `bp_core_get_user_displayname` filter on every BP install — and the
	 * bp-verified-member plugin hooks that filter to append its badge
	 * `<span>` markup. That's the right call on author-focused surfaces
	 * (single-media, lightbox) but creates visual clutter when repeated
	 * on every grid card. Use this helper on compact surfaces — guarantees
	 * a plain string regardless of which third-party filters are active.
	 *
	 * @since 1.2.2
	 *
	 * @param int $user_id User ID.
	 * @return string Display name with HTML tags stripped.
	 */
	public function get_display_name_plain( int $user_id ): string {
		return wp_strip_all_tags( (string) get_the_author_meta( 'display_name', $user_id ) );
	}

	/**
	 * The <track> for a video's captions, or '' when it has none.
	 *
	 * Captions are made by Pro (or any provider); Free asks through
	 * `mvs_media_captions` so every player renders the same track.
	 *
	 * @since 2.6.1
	 *
	 * @param int $media_id Media ID.
	 * @return string Escaped <track> markup, or ''.
	 */
	public function captions_track( int $media_id ): string {
		/**
		 * Filter the captions for a video.
		 *
		 * @since 2.6.1
		 *
		 * @param array|null $captions { url: WebVTT file URL, lang: BCP 47 code }, or null.
		 * @param int        $media_id Media ID.
		 */
		$captions = apply_filters( 'mvs_media_captions', null, $media_id );

		if ( ! is_array( $captions ) || empty( $captions['url'] ) ) {
			return '';
		}

		$lang = (string) ( $captions['lang'] ?? '' );
		$lang = preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/i', $lang ) ? $lang : '';

		return sprintf(
			'<track kind="captions" src="%1$s"%2$s label="%3$s" default />',
			esc_url( (string) $captions['url'] ),
			'' !== $lang ? ' srclang="' . esc_attr( $lang ) . '"' : '',
			esc_attr__( 'Captions', 'wpmediaverse' )
		);
	}

	/**
	 * Resolve the best alt text for a media image: prefer the AI-generated
	 * description, fall back to the title. Pre-escaped (esc_attr) for direct
	 * use in an alt="" attribute.
	 *
	 * This is where the AI auto-describe output finally does its job — it was
	 * stored as ai_description meta but never surfaced anywhere (audit
	 * 2026-06-04, #30). Filterable so themes/Pro can override.
	 *
	 * @since 1.6.0
	 *
	 * @param int $media_id Media ID.
	 * @return string esc_attr-escaped alt text.
	 */
	public function resolve_alt_text( int $media_id ): string {
		return esc_attr( $this->alt_text( $media_id ) );
	}

	/**
	 * The same alt text, unescaped, for JSON (the lightbox reads it from REST).
	 *
	 * @since 2.6.1
	 *
	 * @param int $media_id Media ID.
	 * @return string Plain alt text.
	 */
	public function alt_text( int $media_id ): string {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$alt  = (string) $repo->get( $media_id, 'ai_description' );
		if ( '' === trim( $alt ) ) {
			$alt = (string) $repo->get( $media_id, 'title' );
		}

		/**
		 * Filter the resolved alt text for a media image.
		 *
		 * @since 1.6.0
		 *
		 * @param string $alt      Resolved alt (AI description or title).
		 * @param int    $media_id Media ID.
		 */
		return (string) apply_filters( 'mvs_media_alt_text', $alt, $media_id );
	}

	/**
	 * Canonical media-thumbnail renderer — single source of truth for every
	 * MVS surface (Explore grid, BP activity, album/collection, Pro premium
	 * layouts, single-media page, block templates).
	 *
	 * Always returns **inner** markup the caller wraps in its own `<a>`/link.
	 * Output is one of:
	 *   - `<img>` for media with a thumbnail
	 *   - `<video preload="metadata">` for videos without a thumbnail (the
	 *     browser paints the first frame — matches the single-media view)
	 *   - an audio card for audio
	 *   - a generic dashicon placeholder as last resort
	 *
	 * Use this instead of building ad-hoc `<img>` tags in templates so every
	 * surface handles poster-less videos the same way.
	 *
	 * @since 1.1.3
	 *
	 * @param int   $media_id Media ID (mvs_media_index.media_id).
	 * @param array $args     Options:
	 *                        - 'size'         string WP image size slug (default 'large'). Validated against
	 *                                                the registered image-size whitelist; invalid values fall
	 *                                                back to 'large'.
	 *                        - 'alt'          string Pre-escaped alt-attribute value. Caller MUST escape with
	 *                                                esc_attr() before passing — the helper does not re-escape.
	 *                                                When empty, the media's title is fetched and escaped here.
	 *                        - 'classes'      string Extra classes for the <img>/<video>.
	 *                        - 'show_play'    bool   Append play-icon overlay for videos (default true).
	 *                        - 'lazy'         bool   Add loading="lazy" on <img> (default true).
	 * @return string Inner HTML ready for echo.
	 */
	public function media_thumbnail( int $media_id, array $args = array() ): string {
		$args = wp_parse_args(
			$args,
			array(
				// Default to the admin-configured grid size (medium) instead of a
				// hardcoded 'large' — see SettingsHelper::get_grid_thumb_size_key().
				'size'      => \WPMediaVerse\Core\SettingsHelper::get_grid_thumb_size_key(),
				'alt'       => '',
				'classes'   => '',
				'show_play' => true,
				'lazy'      => true,
				'ttl'       => 0,    // 0 = use mvs_signed_url_ttl option default. Pass YEAR_IN_SECONDS for broadcast surfaces.
				'user_id'   => null, // null = current user. Pass 0 for broadcast (anonymous-viewable) URLs.
			)
		);

		$valid_sizes = array_merge( get_intermediate_image_sizes(), array( 'full' ) );
		$size        = in_array( (string) $args['size'], $valid_sizes, true ) ? (string) $args['size'] : 'large';

		$media_type = $this->get_media_type( $media_id );
		$thumb_url  = $this->get_thumb_url( $media_id, $size, (int) $args['ttl'], $args['user_id'] );
		$alt        = '' !== (string) $args['alt'] ? (string) $args['alt'] : $this->resolve_alt_text( $media_id );

		$extra_class = trim( (string) $args['classes'] );
		$loading     = $args['lazy'] ? ' loading="lazy"' : '';
		$play_icon   = $args['show_play'] ? $this->icon_play() : '';

		// VIDEO — always render <video> with the cloud thumb as the poster.
		// Rationale: cloud poster generation is best-effort. When the upload
		// silently fails (or the file gets cleaned up later) the meta still
		// holds a CDN URL. <img src="bad-url"> shows the OS broken-image
		// icon; <video poster="bad-url"> degrades to the video's first frame
		// (preload="metadata" fetches only the moov atom, ~few KB) and then
		// to a black background with the play overlay if even that fails.
		// This makes the render path self-validating instead of trusting the
		// stored URL.
		//
		// 1.3.0: when no per-upload poster exists (cover-less + ffmpeg-less +
		// no JS canvas frame) we substitute the plugin-bundled default poster
		// SVG. Same asset URL for every cover-less video site-wide, browser-
		// cached on first hit, never written to mvs_media_meta and never
		// pushed to cloud storage. Mirrors the audio waveform pattern.
		if ( 'video' === $media_type ) {
			$file_url   = \WPMediaVerse\Core\MediaUrl::file( $media_id );
			$poster_url = '' !== $thumb_url ? $thumb_url : self::default_video_poster_url();
			if ( $file_url ) {
				$vid_class   = trim( 'mvs-grid-video-preview ' . $extra_class );
				$poster_attr = ' poster="' . esc_url( $poster_url ) . '"';
				// preload="none" and NO `#t=` fragment, deliberately.
				//
				// A preload="metadata" with a `#t=0.1` fragment would let a bad poster URL
				// degrade to the video's own first frame, but a video element paints its
				// current frame as soon as it has one, and the poster is only shown UNTIL
				// then — so the 0.1s frame would be painted over every poster, good ones
				// included. Any video that opens on a fade-in, a title card or a white
				// intro would then render a blank tile no matter how good its poster was,
				// and the bundled fallback below could never be seen either. That is the
				// "blank video cover" customers report.
				//
				// $poster_url is never empty — it falls back to the bundled SVG
				// on this very line above — so there is nothing left for the
				// frame-grab to rescue. Omitting it also means a grid of videos
				// does not fetch a moov atom per tile.
				return '<video class="' . esc_attr( $vid_class ) . '" preload="none" muted playsinline disablepictureinpicture aria-hidden="true"' . self::player_download_attr( $media_id ) . $poster_attr . ' src="' . esc_url( $file_url ) . '"></video>' . $play_icon;
			}
			// No streamable URL (the viewer may not stream the file). Show the
			// default poster as a still image with the play overlay.
			$img_alt = $alt;
			return '<div class="mvs-grid-item-placeholder mvs-grid-item-placeholder--video">'
				. '<img class="mvs-grid-default-poster" src="' . esc_url( $poster_url ) . '" alt="' . $img_alt . '"' . $loading . ' />'
				. $play_icon
				. '</div>';
		}

		// IMAGE / non-video media — keep the <img> fast path. A broken cloud
		// thumb here is still a broken image, but that's the meta-row bug
		// surfacing visibly (which is what we want for images — a cleanup
		// CLI can repair). Videos are different because we have a perfectly
		// good fallback (the video file itself) the browser knows how to use.
		if ( $thumb_url ) {
			$img_class = trim( 'mvs-media-thumb ' . $extra_class );
			$img_tag   = '<img class="' . esc_attr( $img_class ) . '" src="' . esc_url( $thumb_url ) . '" alt="' . $alt . '"' . $loading . ' />';

			// WebP sibling — wrap in <picture> so browsers that accept WebP
			// fetch the smaller copy and older browsers keep the JPEG.
			// <picture> delegates the choice to the browser, so there's no
			// Accept-header sniffing on the server and no Vary cache issues
			// for page/CDN caches.
			$webp_url = $this->get_webp_variant_url( $media_id, $size, $thumb_url );
			if ( '' !== $webp_url ) {
				return '<picture><source type="image/webp" srcset="' . esc_url( $webp_url ) . '">' . $img_tag . '</picture>';
			}

			return $img_tag;
		}

		if ( 'audio' === $media_type ) {
			// Stylized fallback when no embedded album art was extracted.
			// Renders a deterministic waveform from the media_id so each track
			// gets a unique visual fingerprint that stays stable across
			// re-renders. Same shape every time, no audio analysis required.
			$repo     = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$title    = (string) $repo->get( $media_id, 'title' );
			$artist   = (string) $repo->get( $media_id, 'artist' );
			$duration = (float) $repo->get( $media_id, 'duration' );
			$mins     = $duration > 0 ? floor( $duration / 60 ) : 0;
			$secs     = $duration > 0 ? (int) $duration % 60 : 0;
			$dur_txt  = $duration > 0 ? sprintf( '%d:%02d', $mins, $secs ) : '';

			$out  = '<div class="mvs-grid-item-placeholder mvs-grid-item-placeholder--audio mvs-audio-card">';
			$out .= '<span class="mvs-audio-card__waveform" aria-hidden="true">' . $this->render_audio_waveform_svg( $media_id ) . '</span>';
			if ( '' !== $title ) {
				$out .= '<span class="mvs-audio-card__title">' . esc_html( $title ) . '</span>';
			}
			if ( '' !== $artist || '' !== $dur_txt ) {
				$out .= '<span class="mvs-audio-card__meta">';
				if ( '' !== $artist ) {
					$out .= esc_html( $artist );
				}
				if ( '' !== $artist && '' !== $dur_txt ) {
					$out .= ' &middot; ';
				}
				if ( '' !== $dur_txt ) {
					$out .= esc_html( $dur_txt );
				}
				$out .= '</span>';
			}
			$out .= '</div>';
			return $out;
		}

		if ( 'document' === $media_type ) {
			// A document reaches the grid when a member SAVES one into a
			// collection — the media library itself never lists documents
			// (MediaTypes::MEDIA_LIBRARY). Before this branch it fell through
			// to the generic placeholder below, whose glyph is `icon_image()`:
			// a PICTURE icon, on a dark tile, for a spreadsheet.
			//
			// "Absent beats broken" settled the library case and does NOT apply
			// here. That rule is about untyped rows nobody chose to publish; a
			// document in a collection is there because its owner deliberately
			// put it there, so hiding it would lose something they meant to
			// keep. It needs a tile that says what it is instead.
			//
			// Same shape as the audio card above — glyph, title, meta — which is
			// already this method's answer to "has no picture of its own".
			$repo  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$title = (string) $repo->get( $media_id, 'title' );
			$mime  = (string) $repo->get( $media_id, 'file_type' );
			$bytes = (int) $repo->get( $media_id, 'file_size' );
			$group = \WPMediaVerse\Core\DocumentTypes::group_for_mime( $mime );
			$glyph = \WPMediaVerse\Core\DocumentTypes::icon( $group );

			$meta = $group ? \WPMediaVerse\Core\DocumentTypes::label( $group ) : '';
			if ( $bytes > 0 ) {
				$meta = trim( $meta . ( '' !== $meta ? ' &middot; ' : '' ) . size_format( $bytes ) );
			}

			$out  = '<div class="mvs-grid-item-placeholder mvs-grid-item-placeholder--document mvs-doc-card">';
			$out .= '<span class="mvs-doc-card__glyph mvs-doc-glyph mvs-doc-glyph--' . esc_attr( $glyph ) . '" aria-hidden="true"></span>';
			if ( '' !== $title ) {
				$out .= '<span class="mvs-doc-card__title">' . esc_html( $title ) . '</span>';
			}
			if ( '' !== $meta ) {
				$out .= '<span class="mvs-doc-card__meta">' . $meta . '</span>';
			}
			$out .= '</div>';

			return $out;
		}

		return '<div class="mvs-grid-item-placeholder mvs-grid-item-placeholder--generic">' . $this->icon_image() . '</div>';
	}

	/**
	 * Render a SoundCloud-style waveform SVG for audio fallback cards.
	 *
	 * Heights are derived from a SHA-1 hash of the media_id so each track
	 * gets a unique-but-stable pattern. No audio analysis or external tools
	 * needed — runs in microseconds per call.
	 *
	 * @param int $media_id Media id used as the visual seed.
	 *
	 * @return string Inline SVG markup.
	 */
	public function render_audio_waveform_svg( int $media_id ): string {
		$bars   = 48;
		$width  = 240;
		$height = 64;
		$gap    = 2;
		$bar_w  = max( 2.0, ( $width - ( $bars - 1 ) * $gap ) / $bars );

		// SHA-1 hex → 40 chars. Cycle through it so 48 bars is fine.
		$seed = sha1( 'mvs-wave-' . (string) $media_id );
		$len  = strlen( $seed );

		$rects = '';
		for ( $i = 0; $i < $bars; $i++ ) {
			// Two hex digits → 0..255 → normalize to 12..56px (preserves a
			// floor of presence so bars never disappear, keeps a peak
			// headroom for visual breathing room at the card edges).
			$pair   = hexdec( $seed[ ( $i * 2 ) % $len ] . $seed[ ( $i * 2 + 1 ) % $len ] );
			$bar_h  = 12 + (int) round( $pair / 255 * 44 );
			$y      = (int) round( ( $height - $bar_h ) / 2 );
			$x      = (int) round( $i * ( $bar_w + $gap ) );
			$rects .= sprintf(
				'<rect x="%d" y="%d" width="%s" height="%d" rx="1" />',
				$x,
				$y,
				number_format( $bar_w, 2, '.', '' ),
				$bar_h
			);
		}

		return sprintf(
			'<svg class="mvs-audio-waveform-svg" viewBox="0 0 %d %d" preserveAspectRatio="xMidYMid meet" xmlns="http://www.w3.org/2000/svg" fill="currentColor">%s</svg>',
			$width,
			$height,
			$rects
		);
	}

	/**
	 * The nodownload attribute for a player of this item, when downloads are off.
	 *
	 * Download buttons already follow downloads_allowed(); the browser's own
	 * player menu and right-click did not. This puts controlsList="nodownload"
	 * on the <audio>/<video> and loads the player guard that refuses the
	 * right-click menu on it. Same two gates as every Download control: the
	 * site switch and the item's own setting.
	 *
	 * @since 2.6.3
	 *
	 * @param int $media_id Media ID.
	 * @return string ' controlsList="nodownload"' or ''.
	 */
	public static function player_download_attr( int $media_id ): string {
		if ( Plugin::container()->get( 'media_repository' )->downloads_allowed( $media_id ) ) {
			return '';
		}

		wp_enqueue_script( 'mvs-player-guard' );

		return ' controlsList="nodownload"';
	}

	/**
	 * URL of the plugin-bundled default video poster.
	 *
	 * Used as the `<video poster=...>` source AND as the standalone fallback
	 * image when a video has no per-upload poster (no embedded cover atom,
	 * no ffmpeg extraction, no client-side canvas frame).
	 *
	 * Critical contract: this URL is ALWAYS the plugin's own static asset.
	 * It must never be written to `mvs_media_meta` and must never be pushed
	 * to cloud storage — one URL serves every cover-less video site-wide,
	 * browser-cached on first hit, identical to how the audio waveform SVG
	 * is rendered inline at template time.
	 *
	 * @since 1.3.0
	 *
	 * @return string Absolute URL of the bundled SVG asset.
	 */
	public static function default_video_poster_url(): string {
		// Resolve via the plugin URL constant (defined in the entry file),
		// matching how every other asset URL is built across the plugin.
		$default = MVS_PLUGIN_URL . 'assets/images/default-video-poster.svg';
		/**
		 * Filter the default video poster URL.
		 *
		 * Sites that want a different placeholder (custom branding, animated
		 * GIF, theme-matching gradient) can override via this filter. The
		 * returned URL must be a single asset reused across every cover-less
		 * video; do not return a per-media URL or anything that would pollute
		 * the meta table.
		 *
		 * @since 1.3.0
		 *
		 * @param string $url Default: plugin-bundled SVG asset URL.
		 */
		return (string) apply_filters( 'mvs_default_video_poster_url', $default );
	}

	/**
	 * URL of a vendored Microsoft Fluent emoji (assets/emoji/<slug>.svg).
	 *
	 * Reactions render as these SVGs, the same set BuddyNext uses, so a
	 * reaction looks the same on every platform instead of depending on the
	 * OS emoji font (2.6.0). Unknown slugs return ''.
	 *
	 * @since 2.6.0
	 *
	 * @param string $slug like|love|haha|wow|sad|angry|fire.
	 * @return string
	 */
	public static function emoji_url( string $slug ): string {
		$slug = sanitize_key( $slug );
		if ( '' === $slug || ! file_exists( MVS_PLUGIN_DIR . 'assets/emoji/' . $slug . '.svg' ) ) {
			return '';
		}
		return MVS_PLUGIN_URL . 'assets/emoji/' . $slug . '.svg';
	}

	/**
	 * Base URL of the vendored emoji folder, for stores that build
	 * `<base><slug>.svg` client-side.
	 *
	 * @since 2.6.0
	 */
	public static function emoji_base_url(): string {
		return MVS_PLUGIN_URL . 'assets/emoji/';
	}

	/**
	 * Privacy level labels, in display order.
	 *
	 * One source for every privacy picker. Before this there were four different
	 * wordings across eight render sites - "Members", "Members Only",
	 * "Members Only - logged-in users" and "Members: logged-in users only" - and
	 * the bare "Members" reads as "followers only" to a member choosing it,
	 * which has already produced a false bug report.
	 * The explicit wording came from the upload picker, which was the only
	 * surface that had it.
	 *
	 * Friends is omitted unless BuddyPress' friends component is active: without
	 * it the level has no semantics distinct from Members.
	 *
	 * @since 2.4.2
	 *
	 * @return array<string,string> Privacy slug => human label.
	 */
	public static function privacy_labels(): array {
		$labels = array(
			'public'    => __( 'Public: anyone can see', 'wpmediaverse' ),
			'members'   => __( 'Members: logged-in users only', 'wpmediaverse' ),
			// The old 'loggedin' level behaves exactly like Members, so it reads the
			// same; "(legacy)" was internal history shown to members.
			'loggedin'  => __( 'Members: logged-in users only', 'wpmediaverse' ),
			'followers' => __( 'Followers: people who follow you', 'wpmediaverse' ),
			'friends'   => __( 'Friends: your friends only', 'wpmediaverse' ),
			'space'     => __( 'Space: people in this space', 'wpmediaverse' ),
			'group'     => __( 'Group: members of this group', 'wpmediaverse' ),
			'private'   => __( 'Only me: hidden from everyone else', 'wpmediaverse' ),
		);

		/**
		 * Filter the display label for every privacy level.
		 *
		 * @since 2.5.0
		 *
		 * @param array<string,string> $labels Privacy slug => label.
		 */
		return (array) apply_filters( 'mvs_privacy_labels', $labels );
	}

	/**
	 * Read a single privacy level's label.
	 *
	 * Never returns a raw slug: an unknown level is title-cased so a badge shows
	 * something a member can read rather than database vocabulary.
	 *
	 * @since 2.4.2
	 *
	 * @param string $privacy Privacy slug.
	 * @return string
	 */
	public static function privacy_label( string $privacy ): string {
		$labels = self::privacy_labels();

		if ( isset( $labels[ $privacy ] ) ) {
			return $labels[ $privacy ];
		}

		return ucfirst( str_replace( '_', ' ', $privacy ) );
	}

	/**
	 * Who can see an item right now, for admin lists: its privacy only once it is published.
	 *
	 * A draft (held for moderation, or never posted) or a trashed item reaches nobody,
	 * whatever privacy it stores, so it must not wear a green "Public" badge.
	 *
	 * @since 2.8.0
	 *
	 * @param string $privacy Stored privacy slug.
	 * @param string $status  Stored status slug.
	 * @return array{label:string, short:string, modifier:string} Full label, badge word, and the badge modifier ('hidden' when not visible).
	 */
	public static function admin_visibility( string $privacy, string $status ): array {
		if ( 'publish' === $status ) {
			return array(
				'label'    => self::privacy_label( $privacy ),
				'short'    => self::privacy_short_label( $privacy ),
				'modifier' => $privacy,
			);
		}

		$labels = array(
			'trash' => __( 'Not visible: in trash', 'wpmediaverse' ),
			'story' => __( 'Story: only in the stories bar', 'wpmediaverse' ),
		);
		$label  = $labels[ $status ] ?? __( 'Not visible: draft', 'wpmediaverse' );

		return array(
			'label'    => $label,
			'short'    => $label,
			'modifier' => 'hidden',
		);
	}

	/**
	 * "Used X of Y" for the signed-in member, only when a storage limit applies.
	 *
	 * Nothing renders for an unlimited member (the default): a usage box full
	 * of "Unlimited" told them nothing (2.6.0 member walk).
	 *
	 * @since 2.6.0
	 */
	public static function render_storage_usage(): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$usage = \WPMediaVerse\Core\Plugin::container()->get( 'storage_limit' )->summary( $user_id );
		if ( ! $usage['limit'] ) {
			return;
		}
		printf(
			'<p class="mvs-storage-usage" data-mvs-storage-usage>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: storage used, 2: storage limit, e.g. "48 MB of 500 MB". */
					__( 'Used %1$s of %2$s', 'wpmediaverse' ),
					size_format( $usage['used'] ? $usage['used'] : 0, 1 ),
					size_format( $usage['limit'], 1 )
				)
			)
		);
	}

	/**
	 * Short badge word for a privacy level: the part of its label before the
	 * colon ("Public", "Members", "Only me"). One rule, so a level added through
	 * mvs_privacy_labels gets a short form too; a label without a colon is used
	 * whole.
	 *
	 * @since 2.6.0
	 *
	 * @param string $privacy Stored level.
	 * @return string
	 */
	public static function privacy_short_label( string $privacy ): string {
		$label = self::privacy_label( $privacy );
		$colon = strpos( $label, ':' );
		return false === $colon ? $label : trim( substr( $label, 0, $colon ) );
	}

	/**
	 * How strict each privacy level is, keyed by slug, so a front-end save can
	 * tell when a change shows photos to more or fewer people.
	 *
	 * @return array<string,int>
	 */
	public static function privacy_levels(): array {
		$slugs = array_keys( self::privacy_labels() );
		return array_map( array( \WPMediaVerse\Services\PrivacyService::class, 'privacy_to_level' ), array_combine( $slugs, $slugs ) );
	}

	/**
	 * The levels a member may CHOOSE, as opposed to the levels that can be shown.
	 *
	 * Not the same list. `space` and `group` are context-bound - they mean
	 * something only for media inside a space or a group, and offering them as
	 * free choices would let a member pick a level with no context to satisfy.
	 * `loggedin` is a stored synonym of `members`, kept readable but not offered
	 * twice. `friends` needs BuddyPress' friends component, or it has no
	 * semantics distinct from members.
	 *
	 * This is the one list of choosable levels: the web pickers print it and Pro
	 * builds the REST `privacy_options` from it, so no surface offers a level
	 * another refuses.
	 *
	 * @since 2.4.2
	 *
	 * @return array<string,string> Privacy slug => label, in display order.
	 */
	public static function privacy_choices(): array {
		$labels  = self::privacy_labels();
		$choices = array(
			'public'    => $labels['public'],
			'members'   => $labels['members'],
			// Following is part of Free and always on, so this level always has
			// people to mean. It was enforced on read and refused on save.
			'followers' => $labels['followers'],
		);

		if ( function_exists( 'bp_is_active' ) && bp_is_active( 'friends' ) ) {
			$choices['friends'] = $labels['friends'];
		}

		$choices['private'] = $labels['private'];

		/**
		 * Filter the privacy levels offered in a picker.
		 *
		 * @since 2.5.0
		 *
		 * @param array<string,string> $choices Privacy slug => label.
		 */
		return (array) apply_filters( 'mvs_privacy_choices', $choices );
	}

	/**
	 * The "Also share as a story" checkbox, for every upload surface.
	 *
	 * One emitter rather than per-surface copies: the toggle shipped only on the
	 * Upload page, so the dashboard popup, the FAB modal and the BuddyPress tab
	 * silently could not create a story. The Pro + setting guard lives here too,
	 * so a surface cannot forget it.
	 *
	 * Surfaces driven by the Interactivity API pass their own store action in
	 * $on_change; classic-JS surfaces (the BuddyPress tab) pass '' and read the
	 * checkbox by its class.
	 *
	 * @since 2.5.1
	 *
	 * @param string $on_change Interactivity action for data-wp-on--change, or '' for a plain checkbox.
	 * @param bool   $checked   Whether the box starts ticked.
	 * @return void
	 */
	public static function story_toggle( string $on_change = '', bool $checked = false ): void {
		if ( ! self::can_post_story() ) {
			return;
		}

		printf(
			'<label class="mvs-upload-story-toggle"><input type="checkbox" class="mvs-upload-story-input"%s%s /><span>%s</span></label>',
			'' !== $on_change ? ' data-wp-on--change="' . esc_attr( $on_change ) . '"' : '',
			checked( $checked, true, false ),
			/* translators: %s: how long a story stays up, e.g. "24 hours" or "2 days". */
			esc_html( sprintf( __( 'Also share as a story (visible for %s)', 'wpmediaverse' ), self::story_length_label() ) )
		);
	}

	/**
	 * How long a story stays up, as words ("24 hours", "2 days").
	 *
	 * The owner sets the length in Pro; this is the one place any surface,
	 * including BuddyNext, reads it as words so no copy hard-codes "24 hours".
	 *
	 * @since 2.6.4
	 *
	 * @return string
	 */
	public static function story_length_label(): string {
		/**
		 * Filter how many hours a story stays up. Pro answers with the owner's
		 * Story length; without Pro there is no setting and it stays 24.
		 *
		 * @since 2.6.4
		 *
		 * @param int $hours Hours.
		 */
		$hours = max( 1, (int) apply_filters( 'mvs_story_duration_hours', 24 ) );
		if ( $hours < 48 ) {
			/* translators: %d: number of hours a story stays up. */
			return sprintf( _n( '%d hour', '%d hours', $hours, 'wpmediaverse' ), $hours );
		}
		return human_time_diff( 0, $hours * HOUR_IN_SECONDS );
	}

	/**
	 * May the signed-in member post a story right now?
	 *
	 * Stories must be available on the site and the member must hold the
	 * "Post stories" capability (Display > Stories > Who can post stories). Seeing stories needs
	 * neither, so the viewer and the bar keep using stories_available().
	 *
	 * @since 2.6.4
	 *
	 * @return bool
	 */
	public static function can_post_story(): bool {
		return self::stories_available() && current_user_can( \WPMediaVerse\Capabilities\MediaCapabilities::POST_STORIES_CAP );
	}

	/**
	 * Can this site create stories at all?
	 *
	 * Pro owns stories, so a Free-only site must not be offered the checkbox:
	 * the upload succeeds and no story is ever created, which reads as broken
	 * rather than absent.
	 *
	 * @since 2.5.1
	 *
	 * @return bool
	 */
	public static function stories_available(): bool {
		return \WPMediaVerse\Core\Plugin::is_pro_active() && '1' === get_option( 'mvs_stories_enabled', '0' );
	}

	/**
	 * An album or collection description as its page shows it.
	 *
	 * A password-protected one shows the password form, as the_content() does.
	 * An author trusted with unfiltered HTML gets the full the_content filter,
	 * shortcodes and blocks included (same rule as WP Career Board). Anyone else
	 * wrote plain text: it never runs shortcodes or blocks. Block comments are
	 * removed, "[" is written as "&#x5B;" (shown as "[", never read as a
	 * shortcode), and paragraphs are kept.
	 *
	 * @since 2.8.2
	 *
	 * @param \WP_Post $post Album or collection.
	 * @return string Description HTML.
	 */
	public static function description_html( \WP_Post $post ): string {
		if ( post_password_required( $post ) ) {
			return get_the_password_form( $post );
		}
		$content = (string) $post->post_content;
		if ( user_can( (int) $post->post_author, 'unfiltered_html' ) ) { // phpcs:ignore WordPress.WP.Capabilities -- a property of the author, not a gate for the viewer.
			return (string) apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		}
		$content = (string) preg_replace( '#<!--\s*/?wp:.*?-->#s', '', $content );
		// A comment nested in another leaves a working one behind: neutralise whatever is left.
		$content = (string) preg_replace( '#<!--(?=\s*/?wp:)#', '&lt;!--', $content );
		return wp_kses_post( wpautop( str_replace( '[', '&#x5B;', $content ) ) );
	}

	/**
	 * A saved title, description or comment as the member typed it, for an edit field or a script that shows it
	 * as text (JSON, textContent).
	 *
	 * Titles are saved through sanitize_text_field(), which keeps a typed "<" as "&lt;"; descriptions, album and
	 * collection titles and comments through wp_kses_post(), which keeps "&" as "&amp;". Printed with esc_html() or
	 * esc_attr() the saved form already reads right, because those never encode an entity twice; JSON and edit
	 * fields have no such step, so the member saw "&amp;". Never print the result as HTML: escape it first.
	 *
	 * @since 2.8.2
	 *
	 * @param string $saved The value as stored.
	 * @return string The value with its entities decoded.
	 */
	public static function as_typed( string $saved ): string {
		return html_entity_decode( $saved, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: for JSON and edit fields; callers escape before printing.
	}

	/**
	 * Typed plain text with its line breaks (a bio), ready to store: nothing typed is lost and no tag can hide in it.
	 *
	 * WordPress cleaning (sanitize_textarea_field()) alone removes everything between a typed "<" and ">". So "<" is stored as "&lt;", and
	 * "&" as "&amp;" only where it would read as a code, so a typed "&lt;" comes back as typed. The same stored form as
	 * Jetonomy, Career Board and the Listora app, which write the same WordPress bio. Read it back with as_typed().
	 * Pass typed text, never stored text.
	 *
	 * @since 2.8.2
	 *
	 * @param string $typed Plain text from a request.
	 * @return string
	 */
	public static function plain_text_to_save( string $typed ): string {
		return sanitize_textarea_field( str_replace( '<', '&lt;', (string) preg_replace( '/&(?=#?[a-z0-9]+;)/i', '&amp;', $typed ) ) );
	}

	/**
	 * A typed one-line title, ready to store: a "<" is text and is kept as "&lt;", where WordPress would drop what follows.
	 *
	 * Codes already there stay, unlike in plain_text_to_save(): the MediaVerse app sends "<" as "&lt;", and a title can be
	 * cleaned twice on its way in. Read it back with as_typed().
	 *
	 * @since 2.8.2
	 *
	 * @param mixed $typed Title from a request; a list gives ''.
	 * @return string
	 */
	public static function title_to_save( $typed ): string {
		return is_scalar( $typed ) ? sanitize_text_field( str_replace( '<', '&lt;', (string) $typed ) ) : '';
	}

	/**
	 * A typed description, ready to store: formatting WordPress allows in a post stays, any other "<" is kept as "&lt;".
	 *
	 * The same rule as Listora's listing description (wb_listora_clean_html()). Cleaning twice changes nothing.
	 *
	 * @since 2.8.2
	 *
	 * @param mixed $typed Description from a request; a list gives ''.
	 * @return string
	 */
	public static function description_to_save( $typed ): string {
		if ( ! is_scalar( $typed ) ) {
			return '';
		}
		$typed = (string) $typed;
		$tags  = implode( '|', array_map( 'preg_quote', array_keys( wp_kses_allowed_html( 'post' ) ) ) );
		// An attribute needs a value, so "a<b and c>d" is text. Possessive (++, *+): no backtracking on long input.
		$attributes = '(?:\s*+(?:(?:allowfullscreen|autoplay|controls|disabled|hidden|loop|muted|nowrap|open|playsinline|reversed)(?=[\s/>])|[^\s"\'<>/=]++\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'<>]++)))*+';
		$kept       = preg_replace( '~<(?!!--|/?(?:' . $tags . ')(?=[\s/>])' . $attributes . '\s*+/?>)~i', '&lt;', $typed );

		return wp_kses_post( $kept ?? $typed );
	}

	public static function privacy_options( string $selected = '' ): void {
		$choices = self::privacy_choices();

		// A stored level the picker does not offer (loggedin, space, group, or
		// anything an import or the REST write set) is shown as a disabled
		// option rather than leaving the select blank. Before this, an owner
		// opening their own item saw an empty privacy field with no way to read
		// what it was currently set to.
		if ( '' !== $selected && ! isset( $choices[ $selected ] ) ) {
			printf(
				'<option value="%s" selected disabled>%s</option>',
				esc_attr( $selected ),
				esc_html( self::privacy_label( $selected ) )
			);
		}

		foreach ( $choices as $mvs_slug => $mvs_label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $mvs_slug ),
				selected( $selected, $mvs_slug, false ),
				esc_html( $mvs_label )
			);
		}
	}

	/**
	 * BuddyNext-aware login URL.
	 *
	 * Identity in this stack lives in BuddyNext (login/register/reset/2FA/social),
	 * so every "log in" link MediaVerse renders must route to BuddyNext's paged
	 * front-end auth screen when that plugin is active — NOT wp-login.php. Falls
	 * back to core `wp_login_url()` when BuddyNext is absent (Free running
	 * standalone). Override the final URL via the `mvs_login_url` filter.
	 *
	 * @since 2.0.0
	 *
	 * @param string $redirect Optional URL to return to after login.
	 * @return string Login URL.
	 */
	public static function login_url( string $redirect = '' ): string {
		$url = '';

		// BuddyNext RUNNING (the family rule), and new enough to have the method.
		// class_exists() alone can autoload the class with BuddyNext inactive.
		if ( defined( 'BUDDYNEXT_VERSION' ) && method_exists( '\BuddyNext\Core\PageRouter', 'auth_url' ) ) {
			$bn = (string) \BuddyNext\Core\PageRouter::auth_url();
			if ( '' !== $bn ) {
				$url = $redirect ? add_query_arg( 'redirect_to', rawurlencode( $redirect ), $bn ) : $bn;
			}
		}

		if ( '' === $url ) {
			$url = wp_login_url( $redirect );
		}

		/**
		 * Filters the login URL MediaVerse links to across every surface.
		 *
		 * @since 2.0.0
		 *
		 * @param string $url      Resolved login URL (BuddyNext auth page when active).
		 * @param string $redirect Post-login return URL.
		 */
		return (string) apply_filters( 'mvs_login_url', $url, $redirect );
	}

	/**
	 * BuddyNext-aware registration URL.
	 *
	 * BuddyNext's auth screen carries both sign-in and sign-up, so registration
	 * routes to the same paged auth URL when BuddyNext is active; otherwise falls
	 * back to core `wp_registration_url()`. Override via `mvs_registration_url`.
	 *
	 * @since 2.0.0
	 *
	 * @param string $redirect Optional URL to return to after registration.
	 * @return string Registration URL.
	 */
	public static function registration_url( string $redirect = '' ): string {
		$url = '';

		// BuddyNext RUNNING (the family rule), and new enough to have the method.
		// class_exists() alone can autoload the class with BuddyNext inactive.
		if ( defined( 'BUDDYNEXT_VERSION' ) && method_exists( '\BuddyNext\Core\PageRouter', 'auth_url' ) ) {
			$bn = (string) \BuddyNext\Core\PageRouter::auth_url();
			if ( '' !== $bn ) {
				$url = $redirect ? add_query_arg( 'redirect_to', rawurlencode( $redirect ), $bn ) : $bn;
			}
		}

		if ( '' === $url ) {
			$url = wp_registration_url();
		}

		/**
		 * Filters the registration URL MediaVerse links to.
		 *
		 * @since 2.0.0
		 *
		 * @param string $url      Resolved registration URL.
		 * @param string $redirect Post-registration return URL.
		 */
		return (string) apply_filters( 'mvs_registration_url', $url, $redirect );
	}

	/**
	 * Enqueue the profile-edit store (mvs/profile-edit) with its messages.
	 *
	 * The one place the store is loaded, for the [mvs_profile_edit] shortcode, the
	 * /profile-edit/ page and the dashboard's Edit profile tab. The module is a
	 * script module, which cannot call __(), so its messages are translated here
	 * and read from state with an English fallback.
	 *
	 * @since 2.8.0
	 */
	public static function enqueue_profile_edit(): void {
		$asset_file = MVS_PLUGIN_DIR . 'build/blocks/profile-edit/view.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array(
					array(
						'id'     => '@wordpress/interactivity',
						'import' => 'static',
					),
				),
				'version'      => MVS_VERSION,
			);
		wp_enqueue_script_module(
			'mvs-profile-edit',
			MVS_PLUGIN_URL . 'assets/js/profile-edit.js',
			$asset['dependencies'],
			$asset['version']
		);

		wp_interactivity_state(
			'mvs/profile-edit',
			array(
				'i18n' => array(
					'profileSaved'        => __( 'Profile updated successfully.', 'wpmediaverse' ),
					'profileFailed'       => __( 'Failed to save profile.', 'wpmediaverse' ),
					'avatarSaved'         => __( 'Avatar updated.', 'wpmediaverse' ),
					'avatarFailed'        => __( 'Failed to upload avatar.', 'wpmediaverse' ),
					'uploadFailed'        => __( 'Upload failed. Please try again.', 'wpmediaverse' ),
					'avatarRemoved'       => __( 'Avatar removed. Using Gravatar.', 'wpmediaverse' ),
					'avatarRemoveFailed'  => __( 'Failed to remove avatar.', 'wpmediaverse' ),
					'networkError'        => __( 'Network error. Please try again.', 'wpmediaverse' ),
					'removeAvatarConfirm' => __( 'Remove your profile photo? The uploaded file is deleted.', 'wpmediaverse' ),
					'removeAvatar'        => __( 'Remove', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * The visitor's version of a member-only action button ("Log in to enter", "Log in to vote").
	 *
	 * It sits in the slot where a member sees the action itself, as the same primary `.mvs-btn`, and goes
	 * through the same login door as render_login_gate(), so a visitor meets one look and one door on every
	 * MediaVerse screen instead of a text link here and a button there.
	 *
	 * @since 2.8.0
	 *
	 * @param string               $label    Translated button text, naming what logging in is for.
	 * @param array<string,string> $attrs    Extra attributes, e.g. a `data-wp-bind--hidden` binding. A `class`
	 *                                       entry is added to the button's own classes.
	 * @param string               $redirect Where to come back to; the current page when empty.
	 * @return string Escaped HTML.
	 */
	public static function visitor_login_button( string $label, array $attrs = array(), string $redirect = '' ): string {
		if ( '' === $redirect ) {
			$redirect = home_url( add_query_arg( array() ) );
		}
		$class = trim( 'mvs-btn mvs-btn--primary ' . ( $attrs['class'] ?? '' ) );
		unset( $attrs['class'], $attrs['href'] );

		$extra = '';
		foreach ( $attrs as $name => $value ) {
			$extra .= ' ' . esc_attr( (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
		}

		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( self::login_url( $redirect ) ) . '"' . $extra . '>'
			. esc_html( $label ) . '</a>';
	}

	/**
	 * Render a `<picture>` element that prefers WebP when a variant exists.
	 *
	 * Single-image renderers (media-single, lightbox, custom templates) that
	 * already hold a resolved JPEG URL should call this instead of emitting
	 * `<img>` directly so visitors with modern browsers fetch the smaller
	 * WebP copy.
	 *
	 * @param int    $media_id       Media id.
	 * @param string $jpeg_url       Resolved JPEG/source URL (already signed if needed).
	 * @param string $alt            Alt text. Caller must pre-escape if it contains markup.
	 * @param string $extra_classes  Optional space-separated classes added to the <img>.
	 * @param string $size           Size key to look up the right `*_webp` meta. Default 'full' = original.
	 * @param array  $extra_attrs    Extra attributes for the <img> tag (key => value). Pre-sanitized.
	 *
	 * @return string `<picture>...</picture>` when WebP is available, otherwise a plain `<img>`.
	 */
	public function picture_or_img( int $media_id, string $jpeg_url, string $alt = '', string $extra_classes = '', string $size = 'full', array $extra_attrs = array() ): string {
		if ( '' === $jpeg_url ) {
			return '';
		}
		$attrs_html = '';
		foreach ( $extra_attrs as $k => $v ) {
			$attrs_html .= ' ' . esc_attr( (string) $k ) . '="' . esc_attr( (string) $v ) . '"';
		}
		$class_attr = '' !== $extra_classes ? ' class="' . esc_attr( $extra_classes ) . '"' : '';
		$img_tag    = '<img' . $class_attr . ' src="' . esc_url( $jpeg_url ) . '" alt="' . esc_attr( $alt ) . '"' . $attrs_html . ' />';

		$webp_url = $this->get_webp_variant_url( $media_id, $size, $jpeg_url );
		$avif_url = $this->get_avif_variant_url( $media_id, $size, $jpeg_url );

		if ( '' === $webp_url && '' === $avif_url ) {
			return $img_tag;
		}

		// AVIF first — browsers walk `<source>` elements in document order and
		// pick the first match they support. Modern browsers prefer AVIF; the
		// WebP source below catches the (now-narrow) gap of browsers with WebP
		// but no AVIF support. Older browsers fall through to the `<img>` JPEG.
		$sources = '';
		if ( '' !== $avif_url ) {
			$sources .= '<source type="image/avif" srcset="' . esc_url( $avif_url ) . '">';
		}
		if ( '' !== $webp_url ) {
			$sources .= '<source type="image/webp" srcset="' . esc_url( $webp_url ) . '">';
		}
		return '<picture>' . $sources . $img_tag . '</picture>';
	}

	/**
	 * Resolve the WebP variant URL for a thumbnail, or return '' to keep the JPEG.
	 *
	 * The WebP files are written by ImageOptimizationService at upload time
	 * (1.2.2) and stored as `thumb_<size>_webp` / `original_webp` meta keys.
	 * This helper returns the variant URL only when it is browser-safe to
	 * embed in a <source> element. We skip cases where the underlying JPEG
	 * URL flows through the gated /serve route — that route doesn't speak
	 * WebP yet (cloud-aware /serve negotiation is 1.3.0). For everything else
	 * (direct CDN URLs, local NGINX uploads paths, BunnyCDN/S3 direct mode,
	 * future R2) the WebP URL is a sibling at the same path and is safe to
	 * emit directly.
	 *
	 * @param int    $media_id   Media id.
	 * @param string $size       Size key (large/medium/thumb/full).
	 * @param string $jpeg_url   The resolved JPEG thumb URL — used to detect
	 *                           the gated /serve case and skip WebP for it.
	 *
	 * @return string Browser-safe WebP variant URL or empty string.
	 */
	public function get_webp_variant_url( int $media_id, string $size, string $jpeg_url ): string {
		return $this->get_variant_url( $media_id, $size, $jpeg_url, \WPMediaVerse\Services\VariantSpec::FORMAT_WEBP );
	}

	/**
	 * Resolve the AVIF variant URL for a thumbnail, or return '' to fall back.
	 *
	 * Mirrors `get_webp_variant_url()`. AVIF siblings are emitted by
	 * `ImageOptimizationService::emit_avif_sibling()` when the
	 * `mvs_generate_avif` setting is on AND the editor supports AVIF; they
	 * are stored in `original_avif` / `thumb_<size>_avif` meta keys. As with
	 * WebP, we skip the gated /serve URL case — /serve handles AVIF/WebP
	 * negotiation server-side via the Accept header (see SignedUrlService).
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id Media id.
	 * @param string $size     Size key (large/medium/thumb/full).
	 * @param string $jpeg_url The resolved JPEG/PNG URL — used to detect the
	 *                         gated /serve case and skip AVIF for it.
	 * @return string Browser-safe AVIF variant URL or empty string.
	 */
	public function get_avif_variant_url( int $media_id, string $size, string $jpeg_url ): string {
		return $this->get_variant_url( $media_id, $size, $jpeg_url, \WPMediaVerse\Services\VariantSpec::FORMAT_AVIF );
	}

	/**
	 * Meta key holding a modern-format sibling for a rendered size.
	 *
	 * Normalises the template-side size vocabulary ('' / full / thumbnail) onto
	 * the storage-side key vocabulary, then defers to the canonical mapper in
	 * `Core\MediaUrl` so the size+format -> key rule lives in one place.
	 *
	 * @since 2.3.1
	 *
	 * @param string $size   Size key (large|medium|thumb|thumbnail|full|'').
	 * @param string $format `VariantSpec::FORMAT_WEBP` or `FORMAT_AVIF`.
	 * @return string Meta key, or '' when the size has no variant.
	 */
	private function variant_meta_key_for_size( string $size, string $format ): string {
		switch ( $size ) {
			case '':
			case 'full':
				return 'original_' . $format;
			case 'thumbnail':
				return MediaUrl::variant_meta_key( 'thumb', $format );
			case 'large':
			case 'medium':
			case 'thumb':
				return MediaUrl::variant_meta_key( $size, $format );
			default:
				return '';
		}
	}

	/**
	 * Resolve a modern-format sibling URL (WebP/AVIF) for an already-rendered
	 * primary (JPEG/PNG) URL.
	 *
	 * Single implementation behind `get_webp_variant_url()` and
	 * `get_avif_variant_url()`, which differ only by format.
	 *
	 * Resolution mirrors the primary path in
	 * `SignedUrlService::maybe_direct_cloud_thumbnail_url()`, because the two
	 * must agree on WHERE a file lives:
	 *
	 *   1. `<key>_path` -- the driver-agnostic relative path (source of truth
	 *      since 1.4.0) -- resolved through the driver the file actually lives
	 *      on. This is what puts the variant on the CDN when the primary is on
	 *      the CDN.
	 *   2. The legacy absolute URL meta, for rows that never got a `_path`:
	 *      pre-1.4.0 rows the Migrator v14 backfill has not reached, and
	 *      imported MediaPress / rtMedia / BuddyBoss records that
	 *      `MediaVariantWriter::path_meta_ok()` deliberately skips because
	 *      their `file_path` is absolute.
	 *
	 * Then one invariant: **never emit a variant on a different host from the
	 * primary.** Otherwise a Bunny-CDN JPEG is paired with the stale local `_webp`
	 * URL, which points inside wp-content/uploads/wpmediaverse/ -- the directory MediaVerse
	 * itself locks with `Deny from all` -- so every WebP returned 403 on Apache
	 * (AH01797) and rendered as a broken image. The host check is deliberately
	 * broader than the CDN case: it also covers any future arrangement where
	 * primary and variant could diverge.
	 *
	 * @since 2.3.1
	 *
	 * @param int    $media_id    Media id.
	 * @param string $size        Size key (large|medium|thumb|thumbnail|full|'').
	 * @param string $primary_url The resolved JPEG/PNG URL being paired with.
	 * @param string $format      `VariantSpec::FORMAT_WEBP` or `FORMAT_AVIF`.
	 * @return string Browser-safe variant URL, or '' to fall back to the primary.
	 */
	private function get_variant_url( int $media_id, string $size, string $primary_url, string $format ): string {
		if ( $media_id <= 0 || '' === $primary_url ) {
			return '';
		}

		// A WebP/AVIF sibling is a plain file link, so only for items open to all (public, published, approved);
		// anything else stays on the primary's own signed link.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->is_open_to_all( $media_id ) ) {
			return '';
		}

		// Skip when the primary routes through the gated /serve REST endpoint:
		// /serve does its own Accept-header negotiation (1.3.0), and emitting a
		// sibling URL that bypasses it would break privacy enforcement.
		if ( false !== strpos( $primary_url, '/mvs/v1/serve' ) || false !== strpos( $primary_url, '/serve?' ) ) {
			return '';
		}

		$meta_key = $this->variant_meta_key_for_size( $size, $format );
		if ( '' === $meta_key ) {
			return '';
		}

		$repo         = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$original_key = 'original_' . $format;

		// 1. Where the variant actually lives — `_path` through the driver,
		// falling back to the legacy URL meta. Single implementation in the
		// read-side facade, shared with the admin variant links.
		$url = MediaUrl::variant_url( $media_id, $meta_key );

		// Fall back to the original-format sibling when the requested size has
		// neither a variant nor a primary thumb of its own (cloud uploads, where
		// thumbnail generation needs a local source file). Serving the original
		// at thumbnail dimensions is still a strict byte win. Skipped when the
		// requested size IS the original, to avoid recursing onto itself.
		if ( '' === $url && $original_key !== $meta_key ) {
			$thumb_meta_key = ( 'thumbnail' === $size ) ? 'thumb_thumb' : 'thumb_' . $size;
			$has_size_thumb = '' !== (string) $repo->get_raw( $media_id, $thumb_meta_key )
				|| '' !== (string) $repo->get_raw( $media_id, $thumb_meta_key . '_path' );
			if ( ! $has_size_thumb ) {
				$url = MediaUrl::variant_url( $media_id, $original_key );
			}
		}

		if ( '' === $url ) {
			return '';
		}

		// 2. The invariant. A variant on a different host from the primary is
		// unreachable by definition -- the primary is what the site has proven
		// it can serve. Relative URLs parse to an empty host on both sides and
		// compare equal, which is correct: same origin.
		if ( (string) wp_parse_url( $url, PHP_URL_HOST ) !== (string) wp_parse_url( $primary_url, PHP_URL_HOST ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Lucide-style "play" SVG — inner SVG markup only (no wrapping span).
	 *
	 * Callers that already own a `<span class="mvs-grid-play-icon">` (the
	 * dashboard Interactivity template uses one for `data-wp-bind--hidden`)
	 * should use `icon_play_svg()` and wrap it themselves. Callers that just
	 * need a complete play icon (the thumbnail helper below) use `icon_play()`.
	 */
	public function icon_play_svg(): string {
		// Path is a triangle with vertices (8,5), (20,12), (8,19) — centroid
		// is exactly (12,12), the center of the 24x24 viewBox. This keeps the
		// play icon visually centered in its circular background without
		// needing CSS margin hacks.
		return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" stroke="none" focusable="false" aria-hidden="true"><path d="M8 5l12 7-12 7z"/></svg>';
	}

	/**
	 * Lucide-style "music" SVG — inner SVG markup only (no wrapping span).
	 */
	public function icon_music_svg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>';
	}

	/**
	 * Lucide-style "image" SVG — inner SVG markup only (no wrapping span).
	 */
	public function icon_image_svg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>';
	}

	/**
	 * Lucide-style "image-plus" SVG — rendered inline so the icon never
	 * depends on Lucide JS hydration. Used on the BP activity attach-media
	 * button which is sometimes wiped by BP Nouveau's Backbone re-render
	 * before the MutationObserver re-hydrates (card #8).
	 */
	public function icon_image_plus_svg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7"/><line x1="16" x2="22" y1="5" y2="5"/><line x1="19" x2="19" y1="2" y2="8"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>';
	}

	/**
	 * Full play icon with the standard wrapper span.
	 */
	private function icon_play(): string {
		return '<span class="mvs-grid-play-icon" aria-hidden="true">' . $this->icon_play_svg() . '</span>';
	}

	/**
	 * Full generic-image icon with the standard wrapper span.
	 */
	private function icon_image(): string {
		return '<span class="mvs-grid-generic-icon" aria-hidden="true">' . $this->icon_image_svg() . '</span>';
	}

	/**
	 * Thin wrapper around media_thumbnail() kept for backward compatibility
	 * with callers that pass positional args.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     WP image size.
	 * @param string $alt      Alt text.
	 */
	public function render_grid_thumbnail( int $media_id, string $size = '', string $alt = '' ): void {
		// Empty size → fall back to the admin-configured grid size (1.7.0). Was a
		// hardcoded 'large', which ignored the mvs_thumbnail_size setting.
		if ( '' === $size ) {
			$size = \WPMediaVerse\Core\SettingsHelper::get_grid_thumb_size_key();
		}
		$valid_sizes = array_merge( get_intermediate_image_sizes(), array( 'full' ) );
		$safe_size   = in_array( $size, $valid_sizes, true ) ? $size : \WPMediaVerse\Core\SettingsHelper::get_grid_thumb_size_key();
		$mvs_out     = $this->media_thumbnail(
			$media_id,
			array(
				'size' => esc_attr( $safe_size ),
				'alt'  => esc_attr( $alt ),
			)
		);
		echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns markup with all attribute values already escaped (size whitelisted + esc_attr'd, alt pre-escaped here).
	}

	/**
	 * The aspect-ratio style a justified grid item carries.
	 *
	 * `original` mode lays media out as justified rows (Flickr-style): each
	 * row is stretched to the full width and every tile takes the share its
	 * own aspect ratio earns. The ratio has to reach CSS per item, and it is
	 * emitted as an INSTANCE CUSTOM PROPERTY, which Coding Rule 19 permits -
	 * it is data, not a cosmetic declaration.
	 *
	 * One emitter, so a surface cannot honour the layout and forget the ratio:
	 * every tile that lands in a `.mvs-media-grid` calls this. A row with no
	 * stored dimensions (an album or collection cover) falls back to 3:2, the
	 * same default Pro's Flickr layout uses.
	 *
	 * @since 2.4.2
	 *
	 * @param array<string, mixed>|int $row Media row (from MediaRepository, which
	 *                                      SELECTs *), or a media id to look up.
	 * @return string ` style="--mvs-ar:1.5"`, ready to concatenate into a tag.
	 */
	public function grid_item_ar_style( $row ): string {
		$width  = 0.0;
		$height = 0.0;

		if ( is_array( $row ) ) {
			$width  = isset( $row['width'] ) ? (float) $row['width'] : 0.0;
			$height = isset( $row['height'] ) ? (float) $row['height'] : 0.0;
		} elseif ( (int) $row > 0 ) {
			$repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$width  = (float) $repo->get( (int) $row, 'width' );
			$height = (float) $repo->get( (int) $row, 'height' );
		}

		$ratio = ( $width > 0.0 && $height > 0.0 ) ? round( $width / $height, 4 ) : 1.5;

		// Clamped so one panorama cannot swallow a whole row, and a 1px-wide
		// thumbnail cannot collapse to a sliver. The CSS min-width is the
		// second half of the same guard.
		$ratio = max( 0.3, min( 4.0, $ratio ) );

		return ' style="--mvs-ar:' . esc_attr( (string) $ratio ) . '"';
	}

	/**
	 * Display words for each media type, the one list badges share.
	 *
	 * @since 2.8.0
	 *
	 * @return array<string,string>
	 */
	public static function media_kind_labels(): array {
		return array(
			'image'           => __( 'Photo', 'wpmediaverse' ),
			'video'           => __( 'Video', 'wpmediaverse' ),
			'audio'           => __( 'Audio', 'wpmediaverse' ),
			'document'        => __( 'Document', 'wpmediaverse' ),
			'legacy_document' => __( 'Document', 'wpmediaverse' ),
		);
	}

	/**
	 * The picked-files list of an upload surface: one row per file with its preview or kind, its name and a remove
	 * button (rows from mvsRest.pickedItems()). Shared by the Upload block and My Media; the enclosing store supplies
	 * the paths and an actions.removePending.
	 *
	 * @since 2.8.0
	 *
	 * @param string $items       Interactivity path to the rows, e.g. 'context.pendingItems'.
	 * @param string $has_pending Interactivity path that is true while files are picked.
	 */
	public static function upload_picked_list( string $items, string $has_pending ): void {
		?>
		<ul class="mvs-upload-picked-list" hidden data-wp-bind--hidden="!<?php echo esc_attr( $has_pending ); ?>">
			<template data-wp-each="<?php echo esc_attr( $items ); ?>" data-wp-each-key="context.item.key">
				<li class="mvs-upload-picked-item">
					<img class="mvs-upload-picked-thumb" alt="" data-wp-bind--hidden="!context.item.thumb" data-wp-bind--src="context.item.thumb" />
					<span class="mvs-upload-picked-kind" data-wp-bind--hidden="context.item.thumb" data-wp-text="context.item.kind"></span>
					<span class="mvs-upload-picked-name" data-wp-text="context.item.name"></span>
					<button type="button" class="mvs-upload-picked-remove" data-wp-on--click="actions.removePending" data-wp-bind--aria-label="context.item.removeLabel">
						<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z" fill="currentColor"/></svg>
					</button>
				</li>
			</template>
		</ul>
		<?php
	}

	/**
	 * What an upload surface takes, on one line: "JPG, PNG, MP4 up to 2 MB". The owner's types and the
	 * member's size limit, as the upload check reads them.
	 *
	 * @since 2.8.3
	 *
	 * @param string[]|null $mimes Types to list; the media library's by default.
	 * @param string        $size  Size limit as shown; the member's upload limit by default.
	 * @return string Plain text, or '' when no type is allowed.
	 */
	public static function upload_limits_text( ?array $mimes = null, string $size = '' ): string {
		$mimes = $mimes ?? \WPMediaVerse\Services\UploadService::picker_mimes();
		$map   = \WPMediaVerse\Services\UploadService::mime_extension_map();
		$types = array();
		foreach ( $mimes as $mime ) {
			$types[] = isset( $map[ $mime ] ) ? strtok( $map[ $mime ], ',' ) : (string) wp_get_default_extension_for_mime_type( $mime );
			if ( 'video/mp4' === $mime && \WPMediaVerse\Services\UploadService::allows_quicktime( $mimes ) ) {
				$types[] = 'mov';
			}
		}
		$types = array_unique( array_filter( array_map( static fn( string $type ): string => strtoupper( ltrim( $type, '.' ) ), $types ) ) );
		if ( array() === $types ) {
			return '';
		}

		return sprintf(
			/* translators: 1: file types, e.g. JPG, PNG, MP4. 2: largest file size, e.g. 2 MB. */
			__( '%1$s up to %2$s', 'wpmediaverse' ),
			implode( ', ', $types ),
			'' !== $size ? $size : \WPMediaVerse\Core\SettingsHelper::max_upload_size_label( get_current_user_id() )
		);
	}

	/**
	 * A gallery tile's badge: its count, and for a mix of kinds one icon per kind with the kinds in its title.
	 * Mirrored by card-builders.js for tiles drawn in the browser.
	 *
	 * @since 2.8.0
	 *
	 * @param int      $count Items in the gallery.
	 * @param string[] $kinds Distinct media types inside, in position order.
	 */
	public static function gallery_badge( int $count, array $kinds ): void {
		$labels = self::media_kind_labels();
		$icons  = array(
			'image'           => 'image',
			'video'           => 'video',
			'audio'           => 'music',
			'document'        => 'file-text',
			'legacy_document' => 'file-text',
		);
		/* translators: %d: number of items. */
		$title = sprintf( _n( '%d item', '%d items', $count, 'wpmediaverse' ), $count );
		$mixed = count( $kinds ) > 1;
		if ( $mixed ) {
			/* translators: 1: a label, 2: its detail (a file name and why it was refused, or an item count and the kinds inside). */
			$title = sprintf( __( '%1$s: %2$s', 'wpmediaverse' ), $title, implode( ', ', array_map( static fn( $k ) => $labels[ $k ] ?? $k, $kinds ) ) );
		}
		echo '<span class="mvs-gallery-badge" title="' . esc_attr( $title ) . '" aria-label="' . esc_attr( $title ) . '">';
		foreach ( $mixed ? $kinds : array( 'gallery' ) as $kind ) {
			echo '<span class="mvs-icon"><i data-lucide="' . esc_attr( $icons[ $kind ] ?? 'images' ) . '" aria-hidden="true"></i></span>';
		}
		echo ' ' . esc_html( (string) $count ) . '</span>';
	}

	/**
	 * Load the gallery badges of one page in two queries, before its tiles render.
	 *
	 * @since 2.8.0
	 *
	 * @param int[]               $media_ids    The page's media ids.
	 * @param array<string,mixed> $listing_args The listing's query() args; only its filter keys are used.
	 */
	public function prime_gallery_badges( array $media_ids, array $listing_args = array() ): void {
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_kinds( $media_ids, null, self::gallery_filter_of( $listing_args ) );
	}

	/**
	 * One tile's gallery badge (gallery_badge()), or '' for a tile that is not a gallery cover. Prime the page first.
	 *
	 * @since 2.8.0
	 *
	 * @param int                 $media_id     Media id.
	 * @param array<string,mixed> $listing_args The listing's query() args; only its filter keys are used.
	 * @return string Escaped markup.
	 */
	public function gallery_badge_html( int $media_id, array $listing_args = array() ): string {
		$repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$filter = self::gallery_filter_of( $listing_args );
		$count  = (int) ( $repo->gallery_tile_counts( array( $media_id ), null, $filter )[ $media_id ] ?? 0 );
		if ( $count < 2 ) {
			return '';
		}
		ob_start();
		self::gallery_badge( $count, $repo->gallery_tile_kinds( array( $media_id ), null, $filter )[ $media_id ] ?? array() );
		return (string) ob_get_clean();
	}

	/**
	 * The filter part of a listing's query() args: the keys gallery_filter_args() produces.
	 *
	 * @param array<string,mixed> $listing_args query() args.
	 * @return array<string,mixed>
	 */
	private static function gallery_filter_of( array $listing_args ): array {
		return array_intersect_key( $listing_args, array_flip( array( 'media_types', 'tag_tt_id', 'category_tt_id', 'search', 'group_id' ) ) );
	}

	/**
	 * The review marker for a tile only its author and moderators are listed.
	 *
	 * "Under review" for an item held or flagged for review, "Not approved" for one
	 * a moderator rejected, nothing for an approved item. The same words the member
	 * dashboard uses; every grid renderer, PHP and JS, shows the same marker.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $media_row Media index row (needs moderation_status).
	 * @return string Escaped markup, or ''.
	 */
	public function review_badge( array $media_row ): string {
		$state = (string) ( $media_row['moderation_status'] ?? 'approved' );

		if ( in_array( $state, array( 'pending', 'flagged' ), true ) ) {
			$label = __( 'Under review', 'wpmediaverse' );
		} elseif ( 'rejected' === $state ) {
			$label = __( 'Not approved', 'wpmediaverse' );
		} else {
			return '';
		}

		return '<span class="mvs-review-badge mvs-review-badge--tile">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Render a complete grid item (thumbnail + overlay + info row).
	 *
	 * Reads media data from mvs_media_index via MediaRepository -- no get_post().
	 *
	 * @param int   $media_id Media ID (mvs_media_index.media_id).
	 * @param array $stats    Optional stats array with 'views', 'reactions', 'comments' keys.
	 * @param array $options  Optional rendering options:
	 *                        - 'show_author' (bool) Show author row below thumbnail. Default true.
	 *                        - 'show_overlay' (bool) Show stats overlay on hover. Default true.
	 *                        - 'data_attrs' (array) Extra data-* attributes for the grid item div.
	 *                        - 'bulk' (bool) Render the bulk-select control. Default false.
	 *                        - 'gallery_filter' (array) The listing's MediaRepository::gallery_filter_args(), so the badge counts what the listing shows.
	 *                        - 'size' (string) Image size. Default 'medium'.
	 */
	public function render_grid_item( int $media_id, array $stats = array(), array $options = array() ): void {
		$show_author  = $options['show_author'] ?? true;
		$show_overlay = $options['show_overlay'] ?? true;
		$show_actions = $options['show_actions'] ?? false;
		$bulk         = $options['bulk'] ?? false;
		$data_attrs   = $options['data_attrs'] ?? array();
		$size         = $options['size'] ?? \WPMediaVerse\Core\SettingsHelper::get_grid_thumb_size_key();

		// Read core fields from mvs_media_index.
		$media_row = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_all( $media_id );
		if ( empty( $media_row ) || empty( $media_row['media_id'] ) ) {
			return;
		}
		$media_status = $media_row['status'] ?? 'publish';
		$is_held      = 'draft' === $media_status && 'pending' === (string) ( $media_row['moderation_status'] ?? '' );
		if ( 'publish' !== $media_status && ! $is_held ) {
			return;
		}

		$media_title = $media_row['title'] ?? '';
		$author_id   = (int) ( $media_row['post_author'] ?? 0 );
		$permalink   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $media_id );
		$views       = isset( $stats['views'] ) ? (int) $stats['views'] : 0;
		$reactions   = isset( $stats['reactions'] ) ? (int) $stats['reactions'] : 0;
		$comments    = isset( $stats['comments'] ) ? (int) $stats['comments'] : 0;

		// Build data attributes string.
		$data_attrs['media-id']   = $media_id;
		$data_attrs['media-type'] = $this->get_media_type( $media_id );
		$data_str                 = '';
		foreach ( $data_attrs as $key => $val ) {
			$data_str .= ' data-' . esc_attr( $key ) . '="' . esc_attr( $val ) . '"';
		}

		// A gallery cover badges the items it stands for; any other tile stands
		// for itself (MediaRepository::gallery_tile_counts()).
		$group_count = (int) ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_counts( array( $media_id ), null, (array) ( $options['gallery_filter'] ?? array() ) )[ $media_id ] ?? 0 );
		$is_gallery  = $group_count > 1;

		$item_class = 'mvs-grid-item' . ( $is_gallery ? ' mvs-grid-item--gallery' : '' );

		// Interactivity API context for lightbox. currentUserId is included
		// so the shared-ui view.js can correctly gate authenticated UI
		// (favorite status read on lightbox open, etc.); without it the
		// "lightboxIsFavorited" state would never reflect server truth for
		// logged-in viewers — see the favorite-modal desync fix.
		$lightbox_ctx = wp_interactivity_data_wp_context(
			array(
				'mediaId'       => $media_id,
				'restUrl'       => esc_url_raw( rest_url( 'mvs/v1/' ) ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'currentUserId' => get_current_user_id(),
			)
		);

		$mvs_out = '<div class="' . esc_attr( $item_class ) . '"' . $data_str . $this->grid_item_ar_style( $media_row ) . ' data-wp-interactive="mvs/shared-ui" ' . $lightbox_ctx . '>';
		// $data_str is esc_attr()-wrapped pairs, grid_item_ar_style() esc_attr()s its value, $lightbox_ctx is wp_interactivity_data_wp_context() output.
		echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped (see above).

		// Bulk-select control, OPT-IN per surface and OWN ITEMS ONLY.
		//
		// Opt-in because this helper renders Explore, albums, collections and
		// both BuddyPress tabs — a checkbox added unconditionally would appear
		// on five surfaces when one asked for it.
		//
		// Own items only, and that is the whole design decision. A member must
		// never see a selection control on somebody else's photo: on a public
		// feed it reads as a bug or a leak, and it is the shape of support
		// ticket an owner gets asked about. The server would refuse the write
		// anyway — but it refuses SILENTLY, dropping the ids and returning 200,
		// so a checkbox here would produce "12 selected" and four changed. A
		// moderator sees exactly what a member sees, deliberately: one page at
		// one URL, with no invisible capability changing what is drawn.
		if ( $bulk && $author_id && get_current_user_id() === $author_id ) {
			printf(
				'<button type="button" class="mvs-bulk-check" data-mvs-bulk-id="%1$d" data-wp-interactive="mvs/explore" data-wp-on--click="actions.toggleExploreBulk" aria-pressed="false" aria-label="%2$s">'
					. '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>'
				. '</button>',
				(int) $media_id,
				esc_attr__( 'Select for bulk actions', 'wpmediaverse' )
			);
		}

		// Owner actions (delete) — rendered only when the caller explicitly
		// opts in via `show_actions`. Delete belongs on the user's own
		// BuddyPress "My Media" tab and group media tabs, not on public grids
		// like Explore, Albums, or Collections. Styling is scoped to
		// `#buddypress .mvs-bp-screen` so the button has no default styling
		// outside BP — rendering it on public grids would surface a bare
		// browser-default button. Additionally the viewer must own the media
		// or hold `manage_options`.
		$viewer_id = get_current_user_id();
		$can_edit  = $viewer_id > 0 && ( $viewer_id === $author_id || user_can( $viewer_id, 'manage_options' ) );
		if ( $show_actions && $can_edit ) {
			echo '<div class="mvs-grid-item-actions">';
			echo '<button type="button" class="mvs-grid-item-action mvs-media-edit-btn" data-media-id="' . esc_attr( (string) $media_id ) . '" aria-label="' . esc_attr__( 'Edit media settings', 'wpmediaverse' ) . '" title="' . esc_attr__( 'Edit settings', 'wpmediaverse' ) . '">';
			echo '<i data-lucide="settings" aria-hidden="true"></i>';
			echo '</button>';
			echo '<button type="button" class="mvs-grid-item-action mvs-grid-item-action--danger mvs-media-delete-btn" data-media-id="' . esc_attr( (string) $media_id ) . '" aria-label="' . esc_attr__( 'Delete media', 'wpmediaverse' ) . '" title="' . esc_attr__( 'Delete media', 'wpmediaverse' ) . '">';
			echo '<i data-lucide="trash-2" aria-hidden="true"></i>';
			echo '</button>';
			echo '</div>';
		}

		// Named on the link itself: an audio tile or a video with no poster
		// renders a placeholder with no <img alt>, and the link was then an
		// unnamed "link" to screen readers.
		$mvs_link_name = '' !== trim( (string) $media_title ) ? (string) $media_title : __( 'View media', 'wpmediaverse' );
		echo '<a href="' . esc_url( $permalink ) . '" class="mvs-grid-item-link" aria-label="' . esc_attr( $mvs_link_name ) . '">';

		// No alt passed: media_thumbnail() resolves it (AI description, else
		// title), the same text the lightbox and the JS cards use.
		$this->render_grid_thumbnail( $media_id, $size );

		echo $this->review_badge( $media_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes.

		if ( $is_gallery ) {
			$kinds = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_kinds( array( $media_id ), null, (array) ( $options['gallery_filter'] ?? array() ) )[ $media_id ] ?? array();
			self::gallery_badge( $group_count, $kinds );
		}

		if ( $show_overlay ) {
			/*
			 * Lucide, not emoji. These three were `&#x1F441;&#xFE0F;` /
			 * `&#x2764;&#xFE0F;` / `&#x1F4AC;` — entity-encoded, which is why a
			 * grep for literal emoji reported this file clean and the card was
			 * closed while they were still rendering.
			 *
			 * They are chrome, not content: labels for a count, unlike the
			 * lightbox reactions where the emoji IS the thing being counted.
			 * As emoji they ignored the token palette and dark mode, and they
			 * were inside the permalink <a>, so every grid link announced
			 * itself as "title 👁️ 1 ❤️ 0 💬 0". Icons are aria-hidden and each
			 * stat carries a real label instead.
			 */
			echo '<div class="mvs-grid-item-overlay">';
			$this->render_grid_stats( (int) $views, (int) $reactions, (int) $comments );
			echo '</div>';
		}

		echo '</a>';

		$this->render_grid_meta(
			$media_id,
			$mvs_link_name,
			array(
				'views'     => $views,
				'reactions' => $reactions,
				'comments'  => $comments,
			),
			$show_author ? (int) $author_id : 0
		);

		echo '</div>';
	}

	/**
	 * What a tile prints under its link: title, date and counts (the List layout
	 * shows these; grids keep counts in the hover overlay), then the uploader.
	 * One emitter for every grid that prints tiles, so List reads the same everywhere.
	 *
	 * @since 2.6.2
	 *
	 * @param int               $media_id  Media id.
	 * @param string            $name      Title shown in the row.
	 * @param array<string,int> $stats     views, reactions, comments.
	 * @param int               $author_id Uploader; 0 prints no uploader.
	 * @param bool              $reactions False leaves the reaction count out (media grid block's Show reactions).
	 */
	public function render_grid_meta( int $media_id, string $name, array $stats, int $author_id, bool $reactions = true ): void {
		$created = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'created_at' );
		echo '<div class="mvs-grid-item-details">';
		echo '<span class="mvs-grid-item-name">' . esc_html( $name ) . '</span>';
		if ( '' !== $created ) {
			echo '<time class="mvs-grid-item-date" datetime="' . esc_attr( gmdate( 'c', (int) strtotime( $created . ' UTC' ) ) ) . '">' . esc_html( self::date_label( $created ) ) . '</time>';
		}
		$this->render_grid_stats( (int) ( $stats['views'] ?? 0 ), $reactions ? (int) ( $stats['reactions'] ?? 0 ) : null, (int) ( $stats['comments'] ?? 0 ) );
		echo '</div>';

		if ( ! $author_id ) {
			return;
		}
		// Plain name only: badges belong on author-focused surfaces. Outside the
		// media permalink, so the profile link does not nest.
		$author_url  = $this->get_user_profile_url( $author_id );
		$author_name = $this->get_display_name_plain( $author_id );
		echo '<div class="mvs-grid-item-info">';
		echo '' !== $author_url ? '<a class="mvs-grid-item-author-link" href="' . esc_url( $author_url ) . '">' : '';
		echo get_avatar( $author_id, 24, '', '', array( 'class' => 'mvs-grid-avatar' ) );
		echo '<span class="mvs-grid-item-author">' . esc_html( $author_name ) . '</span>';
		echo '' !== $author_url ? '</a>' : '';
		echo '</div>';
	}

	/**
	 * A tile's counts: views (when any), reactions, comments.
	 *
	 * Lucide icons, aria-hidden, each count with a real label for screen readers.
	 *
	 * @param int      $views     Views.
	 * @param int|null $reactions Reactions; null prints no reaction count.
	 * @param int      $comments  Comments.
	 */
	private function render_grid_stats( int $views, ?int $reactions, int $comments ): void {
		echo '<div class="mvs-grid-item-stats">';
		if ( $views ) {
			echo '<span class="mvs-grid-stat">';
			echo '<i data-lucide="eye" aria-hidden="true"></i>';
			/* translators: %s: number of views, formatted for the current locale. */
			echo '<span class="mvs-sr-only">' . esc_html( sprintf( _n( '%s view', '%s views', (int) $views, 'wpmediaverse' ), number_format_i18n( $views ) ) ) . '</span>';
			echo '<span aria-hidden="true">' . esc_html( number_format_i18n( $views ) ) . '</span>';
			echo '</span>';
		}
		if ( null !== $reactions ) {
			echo '<span class="mvs-grid-stat">';
			echo '<i data-lucide="heart" aria-hidden="true"></i>';
			/* translators: %s: number of reactions. */
			echo '<span class="mvs-sr-only">' . esc_html( sprintf( _n( '%s reaction', '%s reactions', (int) $reactions, 'wpmediaverse' ), number_format_i18n( $reactions ) ) ) . '</span>';
			echo '<span aria-hidden="true">' . esc_html( number_format_i18n( $reactions ) ) . '</span>';
			echo '</span>';
		}
			echo '<span class="mvs-grid-stat">';
			echo '<i data-lucide="message-circle" aria-hidden="true"></i>';
			/* translators: %s: number of comments. */
			echo '<span class="mvs-sr-only">' . esc_html( sprintf( _n( '%s comment', '%s comments', (int) $comments, 'wpmediaverse' ), number_format_i18n( $comments ) ) ) . '</span>';
			echo '<span aria-hidden="true">' . esc_html( number_format_i18n( $comments ) ) . '</span>';
			echo '</span>';
		echo '</div>';
	}

	/**
	 * Bulk-fetch stats for an array of media IDs.
	 *
	 * @param int[] $media_ids Array of media IDs (mvs_media_index.media_id).
	 * @return array Associative array keyed by media_id with views/reactions/comments.
	 */
	public function bulk_get_stats( array $media_ids ): array {
		if ( empty( $media_ids ) ) {
			return array();
		}

		global $wpdb;
		$stats_table  = $wpdb->prefix . 'mvs_media_stats';
		$placeholders = implode( ',', array_fill( 0, count( $media_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT media_id, views, reactions, comments FROM {$stats_table} WHERE media_id IN ({$placeholders})",
				...$media_ids
			),
			ARRAY_A
		);
		// phpcs:enable

		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row['media_id'] ] = $row;
		}

		return $map;
	}

	/**
	 * Resolve the canonical Explore page URL.
	 *
	 * Prefers the configured `mvs_page_explore` page permalink (matching
	 * OverviewPage / SetupWizard), falling back to the /media/ rewrite only when
	 * no explore page exists. The back-link must not hardcode /media/, which
	 * sends users to the rewrite instead of the real page on sites whose explore
	 * page has a different slug (e.g. /explore-media/).
	 *
	 * The ONE place that answers "where is Explore". Templates in both plugins
	 * link here instead of spelling /media/, which a mapped page now redirects
	 *
	 * @since 2.6.0 public (was the private resolve_explore_url()).
	 *
	 * @return string
	 */
	public function explore_url(): string {
		$explore_id = (int) get_option( 'mvs_page_explore', 0 );
		if ( $explore_id && 'publish' === get_post_status( $explore_id ) ) {
			$url = get_permalink( $explore_id );
			if ( $url ) {
				return $url;
			}
		}
		return home_url( '/media/' );
	}

	/**
	 * The Explore search term from the current request.
	 *
	 * Explore searches with `q`, the same word the dashboard and the drive use,
	 * because `s` is a RESERVED WordPress query var: on a real page (a mapped
	 * Explore page, or the front page) `?s=` turns the request into the site's
	 * own search. `s` is still read so old /media/?s= links keep working
	 *
	 * @since 2.6.0
	 *
	 * @return string Sanitised term, or ''.
	 */
	public function explore_search(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state.
		foreach ( array( self::EXPLORE_SEARCH_PARAM, 's' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
				return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable

		return '';
	}

	/**
	 * The document listing page URL, or '' when there is not one.
	 *
	 * Returns an empty string rather than a fallback on purpose: with no document
	 * page there is nowhere sensible to send a member, and sending them to the
	 * MEDIA grid — which by design contains no documents — would be worse than
	 * leaving the link as Explore.
	 *
	 * @since 2.4.0
	 *
	 * @return string
	 */
	public function resolve_documents_url(): string {
		$page_id = (int) get_option( 'mvs_page_explore_documents', 0 );

		if ( $page_id ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return (string) $url;
			}
		}

		return '';
	}

	/**
	 * Whether a media row is a document of either kind.
	 *
	 * Uses DOCUMENT_LIBRARY, so a quarantined `legacy_document` also returns to
	 * the document page — it is not in a media grid either, so Explore would be
	 * just as wrong for it.
	 *
	 * @since 2.4.0
	 *
	 * @param int $media_id Media id.
	 * @return bool
	 */
	private function is_document( int $media_id ): bool {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		if ( ! $repo->exists( $media_id ) ) {
			return false;
		}

		return in_array(
			(string) $repo->get( $media_id, 'media_type' ),
			\WPMediaVerse\Core\MediaTypes::DOCUMENT_LIBRARY,
			true
		);
	}

	/**
	 * Resolve the parent route for a detail/edit page so the template can render
	 * a back-link in its header.
	 *
	 * Defined by docs/MOBILE_UX_GUIDELINE.md §6.3. Pages call this with a
	 * context string and receive a `[ 'url' => ..., 'label' => ... ]` pair (or
	 * null if the parent can't be resolved — in which case the template should
	 * skip the back link instead of rendering a broken one).
	 *
	 * Pro extensions can register their own contexts via the
	 * `mvs_parent_route` filter, applied at the end of this method.
	 * (The filter is `mvs_parent_route`; there is no `mvs_parent_url`.)
	 *
	 * @param string $context Page context — one of:
	 *                        'single-media', 'album', 'edit-profile',
	 *                        'challenge', 'battle', 'tournament'.
	 * @param array  $args    Optional context-specific args (e.g. media_id).
	 * @return array{url: string, label: string}|null
	 */
	public function get_parent_route( string $context, array $args = array() ): ?array {
		$parent = null;

		switch ( $context ) {
			case 'single-media':
				// A document goes back to the DOCUMENT page, never to Explore.
				// `media-single.php` is shared by both — that reuse is deliberate
				// (design §10) — but the back link is the one place where sharing
				// a template would tell a member the wrong thing about where they
				// came from, and offer them a grid their item is not in.
				// (Owner, 2026-08-09.)
				$media_id = isset( $args['media_id'] ) ? (int) $args['media_id'] : 0;

				if ( $media_id && $this->is_document( $media_id ) ) {
					// The OWNER came from their own drive, so send them back
					// there — not to the public Explore Documents listing, which
					// excludes private rows and would drop them on an empty "No
					// documents" grid the instant after previewing their own
					// private file. Everyone else (a
					// non-owner member, a logged-out viewer) gets the public
					// listing, which is the only documents surface they share.
					$viewer = get_current_user_id();
					$owner  = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'post_author' );

					if ( $viewer > 0 && $viewer === $owner ) {
						$drive_url = \WPMediaVerse\Core\DashboardSections::url( 'documents' );

						if ( '' !== $drive_url ) {
							$parent = array(
								'url'   => $drive_url,
								'label' => __( 'My documents', 'wpmediaverse' ),
							);
							break;
						}
					}

					$documents_url = $this->resolve_documents_url();

					if ( '' !== $documents_url ) {
						$parent = array(
							'url'   => $documents_url,
							'label' => __( 'Documents', 'wpmediaverse' ),
						);
						break;
					}
				}

				$parent = array(
					'url'   => $this->explore_url(),
					'label' => __( 'Explore', 'wpmediaverse' ),
				);
				break;

			case 'album':
			case 'collection':
				$author_id = isset( $args['author_id'] ) ? (int) $args['author_id'] : 0;
				// The owner came from their own Albums or Collections list in My Media, so that is where back goes.
				$own_list = $author_id && get_current_user_id() === $author_id ? \WPMediaVerse\Core\DashboardSections::url( 'album' === $context ? 'albums' : 'collections' ) : '';
				if ( '' !== $own_list ) {
					$parent = array(
						'url'   => $own_list,
						'label' => 'album' === $context ? __( 'My albums', 'wpmediaverse' ) : __( 'My collections', 'wpmediaverse' ),
					);
				} elseif ( $author_id ) {
					$parent = array(
						'url'   => $this->get_user_profile_url( $author_id ),
						'label' => __( 'Profile', 'wpmediaverse' ),
					);
				} else {
					$parent = array(
						'url'   => $this->explore_url(),
						'label' => __( 'Explore', 'wpmediaverse' ),
					);
				}
				break;

			case 'edit-profile':
				$user_id = isset( $args['user_id'] ) ? (int) $args['user_id'] : get_current_user_id();
				if ( $user_id ) {
					$parent = array(
						'url'   => $this->get_user_profile_url( $user_id ),
						'label' => __( 'My profile', 'wpmediaverse' ),
					);
				}
				break;

			case 'challenge':
				$parent = array(
					'url'   => home_url( '/media/challenges/' ),
					'label' => __( 'Challenges', 'wpmediaverse' ),
				);
				break;

			case 'battle':
				$parent = array(
					'url'   => home_url( '/media/battles/' ),
					'label' => __( 'Battles', 'wpmediaverse' ),
				);
				break;

			case 'tournament':
				$parent = array(
					'url'   => home_url( '/media/tournaments/' ),
					'label' => __( 'Tournaments', 'wpmediaverse' ),
				);
				break;
		}

		/**
		 * Filter the parent route resolved for a back-link.
		 *
		 * Pro extensions register their own contexts here (e.g. 'leaderboard').
		 *
		 * @since 1.1.2
		 *
		 * @param array|null $parent  ['url' => ..., 'label' => ...] or null.
		 * @param string     $context Context string passed by the template.
		 * @param array      $args    Context args.
		 */
		return apply_filters( 'mvs_parent_route', $parent, $context, $args );
	}

	/**
	 * Render a back-link header for a detail/edit page.
	 *
	 * Echoes `<a class="mvs-back-link" ...>` per docs/MOBILE_UX_GUIDELINE.md §6.2.
	 * Silently no-ops if the parent route can't be resolved.
	 *
	 * @param string $context See get_parent_route().
	 * @param array  $args    See get_parent_route().
	 */
	public function render_back_link( string $context, array $args = array() ): void {
		$parent = $this->get_parent_route( $context, $args );
		if ( ! $parent || empty( $parent['url'] ) ) {
			return;
		}
		$label = ! empty( $parent['label'] ) ? (string) $parent['label'] : __( 'Back', 'wpmediaverse' );
		printf(
			'<a class="mvs-back-link" href="%1$s" aria-label="%2$s" data-mvs-tooltip="%2$s"><i data-lucide="arrow-left" aria-hidden="true"></i><span class="mvs-back-link__label">%3$s</span></a>',
			esc_url( $parent['url'] ),
			esc_attr( sprintf( /* translators: %s: parent page label */ __( 'Back to %s', 'wpmediaverse' ), $label ) ),
			esc_html( $label )
		);
	}

	/**
	 * The one visitor sign-in prompt: icon, one line, Log in, and Create an
	 * account when registration is open. My Media, Upload and every other
	 * member-only surface use this, so a visitor meets one pattern instead of
	 * three (2.6.0 member walk).
	 *
	 * @since 2.6.0
	 *
	 * @param string $icon    Lucide icon name.
	 * @param string $title   Heading, e.g. "Log in to upload".
	 * @param string $message One plain line.
	 * @param string $return  Where login sends the visitor back to. Default: the current post's
	 *                        permalink; a virtual route (no post, e.g. /messages/) passes its own URL.
	 * @return string Escaped HTML.
	 */
	public function render_login_gate( string $icon, string $title, string $message, string $return = '' ): string {
		// A shortcode on an ordinary page returns this before loading anything
		// else, so the gate brings its own look and icon.
		wp_enqueue_style( 'mvs-frontend' );
		wp_enqueue_script( 'mvs-lucide' );

		$return  = '' !== $return ? $return : (string) get_permalink();
		$actions = array(
			array(
				'url'     => self::login_url( $return ),
				'label'   => __( 'Log in', 'wpmediaverse' ),
				'variant' => 'primary',
			),
		);
		if ( get_option( 'users_can_register' ) ) {
			$actions[] = array(
				'url'     => function_exists( 'wc_registration_url' ) ? wc_registration_url( $return ) : wp_registration_url(),
				'label'   => __( 'Create an account', 'wpmediaverse' ),
				'variant' => 'secondary',
			);
		}

		return $this->render_block_empty_state(
			array(
				'icon'    => $icon,
				'title'   => $title,
				'message' => $message,
				'actions' => $actions,
			)
		);
	}

	/**
	 * Render a frontend / block empty-state panel (Coding Rule #11).
	 *
	 * One canonical empty state for every front-end "nothing here yet" surface,
	 * replacing the ~5 hand-rolled variants (`.mvs-no-media`, ad-hoc
	 * `.mvs-empty-state-frontend` blocks, etc.). Token-driven + dark-mode-safe
	 * via the shared `.mvs-empty-state-frontend` styles.
	 *
	 * @param array $args {
	 *     @type string $icon    Lucide icon name. Default 'image'.
	 *     @type string $title   Heading (optional).
	 *     @type string $message Body line (optional).
	 *     @type array  $actions List of [ 'url' | 'on_click' => , 'label' => , 'variant' => ] links, or buttons bound to an Interactivity action.
	 *     @type string $class   Extra wrapper class(es).
	 *     @type string $after   Pre-escaped HTML inside the panel after the actions (Explore's popular tags).
	 * }
	 * @return string Escaped HTML.
	 */
	public function render_block_empty_state( array $args = array() ): string {
		$icon    = isset( $args['icon'] ) ? (string) $args['icon'] : 'image';
		$title   = isset( $args['title'] ) ? (string) $args['title'] : '';
		$message = isset( $args['message'] ) ? (string) $args['message'] : '';
		$actions = ( isset( $args['actions'] ) && is_array( $args['actions'] ) ) ? $args['actions'] : array();
		$extra   = isset( $args['class'] ) ? ' ' . (string) $args['class'] : '';

		$html  = '<div class="mvs-empty-state-frontend' . esc_attr( $extra ) . '" role="status">';
		$html .= '<span class="mvs-empty-state-icon" aria-hidden="true"><i data-lucide="' . esc_attr( $icon ) . '"></i></span>';
		if ( '' !== $title ) {
			$html .= '<h3 class="mvs-empty-state-title">' . esc_html( $title ) . '</h3>';
		}
		if ( '' !== $message ) {
			$html .= '<p class="mvs-empty-state-message">' . esc_html( $message ) . '</p>';
		}
		if ( ! empty( $actions ) ) {
			$html .= '<div class="mvs-empty-state-actions">';
			foreach ( $actions as $action ) {
				if ( empty( $action['label'] ) || ( empty( $action['url'] ) && empty( $action['on_click'] ) ) ) {
					continue;
				}
				$variant = isset( $action['variant'] ) ? (string) $action['variant'] : 'primary';
				// 'on_click' (an Interactivity action such as 'actions.openFilePicker')
				// renders a button for in-page actions; 'url' renders a link.
				$html .= empty( $action['on_click'] )
					? sprintf(
						'<a href="%1$s" class="mvs-btn mvs-btn--%2$s">%3$s</a>',
						esc_url( $action['url'] ),
						esc_attr( $variant ),
						esc_html( $action['label'] )
					)
					: sprintf(
						'<button type="button" class="mvs-btn mvs-btn--%1$s" data-wp-on--click="%2$s">%3$s</button>',
						esc_attr( $variant ),
						esc_attr( (string) $action['on_click'] ),
						esc_html( $action['label'] )
					);
			}
			$html .= '</div>';
		}
		if ( ! empty( $args['after'] ) ) {
			$html .= (string) $args['after'];
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * Sort and direction for a media listing, read from the URL.
	 *
	 * The ONE reader for `?sort=` / `?order=` on Explore, profiles and every
	 * Pro layout, so the Grid and the Pro layouts offer the same sort and
	 * Load More (which reads the same URL) continues the same order. An
	 * allowlist, never the caller's string: `orderby` reaches SQL as an
	 * identifier, so an unknown value falls back to newest first.
	 *
	 * @since 2.4.2
	 * @return array{orderby: string, order: string} orderby created_at|title|views; order ASC|DESC.
	 */
	public function explore_sort(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view controls on a GET page.
		$sort  = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : '';
		$order = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// "oldest" is the one-select spelling of created_at ascending (2.6.0);
		// ?sort=created_at&order=asc and ?sort=title links keep working.
		if ( 'oldest' === $sort ) {
			return array(
				'orderby' => 'created_at',
				'order'   => 'ASC',
			);
		}

		return array(
			'orderby' => in_array( $sort, array( 'created_at', 'title', 'views', 'trending' ), true ) ? $sort : 'created_at',
			'order'   => 'asc' === $order ? 'ASC' : 'DESC',
		);
	}

	/**
	 * When members cannot choose privacy, the line that tells them who will see
	 * their upload instead of a missing control.
	 *
	 * @since 2.6.1
	 * @return string Escaped HTML, or '' when the member chooses per upload.
	 */
	public static function fixed_privacy_note(): string {
		if ( \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy() ) {
			return '';
		}
		$level  = \WPMediaVerse\Core\SettingsHelper::get_default_privacy();
		$labels = self::privacy_labels();
		return '<p class="mvs-modal-note mvs-privacy-fixed">' . esc_html(
			sprintf(
				/* translators: %s: privacy label, e.g. "Members: logged-in users only". */
				__( '%s. The site owner sets this for every upload.', 'wpmediaverse' ),
				$labels[ $level ] ?? $level
			)
		) . '</p>';
	}

	/**
	 * The empty Explore feed, saying why it is empty: an unknown tag or category, a search with no
	 * results, a filter or type that matched nothing, or a site with no media yet. Each way out
	 * ("Browse all media", popular tags, Upload) comes with it.
	 *
	 * One panel for Free's Explore grid and every Pro feed layout, so a member never meets a bare
	 * "No media items found." on one layout and the full panel on another.
	 *
	 * @since 2.8.2
	 *
	 * @param array<string,mixed> $args {
	 *     @type string $archive_url Explore URL "Browse all media" returns to. Required.
	 *     @type string $search      Search term. Default the request's (explore_search()).
	 *     @type string $filter_tag  Resolved tag slug filtered on.
	 *     @type string $filter_cat  Resolved category slug filtered on.
	 *     @type string $invalid_tag Tag slug that does not exist.
	 *     @type string $invalid_cat Category slug that does not exist.
	 *     @type string $type        Media type filtered on. Default the request's (explore_type()).
	 * }
	 * @return string Escaped HTML.
	 */
	public function render_explore_empty_state( array $args ): string {
		$args        = wp_parse_args(
			$args,
			array(
				'archive_url' => '',
				'search'      => $this->explore_search(),
				'filter_tag'  => '',
				'filter_cat'  => '',
				'invalid_tag' => '',
				'invalid_cat' => '',
				'type'        => $this->explore_type(),
			)
		);
		$archive_url = (string) $args['archive_url'];
		$browse_all  = array(
			array(
				'url'   => $archive_url,
				'label' => __( 'Browse all media', 'wpmediaverse' ),
			),
		);
		$suggest     = false;
		if ( '' !== $args['invalid_tag'] || '' !== $args['invalid_cat'] ) {
			$state   = array(
				'icon'    => 'search-x',
				'title'   => '' !== $args['invalid_tag']
					/* translators: %s: tag slug that could not be found. */
					? sprintf( __( 'Tag "%s" not found', 'wpmediaverse' ), $args['invalid_tag'] )
					/* translators: %s: category slug that could not be found. */
					: sprintf( __( 'Category "%s" not found', 'wpmediaverse' ), $args['invalid_cat'] ),
				'message' => __( 'Browse all media, or pick a popular tag below.', 'wpmediaverse' ),
				'actions' => $browse_all,
			);
			$suggest = true;
		} elseif ( '' !== $args['search'] ) {
			$state   = array(
				'icon'    => 'search-x',
				/* translators: %s: search term entered by the user. */
				'title'   => sprintf( __( 'No results for "%s"', 'wpmediaverse' ), $args['search'] ),
				'message' => __( 'Try a different keyword or browse by popular tag:', 'wpmediaverse' ),
				'actions' => $browse_all,
			);
			$suggest = true;
		} elseif ( '' !== $args['filter_tag'] || '' !== $args['filter_cat'] ) {
			// A filter that resolved but matched nothing: never "No media has been shared yet" on a busy site.
			$term  = '' !== $args['filter_tag'] ? get_term_by( 'slug', $args['filter_tag'], 'mvs_tag' ) : get_term_by( 'slug', $args['filter_cat'], 'mvs_category' );
			$name  = $term ? $term->name : ( '' !== $args['filter_tag'] ? $args['filter_tag'] : $args['filter_cat'] );
			$state = array(
				'icon'    => 'search-x',
				'title'   => '' !== $args['filter_tag']
					/* translators: %s: tag name being filtered on. */
					? sprintf( __( 'No media tagged "%s" yet', 'wpmediaverse' ), $name )
					/* translators: %s: category name being filtered on. */
					: sprintf( __( 'No media in "%s" yet', 'wpmediaverse' ), $name ),
				'message' => __( 'Nothing matches this filter right now. Browse everything, or pick another filter.', 'wpmediaverse' ),
				'actions' => $browse_all,
			);
		} elseif ( '' !== $args['type'] ) {
			$state = array(
				'icon'    => 'search-x',
				'title'   => __( 'Nothing of this type yet', 'wpmediaverse' ),
				'message' => __( 'Choose another type above, or browse everything.', 'wpmediaverse' ),
				'actions' => array(
					array(
						'url'   => remove_query_arg( 'mvs_type' ),
						'label' => __( 'Browse all media', 'wpmediaverse' ),
					),
				),
			);
		} else {
			$upload_page_id = (int) get_option( 'mvs_page_upload', 0 );
			$state          = array(
				'icon'    => 'image-off',
				'title'   => __( 'No media has been shared yet', 'wpmediaverse' ),
				'message' => __( 'Be the first to share something with the community!', 'wpmediaverse' ),
				'actions' => is_user_logged_in() && $upload_page_id
					? array(
						array(
							'url'   => (string) get_permalink( $upload_page_id ),
							'label' => __( 'Upload Media', 'wpmediaverse' ),
						),
					)
					: array(),
			);
		}

		if ( $suggest ) {
			// The tag cloud's own source: counted against the media index, so a suggested tag has media behind it.
			$tags = \WPMediaVerse\Core\Plugin::container()->get( 'cache' )->tag_cloud( 5 );
			if ( ! empty( $tags ) ) {
				$state['after'] = '<div class="mvs-tag-cloud mvs-empty-state-tags">';
				foreach ( $tags as $tag ) {
					$state['after'] .= '<a href="' . esc_url( add_query_arg( 'mvs_tag', $tag->slug, $archive_url ) ) . '" class="mvs-tag-cloud-item">' . esc_html( $tag->name ) . '</a>';
				}
				$state['after'] .= '</div>';
			}
		}

		return $this->render_block_empty_state( $state );
	}

	/**
	 * Media type the visitor filtered Explore to (?mvs_type=), or '' for all.
	 *
	 * @since 2.6.1
	 * @return string image|video|audio|''.
	 */
	public function explore_type(): string {
		// Feeds only: a profile counts and lists through its own author query.
		if ( get_query_var( 'mvs_profile_user' ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter on a GET page.
		$type = isset( $_GET['mvs_type'] ) ? sanitize_key( wp_unslash( $_GET['mvs_type'] ) ) : '';
		return in_array( $type, MediaTypes::MEDIA_LIBRARY, true ) ? $type : '';
	}

	/**
	 * The Explore toolbar: item count, sort and direction, as a GET form.
	 *
	 * Rendered by the Grid layout and every Pro layout (feeds and profiles), so
	 * a visitor gets the same controls whichever layout the owner picked.
	 *
	 * @since 2.4.2
	 *
	 * @param int        $total_items Items in the listing.
	 * @param array|null $hidden      [ name => value ] carried on submit. Null =
	 *                                the current search, tag and category.
	 * @param bool       $capped      $total_items came from count_up_to(): above
	 *                                the cap it reads "1,000+ items". @since 2.8.0
	 * @param bool       $type_filter Offer the Type select. False for a gallery
	 *                                fixed to one type, where it would do nothing. @since 2.8.1
	 * @return string Escaped HTML.
	 */
	public function render_explore_sort_toolbar( int $total_items, ?array $hidden = null, bool $capped = false, bool $type_filter = true ): string {
		// Nothing to sort. A Type filter that matched nothing keeps the bar, so
		// the visitor can change it back.
		if ( $total_items < 1 && '' === $this->explore_type() ) {
			return '';
		}
		if ( null === $hidden ) {
			$hidden = array(
				self::EXPLORE_SEARCH_PARAM => $this->explore_search(),
				'mvs_tag'                  => (string) get_query_var( 'mvs_tag', '' ),
				'mvs_category'             => (string) get_query_var( 'mvs_category', '' ),
			);
		}
		$sort = $this->explore_sort();

		return $this->render_panel_toolbar(
			array(
				'id'      => 'mvs-explore',
				'form'    => true,
				'class'   => 'mvs-explore__controls',
				'hidden'  => array_filter( $hidden ),
				'count'   => $capped && $total_items > \WPMediaVerse\Repository\MediaRepository::LISTING_COUNT_CAP
					? sprintf(
						/* translators: %s: a round number of media items, for example 1,000. */
						__( '%s+ items', 'wpmediaverse' ),
						number_format_i18n( \WPMediaVerse\Repository\MediaRepository::LISTING_COUNT_CAP )
					)
					: sprintf(
						/* translators: %s: number of items, formatted for the current locale. */
						_n( '%s item', '%s items', $total_items, 'wpmediaverse' ),
						number_format_i18n( $total_items )
					),
				'filters' => ( ! $type_filter || get_query_var( 'mvs_profile_user' ) ) ? array() : array(
					array(
						'name'    => 'mvs_type',
						'label'   => __( 'Type', 'wpmediaverse' ),
						'value'   => $this->explore_type(),
						'options' => array(
							''      => __( 'All types', 'wpmediaverse' ),
							'image' => __( 'Photos', 'wpmediaverse' ),
							'video' => __( 'Videos', 'wpmediaverse' ),
							'audio' => __( 'Audio', 'wpmediaverse' ),
						),
					),
				),
				// One select, field and direction together (2.6.0).
				'sort'    => array(
					'name'    => 'sort',
					'label'   => __( 'Sort by', 'wpmediaverse' ),
					'value'   => ( 'created_at' === $sort['orderby'] && 'ASC' === $sort['order'] ) ? 'oldest' : $sort['orderby'],
					'options' => array(
						'created_at' => __( 'Newest', 'wpmediaverse' ),
						'trending'   => __( 'Trending', 'wpmediaverse' ),
						'oldest'     => __( 'Oldest', 'wpmediaverse' ),
						'views'      => __( 'Most viewed', 'wpmediaverse' ),
					),
				),
				'submit'  => __( 'Apply', 'wpmediaverse' ),
			)
		);
	}

	/**
	 * Render the toolbar that sits above a panel's list or grid.
	 *
	 * ONE shape for every list surface: search, count, filters, sort, direction.
	 * Before this there was exactly one toolbar in the whole dashboard — the
	 * document drive's — and it was a private method on a Pro class. Media,
	 * Albums, Favourites and Collections had no search, no sort, no filter and
	 * no count at all, so "the same product" meant five different answers to
	 * "how do I find one of these".
	 *
	 * BOTH RENDERING MODELS ARE SERVED, deliberately, because the dashboard runs
	 * two: the document drive is a server-rendered GET form (works with
	 * JavaScript off, every view a shareable URL), and the other four panels are
	 * client-side Interactivity. This helper emits the markup; the caller says
	 * how it is driven. `form` wraps it in a GET form for the server-rendered
	 * side; `attrs` on any control carries the Interactivity bindings for the
	 * client side. Both write the SAME query keys — `s`, `orderby`, `order` —
	 * so a URL from one panel reads the same as a URL from another.
	 *
	 * @since 2.4.0
	 *
	 * @param array $args {
	 *     @type string $id       Id prefix for label/control association. Required.
	 *     @type bool   $form     Wrap in a GET form (server-rendered panels).
	 *     @type array  $hidden   [ name => value ] hidden fields carried on submit.
	 *     @type array  $search   [ name, value, label, placeholder, attrs ].
	 *     @type string $count    Pre-formatted, already-pluralised count line.
	 *     @type array  $filters  List of [ name, label, value, options, attrs ].
	 *     @type array  $sort     [ name, label, value, options, attrs ].
	 *     @type array  $order    [ name, label, value, options, attrs ].
	 *     @type string $submit   Submit label. Omit for client-driven panels,
	 *                            which apply on change and need no button.
	 *     @type string $class    Extra wrapper class(es).
	 *     @type array  $attrs    data-* / aria-* attributes on the wrapper.
	 * }
	 * @return string Escaped HTML.
	 */
	public function render_panel_toolbar( array $args = array() ): string {
		$id     = isset( $args['id'] ) ? (string) $args['id'] : 'mvs-panel';
		$form   = ! empty( $args['form'] );
		$extra  = isset( $args['class'] ) ? ' ' . (string) $args['class'] : '';
		$submit = isset( $args['submit'] ) ? (string) $args['submit'] : '';

		$wrap = $this->toolbar_attrs( $args );
		$html = $form
			? '<form class="mvs-panel-toolbar' . esc_attr( $extra ) . '" method="get" role="search"' . $wrap . '>'
			: '<div class="mvs-panel-toolbar' . esc_attr( $extra ) . '" role="search"' . $wrap . '>';

		if ( $form && ! empty( $args['hidden'] ) && is_array( $args['hidden'] ) ) {
			foreach ( $args['hidden'] as $name => $value ) {
				// Carrying the view across is what stops a filter from teleporting
				// the member out of the folder or the trash they were looking at.
				$html .= sprintf(
					'<input type="hidden" name="%1$s" value="%2$s" />',
					esc_attr( (string) $name ),
					esc_attr( (string) $value )
				);
			}
		}

		if ( ! empty( $args['search'] ) && is_array( $args['search'] ) ) {
			$html .= $this->toolbar_search( $id, $args['search'] );
		}

		if ( ! empty( $args['count'] ) ) {
			// A string for a server-rendered panel; an array for a client-driven
			// one, which needs somewhere to hang `data-wp-text` so the number
			// follows the search rather than freezing at whatever the page was
			// built with. The comment below always claimed the panels rewrote
			// this — there was no way for them to.
			$count = is_array( $args['count'] ) ? $args['count'] : array( 'text' => $args['count'] );

			// aria-live: a client-driven panel rewrites this after a search, and
			// "3 albums" changing silently is the result a screen reader misses.
			$html .= '<span class="mvs-panel-toolbar__count" aria-live="polite"'
				. $this->toolbar_attrs( $count ) . '>'
				. esc_html( (string) ( $count['text'] ?? '' ) )
				. '</span>';
		}

		$selects = array();

		if ( ! empty( $args['filters'] ) && is_array( $args['filters'] ) ) {
			foreach ( $args['filters'] as $filter ) {
				$selects[] = $filter;
			}
		}

		// The direction labels depend on the SORT field, and this is the one
		// place both are in scope, so every caller gets them right without
		// restating them.
		//
		// This OVERRIDES whatever options the caller passed. Deferring to them
		// was the first version of this fix and it changed nothing: all seven
		// call sites hand over the same hard-coded Newest/Oldest pair, which is
		// precisely the defect. A caller that genuinely needs its own wording
		// uses the mvs_direction_labels filter, which knows the field.
		if ( ! empty( $args['order'] ) && is_array( $args['order'] ) && ! empty( $args['sort']['value'] ) ) {
			$args['order']['options'] = $this->direction_labels( (string) $args['sort']['value'] );
		}

		foreach ( array( 'sort', 'order' ) as $key ) {
			if ( ! empty( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
				$selects[] = $args[ $key ];
			}
		}

		foreach ( $selects as $select ) {
			$html .= $this->toolbar_select( $id, $select );
		}

		if ( '' !== $submit ) {
			// Only a visitor without JavaScript needs it: panel-toolbar.js submits on change, so it is printed
			// inside noscript and never flashes on load for everyone else.
			$html .= '<noscript><button type="submit" class="mvs-btn mvs-btn--secondary mvs-panel-toolbar__apply">' . esc_html( $submit ) . '</button></noscript>';
		}

		$html .= $form ? '</form>' : '</div>';

		return $html;
	}

	/**
	 * The toolbar's search field.
	 *
	 * @since 2.4.0
	 *
	 * @param string $id     Id prefix.
	 * @param array  $search Field config.
	 * @return string
	 */
	private function toolbar_search( string $id, array $search ): string {
		$name        = isset( $search['name'] ) ? (string) $search['name'] : 's';
		$value       = isset( $search['value'] ) ? (string) $search['value'] : '';
		$label       = isset( $search['label'] ) ? (string) $search['label'] : __( 'Search', 'wpmediaverse' );
		$placeholder = isset( $search['placeholder'] ) ? (string) $search['placeholder'] : $label;
		$field_id    = $id . '-search';

		return sprintf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label>'
			. '<input id="%1$s" class="mvs-panel-toolbar__search" type="search" name="%3$s" value="%4$s" placeholder="%5$s"%6$s />',
			esc_attr( $field_id ),
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			$this->toolbar_attrs( $search )
		);
	}

	/**
	 * Direction labels that match the field being sorted.
	 *
	 * Every toolbar offered "Newest first / Oldest first" whatever the sort
	 * was, so Explore sorted by Title labelled A-Z as "Newest first", the drive
	 * sorted by Size called largest-first "Newest", and Trending had an
	 * "Oldest first" that means nothing at all. Seven call sites shared one
	 * hard-coded pair.
	 *
	 * Derived from what the field IS, not from a list of field names: anything
	 * unrecognised falls back to the ascending/descending pair, which is true
	 * of every sort. Add a sort field anywhere and it gets a sane label without
	 * being registered here.
	 *
	 * @since 2.4.2
	 *
	 * @param string $sort_field The current `sort`/`orderby` value.
	 * @return array<string,string> desc => label, asc => label.
	 */
	public function direction_labels( string $sort_field ): array {
		$field = strtolower( trim( $sort_field ) );

		// Chronological: the only family where "newest" is the honest word.
		$chronological = array( 'date', 'created_at', 'favorited', 'updated_at', 'published' );

		// Alphabetical.
		$alphabetical = array( 'title', 'name', 'filename', 'author' );

		if ( in_array( $field, $chronological, true ) ) {
			$labels = array(
				'desc' => __( 'Newest first', 'wpmediaverse' ),
				'asc'  => __( 'Oldest first', 'wpmediaverse' ),
			);
		} elseif ( in_array( $field, $alphabetical, true ) ) {
			$labels = array(
				'desc' => __( 'Z to A', 'wpmediaverse' ),
				'asc'  => __( 'A to Z', 'wpmediaverse' ),
			);
		} else {
			// Quantitative - views, size, trending, popular, and anything a
			// filter adds later. "Most first" reads correctly for all of them.
			$labels = array(
				'desc' => __( 'Most first', 'wpmediaverse' ),
				'asc'  => __( 'Fewest first', 'wpmediaverse' ),
			);
		}

		/**
		 * Filter the direction labels for a sort field.
		 *
		 * @since 2.5.0
		 *
		 * @param array<string,string> $labels     desc/asc labels.
		 * @param string               $sort_field The field being sorted.
		 */
		return (array) apply_filters( 'mvs_direction_labels', $labels, $field );
	}

	/**
	 * One labelled select in the toolbar.
	 *
	 * @since 2.4.0
	 *
	 * @param string $id     Id prefix.
	 * @param array  $select Select config.
	 * @return string
	 */
	private function toolbar_select( string $id, array $select ): string {
		$name    = isset( $select['name'] ) ? (string) $select['name'] : '';
		$label   = isset( $select['label'] ) ? (string) $select['label'] : '';
		$value   = isset( $select['value'] ) ? (string) $select['value'] : '';
		$options = ( isset( $select['options'] ) && is_array( $select['options'] ) ) ? $select['options'] : array();

		if ( '' === $name || ! $options ) {
			return '';
		}

		$field_id = $id . '-' . sanitize_key( $name );

		$html = sprintf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" class="mvs-panel-toolbar__select" name="%3$s"%4$s>',
			esc_attr( $field_id ),
			esc_html( $label ),
			esc_attr( $name ),
			$this->toolbar_attrs( $select )
		);

		foreach ( $options as $option_value => $option_label ) {
			$html .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( (string) $option_value ),
				selected( $value, (string) $option_value, false ),
				esc_html( (string) $option_label )
			);
		}

		return $html . '</select>';
	}

	/**
	 * Extra attributes for a toolbar control.
	 *
	 * This is the seam that lets one markup helper serve both engines: the
	 * client-side panels pass their `data-wp-on--*` bindings through here and
	 * the server-rendered drive passes nothing.
	 *
	 * Attribute NAMES are restricted to `data-*` and `aria-*`. A caller cannot
	 * reach in and set `onclick`, and cannot overwrite `name`, `value` or `id`
	 * and quietly repoint the control at a different parameter.
	 *
	 * @since 2.4.0
	 *
	 * @param array $config Control config, possibly carrying `attrs`.
	 * @return string Leading-space-prefixed attribute string, or ''.
	 */
	private function toolbar_attrs( array $config ): string {
		if ( empty( $config['attrs'] ) || ! is_array( $config['attrs'] ) ) {
			return '';
		}

		$out = '';

		foreach ( $config['attrs'] as $attr => $value ) {
			$attr = (string) $attr;

			if ( ! preg_match( '/^(data|aria)-[a-z0-9_-]+$/i', $attr ) ) {
				continue;
			}

			$out .= sprintf( ' %s="%s"', esc_attr( $attr ), esc_attr( (string) $value ) );
		}

		return $out;
	}

	/**
	 * Render an admin-screen empty-state panel (Coding Rule #11).
	 *
	 * Companion to render_block_empty_state() for wp-admin list tables and
	 * dashboard panels, using the `.mvs-empty-state-admin` styles.
	 *
	 * @param array $args {
	 *     @type string $icon    Lucide icon name.
	 *     @type string $title   Heading.
	 *     @type string $message Sentence under the heading.
	 *     @type string $tone    '' (muted icon) or 'success' (green icon, for "all clear").
	 *     @type string $actions Buttons or links under the message. Already-escaped HTML: the caller
	 *                           builds it with esc_url()/esc_html(); it is printed as given.
	 * }
	 * @return string Escaped HTML.
	 */
	public function render_admin_empty_state( array $args = array() ): string {
		$icon    = isset( $args['icon'] ) ? (string) $args['icon'] : 'inbox';
		$title   = isset( $args['title'] ) ? (string) $args['title'] : '';
		$message = isset( $args['message'] ) ? (string) $args['message'] : '';
		$actions = isset( $args['actions'] ) ? (string) $args['actions'] : '';
		$tone    = isset( $args['tone'] ) && 'success' === $args['tone'] ? ' class="mvs-empty-state-admin__success"' : '';

		// The markup admin.css styles (icon, h3, p). Emitting <p> titles with
		// classes no stylesheet defines would leave nothing using the helper and
		// every admin screen hand-rolling its own.
		$html  = '<div class="mvs-empty-state-admin" role="status">';
		$html .= '<i data-lucide="' . esc_attr( $icon ) . '"' . $tone . ' aria-hidden="true"></i>';
		if ( '' !== $title ) {
			$html .= '<h3>' . esc_html( $title ) . '</h3>';
		}
		if ( '' !== $message ) {
			$html .= '<p>' . esc_html( $message ) . '</p>';
		}
		if ( '' !== $actions ) {
			$html .= '<div class="mvs-empty-state-admin__actions">' . $actions . '</div>';
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * The one header every MediaVerse admin page opens with (Free and Pro):
	 * icon + title, an optional badge, a one-line description and an actions
	 * slot, followed by `.wp-header-end` so WordPress drops admin notices below
	 * the header instead of inside it.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,string> $args {
	 *     @type string $title       Page title. Required.
	 *     @type string $icon        Lucide icon name.
	 *     @type string $badge       Short label after the title (the version, on Overview only).
	 *     @type string $description One plain sentence under the title.
	 *     @type string $actions     Buttons or links on the right. Already-escaped HTML: the caller
	 *                               builds it with esc_url()/esc_html(); it is printed as given.
	 * }
	 * @return string Escaped HTML.
	 */
	public function render_admin_page_header( array $args ): string {
		$title       = isset( $args['title'] ) ? (string) $args['title'] : '';
		$icon        = isset( $args['icon'] ) ? (string) $args['icon'] : '';
		$badge       = isset( $args['badge'] ) ? (string) $args['badge'] : '';
		$description = isset( $args['description'] ) ? (string) $args['description'] : '';
		$actions     = isset( $args['actions'] ) ? (string) $args['actions'] : '';

		$html = '<div class="mvs-page-header"><div class="mvs-page-header__left"><h1 class="mvs-page-header__title">';
		if ( '' !== $icon ) {
			$html .= '<i data-lucide="' . esc_attr( $icon ) . '" aria-hidden="true"></i>';
		}
		$html .= '<span>' . esc_html( $title ) . '</span>';
		if ( '' !== $badge ) {
			$html .= '<span class="mvs-page-header__badge">' . esc_html( $badge ) . '</span>';
		}
		$html .= '</h1>';
		if ( '' !== $description ) {
			$html .= '<p class="mvs-page-header__desc">' . esc_html( $description ) . '</p>';
		}
		$html .= '</div>';
		if ( '' !== $actions ) {
			$html .= '<div class="mvs-page-header__actions">' . $actions . '</div>';
		}
		$html .= '</div><hr class="wp-header-end">';

		return $html;
	}

	/**
	 * Page links under a MediaVerse admin list: `.tablenav-pages` with the item
	 * count and `.pagination-links`, the markup admin.css sizes. Every list screen
	 * (Free and Pro) prints its pager through here, so none prints bare
	 * paginate_links() links again.
	 *
	 * @since 2.8.0
	 *
	 * @param int    $total_items Rows matching the list, shown as "N items".
	 * @param int    $total_pages Number of pages.
	 * @param int    $current     Current 1-based page.
	 * @param string $base_url    URL the page arg is added to; '' means the current request.
	 * @param string $param       Query arg carrying the page number.
	 * @return string Escaped HTML, or '' when the list fits on one page.
	 */
	public static function render_admin_pager( int $total_items, int $total_pages, int $current, string $base_url = '', string $param = 'paged' ): string {
		if ( $total_pages < 2 ) {
			return '';
		}

		// paginate_links() keeps the pager short on a big list: first, last and
		// two either side of the current page, with ellipses.
		$links = (array) paginate_links(
			array(
				'base'      => '' === $base_url ? add_query_arg( $param, '%#%' ) : add_query_arg( $param, '%#%', $base_url ),
				'format'    => '',
				'current'   => min( max( 1, $current ), $total_pages ),
				'total'     => $total_pages,
				'type'      => 'array',
				'prev_text' => '<span aria-hidden="true">&lsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Previous page', 'wpmediaverse' ) . '</span>',
				'next_text' => '<span aria-hidden="true">&rsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Next page', 'wpmediaverse' ) . '</span>',
			)
		);

		$count = sprintf(
			/* translators: %s: number of items, formatted for the current locale. */
			_n( '%s item', '%s items', $total_items, 'wpmediaverse' ),
			number_format_i18n( $total_items )
		);

		return '<div class="tablenav-pages"><span class="displaying-num">' . esc_html( $count ) . '</span>'
			. '<span class="pagination-links">' . wp_kses(
				implode( "\n", $links ),
				array(
					'a'    => array(
						'href'  => true,
						'class' => true,
					),
					'span' => array(
						'class'        => true,
						'aria-current' => true,
						'aria-hidden'  => true,
					),
				)
			) . '</span></div>';
	}

	/**
	 * Timezone that browser-side dates and times display in (Time Standard: never the visitor's browser zone).
	 *
	 * The site timezone by default; a site can return a member's own zone through the filter.
	 *
	 * @since 2.7.0
	 *
	 * @return string IANA name, or a "+05:30" style offset on sites set to a UTC offset.
	 */
	public static function display_timezone(): string {
		// One filter, one answer for PHP and JS: mvs_display_timezone runs in Dates.
		return Dates::display_timezone( get_current_user_id() )->getName();
	}

	/**
	 * "N views" / "N downloads" with the plural form for the real count, for REST payloads JS prints as-is.
	 *
	 * @since 2.7.0
	 *
	 * @param string $kind  'views' or 'downloads'.
	 * @param int    $count Count.
	 * @return string
	 */
	public static function count_label( string $kind, int $count ): string {
		$label = 'downloads' === $kind
			/* translators: %s: number of downloads, formatted for the current locale. */
			? _n( '%s download', '%s downloads', $count, 'wpmediaverse' )
			/* translators: %s: number of views, formatted for the current locale. */
			: _n( '%s view', '%s views', $count, 'wpmediaverse' );
		return sprintf( $label, number_format_i18n( $count ) );
	}

	/**
	 * A stored time shown in the display timezone (Time Standard: one formatter for every PHP surface).
	 *
	 * The core date_i18n() and mysql2date() print a UTC value as if it were local time, so a media item uploaded at
	 * 10:30 UTC showed the previous day on a UTC+14 site while the JS-built cards showed the right one.
	 *
	 * @since 2.7.0
	 *
	 * @param int|string $when   Unix time, or a UTC MySQL datetime as stored in our tables.
	 * @param string     $format PHP date format; defaults to the site date format.
	 * @return string Empty for an empty or unreadable time.
	 */
	public static function date_label( $when, string $format = '' ): string {
		$when = trim( (string) $when );
		if ( '' === $when || str_starts_with( $when, '0000-00-00' ) ) {
			return '';
		}
		return Dates::date_label( is_numeric( $when ) ? (int) $when : $when, '', '' !== $format ? $format : null, get_current_user_id() );
	}

	/**
	 * Accessible names for the reaction buttons, keyed by reaction type.
	 *
	 * One list for the lightbox row and the media page's social bar (the page bound the raw slug before).
	 *
	 * @since 2.7.0
	 *
	 * @return array<string,string>
	 */
	public static function reaction_labels(): array {
		return array(
			'like'  => __( 'Like', 'wpmediaverse' ),
			'love'  => __( 'Love', 'wpmediaverse' ),
			'haha'  => __( 'Haha', 'wpmediaverse' ),
			'wow'   => __( 'Wow', 'wpmediaverse' ),
			'sad'   => __( 'Sad', 'wpmediaverse' ),
			'angry' => __( 'Angry', 'wpmediaverse' ),
		);
	}

	/**
	 * Seed PHP-translated strings for the mvs/media-social Interactivity store.
	 *
	 * The store (src/blocks/media-social/view.js) is a script MODULE, so
	 * window.wp.i18n.__() is English-locked there (wp_set_script_translations()
	 * can't reach a module). We inject the translated strings into interactivity
	 * state; the store reads state.i18n.<key> with an English fallback. Called
	 * before the first data-wp-interactive="mvs/media-social" root element in
	 * media-single.php and album.php so the state is seeded during render.
	 *
	 * @return void
	 */
	public static function media_social_i18n_state(): void {
		wp_interactivity_state(
			'mvs/media-social',
			array(
				'emojiBase'      => self::emoji_base_url(),
				'reactionLabels' => self::reaction_labels(),
				'timeZone'       => self::display_timezone(),
				'i18n'           => array(
					// Album page Edit Album: the same privacy prompts as My Media > Albums.
					'privacyLevels'        => self::privacy_levels(),
					'privacyLabels'        => self::privacy_labels(),
					/* translators: 1: number of photos, 2: album privacy, e.g. "Only me". */
					'albumNarrowsOne'      => _n( 'Changing this album to "%2$s" makes its %1$d item show as "%2$s" while it is in it.', 'Changing this album to "%2$s" makes its %1$d items show as "%2$s" while they are in it.', 1, 'wpmediaverse' ),
					/* translators: 1: number of photos, 2: album privacy, e.g. "Only me". */
					'albumNarrows'         => _n( 'Changing this album to "%2$s" makes its %1$d item show as "%2$s" while it is in it.', 'Changing this album to "%2$s" makes its %1$d items show as "%2$s" while they are in it.', 2, 'wpmediaverse' ),
					'changeAlbumPrivacy'   => __( 'Change album privacy', 'wpmediaverse' ),
					/* translators: 1: number of photos, 2: privacy level. */
					'albumWidensOne'       => _n( '%1$d item is set to be more private than "%2$s". While it is in this album, it will show as "%2$s".', '%1$d items are set to be more private than "%2$s". While they are in this album, they will show as "%2$s".', 1, 'wpmediaverse' ),
					/* translators: 1: number of photos, 2: privacy level. */
					'albumWidens'          => _n( '%1$d item is set to be more private than "%2$s". While it is in this album, it will show as "%2$s".', '%1$d items are set to be more private than "%2$s". While they are in this album, they will show as "%2$s".', 2, 'wpmediaverse' ),
					/* translators: %s: album privacy, e.g. "Public". */
					'showThemAs'           => __( 'Show them as "%s"', 'wpmediaverse' ),
					/* translators: %s: number of views, formatted for the current locale. */
					'viewOne'              => _n( '%s view', '%s views', 1, 'wpmediaverse' ),
					/* translators: %s: number of views, formatted for the current locale. */
					'viewMany'             => _n( '%s view', '%s views', 2, 'wpmediaverse' ),
					// Reactions.
					'loginToReact'         => __( 'Please log in to react.', 'wpmediaverse' ),
					'reactionSaveFailed'   => __( 'Could not save reaction.', 'wpmediaverse' ),
					'networkError'         => __( 'Network error.', 'wpmediaverse' ),
					// Favorites.
					'loginToFavorite'      => __( 'Please log in to save.', 'wpmediaverse' ),
					'favoriteUpdateFailed' => __( 'Could not save. Please try again.', 'wpmediaverse' ),
					// The favourite button's accessible name, which has to change
					// with the state. Only its CSS class moved before, so a screen
					// reader heard "Add to favorites" whether or not the item was
					// already a favourite.
					'addToFavorites'       => __( 'Save', 'wpmediaverse' ),
					'removeFromFavorites'  => __( 'Remove from saved', 'wpmediaverse' ),
					// Comments.
					'loginToComment'       => __( 'Please log in to comment.', 'wpmediaverse' ),
					'commentPostFailed'    => __( 'Could not post comment.', 'wpmediaverse' ),
					'commentUpdated'       => __( 'Comment updated.', 'wpmediaverse' ),
					'editFailed'           => __( 'Edit failed.', 'wpmediaverse' ),
					'commentDeleted'       => __( 'Comment deleted.', 'wpmediaverse' ),
					// Share.
					'shareCopied'          => __( '✓ Copied!', 'wpmediaverse' ),
					'linkCopiedClipboard'  => __( 'Link copied to clipboard!', 'wpmediaverse' ),
					// Plain text — the share button's <i data-lucide="share-2"> supplies
					// the icon, so an emoji here re-created the double-icon two seconds
					// after every share.
					'shareResetLabel'      => __( 'Share', 'wpmediaverse' ),
					'copyLinkFailed'       => __( 'Could not copy link. Please copy the URL manually.', 'wpmediaverse' ),
					// Follow.
					'followFailed'         => __( 'Follow action failed.', 'wpmediaverse' ),
					// Owner edit.
					'savedRedirecting'     => __( 'Saved! Redirecting to the new URL…', 'wpmediaverse' ),
					'albumSaved'           => __( 'Album saved!', 'wpmediaverse' ),
					'saved'                => __( 'Saved!', 'wpmediaverse' ),
					'saveFailed'           => __( 'Save failed.', 'wpmediaverse' ),
					'fileReplaced'         => __( 'File replaced!', 'wpmediaverse' ),
					'replaceFailed'        => __( 'Replace failed.', 'wpmediaverse' ),
					// Owner delete.
					'deleteAlbumConfirm'   => __( 'Delete this album? Media items will not be deleted.', 'wpmediaverse' ),
					'deleteMediaConfirm'   => __( 'Delete this post and every photo or file in it? This cannot be undone.', 'wpmediaverse' ),
					'deleteAction'         => __( 'Delete', 'wpmediaverse' ),
					// Report.
					'loginToReport'        => __( 'Please log in to report content.', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * Seed PHP-translated strings for the mvs/media-player Interactivity
	 * store's resume-playback chip.
	 *
	 * The store (src/blocks/media-player/view.js) is a script MODULE, so
	 * window.wp.i18n.__() is English-locked there. We inject the translated
	 * prefix into interactivity state; the store reads state.i18n.<key> with
	 * an English fallback and appends the formatted timestamp itself. Called
	 * before the first data-wp-interactive="mvs/media-player" root element in
	 * media-single.php and the media-player block's render.php so the state
	 * is seeded during render. Mirrors media_social_i18n_state().
	 *
	 * @return void
	 */
	public static function media_player_i18n_state(): void {
		wp_interactivity_state(
			'mvs/media-player',
			array(
				'i18n' => array(
					'resumedAtPrefix' => __( 'Resumed at', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * Should this request render the block-theme document shell?
	 *
	 * @return bool
	 */
	private static function use_block_shell(): bool {
		return function_exists( 'wp_is_block_theme' )
			&& wp_is_block_theme()
			&& function_exists( 'block_header_area' )
			&& function_exists( 'block_footer_area' );
	}

	/**
	 * Open a plugin-owned page: document shell + the site header.
	 *
	 * `get_header()` predates block themes. Under one — which is every default
	 * theme since Twenty Twenty-Two — there is no `header.php`, so the call
	 * emits "Theme without header.php is deprecated" on EVERY plugin page load
	 * and renders no site chrome whatsoever: measured on Twenty Twenty-Five,
	 * our pages had no site header, no navigation and no site title. That is a
	 * large part of why a single media page reads as "a random attachment page"
	 * rather than part of the community.
	 *
	 * Swapping the call for `block_header_area()` alone does NOT work, and the
	 * failure is silent: those functions render only the header *template
	 * part*, never the `<!DOCTYPE>`/`<html>`/`<head>` shell or `wp_head()`,
	 * which `get_header()` supplies via theme-compat. Doing that produced a
	 * page with the right navigation and zero stylesheets. So on block themes
	 * we emit the shell ourselves and then the header part, wrapped in
	 * `.wp-site-blocks` so the theme's own layout and spacing rules apply.
	 *
	 * Classic themes are untouched — they keep `get_header()` exactly as before.
	 *
	 * @since 2.3.0
	 *
	 * @param string|null $name Optional specialised header name (classic themes only).
	 */
	public static function site_header( ?string $name = null ): void {
		if ( ! self::use_block_shell() ) {
			get_header( $name );
			return;
		}
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>" />
		<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
		<?php wp_body_open(); ?>
<div class="wp-site-blocks">
		<?php
		block_header_area();
	}

	/**
	 * Close a plugin-owned page: site footer + document shell.
	 *
	 * Block-theme counterpart of {@see self::site_header()}. Must be called
	 * exactly once for each site_header() call or the document is left unclosed.
	 *
	 * @since 2.3.0
	 *
	 * @param string|null $name Optional specialised footer name (classic themes only).
	 */
	public static function site_footer( ?string $name = null ): void {
		if ( ! self::use_block_shell() ) {
			get_footer( $name );
			return;
		}
		block_footer_area();
		?>
</div>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
	}
}
