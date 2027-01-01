<?php
/**
 * Album service.
 *
 * Manages album items, ordering, and cover images.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;


/**
 * Manages album item membership, ordering, and metadata.
 */
class AlbumService {

	/**
	 * Marks a build whose create(), add_items() and upload path honour a source
	 * time, so an importer can refuse a build that would drop it silently.
	 *
	 * @since 2.6.3
	 */
	public const TAKES_SOURCE_TIME = true;

	/**
	 * Post-meta key holding an album's own privacy.
	 *
	 * Album privacy controls how the ALBUM is visible. It is a property of the
	 * album post, not of any media item, and it lives here — never in
	 * mvs_media_index, whose `privacy` column means a media item's own visibility.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const PRIVACY_META = '_mvs_privacy';

	/**
	 * Media meta holding the member's own privacy while the photo is in an album.
	 *
	 * @since 2.6.0
	 */
	public const OWN_PRIVACY_META = 'own_privacy';

	/**
	 * Post-meta key holding an album's type (default | playlist).
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const TYPE_META = '_mvs_album_type';

	/**
	 * Read an album's privacy.
	 *
	 * Post meta is authoritative. The mvs_media_index fallback exists only for
	 * installs upgrading from before 2.4.0 whose Migrator v26 pass has not run yet
	 * (or failed): without it every album would read as the default and a private
	 * album would be exposed. It is a safety net for one migration window, not a
	 * supported storage location.
	 *
	 * Note the fallback can return the WRONG value on a legacy install: where an
	 * album's post ID collided with a real media_id, the index row holds that
	 * photo's privacy. That is the defect being fixed, and Migrator v26 records
	 * every such album for review.
	 *
	 * @since 2.4.0
	 *
	 * @param int $album_id Album post ID.
	 * @return string Privacy slug; 'public' when nothing is stored.
	 */
	public function get_privacy( int $album_id ): string {
		$privacy = (string) get_post_meta( $album_id, self::PRIVACY_META, true );

		if ( '' !== $privacy ) {
			return $privacy;
		}

		// @deprecated 2.4.0 Legacy read. Remove in 3.0.0 once every install has run v26.
		//
		// Only a PRIVACY-ONLY stub row may answer here. A row carrying a
		// media_type is a real media item that merely shares this album's
		// integer, and its privacy is not the album's - reading it is the
		// collision this docblock warns about.
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		if ( '' !== (string) $repo->get( $album_id, 'media_type' ) ) {
			return 'public';
		}

		$legacy = (string) $repo->get( $album_id, 'privacy' );

		return '' !== $legacy ? $legacy : 'public';
	}

	/**
	 * Store an album's privacy.
	 *
	 * @since 2.4.0
	 *
	 * @param int    $album_id Album post ID.
	 * @param string $privacy  Privacy slug.
	 * @return void
	 */
	public function set_privacy( int $album_id, string $privacy ): void {
		update_post_meta( $album_id, self::PRIVACY_META, sanitize_text_field( $privacy ) );

		// Every photo in an album shows with the album's privacy, in BOTH
		// directions: making an album private hides its photos, making it public
		// again brings them back. Each photo keeps the member's own choice aside
		// (OWN_PRIVACY_META) and gets it back when it leaves the album. A one-way
		// clamp would overwrite the photo's own choice, so re-publishing
		// an album would leave every photo private forever.
		$this->apply_album_privacy( $album_id, $this->member_ids( $album_id ) );
	}

