<?php
/**
 * Privacy service.
 *
 * Handles media visibility checks based on privacy levels.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;


/**
 * Handles media visibility checks based on privacy levels.
 */
class PrivacyService {

	/**
	 * Which ID space a caller is asking about.
	 *
	 * `mvs_media_index.media_id` and `wp_posts.ID` are independent AUTO_INCREMENT
	 * sequences, so one integer can name BOTH a media item and an album. No
	 * inspection of the integer can say which the caller meant - both entities
	 * genuinely exist. So the caller says.
	 *
	 * AUTO keeps the old one-argument signature working and resolves media-first
	 * when the row is a real media row, which is the safe side of the ambiguity:
	 * serving a private file to a stranger is worse than an album owner being
	 * asked to use the album route.
	 *
	 * @since 2.4.2
	 */
	public const SPACE_AUTO  = 'auto';
	public const SPACE_MEDIA = 'media';
	public const SPACE_CPT   = 'cpt';

	/**
	 * Per-request cache for access check results.
	 *
	 * @var array<string, bool>
	 */
	private $cache = array();

	/**
	 * Leave the moderator's own access out of the answer. See can_view_as_member().
	 *
	 * @var bool
	 */
	private $as_member = false;

	/**
	 * May this user choose a media item's privacy level?
	 *
	 * One answer for every picker and every write path. Settings > General >
	 * "Allow Users to Set Privacy" promises that, when off, "all uploads use the
	 * Default Privacy Level" and "the privacy selector is hidden from users" -
	 * but only the upload surfaces read it, so a member could upload at the
	 * default and change the level one click later in Edit, in bulk, or through
	 * the REST update. Anyone who can manage MediaVerse settings keeps the
	 * control: moderating privacy is part of running the site.
	 *
	 * @since 2.5.1
	 *
	 * @param int $user_id User, or 0 for the current one.
	 * @return bool
	 */
	public static function user_may_choose_privacy( int $user_id = 0 ): bool {
		if ( (bool) get_option( 'mvs_allow_user_privacy', true ) ) {
			return true;
		}

		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		return $user_id > 0 && user_can( $user_id, 'manage_mvs_settings' );
	}

	/**
	 * The privacy levels this site will ACCEPT on a write.
	 *
	 * One list, asked by every write path. Without it, the update route
	 * `PUT /media/{id}` would store whatever string it is handed — `banana`
	 * included, which then fails closed in `check_access()`'s default arm and
	 * reads as private forever. A
	 * value the API accepts and never applies is worse than one it rejects
	 *
	 * Filterable rather than a hard enum because the vocabulary genuinely is
	 * extensible: `mvs_privacy_can_view` lets an extension answer for a level
	 * this class has never heard of. An extension that adds one must add it here
	 * too, or writes of it are refused at the edge — which is the intended
	 * failure, not an accident.
	 *
	 * @since 2.4.0
	 *
	 * @return string[]
	 */
	public static function supported_levels(): array {
		return array_values(
			array_unique(
				array_map(
					'strval',
					/**
					 * Filters the accepted privacy levels.
					 *
					 * An extension that adds a level must add it here too, or writes of that level are refused.
					 *
					 * @since 2.4.0
					 *
					 * @param string[] $levels Default: the built-in levels.
					 */
					(array) apply_filters(
						'mvs_privacy_levels',
						array( 'public', 'members', 'loggedin', 'followers', 'friends', 'group', 'space', 'private', 'dm', 'custom' )
					)
				)
			)
		);
	}

	/**
	 * WHICH DRIVE a new media item lands on: personal, or a Space.
	 *
	 * A client posting media into a Space answers `mvs_media_drive` with
	 * array( 'space', <id> ), and the row is stamped so `privacy = space`
	 * resolves through the drive bridge in `check_space()`. MediaVerse never
	 * queries `bn_*` — the bridge answers, the same seam documents use.
	 *
	 * AUTHORIZED HERE, not by the caller. A member must not file media into a
	 * Space they cannot write to, or it becomes readable by that Space's members.
	 * The binding is admitted only when the drive-access bridge grants
	 * `write`/`own` (the SAME gate documents use); anything else falls back to
	 * the personal drive.
	 *
	 * FROZEN CONTRACT (declared in Pro's
	 * DriveContract::FILTER_MEDIA_DRIVE):
	 * apply_filters( 'mvs_media_drive', array( 'user', 0 ), int $user_id, array $args )
	 * returns array( string $drive_type, int $drive_id ).
	 *
	 * @since 2.4.0
	 *
	 * @param int                  $user_id User doing the write.
	 * @param array<string, mixed> $args    Write args, passed to the filter unchanged.
	 * @return array{0:string, 1:int} Drive type and id; array( 'user', 0 ) when personal.
	 */
	public static function resolve_drive_for_user( int $user_id, array $args = array() ): array {
		/**
		 * Filters which drive a new media item is bound to.
		 *
		 * Frozen contract, mirrored in Pro's DriveContract::FILTER_MEDIA_DRIVE. The binding is kept
		 * only when the drive-access filter grants write or own; otherwise it is the personal drive.
		 *
		 * @since 2.4.0
		 *
		 * @param array $drive   array( string $drive_type, int $drive_id ). Default array( 'user', 0 ).
		 * @param int   $user_id Member doing the write.
		 * @param array $args    Write args.
		 */
		$drive = apply_filters( 'mvs_media_drive', array( 'user', 0 ), $user_id, $args );

		if ( ! is_array( $drive ) || ! isset( $drive[0] ) || 'user' === (string) $drive[0] ) {
			return array( 'user', 0 );
		}

		$type = (string) $drive[0];
		$id   = (int) ( $drive[1] ?? 0 );

		if ( $id <= 0 ) {
			return array( 'user', 0 );
		}

		$level = self::media_drive_access( $type, $id, $user_id );

		return in_array( $level, array( 'write', 'own' ), true ) ? array( $type, $id ) : array( 'user', 0 );
	}

