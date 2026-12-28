<?php
/**
 * Moderation service.
 *
 * Manages content moderation queue, approval workflows, and automated actions.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;


/**
 * Manages content moderation queue and approval workflows.
 */
class ModerationService {

	/**
	 * Moderation statuses.
	 *
	 * @var string
	 */
	const STATUS_PENDING  = 'pending';
	const STATUS_APPROVED = 'approved';
	const STATUS_FLAGGED  = 'flagged';
	const STATUS_REJECTED = 'rejected';

	/**
	 * AI service instance.
	 *
	 * @var AIService
	 */
	private $ai;

	/**
	 * Constructor.
	 *
	 * @param AIService $ai AI service.
	 */
	public function __construct( AIService $ai ) {
		$this->ai = $ai;
	}

	/**
	 * Initialize hooks.
	 */
	public function init(): void {
		add_action( 'mvs_media_flagged', array( $this, 'handle_flagged' ), 10, 2 );
	}

	/**
	 * Whether a new upload waits for a moderator before anybody else sees it.
	 *
	 * The one question every upload door asks, documents included.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $user_id    Uploading user ID.
	 * @param string $media_type image|video|audio|document.
	 * @param bool   $is_dm      Whether the file is sent in a chat.
	 * @return bool
	 */
	public static function holds_new_upload( int $user_id, string $media_type, bool $is_dm = false ): bool {
		/**
		 * Filter: hold new uploads for manual moderation before they go live.
		 *
		 * Default false - members publish immediately. A site running a curated
		 * community returns true to store the upload as draft +
		 * moderation_status=pending, where it appears in the moderation queue for
		 * a moderator to approve. Reactive moderation of reported content is
		 * separate and always available. WPMediaVerse Pro answers this from its
		 * "Approve uploads before they appear" setting.
		 *
		 * @since 1.6.0
		 * @since 2.8.3 Added $media_type and $is_dm.
		 *
		 * @param bool   $hold       Whether to hold the upload. Default false.
		 * @param int    $user_id    Uploading user ID.
		 * @param string $media_type image|video|audio|document.
		 * @param bool   $is_dm      Whether the file is sent in a chat.
		 */
		return (bool) apply_filters( 'mvs_hold_uploads_for_moderation', false, $user_id, $media_type, $is_dm );
	}

