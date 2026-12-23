<?php
/**
 * Keeps the category and tag names stored on media items in step with the terms.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Taxonomies;

use WPMediaVerse\Core\Jobs;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Repository\MediaIntegrityRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Each media item stores its category and tag names, and the item page and REST read that copy. It follows a renamed
 * category or tag and a deleted category here; a deleted tag is MediaTag::forget_deleted_tag().
 *
 * @since 2.8.3
 */
final class StoredTermNames {

	/** Job: refresh one batch of media. */
	public const REFRESH_HOOK = 'mvs_term_names_refresh';

	/** Job: check the stored category names of every item, once (migration v52). */
	public const REPAIR_HOOK = 'mvs_category_names_repair';

	/** Media per batch; the first batch runs inline. */
	private const BATCH = 200;

	/** Taxonomy => the media field that stores its names. */
	private const FIELDS = array(
		'mvs_category' => 'category',
		'mvs_tag'      => 'tags',
	);

	/**
	 * Names of the terms being edited, read before the change.
	 *
	 * @var array<int, string>
	 */
	private static $old_names = array();

	/**
	 * Hook every way a term changes: wp-admin, REST, abilities and WP-CLI.
	 */
	public static function register(): void {
		add_action( 'edit_terms', array( self::class, 'remember_name' ), 10, 2 );
		add_action( 'edited_mvs_category', array( self::class, 'category_edited' ) );
		add_action( 'edited_mvs_tag', array( self::class, 'tag_edited' ) );
		add_action( 'delete_mvs_category', array( self::class, 'category_deleted' ), 10, 4 );
		add_action( self::REFRESH_HOOK, array( self::class, 'refresh' ), 10, 2 );
		add_action( self::REPAIR_HOOK, array( self::class, 'repair' ) );
	}

	/**
	 * Note a term's name before WordPress saves the edit.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function remember_name( $term_id, $taxonomy ): void {
		$term = isset( self::FIELDS[ $taxonomy ] ) ? get_term( (int) $term_id, $taxonomy ) : null;
		if ( $term instanceof \WP_Term ) {
			self::$old_names[ (int) $term_id ] = $term->name;
		}
	}

	/**
	 * A category was edited.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function category_edited( $term_id ): void {
		self::term_edited( (int) $term_id, 'mvs_category' );
	}

	/**
	 * A tag was edited.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function tag_edited( $term_id ): void {
		self::term_edited( (int) $term_id, 'mvs_tag' );
	}

	/**
	 * A category was deleted.
	 *
	 * @param int   $term_id    Term ID.
	 * @param int   $tt_id      Term taxonomy ID.
	 * @param mixed $term       The deleted term.
	 * @param int[] $object_ids Media that carried it.
	 */
	public static function category_deleted( $term_id, $tt_id, $term, $object_ids ): void {
		self::refresh_all( 'mvs_category', (array) $object_ids );
	}

	/**
	 * Refresh the media of an edited term, only when its name changed.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function term_edited( int $term_id, string $taxonomy ): void {
		$old = self::$old_names[ $term_id ] ?? null;
		unset( self::$old_names[ $term_id ] );

		$term = get_term( $term_id, $taxonomy );
		if ( null === $old || ! $term instanceof \WP_Term || $term->name === $old ) {
			return;
		}
		$media_ids = get_objects_in_term( $term_id, $taxonomy );
		if ( is_array( $media_ids ) ) {
			self::refresh_all( $taxonomy, $media_ids );
		}
	}

	/**
	 * Refresh the first batch now and the rest in the background, as deleting a tag does.
	 *
	 * @param string            $taxonomy  Taxonomy.
	 * @param array<int|string> $media_ids Media IDs.
	 */
	private static function refresh_all( string $taxonomy, array $media_ids ): void {
		foreach ( array_chunk( array_map( 'intval', $media_ids ), self::BATCH ) as $i => $ids ) {
			if ( 0 === $i || ! Jobs::async( self::REFRESH_HOOK, array( $taxonomy, $ids ) ) ) {
				self::refresh( $taxonomy, $ids );
			}
		}
	}

	/**
	 * Write the names of a batch from its terms. An item without a stored list keeps none, and a list that already
	 * holds the same names is left alone, whatever its order.
	 *
	 * @param string $taxonomy  Taxonomy.
	 * @param int[]  $media_ids Media IDs.
	 */
	public static function refresh( $taxonomy, $media_ids ): void {
		$field = self::FIELDS[ $taxonomy ] ?? '';
		if ( '' === $field || ! $media_ids ) {
			return;
		}
		$terms = wp_get_object_terms( (array) $media_ids, $taxonomy, array( 'fields' => 'all_with_object_id' ) );
		if ( is_wp_error( $terms ) ) {
			return;
		}
		$names = array();
		foreach ( $terms as $term ) {
			$names[ (int) $term->to_array()['object_id'] ][] = $term->name;
		}

		$repo = Plugin::container()->get( 'media_repository' );
		foreach ( (array) $media_ids as $media_id ) {
			$stored = json_decode( (string) $repo->get( (int) $media_id, $field ), true );
			if ( ! is_array( $stored ) || ! $stored ) {
				continue;
			}
			$now = $names[ (int) $media_id ] ?? array();
			if ( array_diff( $stored, $now ) || array_diff( $now, $stored ) ) {
				$repo->set( (int) $media_id, $field, wp_json_encode( $now ) );
			}
		}
	}

	/**
	 * Queue the one-time check of stored category names.
	 */
	public static function queue_repair(): void {
		if ( ! Jobs::is_queued( self::REPAIR_HOOK ) && ! Jobs::async_once( self::REPAIR_HOOK, array( 0 ) ) ) {
			self::repair( 0 );
		}
	}

	/**
	 * Job: check one batch, then queue the next while batches come back full. Without a scheduler the rest runs inline.
	 *
	 * @param int $after_media_id Last media ID already checked.
	 */
	public static function repair( $after_media_id = 0 ): void {
		$queries = new MediaIntegrityRepository();
		$last    = (int) $after_media_id;
		do {
			$ids  = $queries->media_ids_with_meta( self::FIELDS['mvs_category'], $last, self::BATCH );
			$more = self::BATCH === count( $ids );
			self::refresh( 'mvs_category', $ids );
			$last = $ids ? (int) end( $ids ) : $last;
		} while ( $more && ! Jobs::async( self::REPAIR_HOOK, array( $last ) ) );
	}
}
