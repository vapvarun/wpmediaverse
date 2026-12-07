<?php
/**
 * A signed /serve link for a file that lives only on the CDN sends the viewer to the CDN copy instead of a 404.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\StorageDriverInterface;

/**
 * SignedUrlService::serve() for cloud-only files.
 */
class ServeCloudOnlyTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'mvs_storage_driver',
			static function ( $driver, $slug ) {
				if ( 'bunnycdn' !== $slug ) {
					return $driver;
				}
				return new class() implements StorageDriverInterface {
					public function store( string $source_path, string $dest_path ): bool {
						return true;
					}
					public function delete( string $path ): bool {
						return true;
					}
					public function url( string $path ): string {
						return 'https://qa272.b-cdn.net/' . ltrim( $path, '/' );
					}
					public function exists( string $path ): bool {
						return true;
					}
					public function get_full_path( string $path ): string {
						return $path;
					}
					public function download( string $path, string $local_dest ): bool {
						return false;
					}
				};
			},
			10,
			2
		);
		// Stop at the redirect: serve() exits right after it.
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test sentinel, never output.
			}
		);
	}

	private function cloud_item( string $privacy ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'qa272 cloud',
				'post_author'       => self::factory()->user->create(),
				'status'            => 'publish',
				'privacy'           => $privacy,
				'moderation_status' => 'approved',
				'media_type'        => 'image',
				'file_type'         => 'image/jpeg',
				'file_path'         => '2026/12/qa272-cloud-only.jpg',
				'file_url'          => 'https://qa272.b-cdn.net/2026/12/qa272-cloud-only.jpg',
			)
		);
	}

	private function serve_download( int $id ): string {
		$signed = Plugin::container()->get( 'signed_urls' );
		parse_str( (string) wp_parse_url( (string) $signed->generate( $id, 0, 0, true ), PHP_URL_QUERY ), $params );
		try {
			$signed->serve( $params );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'no redirect';
	}

	public function test_a_signed_download_of_a_cloud_only_public_file_redirects_to_the_cdn(): void {
		$this->assertSame( 'redirect:https://qa272.b-cdn.net/2026/12/qa272-cloud-only.jpg', $this->serve_download( $this->cloud_item( 'public' ) ) );
	}
}