	/**
	 * How much access a member has to a drive, for MEDIA.
	 *
	 * Media and documents are two different things a member can put on a drive,
	 * and one filter answering for both would leave a
	 * bridge no way to say "any space member may post a photo here" while keeping
	 * files behind the space's own Files switch, so a site owner's toggle could
	 * not mean what it says.
	 *
	 * The document filter is still asked first and its answer is the default,
	 * so a site that has not adopted the new one behaves exactly as it did.
	 *
	 * BOTH media gates route through here — placement in
	 * `resolve_drive_for_user()` and the read check in `check_space()`. That is
	 * the point of the method existing rather than the two lines being written
	 * twice: if placement said yes and the read gate asked a different question,
	 * a photo would be stored scoped to a space whose members then could not
	 * open it. That is the same shape as the leak BuddyNext closed in 4186355f,
	 * arrived at from the opposite direction.
	 *
	 * @since 2.4.0
	 *
	 * @param string $drive_type Drive type, e.g. `space`.
	 * @param int    $drive_id   Drive id.
	 * @param int    $user_id    User to test.
	 * @return string `none`, `read`, `write` or `own`.
	 */
	public static function media_drive_access( string $drive_type, int $drive_id, int $user_id ): string {
		/**
		 * What a viewer may do with a drive they do not personally own.
		 *
		 * The one filter a drive provider must answer (the BuddyNext bridge does for
		 * Space drives). Returns a level, not a bool: `none`, `read`, `write` or
		 * `own` (Pro's DriveContract::ACCESS_LEVELS).
		 *
		 * @since 2.4.0
		 *
		 * @param string $level      Default 'none'.
		 * @param string $drive_type Drive type.
		 * @param int    $drive_id   Drive ID.
		 * @param int    $user_id    Viewer.
		 */
		$level = (string) apply_filters( 'mvs_document_drive_access', 'none', $drive_type, $drive_id, $user_id );

		/**
		 * A member's access to a drive for MEDIA specifically.
		 *
		 * Answer this to let photos and videos follow a different rule from
		 * files — typically "any member of the space", while documents stay
		 * behind whatever the space's own files setting says.
		 *
		 * Defaults to the `mvs_document_drive_access` answer, so leaving this
		 * alone keeps today's behaviour exactly.
		 *
		 * @since 2.4.0
		 *
		 * @param string $level      Access from the document filter: none|read|write|own.
		 * @param string $drive_type Drive type, e.g. `space`.
		 * @param int    $drive_id   Drive id.
		 * @param int    $user_id    User being tested.
		 */
		return (string) apply_filters( 'mvs_media_drive_access', $level, $drive_type, $drive_id, $user_id );
	}

	/**
	 * Numeric restrictiveness of a privacy slug. Higher is more restrictive.
	 *
	 * Canonical home for this ordering. It grew up as a static on
	 * Integrations\BuddyPress\ActivitySyncIntegration, which meant general
	 * privacy logic lived inside a BuddyPress integration and was unavailable
	 * to anything that did not want to load BP. That static now delegates here.
	 *
	 * @since 2.3.0
	 *
	 * @param string $privacy Privacy slug.
	 * @return int 0 public, 20 members, 30 followers, 40 friends, 60 group, 80 private, 90 custom.
	 */
	public static function privacy_to_level( string $privacy ): int {
		switch ( $privacy ) {
			case '':
			case 'public':
				return 0;
			case 'members':
			case 'loggedin':
				// The legacy 'loggedin' level is the same audience as Members.
				return 20;
			case 'followers':
				return 30;
			case 'friends':
				return 40;
			case 'group':
			case 'space':
				// The same restriction as a BuddyPress group, because it is the
				// same shape of restriction: readable by a defined membership.
				// `group` stays BuddyPress-only and `space` is BuddyNext's — a
				// space id must never be written into `group_id` (plan §23.3).
				return 60;
			case 'private':
				return 80;
			case 'custom':
				return 90;
			default:
				/**
				 * Audience level of a privacy slug MediaVerse does not know (an
				 * extension's own level). Unknown is private, so a new level never
				 * opens a BuddyPress post to everyone.
				 *
				 * @since 2.6.2
				 *
				 * @param int    $level   Default 80 (private).
				 * @param string $privacy Privacy slug.
				 */
				return (int) apply_filters( 'mvs_privacy_level_value', 80, $privacy );
		}
	}

	/**
	 * Return whichever of two privacy slugs is more restrictive.
	 *
	 * @since 2.3.0
	 *
	 * @param string $a First slug.
	 * @param string $b Second slug.
	 * @return string The more restrictive slug.
	 */
	public static function more_restrictive( string $a, string $b ): string {
		return self::privacy_to_level( $a ) >= self::privacy_to_level( $b ) ? $a : $b;
	}

