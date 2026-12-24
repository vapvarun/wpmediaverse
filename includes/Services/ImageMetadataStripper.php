<?php
/**
 * Location metadata removal for PNG and WebP, without decoding the image.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Drops the metadata chunks of a PNG or WebP that can carry GPS.
 *
 * PHP's exif_read_data() reads JPEG and TIFF only, so it reports "no GPS" for these
 * containers even when their EXIF or XMP chunk holds coordinates. This walks the
 * container itself and copies every other chunk byte for byte, so pixels, colour
 * profile and animation are untouched. It fails closed: an EXIF chunk with a GPS
 * pointer, an XMP chunk naming GPS, and any XMP it cannot read (compressed) are
 * removed whole, and a file whose chunks do not parse is re-encoded, which keeps
 * the pixels and no metadata.
 */
final class ImageMetadataStripper {

	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	/**
	 * Remove location metadata from a PNG or WebP file in place.
	 *
	 * @param string $file_path Absolute path.
	 * @return bool|null Null when the file is neither PNG nor WebP (the caller handles it);
	 *                   true when a chunk was removed and the file rewritten; false otherwise.
	 */
	public static function strip_location( string $file_path ): ?bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$bytes = @file_get_contents( $file_path );
		if ( ! is_string( $bytes ) ) {
			return null;
		}

		if ( 0 === strpos( $bytes, self::PNG_SIGNATURE ) ) {
			$format = 'png';
			$clean  = self::strip_png( $bytes );
		} elseif ( 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			$format = 'webp';
			$clean  = self::strip_webp( $bytes );
		} else {
			return null;
		}

		if ( false === $clean ) {
			return self::reencode( $file_path, $bytes, $format );
		}
		if ( null === $clean ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		return false !== @file_put_contents( $file_path, $clean );
	}

	/**
	 * Whether an EXIF block holds a GPS IFD pointer (tag 0x8825), in either byte order.
	 *
	 * A match anywhere counts: removing a chunk that only looked like it is the safe error.
	 *
	 * @param string $exif EXIF/TIFF bytes.
	 * @return bool
	 */
	private static function exif_has_gps( string $exif ): bool {
		return false !== strpos( $exif, "\x25\x88" ) || false !== strpos( $exif, "\x88\x25" );
	}

	/**
	 * Whether an XMP chunk must go: it names GPS, or it is compressed and cannot be read.
	 *
	 * @param string $xmp        Chunk data.
	 * @param bool   $compressed Whether the text is compressed.
	 * @return bool
	 */
	private static function xmp_must_go( string $xmp, bool $compressed ): bool {
		return $compressed || false !== stripos( $xmp, 'GPS' );
	}

	/**
	 * PNG: drop eXIf with GPS and XMP text chunks that may hold it.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null|false The cleaned bytes, null when nothing needed removing, false when the chunks do not parse.
	 */
	private static function strip_png( string $bytes ) {
		$out     = self::PNG_SIGNATURE;
		$pos     = 8;
		$len     = strlen( $bytes );
		$removed = false;
		$image   = false;
		$ended   = false;

		while ( $pos + 12 <= $len ) {
			$size = unpack( 'N', substr( $bytes, $pos, 4 ) )[1];
			$type = substr( $bytes, $pos + 4, 4 );
			if ( $pos + 12 + $size > $len ) {
				break;
			}
			$image = $image || 'IDAT' === $type;
			$data  = substr( $bytes, $pos + 8, $size );
			$chunk = substr( $bytes, $pos, 12 + $size );
			$pos  += 12 + $size;

			$drop = ( 'eXIf' === $type && self::exif_has_gps( $data ) );
			if ( ! $drop && in_array( $type, array( 'iTXt', 'zTXt', 'tEXt' ), true ) && 0 === strpos( $data, "XML:com.adobe.xmp\x00" ) ) {
				// iTXt: keyword NUL, compression flag; zTXt is always compressed.
				$compressed = 'zTXt' === $type || ( 'iTXt' === $type && "\x00" !== substr( $data, 18, 1 ) );
				$drop       = self::xmp_must_go( $data, $compressed );
			}

			if ( $drop ) {
				$removed = true;
				continue;
			}
			$out .= $chunk;
			if ( 'IEND' === $type ) {
				// Bytes after IEND are ignored by viewers but can still carry metadata.
				$removed = $removed || $pos < $len;
				$ended   = true;
				break;
			}
		}

		if ( ! $ended ) {
			// Broken or cut short after the image data: keep what parsed, drop the rest, close the file.
			if ( ! $image ) {
				return false;
			}
			return $out . pack( 'N', 0 ) . 'IEND' . pack( 'N', crc32( 'IEND' ) );
		}

		return $removed ? $out : null;
	}

