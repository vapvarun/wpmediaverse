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
 * removed whole.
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
			$clean = self::strip_png( $bytes );
		} elseif ( 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			$clean = self::strip_webp( $bytes );
		} else {
			return null;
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
	 * @return string|null The cleaned bytes, or null when nothing needed removing or the file did not parse.
	 */
	private static function strip_png( string $bytes ): ?string {
		$out     = self::PNG_SIGNATURE;
		$pos     = 8;
		$len     = strlen( $bytes );
		$removed = false;

		while ( $pos + 12 <= $len ) {
			$size = unpack( 'N', substr( $bytes, $pos, 4 ) )[1];
			$type = substr( $bytes, $pos + 4, 4 );
			if ( $pos + 12 + $size > $len ) {
				return null;
			}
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
				break;
			}
		}

		return $removed ? $out : null;
	}

	/**
	 * WebP: drop EXIF with GPS and XMP naming GPS, then clear their VP8X flags and fix the RIFF size.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null The cleaned bytes, or null when nothing needed removing or the file did not parse.
	 */
	private static function strip_webp( string $bytes ): ?string {
		$body    = '';
		$pos     = 12;
		$len     = strlen( $bytes );
		$removed = array();

		while ( $pos + 8 <= $len ) {
			$fourcc = substr( $bytes, $pos, 4 );
			$size   = unpack( 'V', substr( $bytes, $pos + 4, 4 ) )[1];
			$span   = 8 + $size + ( $size % 2 );
			if ( $pos + 8 + $size > $len ) {
				return null;
			}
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
}
