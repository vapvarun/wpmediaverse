<?php
/**
 * Finds a PHP tag in a file a member uploads.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Looks for a PHP opening tag in an uploaded file.
 *
 * This is defense in depth, not a boundary. A stored file gets a random name and a sniffed extension under a
 * deny-all rule, so a tag inside a .jpg is inert. The check exists so that nothing obviously hostile is stored, and
 * its cost is a member's real photo refused, so it is built to be wrong in the safe direction:
 *
 *  - "<?php" (case-insensitive) is looked for in the whole file, whatever the type, but only when whitespace or the
 *    end of the file follows it, because that is the only way PHP opens a tag. Those six bytes occur in compressed
 *    data by chance about once per 10^8 photos; the bare five bytes
 *    occurred in 2 of 4,119 real photos, which is why the next character is part of the test.
 *  - "<?=" is three bytes and occurs by chance about once per 16 MB of compressed data. It is looked for ONLY in
 *    small, structured metadata: JPEG comment and the first 4 KB of each APPn segment, PNG chunks other than the
 *    pixel data, GIF comment and application extensions, WebP metadata chunks. It is NOT looked for in pixel data,
 *    in anything after the end of the image (an appended second photo, a camera preview, a motion-photo video
 *    all live there), or in large segments such as an EXIF thumbnail.
 *
 * What this means plainly: a "<?=" payload hidden in pixel data, in a trailer, behind junk bytes, past the segment
 * and chunk limits, or in a type with no parser is not found. Memory and time are bounded for any input.
 *
 * @since 2.7.1
 */
final class ImageGuard {

	/**
	 * Bytes read at a time.
	 */
	private const CHUNK = 1048576;

	/**
	 * Most segments, chunks or blocks walked in one file; past it the structure test stops.
	 */
	private const MAX_STEPS = 100000;

	/**
	 * Most segments a JPEG may have before its image ends (cameras write well under 100).
	 *
	 * Every length-carrying segment counts, the ten or so every JPEG needs (DQT, SOF, DHT, SOS) included,
	 * because each one is a step the EXIF reader walks: counting only APPn would let a file pad with
	 * thousands of tables instead. The cap sits 20x above a camera file, so the few required ones never matter.
	 */
	private const MAX_JPEG_SEGMENTS = 2000;

	/**
	 * Most metadata ranges kept for the "<?=" test.
	 */
	private const MAX_REGIONS = 512;

	/**
	 * Largest part of one metadata range that is searched.
	 */
	private const REGION_BYTES = 65536;

	/**
	 * Part of an APPn or WebP metadata range that is searched: tags sit up front, thumbnails and previews after.
	 */
	private const APP_BYTES = 4096;

	/**
	 * Does this file carry a PHP opening tag?
	 *
	 * @param string $path Uploaded file.
	 * @param string $mime Sniffed MIME type.
	 * @return bool
	 */
	public static function carries_php_tag( string $path, string $mime ): bool {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! $handle ) {
			return false;
		}

