<?php
/**
 * Turns an uploaded iPhone photo (HEIC/HEIF) into a JPEG before it is stored.
 *
 * @package WPMediaVerse
 * @since   2.8.0
 */

namespace WPMediaVerse\Services;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Browsers other than Safari cannot show HEIC, so it is never stored as is: the WordPress image editor re-saves it
 * as JPEG (as WordPress 6.7+ does for its own media library), and from there it is an ordinary JPEG upload, GPS strip
 * and orientation included. A server whose editor cannot read HEIC refuses it with steps the member can follow.
 */
final class HeicConverter {

	/**
	 * The MIME types this class converts.
	 */
	public const MIMES = array( 'image/heic', 'image/heif' );

	/**
	 * The one step every ingest path runs after admission: HEIC becomes JPEG, anything else passes through.
	 *
	 * @param array<string,mixed> $file Uploaded file ($_FILES shape).
	 * @param string              $mime Admitted MIME type.
	 * @return array{0: array<string,mixed>, 1: string}|WP_Error The file and its MIME type now, or the refusal.
	 */
	public static function normalise( array $file, string $mime ) {
		if ( ! in_array( $mime, self::MIMES, true ) ) {
			return array( $file, $mime );
		}
		$file = self::to_jpeg( $file );
		return is_wp_error( $file ) ? $file : array( $file, 'image/jpeg' );
	}

	/**
	 * The refusal for a HEIC photo this server has no way to read, with the steps to send a JPEG instead.
	 *
	 * @since 2.8.1
	 *
	 * @return WP_Error
	 */
	public static function unsupported(): WP_Error {
		return new WP_Error(
			'mvs_heic_not_supported',
			__( 'This photo is in HEIC format, which this site cannot convert. On iPhone, set Settings > Camera > Formats to Most Compatible, or share the photo as JPEG.', 'wpmediaverse' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Convert the uploaded file in place.
	 *
	 * @param array<string,mixed> $file Uploaded file ($_FILES shape).
	 * @return array<string,mixed>|WP_Error The file now holding a JPEG, renamed `.jpg`, or the refusal.
	 */
	public static function to_jpeg( array $file ) {
		$path   = (string) ( $file['tmp_name'] ?? '' );
		$editor = wp_image_editor_supports( array( 'mime_type' => 'image/heic' ) ) ? wp_get_image_editor( $path ) : null;
		if ( ! $editor || is_wp_error( $editor ) ) {
			return self::unsupported();
		}

		$saved = $editor->save( $path . '.jpg', 'image/jpeg' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! rename( $saved['path'], $path ) ) {
			return new WP_Error(
				'mvs_heic_convert_failed',
				__( 'This HEIC photo could not be converted. Share it as JPEG and try again.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		$file['name'] = preg_replace( '/\.(heic|heif)$/i', '', (string) ( $file['name'] ?? 'photo' ) ) . '.jpg';
		$file['type'] = 'image/jpeg';
		$file['size'] = (int) filesize( $path );
		return $file;
	}
}