	/**
	 * Show a set of the album's photos with the album's privacy.
	 *
	 * Shared by add_items() (on ADD) and set_privacy() (on CHANGE) so both apply
	 * the album's privacy by exactly the same rule. Before a photo first takes
	 * the album's privacy, its own is set aside in OWN_PRIVACY_META, so leaving
	 * the album restores what the member chose (restore_own_privacy()).
	 *
	 * The `mvs_album_inherit_privacy` filter turns the whole behaviour off
	 * (album and photo privacy fully independent, how Free behaved before
	 * 2.3.0 - Production Rule 3).
	 *
	 * Batched: one prefetch for the reads, one upsert for the set-aside
	 * choices and one UPDATE per 500 photos for the privacy. Every photo whose
	 * privacy changes still fires `mvs_media_privacy_changed`, so storage and
	 * activity listeners run exactly as for a single write.
	 *
	 * @since 2.6.0 Replaces the one-way clamp_items_privacy().
	 *
	 * @param int   $album_id  Album post ID.
	 * @param int[] $media_ids Photos in the album.
	 * @return void
	 */
	private function apply_album_privacy( int $album_id, array $media_ids ): void {
		if ( empty( $media_ids ) ) {
			return;
		}

		// A member the owner has locked out of choosing privacy does not change
		// a photo's privacy through an album either. Keyed on the ACTING user,
		// so a manager editing the album still applies it, and so does a system
		// caller with no user (imports, WP-CLI, cron).
		$actor_id = get_current_user_id();
		if ( $actor_id > 0 && ! PrivacyService::user_may_choose_privacy( $actor_id ) ) {
			return;
		}

		/**
		 * Filters whether an album's photos take its privacy.
		 *
		 * @since 2.3.0
		 * @since 2.6.0 Applies in both directions, not only when tightening.
		 *
		 * @param bool  $inherit   Whether to apply. Default true.
		 * @param int   $album_id  Album ID.
		 * @param int[] $media_ids Media IDs.
		 */
		if ( ! apply_filters( 'mvs_album_inherit_privacy', true, $album_id, $media_ids ) ) {
			return;
		}

		$album_privacy = $this->get_privacy( $album_id );
		if ( '' === $album_privacy ) {
			$album_privacy = 'public';
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$repo->prefetch( $media_ids );

		$set_aside = array();
		$to_change = array();
		foreach ( $media_ids as $mid ) {
			$mid     = (int) $mid;
			$current = (string) $repo->get( $mid, 'privacy' );
			if ( '' === $current ) {
				$current = 'public';
			}

			if ( '' === (string) $repo->get( $mid, self::OWN_PRIVACY_META ) ) {
				$set_aside[ $mid ] = $current;
			}
			if ( $album_privacy !== $current ) {
				$to_change[ $mid ] = $current;
			}
		}

		$repo->set_meta_many( self::OWN_PRIVACY_META, $set_aside );
		$changed = $repo->set_privacy_many( array_keys( $to_change ), $album_privacy );

		foreach ( $changed as $mid ) {
			$from = $to_change[ $mid ];
			if ( PrivacyService::privacy_to_level( $album_privacy ) > PrivacyService::privacy_to_level( $from ) ) {
				/**
				 * Fires when an item's privacy is tightened by its album.
				 *
				 * @since 2.3.0
				 *
				 * @param int    $media_id Media ID.
				 * @param string $from     Previous privacy slug.
				 * @param string $to       New privacy slug.
				 * @param int    $album_id Album that caused the change.
				 */
				do_action( 'mvs_media_privacy_clamped_by_album', $mid, $from, $album_privacy, $album_id );
			}
		}
	}

	/**
	 * Give photos that left their album back the privacy the member chose.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $media_ids Photos that are no longer in any album.
	 * @return void
	 */
	private function restore_own_privacy( array $media_ids ): void {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$repo->prefetch( $media_ids );

		$by_choice = array();
		$had_one   = array();
		foreach ( $media_ids as $mid ) {
			$mid = (int) $mid;
			$own = (string) $repo->get( $mid, self::OWN_PRIVACY_META );
			if ( '' === $own ) {
				continue;
			}

			$had_one[] = $mid;
			if ( $own !== (string) $repo->get( $mid, 'privacy' ) ) {
				$by_choice[ $own ][] = $mid;
			}
		}

		// One batch per privacy level; there are only a handful of levels.
		foreach ( $by_choice as $own => $ids ) {
			$repo->set_privacy_many( $ids, (string) $own );
		}
		$repo->delete_meta_many( self::OWN_PRIVACY_META, $had_one );
	}

	/**
	 * Whether an album's photos take its privacy (`mvs_album_inherit_privacy`).
	 * False on a host's space album, whose privacy is only a container flag.
	 *
	 * @since 2.8.1
	 *
	 * @param int   $album_id  Album ID.
	 * @param int[] $media_ids Photos concerned, empty for the album as a whole.
	 * @return bool
	 */
	public function inherits_privacy( int $album_id, array $media_ids = array() ): bool {
		/** This filter is documented in includes/Services/AlbumService.php */
		return (bool) apply_filters( 'mvs_album_inherit_privacy', true, $album_id, $media_ids );
	}

	/**
	 * A member sets a privacy on a photo that sits in an album.
	 *
	 * The album decides what the photo shows with, so the choice is kept as the
	 * photo's own and applied when it leaves the album. Every privacy writer
	 * (single edit, bulk) calls this first, so none can override the album.
	 *
	 * @since 2.6.0
	 *
	 * @param int    $media_id Photo.
	 * @param string $privacy  The member's choice.
	 * @return bool True when the photo is in an album and the choice was kept aside.
	 */
	public function keep_own_privacy_if_in_album( int $media_id, string $privacy ): bool {
		$album_id = $this->album_of( $media_id );
		if ( $album_id <= 0 || ! $this->inherits_privacy( $album_id, array( $media_id ) ) ) {
			return false;
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, self::OWN_PRIVACY_META, $privacy );

		return true;
	}

	/**
	 * How many of an album's photos their members set to each privacy level.
	 *
	 * @since 2.6.0
	 *
	 * @param int $album_id Album post ID.
	 * @return array<string, int> Privacy slug => count.
	 */
	public function own_privacy_counts( int $album_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT mm.meta_value AS privacy, COUNT(*) AS n
				 FROM {$wpdb->prefix}mvs_album_items ai
				 JOIN {$wpdb->prefix}mvs_media_meta mm ON mm.media_id = ai.media_id AND mm.meta_key = %s
				 WHERE ai.album_id = %d
				 GROUP BY mm.meta_value",
				self::OWN_PRIVACY_META,
				$album_id
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['privacy'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Every photo in an album, from the membership table (the source of truth).
	 *
	 * @since 2.6.0
	 *
	 * @param int $album_id Album post ID.
	 * @return int[]
	 */
	private function member_ids( int $album_id ): array {
		global $wpdb;

		return array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT media_id FROM {$wpdb->prefix}mvs_album_items WHERE album_id = %d", $album_id )
			)
		);
	}

	/**
	 * Read an album's type.
	 *
	 * @since 2.4.0
	 *
	 * @param int $album_id Album post ID.
	 * @return string 'default' when nothing is stored.
	 */
	public function get_album_type( int $album_id ): string {
		$type = (string) get_post_meta( $album_id, self::TYPE_META, true );

		if ( '' !== $type ) {
			return $type;
		}

		// @deprecated 2.4.0 Legacy read. Remove in 3.0.0.
		$legacy = (string) \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->get( $album_id, 'album_type' );

		return '' !== $legacy ? $legacy : 'default';
	}

	/**
	 * Store an album's type.
	 *
	 * @since 2.4.0
	 *
	 * @param int    $album_id Album post ID.
	 * @param string $type     Album type slug.
	 * @return void
	 */
	public function set_album_type( int $album_id, string $type ): void {
		update_post_meta( $album_id, self::TYPE_META, sanitize_text_field( $type ) );
	}

	/**
	 * Create a new album.
	 *
	 * Wraps the `mvs_album` CPT insertion + privacy / album_type / group
	 * association meta writes that REST and template callers would otherwise repeat
	 * inline. Single canonical entry point so seeders, WP-CLI, and any
	 * future caller produce identical state to the REST flow.
	 *
	 * @since 1.2.0
	 *
	 * @param int   $author_id Album author user ID. Must be > 0.
	 * @param array $args      {
	 *     Album attributes.
	 *
	 *     @type string $title       Required. Album title.
	 *     @type string $description Optional. Album description (kses_post-ed).
	 *     @type string $privacy     Optional. 'public' (default) | 'members' | 'private' | 'group'.
	 *     @type string $album_type  Optional. Free-form album category. Default 'default'.
	 *     @type int    $group_id    Optional. BP group association. When non-zero
	 *                               and the user is a group member, privacy is
	 *                               forced to 'group' and the group_id is
	 *                               written to both mvs_media_meta AND
	 *                               post_meta `_mvs_group_id` (BP group tab
	 *                               listings WP_Query against post_meta).
	 *     @type string $created_at  Optional. UTC source time for an import (see Core\Dates::resolve_backdate()).
	 * }
	 * @return int|\WP_Error Album post ID on success, WP_Error on validation
	 *                      failure or DB error.
	 */
	public function create( int $author_id, array $args ) {
		$title = isset( $args['title'] ) ? \WPMediaVerse\Core\TemplateHelpers::title_to_save( $args['title'] ) : '';
		if ( '' === $title ) {
			return new \WP_Error( 'mvs_missing_title', __( 'Album title is required.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$text_refusal = MemberText::refusal(
			'album',
			0,
			$author_id,
			array(
				'title'       => $title,
				'description' => (string) ( $args['description'] ?? '' ),
			),
			$args
		);
		if ( $text_refusal ) {
			return $text_refusal;
		}

		$album_id = wp_insert_post(
			array(
				'post_type'     => 'mvs_album',
				'post_title'    => $title,
				'post_content'  => isset( $args['description'] ) ? \WPMediaVerse\Core\TemplateHelpers::description_to_save( $args['description'] ) : '',
				'post_status'   => 'publish',
				'post_author'   => $author_id,
				// WordPress derives post_date from this; '' is its own default, meaning now.
				'post_date_gmt' => \WPMediaVerse\Core\Dates::resolve_backdate( isset( $args['created_at'] ) ? (string) $args['created_at'] : null ) ?? '',
			),
			true
		);

		if ( is_wp_error( $album_id ) ) {
			return $album_id;
		}

		$privacy    = isset( $args['privacy'] ) ? sanitize_text_field( $args['privacy'] ) : 'public';
		$album_type = isset( $args['album_type'] ) ? sanitize_text_field( $args['album_type'] ) : 'default';

		// Owner's privacy lock (Settings > General > Allow Users to Set Privacy).
		// An album's privacy is not only the album's: set_privacy() and
		// add_items() carry it down onto every item in it, so a member who may not
		// choose privacy must not choose it here either, or "create a private
		// album, add my photo" becomes the route round the lock. The album takes
		// the site default, exactly as UploadService does for an upload by the
		// same author.
		if ( ! PrivacyService::user_may_choose_privacy( $author_id ) ) {
			$privacy = \WPMediaVerse\Core\SettingsHelper::get_default_privacy();
		}

		// Album attributes live in post meta. Writing them through
		// MediaRepository at media_id = <album post ID> would put an album ID into the
		// media ID sequence: on any site where uploads have outrun post IDs — most of
		// them — the write would land on a real photo and overwrite its slug and privacy.
		// The album's own slug is wp_posts.post_name, which wp_insert_post() has
		// already made unique.
		$this->set_privacy( $album_id, $privacy );
		$this->set_album_type( $album_id, $album_type );
		MemberText::saved( 'album', $album_id, $author_id );

		// Group association — only honour when the author is actually a member.
		$group_id = isset( $args['group_id'] ) ? absint( $args['group_id'] ) : 0;
		if ( $group_id > 0 && function_exists( 'groups_is_user_member' ) && groups_is_user_member( $author_id, $group_id ) ) {
			$this->set_privacy( $album_id, 'group' );
			update_post_meta( $album_id, '_mvs_group_id', $group_id );
		}

		// Album categories removed in 2.4.0. They were write-only: every browsing,
		// filtering and archive surface resolves mvs_category by joining
		// wp_term_relationships.object_id to mvs_media_index.media_id, so a category
		// assigned to an album matched nothing anywhere. Worse, the album's post ID and
		// a media item's ID share that object_id space, so an album's terms could be
		// read back as a photo's. Media categories are unaffected.

		return (int) $album_id;
	}

	/**
	 * Update an album's own post fields.
	 *
	 * The counterpart to create(). Until this existed the only way to change an
	 * album's title or description was AlbumController::update_item() building a
	 * wp_update_post() array inline, so any other caller -- our own code or an
	 * integration such as BuddyNext, which renders albums as a community surface --
	 * had to reach past this service and write the post itself. One of them wrote
	 * the description to post_excerpt, which nothing here ever reads, so the value
	 * was stored and never shown.
	 *
	 * `description` maps to post_content. That is where create() puts it and where
	 * the REST reader takes it from; the pairing is the contract, and it belongs in
	 * one place rather than being restated at every call site.
	 *
	 * Only keys PRESENT in $args are written, so a caller updating the title alone
	 * cannot blank a description it never sent.
	 *
	 * @param int                                         $album_id Album post ID.
	 * @param array{title?: string, description?: string} $args     Fields to update.
	 * @return true|\WP_Error True on success (including a no-op), WP_Error otherwise.
	 */
	public function update( int $album_id, array $args ) {
		$post = get_post( $album_id );
		if ( ! $post || 'mvs_album' !== $post->post_type ) {
			return new \WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$update = array( 'ID' => $album_id );

		// NOTE: create() rejects an empty title, this does not. That asymmetry is
		// pre-existing behaviour in the REST update path and is preserved here on
		// purpose -- tightening it is a separate change, not a side effect of
		// moving the write into the service.
		if ( array_key_exists( 'title', $args ) ) {
			$update['post_title'] = \WPMediaVerse\Core\TemplateHelpers::title_to_save( $args['title'] );
		}

		if ( array_key_exists( 'description', $args ) ) {
			$update['post_content'] = \WPMediaVerse\Core\TemplateHelpers::description_to_save( $args['description'] );
		}

		if ( 1 === count( $update ) ) {
			return true;
		}

		$text_refusal = MemberText::refusal(
			'album',
			$album_id,
			get_current_user_id(),
			array(
				'title'       => $update['post_title'] ?? '',
				'description' => $update['post_content'] ?? '',
			),
			array(),
			array(
				'title'       => $post->post_title,
				'description' => $post->post_content,
			)
		);
		if ( $text_refusal ) {
			return $text_refusal;
		}

		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		MemberText::saved( 'album', $album_id, get_current_user_id() );

		return true;
	}

	/**
	 * The album's item ids this viewer may actually open.
	 *
	 * A viewable album does not make its contents viewable: the privacy clamp
	 * only ever tightens, so a public album genuinely holds private items. Every
	 * surface that lists album membership has to apply this, and each one that
	 * rolled its own leaked - the REST route did (fixed 2.5.1), and so did the
	 * album-viewer block and the [mvs_album] shortcode. It lives here so there
	 * is one rule with one place to fix.
	 *
	 * @since 2.5.1
	 *
	 * @param int      $album_id  Album post id.
	 * @param int|null $viewer_id Viewer, or null for the current user.
	 * @return int[]
	 */
	public function viewable_item_ids( int $album_id, ?int $viewer_id = null ): array {
		$mvs_viewer = null === $viewer_id ? get_current_user_id() : (int) $viewer_id;
		$key        = $album_id . ':' . $mvs_viewer;
		if ( ! isset( $this->viewable_cache[ $key ] ) ) {
			$this->viewable_cache[ $key ] = $this->compute_viewable_item_ids( $album_id, $mvs_viewer );
		}
		return $this->viewable_cache[ $key ];
	}

	/**
	 * Request-scope cache for viewable_item_ids(); cleared on every item write.
	 *
	 * @var array<string,int[]>
	 */
	private array $viewable_cache = array();

	/**
	 * What prime_list() loaded for a page of albums; cleared with $viewable_cache.
	 *
	 * 'items' album => item ids (get_items() filter), 'first' album => cover
	 * pick (get_first_image_item()), 'member' "album:media" => bool (pinned covers).
	 *
	 * @var array{items: array<int, int[]>, first: array<int, int|null>, member: array<string, bool>}
	 */
	private array $primed = array(
		'items'  => array(),
		'first'  => array(),
		'member' => array(),
	);

	/**
	 * Drop every request-scope answer; called by each item write.
	 */
	private function flush_request_cache(): void {
		$this->viewable_cache = array();
		$this->primed         = array(
			'items'  => array(),
			'first'  => array(),
			'member' => array(),
		);
	}

	/**
	 * Load what an album card reads, for a whole page of albums at once.
	 *
	 * Each card reads its item count (the viewable items), its cover (the pinned
	 * one or the first image) and the cover's thumbnail. Read one album at a
	 * time that is three to six queries per card, so a list of twenty albums ran
	 * seventy-plus (QA 2.7.1, 100k media). This answers all of them in a fixed
	 * handful of queries; viewable_item_count(), get_cover_url() and
	 * get_cover_media_id() then read the request cache. Same rules, same answers.
	 *
	 * @since 2.7.1
	 *
	 * @param int[]    $album_ids Album post ids on the page.
	 * @param int|null $viewer_id Viewer, or null for the current user.
	 * @return void
	 */
	public function prime_list( array $album_ids, ?int $viewer_id = null ): void {
		$viewer    = null === $viewer_id ? get_current_user_id() : (int) $viewer_id;
		$album_ids = array_values( array_unique( array_filter( array_map( 'intval', $album_ids ) ) ) );
		if ( ! $album_ids ) {
			return;
		}
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// The two passes of get_first_image_item(), one query each for the page.
		$images   = $repo->album_items_for_albums(
			$album_ids,
			array(
				'mime_like'   => 'image/%',
				'open_to_all' => true,
			)
		);
		$missing  = array_values( array_diff( $album_ids, array_keys( $images ) ) );
		$fallback = $missing ? $repo->album_items_for_albums(
			$missing,
			array(
				'types'       => \WPMediaVerse\Core\MediaTypes::MEDIA,
				'open_to_all' => true,
			)
		) : array();

		// Pinned covers: one membership query for every pin on the page.
		update_postmeta_cache( $album_ids );
		$pins = array();
		foreach ( $album_ids as $album_id ) {
			$pin = (int) get_post_meta( $album_id, self::COVER_META_KEY, true );
			if ( $pin > 0 ) {
				$pins[ $album_id ] = $pin;
			}
		}
		if ( $pins ) {
			foreach ( $pins as $album_id => $pin ) {
				$this->primed['member'][ $album_id . ':' . $pin ] = false;
			}
			foreach ( $repo->album_membership( $pins ) as $key => $yes ) {
				$this->primed['member'][ $key ] = $yes;
			}
		}

		// Every album's items (the get_items() filter), then every row and meta
		// the cards read (privacy, author, cover thumbnail) in one prefetch.
		$items = $repo->album_items_for_albums( $album_ids );
		$all   = array_values( $pins );
		foreach ( $album_ids as $album_id ) {
			$this->primed['items'][ $album_id ] = array_map( 'intval', array_column( $items[ $album_id ] ?? array(), 'media_id' ) );
			$all                                = array_merge( $all, $this->primed['items'][ $album_id ] );

			$first                              = $images[ $album_id ][0] ?? ( $fallback[ $album_id ][0] ?? null );
			$this->primed['first'][ $album_id ] = $first ? (int) $first['media_id'] : null;
		}
		$repo->prefetch( $all );
		// Chat-share and extension grants for every album's items in one go, not per album.
		\WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->prime_grants( $all, $viewer );

		foreach ( $album_ids as $album_id ) {
			$key = $album_id . ':' . $viewer;
			if ( ! isset( $this->viewable_cache[ $key ] ) ) {
				$this->viewable_cache[ $key ] = $this->filter_listable( $this->primed['items'][ $album_id ], $viewer );
			}
		}
	}

	/**
	 * The ids among these that the viewer may list (the one per-item rule).
	 *
	 * @param int[] $mvs_ids    Media ids, rows already prefetched.
	 * @param int   $mvs_viewer Viewer.
	 * @return int[]
	 */
	private function filter_listable( array $mvs_ids, int $mvs_viewer ): array {
		$mvs_privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		$mvs_privacy->prime_grants( $mvs_ids, $mvs_viewer );

		return array_values(
			array_filter(
				$mvs_ids,
				static function ( $mvs_media_id ) use ( $mvs_privacy, $mvs_viewer ) {
					return $mvs_privacy->can_list( (int) $mvs_media_id, $mvs_viewer );
				}
			)
		);
	}

	/**
	 * The uncached half of viewable_item_ids().
	 *
	 * @param int $album_id   Album post id.
	 * @param int $mvs_viewer Viewer.
	 * @return int[]
	 */
	private function compute_viewable_item_ids( int $album_id, int $mvs_viewer ): array {
		$mvs_ids = array_map( 'intval', array_column( $this->get_items( $album_id ), 'media_id' ) );

		if ( empty( $mvs_ids ) ) {
			return array();
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( $mvs_ids );

		return $this->filter_listable( $mvs_ids, $mvs_viewer );
	}

	/**
	 * Get items for an album, ordered by position.
	 *
	 * @param int $album_id Album post ID.
	 * @return array Array of items with media_id and position.
	 */
	public function get_items( int $album_id ): array {
		// Through the repository (P1.2). The join, the publish assertion and the
		// type group live in MediaRepository::album_items() so this method and
		// get_item_count() below cannot drift — and they had drifted: both once
		// excluded trash while the render path asserted publish, so an album
		// reported twelve items and rendered nine.
		return \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->album_items( $album_id );
	}

	/**
	 * Get full media rows for an album, in album order, filtered by status.
	 *
	 * Convenience wrapper around `get_items()` + `MediaRepository::get_batch()`
	 * that templates can call directly without doing the join themselves.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $album_id Album post ID.
	 * @param string $status   Status filter (default 'publish'). Pass '' to skip filtering.
	 * @param int    $per_page Max rows to return. 0 (default) = unbounded, preserving
	 *                         the original behaviour for existing callers (e.g. the
	 *                         playlist track list, which needs every track).
	 * @param int    $page     Page number, 1-based. Only applied when $per_page > 0.
	 * @return array<int, array> Numerically-indexed list of media rows in album order.
	 */
	public function get_items_with_data( int $album_id, string $status = 'publish', int $per_page = 0, int $page = 1 ): array {
		// Only what the viewer may open (viewable_item_ids(), the one rule). The
		// album page used get_items() directly, so a private or group-only item
		// in someone's public album showed as a broken tile with its title, and
		// counted in "N items" (2.6.0 member walk).
		$media_ids = $this->viewable_item_ids( $album_id );
		if ( empty( $media_ids ) ) {
			return array();
		}

		// Slice to the requested page BEFORE the batch read, so an album with
		// thousands of items only ever hydrates the page being rendered — not
		// every item every time the page loads.
		if ( $per_page > 0 ) {
			$media_ids = array_slice( $media_ids, max( 0, $page - 1 ) * $per_page, $per_page );
			if ( empty( $media_ids ) ) {
				return array();
			}
		}

		$rows = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_batch( $media_ids );

		$ordered = array();
		foreach ( $media_ids as $mid ) {
			$mid = (int) $mid;
			if ( ! isset( $rows[ $mid ] ) ) {
				continue;
			}
			if ( '' !== $status && ( $rows[ $mid ]['status'] ?? '' ) !== $status ) {
				continue;
			}
			$ordered[] = $rows[ $mid ];
		}
		return $ordered;
	}

	/**
	 * How many items of an album this viewer can open.
	 *
	 * The number shown on album cards. The raw count told a viewer how many
	 * hidden items an album holds ("5 items" on a card whose album shows them
	 * 3, QA 2.6.0). Everyone, the owner included, gets the album page's own
	 * filter.
	 *
	 * @since 2.6.0
	 *
	 * @param int      $album_id  Album post id.
	 * @param int|null $viewer_id Viewer, or null for the current user.
	 * @return int
	 */
	public function viewable_item_count( int $album_id, ?int $viewer_id = null ): int {
		$mvs_viewer = null === $viewer_id ? get_current_user_id() : (int) $viewer_id;

		// No blanket owner shortcut: an album can hold someone else's item its
		// owner cannot open (a friends-only photo added by a friend), and the
		// card must match the album page (QA, 2.6.0). But the owner can always
		// list their OWN items, so those are one COUNT, and only other people's
		// items go through the per-item rule.
		$owner = (int) get_post_field( 'post_author', $album_id );
		if ( $mvs_viewer > 0 && $mvs_viewer === $owner && isset( $this->primed['items'][ $album_id ] ) ) {
			// prime_list() loaded the items: the same own + others split, from the request cache.
			$repo    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
			$privacy->prime_grants( $this->primed['items'][ $album_id ], $mvs_viewer );

			return count(
				array_filter(
					$this->primed['items'][ $album_id ],
					static fn( $id ) => (int) $repo->get( $id, 'post_author' ) === $owner || $privacy->can_list( $id, $mvs_viewer )
				)
			);
		}
		if ( $mvs_viewer > 0 && $mvs_viewer === $owner ) {
			$repo    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$others  = array_map( 'intval', array_column( $repo->album_items( $album_id, array( 'exclude_author' => $owner ) ), 'media_id' ) );
			$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
			$repo->prefetch( $others );
			$privacy->prime_grants( $others, $mvs_viewer );

			return $repo->count_album_items( $album_id, array( 'author' => $owner ) )
				+ count( array_filter( $others, static fn( $id ) => $privacy->can_list( $id, $mvs_viewer ) ) );
		}

		// Everyone else: the album page's own filter, cached for the request.
		return count( $this->viewable_item_ids( $album_id, $mvs_viewer ) );
	}

	/**
	 * Get the item count for an album.
	 *
	 * @param int $album_id Album post ID.
	 * @return int
	 */
	public function get_item_count( int $album_id ): int {
		// Same args as get_items(), by construction — see album_items_parts().
		return \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->count_album_items( $album_id );
	}

	/**
	 * Add media items to an album.
	 *
	 * Validates post type and enforces audio-only for playlist albums.
	 *
	 * @param int   $album_id  Album post ID.
	 * @param int[] $media_ids Array of media post IDs.
	 * @param array $args      Optional. 'announce' => false skips the mvs_album_items_added action (imports). @since 2.6.0
	 *                         'added_at' => UTC source time for an import (see Core\Dates::resolve_backdate()). @since 2.6.3
	 * @return int Number of items successfully added.
	 */
	public function add_items( int $album_id, array $media_ids, array $args = array() ): int {
		$this->flush_request_cache();
		global $wpdb;

		$is_playlist = 'playlist' === $this->get_album_type( $album_id );

		$max_pos = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT MAX(position) FROM {$wpdb->prefix}mvs_album_items WHERE album_id = %d",
				$album_id
			)
		);

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		// One read for every photo's row, so the existence, owner and type
		// checks below cost no query each.
		$repo->prefetch( array_map( 'intval', $media_ids ) );

		// Whose media may go in. Adding to an album repoints the item's album_id
		// and clamps its privacy, so it is a write to the ITEM: a member may only
		// file their own media, as the dashboard picker (me/media) already offers.
		// Without this a member could add another member's public photo to their
		// own private album and make it private. Managers, and system callers
		// with no user (imports, WP-CLI, cron), are not limited.
		$actor_id  = get_current_user_id();
		$any_owner = 0 === $actor_id || user_can( $actor_id, 'edit_others_mvs_medias' );

		$added    = 0;
		$accepted = array();
		foreach ( $media_ids as $media_id ) {
			$media_id = (int) $media_id;

			if ( ! $repo->exists( $media_id ) ) {
				continue;
			}

			if ( ! $any_owner && (int) $repo->get( $media_id, 'post_author' ) !== $actor_id ) {
				continue;
			}

			// A story is a 24 hour post, never filed in an album.
			if ( 'story' === (string) $repo->get( $media_id, 'status' ) ) {
				continue;
			}

			// Playlist albums only accept audio media.
			if ( $is_playlist ) {
				$file_type = $repo->get( $media_id, 'file_type' );
				if ( $file_type && 0 !== strpos( $file_type, 'audio/' ) ) {
					continue;
				}
			}

			// Accepted, but an item already in the album fails the unique key
			// below and so is NOT counted in $added - and the repoint/clamp
			// block runs only when $added > 0. Re-adding therefore does not
			// heal a legacy album_id of 0; only a fresh insert writes it.
			$accepted[] = $media_id;
		}

		// One INSERT IGNORE per 500 photos. A photo already in this album hits
		// the unique key and is skipped, so it is not counted in $added (same
		// as the per-row insert this replaces).
		foreach ( array_chunk( $accepted, 500 ) as $chunk ) {
			$rows       = array();
			$query_args = array();
			$added_at   = \WPMediaVerse\Core\Dates::resolve_backdate( isset( $args['added_at'] ) ? (string) $args['added_at'] : null ) ?? current_time( 'mysql', true );
			foreach ( $chunk as $mid ) {
				++$max_pos;
				$rows[] = '(%d, %d, %d, %s)';
				array_push( $query_args, $album_id, $mid, $max_pos, $added_at );
			}
			$added += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}mvs_album_items (album_id, media_id, position, added_at) VALUES " . implode( ',', $rows ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					...$query_args
				)
			);
		}

		// Store album association on each media item.
		if ( $added > 0 ) {
			// One album per photo (owner decision 2026-09-27): joining this album
			// takes the photo out of any other, so "a photo in an album follows the
			// album's privacy" always has one answer. The photo's own privacy stays
			// set aside (OWN_PRIVACY_META) across the move.
			$ids_in = implode( ',', array_fill( 0, count( $accepted ), '%d' ) );
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}mvs_album_items WHERE media_id IN ({$ids_in}) AND album_id <> %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $accepted, array( $album_id ) )
				)
			);

			// Record the album association on each item, then show them with the
			// album's privacy - the same rule set_privacy() re-applies when the
			// album's privacy later changes. Only ACCEPTED items: walking
			// the raw input would point a skipped id (missing, not audio for a playlist,
			// someone else's) at the album anyway.
			$repo->set_album_pointer_many( $accepted, $album_id );

			$this->apply_album_privacy( $album_id, $accepted );

			// $actor_id (above) may be a co-collaborator, not the album owner — kept
			// distinct from the author lookup so gamification adapters can award
			// the right user.

			// An import files thousands of photos; announcing each one would post
			// thousands of activity updates. Importers pass 'announce' => false.
			if ( ! isset( $args['announce'] ) || false !== $args['announce'] ) {
				/**
				 * Fires after media items are added to an album.
				 *
				 * @since 1.0.0
				 * @since 1.2.3 Added $actor_id as positional arg 2 — was previously
				 *              ($album_id, $media_ids, $added). The in-tree
				 *              ActivitySyncIntegration listener was updated in the
				 *              same change.
				 * @since 2.5.1 $media_ids holds only the ids the album accepted, not
				 *              the raw request.
				 *
				 * @param int   $album_id  Album post ID.
				 * @param int   $actor_id  User who added the items (may differ from
				 *                         album owner on co-collaborated albums).
				 * @param array $media_ids Media post IDs that were added.
				 * @param int   $added     Number of items successfully added.
				 */
				do_action( 'mvs_album_items_added', $album_id, $actor_id, $accepted, $added );
			}
		}

		return $added;
	}

	/**
	 * Remove a media item from an album.
	 *
	 * @param int $album_id Album post ID.
	 * @param int $media_id Media post ID.
	 * @return bool True if removed, false if not found.
	 */
	public function remove_item( int $album_id, int $media_id ): bool {
		$this->flush_request_cache();
		global $wpdb;

		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_album_items',
			array(
				'album_id' => $album_id,
				'media_id' => $media_id,
			),
			array( '%d', '%d' )
		);

		if ( $deleted > 0 ) {
			$this->release_items( $album_id, array( $media_id ) );

			/**
			 * Fires after media items are removed from an album.
			 *
			 * The counterpart of mvs_album_items_added, with the same arguments.
			 * Not fired when the item was not in the album.
			 *
			 * @since 2.8.0
			 *
			 * @param int   $album_id  Album post ID.
			 * @param int   $actor_id  User who removed the items.
			 * @param int[] $media_ids Media IDs that were removed.
			 * @param int   $removed   Number of items removed.
			 */
			do_action( 'mvs_album_items_removed', $album_id, get_current_user_id(), array( $media_id ), (int) $deleted );
		}

		return $deleted > 0;
	}

	/**
	 * Repoint items that have just left an album.
	 *
	 * The item's album pointer, mvs_media_index.album_id, is set by add_items(),
	 * and read by PrivacyService::effective_privacy_for_media() and the BuddyPress
	 * activity sync. Removing an item, or deleting the album, would otherwise
	 * drop only the mvs_album_items row, so the pointer would keep naming an
	 * album the item had left or that no longer existed: the item would go on
	 * inheriting that album's privacy and media_ids_in_album() would keep
	 * returning it. Items still in another album point at the one they joined most recently, the rest at 0.
	 *
	 * Call AFTER the mvs_album_items rows are gone. Photos out of every album
	 * get their own privacy back (restore_own_privacy()).
	 *
	 * @since 2.5.1
	 *
	 * @param int   $album_id  Album the items left.
	 * @param int[] $media_ids Items that left it.
	 * @return void
	 */
	private function release_items( int $album_id, array $media_ids ): void {
		unset( $album_id );
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Every photo that left, whatever its pointer said: the pointer is
		// recomputed from the membership table below, so a stale one heals
		// instead of blocking the restore (2.6.0).
		$media_ids = array_values( array_filter( array_map( 'intval', $media_ids ) ) );

		if ( empty( $media_ids ) ) {
			return;
		}

		global $wpdb;

		// One query for the remaining memberships of the whole set; ascending, so
		// the last row seen per item is its most recent album.
		$placeholders = implode( ',', array_fill( 0, count( $media_ids ), '%d' ) );
		$rows         = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT media_id, album_id FROM {$wpdb->prefix}mvs_album_items WHERE media_id IN ({$placeholders}) ORDER BY added_at ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$media_ids
			),
			ARRAY_A
		);

		$next = array_fill_keys( $media_ids, 0 );
		foreach ( (array) $rows as $row ) {
			$next[ (int) $row['media_id'] ] = (int) $row['album_id'];
		}

		$by_album = array();
		foreach ( $next as $mid => $next_album ) {
			$by_album[ (int) $next_album ][] = (int) $mid;
		}

		foreach ( $by_album as $next_album => $ids ) {
			$repo->set_album_pointer_many( $ids, $next_album );
			if ( $next_album > 0 ) {
				// Only reachable on data from before one-album-per-photo.
				$this->apply_album_privacy( $next_album, $ids );
			}
		}
		$homeless = $by_album[0] ?? array();

		// Out of every album: the photo's own privacy applies again.
		$this->restore_own_privacy( $homeless );
	}

	/**
	 * Reorder album items.
	 *
	 * @param int   $album_id Album post ID.
	 * @param int[] $order    Ordered array of media IDs.
	 */
	public function reorder( int $album_id, array $order ): void {
		$this->flush_request_cache();
		global $wpdb;

		$moved = 0;
		foreach ( $order as $position => $media_id ) {
			$moved += (int) $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'mvs_album_items',
				array( 'position' => (int) $position ),
				array(
					'album_id' => $album_id,
					'media_id' => (int) $media_id,
				),
				array( '%d' ),
				array( '%d', '%d' )
			);
		}

		if ( $moved > 0 ) {
			/**
			 * Fires after an album's items were put in a new order.
			 *
			 * Not fired when the order sent matches the stored one.
			 *
			 * @since 2.8.0
			 *
			 * @param int   $album_id  Album post ID.
			 * @param int   $actor_id  User who reordered the items.
			 * @param int[] $media_ids Media IDs in their new order.
			 */
			do_action( 'mvs_album_items_reordered', $album_id, get_current_user_id(), array_values( array_map( 'intval', $order ) ) );
		}
	}

	/**
	 * Post meta key storing the user-chosen cover media ID for an album.
	 * When unset, get_cover_url falls back to the first image item.
	 */
	const COVER_META_KEY = '_mvs_album_cover_media_id';

	/**
	 * Set the cover image for an album.
	 *
	 * @param int $album_id Album post ID.
	 * @param int $media_id Media post ID to use as cover. Pass 0 to clear.
	 * @return true|\WP_Error True on success, WP_Error with surfaced reason otherwise.
	 */
	public function set_cover( int $album_id, int $media_id ) {
		if ( $album_id <= 0 || 'mvs_album' !== get_post_type( $album_id ) ) {
			return new \WP_Error( 'mvs_album_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// 0 clears the pinned cover so get_cover_url falls back to first-image.
		if ( 0 === $media_id ) {
			delete_post_meta( $album_id, self::COVER_META_KEY );
			return true;
		}

		// Reject cover requests for media that doesn't exist at all.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new \WP_Error(
				'mvs_media_not_found',
				__( 'Media item not found.', 'wpmediaverse' ),
				array( 'status' => 404 )
			);
		}

		// Only image-type media makes sense as a cover. Validate before any mutation.
		$file_type = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_type' );
		if ( ! is_string( $file_type ) || 0 !== strpos( $file_type, 'image/' ) ) {
			return new \WP_Error(
				'mvs_cover_not_image',
				__( 'Cover image must be an image (not video or audio).', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		// If the media is not yet in this album, add it atomically. This removes
		// the client-side ordering dance (add_items before /cover) that caused
		// FAB and dashboard edit flows to 400 when choosing a new cover.
		if ( ! $this->is_item_in_album( $album_id, $media_id ) ) {
			// Choosing a cover must never publish a photo: joining a public album makes an item public, so a photo
			// that is not open to everyone is refused instead of being added on the way.
			$mvs_priv = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
			if ( 'public' === $this->get_privacy( $album_id ) && ! $mvs_priv->is_open_to_all( $media_id ) ) {
				return new \WP_Error(
					'mvs_cover_would_publish',
					__( 'That photo is not public. Add it to the album first, or make it public, then choose it as the cover.', 'wpmediaverse' ),
					array( 'status' => 409 )
				);
			}
			$this->add_items( $album_id, array( $media_id ) );
			if ( ! $this->is_item_in_album( $album_id, $media_id ) ) {
				return new \WP_Error(
					'mvs_cover_add_failed',
					__( 'Could not add the selected media to this album (the album type may not accept it).', 'wpmediaverse' ),
					array( 'status' => 409 )
				);
			}
		}

		update_post_meta( $album_id, self::COVER_META_KEY, $media_id );

		/**
		 * Fires after an album's cover image is explicitly set.
		 *
		 * @since 1.1.3
		 *
		 * @param int $album_id Album post ID.
		 * @param int $media_id Media ID now pinned as cover.
		 */
		do_action( 'mvs_album_cover_set', $album_id, $media_id );

		return true;
	}

	/**
	 * Get the resolved cover media ID for an album (pinned, falling back to first image).
	 *
	 * Use this when the caller wants the cover URL regardless of whether it
	 * was explicitly pinned (e.g. signed-URL routing for any album cover). For
	 * the explicit pinned-only value, use get_cover_media_id() instead.
	 *
	 * @param int $album_id Album post ID.
	 * @return int|null Media ID or null.
	 */
	public function get_resolved_cover_media_id( int $album_id ): ?int {
		return $this->get_first_image_item( $album_id );
	}

	/**
	 * Get the cover image URL for an album.
	 *
	 * Resolution order: pinned cover → first image item → first item of any
	 * type → null. Stale pinned meta is cleaned on read.
	 *
	 * @param int    $album_id Album post ID.
	 * @param string $size     Image size key (e.g. 'large', 'thumbnail').
	 * @return string|null Cover URL, or null when the album has no renderable media.
	 */
	public function get_cover_url( int $album_id, string $size = 'large' ): ?string {
		$pinned_id = (int) get_post_meta( $album_id, self::COVER_META_KEY, true );
		if ( $pinned_id && $this->is_item_in_album( $album_id, $pinned_id ) ) {
			// A cover is shown to everyone who sees the album, so it must be an item everyone may see: a private or
			// friends-only photo inside a public album stays out of the cover (the pin is kept, not deleted).
			if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->is_open_to_all( $pinned_id ) ) {
				$pinned_id = -1;
			} else {
				$url = $this->resolve_media_image_url( $pinned_id, $size );
				if ( $url ) {
					return $url;
				}
			}
		}

		if ( $pinned_id > 0 ) {
			delete_post_meta( $album_id, self::COVER_META_KEY );
		}

		$first_media_id = $this->get_first_image_item( $album_id );
		if ( $first_media_id ) {
			return $this->resolve_media_image_url( $first_media_id, $size );
		}

		return null;
	}

	/**
	 * Get the pinned cover media ID, or 0 if none/invalid.
	 *
	 * Returns the explicit pin only — never falls back to the first item.
	 * Use this when callers need to distinguish between an explicitly pinned
	 * cover and an auto-selected one (e.g. the edit modal highlighting the
	 * current cover thumbnail, the REST `cover_media_id` field consumed by
	 * the dashboard block). For the resolved cover (pinned or first item),
	 * use get_resolved_cover_media_id() instead.
	 *
	 * @param int $album_id Album post ID.
	 * @return int Media ID of the pinned cover, or 0 when no valid pin exists.
	 */
	public function get_cover_media_id( int $album_id ): int {
		$pinned_id = (int) get_post_meta( $album_id, self::COVER_META_KEY, true );
		if ( $pinned_id && $this->is_item_in_album( $album_id, $pinned_id ) ) {
			return $pinned_id;
		}
		return 0;
	}

	/**
	 * Resolve a single media ID to its thumbnail URL, with an image-file fallback.
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     Image size.
	 * @return string|null
	 */
	private function resolve_media_image_url( int $media_id, string $size ): ?string {
		$thumb = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_thumb_url( $media_id, $size );
		if ( $thumb ) {
			return $thumb;
		}

		// Fallback for image-type media: signed file URL passes the
		// .htaccess gate. A raw URL would 403.
		$file_type = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_type' );
		if ( is_string( $file_type ) && 0 === strpos( $file_type, 'image/' ) ) {
			$signed = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_url' );
			if ( '' !== $signed ) {
				return $signed;
			}
		}

		return null;
	}

	/**
	 * Check whether a given media ID is part of an album's items table.
	 *
	 * @param int $album_id Album post ID.
	 * @param int $media_id Media ID.
	 */
	private function is_item_in_album( int $album_id, int $media_id ): bool {
		if ( isset( $this->primed['member'][ $album_id . ':' . $media_id ] ) ) {
			return $this->primed['member'][ $album_id . ':' . $media_id ];
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_album_items WHERE album_id = %d AND media_id = %d",
				$album_id,
				$media_id
			)
		) > 0;
	}

	/**
	 * Get the first image-type media item in an album.
	 *
	 * Falls back to the first item of any type if no images exist.
	 *
	 * @param int $album_id Album post ID.
	 * @return int|null Media post ID or null.
	 */
	private function get_first_image_item( int $album_id ): ?int {
		if ( array_key_exists( $album_id, $this->primed['first'] ) ) {
			return $this->primed['first'][ $album_id ];
		}
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Prefer a real image.
		$rows = $repo->album_items(
			$album_id,
			array(
				'mime_like'   => 'image/%',
				'limit'       => 1,
				'open_to_all' => true,
			)
		);

		if ( ! empty( $rows[0]['media_id'] ) ) {
			return (int) $rows[0]['media_id'];
		}

		// Fallback when the album holds no image. It must still be something that
		// RENDERS as a cover: video and audio carry a poster, a document has
		// nothing to show, so a document picked here would be a broken thumbnail
		// on explore, the CPT archive, album REST and the BuddyPress tab. Hence
		// MEDIA, which is narrower than the MEDIA_LIBRARY default.
		$rows = $repo->album_items(
			$album_id,
			array(
				'types'       => \WPMediaVerse\Core\MediaTypes::MEDIA,
				'limit'       => 1,
				'open_to_all' => true,
			)
		);

		return empty( $rows[0]['media_id'] ) ? null : (int) $rows[0]['media_id'];
	}

	/**
	 * The album a photo belongs to, 0 for none.
	 *
	 * A photo is in at most one album (2.6.0); its album_id column is kept in
	 * step with the membership table on every add and remove. The one answer
	 * for privacy, activity and Pro.
	 *
	 * @since 2.6.2
	 *
	 * @param int $media_id Media id.
	 * @return int Album post id.
	 */
	public function album_of( int $media_id ): int {
		return $media_id > 0 ? (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'album_id' ) : 0;
	}

	/**
	 * The albums a media item belongs to.
	 *
	 * Exists so a consumer can tell somebody what deleting a photo is about to
	 * affect. Album membership is a fact about this join table, so answering it
	 * here keeps callers from querying mvs_album_items themselves.
	 *
	 * @param int $media_id Media id.
	 * @return int[] Album post ids, in album order.
	 */
	public function albums_for_media( int $media_id ): array {
		global $wpdb;

		if ( $media_id <= 0 ) {
			return array();
		}

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT album_id FROM {$wpdb->prefix}mvs_album_items WHERE media_id = %d ORDER BY album_id ASC",
				$media_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Delete all items for an album (cascade).
	 *
	 * @param int $album_id Album post ID.
	 * @return int Number of rows deleted.
	 */
	public function delete_all_items( int $album_id ): int {
		$this->flush_request_cache();
		global $wpdb;

		// Read the members before the rows go, then release them (see
		// release_items()): deleting an album must not leave its photos naming it
		// or wearing its privacy.
		$pointing = $this->member_ids( $album_id );

		$deleted = (int) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_album_items',
			array( 'album_id' => $album_id ),
			array( '%d' )
		);

		$this->release_items( $album_id, $pointing );

		return $deleted;
	}
}
