<?php
/**
 * Finds a PHP tag hidden in an image file.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Looks for a PHP opening tag where a payload can hide in a JPEG, PNG, GIF or WebP.
 *
 * "<?php" is five bytes and appears in compressed pixel data about never, so it is looked for in the whole file.
 * "<?=" is three bytes: in compressed pixels it appears by chance about once per 16 MB, so a plain search refuses
 * real photos. It is looked for only in the parts of a file that are not pixels: metadata segments, text and
 * extension chunks, and any bytes after the image ends. A file whose structure cannot be read gets the "<?php"
 * test only; it is not refused for a tag nobody can show is there.
 *
 * @since 2.7.1
 */
final class ImageGuard {

	/**
	 * Bytes read at a time.
	 */
	private const CHUNK = 1048576;

	/**
	 * Does this image carry a PHP opening tag?
	 *
	 * @param string $path Image file.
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
			foreach ( $needles as $needle ) {
				if ( false !== ( $nocase ? stripos( $hay, $needle ) : strpos( $hay, $needle ) ) ) {
					return true;
				}
			}
			$carry = substr( $hay, -4 );
		}
		return false;
	}

	/**
	 * The byte ranges of a file that are not pixel data.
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
	 * JPEG: every segment except the compressed scan, and everything after the end-of-image marker.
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
		for ( $guard = 0; $guard < 100000 && $pos + 2 <= $size; $guard++ ) {
			$head = self::bytes( $handle, $pos, 2 );
			if ( 2 !== strlen( $head ) || "\xFF" !== $head[0] ) {
				return $regions; // Not a structure we can read past here: scan what was found, test no further.
			}
			$marker = ord( $head[1] );
			if ( 0xFF === $marker ) {
				++$pos; // Fill byte.
				continue;
			}
			if ( 0xD9 === $marker ) {
				$regions[] = array( $pos + 2, $size - $pos - 2 ); // Everything after the image.
				return $regions;
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$pos += 2; // Standalone markers carry no length.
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
			$regions[] = array( $pos + 4, $len - 2 );
			$pos      += 2 + $len;
			if ( 0xDA === $marker ) {
				$pos = self::jpeg_after_scan( $handle, $pos, $size );
				if ( $pos < 0 ) {
					return $regions; // The scan ran to the end of the file; nothing follows it.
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
			if ( '' === $chunk ) {
				return -1;
			}
			if ( preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/s', $chunk, $m, PREG_OFFSET_CAPTURE ) ) {
				return $offset + $m[0][1];
			}
			// Step back one byte so a marker split across two reads is seen.
			$offset += strlen( $chunk ) - 1;
			if ( strlen( $chunk ) < 2 ) {
				return -1;
			}
		}
		return -1;
	}

	/**
	 * PNG: every chunk except IDAT, and everything after IEND.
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
		for ( $guard = 0; $guard < 100000 && $pos + 12 <= $size; $guard++ ) {
			$head = self::bytes( $handle, $pos, 8 );
			if ( 8 !== strlen( $head ) ) {
				return $regions;
			}
			$len  = ( ord( $head[0] ) << 24 ) | ( ord( $head[1] ) << 16 ) | ( ord( $head[2] ) << 8 ) | ord( $head[3] );
			$type = substr( $head, 4, 4 );
			if ( 'IDAT' !== $type ) {
				$regions[] = array( $pos + 8, $len );
			}
			$pos += 12 + $len;
			if ( 'IEND' === $type ) {
				if ( $pos < $size ) {
					$regions[] = array( $pos, $size - $pos );
				}
				return $regions;
			}
		}
		return $regions;
	}

	/**
	 * GIF: extension blocks, and everything after the trailer.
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
		for ( $guard = 0; $guard < 1000000 && $pos < $size; $guard++ ) {
			$b = ord( self::bytes( $handle, $pos, 1 ) ?: "\0" );
			if ( 0x3B === $b ) {
				if ( $pos + 1 < $size ) {
					$regions[] = array( $pos + 1, $size - $pos - 1 );
				}
				return $regions;
			}
			if ( 0x21 === $b ) {
				$pos += 2; // Introducer and label.
				$pos  = self::gif_sub_blocks( $handle, $pos, $size, $regions, true );
			} elseif ( 0x2C === $b ) {
				$desc = self::bytes( $handle, $pos, 10 );
				if ( 10 !== strlen( $desc ) ) {
					return $regions;
				}
				$lf   = ord( $desc[9] );
				$pos += 10 + ( ( $lf & 0x80 ) ? 3 * ( 1 << ( ( $lf & 7 ) + 1 ) ) : 0 ) + 1; // Local table and LZW code size byte.
				$pos  = self::gif_sub_blocks( $handle, $pos, $size, $regions, false );
			} else {
				return $regions;
			}
			if ( $pos < 0 ) {
				return $regions;
			}
		}
		return $regions;
	}

	/**
	 * Walk GIF data sub-blocks; record them only when they are not pixel data.
	 *
	 * @param resource                        $handle  Open file.
	 * @param int                             $pos     First sub-block.
	 * @param int                             $size    File size.
	 * @param array<int, array{0:int,1:int}> &$regions Ranges found so far.
	 * @param bool                            $record  Whether to record the blocks.
	 * @return int Offset after the block terminator, or -1.
	 */
	private static function gif_sub_blocks( $handle, int $pos, int $size, array &$regions, bool $record ): int {
		for ( $guard = 0; $guard < 10000000 && $pos < $size; $guard++ ) {
			$n = ord( self::bytes( $handle, $pos, 1 ) ?: "\0" );
			if ( 0 === $n ) {
				return $pos + 1;
			}
			if ( $record ) {
				$regions[] = array( $pos + 1, $n );
			}
			$pos += 1 + $n;
		}
		return -1;
	}

	/**
	 * WebP: every RIFF chunk that is not image data, and anything after the declared end of the file.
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
		for ( $guard = 0; $guard < 100000 && $pos + 8 <= $end; $guard++ ) {
			$ch = self::bytes( $handle, $pos, 8 );
			if ( 8 !== strlen( $ch ) ) {
				break;
			}
			$len = (int) unpack( 'V', substr( $ch, 4, 4 ) )[1];
			if ( ! in_array( substr( $ch, 0, 4 ), array( 'VP8 ', 'VP8L', 'ALPH', 'ANMF' ), true ) ) {
				$regions[] = array( $pos + 8, $len );
			}
			$pos += 8 + $len + ( $len & 1 );
		}
		if ( $end < $size ) {
			$regions[] = array( $end, $size - $end );
		}
		return $regions;
	}
}