	/**
	 * WebP: drop EXIF with GPS and XMP naming GPS, then clear their VP8X flags and fix the RIFF size.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null|false The cleaned bytes, null when nothing needed removing, false when the chunks do not parse.
	 */
	private static function strip_webp( string $bytes ) {
		$body    = '';
		$pos     = 12;
		$len     = strlen( $bytes );
		$removed = array();
		$image   = false;

		while ( $pos + 8 <= $len ) {
			$fourcc = substr( $bytes, $pos, 4 );
			$size   = unpack( 'V', substr( $bytes, $pos + 4, 4 ) )[1];
			$span   = 8 + $size + ( $size % 2 );
			if ( $pos + 8 + $size > $len ) {
				// Broken after the image data: keep what parsed; the rest is dropped.
				if ( ! $image ) {
					return false;
				}
				$removed['tail'] = true;
				break;
			}
			$image = $image || in_array( $fourcc, array( 'VP8 ', 'VP8L', 'ANMF' ), true );
			$data  = substr( $bytes, $pos + 8, $size );
			$chunk = substr( $bytes, $pos, $span );
			$pos  += $span;

			if ( ( 'EXIF' === $fourcc && self::exif_has_gps( $data ) ) || ( 'XMP ' === $fourcc && self::xmp_must_go( $data, false ) ) ) {
				$removed[ $fourcc ] = true;
				continue;
			}
			$body .= $chunk;
		}

		if ( ! $removed ) {
			return null;
		}

		// VP8X flags byte: 0x08 = EXIF present, 0x04 = XMP present.
		if ( 'VP8X' === substr( $body, 0, 4 ) && strlen( $body ) > 8 ) {
			$flags = ord( $body[8] );
			if ( isset( $removed['EXIF'] ) ) {
				$flags &= ~0x08;
			}
			if ( isset( $removed['XMP '] ) ) {
				$flags &= ~0x04;
			}
			$body[8] = chr( $flags );
		}

		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}

	/**
	 * Rewrite a file whose chunks do not parse from its decoded pixels, which carries no metadata.
	 *
	 * GD first, then Imagick for what GD cannot read. A file neither can decode is emptied:
	 * no viewer shows it either, and the upload is then refused as an unreadable image
	 * instead of being stored with its location.
	 *
	 * @param string $file_path Absolute path.
	 * @param string $bytes     File bytes.
	 * @param string $format    'png' or 'webp'.
	 * @return bool True once the file holds no metadata.
	 */
	private static function reencode( string $file_path, string $bytes, string $format ): bool {
		if ( function_exists( 'imagecreatefromstring' ) ) {
			$img = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $img ) {
				imagesavealpha( $img, true );
				$done = 'png' === $format ? imagepng( $img, $file_path ) : ( function_exists( 'imagewebp' ) && imagewebp( $img, $file_path, 90 ) );
				if ( $done ) {
					return true;
				}
			}
		}

		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new \Imagick();
				$im->readImageBlob( $bytes );
				$im->stripImage();
				$im->setImageFormat( $format );
				if ( $im->writeImage( $file_path ) ) {
					return true;
				}
			} catch ( \Exception $e ) {
				unset( $e ); // Neither decoder reads it: fall through to emptying the file.
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		@file_put_contents( $file_path, '' );
		return true;
	}

	/**
	 * The refusal for an image no decoder can read, or null.
	 *
	 * Asked for every image upload, replace and avatar before anything is stored: a file the
	 * strip had to empty, and one whose pixels WordPress's image editor cannot decode, would
	 * otherwise be stored as a broken tile with no sizes. A site with no image editor at all,
	 * or a type none handles, is not refused here.
	 *
	 * @param string $file_path Absolute path.
	 * @param string $mime      The file's type. A temp file is often named .tmp, and WordPress otherwise
	 *                          guesses the type from the name and calls a good photo unreadable.
	 * @return \WP_Error|null
	 */
	public static function refusal( string $file_path, string $mime ): ?\WP_Error {
		clearstatcache( true, $file_path );
		$editor = 0 === (int) @filesize( $file_path ) ? null : wp_get_image_editor( $file_path, array( 'mime_type' => $mime ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( null !== $editor && ( ! is_wp_error( $editor ) || 'invalid_image' !== $editor->get_error_code() ) ) {
			return null;
		}
		return new \WP_Error( 'mvs_unreadable_image', __( 'This image could not be read. Save it again from a photo app and upload the copy.', 'wpmediaverse' ), array( 'status' => 400 ) );
	}
}
