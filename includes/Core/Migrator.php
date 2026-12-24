<?php
/**
 * Database migrator.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Version-based database migrator.
 */
class Migrator {

	/**
	 * Name of the lock that keeps a second request from running the steps.
	 */
	const LOCK_NAME = 'mvs_migrator';

	const CURRENT_VERSION = 52;

	/**
	 * Tables older versions created that no current version does. Uninstall
	 * drops them too, for a site deleted before its upgrade ran.
	 *
	 * @since 2.6.0
	 */
	const RETIRED_TABLES = array( 'mvs_access_rules' );

	/**
	 * Option recording how far the v29 drive backfill has progressed.
	 *
	 * The backfill touches every row in the media index, so it runs in bounded
	 * batches across requests rather than in one ALTER-sized transaction. This
	 * holds the highest media_id already stamped; absent means "not started",
	 * and the sentinel below means "finished".
	 *
	 * @since 2.4.0
	 * @var string
	 */
	const DRIVE_BACKFILL_OPTION = 'mvs_drive_backfill_cursor';

	/**
	 * Cron hook that advances the v29 drive backfill.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	const DRIVE_BACKFILL_HOOK = 'mvs_backfill_drive_columns';

	/**
	 * Seconds from the upgrade to the first drive backfill batch.
	 */
	private const DRIVE_BACKFILL_FIRST_DELAY = 30;

	/**
	 * Seconds between drive backfill batches.
	 */
	private const DRIVE_BACKFILL_NEXT_DELAY = 60;

	/**
	 * Seconds a migration lock holds before another request may take it over.
	 */
	private const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Rows stamped per backfill batch.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	const DRIVE_BACKFILL_BATCH = 2000;
	const VERSION_OPTION       = 'mvs_db_version';

	/**
	 * Every table this plugin creates, without the prefix.
	 *
	 * THE SINGLE SOURCE for "what belongs to WPMediaVerse". `uninstall.php` kept
	 * its own hardcoded copy and had drifted to 10 of 22: uninstalling left
	 * the whole messaging stack behind — conversations, messages, participants,
	 * reactions — plus notifications, follows, blocks, activity, reports and
	 * transactions, with their rows intact. On this development site that was
	 * 366 rows of transactions and 56 follows surviving a delete.
	 *
	 * A list is only a source of truth if something checks it, so
	 * `UninstallCoverageTest` runs the migrator on a clean database and asserts
	 * the tables that appear are exactly the tables named here. Add a table
	 * without listing it and that test fails rather than a customer finding it
	 * years later.
	 *
	 * @since 2.4.0
	 *
	 * @return string[] Unprefixed table names.
	 */
	public static function tables(): array {
		return array(
			'mvs_access_grants',
			'mvs_activity',
			'mvs_album_items',
			'mvs_blocks',
			'mvs_bp_activity_media',
			'mvs_conversation_participants',
			'mvs_conversations',
			'mvs_device_tokens',
			'mvs_error_log',
			'mvs_favorites',
			'mvs_follows',
			'mvs_media_index',
			'mvs_media_meta',
			'mvs_media_spaces',
			'mvs_media_stats',
			'mvs_media_views',
			'mvs_mentions',
			'mvs_message_reactions',
			'mvs_messages',
			'mvs_notifications',
			'mvs_reactions',
			'mvs_reports',
			'mvs_transactions',
		);
	}

	/**
	 * Transient that spaces the admin-side table check to once a day.
	 */
	const SCHEMA_RECHECK_TRANSIENT = 'mvs_schema_recheck';

	/**
	 * One-time steps that apply an owner-facing choice, skipped when a repair
	 * re-runs the migrations (see rebuild_schema()): v45 takes the moderator caps off
	 * Editors, and a repair must not take back a re-grant the owner made since. v49 turns on two
	 * upload types, and a repair must not turn them back on after the owner saved them off.
	 */
	const NOT_ON_REPAIR = array( 45, 49 );

	/**
	 * Run pending migrations on this request, and check for missing tables once a day on an admin request.
	 *
	 * @since 2.7.0
	 */
	public static function boot(): void {
		( new self() )->run();
		add_action( 'admin_init', array( self::class, 'maybe_repair' ) );
	}

	/**
	 * At most once a day, on an admin request: recreate any table that has gone missing.
	 *
	 * The version option alone cannot see a table dropped after it was written (a partial restore, a host
	 * clean-up, a data wipe that kept the options): the migrator then skips, and every upload fails.
	 *
	 * @since 2.7.0
	 */
	public static function maybe_repair(): void {
		if ( get_transient( self::SCHEMA_RECHECK_TRANSIENT ) ) {
			return;
		}
		// A repair that dies half way (a timeout) is tried again in ten minutes; one that finishes holds the
		// next check for a day. A repair that could not take the lock clears the transient itself.
		set_transient( self::SCHEMA_RECHECK_TRANSIENT, 1, self::LOCK_TTL );
		( new self() )->repair_missing_tables();
		if ( get_transient( self::SCHEMA_RECHECK_TRANSIENT ) ) {
			set_transient( self::SCHEMA_RECHECK_TRANSIENT, 1, DAY_IN_SECONDS );
		}
	}

	/**
	 * Recreate missing tables by re-running the migrations from the start.
	 *
	 * The migrations are idempotent (each table is created, then altered, by the steps it is listed in), so
	 * running them again rebuilds a dropped table with every later column and index, and leaves the rest as they
	 * are. One query when nothing is missing.
	 *
	 * @since 2.7.0
	 *
	 * @return string[] The tables that were missing (unprefixed).
	 */
	public function repair_missing_tables(): array {
		global $wpdb;

		$have = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'mvs_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$have = array_map( static fn( $t ) => substr( (string) $t, strlen( $wpdb->prefix ) ), $have );

		$missing = array_values( array_diff( self::tables(), $have ) );
		if ( $missing ) {
			$this->rebuild_schema();
		}

		return $missing;
	}

	/**
	 * Re-run every step except the owner-choice ones, without touching the stored version.
	 *
	 * The repair used to reset the version to 0 and call run(), so for as long as it was under way the stored
	 * version read 0 to every request: any other request could take the lock and run every step, the owner-choice
	 * ones included, and a repair cut short left the version below 45 so the next ordinary request ran v45 and took
	 * back an Editor moderation grant the owner had made. The version is left at what it is, so a repair is only a
	 * rebuild: it cannot start a second upgrade, and nothing it does is remembered between requests.
	 */
	private function rebuild_schema(): void {
		if ( ! self::acquire_lock( self::LOCK_NAME ) ) {
			// Another runner holds it: look again on the next admin request instead of in a day.
			delete_transient( self::SCHEMA_RECHECK_TRANSIENT );
			return;
		}

		try {
			for ( $v = 1; $v <= self::CURRENT_VERSION; $v++ ) {
				$method = "migrate_to_{$v}";
				if ( method_exists( $this, $method ) && ! in_array( $v, self::NOT_ON_REPAIR, true ) ) {
					$this->$method();
				}
			}
		} finally {
			\WP_Upgrader::release_lock( self::LOCK_NAME );
		}
	}

	/**
	 * The schema version this run started from; 0 on a fresh install, -1 outside run() (a repair is never a fresh
	 * install). Steps ask this, because the stored version moves on after every step.
	 *
	 * @var int
	 */
	private $started_from = -1;

	/**
	 * Run pending migrations.
	 */
	public function run(): void {
		$installed_version  = (int) get_option( self::VERSION_OPTION, 0 );
		$this->started_from = $installed_version;

		if ( $installed_version >= self::CURRENT_VERSION ) {
			return;
		}

		// One runner at a time: right after an update every request arrives here.
		// Core's upgrader lock is an INSERT IGNORE, so only one request wins it,
		// and a lock older than 10 minutes (a request that died) is taken over.
		if ( ! self::acquire_lock( self::LOCK_NAME ) ) {
			return;
		}

		try {
			// A one-click update fires no activation hook; rows a runner failed while files were swapped come back too.
			set_transient( Activator::REQUEUE_TRANSIENT, 1, WEEK_IN_SECONDS );
			for ( $v = $installed_version + 1; $v <= self::CURRENT_VERSION; $v++ ) {
				$method = "migrate_to_{$v}";
				if ( method_exists( $this, $method ) ) {
					$this->$method();
				}
				// Saved per step, so a timeout resumes at the next one instead of
				// re-running every step from the start.
				update_option( self::VERSION_OPTION, $v );
			}
		} finally {
			\WP_Upgrader::release_lock( self::LOCK_NAME );
		}
	}

	/**
	 * Take a migration lock through core's upgrader lock.
	 *
	 * @since 2.6.2
	 *
	 * @param string $name Lock name (stored as the option "{$name}.lock").
	 * @return bool Whether this request holds the lock.
	 */
	public static function acquire_lock( string $name ): bool {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		return \WP_Upgrader::create_lock( $name, self::LOCK_TTL );
	}

	/**
	 * Migration v45 - a plain WordPress Editor stops being a media moderator.
	 *
	 * @since 2.7.0
	 */
	private function migrate_to_45(): void {
		\WPMediaVerse\Capabilities\MediaCapabilities::strip_editor_moderation();
	}

	/**
	 * Migration v46 - close pending reports whose media was deleted before reports closed on delete.
	 *
	 * Data only, batched in the background (ReportRepository::sweep_orphans); a re-run finds nothing to close.
	 *
	 * @since 2.7.0
	 */
	private function migrate_to_46(): void {
		Jobs::when_ready( array( \WPMediaVerse\Repository\ReportRepository::class, 'queue_sweep' ) );
	}

	/**
	 * Migration v47 - move Free's pending background jobs into the one 'mvs' group.
	 *
	 * Before 2.7.0 Free queued into 'wpmediaverse'. Only Free's own hooks move (Deactivator::JOB_HOOKS), so an older
	 * Pro that still looks up its jobs by group keeps finding them. Finished rows stay where they are and age out
	 * through Action Scheduler's own retention.
	 *
	 * @since 2.7.0
	 */
	private function migrate_to_47(): void {
		Jobs::when_ready(
			static function (): void {
				Jobs::adopt_pending( Deactivator::JOB_HOOKS );
			}
		);
	}

	/**
	 * Migration v48 - the daily and hourly events become one daily maintenance job.
	 *
	 * Removes the old `mvs_prune_logs`, `mvs_purge_old_views` and `mvs_process_account_deletions` events (WP-Cron,
	 * and Action Scheduler where a cron bridge moved them) and arms Maintenance::HOOK. The hook names keep their
	 * listeners; only the scheduling changes.
	 *
	 * @since 2.8.0
	 */
	private function migrate_to_48(): void {
		foreach ( array( 'mvs_prune_logs', 'mvs_purge_old_views', \WPMediaVerse\Services\AccountDeletionService::CRON_HOOK ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
		Jobs::when_ready(
			static function (): void {
				Jobs::cancel_pending( array( 'mvs_prune_logs', 'mvs_purge_old_views', \WPMediaVerse\Services\AccountDeletionService::CRON_HOOK ) );
			}
		);
		Maintenance::request_arm();
	}

	/**
	 * Allowed upload types as 2.7.x stored them by default, before HEIC and M4A joined the list.
	 */
	const PRE_280_FILE_TYPES = 'image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,audio/mpeg,audio/ogg';

	/**
	 * Migration v49 - an upgraded site still on the old default list gets HEIC and M4A.
	 *
	 * Only a list that is exactly the 2.7.x default changes; a list the owner customised stays as it is.
	 *
	 * @since 2.8.0
	 */
	private function migrate_to_49(): void {
		if ( self::PRE_280_FILE_TYPES === get_option( 'mvs_allowed_file_types' ) ) {
			update_option( 'mvs_allowed_file_types', SettingsHelper::DEFAULT_ALLOWED_FILE_TYPES );
		}
	}

	/**
	 * Migration v50 - repair stored media comment counts left stale before 2.8.2.
	 *
	 * Data only, batched in the background (CommentService::recount_job); a re-run writes only rows still wrong.
	 *
	 * @since 2.8.2
	 */
	private function migrate_to_50(): void {
		Jobs::when_ready( array( \WPMediaVerse\Social\CommentService::class, 'queue_recount' ) );
	}

	/**
	 * v52 - statistics rows left behind by deleted media go, and stored category names are checked against the
	 * categories in the background.
	 *
	 * @since 2.8.2
	 */
	private function migrate_to_52(): void {
		( new \WPMediaVerse\Repository\MediaRepository() )->delete_rows_without_media( 'mvs_media_stats' );
		Jobs::when_ready( array( \WPMediaVerse\Taxonomies\StoredTermNames::class, 'queue_repair' ) );
	}

	/**
	 * v51 — the device-token table gains a nullable `app_id` (owner yes, 2026-12-20).
	 *
	 * The name of the app the device belongs to (`mediaverse`, `buddynext`, ...), so a member with two of our apps
	 * is never pushed the same event twice (owner decision 8). Existing rows keep NULL and keep receiving pushes,
	 * so no token is lost. dbDelta only adds the column and key.
	 *
	 * @since 2.8.2
	 */
	private function migrate_to_51(): void {
		global $wpdb;

		$prefix          = $wpdb->prefix;
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$prefix}mvs_device_tokens (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				platform varchar(20) NOT NULL,
				token varchar(255) NOT NULL,
				app_id varchar(36) DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY user_id (user_id),
				KEY user_app (user_id,app_id)
			) {$charset_collate};"
		);
	}