	/**
	 * Send an approved item back for approval when its file was replaced and new uploads wait for a moderator.
	 *
	 * The item stays published, so its links, posts and folders survive; only its author and moderators see it until
	 * it is approved again.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $media_id   Media ID.
	 * @param int    $user_id    Who replaced the file.
	 * @param string $media_type image|video|audio|document.
	 */
	public function recheck_replaced( int $media_id, int $user_id, string $media_type ): void {
		$log    = $this->get_log( $media_id );
		$status = $this->get_status( $media_id );
		// A hold() ends by itself with an approval, so a file changed meanwhile would come back unseen.
		$open  = self::STATUS_APPROVED === $status || ( self::STATUS_FLAGGED === $status && ! empty( end( $log )['by'] ) );
		$is_dm = 'dm' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'privacy' );
		if ( $open && self::holds_new_upload( $user_id, $media_type, $is_dm ) ) {
			$this->set_status( $media_id, self::STATUS_PENDING, $user_id );
		}
	}

	/**
	 * Get the moderation status for a media item.
	 *
	 * @param int $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @return string
	 */
	public function get_status( int $media_id ): string {
		$status = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'moderation_status' );
		return $status ? $status : self::STATUS_APPROVED;
	}

	/**
	 * Set the moderation status for a media item.
	 *
	 * @param int    $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @param string $status   One of the STATUS_* constants.
	 * @param int    $user_id  Moderator user ID (0 for automated).
	 * @param string $by       Plugin that holds the item, see hold(). Kept in the item's moderation log.
	 * @return bool
	 */
	public function set_status( int $media_id, string $status, int $user_id = 0, string $by = '' ): bool {
		$allowed = array( self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_FLAGGED, self::STATUS_REJECTED );
		if ( ! in_array( $status, $allowed, true ) ) {
			return false;
		}

		$old_status = $this->get_status( $media_id );
		$repo       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$repo->set( $media_id, 'moderation_status', $status );

		// A held upload is stored as draft plus pending. Approving it must also publish it: left as a draft every feed
		// and safety_refuses() kept hiding it from everyone but the owner and moderators.
		if ( self::STATUS_APPROVED === $status && self::STATUS_PENDING === $old_status && 'draft' === (string) $repo->get_raw( $media_id, 'status' ) ) {
			$repo->set( $media_id, 'status', 'publish' );
			$went_live = true;
		}

		// Log moderation action.
		$this->log_action( $media_id, $status, $user_id, $by );

		/**
		 * Fires when a media item's moderation status changes.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $media_id   Media ID (mvs_media_index PK, not a wp_posts ID).
		 * @param string $status     New status.
		 * @param string $old_status Previous status.
		 * @param int    $user_id    Moderator user ID (0 for automated).
		 */
		do_action( 'mvs_moderation_changed', $media_id, $status, $old_status, $user_id );

		if ( ! empty( $went_live ) ) {
			/**
			 * Fires when an upload that waited for approval is published for the first time.
			 *
			 * Whatever announces a new upload (an activity entry, a webhook, a copy to another account) skips a held
			 * one on mvs_media_uploaded and runs here instead.
			 *
			 * @since 2.8.3
			 *
			 * @param int $media_id Media ID.
			 */
			do_action( 'mvs_held_upload_published', $media_id );
		}

		return true;
	}

	/**
	 * Hold an approved item for review on behalf of another plugin, such as a photo whose post was hidden.
	 *
	 * Held is MediaVerse's own flagged state: only the author and moderators see the item, in every list and by link.
	 * release() puts it back exactly as it was. An item that is already held for another reason is left alone.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $media_id Media ID.
	 * @param string $by       Plugin slug.
	 * @return bool True when the item is now held by this plugin.
	 */
	public function hold( int $media_id, string $by ): bool {
		return self::STATUS_APPROVED === $this->get_status( $media_id )
			&& $this->set_status( $media_id, self::STATUS_FLAGGED, 0, $by );
	}

	/**
	 * End a hold() of the same plugin. Does nothing once anybody else decided on the item since.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $media_id Media ID.
	 * @param string $by       Plugin slug.
	 * @param int    $user_id  Moderator user ID (0 for automated).
	 * @return bool
	 */
	public function release( int $media_id, string $by, int $user_id = 0 ): bool {
		return $this->is_held_by( $media_id, $by ) && $this->set_status( $media_id, self::STATUS_APPROVED, $user_id );
	}

	/**
	 * Whether this plugin's hold() is what keeps the item back.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $media_id Media ID.
	 * @param string $by       Plugin slug.
	 * @return bool
	 */
	public function is_held_by( int $media_id, string $by ): bool {
		$log = $this->get_log( $media_id );

		return self::STATUS_FLAGGED === $this->get_status( $media_id ) && ( end( $log )['by'] ?? '' ) === $by;
	}

	/**
	 * Handle AI-flagged content.
	 *
	 * @param int   $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @param array $result   AI moderation result.
	 */
	public function handle_flagged( int $media_id, array $result ): void {
		$auto_action = get_option( 'mvs_moderation_auto_action', 'flag' );

		switch ( $auto_action ) {
			case 'delete':
				// Hard removal: purge the record AND every stored file (original
				// + variants) from local and the active cloud driver via the
				// shared delete funnel, so AI-flagged content cannot linger on
				// BunnyCDN/S3/R2. Irreversible by design.
				\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->delete_cascade( $media_id );
				break;

			case 'reject':
				// Media lives in mvs_media_index, not wp_posts — moderation state
				// is the moderation_status column; feed/list queries filter on it.
				$this->set_status( $media_id, self::STATUS_REJECTED );
				break;

			case 'hide':
			case 'flag':
			default:
				// "Hide until I review it". A flagged item is already hidden from
				// everyone but its author and moderators (PrivacyService), so
				// approving it puts it back exactly as the member left it. The
				// retired 'hide' value used to also force privacy to private,
				// which approve never undid - a false positive stayed private for
				// good. Sites that relied on that can restore it with the filter.
				$this->set_status( $media_id, self::STATUS_FLAGGED );

				/**
				 * Whether a stored 'hide' action also forces the media private.
				 *
				 * Default false since 2.6.0. Approving does not restore privacy.
				 *
				 * @since 2.6.0
				 *
				 * @param bool $sets_private Whether to set privacy to private.
				 * @param int  $media_id     Media ID.
				 */
				if ( 'hide' === $auto_action && apply_filters( 'mvs_moderation_hide_sets_private', false, $media_id ) ) {
					\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'privacy', 'private' );
				}
				break;
		}
	}

	/**
	 * Get items in the moderation queue.
	 *
	 * @param array $args {
	 *     Query arguments.
	 *
	 *     @type string $status   Filter by status. Default 'flagged'.
	 *     @type int    $per_page Items per page. Default 20.
	 *     @type int    $page     Page number. Default 1.
	 * }
	 * @return array{items: int[], total: int, pages: int} Items are mvs_media_index media IDs — NOT wp_posts IDs (the two id-spaces can collide). Resolve via MediaRepository, never get_post($media_id).
	 */
	public function get_queue( array $args = array() ): array {
		$defaults = array(
			'status'   => self::STATUS_FLAGGED,
			'per_page' => 20,
			'page'     => 1,
		);

		$args = wp_parse_args( $args, $defaults );

		$offset = ( $args['page'] - 1 ) * $args['per_page'];

		// Through the repository (Rule 7), and through a method that filters
		// NOTHING but the bucket — see MediaRepository::moderation_queue().
		$queue = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->moderation_queue( (string) $args['status'], (int) $args['per_page'], (int) $offset );

		$total = $queue['total'];
		$pages = $args['per_page'] > 0 ? (int) ceil( $total / $args['per_page'] ) : 1;

		return array(
			'items' => $queue['items'],
			'total' => $total,
			'pages' => $pages,
		);
	}

	/**
	 * Approve a media item.
	 *
	 * @param int $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @param int $user_id  Moderator user ID.
	 * @return bool
	 */
	public function approve( int $media_id, int $user_id ): bool {
		// Media lives in mvs_media_index; approval only clears the moderation
		// hold (moderation_status column) — it must not touch any wp_posts row.
		return $this->set_status( $media_id, self::STATUS_APPROVED, $user_id );
	}

	/**
	 * Reject a media item.
	 *
	 * @param int    $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @param int    $user_id  Moderator user ID.
	 * @param string $reason   Optional rejection reason.
	 * @return bool
	 */
	public function reject( int $media_id, int $user_id, string $reason = '' ): bool {
		$result = $this->set_status( $media_id, self::STATUS_REJECTED, $user_id );

		// Rejection hides media via the moderation_status filter in feed/list
		// queries — no wp_posts mutation. Only persist the optional reason.
		if ( $result && $reason ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'rejection_reason', sanitize_text_field( $reason ) );
		}

		return $result;
	}

	/**
	 * Log a moderation action.
	 *
	 * @param int    $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @param string $status   New status.
	 * @param int    $user_id  Moderator user ID (0 for automated).
	 * @param string $by       Plugin that holds the item, empty for none.
	 */
	private function log_action( int $media_id, string $status, int $user_id, string $by = '' ): void {
		$log   = $this->get_log( $media_id );
		$log[] = array(
			'status'  => $status,
			'user_id' => $user_id,
			'date'    => current_time( 'mysql', true ),
		) + ( '' !== $by ? array( 'by' => $by ) : array() );

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'moderation_log', $log );
	}

	/**
	 * Get moderation log for a media item.
	 *
	 * @param int $media_id Media ID (mvs_media_index PK, not a wp_posts ID).
	 * @return array
	 */
	public function get_log( int $media_id ): array {
		$log = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'moderation_log' );
		$log = is_string( $log ) ? json_decode( $log, true ) : $log; // The repository stores a list as JSON and returns the text.
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Everything waiting for a moderator: media flagged by AI or a threshold,
	 * media pending review, and member reports nobody has acted on.
	 *
	 * The one number for the menu badge and the Overview card, so they can
	 * no longer disagree (one counted flagged, the other pending). A member's
	 * report is the thing an owner most needs telling about, and it lives in
	 * its own table: counting media alone showed "0 Needs review" with five
	 * reports waiting.
	 *
	 * @since 2.6.1
	 *
	 * @param array $counts Counts from get_counts().
	 * @return int
	 */
	public static function needs_review( array $counts ): int {
		return (int) ( $counts['flagged'] ?? 0 ) + (int) ( $counts['pending'] ?? 0 ) + (int) ( $counts['reports'] ?? 0 );
	}

	/**
	 * Get queue counts: media by moderation status, plus pending member reports.
	 *
	 * @return array{pending: int, flagged: int, rejected: int, reports: int}
	 */
	public function get_counts(): array {
		$container = \WPMediaVerse\Core\Plugin::container();
		$media     = $container->get( 'media_repository' )->moderation_counts( array( 'pending', 'flagged', 'rejected' ) );

		return array(
			'pending'  => (int) ( $media['pending'] ?? 0 ),
			'flagged'  => (int) ( $media['flagged'] ?? 0 ),
			'rejected' => (int) ( $media['rejected'] ?? 0 ),
			'reports'  => (int) $container->get( 'reports' )->count_by_status( 'pending' ),
		);
	}
}