	/**
	 * Whether a moderator is let past an item's audience: one item, or every item (0).
	 *
	 * `moderate_mvs_media` alone says the member may work the moderation screens. Seeing what a member kept private is a
	 * second question, so the item id goes along with the capability and a community plugin can answer it per item
	 * (`user_has_cap`, third argument). A role that simply holds the capability sees everything, as before.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id  Member.
	 * @param int $media_id Media ID, 0 to ask about every item (lists, albums).
	 * @return bool
	 */
	public static function staff_sees( int $user_id, int $media_id = 0 ): bool {
		return $user_id > 0 && ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'moderate_mvs_media', $media_id ) );
	}

	/**
	 * Whether a member may take an album or collection down: its owner, or a moderator who can see it.
	 *
	 * The delete routes, their can_delete flags and every Delete button ask here.
	 *
	 * @since 2.8.3
	 *
	 * @param int $post_id Album or collection id.
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function may_remove_space( int $post_id, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		return (int) get_post_field( 'post_author', $post_id ) === $user_id
			|| ( user_can( $user_id, 'moderate_mvs_media' )
				&& \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $post_id, $user_id, self::SPACE_CPT ) );
	}

	/**
	 * Run a WP_Query for albums or collections, keeping only the ones the viewer
	 * may see in a list.
	 *
	 * The rule lives in SQL so found_posts and pagination count only visible
	 * rows. Privacy is the post meta both CPTs share
	 * (AlbumService::PRIVACY_META): public for everyone, members-level for any
	 * logged-in viewer, followers- and friends-only for the author's followers
	 * and friends, anything else only for its author. Moderators see all.
	 * wp_posts.post_author is the authoritative author; the index author on
	 * album rows is unreliable, which is why can_view() is not used per row.
	 *
	 * Every album or collection list goes through here (the /album/ archive
	 * and the BuddyPress albums tab must not list private albums).
	 *
	 * @since 2.6.1
	 *
	 * @param array $args    WP_Query arguments.
	 * @param int   $user_id Viewer ID, 0 for a visitor.
	 * @return \WP_Query
	 */
	public static function query_listable_spaces( array $args, int $user_id ): \WP_Query {
		global $wpdb;

		if ( self::staff_sees( $user_id ) ) {
			return new \WP_Query( $args );
		}

		if ( $user_id ) {
			// Followers- and friends-only albums for their audience, from the same
			// follow and friendship answers can_view() uses.
			$in        = static function ( array $ids ): string {
				return $ids ? implode( ',', array_map( 'intval', $ids ) ) : '0';
			};
			$following = \WPMediaVerse\Core\Plugin::container()->get( 'follows' )->get_following_ids( $user_id );
			$fragment  = $wpdb->prepare(
				"( mvpriv.meta_value IS NULL OR mvpriv.meta_value IN ( 'public', 'members', 'loggedin' ) OR {$wpdb->posts}.post_author = %d"
				. " OR ( mvpriv.meta_value = 'followers' AND {$wpdb->posts}.post_author IN ( " . $in( $following ) . ' ) )'
				. " OR ( mvpriv.meta_value = 'friends' AND {$wpdb->posts}.post_author IN ( " . $in( self::friend_ids( $user_id ) ) . ' ) ) )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id
			);
		} else {
			$fragment = "( mvpriv.meta_value IS NULL OR mvpriv.meta_value = 'public' )";
		}

		// A member hidden from this viewer (a block either way, a shadow ban) has no albums here either.
		list( $hidden_sql, $hidden_ids ) = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->hidden_authors_clause( $wpdb->posts, $user_id );
		if ( '' !== $hidden_sql ) {
			$fragment .= ' AND ' . $wpdb->prepare( $hidden_sql, ...$hidden_ids ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
		}

		$join_cb  = static function ( $join ) use ( $wpdb ) {
			return $join . $wpdb->prepare(
				" LEFT JOIN {$wpdb->postmeta} mvpriv ON mvpriv.post_id = {$wpdb->posts}.ID AND mvpriv.meta_key = %s ", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				AlbumService::PRIVACY_META
			);
		};
		$where_cb = static function ( $where ) use ( $fragment ) {
			return $where . " AND {$fragment}";
		};

		add_filter( 'posts_join', $join_cb );
		add_filter( 'posts_where', $where_cb );
		$query = new \WP_Query( $args );
		remove_filter( 'posts_join', $join_cb );
		remove_filter( 'posts_where', $where_cb );

		return $query;
	}

	/**
	 * Effective privacy for a media item in an album.
	 *
	 * Since 2.6.0 the album decides: adding an item, or changing the album,
	 * writes the album's level into the item's privacy (its own choice is kept
	 * for when it leaves), so a private photo in a public album shows as public.
	 * The clamp to a non-public album below only guards rows written before
	 * that rule; for them it can only tighten.
	 *
	 * @since 2.3.0
	 *
	 * @param int $media_id Media ID.
	 * @return string Privacy slug.
	 */
	public static function effective_privacy_for_media( int $media_id ): string {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		$media_privacy = (string) $repo->get( $media_id, 'privacy' );
		if ( '' === $media_privacy ) {
			$media_privacy = 'public';
		}

		$album_id = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->album_of( $media_id );
		if ( $album_id <= 0 ) {
			return $media_privacy;
		}

		// Album privacy is a property of the album post, not of any media row.
		// Reading mvs_media_index at media_id = <album post ID> would, on a
		// colliding ID, return an unrelated PHOTO's privacy and clamp this
		// item against it.
		$album_privacy = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( $album_id );
		if ( '' === $album_privacy || 'public' === $album_privacy ) {
			return $media_privacy;
		}

		return self::more_restrictive( $album_privacy, $media_privacy );
	}

	/**
	 * Check if a user can view a media item.
	 *
	 * @param int $media_id Media post ID.
	 * @param int $user_id  User ID (0 for anonymous).
	 * @return bool
	 */
	public function can_view( int $media_id, int $user_id = 0, string $space = self::SPACE_AUTO ): bool {
		$cache_key = "{$media_id}:{$user_id}:{$space}";

		if ( isset( $this->cache[ $cache_key ] ) ) {
			return $this->cache[ $cache_key ];
		}

		$result = $this->check_access( $media_id, $user_id, $space );

		$this->cache[ $cache_key ] = $result;

		return $result;
	}

	/**
	 * Whether the member could open this item without a moderator's access: what can_view() says to everyone else.
	 *
	 * @since 2.8.3
	 *
	 * @param int $media_id Media ID.
	 * @param int $user_id  Member.
	 * @return bool
	 */
	public function can_view_as_member( int $media_id, int $user_id ): bool {
		$plain            = new self();
		$plain->as_member = true;

		return $plain->can_view( $media_id, $user_id, self::SPACE_MEDIA );
	}

	/**
	 * May this member take part in an item they can see: react, comment, save or share it?
	 *
	 * The one base answer. ReactionService::can_react() and CommentService::can_comment() start from it, saving and
	 * sharing ask it directly, and the buttons follow it. Taking something back (a reaction, a saved item) is never asked.
	 *
	 * @since 2.8.3
	 *
	 * @param int $media_id Media ID.
	 * @param int $user_id  Member, 0 for a visitor.
	 * @return bool
	 */
	public static function can_take_part( int $media_id, int $user_id ): bool {
		/**
		 * Filters whether a member may react to, comment on, save or share an item they can see.
		 *
		 * For a host plugin with members who may look but not take part, such as a moderator who opens a private
		 * photo only to review a report. `mvs_can_react` and `mvs_can_comment` narrow their own action further.
		 *
		 * @since 2.8.3
		 *
		 * @param bool $can      Default true.
		 * @param int  $media_id Media ID.
		 * @param int  $user_id  Member, 0 for a visitor.
		 */
		return (bool) apply_filters( 'mvs_can_take_part', true, $media_id, $user_id );
	}

	/**
	 * Which kind of thing an ID is: an album or collection post, or a media row.
	 *
	 * @param int    $media_id Media, album or collection ID.
	 * @param string $space    ID space the caller holds, one of the SPACE_* constants.
	 * @return bool|null True for an album or collection, false for media, null when it is neither.
	 */
	private function is_cpt_id( int $media_id, string $space ): ?bool {
		// Albums and collections are CPTs; media lives in mvs_media_index. Since
		// 2.4.0 those are two clean ID spaces — a CPT never writes an index row — so
		// the post type is authoritative and cheap to trust.
		//
		// This replaces a media_type sniff that read the index row and, when
		// media_type was empty, treated the ID as a CPT. It could not survive a
		// collision: where an album's post ID lands on a real photo, media_type is
		// 'image', so the album would be access-checked as that photo — resolving to
		// the PHOTO's owner and the PHOTO's privacy. The album's owner would be
		// denied their own album and an unrelated member granted it. The post type
		// fixes the root cause, not the symptom.
		$repo          = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$allowed_types = array( 'mvs_album', 'mvs_collection' );

		// Is there a REAL media row here? A typed index row is media. The
		// predicate is a non-empty media_type, not MediaTypes::is_known():
		// `is_known()` tests ALL, which deliberately omits `legacy_document`,
		// and the row that first demonstrated this bug was exactly that
		// (index-first resolution,
		$in_index = $repo->exists( $media_id );
		$typed    = $in_index && '' !== (string) $repo->get( $media_id, 'media_type' );

		// get_post_type() is a wp_posts read, and this ran once per tile in a
		// grid (2.5.1). Ask only when the answer can still change the outcome:
		// a 'cpt' caller always needs it, and so does an untyped row. A TYPED
		// index row is media whatever wp_posts says - see $is_media below -
		// and a 'media' caller never consults the post at all.
		$mvs_needs_post_type = self::SPACE_CPT === $space
			|| ! ( $typed || ( self::SPACE_MEDIA === $space && $in_index ) );
		$post_type           = $mvs_needs_post_type ? get_post_type( $media_id ) : '';
		$is_cpt              = (bool) $post_type && in_array( $post_type, $allowed_types, true );

		// The typed test decides the COLLISION only. An untyped index row is
		// still a media row - insert() does not default media_type, so rows
		// legitimately carry '' - and demanding a type here made can_view()
		// stricter than the code it replaced, denying an owner their own media.
		$is_media = $in_index && ( ! $is_cpt || $typed );

		if ( self::SPACE_CPT === $space ) {
			// The caller holds a post and says so. Never consult the index -
			// a colliding photo must not decide an album's visibility.
			if ( ! $is_cpt ) {
				return null;
			}
			return true;
		}
		if ( self::SPACE_MEDIA === $space ) {
			if ( ! $in_index ) {
				return null;
			}
			return false;
		}

		// Legacy one-argument callers. Media wins the collision: post-type
		// first is what served a private photo because a published album
		// shared its integer; media_type-first alone is what
		// denied an album owner their own album. Neither is
		// right for both, so AUTO takes the side where the failure is a
		// refusal rather than a leak, and the CPT callers below say 'cpt'.
		if ( $is_media ) {
			return false;
		}
		return $is_cpt ? true : null;
	}

	/**
	 * Perform the actual access check.
	 *
	 * @param int $media_id Media post ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	private function check_access( int $media_id, int $user_id, string $space = self::SPACE_AUTO ): bool {
		$repo          = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$allowed_types = array( 'mvs_album', 'mvs_collection' );
		$treat_as_cpt  = $this->is_cpt_id( $media_id, $space );
		if ( null === $treat_as_cpt ) {
			return false;
		}
		// Media has none, whatever post shares its integer.
		$post_type = $treat_as_cpt ? get_post_type( $media_id ) : '';

		if ( $treat_as_cpt ) {
			$author_id = (int) get_post_field( 'post_author', $media_id );
		} else {
			$author_id = $repo->get_author( $media_id );
		}

		// Media, albums and collections of a member paused for deletion are hidden from everyone but them and the
		// site's moderators.
		if ( $author_id !== $user_id && \WPMediaVerse\Services\AccountDeletionService::is_paused( $author_id ) && ! user_can( $user_id, 'moderate_mvs_media' ) ) {
			return false;
		}

		// Owners and admins always have access.
		if ( $user_id && ( $author_id === $user_id || ( ! $this->as_member && self::staff_sees( $user_id, $treat_as_cpt ? 0 : $media_id ) ) ) ) {
			return true;
		}

		// An album that is not published (trashed, draft, pending) is withdrawn. Core already 404s its permalink; this
		// is the one place the block, the shortcode, both REST routes, the BuddyPress tabs and the album page ask, so
		// none of them keeps serving a public album an admin has taken down. Its owner and moderators (above) can still
		// reach it. Albums are always created as published; a collection can be stored private, so it is not covered.
		if ( $treat_as_cpt && 'mvs_album' === $post_type && 'publish' !== get_post_status( $media_id ) ) {
			return false;
		}

		// A block removes access to the blocked member's media, in BOTH
		// directions. It belongs here rather than in each caller: every read
		// path - the permalink, the REST single item, the profile grid, the
		// lightbox, thumbnails and downloads - resolves through can_view(), so
		// one guard covers them all. Before this the only block handling was a
		// list filter in MediaController, which hid a blocked member from the
		// blocker's LISTS while leaving every direct URL open: a blocked member
		// could still open the blocker's media page, see it on their profile
		// and fetch it from the API. docs/website/features/user-blocking.md
		// promises the opposite.
		//
		// ONE-DIRECTIONAL for a single item, by design: the person who was
		// blocked loses access to the blocker's media, while the blocker can
		// still open a direct link to theirs. Lists hide both ways through
		// can_list() (docs/website/features/user-blocking.md). is_blocked(
		// author, viewer ) asks exactly the single-item question,
		// and reusing ReportService avoids a third hand-rolled mvs_blocks
		// query - which is how FollowService and MediaController already
		// ended up with two different ones.
		//
		// Above the mvs_privacy_can_view filter deliberately: a safety decision
		// must not be re-granted by a filter that only knows about privacy.
		if ( $this->safety_refuses(
			$media_id,
			$user_id,
			array(
				'author_id' => $author_id,
				'is_media'  => ! in_array( $post_type, $allowed_types, true ),
			)
		) ) {
			return false;
		}

		$is_post_object = $post_type && in_array( $post_type, $allowed_types, true );
		if ( $is_post_object ) {
			$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( $media_id );
		} else {
			$privacy = (string) $repo->get( $media_id, 'privacy' );
		}
		if ( ! $privacy ) {
			$privacy = 'public';
		}

		/**
		 * Filter the privacy access check result.
		 *
		 * Return a non-null boolean to short-circuit the built-in check.
		 *
		 * Fires for MEDIA only (an mvs_media_index id), never for an album or
		 * collection post: every listener reads the id as media, and the two
		 * id sequences collide, so an album check would otherwise be answered from an
		 * unrelated photo's row (an inherit-privacy flag, a competition entry).
		 *
		 * @since 1.0.0
		 *
		 * @param bool|null $result   Access result. Null to use default logic.
		 * @param int       $media_id Media ID (mvs_media_index).
		 * @param int       $user_id  User ID.
		 * @param string    $privacy  Privacy level.
		 */
		$filtered = $is_post_object ? null : apply_filters( 'mvs_privacy_can_view', null, $media_id, $user_id, $privacy );
		if ( null !== $filtered ) {
			return (bool) $filtered;
		}

		// DM grant: media shared into a direct-message conversation must be
		// viewable by that conversation's participants regardless of the media's
		// own privacy — otherwise the recipient's thumbnail AND download both
		// fail ("We couldn't find that media"). Consulted only for restrictive
		// levels (public/members/loggedin already resolve below) and only when
		// the messaging engine is loaded. Owner/admin were granted earlier.
		if ( ! $is_post_object && $user_id > 0 && in_array( $privacy, self::DM_GRANT_LEVELS, true ) && $this->received_in_chat( $user_id, $media_id ) ) {
			return true;
		}

		switch ( $privacy ) {
			case 'public':
				return true;

			case 'members':
			case 'loggedin':
				return $user_id > 0;

			case 'friends':
				return $this->check_friends( $author_id, $user_id );

			case 'followers':
				return $this->check_followers( $author_id, $user_id );

			case 'group':
				return $this->check_group( $media_id, $user_id );

			case 'space':
				return $this->check_space( $media_id, $user_id );

			case 'private':
				// Owner/admin already handled above.
				return false;

			case 'dm':
				// Conversation-scoped media (DM attachments). Owner/admin were
				// granted above; the DM grant above admits the conversation's
				// participants. Everyone else is denied — these never appear on
				// any public surface, activity feed, or wall.
				return false;

			case 'custom':
				return $this->check_custom( $media_id, $user_id );

			default:
				return false;
		}
	}

	/**
	 * Check BuddyPress friendship. Falls back to private if BP inactive.
	 *
	 * @param int $owner_id Media owner user ID.
	 * @param int $user_id  Requesting user ID.
	 * @return bool
	 */
	private function check_friends( int $owner_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}

		return self::are_friends( $owner_id, $user_id );
	}

	/**
	 * Translate another plugin's privacy word into a MediaVerse level.
	 *
	 * The single place a community plugin's vocabulary (a post's "followers",
	 * "connections", "space members") becomes a level MediaVerse enforces.
	 * Unknown words become `private`: failing closed hides a post, failing open
	 * would publish it.
	 *
	 * @since 2.6.2
	 *
	 * @param string               $value      The other plugin's privacy word.
	 * @param string               $vocabulary Who is asking, e.g. 'buddynext' (passed to the filter).
	 * @param array<string, mixed> $context Optional details, e.g. `space_id`.
	 * @return string A MediaVerse privacy slug.
	 */
	public static function map_external_privacy( string $value, string $vocabulary = '', array $context = array() ): string {
		$value = sanitize_key( $value );
		$map   = array(
			'public'        => 'public',
			'everyone'      => 'public',
			'members'       => 'members',
			'loggedin'      => 'members',
			'logged_in'     => 'members',
			'followers'     => 'followers',
			'friends'       => 'friends',
			'connections'   => 'friends',
			'space'         => 'space',
			'space_members' => 'space',
			'group'         => 'group',
			'group_members' => 'group',
			'private'       => 'private',
			'only_me'       => 'private',
			'onlyme'        => 'private',
		);

		/**
		 * Filters the vocabulary map from another plugin's privacy words to MediaVerse levels.
		 *
		 * @since 2.6.2
		 *
		 * @param array<string,string> $map        Their word => MediaVerse slug.
		 * @param string               $vocabulary Who is asking.
		 * @param array                $context    Caller details.
		 */
		$map = (array) apply_filters( 'mvs_external_privacy_map', $map, $vocabulary, $context );

		$slug = isset( $map[ $value ] ) ? (string) $map[ $value ] : 'private';

		/**
		 * Filters the MediaVerse level chosen for one external privacy word.
		 *
		 * @since 2.6.2
		 *
		 * @param string $slug       MediaVerse slug (unknown words map to 'private').
		 * @param string $value      Their word.
		 * @param string $vocabulary Who is asking.
		 * @param array  $context    Caller details.
		 */
		return (string) apply_filters( 'mvs_map_external_privacy', $slug, $value, $vocabulary, $context );
	}

	/**
	 * Whether a safety rule keeps this viewer from an item, whatever its privacy.
	 *
	 * A block (the author blocked the viewer) refuses the viewer. For media, so
	 * does moderation (flagged, rejected or pending) and, unless the caller says
	 * otherwise, an unpublished status. Owners and moderators are never refused.
	 * Every read path asks this, Pro documents included, so no privacy grant can
	 * open what safety closed.
	 *
	 * @since 2.6.2
	 *
	 * @param int                  $media_id Item id.
	 * @param int                  $user_id  Viewer, 0 for a visitor.
	 * @param array<string, mixed> $args {
	 *     Optional. Values the caller already holds, so no row is read.
	 *
	 *     @type int    $author_id         Author id.
	 *     @type string $moderation_status Row moderation status.
	 *     @type string $status            Row status.
	 *     @type bool   $is_media          False for an album or collection. Default true.
	 *     @type bool   $check_status      False to allow unpublished rows (a trashed
	 *                                     document its editors may restore). Default true.
	 * }
	 * @return bool True when the viewer is refused.
	 */
	public function safety_refuses( int $media_id, int $user_id, array $args = array() ): bool {
		$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$is_media  = $args['is_media'] ?? true;
		$author_id = isset( $args['author_id'] ) ? (int) $args['author_id'] : (int) $repo->get_author( $media_id );

		if ( $user_id > 0 && ( $author_id === $user_id || ( ! $this->as_member && self::staff_sees( $user_id, $is_media ? $media_id : 0 ) ) ) ) {
			return false;
		}

		$refuses = false;
		if ( $user_id > 0 && $author_id > 0 ) {
			$container = \WPMediaVerse\Core\Plugin::container();
			$refuses   = $container->has( 'reports' ) && $container->get( 'reports' )->is_blocked( $author_id, $user_id );
		}
		if ( ! $refuses && $is_media ) {
			$moderation = (string) ( $args['moderation_status'] ?? $repo->get( $media_id, 'moderation_status' ) );
			$refuses    = in_array( $moderation, array( 'flagged', 'rejected', 'pending' ), true );
			if ( ! $refuses && ( $args['check_status'] ?? true ) ) {
				$status  = (string) ( $args['status'] ?? $repo->get( $media_id, 'status' ) );
				$refuses = '' !== $status && 'publish' !== $status;
				if ( 'story' === $status ) {
					/**
					 * Filters whether a story-status item is viewable right now.
					 *
					 * A story-only upload is stored with status 'story' so every
					 * listing that reads 'publish' hides it. The plugin that owns
					 * stories answers true while the story is live; privacy rules
					 * still apply after this. Owners and moderators never reach it.
					 *
					 * @since 2.8.2
					 *
					 * @param bool $viewable  Whether the story is viewable. Default false.
					 * @param int  $media_id  Item id.
					 * @param int  $viewer_id Viewer, 0 for a visitor.
					 */
					$refuses = ! apply_filters( 'mvs_story_status_viewable', false, $media_id, $user_id );
				}
			}
		}

		/**
		 * Filters whether a safety rule (block, moderation, unpublished) refuses a viewer.
		 *
		 * Runs before any privacy decision. Return true to refuse for a reason
		 * of your own, false to lift one (for example a reviewer role).
		 *
		 * @since 2.6.2
		 *
		 * @param bool  $refuses  Whether the viewer is refused.
		 * @param int   $media_id Item id.
		 * @param int   $user_id  Viewer.
		 * @param array $args     The caller's arguments (see safety_refuses()).
		 */
		return (bool) apply_filters( 'mvs_safety_refuses', $refuses, $media_id, $user_id, $args );
	}

	/**
	 * Whether two members are friends, for the `friends` privacy level.
	 *
	 * The one answer every check, list and count uses. BuddyPress friendships
	 * answer by default; a community plugin with its own connections answers
	 * through the filter.
	 *
	 * @since 2.6.2
	 *
	 * @param int $user_a A member.
	 * @param int $user_b Another member.
	 * @return bool
	 */
	public static function are_friends( int $user_a, int $user_b ): bool {
		if ( $user_a <= 0 || $user_b <= 0 || $user_a === $user_b ) {
			return false;
		}
		$default = function_exists( 'friends_check_friendship' ) && friends_check_friendship( $user_a, $user_b );

		/**
		 * Filters whether two members are friends for MediaVerse privacy.
		 *
		 * @since 2.6.2
		 *
		 * @param bool $are_friends Default answer (BuddyPress friendship).
		 * @param int  $user_a      A member.
		 * @param int  $user_b      Another member.
		 */
		return (bool) apply_filters( 'mvs_are_friends', $default, $user_a, $user_b );
	}

	/**
	 * Ids of a member's friends, for lists that filter by the `friends` level.
	 *
	 * Must agree with are_friends(); a plugin that filters one filters both.
	 *
	 * @since 2.6.2
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	public static function friend_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$default = function_exists( 'friends_get_friend_user_ids' ) ? (array) friends_get_friend_user_ids( $user_id ) : array();

		/**
		 * Filters a member's friend ids for MediaVerse privacy lists.
		 *
		 * @since 2.6.2
		 *
		 * @param int[] $friend_ids Default ids (BuddyPress friends).
		 * @param int   $user_id    Member.
		 */
		$ids = (array) apply_filters( 'mvs_friend_ids', $default, $user_id );
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * SQL that keeps a row whose numeric privacy level the viewer may see.
	 *
	 * The level form of can_view(), for stores that keep a level rather than a
	 * media row (BuddyPress activity). Same audience per level: public to
	 * everyone; Members to any signed-in member; Followers to the author's
	 * followers; Friends to the author's friends; Group to members of the group
	 * named by `group_expr`; anything stricter to the author only. The author
	 * always sees their own; moderators see everything; a block hides the
	 * author either way, as in can_list().
	 *
	 * @since 2.6.2
	 *
	 * @param string                $level_expr  SQL expression holding the level (NULL or '' = public).
	 * @param string                $author_expr SQL expression holding the author id.
	 * @param int                   $viewer_id   Viewer, 0 for a visitor.
	 * @param array<string, string> $args Optional `group_expr`: SQL expression for the row's group id.
	 * @return string SQL condition (no leading AND), values already escaped.
	 */
	public function level_audience_sql( string $level_expr, string $author_expr, int $viewer_id, array $args = array() ): string {
		$level  = "CAST(COALESCE(NULLIF({$level_expr}, ''), '0') AS UNSIGNED)";
		$public = "{$level} <= 0";

		if ( self::staff_sees( $viewer_id ) ) {
			$sql = '1 = 1';
		} elseif ( $viewer_id <= 0 ) {
			$sql = $public;
		} else {
			$in    = static function ( array $ids ): string {
				return $ids ? implode( ',', array_map( 'intval', $ids ) ) : '0';
			};
			$parts = array(
				$public,
				"{$author_expr} = " . (int) $viewer_id,
				"{$level} = " . self::privacy_to_level( 'members' ),
				"( {$level} = " . self::privacy_to_level( 'followers' ) . " AND {$author_expr} IN ( " . $in( \WPMediaVerse\Core\Plugin::container()->get( 'follows' )->get_following_ids( $viewer_id ) ) . ' ) )',
				"( {$level} = " . self::privacy_to_level( 'friends' ) . " AND {$author_expr} IN ( " . $in( self::friend_ids( $viewer_id ) ) . ' ) )',
			);
			if ( ! empty( $args['group_expr'] ) && function_exists( 'groups_get_user_groups' ) ) {
				$groups  = (array) ( groups_get_user_groups( $viewer_id )['groups'] ?? array() );
				$parts[] = "( {$level} = " . self::privacy_to_level( 'group' ) . " AND {$args['group_expr']} IN ( " . $in( $groups ) . ' ) )';
			}
			$sql = '( ' . implode( ' OR ', $parts ) . ' )';
		}

		if ( '1 = 1' !== $sql ) {
			$blocked = \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer_id );
			if ( $blocked ) {
				$sql .= " AND {$author_expr} NOT IN ( " . implode( ',', array_map( 'intval', $blocked ) ) . ' )';
			}
		}

		/**
		 * Filters the SQL that decides which leveled rows a viewer may see.
		 *
		 * @since 2.6.2
		 *
		 * @param string $sql     SQL condition.
		 * @param array  $context level_expr, author_expr, viewer_id, args.
		 */
		return (string) apply_filters(
			'mvs_privacy_level_audience_sql',
			$sql,
			array(
				'level_expr'  => $level_expr,
				'author_expr' => $author_expr,
				'viewer_id'   => $viewer_id,
				'args'        => $args,
			)
		);
	}

	/**
	 * Check that the viewer follows the media owner.
	 *
	 * Asks FollowService, MediaVerse's own follow graph, so it needs no other
	 * plugin. Before this case existed a `followers` item fell through to the
	 * default deny and hid the item from the owner's own followers.
	 *
	 * @param int $owner_id Media owner user ID.
	 * @param int $user_id  Requesting user ID.
	 * @return bool
	 */
	private function check_followers( int $owner_id, int $user_id ): bool {
		if ( ! $user_id || ! $owner_id ) {
			return false;
		}

		return \WPMediaVerse\Core\Plugin::container()->get( 'follows' )->is_following( $user_id, $owner_id );
	}

	/**
	 * Check BuddyPress group membership. Falls back to private if BP inactive.
	 *
	 * @param int $media_id Media post ID.
	 * @param int $user_id  Requesting user ID.
	 * @return bool
	 */
	private function check_group( int $media_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}

		if ( ! function_exists( 'groups_is_user_member' ) ) {
			// BuddyPress not active — fall back to private.
			return false;
		}

		$group_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'group_id' );
		if ( ! $group_id ) {
			return false;
		}

		return groups_is_user_member( $user_id, $group_id );
	}

	/**
	 * Check membership of the space this media lives on.
	 *
	 * NOT a second authority. It asks the frozen drive filter — the same one
	 * `GET /drives` and every document gate ask — so a space's library and its
	 * privacy cannot answer differently for the same viewer. MediaVerse still
	 * never queries `bn_*`; the bridge answers.
	 *
	 * The drive columns are the source, never `group_id`: those are BuddyPress's,
	 * they die with BuddyPress, and an importer would read a space id there as a
	 * BP group (plan §23.3 anti-pattern 1).
	 *
	 * Falls back to private when nothing answers, which is what an unbridged site
	 * should do with a privacy level it cannot evaluate.
	 *
	 * A signed-out visitor is asked about too, not refused up front. Whether a
	 * space is readable by visitors is the space's rule (an open space is), and
	 * refusing here made photos disagree with documents on the same drive: the
	 * post showed in Explore and the photo did not.
	 *
	 * @since 2.4.0
	 *
	 * @param int $media_id Media id.
	 * @param int $user_id  Requesting user, 0 for a signed-out visitor.
	 * @return bool
	 */
	private function check_space( int $media_id, int $user_id ): bool {
		$repo       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$drive_type = (string) $repo->get( $media_id, 'drive_type' );
		$drive_id   = (int) $repo->get( $media_id, 'drive_id' );

		if ( 'user' === $drive_type || $drive_id <= 0 ) {
			// Not on a team drive at all — nothing to be a member of.
			return false;
		}

		// Same resolver as placement — see media_drive_access(). A read gate that
		// asked a different question from the write gate would accept media onto
		// a drive whose members then could not open it.
		return 'none' !== self::media_drive_access( $drive_type, $drive_id, $user_id );
	}

	/**
	 * Check custom user ID access list.
	 *
	 * @param int $media_id Media post ID.
	 * @param int $user_id  Requesting user ID.
	 * @return bool
	 */
	private function check_custom( int $media_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}

		return in_array( $user_id, self::custom_access_ids( $media_id ), true );
	}

	/**
	 * The people a "Specific People" item is shared with.
	 *
	 * Stored as JSON meta: read back from the database it is a string, from the same
	 * request's cache an array. Every reader goes through here so both read the same.
	 *
	 * @since 2.8.2
	 *
	 * @param int $media_id Media ID.
	 * @return int[] User IDs.
	 */
	public static function custom_access_ids( int $media_id ): array {
		$raw = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'custom_access' );
		$ids = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * The people a write shares a "Specific People" item with, or a refusal when it names nobody: saved without a
	 * list, the item would open for its owner only.
	 *
	 * @since 2.8.2
	 *
	 * @param mixed $people User IDs as sent (custom_users).
	 * @return int[]|\WP_Error Members that exist, or a 400 error.
	 */
	public static function people_to_save( $people ) {
		$ids = array_filter( array_map( 'absint', (array) $people ) );
		$ids = $ids ? get_users(
			array(
				'include' => $ids,
				'fields'  => 'ID',
			)
		) : array();

		return $ids ? array_map( 'intval', $ids ) : new \WP_Error(
			'mvs_privacy_people_required',
			__( 'Choose at least one person to share this with.', 'wpmediaverse' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Store who a "Specific People" item is shared with; any other level clears the list.
	 *
	 * Every privacy writer calls this beside the level it saves.
	 *
	 * @since 2.8.2
	 *
	 * @param int        $media_id Media ID.
	 * @param string     $privacy  Privacy slug being saved.
	 * @param int[]|null $people   User IDs from people_to_save(); null keeps the stored list.
	 */
	public static function save_people( int $media_id, string $privacy, ?array $people = null ): void {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		if ( 'custom' !== $privacy ) {
			if ( self::custom_access_ids( $media_id ) ) {
				$repo->delete( $media_id, 'custom_access' );
			}
		} elseif ( $people ) {
			$repo->set( $media_id, 'custom_access', array_values( $people ) );
		}
	}

	/**
	 * Clear the per-request cache.
	 */
	public function flush_cache(): void {
		$this->cache         = array();
		$this->blocked_cache = array();
		$this->received_memo = array();
	}

	/**
	 * Privacy levels a direct-message share can open to its recipients.
	 *
	 * @since 2.8.0
	 */
	private const DM_GRANT_LEVELS = array( 'private', 'dm', 'friends', 'followers', 'group', 'space', 'custom' );

	/**
	 * "Did this viewer receive this media in a chat", loaded by prime_grants().
	 *
	 * @var array<string,bool>
	 */
	private $received_memo = array();

	/**
	 * Whether the owner shared this media with the viewer in a chat; answered
	 * from prime_grants() when the list was primed.
	 *
	 * @param int $user_id  Viewer.
	 * @param int $media_id Media id.
	 * @return bool
	 */
	private function received_in_chat( int $user_id, int $media_id ): bool {
		if ( isset( $this->received_memo[ "{$user_id}:{$media_id}" ] ) ) {
			return $this->received_memo[ "{$user_id}:{$media_id}" ];
		}
		$container = \WPMediaVerse\Core\Plugin::container();
		return $container->has( 'messaging' ) && $container->get( 'messaging' )->user_received_media( $user_id, $media_id );
	}

	/**
	 * Load, one query each, the grants can_view() would otherwise look up once
	 * per item: the chat share here, and anything an extension grants through
	 * `mvs_privacy_can_view` (Pro's competition entries) via the
	 * `mvs_privacy_prime_grants` action. Call before checking a list; the
	 * answers stay identical, only the query count changes.
	 *
	 * @since 2.8.0
	 *
	 * @param int[] $media_ids Media ids about to be checked (already prefetched).
	 * @param int   $viewer_id Viewer (0 = visitor).
	 */
	public function prime_grants( array $media_ids, int $viewer_id ): void {
		if ( self::staff_sees( $viewer_id ) ) {
			return;
		}
		$repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$hidden = array();
		$dm     = array();
		foreach ( array_unique( array_map( 'intval', $media_ids ) ) as $id ) {
			$privacy = (string) $repo->get( $id, 'privacy' );
			if ( '' === $privacy || 'public' === $privacy || ( $viewer_id > 0 && $repo->get_author( $id ) === $viewer_id ) ) {
				continue;
			}
			$hidden[] = $id;
			if ( $viewer_id > 0 && in_array( $privacy, self::DM_GRANT_LEVELS, true ) && ! isset( $this->received_memo[ "{$viewer_id}:{$id}" ] ) ) {
				$dm[] = $id;
			}
		}
		if ( ! $hidden ) {
			return;
		}

		$container = \WPMediaVerse\Core\Plugin::container();
		if ( $dm && $container->has( 'messaging' ) ) {
			$received = $container->get( 'messaging' )->received_media_ids( $viewer_id, $dm );
			foreach ( $dm as $id ) {
				$this->received_memo[ "{$viewer_id}:{$id}" ] = in_array( $id, $received, true );
			}
		}

		/**
		 * Load per-item privacy grants for a list in one query.
		 *
		 * Fired before a list of non-public media is checked through can_view(),
		 * so a `mvs_privacy_can_view` listener can answer the whole list from one
		 * query instead of one per item.
		 *
		 * @since 2.8.0
		 *
		 * @param int[] $media_ids Non-public media ids the viewer does not own.
		 * @param int   $viewer_id Viewer (0 = visitor).
		 */
		do_action( 'mvs_privacy_prime_grants', $hidden, $viewer_id );
	}

	/**
	 * Either-way block lists, keyed by viewer, for can_list().
	 *
	 * @var array<int,int[]>
	 */
	private $blocked_cache = array();

	/**
	 * Apply a requested privacy to one item, by the library's rules.
	 *
	 * The one rule for every privacy change (REST, bulk, Pro, cron, WP-CLI and
	 * other plugins): an item in an album keeps showing with the album's privacy
	 * and keeps the choice for when it leaves; a chat file keeps its conversation
	 * privacy (the repository refuses the change). It needs no signed-in user,
	 * so background jobs call it directly; the caller checks permission.
	 *
	 * @since 2.6.2
	 *
	 * @param int        $media_id Media ID (the caller has checked permission).
	 * @param string     $privacy  Requested privacy slug.
	 * @param int[]|null $people   For 'custom': who it is shared with, from people_to_save().
	 * @return string 'updated', 'album' (the album decides) or 'kept'.
	 */
	public function apply_requested_privacy( int $media_id, string $privacy, ?array $people = null ): string {
		/**
		 * Filters a requested privacy change before core applies it.
		 *
		 * Return another level to change it, or '' to refuse the change.
		 *
		 * @since 2.6.2
		 *
		 * @param string $privacy  Requested privacy slug.
		 * @param int    $media_id Media ID.
		 */
		$privacy = (string) apply_filters( 'mvs_requested_privacy', $privacy, $media_id );
		if ( '' === $privacy ) {
			return 'kept';
		}

		if ( \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->keep_own_privacy_if_in_album( $media_id, $privacy ) ) {
			self::save_people( $media_id, $privacy, $people );
			return 'album';
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$repo->set( $media_id, 'privacy', $privacy );

		if ( (string) $repo->get( $media_id, 'privacy' ) !== $privacy ) {
			return 'kept';
		}
		self::save_people( $media_id, $privacy, $people );

		return 'updated';
	}

	/**
	 * Whether anyone may see this item: public, published AND approved.
	 *
	 * The ONE answer to "is this item open to all". Storage asks it before putting a file on a CDN and the URL layer
	 * asks it before handing out a plain file link; lists use the matching SQL (member_privacy_clause plus the
	 * approved filter). A held, rejected or flagged item and anything narrower than public is not open to all.
	 *
	 * @since 2.7.1
	 *
	 * @param int $media_id Media ID.
	 * @return bool
	 */
	public function is_open_to_all( int $media_id ): bool {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		return 'public' === (string) $repo->get_raw( $media_id, 'privacy' )
			&& 'publish' === (string) $repo->get_raw( $media_id, 'status' )
			&& 'approved' === (string) $repo->get_raw( $media_id, 'moderation_status' );
	}

	/**
	 * Whether the item may be listed for a viewer.
	 *
	 * @since 2.6.0
	 *
	 * @param int $media_id  Media ID.
	 * @param int $viewer_id Viewer user ID (0 = visitor).
	 * @return bool
	 */
	public function can_list( int $media_id, int $viewer_id ): bool {
		if ( ! $this->can_view( $media_id, $viewer_id ) ) {
			return false;
		}

		if ( ! isset( $this->blocked_cache[ $viewer_id ] ) ) {
			$this->blocked_cache[ $viewer_id ] = \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer_id );
		}

		return ! $this->blocked_cache[ $viewer_id ]
			|| ! in_array( (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( $media_id ), $this->blocked_cache[ $viewer_id ], true );
	}
}
