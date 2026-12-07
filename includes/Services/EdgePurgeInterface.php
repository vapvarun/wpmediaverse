<?php
/**
 * A storage driver whose files a CDN serves, and that can clear the CDN's edge copies.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Deleting a stored object does not remove what a CDN cached: the old link works until the edge expires it. A
 * driver implementing this is asked, in a background job, to clear the edge copies of the files it deleted. It is a
 * separate interface so drivers that cannot purge (and third-party drivers) need no change.
 *
 * @since 2.8.0
 */
interface EdgePurgeInterface {

	/**
	 * Whether the owner set up purging for this driver (the CDN id and its API credential).
	 *
	 * @return bool
	 */
	public function can_purge(): bool;

	/**
	 * Clear the edge copies of these files, in as few requests as the CDN allows.
	 *
	 * @param string[] $paths Relative paths, as given to delete().
	 * @return bool Whether the CDN accepted every request.
	 */
	public function purge( array $paths ): bool;
}