	/**
	 * Migration v2 — add manage_mvs_access capability for monetization.
	 */
	private function migrate_to_2(): void {
		\WPMediaVerse\Capabilities\MediaCapabilities::add_caps();
	}

	/**
	 * Migration v4 — reports, blocks, activity tables.
	 *
	 * @since 1.1.0
	 */
	private function migrate_to_4(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// 12. Reports.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_reports (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				reporter_id bigint(20) unsigned NOT NULL,
				target_type varchar(20) NOT NULL,
				target_id bigint(20) unsigned NOT NULL,
				reason varchar(50) NOT NULL,
				details text,
				status varchar(20) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY reporter_target (reporter_id, target_type, target_id),
				KEY target (target_type, target_id),
				KEY status (status),
				KEY status_created (status, created_at)
			) {$charset_collate};"
		);

		// 13. Blocks.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_blocks (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				blocker_id bigint(20) unsigned NOT NULL,
				blocked_id bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY blocker_blocked (blocker_id, blocked_id),
				KEY blocked_id (blocked_id)
			) {$charset_collate};"
		);

		// 14. Activity feed.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_activity (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				type varchar(50) NOT NULL,
				media_id bigint(20) unsigned NOT NULL DEFAULT 0,
				album_id bigint(20) unsigned NOT NULL DEFAULT 0,
				content text,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY user_date (user_id, created_at),
				KEY type_date (type, created_at),
				KEY created_at (created_at),
				KEY media_id (media_id)
			) {$charset_collate};"
		);
	}

	/**
	 * Migration v3 — social foundation tables (follows, notifications).
	 *
	 * @since 1.1.0
	 */
	private function migrate_to_3(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// 10. Follows.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_follows (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				follower_id bigint(20) unsigned NOT NULL,
				following_id bigint(20) unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY follower_following (follower_id, following_id),
				KEY following_id (following_id),
				KEY status (status),
				KEY follower_created (follower_id, created_at),
				KEY following_created (following_id, created_at)
			) {$charset_collate};"
		);

		// 11. Notifications.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_notifications (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				type varchar(50) NOT NULL,
				actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
				media_id bigint(20) unsigned NOT NULL DEFAULT 0,
				comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
				read_at datetime DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY user_unread (user_id, read_at),
				KEY user_date (user_id, created_at),
				KEY media_id (media_id),
				KEY actor_id (actor_id)
			) {$charset_collate};"
		);
	}

	/**
	 * Migration v1 — create all 9 custom tables.
	 */
	private function migrate_to_1(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// 1. Reactions.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_reactions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				media_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				reaction_type enum('like','love','haha','wow','sad','angry') NOT NULL DEFAULT 'like',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY media_user (media_id, user_id),
				KEY user_id (user_id)
			) {$charset_collate};"
		);

		// 2. Favorites.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_favorites (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				media_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				collection_id bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY media_user (media_id, user_id),
				KEY user_id (user_id),
				KEY collection_id (collection_id),
				KEY user_created (user_id, created_at)
			) {$charset_collate};"
		);

		// 3. Media views.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_media_views (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				media_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned DEFAULT NULL,
				ip_hash varchar(64) NOT NULL DEFAULT '',
				event_type enum('view','download') NOT NULL DEFAULT 'view',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY media_user_date (media_id, user_id, created_at),
				KEY created_at (created_at),
				KEY user_id (user_id)
			) {$charset_collate};"
		);

		// 4. Media stats (aggregate).
		dbDelta(
			"CREATE TABLE {$prefix}mvs_media_stats (
				media_id bigint(20) unsigned NOT NULL,
				views bigint(20) unsigned NOT NULL DEFAULT 0,
				downloads bigint(20) unsigned NOT NULL DEFAULT 0,
				reactions bigint(20) unsigned NOT NULL DEFAULT 0,
				comments bigint(20) unsigned NOT NULL DEFAULT 0,
				shares bigint(20) unsigned NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (media_id)
			) {$charset_collate};"
		);

		// 6. Access grants.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_access_grants (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				media_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				granted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				expires_at datetime DEFAULT NULL,
				revoked_at datetime DEFAULT NULL,
				source varchar(100) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY media_user (media_id, user_id),
				KEY user_id (user_id)
			) {$charset_collate};"
		);

		// 7. Mentions.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_mentions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				media_id bigint(20) unsigned NOT NULL,
				mentioned_user_id bigint(20) unsigned NOT NULL,
				context varchar(50) NOT NULL DEFAULT 'description',
				comment_id bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY media_id (media_id),
				KEY mentioned_user_id (mentioned_user_id)
			) {$charset_collate};"
		);

		// 8. Album items.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_album_items (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				album_id bigint(20) unsigned NOT NULL,
				media_id bigint(20) unsigned NOT NULL,
				position int(11) unsigned NOT NULL DEFAULT 0,
				added_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY album_media (album_id, media_id),
				KEY album_position (album_id, position),
				KEY media_id (media_id)
			) {$charset_collate};"
		);

		// 9. Media index — authoritative media record (no CPT dependency).
		//
		// No comment_count: it was written by the rtMedia importer and read by
		// nothing, so it could only ever go stale. Comment totals are counted
		// from wp_comments at read time. Existing installs keep the column
		// (dbDelta never drops one, and an ALTER on a large index table is not
		// worth a dead column).
		//
		// Keep comments OUT of the SQL string: dbDelta() reads every line of a
		// CREATE TABLE as a column definition, so the "-- ..." lines that used
		// to sit here became five failing `ALTER TABLE ... ADD COLUMN --`
		// queries on every existing site's upgrade (shipped in 2.5.1).
		dbDelta(
			"CREATE TABLE {$prefix}mvs_media_index (
				media_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				title varchar(255) NOT NULL DEFAULT '',
				slug varchar(255) NOT NULL DEFAULT '',
				description longtext,
				post_author bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'publish',
				media_type varchar(20) NOT NULL DEFAULT '',
				privacy varchar(20) NOT NULL DEFAULT 'public',
				moderation_status varchar(20) NOT NULL DEFAULT 'approved',
				file_url text,
				file_path text,
				file_type varchar(100) DEFAULT '',
				file_size bigint(20) unsigned NOT NULL DEFAULT 0,
				file_hash varchar(64) DEFAULT '',
				width int(11) unsigned DEFAULT NULL,
				height int(11) unsigned DEFAULT NULL,
				duration decimal(10,2) DEFAULT NULL,
				album_id bigint(20) unsigned NOT NULL DEFAULT 0,
				view_count bigint(20) unsigned NOT NULL DEFAULT 0,
				reaction_count bigint(20) unsigned NOT NULL DEFAULT 0,
				is_featured tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime DEFAULT NULL,
				PRIMARY KEY  (media_id),
				UNIQUE KEY slug (slug),
				KEY moderation_privacy_date (moderation_status, privacy, created_at),
				KEY author_date (post_author, created_at),
				KEY type_date (media_type, created_at),
				KEY status_date (status, created_at),
				KEY album_id (album_id),
				KEY file_hash (file_hash),
				KEY rank_scan (status, moderation_status, privacy, post_author, reaction_count, created_at)
			) {$charset_collate};"
		);
	}

	/**
	 * Migration v5 — error log table + report unique constraint.
	 *
	 * @since 1.2.0
	 */
	private function migrate_to_5(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Error log table for centralized logging.
		dbDelta(
			"CREATE TABLE {$prefix}mvs_error_log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				level varchar(10) NOT NULL DEFAULT 'info',
				context varchar(50) NOT NULL DEFAULT '',
				message text NOT NULL,
				metadata text DEFAULT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ip_address varchar(45) NOT NULL DEFAULT '',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY level_date (level, created_at),
				KEY context_date (context, created_at),
				KEY created_at (created_at)
			) {$charset_collate};"
		);

		// Add unique constraint to reports (prevent duplicate reports).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$index_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$prefix . 'mvs_reports',
				'unique_report'
			)
		);

		if ( ! $index_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$prefix}mvs_reports ADD UNIQUE KEY unique_report (reporter_id, target_type, target_id)" );
		}

		// Unique constraint on follows (prevent duplicate follows).
		$follow_idx = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$prefix . 'mvs_follows',
				'unique_follow'
			)
		);
		if ( ! $follow_idx ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$prefix}mvs_follows ADD UNIQUE KEY unique_follow (follower_id, following_id)" );
		}

		// Unique constraint on reactions (prevent duplicate reactions).
		$react_idx = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$prefix . 'mvs_reactions',
				'unique_reaction'
			)
		);
		if ( ! $react_idx ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$prefix}mvs_reactions ADD UNIQUE KEY unique_reaction (media_id, user_id, reaction_type)" );
		}

		// Unique constraint on favorites.
		$fav_idx = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$prefix . 'mvs_favorites',
				'unique_favorite'
			)
		);
		if ( ! $fav_idx ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$prefix}mvs_favorites ADD UNIQUE KEY unique_favorite (media_id, user_id)" );
		}
	}

	/**
	 * Migration v6: Messaging tables (conversations, participants, messages, reactions).
	 */
	private function migrate_to_6(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		dbDelta(
			"CREATE TABLE {$prefix}mvs_conversations (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				type varchar(20) NOT NULL DEFAULT 'direct',
				title varchar(255) DEFAULT NULL,
				created_by bigint(20) unsigned NOT NULL,
				last_message_id bigint(20) unsigned DEFAULT NULL,
				last_message_preview varchar(255) DEFAULT NULL,
				last_activity_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY last_activity (last_activity_at),
				KEY created_by (created_by)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$prefix}mvs_conversation_participants (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				conversation_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				last_read_at datetime DEFAULT NULL,
				is_muted tinyint(1) NOT NULL DEFAULT 0,
				muted_until datetime DEFAULT NULL,
				is_pinned tinyint(1) NOT NULL DEFAULT 0,
				is_archived tinyint(1) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'active',
				cleared_up_to bigint(20) unsigned NOT NULL DEFAULT 0,
				joined_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY conv_user (conversation_id, user_id),
				KEY user_status (user_id, status),
				KEY user_archived (user_id, is_archived, status),
				KEY conv_read (conversation_id, last_read_at)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$prefix}mvs_messages (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				conversation_id bigint(20) unsigned NOT NULL,
				sender_id bigint(20) unsigned NOT NULL,
				content longtext DEFAULT NULL,
				message_type varchar(20) NOT NULL DEFAULT 'text',
				attachment_id bigint(20) unsigned DEFAULT NULL,
				media_id bigint(20) unsigned DEFAULT NULL,
				parent_id bigint(20) unsigned DEFAULT NULL,
				metadata text DEFAULT NULL,
				is_deleted tinyint(1) NOT NULL DEFAULT 0,
				deleted_for_all tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY conv_date (conversation_id, created_at),
				KEY conv_updated (conversation_id, updated_at),
				KEY conv_id (conversation_id),
				KEY sender (sender_id)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$prefix}mvs_message_reactions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				message_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				emoji varchar(50) NOT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY msg_user (message_id, user_id),
				KEY message_id (message_id)
			) {$charset_collate};"
		);

		// phpcs:enable
	}

	/**
	 * Migration v7: Upgrade mvs_media_index to be the authoritative media record.
	 *
	 * Adds columns needed for CPT-free architecture. After this migration,
	 * media items live entirely in mvs_media_index — no wp_posts dependency.
	 */
	private function migrate_to_7(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_media_index';

		// Check if table has already been upgraded (idempotent).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$has_title = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
				DB_NAME,
				$table,
				'title'
			)
		);

		if ( $has_title ) {
			return; // Already upgraded.
		}

		// Drop the old table and recreate with full schema.
		// Safe because plugin is pre-release — no production data to preserve.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$table} (
				media_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				title varchar(255) NOT NULL DEFAULT '',
				slug varchar(255) NOT NULL DEFAULT '',
				description longtext,
				post_author bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'publish',
				media_type varchar(20) NOT NULL DEFAULT '',
				privacy varchar(20) NOT NULL DEFAULT 'public',
				moderation_status varchar(20) NOT NULL DEFAULT 'approved',
				file_url text,
				file_path text,
				file_type varchar(100) DEFAULT '',
				file_size bigint(20) unsigned NOT NULL DEFAULT 0,
				file_hash varchar(64) DEFAULT '',
				width int(11) unsigned DEFAULT NULL,
				height int(11) unsigned DEFAULT NULL,
				duration decimal(10,2) DEFAULT NULL,
				album_id bigint(20) unsigned NOT NULL DEFAULT 0,
				view_count bigint(20) unsigned NOT NULL DEFAULT 0,
				reaction_count bigint(20) unsigned NOT NULL DEFAULT 0,
				is_featured tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime DEFAULT NULL,
				PRIMARY KEY  (media_id),
				UNIQUE KEY slug (slug),
				KEY moderation_privacy_date (moderation_status, privacy, created_at),
				KEY author_date (post_author, created_at),
				KEY type_date (media_type, created_at),
				KEY status_date (status, created_at),
				KEY album_id (album_id),
				KEY file_hash (file_hash)
			) {$charset_collate};"
		);
	}

	/**
	 * Migration v8: Drop attachment_id column from mvs_media_index.
	 */
	private function migrate_to_8(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'mvs_media_index';
		$col   = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'attachment_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $col ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN attachment_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Migration v9 — create mvs_media_meta + mvs_transactions if missing.
	 *
	 * These tables were used by MediaRepository service and quota tracking but
	 * were not included in the initial migration scripts.
	 *
	 * @since 1.0.1
	 */
	private function migrate_to_9(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Sparse key-value metadata for media items.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$prefix}mvs_media_meta (
				media_id bigint(20) unsigned NOT NULL,
				meta_key varchar(100) NOT NULL,
				meta_value longtext,
				PRIMARY KEY (media_id, meta_key),
				KEY meta_key (meta_key)
			) {$charset_collate}"
		);

		// Quota usage transactions.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$prefix}mvs_transactions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				media_type varchar(20) NOT NULL,
				delta int NOT NULL,
				balance_after int NOT NULL DEFAULT 0,
				reason varchar(100) NOT NULL DEFAULT '',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY user_type (user_id, media_type),
				KEY created_at (created_at)
			) {$charset_collate}"
		);
	}

	/**
	 * Migration v10 — recount mvs_tag and mvs_category terms against mvs_media_index.
	 *
	 * The default term-count callback counts wp_posts rows of registered post
	 * types, but our media lives in the mvs_media_index custom table, so term
	 * counts stayed at 0. This backfill brings existing tag/category counts in
	 * line with the custom update_count_callback.
	 *
	 * @since 1.1.2
	 */
	private function migrate_to_10(): void {
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';

		// Recount mvs_tag and mvs_category terms.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$term_rows = $wpdb->get_results(
			"SELECT tt.term_taxonomy_id
			FROM {$wpdb->term_taxonomy} tt
			WHERE tt.taxonomy IN ( 'mvs_tag', 'mvs_category' )"
		);

		foreach ( $term_rows as $row ) {
			$ttid  = (int) $row->term_taxonomy_id;
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->term_relationships} tr
					INNER JOIN {$index_table} m ON m.media_id = tr.object_id
					WHERE tr.term_taxonomy_id = %d AND m.status = 'publish'",
					$ttid
				)
			);
			$wpdb->update(
				$wpdb->term_taxonomy,
				array( 'count' => $count ),
				array( 'term_taxonomy_id' => $ttid )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Migration v11 — seed `mvs_ai_monthly_budget` for installs that pre-date
	 * the 1.2.0 default change.
	 *
	 * Prior to 1.2.0 the registered default for `mvs_ai_monthly_budget` was 0,
	 * which the AI cost guard interprets as "unlimited". Any install that had
	 * never explicitly saved the option was therefore reading 0 and would have
	 * run uncapped OpenAI calls if AI features were enabled — a billing trap.
	 *
	 * From 1.2.0 the registrar default is 10 (USD/month). Activator handles the
	 * fresh-install seed; this migration handles the existing-install case.
	 *
	 * `add_option()` only inserts when the row is missing, so admins who
	 * deliberately saved `0` (or any other value) are NOT overwritten — only
	 * the genuine "never touched" case gets the safer $10/month cap.
	 *
	 * @since 1.2.0
	 */
	private function migrate_to_11(): void {
		add_option( 'mvs_ai_monthly_budget', 10 );
	}

	/**
	 * Migration v12 — `mvs_bp_activity_media` linkage table.
	 *
	 * Phase 8 of the 1.2.0 plan: replaces regex-parsing of saved
	 * `bp_activity.content` HTML to extract MVS media references with
	 * structured storage. When MVS media is added to a BP activity row,
	 * we write one linkage row per media item with its position in the
	 * activity. Render reads the linkage table and emits markup via
	 * `TemplateHelpers::media_thumbnail()` — zero regex on saved HTML.
	 *
	 * The legacy regex parser (`ActivityContentIntegration::enhance_activity_media_content`)
	 * stays in place as a deprecated fallback for activity rows that
	 * pre-date this migration AND have no backfill match.
	 *
	 * @since 1.2.0
	 */
	private function migrate_to_12(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}mvs_bp_activity_media (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				activity_id bigint(20) unsigned NOT NULL,
				media_id bigint(20) unsigned NOT NULL,
				variant varchar(20) NOT NULL DEFAULT 'image',
				position int unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY activity_id (activity_id),
				KEY media_id (media_id),
				KEY activity_position (activity_id, position)
			) {$charset};"
		);
	}

	/**
	 * Migration v16 — generalise the media linkage table to any object type.
	 *
	 * `mvs_bp_activity_media` began as a BuddyPress activity↔media link, but its
	 * `activity_id` column is a bare object id. Add an `object_type` discriminator
	 * (default `'bp_activity'` so every existing row keeps its exact meaning) so the
	 * same table can link media to ANY object — BuddyNext posts (`bn_post`), spaces,
	 * etc. — via the provider-neutral `Media\ObjectMediaLinkage` service. The legacy
	 * BuddyPress save/read path is untouched (its inserts inherit the column default).
	 * Purely additive.
	 */
	private function migrate_to_16(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'mvs_bp_activity_media';

		// Idempotent: add the column only when absent (safe to re-run).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_col = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS
				 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'object_type'",
				$table
			)
		);

		if ( 0 === $has_col ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN object_type varchar(32) NOT NULL DEFAULT 'bp_activity' AFTER id" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD KEY object_lookup (object_type, activity_id, position)" );
		}
	}

	/**
	 * Migration v17 — group-conversation support (admin role + container scope).
	 *
	 * Schema was group-ready (`mvs_conversations.type` supports 'group') but lacked
	 * two columns the group lifecycle needs. Both additive, both back-compat:
	 *   - `mvs_conversation_participants.role` (default 'member') — admin/member for
	 *     group management; every existing 1:1 participant stays 'member'.
	 *   - `mvs_conversations.container_type` (default '') + `container_id` (default 0)
	 *     — optionally scope a group conversation to a container (a BuddyNext space
	 *     `bn_space`, a BuddyPress/BuddyBoss group `bp_group`, …) so "space channels"
	 *     are unambiguous and a BP→BN migration can remap the container cleanly.
	 */
	private function migrate_to_17(): void {
		global $wpdb;
		$part = $wpdb->prefix . 'mvs_conversation_participants';
		$conv = $wpdb->prefix . 'mvs_conversations';

		$has = function ( string $table, string $column ) use ( $wpdb ): bool {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM information_schema.COLUMNS
					 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
					$table,
					$column
				)
			) > 0;
		};

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $has( $part, 'role' ) ) {
			// gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$part} ADD COLUMN role varchar(20) NOT NULL DEFAULT 'member' AFTER user_id" );
		}
		if ( ! $has( $conv, 'container_type' ) ) {
			// gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$conv} ADD COLUMN container_type varchar(32) NOT NULL DEFAULT '' AFTER type" );
			// gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$conv} ADD COLUMN container_id bigint(20) unsigned NOT NULL DEFAULT 0 AFTER container_type" );
			// gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$conv} ADD KEY container (container_type, container_id)" );
		}
		// phpcs:enable
	}

	/**
	 * Migration v18 — schedule the one-time storage-path repair.
	 *
	 * No schema change and no heavy work inline: this only marks the repair
	 * 'pending'. StorageRepairService::maybe_autostart() then runs cheap
	 * detection once Action Scheduler is ready and, only if affected rows exist,
	 * heals them in bounded async batches (pre-1.8.0 absolute-path imports +
	 * stranded cloud thumbnails). Clean sites schedule nothing.
	 *
	 * @since 1.8.0
	 */
	private function migrate_to_18(): void {
		\WPMediaVerse\Services\StorageRepairService::mark_pending();
	}

	/**
	 * Migration v19 — detach media comments from the wp_posts ID namespace.
	 *
	 * Media comments were stored in wp_comments with comment_post_ID = media_id
	 * (comment_type 'mvs_comment'). Media IDs and post IDs share one
	 * auto-increment space, so a media comment surfaced on the real post/page
	 * that happened to share that ID (WordPress's default comment queries are
	 * not type-scoped) and inflated that post's comment_count. This moves the
	 * real media id into comment meta ('mvs_media_id'), sets comment_post_ID = 0
	 * so no post can ever match again, and recounts the posts that were inflated.
	 * Idempotent — safe to re-run.
	 *
	 * @since 1.9.0
	 */
	private function migrate_to_19(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// The real posts whose comment_count was inflated (capture BEFORE we zero
		// the column) and the comments we are about to move (for cache flush once
		// their comment_post_ID changes underneath WordPress's object cache).
		$affected_posts = $wpdb->get_col(
			"SELECT DISTINCT comment_post_ID FROM {$wpdb->comments}
			 WHERE comment_type = 'mvs_comment' AND comment_post_ID <> 0"
		);
		$moved_ids      = $wpdb->get_col(
			"SELECT comment_ID FROM {$wpdb->comments}
			 WHERE comment_type = 'mvs_comment' AND comment_post_ID <> 0"
		);

		// 1. Preserve the media id in comment meta for rows that lack it.
		$wpdb->query(
			"INSERT INTO {$wpdb->commentmeta} (comment_id, meta_key, meta_value)
			 SELECT c.comment_ID, 'mvs_media_id', c.comment_post_ID
			 FROM {$wpdb->comments} c
			 WHERE c.comment_type = 'mvs_comment' AND c.comment_post_ID <> 0
			   AND NOT EXISTS (
				 SELECT 1 FROM {$wpdb->commentmeta} m
				 WHERE m.comment_id = c.comment_ID AND m.meta_key = 'mvs_media_id'
			   )"
		);

		// 2. Detach from the post-ID namespace.
		$wpdb->query(
			"UPDATE {$wpdb->comments} SET comment_post_ID = 0
			 WHERE comment_type = 'mvs_comment' AND comment_post_ID <> 0"
		);

		// phpcs:enable

		// 3. Correct the comment counts on the real posts that were inflated.
		foreach ( (array) $affected_posts as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 && get_post( $post_id ) ) {
				wp_update_comment_count_now( $post_id );
			}
		}

		// 4. Flush the stale (now-wrong comment_post_ID) comment caches.
		foreach ( (array) $moved_ids as $moved_id ) {
			clean_comment_cache( (int) $moved_id );
		}
	}

	/**
	 * Migration v20 — sweep orphaned album/collection index rows.
	 *
	 * Albums and collections get an mvs_media_index row purely to store their
	 * privacy (media_type left empty). Before 2.0.0 the delete handlers cleaned
	 * only their own item tables, so deleting the CPT left that index row behind
	 * and Explore kept rendering a dead, click-broken tile.
	 * The delete handlers now purge the row; this heals installs that already
	 * accumulated orphans (deleted albums/collections, authorless placeholders).
	 *
	 * Scoped to empty-media_type rows only, so real media (media_type =
	 * image/video/audio) is never touched. Idempotent.
	 *
	 * @since 2.0.0
	 */
	private function migrate_to_20(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"DELETE mi FROM {$wpdb->prefix}mvs_media_index mi
			 WHERE ( mi.media_type = '' OR mi.media_type IS NULL )
			   AND mi.media_id NOT IN (
				 SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'mvs_album', 'mvs_collection' )
			   )"
		);
		// phpcs:enable
	}

	/**
	 * Migration v21 — leaderboard rank composite index on mvs_media_index.
	 *
	 * LeaderboardService::get_viewer_rank() scans mvs_media_index with
	 * WHERE status='publish' AND moderation_status='approved' AND
	 * privacy='public' AND post_author > 0 (+ a created_at window),
	 * GROUP BY post_author, SUM(reaction_count). Fresh 2.1.0 installs get the
	 * `rank_scan` covering index from the CREATE (migrate_to_1); 2.0.x sites
	 * upgrading in place never re-run that CREATE, so without this ALTER the
	 * rank query full-scans the table (O(n) at 50k rows, only masked by a
	 * 5-min cache). This heals existing installs.
	 *
	 * Column order matches the query: the three equality columns first, then
	 * the GROUP BY column, then the aggregated column, then the window column,
	 * so MySQL can satisfy the whole query from the index.
	 *
	 * Idempotent (SHOW INDEX guard), add-only. Suppresses wpdb error display so
	 * a locked-down host that rejects the ALTER degrades to the cached
	 * full-scan rather than fataling.
	 *
	 * @since 2.1.0
	 */
	private function migrate_to_21(): void {
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$exists = $wpdb->get_var( "SHOW INDEX FROM {$index_table} WHERE Key_name = 'rank_scan'" );
		if ( $exists ) {
			return;
		}

		$prev_show = $wpdb->show_errors( false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "ALTER TABLE {$index_table} ADD KEY rank_scan (status, moderation_status, privacy, post_author, reaction_count, created_at)" );
		$wpdb->show_errors( $prev_show );
	}

	/**
	 * Migration v22 — object-cache-independent DM typing indicator.
	 *
	 * Typing state was stored in `wp_cache` only, so on the majority of sites
	 * (no persistent object cache) the write in one request was gone before the
	 * poll in the next — the "typing…" pip never showed to the recipient. Per
	 * Coding Rule #16 per-(conversation,user) state may not live in wp_options or
	 * unguarded transients; it belongs in the per-participant row that already
	 * exists. This adds a `typing_until` datetime on
	 * `mvs_conversation_participants`: a durable, indexed, self-expiring marker
	 * BuddyNext's existing typing UI reads through the same REST endpoint.
	 *
	 * Additive, idempotent, back-compat (NULL = not typing).
	 *
	 * @since 2.1.0
	 */
	private function migrate_to_22(): void {
		global $wpdb;
		$part = $wpdb->prefix . 'mvs_conversation_participants';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $this->column_exists( $part, 'typing_until' ) ) {
			// gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$part} ADD COLUMN typing_until datetime DEFAULT NULL AFTER last_read_at" );
			// gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$part} ADD KEY conv_typing (conversation_id, typing_until)" );
		}
		// phpcs:enable
	}

	/**
	 * Migration v23: give mvs_messages an updated_at column.
	 *
	 * The DM poll only re-serves messages whose created_at is newer than the
	 * client's last poll. A reaction lives in a separate table and never touches
	 * the parent row, so reacting to an already-delivered message was invisible to
	 * the other participant until a full reload (customer report). A reactions-table scan cannot fix it alone: removals are hard
	 * deletes that leave no timestamp, so only a column on the message itself —
	 * stamped on both add and remove — catches every change. This is that column;
	 * poll_reaction_updates() reads it.
	 *
	 * Backfilled to created_at so existing rows sort correctly, and indexed on
	 * (conversation_id, updated_at) for the scoped poll query. Additive and
	 * idempotent.
	 *
	 * @since 2.2.0
	 */
	private function migrate_to_23(): void {
		global $wpdb;
		$messages = $wpdb->prefix . 'mvs_messages';

		if ( $this->column_exists( $messages, 'updated_at' ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "ALTER TABLE {$messages} ADD COLUMN updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER created_at" );
		// gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "ALTER TABLE {$messages} ADD KEY conv_updated (conversation_id, updated_at)" );
		// Existing rows: no mutation has happened, so updated_at == created_at.
		// gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "UPDATE {$messages} SET updated_at = created_at" );
		// phpcs:enable
	}

	/**
	 * Migration v24 — per-user clear point on conversation participants.
	 *
	 * "Delete conversation" does not flip the participant to 'left':
	 * find_or_create_conversation() would then create a brand-new thread on
	 * re-contact, leaving the other member with TWO threads for the same
	 * pair. Instead the pair's single thread is reused and
	 * pre-delete history is hidden per user via this clear point.
	 *
	 * The watermark is a message ID, not a datetime: message ids are strictly
	 * monotonic, so `m.id > cleared_up_to` is exact, where a second-precision
	 * DATETIME would hide a message sent in the same second as the delete —
	 * the identical clock-grain race the 2.2.1 poll-cursor fixes closed.
	 *
	 * @since 2.2.1
	 */
	private function migrate_to_24(): void {
		global $wpdb;
		$participants = $wpdb->prefix . 'mvs_conversation_participants';

		if ( $this->column_exists( $participants, 'cleared_up_to' ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "ALTER TABLE {$participants} ADD COLUMN cleared_up_to bigint(20) unsigned NOT NULL DEFAULT 0 AFTER status" );
		// phpcs:enable
	}

	/**
	 * Migration v25 — covering index for the conversation-list tabs.
	 *
	 * Every tab filters `user_id` + `status` + `is_archived`, but the only key
	 * was `user_status (user_id, status)`, so `is_archived` was resolved by
	 * scanning the matched rows. Harmless on a test account, real work for a
	 * member with thousands of threads — and 2.3.0 adds a fourth tab
	 * (`archived`) that filters on exactly that column.
	 *
	 * Idempotent (SHOW INDEX guard), add-only, mirrors migrate_to_21.
	 *
	 * @since 2.3.0
	 */
	private function migrate_to_25(): void {
		global $wpdb;

		$participants = $wpdb->prefix . 'mvs_conversation_participants';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
		$exists = $wpdb->get_var( "SHOW INDEX FROM {$participants} WHERE Key_name = 'user_archived'" );
		if ( $exists ) {
			return;
		}

		$prev_show = $wpdb->show_errors( false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "ALTER TABLE {$participants} ADD KEY user_archived (user_id, is_archived, status)" );
		$wpdb->show_errors( $prev_show );
	}

	/**
	 * Whether a column exists on a table in the current database.
	 *
	 * Shared by the ADD-COLUMN migrations so each stays a guarded, idempotent
	 * ALTER without re-inlining the information_schema lookup.
	 *
	 * @param string $table  Full table name (with prefix).
	 * @param string $column Column name.
	 * @return bool
	 */
	private function column_exists( string $table, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.COLUMNS
				 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
				$table,
				$column
			)
		) > 0;
	}

	/**
	 * Migration v13 — FULLTEXT search index on mvs_media_index.(title, description).
	 *
	 * A `LIKE '%term%'` search on title/description (REST `/media?s=<term>`)
	 * is a sequential scan — fine at 1k rows, brutal at 100k. The 1.2.0
	 * Explore-page autocomplete fires on every keystroke (debounced 250ms),
	 * so search is a hot path. FULLTEXT + MATCH/AGAINST drops worst-case
	 * latency from O(n) to roughly log n with a sub-millisecond ceiling on
	 * indexed terms.
	 *
	 * REST/MediaController gates the swap on length ≥ 3 chars and falls back
	 * to LIKE for shorter queries (default innodb_ft_min_token_size is 3,
	 * so shorter terms wouldn't match the index anyway).
	 *
	 * Add only — no schema rewrite, no row movement. Safe to skip on hosts
	 * that lack InnoDB FULLTEXT (return early on error rather than fatal).
	 *
	 * @since 1.2.1
	 */
	private function migrate_to_13(): void {
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';

		// Skip silently if the index already exists (fresh installs may seed
		// it via dbDelta later, or a previous partial run created it).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$exists = $wpdb->get_var( "SHOW INDEX FROM {$index_table} WHERE Key_name = 'media_search_ft'" );
		if ( $exists ) {
			return;
		}

		// FULLTEXT requires InnoDB, which has been the default since MySQL 5.5.
		// On the unlikely host that returns MyISAM here we skip the index;
		// search keeps working via the LIKE fallback in MediaController.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$engine = $wpdb->get_var( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$index_table}'" );
		if ( $engine && 0 !== strcasecmp( (string) $engine, 'InnoDB' ) ) {
			return;
		}

		// Suppress wpdb error display — this ALTER may legitimately fail on
		// extremely small / locked-down hosts and the LIKE fallback covers it.
		$prev_show = $wpdb->show_errors( false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "ALTER TABLE {$index_table} ADD FULLTEXT KEY media_search_ft (title, description)" );
		$wpdb->show_errors( $prev_show );
	}

	/**
	 * Migration v14 — backfill driver-agnostic relative-path meta from the
	 * legacy URL meta written by pre-1.4.0 uploads.
	 *
	 * Background: pre-1.4.0 we stored the active driver's URL in `file_url` /
	 * `thumb_<size>` / `thumb_<size>_webp` / `thumb_<size>_avif` /
	 * `original_webp` / `original_avif`. Switching CDN or escalating privacy
	 * stranded those URLs. 1.4.0 stores driver-agnostic relative paths in
	 * `{key}_path` meta and resolves URLs at read time via the currently-
	 * active driver. This migration backfills the new keys for existing rows
	 * so the read side stops needing the URL fallback branch.
	 *
	 * Idempotent — rows that already carry the `_path` key are skipped, so
	 * the migration is safe to re-run after a partial completion.
	 *
	 * @since 1.4.0
	 */
	private function migrate_to_14(): void {
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';
		$meta_table  = $wpdb->prefix . 'mvs_media_meta';

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			return;
		}

		// Map of URL-meta key → corresponding _path key. Order doesn't matter.
		$keymap = array(
			'thumb_large'       => 'thumb_large_path',
			'thumb_medium'      => 'thumb_medium_path',
			'thumb_thumb'       => 'thumb_thumb_path',
			'thumb_large_webp'  => 'thumb_large_webp_path',
			'thumb_medium_webp' => 'thumb_medium_webp_path',
			'thumb_thumb_webp'  => 'thumb_thumb_webp_path',
			'thumb_large_avif'  => 'thumb_large_avif_path',
			'thumb_medium_avif' => 'thumb_medium_avif_path',
			'thumb_thumb_avif'  => 'thumb_thumb_avif_path',
			'original_webp'     => 'original_webp_path',
			'original_avif'     => 'original_avif_path',
		);

		// Walk every media row that has a `file_path` (the authoritative
		// relative path for the original). Per-row work is small — bounded
		// to ≤24 meta lookups + ≤11 writes — so a straight cursor is fine
		// for sites well into 100k media. Larger sites can interrupt and
		// re-run; this migration is idempotent.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( "SELECT media_id, file_path FROM {$index_table} WHERE file_path IS NOT NULL AND file_path <> ''" );

		foreach ( (array) $rows as $row ) {
			$media_id      = (int) $row->media_id;
			$file_path_rel = (string) $row->file_path;

			// Imported records (MediaPress / rtMedia / BuddyBoss importers)
			// store ABSOLUTE filesystem paths in `file_path` — same legacy
			// shape `MediaRepository::get_filesystem_path()` accommodates.
			// For those, `_path` would resolve to bogus locations under
			// uploads/wpmediaverse/, so we leave the URL meta authoritative
			// and skip the backfill. They never lived on cloud anyway, so
			// no CDN-switch staleness to worry about.
			if ( 0 === strpos( $file_path_rel, '/' ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $file_path_rel ) ) {
				continue;
			}

			$rel_dir    = dirname( $file_path_rel );
			$rel_prefix = ( '.' === $rel_dir || '' === $rel_dir ) ? '' : trailingslashit( $rel_dir );

			foreach ( $keymap as $url_key => $path_key ) {
				// Skip if path already populated (idempotent).
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$existing_path = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT meta_value FROM {$meta_table} WHERE media_id = %d AND meta_key = %s",
						$media_id,
						$path_key
					)
				);
				if ( is_string( $existing_path ) && '' !== $existing_path ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$url_value = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT meta_value FROM {$meta_table} WHERE media_id = %d AND meta_key = %s",
						$media_id,
						$url_key
					)
				);
				if ( ! is_string( $url_value ) || '' === $url_value ) {
					continue;
				}

				// Resolve rel path. Three shapes for legacy URLs:
				// a) Local uploads URL — {baseurl}/wpmediaverse/2026/05/foo.jpg
				// b) Cloud URL — https://zone.b-cdn.net/wpmediaverse/2026/05/foo.jpg
				// c) Anything else — derive basename from URL, place under file_path's dir.
				$rel_path = '';
				$marker   = '/wpmediaverse/';
				$pos      = strpos( $url_value, $marker );
				if ( false !== $pos ) {
					$rel_path = ltrim( substr( $url_value, $pos + strlen( $marker ) ), '/' );
				} else {
					$basename = basename( (string) wp_parse_url( $url_value, PHP_URL_PATH ) );
					if ( '' !== $basename ) {
						$rel_path = $rel_prefix . $basename;
					}
				}

				if ( '' === $rel_path ) {
					continue;
				}

				// Strip query string / fragment if present (CDN URLs sometimes
				// carry signing params or cache-busters).
				$qpos = strpos( $rel_path, '?' );
				if ( false !== $qpos ) {
					$rel_path = substr( $rel_path, 0, $qpos );
				}
				$fpos = strpos( $rel_path, '#' );
				if ( false !== $fpos ) {
					$rel_path = substr( $rel_path, 0, $fpos );
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->replace(
					$meta_table,
					array(
						'media_id'   => $media_id,
						'meta_key'   => $path_key,
						'meta_value' => $rel_path,
					),
					array( '%d', '%s', '%s' )
				);
			}
		}
	}

	/**
	 * Migration v15 — heal video poster `thumb_*_path` meta that diverges
	 * from the variant's actual on-disk location.
	 *
	 * The bug: pre-1.5.0 `UploadService::generate_thumbnails()` computed the
	 * variant rel-path from the MEDIA row's `file_path` directory
	 * (`$cloud_rel_dir`, e.g. `2026/05`) instead of the variant's actual
	 * on-disk directory. For video posters the variants live at
	 * `wpmediaverse/posters/<id>-WxH.jpg`, but `_path` meta was written as
	 * `2026/05/<id>-WxH.jpg` — every read against that path resolved to a
	 * missing file. The URL meta (`thumb_<size>`) was always correct since
	 * it was computed from the variant's actual location.
	 *
	 * Fix in 1.5.0 lives in `VariantSpec::compute_rel_path()` for new
	 * uploads. This migration heals legacy rows by re-deriving `_path`
	 * from the URL meta (authoritative). Idempotent, bounded per-row work,
	 * scoped to video rows.
	 *
	 * @since 1.5.0
	 */
	private function migrate_to_15(): void {
		global $wpdb;

		$index_table = $wpdb->prefix . 'mvs_media_index';
		$meta_table  = $wpdb->prefix . 'mvs_media_meta';

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			return;
		}
		$wpmv_basedir = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/';

		// `_path` keys + their authoritative URL counterparts. Image rows
		// were never affected by the bug — only videos diverged because
		// posters land in a different subdir than the source file_path —
		// but running this against images is harmless because v14 already
		// wrote the same value we'd derive here, so the idempotency check
		// below short-circuits.
		$keymap = array(
			'thumb_large_path'       => 'thumb_large',
			'thumb_medium_path'      => 'thumb_medium',
			'thumb_thumb_path'       => 'thumb_thumb',
			'thumb_large_webp_path'  => 'thumb_large_webp',
			'thumb_medium_webp_path' => 'thumb_medium_webp',
			'thumb_thumb_webp_path'  => 'thumb_thumb_webp',
			'thumb_large_avif_path'  => 'thumb_large_avif',
			'thumb_medium_avif_path' => 'thumb_medium_avif',
			'thumb_thumb_avif_path'  => 'thumb_thumb_avif',
		);

		// Scope to videos for efficiency on large sites — the bug only
		// affected video poster paths. (Audio ID3 cover variants follow
		// the same posters-dir convention, so include them too.)
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			"SELECT media_id, file_path FROM {$index_table} WHERE media_type IN ('video','audio') AND file_path IS NOT NULL AND file_path <> ''"
		);

		foreach ( (array) $rows as $row ) {
			$media_id      = (int) $row->media_id;
			$file_path_rel = (string) $row->file_path;

			// Skip legacy absolute-path imports (same guard as v14).
			if ( 0 === strpos( $file_path_rel, '/' ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $file_path_rel ) ) {
				continue;
			}

			foreach ( $keymap as $path_key => $url_key ) {
				// Read the URL meta — authoritative source.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$url_value = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT meta_value FROM {$meta_table} WHERE media_id = %d AND meta_key = %s",
						$media_id,
						$url_key
					)
				);
				if ( ! is_string( $url_value ) || '' === $url_value ) {
					continue;
				}

				// Derive rel_path from URL via /wpmediaverse/ marker.
				$marker = '/wpmediaverse/';
				$pos    = strpos( $url_value, $marker );
				if ( false === $pos ) {
					continue; // URL doesn't reference uploads dir; can't derive.
				}
				$derived_path = ltrim( substr( $url_value, $pos + strlen( $marker ) ), '/' );

				// Strip query string / fragment if present.
				$qpos = strpos( $derived_path, '?' );
				if ( false !== $qpos ) {
					$derived_path = substr( $derived_path, 0, $qpos );
				}
				$fpos = strpos( $derived_path, '#' );
				if ( false !== $fpos ) {
					$derived_path = substr( $derived_path, 0, $fpos );
				}
				if ( '' === $derived_path ) {
					continue;
				}

				// Cloud-host check. The URL meta is authoritative for cloud
				// customers — `_path` resolves via the active driver, so on
				// a cloud driver `driver->url($_path)` builds the CDN URL.
				// If the URL meta points at a non-local host (b-cdn.net, S3,
				// R2 with public domain, etc.), the CDN file is at the
				// URL-derived path. Probing `posters/<basename>` on local
				// disk is misleading — the local file may be a copy that
				// was never re-uploaded to the CDN at the new path.
				// Mirrors `SignedUrlService::is_cloud_hosted_url`.
				$is_cloud_url = false;
				if ( preg_match( '#^https?://#i', $url_value ) ) {
					// Strip scheme from both URL + baseurl, compare prefix.
					$url_baseurl = (string) preg_replace( '#^https?://#i', '', (string) $upload_dir['baseurl'] );
					$url_bare    = (string) preg_replace( '#^https?://#i', '', $url_value );
					if ( '' !== $url_baseurl && 0 !== strpos( $url_bare, $url_baseurl ) ) {
						$is_cloud_url = true;
					}
				}

				// Two-step probe to pick the correct rel_path. The local
				// disk-probe to `posters/<basename>` only fires when the
				// URL meta is LOCAL — there the disk state is authoritative
				// and a pre-1.5.0 row may have recorded the wrong subdir
				// even though the file landed under `posters/`. On cloud
				// rows we trust the URL-derived path (the CDN file lives
				// there) and skip the posters fallback so we don't write
				// a `_path` that resolves to a CDN-unreachable location.
				if ( $is_cloud_url ) {
					$probe_paths = array( $derived_path );
				} else {
					$probe_paths = array( $derived_path );
					$basename    = basename( $derived_path );
					if ( '' !== $basename ) {
						$probe_paths[] = 'posters/' . $basename;
					}
				}

				$resolved_path = '';
				if ( $is_cloud_url ) {
					// Cloud row — trust the URL-derived path. No disk
					// probe; the file is on the CDN, not on disk.
					$resolved_path = $derived_path;
				} else {
					foreach ( $probe_paths as $probe ) {
						if ( file_exists( $wpmv_basedir . $probe ) ) {
							$resolved_path = $probe;
							break;
						}
					}
				}

				// Stranded variants (uploaded then unlinked locally on a
				// driver that later went away) leave nothing for us to
				// point at — keep `_path` as-is so the URL fallback keeps
				// serving from wherever the legacy URL meta resolves.
				if ( '' === $resolved_path ) {
					continue;
				}

				// Idempotency: skip if `_path` already matches what we'd
				// write.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$existing_path = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT meta_value FROM {$meta_table} WHERE media_id = %d AND meta_key = %s",
						$media_id,
						$path_key
					)
				);
				if ( is_string( $existing_path ) && $existing_path === $resolved_path ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->replace(
					$meta_table,
					array(
						'media_id'   => $media_id,
						'meta_key'   => $path_key,
						'meta_value' => $resolved_path,
					),
					array( '%d', '%s', '%s' )
				);
			}
		}
	}

	/**
	 * Backfill a BIGINT FK column from a varchar URL column.
	 *
	 * Generic schema-migration utility used by Pro's Phase 0b cover-image
	 * migration and any future column that swaps URL-storage for an FK to
	 * `mvs_media_index.id`. Reverse-resolves each existing URL via
	 * `\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->find_by_url` and writes the resolved media_id into
	 * the new column. Rows whose URL doesn't reverse-resolve (orphans,
	 * external URLs, deleted media) get null in the new column — the caller
	 * decides whether to fall back to an empty cover or fail loudly.
	 *
	 * Idempotent: only updates rows where the new column is still NULL.
	 * Safe to re-run after a partial completion.
	 *
	 * Caller is responsible for ensuring `$id_col` exists on the table
	 * (via dbDelta in the per-plugin Migrator) BEFORE calling this helper.
	 *
	 * @since 1.2.0
	 *
	 * @param string $table_unprefixed Table name without the `$wpdb->prefix` (e.g. `'mvs_competitions'`).
	 * @param string $url_col          Existing varchar URL column (e.g. `'cover_image_url'`).
	 * @param string $id_col           New BIGINT FK column (e.g. `'cover_media_id'`).
	 * @return array{rows_seen:int,rows_updated:int,rows_unresolved:int} Migration counters.
	 */
	public static function migrate_url_column_to_id( string $table_unprefixed, string $url_col, string $id_col ): array {
		global $wpdb;

		// Allowlist identifiers — interpolated into SQL because $wpdb->prepare
		// has no placeholder for table/column names.
		$valid_ident = '/^[A-Za-z_][A-Za-z0-9_]*$/';
		if ( ! preg_match( $valid_ident, $table_unprefixed )
			|| ! preg_match( $valid_ident, $url_col )
			|| ! preg_match( $valid_ident, $id_col ) ) {
			return array(
				'rows_seen'       => 0,
				'rows_updated'    => 0,
				'rows_unresolved' => 0,
			);
		}

		$table = $wpdb->prefix . $table_unprefixed;

		// Discover the table's primary-key column so we can target updates
		// without assuming `id`. Falls back to `id` when the lookup fails.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pk_row = $wpdb->get_row(
			"SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$pk_col = $pk_row['Column_name'] ?? 'id';
		if ( ! preg_match( $valid_ident, $pk_col ) ) {
			$pk_col = 'id';
		}

		$rows_seen       = 0;
		$rows_updated    = 0;
		$rows_unresolved = 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT `{$pk_col}` AS pk, `{$url_col}` AS url FROM `{$table}` WHERE `{$id_col}` IS NULL AND `{$url_col}` IS NOT NULL AND `{$url_col}` <> ''" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		foreach ( (array) $rows as $row ) {
			++$rows_seen;
			$media_id = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->find_by_url( (string) $row->url );
			if ( $media_id <= 0 ) {
				++$rows_unresolved;
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update(
				$table,
				array( $id_col => $media_id ),
				array( $pk_col => $row->pk ),
				array( '%d' ),
				array( '%d' )
			);

			if ( false !== $updated ) {
				++$rows_updated;
			}
		}

		return array(
			'rows_seen'       => $rows_seen,
			'rows_updated'    => $rows_updated,
			'rows_unresolved' => $rows_unresolved,
		);
	}

	/**
	 * Migration v26 — evict album/collection rows from mvs_media_index.
	 *
	 * THE INVARIANT: mvs_media_index holds media, one row per media item, and an
	 * album or collection ID must never appear in media_id. Albums are wp_posts rows
	 * that media point at; their own attributes belong in post meta.
	 *
	 * Before 2.4.0 albums wrote privacy/album_type/import-markers through
	 * MediaRepository keyed on their post ID. media_id is AUTO_INCREMENT for media,
	 * so on any site where uploads have outrun post IDs that write landed on a real
	 * photo and overwrote its slug and privacy.
	 *
	 * This pass is COPY-THEN-DELETE and never the reverse, so an interruption leaves
	 * data duplicated rather than lost. It is idempotent: existing post meta is never
	 * overwritten, and a second run finds nothing to do.
	 *
	 * Rows carrying real media are PRESERVED and logged. Their album data was
	 * destroyed at write time and is not recoverable — the photo is real and must not
	 * be touched.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	private function migrate_to_26(): void {
		global $wpdb;

		$index = $wpdb->prefix . 'mvs_media_index';
		$meta  = $wpdb->prefix . 'mvs_media_meta';

		// Keys only an album ever writes. Safe to lift and remove even from a colliding
		// row, because a media item never uses them. Everything else under a colliding
		// ID belongs to the photo (thumbnails, webp paths, EXIF) and must be left alone.
		$album_only_keys = array(
			'album_type'       => '_mvs_album_type',
			'mpp_gallery_id'   => '_mvs_mpp_gallery_id',
			'rtmedia_album_id' => '_mvs_rtmedia_album_id',
			'bb_album_id'      => '_mvs_bb_album_id',
		);

		// AMBIGUOUS: media uses group_id too — PrivacyService::check_group() reads it
		// off a media row to resolve BuddyPress group visibility. On a colliding ID
		// there is no way to tell whose it is, so it is neither copied nor deleted
		// there: guessing wrong would either mis-scope the album or destroy the
		// photo's group assignment. On a clean album row it migrates normally.
		$ambiguous_keys = array(
			'group_id' => '_mvs_group_id',
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS cpt_id, p.post_type, m.privacy, m.media_type
				   FROM {$index} m
				   INNER JOIN {$wpdb->posts} p ON p.ID = m.media_id
				  WHERE p.post_type IN ( %s, %s )",
				'mvs_album',
				'mvs_collection'
			),
			ARRAY_A
		);

		$migrated  = 0;
		$preserved = array();

		foreach ( (array) $rows as $row ) {
			$cpt_id    = (int) $row['cpt_id'];
			$colliding = '' !== (string) $row['media_type'];

			// 1. Privacy onto the post. Never overwrite a value already there.
			if ( '' === (string) get_post_meta( $cpt_id, '_mvs_privacy', true ) ) {
				$privacy = (string) $row['privacy'];
				update_post_meta( $cpt_id, '_mvs_privacy', '' !== $privacy ? $privacy : 'public' );
			}

			// 2. Album attribute meta onto the post, then drop just those keys.
			$movable = $colliding ? $album_only_keys : array_merge( $album_only_keys, $ambiguous_keys );

			foreach ( $movable as $old_key => $post_key ) {
				$value = $wpdb->get_var(
					$wpdb->prepare( "SELECT meta_value FROM {$meta} WHERE media_id = %d AND meta_key = %s", $cpt_id, $old_key )
				);
				if ( null === $value ) {
					continue;
				}
				if ( '' === (string) get_post_meta( $cpt_id, $post_key, true ) ) {
					update_post_meta( $cpt_id, $post_key, $value );
				}
				$wpdb->delete(
					$meta,
					array(
						'media_id' => $cpt_id,
						'meta_key' => $old_key,
					),
					array( '%d', '%s' )
				);
			}

			if ( $colliding ) {
				// A real media row wearing this album's privacy. Keep every byte of it.
				$preserved[] = $cpt_id;
				continue;
			}

			// 3. Attribute-only row — it was never legitimate. Remove it.
			$wpdb->delete( $index, array( 'media_id' => $cpt_id ), array( '%d' ) );
			++$migrated;
		}

		// 4. Album-space taxonomy rows. Categories on albums were write-only (nothing
		// read them back) and shared object_id space with media. Clear them ONLY where
		// the ID is not also a media row — where it is, the terms are the photo's and
		// deleting them would be the same class of data loss this migration exists to
		// stop.
		$orphan_terms = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE tr FROM {$wpdb->term_relationships} tr
				   INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				   INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				   LEFT JOIN {$index} m ON m.media_id = tr.object_id AND m.media_type <> ''
				  WHERE tt.taxonomy IN ( %s, %s )
				    AND p.post_type IN ( %s, %s )
				    AND m.media_id IS NULL",
				'mvs_category',
				'mvs_tag',
				'mvs_album',
				'mvs_collection'
			)
		);
		// phpcs:enable

		if ( ! empty( $preserved ) ) {
			update_option( 'mvs_cpt_id_collisions', $preserved, false );
		}

		// A clean install has nothing to move, so it logs nothing. Kept
		// collisions need the owner's attention; a plain cleanup is info only.
		if ( 0 === $migrated && empty( $preserved ) && 0 === $orphan_terms ) {
			return;
		}

		if ( class_exists( '\\WPMediaVerse\\Services\\LoggerService' ) ) {
			$message = 'v26 evicted album/collection rows from mvs_media_index';
			$details = array(
				'rows_removed'     => $migrated,
				'collisions_kept'  => count( $preserved ),
				'collision_ids'    => $preserved,
				'orphan_term_rows' => $orphan_terms,
			);
			if ( empty( $preserved ) ) {
				\WPMediaVerse\Services\LoggerService::info( 'migration', $message, $details );
			} else {
				\WPMediaVerse\Services\LoggerService::warning( 'migration', $message, $details );
			}
		}
	}

	/**
	 * Option recording that the legacy-document quarantine has run.
	 *
	 * The quarantine is the one step in v27 that is NOT naturally idempotent:
	 * re-running it after the document library ships would re-type real member
	 * documents as legacy. The version gate already runs each migration once, but
	 * this makes the property hold no matter how the method is invoked, which is
	 * what the test asserts.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	const LEGACY_QUARANTINE_OPTION = 'mvs_legacy_documents_quarantined';

	/**
	 * Migration v27 — quarantine the catch-all rows, then open the document schema.
	 *
	 * ORDER MATTERS AND IS NOT COSMETIC. The quarantine runs FIRST, before anything
	 * can create a real document row. Until 1.2.3 `UploadService::get_media_type()`
	 * returned 'document' for anything that was not image/video/audio — an inverse
	 * allowlist — so on a site that ran with PDFs enabled, `media_type='document'`
	 * means "we could not classify this", not "a member uploaded a document". The
	 * document library is about to give that exact string a real meaning, and the
	 * two populations must be separated before they can ever mix.
	 *
	 * WHY THEY STAY VISIBLE. `legacy_document` is in `MediaTypes::MEDIA_LIBRARY`, so
	 * these rows keep appearing everywhere they appear today. That is deliberate:
	 * members can see them in their libraries right now, and dropping them from
	 * listings would delete content from a member's library on upgrade — a visible
	 * regression on precisely the sites this protects, and the kind of
	 * default-behaviour change Production Rule 3 forbids. They are NOT in
	 * `DOCUMENTS`: they never passed `DocumentTypes::resolve()`, have no folder and
	 * no extraction, so the document library must not claim them. Adopting them is a
	 * deliberate, owner-initiated migration, never an upgrade side effect.
	 *
	 * The remaining three steps are additive DDL — a column and two indexes, each
	 * guarded so a partial prior run resumes cleanly. `search_text` is deliberately
	 * NOT here: it lives on the `mvs_document_search` side table (P8.1), because a
	 * longtext + FULLTEXT on `mvs_media_index` would put that cost on the hottest
	 * table in the product for every media write on the site.
	 *
	 * Design: plan/document-library.md §2; what shipped, §19.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	private function migrate_to_27(): void {
		global $wpdb;

		$index = $wpdb->prefix . 'mvs_media_index';

		// 1. Quarantine, once and once only. See LEGACY_QUARANTINE_OPTION.
		if ( ! get_option( self::LEGACY_QUARANTINE_OPTION ) ) {
			$quarantined = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"UPDATE {$index} SET media_type = %s WHERE media_type = %s",
					\WPMediaVerse\Core\MediaTypes::LEGACY_DOCUMENT,
					'document'
				)
			);

			update_option(
				self::LEGACY_QUARANTINE_OPTION,
				array(
					'rows' => $quarantined,
					'at'   => current_time( 'mysql', true ),
				),
				false
			);

			if ( $quarantined > 0 && class_exists( '\\WPMediaVerse\\Services\\LoggerService' ) ) {
				\WPMediaVerse\Services\LoggerService::error(
					'migration',
					'v27 quarantined pre-1.2.3 catch-all rows as legacy_document',
					array( 'rows' => $quarantined )
				);
			}
		}

		// 2. folder_id — documents only, 0 means "at the drive root". Separate from
		// album_id on purpose (design §2): an item is in an album OR a folder, the
		// two id spaces are unrelated, and overloading one column would make every
		// drive query depend on knowing which meaning was stored.
		if ( ! $this->column_exists( $index, 'folder_id' ) ) {
			$prev_show = $wpdb->show_errors( false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$index} ADD COLUMN folder_id bigint(20) unsigned NOT NULL DEFAULT 0" );
			$wpdb->show_errors( $prev_show );
		}

		// 3. KEY doc_listing IS the drive query verbatim, left-to-right —
		// WHERE media_type=? AND folder_id=? AND status=? ORDER BY created_at.
		// Without it the drive degrades to a scan of the whole media table at
		// exactly the sites with the most documents.
		$this->add_index_if_missing( $index, 'doc_listing', 'doc_listing (media_type, folder_id, status, created_at)' );

		// 4. KEY type_file backs "every PDF in this drive" without a scan.
		$this->add_index_if_missing( $index, 'type_file', 'type_file (media_type, file_type)' );
	}

	/**
	 * Add an index unless a key of that name already exists WITH THE RIGHT COLUMNS.
	 *
	 * Extracted rather than inlined twice: v25 and v27 both needed this SHOW INDEX
	 * guard, and a second copy of a guarded ALTER is how one of them ends up
	 * unguarded later.
	 *
	 * THE SHAPE CHECK IS NOT DEFENSIVE PADDING — it is the fix for a defect this
	 * method shipped with, found on 2026-08-19 by reading `SHOW INDEX` on a real
	 * database instead of trusting the migration that wrote it. The name-only
	 * test made a degraded index permanent, and silently:
	 *
	 *   1. v29 adds `drive_type`/`drive_id` and `KEY drive_listing` over six
	 *      columns including them.
	 *   2. Anything later drops those two columns — the 2026-08-15 upgrade
	 *      rehearsal did exactly this on purpose, and a restored dump from a
	 *      mixed version or a host tool does it by accident. **MySQL does not
	 *      drop the index; it rewrites it down to the surviving columns**, so
	 *      `drive_listing` becomes `(media_type, folder_id, status, created_at)`
	 *      — a byte-identical duplicate of `doc_listing`, paying write cost on
	 *      the hottest table in the product for nothing.
	 *   3. The columns come back. This method sees the NAME, returns true, and
	 *      the six-column index is never rebuilt.
	 *
	 * The site is then permanently missing the index its own code comments
	 * promise it has, and the deep-OFFSET soft spot on a large Space drive is
	 * open again with nothing to indicate it. Nobody would look, because the
	 * migration reports success.
	 *
	 * So: compare the actual column list, and rebuild when it differs. The DROP
	 * costs a rebuild on a big table, but it only runs when the shape is already
	 * wrong — and a wrong index is not cheaper than the right one, it is a write
	 * cost buying nothing.
	 *
	 * @since 2.4.0
	 *
	 * @param string $table      Full table name (with prefix).
	 * @param string $key_name   Index name to test for.
	 * @param string $definition Index definition, e.g. "name (col_a, col_b)".
	 * @return bool True when the index exists, with the right columns, after this call.
	 */
	private function add_index_if_missing( string $table, string $key_name, string $definition ): bool {
		global $wpdb;

		$have = $this->index_columns( $table, $key_name );
		$want = $this->definition_columns( $definition );

		if ( $have ) {
			if ( $have === $want ) {
				return true;
			}

			// Wrong shape under the right name. Drop it, then fall through and
			// build the one the definition asks for.
			$prev_drop = $wpdb->show_errors( false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and every caller passes a literal key name and definition
			$wpdb->query( "ALTER TABLE {$table} DROP KEY `{$key_name}`" );
			$wpdb->show_errors( $prev_drop );
		}

		$prev_show = $wpdb->show_errors( false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and every caller passes a literal key name and definition
		$wpdb->query( "ALTER TABLE {$table} ADD KEY {$definition}" );
		$wpdb->show_errors( $prev_show );

		return $this->index_columns( $table, $key_name ) === $want;
	}

	/**
	 * The columns an existing index is built over, in order.
	 *
	 * Ordered by `Seq_in_index`, because the ORDER is the index: the same four
	 * columns in a different sequence serve a different query.
	 *
	 * @since 2.4.0
	 *
	 * @param string $table    Full table name.
	 * @param string $key_name Index name.
	 * @return string[] Lower-cased column names, empty when the index is absent.
	 */
	private function index_columns( string $table, string $key_name ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $key_name ),
			ARRAY_A
		);

		if ( ! $rows ) {
			return array();
		}

		usort(
			$rows,
			static function ( $a, $b ) {
				return (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'];
			}
		);

		return array_map(
			static function ( $row ) {
				return strtolower( (string) $row['Column_name'] );
			},
			$rows
		);
	}

	/**
	 * The columns a definition string asks for, in order.
	 *
	 * Parses `name (col_a, col_b(150))` — the prefix length is dropped, since
	 * `SHOW INDEX` reports it in `Sub_part` rather than in `Column_name` and
	 * comparing the two lists is the whole point.
	 *
	 * @since 2.4.0
	 *
	 * @param string $definition Index definition.
	 * @return string[] Lower-cased column names.
	 */
	private function definition_columns( string $definition ): array {
		if ( ! preg_match( '/\((.*)\)\s*$/s', $definition, $matches ) ) {
			return array();
		}

		$columns = array();

		foreach ( explode( ',', $matches[1] ) as $column ) {
			$column = strtolower( trim( $column ) );
			$column = preg_replace( '/\s*\(\d+\)$/', '', $column );
			$column = trim( (string) $column, '`' );

			if ( '' !== $column ) {
				$columns[] = $column;
			}
		}

		return $columns;
	}

	/**
	 * Migration v29 — the drive columns (Phase 11 G1).
	 *
	 * A document uploaded to a Space root today stores only `post_author`, so it
	 * would appear in the UPLOADER'S personal drive rather than the Space
	 * library. Personal root listing is `folder_id = 0 AND post_author = %d`, and
	 * that coincidence — ownership doubling as scoping — is the gap.
	 *
	 * COLUMNS, NOT POST META, per §23.2 G1: every listing this feature needs is
	 * drive-scoped, and drive-scoped listing through post meta is a join that
	 * degrades exactly as a Space library grows. Albums use meta because albums
	 * are `wp_posts` and few; documents live here and are not.
	 *
	 * THE INDEX SHIPS WITH THE COLUMNS, and that is the part easy to miss.
	 * `KEY doc_listing` is `(media_type, folder_id, status, created_at)` — once
	 * root listing is keyed on the drive, the two new columns land AFTER its
	 * prefix and cannot be used, so §12's "the index is the drive query verbatim"
	 * would quietly stop being true, visible only on a large Space.
	 * `drive_documents()` already carried a measured comment saying the clean fix
	 * is an index this table does not have and "belongs in its own migration
	 * rather than riding along with a UI phase". This is that migration.
	 *
	 * THE BACKFILL IS BOUNDED. Stamping every row in one pass is an unbounded
	 * UPDATE on the hottest table in the product; a site with a large library
	 * would hang its own upgrade. It runs in batches from a cursor, continued by
	 * cron, and the default (`user` / 0) is a safe resting state throughout: an
	 * unstamped row is resolved by `post_author` exactly as it is today.
	 *
	 * @since 2.4.0
	 */
	private function migrate_to_29(): void {
		global $wpdb;

		$index = $wpdb->prefix . 'mvs_media_index';

		if ( ! $this->column_exists( $index, 'drive_type' ) ) {
			$prev = $wpdb->show_errors( false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$index} ADD COLUMN drive_type varchar(20) NOT NULL DEFAULT 'user'" );
			$wpdb->show_errors( $prev );
		}

		if ( ! $this->column_exists( $index, 'drive_id' ) ) {
			$prev = $wpdb->show_errors( false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "ALTER TABLE {$index} ADD COLUMN drive_id bigint(20) unsigned NOT NULL DEFAULT 0" );
			$wpdb->show_errors( $prev );
		}

		// The drive query verbatim, left-to-right:
		// WHERE media_type=? AND drive_type=? AND drive_id=? AND folder_id=?
		// AND status=? ORDER BY created_at
		$this->add_index_if_missing(
			$index,
			'drive_listing',
			'drive_listing (media_type, drive_type, drive_id, folder_id, status, created_at)'
		);

		// Kick the bounded backfill off. It is idempotent and resumable, so an
		// interrupted upgrade simply continues on the next tick.
		if ( ! get_option( self::DRIVE_BACKFILL_OPTION ) ) {
			update_option( self::DRIVE_BACKFILL_OPTION, 0, false );
		}

		Jobs::at_once( time() + self::DRIVE_BACKFILL_FIRST_DELAY, self::DRIVE_BACKFILL_HOOK );
	}

	/**
	 * v30 — device tokens for native push notifications.
	 *
	 * Stores one row per (user, device) so the notification pipeline can dispatch
	 * a push to a member's registered devices. The plugin OWNS the tokens and
	 * fires the dispatch signal; the actual FCM/APNs send is a delivery
	 * integration's job (credentials + platform SDKs live off the plugin).
	 */
	private function migrate_to_30(): void {
		global $wpdb;

		$prefix          = $wpdb->prefix;
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$prefix}mvs_device_tokens (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				platform varchar(20) NOT NULL,
				token varchar(255) NOT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY user_id (user_id)
			) {$charset_collate};"
		);
	}

	/**
	 * Stamp one batch of rows with their personal drive.
	 *
	 * Personal drives only — every existing row belongs to the member who
	 * uploaded it, which is precisely what makes the backfill safe to do in
	 * arrears. Space drives do not exist yet; when they do, ingest stamps them at
	 * write time and this never sees them.
	 *
	 * Keyset pagination on `media_id`, not OFFSET: an offset walk over a table
	 * being written to skips rows, and skipping here means a document that never
	 * gets a drive.
	 *
	 * @since 2.4.0
	 *
	 * @return int Rows stamped in this batch.
	 */
	public static function backfill_drive_columns(): int {
		global $wpdb;

		$cursor = (int) get_option( self::DRIVE_BACKFILL_OPTION, 0 );

		if ( $cursor < 0 ) {
			return 0;
		}

		$index = $wpdb->prefix . 'mvs_media_index';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT media_id, post_author FROM {$index}
				  WHERE media_id > %d AND drive_id = 0
				  ORDER BY media_id ASC
				  LIMIT %d",
				$cursor,
				self::DRIVE_BACKFILL_BATCH
			)
		);

		if ( ! $rows ) {
			// -1 marks "finished" so a restart does not rescan the whole table.
			update_option( self::DRIVE_BACKFILL_OPTION, -1, false );

			return 0;
		}

		$stamped = 0;
		$highest = $cursor;

		foreach ( $rows as $row ) {
			$media_id = (int) $row->media_id;
			$author   = (int) $row->post_author;
			$highest  = max( $highest, $media_id );

			if ( $author <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$index,
				array(
					'drive_type' => 'user',
					'drive_id'   => $author,
				),
				array( 'media_id' => $media_id ),
				array( '%s', '%d' ),
				array( '%d' )
			);

			++$stamped;
		}

		update_option( self::DRIVE_BACKFILL_OPTION, $highest, false );

		// More to do — come back for it.
		Jobs::at_once( time() + self::DRIVE_BACKFILL_NEXT_DELAY, self::DRIVE_BACKFILL_HOOK );

		return $stamped;
	}

	/**
	 * Migration v28 — clear hard-refused MIME types out of the stored
	 * `mvs_allowed_file_types`.
	 *
	 * Every install predating 1.2.3 still carries `application/pdf` in that
	 * option. The settings grid no longer offers PDF and the upload path refuses it, but
	 * neither half covers an install whose option ALREADY contains it — so the
	 * picker goes on advertising PDF to members, the server goes on refusing it,
	 * and the owner has no way to stop it: PDF is absent from the grid so there
	 * is no box to untick, and the sanitizer's preserve-custom-types rule
	 * (correct in itself) writes it back on every save. The stored value is
	 * unreachable by any admin action.
	 *
	 * Nothing is lost: the media path has refused these types since 1.2.3, so
	 * removing them from the option removes an entry that only ever produced a
	 * failed upload. PDFs belong in the document library, which accepts them.
	 *
	 * Idempotent — re-running finds nothing to strip. A site that genuinely wants
	 * one of these back can still add it through the `mvs_allowed_file_types`
	 * filter, which this does not touch.
	 *
	 * @since 2.4.0
	 */
	private function migrate_to_28(): void {
		$stored = get_option( 'mvs_allowed_file_types', null );

		if ( null === $stored || '' === $stored ) {
			return;
		}

		$types  = array_filter( array_map( 'trim', explode( ',', (string) $stored ) ) );
		$closed = array_values( array_diff( $types, \WPMediaVerse\Services\UploadService::hard_refused_mimes() ) );

		if ( count( $closed ) === count( $types ) ) {
			return;
		}

		update_option( 'mvs_allowed_file_types', implode( ',', $closed ) );
	}

	/**
	 * Migration v31 — write the drive onto rows that were inserted without one.
	 *
	 * `MediaRepository::insert()` defaulted status, privacy, moderation and
	 * created_at but not the drive, so any caller that did not pass it landed on
	 * the column default `drive_id = 0`. The default is fixed at the write side;
	 * this settles the rows already stored.
	 *
	 * Safe because it writes the value the read side ALREADY returns:
	 * `PermissionService::drive_of()` falls back to `post_author` when
	 * `drive_id` is 0, so every one of these rows already behaves as if it were
	 * on its author's personal drive. This makes the stored data agree with the
	 * computed answer — no behaviour changes, the mask just stops being needed.
	 *
	 * Scoped to `drive_type = 'user'` on purpose. A non-personal drive (a Space)
	 * is never the author, so a zero there is a different problem and guessing
	 * would put a document on the wrong drive — those are left for a human.
	 *
	 * @since 2.4.1
	 */
	private function migrate_to_31(): void {
		global $wpdb;

		$index = $wpdb->prefix . 'mvs_media_index';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$index}
			SET drive_id = post_author
			WHERE drive_id = 0
			AND drive_type = 'user'
			AND post_author > 0"
		);
	}

	/**
	 * Migration v32 - clear rows that outlived their media.
	 *
	 * Rows written before delete_cascade() purged every MEDIA_CHILD_TABLES
	 * table, and before the linkage table had delete-time listeners, still point
	 * at nothing. Invisible to members, dead weight in the database. The
	 * cascade's own list drives this, so it clears exactly what a delete would
	 * have. The orphan rule itself, including the album/collection exemption,
	 * is MediaRepository::delete_rows_without_media(), shared with Pro's v16.
	 *
	 * Messages are excluded - see MEDIA_CHILD_TABLES.
	 *
	 * @since 2.4.2
	 */
	private function migrate_to_32(): void {
		global $wpdb;

		$repo   = new \WPMediaVerse\Repository\MediaRepository();
		$tables = \WPMediaVerse\Repository\MediaRepository::MEDIA_CHILD_TABLES;

		$tables[] = 'mvs_bp_activity_media';
		foreach ( $tables as $table ) {
			$repo->delete_rows_without_media( $table );
		}

		// Links to BuddyPress activities deleted without an id in the delete
		// args, which the pre-2.4.2 hook missed. Only `bp_activity`-typed rows:
		// a BuddyNext `bn_post` id is not a BP activity id.
		$activity = $wpdb->prefix . 'bp_activity';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $activity === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $activity ) ) ) ) {
			$links = $wpdb->prefix . 'mvs_bp_activity_media';
			// ponytail: one unbounded DELETE; the linkage table is small next to the
			// media tables. Batch it like delete_rows_without_media() if a site
			// ever proves otherwise.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
			$wpdb->query( "DELETE FROM {$links} WHERE object_type = 'bp_activity' AND NOT EXISTS ( SELECT 1 FROM {$activity} a WHERE a.id = {$links}.activity_id )" );
		}
	}

	/**
	 * Migration v33 - the document<->space link table.
	 *
	 * A document has ONE home drive (mvs_media_index.drive_type/drive_id). This
	 * join lets the same document appear in additional Spaces without a second
	 * copy, mirroring Eventonomy's event<->space model: the space Files tab
	 * unions its native rows with the rows linked here, and the link itself
	 * grants that space's members view access (PermissionService honours it).
	 *
	 * PRIMARY KEY (media_id, space_id) makes a link idempotent - re-linking is a
	 * no-op, not a duplicate. KEY space_id serves the listing union
	 * (WHERE space_id = X). `added_by`/`added_at` are for the "linked by" line
	 * and moderation. Cleanup is free: the table is in
	 * MediaRepository::MEDIA_CHILD_TABLES, so delete_cascade() and the orphan
	 * sweep (migrate_to_32 / Pro v16) already cover it.
	 *
	 * @since 2.5.1
	 */
	private function migrate_to_33(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$prefix}mvs_media_spaces (
				media_id bigint(20) unsigned NOT NULL,
				space_id bigint(20) unsigned NOT NULL,
				added_by bigint(20) unsigned NOT NULL DEFAULT 0,
				added_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (media_id, space_id),
				KEY space_id (space_id)
			) {$charset_collate};"
		);
	}

	/**
	 * Migration v34 — drop the `exif_raw` meta nobody ever read.
	 *
	 * Every upload wrote the extracted EXIF block to meta (GPS and MakerNote
	 * already removed), and no template, REST field, admin screen or Pro surface
	 * ever read it back: dead weight on every row, and camera metadata retained
	 * for no purpose. 2.5.1 stops writing it; this clears what is already there.
	 *
	 * Deleted in batches keyed on the indexed `meta_key` column so a library with
	 * a large upload history does not hold one long-running DELETE.
	 *
	 * @since 2.5.1
	 */
	private function migrate_to_34(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_media_meta';

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted = $wpdb->query(
				$wpdb->prepare( "DELETE FROM {$table} WHERE meta_key = %s LIMIT 1000", 'exif_raw' )
			);
		} while ( 1000 === (int) $deleted );
	}

	/**
	 * Migration v35 — repair an AI budget cap that saving the settings zeroed.
	 *
	 * `mvs_ai_cost_per_call` was registered in the AI settings group with no
	 * field, so WordPress wrote null -> 0 for it on the owner's first Save of
	 * that tab. Every AI call was then costed at zero, the monthly budget could
	 * never be reached, and the Stats page reported $0.00 spent no matter how
	 * much the provider actually billed.
	 *
	 * 2.5.1 stops registering it. This clears the zero it left behind, so the
	 * read falls back to the real estimate again. A stored cost of zero is never
	 * a legitimate setting - it is exactly the corruption - so only that case is
	 * removed, and a value someone set deliberately is left alone.
	 *
	 * @since 2.5.1
	 */
	private function migrate_to_35(): void {
		$stored = get_option( 'mvs_ai_cost_per_call', null );

		if ( null !== $stored && (float) $stored <= 0 ) {
			delete_option( 'mvs_ai_cost_per_call' );
		}
	}

	/**
	 * Migration v36 — drop the telemetry options with the feature.
	 *
	 * The counter service was never instrumented: `capture()` had no callers,
	 * and nothing could read the counters back, so ticking "Help improve
	 * MediaVerse" recorded nothing and the report its description asked owners
	 * to share could not be produced. 2.5.1 removes the setting and the
	 * service; these rows are what it left in wp_options.
	 *
	 * @since 2.5.1
	 */
	private function migrate_to_36(): void {
		delete_option( 'mvs_telemetry_enabled' );
		delete_option( 'mvs_telemetry_counters' );
		delete_option( 'mvs_telemetry_since' );
	}

	/**
	 * Migration v37 — big-site indexes (50k media / 10k members target).
	 *
	 * Several hot lookups had no matching index: per-media activity /
	 * notification / album-item rows, per-user view history, error-log
	 * retention deletes (`LoggerService::prune()`), the reports moderation
	 * queue filtered by status and sorted by date, and the follow/favorite
	 * list views (`FollowService::get_followers()` / `get_following()` both
	 * `ORDER BY created_at DESC`; `FavoriteService::get_user_favorites()`
	 * defaults to the same). Idempotent via `add_index_if_missing()`
	 * (SHOW INDEX guard, same pattern as v21/v25/v27/v29) — safe to rerun.
	 *
	 * @since 2.6.0
	 */
	private function migrate_to_37(): void {
		global $wpdb;

		$prefix = $wpdb->prefix;

		$this->add_index_if_missing( $prefix . 'mvs_activity', 'media_id', 'media_id (media_id)' );
		$this->add_index_if_missing( $prefix . 'mvs_notifications', 'media_id', 'media_id (media_id)' );
		$this->add_index_if_missing( $prefix . 'mvs_notifications', 'actor_id', 'actor_id (actor_id)' );
		$this->add_index_if_missing( $prefix . 'mvs_album_items', 'media_id', 'media_id (media_id)' );
		$this->add_index_if_missing( $prefix . 'mvs_media_views', 'user_id', 'user_id (user_id)' );
		$this->add_index_if_missing( $prefix . 'mvs_error_log', 'created_at', 'created_at (created_at)' );
		$this->add_index_if_missing( $prefix . 'mvs_reports', 'status_created', 'status_created (status, created_at)' );
		$this->add_index_if_missing( $prefix . 'mvs_follows', 'follower_created', 'follower_created (follower_id, created_at)' );
		$this->add_index_if_missing( $prefix . 'mvs_follows', 'following_created', 'following_created (following_id, created_at)' );
		$this->add_index_if_missing( $prefix . 'mvs_favorites', 'user_created', 'user_created (user_id, created_at)' );

		// AI usage moved from one autoloaded array (mvs_ai_usage) to per-month,
		// per-field rows (AIService::usage_field_option()). Carry the existing
		// counters over, or an upgrade mid-month would reset spend to zero and
		// let the site run past its monthly AI budget.
		$legacy = get_option( 'mvs_ai_usage', null );
		if ( is_array( $legacy ) ) {
			foreach ( $legacy as $month => $fields ) {
				if ( ! is_string( $month ) || ! preg_match( '/^\d{4}-\d{2}$/', $month ) || ! is_array( $fields ) ) {
					continue;
				}
				foreach ( array( 'calls', 'success', 'failed', 'cost' ) as $field ) {
					if ( isset( $fields[ $field ] ) ) {
						add_option( 'mvs_ai_usage_' . $month . '_' . $field, (float) $fields[ $field ], '', false );
					}
				}
			}
			delete_option( 'mvs_ai_usage' );
		}
	}

	/**
	 * Migration v38 - remove per-media access rules (2.6.0).
	 *
	 * MediaVerse is not a membership plugin: privacy plus sharing with people
	 * or a group is the whole access model, and the rules (role, capability,
	 * membership, code, price) and the Lock Overlay block are gone.
	 *
	 * Rules could lock an item that was otherwise public, so dropping them
	 * alone would publish it. Every item that had a rule is first set to
	 * private (only the owner and moderators), which is never broader than
	 * what the rules allowed; the owner can loosen it. `mvs_access_grants`
	 * stays: document sharing reads and writes it.
	 *
	 * @since 2.6.0
	 */
	private function migrate_to_38(): void {
		global $wpdb;

		$rules = $wpdb->prefix . 'mvs_access_rules';

		// A site that never had the table reads no rows here.
		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: $rules is the prefixed table name; the rest is a literal
		$locked = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT media_id FROM {$rules}" ) );
		$wpdb->suppress_errors( $suppressed );
		$repo  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$index = $wpdb->prefix . 'mvs_media_index';

		foreach ( $locked as $media_id ) {
			if ( $media_id <= 0 ) {
				continue;
			}
			$privacy = (string) $repo->get_raw( $media_id, 'privacy' );
			if ( in_array( $privacy, array( 'private', 'dm' ), true ) ) {
				continue;
			}
			if ( '' !== (string) $repo->get_raw( $media_id, 'media_type' ) ) {
				// Media: through the repository so the privacy-change hook runs
				// (a public cloud copy is brought back to local storage).
				$repo->set( $media_id, 'privacy', 'private' );
			} else {
				// An album or collection keeps its privacy on a type-less index row.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update( $index, array( 'privacy' => 'private' ), array( 'media_id' => $media_id ) );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "DROP TABLE IF EXISTS {$rules}" );
	}

	/**
	 * Migration v39 - member email defaults (2.6.0).
	 *
	 * A new install starts with the emails in EmailService::NEW_SITE_ON on and the rest off. A site updating to
	 * 2.6.0 starts with them all off, so an update does not suddenly email every member; the owner turns them on in
	 * Settings > General > Emails (owner decision). add_option() never overwrites a choice already made.
	 *
	 * @since 2.6.0
	 */
	private function migrate_to_39(): void {
		foreach ( \WPMediaVerse\Services\EmailService::TYPES as $type => $option ) {
			$on = 0 === $this->started_from && in_array( $type, \WPMediaVerse\Services\EmailService::NEW_SITE_ON, true );
			add_option( $option, $on ? '1' : '0' );
		}
	}

	/**
	 * Migration v40 - one album per photo, and each photo's own privacy (2.6.0).
	 *
	 * A photo in an album now shows with the album's privacy in both directions,
	 * and belongs to one album. This puts existing data in
	 * that shape without changing what anyone sees:
	 *
	 *  1. membership rows for albums that no longer exist are removed;
	 *  2. a photo in several albums keeps only the one it joined last;
	 *  3. every photo's album_id pointer is set from its membership (it had
	 *     drifted: 0, or a deleted album, on real data);
	 *  4. every photo in an album records its CURRENT privacy as its own, so
	 *     leaving the album restores it.
	 *
	 * Nothing's privacy changes here. The old clamp only tightened, so a photo a
	 * member set private in a public album is still private after the update;
	 * the album rule applies the next time that album or its photos change.
	 * An update must not publish what the owner did not ask to publish.
	 *
	 * @since 2.6.0
	 */
	private function migrate_to_40(): void {
		global $wpdb;

		$items = $wpdb->prefix . 'mvs_album_items';
		$index = $wpdb->prefix . 'mvs_media_index';
		$meta  = $wpdb->prefix . 'mvs_media_meta';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "DELETE ai FROM {$items} ai LEFT JOIN {$wpdb->posts} p ON p.ID = ai.album_id AND p.post_type = 'mvs_album' WHERE p.ID IS NULL" );

		$wpdb->query(
			"DELETE ai FROM {$items} ai
			 JOIN {$items} newer ON newer.media_id = ai.media_id
			  AND ( newer.added_at > ai.added_at OR ( newer.added_at = ai.added_at AND newer.id > ai.id ) )"
		);

		$wpdb->query(
			"UPDATE {$index} m LEFT JOIN {$items} ai ON ai.media_id = m.media_id
			 SET m.album_id = COALESCE( ai.album_id, 0 )
			 WHERE m.album_id <> COALESCE( ai.album_id, 0 )"
		);

		$wpdb->query(
			"INSERT IGNORE INTO {$meta} ( media_id, meta_key, meta_value )
			 SELECT ai.media_id, 'own_privacy', IF( m.privacy = '', 'public', m.privacy )
			 FROM {$items} ai JOIN {$index} m ON m.media_id = ai.media_id"
		);
		// phpcs:enable
	}

	/**
	 * Migration v41 - BuddyPress posts of legacy "logged-in only" media.
	 *
	 * The legacy `loggedin` level is the Members audience, but its activity
	 * level was stored as 0 (public), so signed-out visitors saw those posts.
	 * Any post that holds such an item and still reads 0 now reads Members (20);
	 * stricter posts are left as they are.
	 *
	 * @since 2.6.2
	 */
	private function migrate_to_41(): void {
		global $wpdb;

		$activity_meta = $wpdb->base_prefix . 'bp_activity_meta';
		if ( $activity_meta !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_meta ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$index = $wpdb->prefix . 'mvs_media_index';
		$meta  = $wpdb->prefix . 'mvs_media_meta';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$activity_meta} am
			 JOIN {$meta} mm ON mm.meta_key = 'bp_activity_id' AND mm.meta_value = am.activity_id
			 JOIN {$index} mi ON mi.media_id = mm.media_id AND mi.privacy = 'loggedin'
			 SET am.meta_value = '20'
			 WHERE am.meta_key = '_mvs_activity_privacy_level' AND ( am.meta_value = '0' OR am.meta_value = '' )"
		);
		// phpcs:enable
	}

	/**
	 * Migration v42 - look up media meta by value.
	 *
	 * Galleries find their siblings by the shared `media_group` value, which the
	 * primary key (media_id, meta_key) cannot answer. 64 characters covers the
	 * group ids and keeps the key well under every engine's prefix limit.
	 *
	 * Without it the gallery listing takes seconds on a large site. Idempotent
	 * (SHOW INDEX guard), add-only, the same privilege that created the table.
	 *
	 * @since 2.6.2
	 */
	private function migrate_to_42(): void {
		global $wpdb;

		$meta = $wpdb->prefix . 'mvs_media_meta';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
		if ( $wpdb->get_var( "SHOW INDEX FROM {$meta} WHERE Key_name = 'meta_value_lookup'" ) ) {
			return;
		}

		$prev_show = $wpdb->show_errors( false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL
		$wpdb->query( "ALTER TABLE {$meta} ADD KEY meta_value_lookup (meta_key, meta_value(64))" );
		$wpdb->show_errors( $prev_show );
	}

	/**
	 * Migration v43 - find the messages that use a file.
	 *
	 * Chat files are checked against the messages that show them on every view,
	 * and the daily sweeps ask which files no message uses; without these keys
	 * each check reads the whole messages table.
	 *
	 * Idempotent (SHOW INDEX guard per key), add-only.
	 *
	 * @since 2.6.2
	 */
	private function migrate_to_43(): void {
		global $wpdb;

		$messages = $wpdb->prefix . 'mvs_messages';
		$prev     = $wpdb->show_errors( false );
		foreach ( array( 'media_id', 'attachment_id' ) as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$messages} WHERE Key_name = %s", $column ) ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: schema migration, prefixed table name and fixed DDL; the column comes from a literal list
				$wpdb->query( "ALTER TABLE {$messages} ADD KEY {$column} ({$column})" );
			}
		}
		$wpdb->show_errors( $prev );
	}

	/**
	 * Migration v44 - move pre-2.6.2 chat files to attachment_id.
	 *
	 * Before 2.6.2 a file sent from the device was stored as a WordPress
	 * attachment but its id was written to media_id, which points at the media
	 * index. Those messages show the file as gone, and as the index grows the
	 * stale ids start matching real media, which would show participants an
	 * unrelated item. A row is moved only when its id is an attachment the
	 * sender uploaded within a day of the message, and the index has no media
	 * with that id from the same sender at that time.
	 *
	 * Idempotent: moved rows have media_id NULL and no longer match.
	 *
	 * @since 2.6.3
	 */
	private function migrate_to_44(): void {
		global $wpdb;

		$messages = $wpdb->prefix . 'mvs_messages';
		$index    = $wpdb->prefix . 'mvs_media_index';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$messages} m
			 INNER JOIN {$wpdb->posts} p
			    ON p.ID = m.media_id
			   AND p.post_type = 'attachment'
			   AND p.post_author = m.sender_id
			   AND ABS( TIMESTAMPDIFF( HOUR, p.post_date_gmt, m.created_at ) ) <= 24
			 LEFT JOIN {$index} i
			    ON i.media_id = m.media_id
			   AND i.post_author = m.sender_id
			   AND ABS( TIMESTAMPDIFF( HOUR, i.created_at, m.created_at ) ) <= 24
			 SET m.attachment_id = m.media_id, m.media_id = NULL
			 WHERE m.media_id > 0
			   AND ( m.attachment_id IS NULL OR m.attachment_id = 0 )
			   AND m.message_type <> 'media_share'
			   AND i.media_id IS NULL"
		);
	}
}