		$size = (int) filesize( $path );
		try {
			if ( self::find( $handle, 0, $size, array( '<?php' ), true ) ) {
				return true;
			}
			foreach ( self::regions( $handle, $size, $mime ) as $region ) {
				if ( self::find( $handle, $region[0], $region[1], array( '<?=' ), false ) ) {
					return true;
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		return false;
	}

	/**
	 * Is one of the needles inside the byte range?
	 *
	 * @param resource $handle  Open file.
	 * @param int      $start   First byte.
	 * @param int      $length  Bytes to read (up to the end of the file when larger).
	 * @param string[] $needles Strings to look for.
	 * @param bool     $nocase  Ignore case.
	 * @return bool
	 */
	private static function find( $handle, int $start, int $length, array $needles, bool $nocase ): bool {
		if ( $length <= 0 || 0 !== fseek( $handle, max( 0, $start ) ) ) {
			return false;
		}
		$carry     = '';
		$remaining = $length;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			$chunk = fread( $handle, min( self::CHUNK, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$remaining -= strlen( $chunk );
			$hay        = $carry . $chunk;
			$last       = $remaining <= 0 || feof( $handle );
			foreach ( $needles as $needle ) {
				if ( self::contains( $hay, $needle, $nocase, $last ) ) {
					return true;
				}
			}
			$carry = substr( $hay, -6 );
		}
		return false;
	}

	/**
	 * Is the needle in the text? The opening tag counts only as PHP reads it: "<?php" followed by whitespace, or by the
	 * end of the data (when this is the last piece).
	 *
	 * @param string $hay    Text.
	 * @param string $needle What to look for.
	 * @param bool   $nocase Ignore case.
	 * @param bool   $last   Whether $hay ends the data being searched.
	 * @return bool
	 */
	private static function contains( string $hay, string $needle, bool $nocase, bool $last ): bool {
		if ( '<?php' === $needle ) {
			return 1 === preg_match( $last ? '/<\?php(?:[ \t\r\n]|\z)/i' : '/<\?php[ \t\r\n]/i', $hay );
		}
		return false !== ( $nocase ? stripos( $hay, $needle ) : strpos( $hay, $needle ) );
	}

	/**
	 * Does a JPEG have an absurd number of segments before its image ends?
	 *
	 * A camera file has well under a hundred. A file with hundreds of thousands of tiny segments is a way to make the
	 * EXIF reader burn minutes and gigabytes (600,000 segments took 71 s and 133 MB, 1.5 million ended in an
	 * exhausted-memory error), so it is refused before anything reads its metadata.
	 *
	 * @param string $path Image file.
	 * @param string $mime Sniffed MIME type.
	 * @return bool
	 */
	public static function has_too_many_segments( string $path, string $mime ): bool {
		if ( 'image/jpeg' !== $mime ) {
			return false;
		}
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! $handle ) {
			return false;
		}
		try {
			$size = (int) filesize( $path );
			if ( "\xFF\xD8" !== self::bytes( $handle, 0, 2 ) ) {
				return false;
			}
			$pos      = 2;
			$segments = 0;
			while ( $pos + 2 <= $size && $segments <= self::MAX_JPEG_SEGMENTS ) {
				$head = self::bytes( $handle, $pos, 2 );
				if ( 2 !== strlen( $head ) || "\xFF" !== $head[0] ) {
					return false;
				}
				$marker = ord( $head[1] );
				if ( 0xFF === $marker ) {
					++$pos;
					continue;
				}
				if ( 0xD9 === $marker ) {
					return false;
				}
				if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
					$pos += 2;
					continue;
				}
				$len_raw = self::bytes( $handle, $pos + 2, 2 );
				if ( 2 !== strlen( $len_raw ) ) {
					return false;
				}
				$len = ( ord( $len_raw[0] ) << 8 ) | ord( $len_raw[1] );
				if ( $len < 2 ) {
					return false;
				}
				++$segments;
				$pos += 2 + $len;
				if ( 0xDA === $marker ) {
					$pos = self::jpeg_after_scan( $handle, $pos, $size );
					if ( $pos < 0 ) {
						return false;
					}
				}
			}
			return $segments > self::MAX_JPEG_SEGMENTS;
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * The small metadata ranges of a file where a short tag is looked for. Never more than MAX_REGIONS of them.
	 *
	 * @param resource $handle Open file.
	 * @param int      $size   File size.
	 * @param string   $mime   MIME type.
	 * @return array<int, array{0:int,1:int}> [start, length] pairs.
	 */
	private static function regions( $handle, int $size, string $mime ): array {
		switch ( $mime ) {
			case 'image/jpeg':
				return self::jpeg_regions( $handle, $size );
			case 'image/png':
				return self::png_regions( $handle, $size );
			case 'image/gif':
				return self::gif_regions( $handle, $size );
			case 'image/webp':
				return self::webp_regions( $handle, $size );
		}
		return array();
	}

	/**
	 * Read bytes at a position.
	 *
	 * @param resource $handle Open file.
	 * @param int      $pos    Offset.
	 * @param int      $len    Length.
	 * @return string Empty when the read fails.
	 */
	private static function bytes( $handle, int $pos, int $len ): string {
		if ( $len <= 0 || 0 !== fseek( $handle, $pos ) ) {
			return '';
		}
		$data = fread( $handle, $len ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return is_string( $data ) ? $data : '';
	}

	/**
	 * JPEG: comment segments, and the first part of each APPn segment (EXIF, XMP, vendor data).
	 *
	 * @param resource $handle Open file.
	 * @param int      $size   File size.
	 * @return array<int, array{0:int,1:int}>
	 */
	private static function jpeg_regions( $handle, int $size ): array {
		if ( "\xFF\xD8" !== self::bytes( $handle, 0, 2 ) ) {
			return array();
		}
		$regions = array();
		$pos     = 2;
		for ( $step = 0; $step < self::MAX_STEPS && $pos + 2 <= $size && count( $regions ) < self::MAX_REGIONS; $step++ ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $regions grows inside the loop.
			$head = self::bytes( $handle, $pos, 2 );
			if ( 2 !== strlen( $head ) || "\xFF" !== $head[0] ) {
				return $regions;
			}
			$marker = ord( $head[1] );
			if ( 0xFF === $marker ) {
				++$pos; // Fill byte.
				continue;
			}
			if ( 0xD9 === $marker ) {
				return $regions; // The image ends here; what follows is not searched for a short tag.
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$pos += 2;
				continue;
			}
			$len_raw = self::bytes( $handle, $pos + 2, 2 );
			if ( 2 !== strlen( $len_raw ) ) {
				return $regions;
			}
			$len = ( ord( $len_raw[0] ) << 8 ) | ord( $len_raw[1] );
			if ( $len < 2 ) {
				return $regions;
			}
			if ( 0xFE === $marker ) {
				$regions[] = array( $pos + 4, min( $len - 2, self::REGION_BYTES ) );
			} elseif ( $marker >= 0xE0 && $marker <= 0xEF ) {
				$regions[] = array( $pos + 4, min( $len - 2, self::APP_BYTES ) );
			}
			$pos += 2 + $len;
			if ( 0xDA === $marker ) {
				$pos = self::jpeg_after_scan( $handle, $pos, $size );
				if ( $pos < 0 ) {
					return $regions;
				}
			}
		}
		return $regions;
	}

	/**
	 * Offset of the first marker after compressed scan data (0xFF then not 0x00, 0xD0 to 0xD7 or 0xFF).
	 *
	 * @param resource $handle Open file.
	 * @param int      $pos    Where the scan data starts.
	 * @param int      $size   File size.
	 * @return int Offset, or -1 when no marker follows.
	 */
	private static function jpeg_after_scan( $handle, int $pos, int $size ): int {
		$offset = $pos;
		while ( $offset < $size ) {
			$chunk = self::bytes( $handle, $offset, self::CHUNK );
			if ( strlen( $chunk ) < 2 ) {
				return -1;
			}
			if ( preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/s', $chunk, $m, PREG_OFFSET_CAPTURE ) ) {
				return $offset + $m[0][1];
			}
			$offset += strlen( $chunk ) - 1; // One byte back, so a marker split across two reads is seen.
		}
		return -1;
	}

	/**
	 * PNG: chunks other than the pixel data (text, EXIF, profile), the first part of each.
	 *
	 * @param resource $handle Open file.
	 * @param int      $size   File size.
	 * @return array<int, array{0:int,1:int}>
	 */
	private static function png_regions( $handle, int $size ): array {
		if ( "\x89PNG\r\n\x1A\n" !== self::bytes( $handle, 0, 8 ) ) {
			return array();
		}
		$regions = array();
		$pos     = 8;
		for ( $step = 0; $step < self::MAX_STEPS && $pos + 12 <= $size && count( $regions ) < self::MAX_REGIONS; $step++ ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $regions grows inside the loop.
			$head = self::bytes( $handle, $pos, 8 );
			if ( 8 !== strlen( $head ) ) {
				return $regions;
			}
			$len  = ( ord( $head[0] ) << 24 ) | ( ord( $head[1] ) << 16 ) | ( ord( $head[2] ) << 8 ) | ord( $head[3] );
			$type = substr( $head, 4, 4 );
			if ( 'IDAT' !== $type && 'IEND' !== $type ) {
				$regions[] = array( $pos + 8, min( $len, self::REGION_BYTES ) );
			}
			if ( 'IEND' === $type ) {
				return $regions;
			}
			$pos += 12 + $len;
		}
		return $regions;
	}

	/**
	 * GIF: comment and application extension blocks. Pixel data and the bytes after the trailer are not searched.
	 *
	 * Sub-blocks are walked one at a time and only their first and last offsets are kept, so memory does not grow
	 * with the number of sub-blocks (a file of one-byte sub-blocks costs the same as any other).
	 *
	 * @param resource $handle Open file.
	 * @param int      $size   File size.
	 * @return array<int, array{0:int,1:int}>
	 */
	private static function gif_regions( $handle, int $size ): array {
		$head = self::bytes( $handle, 0, 13 );
		if ( 13 !== strlen( $head ) || 0 !== strpos( $head, 'GIF8' ) ) {
			return array();
		}
		$flags   = ord( $head[10] );
		$pos     = 13 + ( ( $flags & 0x80 ) ? 3 * ( 1 << ( ( $flags & 7 ) + 1 ) ) : 0 );
		$regions = array();
		$steps   = 0;
		while ( $pos < $size && $steps < self::MAX_STEPS && count( $regions ) < self::MAX_REGIONS ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $regions grows inside the loop.
			$b = ord( self::bytes( $handle, $pos, 1 ) ?: "\0" );
			if ( 0x3B === $b ) {
				return $regions;
			}
			if ( 0x21 === $b ) {
				$label = ord( self::bytes( $handle, $pos + 1, 1 ) ?: "\0" );
				$start = $pos + 2;
				$pos   = self::gif_skip_sub_blocks( $handle, $start, $size, $steps );
				if ( $pos < 0 ) {
					return $regions;
				}
				if ( 0xFE === $label || 0xFF === $label ) {
					$regions[] = array( $start, min( $pos - $start, self::REGION_BYTES ) );
				}
			} elseif ( 0x2C === $b ) {
				$desc = self::bytes( $handle, $pos, 10 );
				if ( 10 !== strlen( $desc ) ) {
					return $regions;
				}
				$lf  = ord( $desc[9] );
				$pos = $pos + 10 + ( ( $lf & 0x80 ) ? 3 * ( 1 << ( ( $lf & 7 ) + 1 ) ) : 0 ) + 1; // Local table, LZW size byte.
				$pos = self::gif_skip_sub_blocks( $handle, $pos, $size, $steps );
				if ( $pos < 0 ) {
					return $regions;
				}
			} else {
				return $regions;
			}
		}
		return $regions;
	}

	/**
	 * Skip GIF data sub-blocks without keeping any of them.
	 *
	 * @param resource $handle Open file.
	 * @param int      $pos    First sub-block.
	 * @param int      $size   File size.
	 * @param int      $steps  Steps used so far (shared budget, updated).
	 * @return int Offset after the block terminator, or -1 when the walk should stop.
	 */
	private static function gif_skip_sub_blocks( $handle, int $pos, int $size, int &$steps ): int {
		while ( $pos < $size ) {
			if ( ++$steps > self::MAX_STEPS ) {
				return -1;
			}
			$n = ord( self::bytes( $handle, $pos, 1 ) ?: "\0" );
			if ( 0 === $n ) {
				return $pos + 1;
			}
			$pos += 1 + $n;
		}
		return -1;
	}

	/**
	 * WebP: metadata chunks (EXIF, XMP and anything unknown), the first part of each. Image data and what follows the
	 * declared end are not searched.
	 *
	 * @param resource $handle Open file.
	 * @param int      $size   File size.
	 * @return array<int, array{0:int,1:int}>
	 */
	private static function webp_regions( $handle, int $size ): array {
		$head = self::bytes( $handle, 0, 12 );
		if ( 12 !== strlen( $head ) || 'RIFF' !== substr( $head, 0, 4 ) || 'WEBP' !== substr( $head, 8, 4 ) ) {
			return array();
		}
		$declared = unpack( 'V', substr( $head, 4, 4 ) );
		$end      = min( $size, 8 + (int) $declared[1] );
		$regions  = array();
		$pos      = 12;
		for ( $step = 0; $step < self::MAX_STEPS && $pos + 8 <= $end && count( $regions ) < self::MAX_REGIONS; $step++ ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- $regions grows inside the loop.
			$ch = self::bytes( $handle, $pos, 8 );
			if ( 8 !== strlen( $ch ) ) {
				break;
			}
			$len = (int) unpack( 'V', substr( $ch, 4, 4 ) )[1];
			if ( ! in_array( substr( $ch, 0, 4 ), array( 'VP8 ', 'VP8L', 'ALPH', 'ANMF', 'VP8X' ), true ) ) {
				$regions[] = array( $pos + 8, min( $len, self::APP_BYTES ) );
			}
			$pos += 8 + $len + ( $len & 1 );
		}
		return $regions;
	}
}
