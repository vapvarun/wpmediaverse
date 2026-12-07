<?php
/**
 * The one daily housekeeping job for MediaVerse and MediaVerse Pro.
 *
 * @package WPMediaVerse
 * @since   2.8.0
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * One recurring Action Scheduler row a day instead of a daily or hourly event per sweep. Every sweep that can wait a
 * day listens on HOOK: log and view retention (through their old hook names, so existing listeners keep working),
 * due account deletions, and Pro's play-event pruning, replaced-document sweep and the stories and boosts backstops.
 *
 * Armed on action_scheduler_ensure_recurring_actions (Action Scheduler's own daily re-check), and after the 2.8.0
 * upgrade or an activation on the next scheduling request (the upgrade may run on a visitor's request, which never
 * schedules); never on a visitor's request.
 */
final class Maintenance {

	/**
	 * The daily hook.
	 */
	public const HOOK = 'mvs_daily_maintenance';

	/**
	 * Set by the upgrade and activation; the next scheduling request arms the job and deletes it.
	 */
	public const ARM_TRANSIENT = 'mvs_arm_daily_maintenance';

	/**
	 * Hook the arming and the runner.
	 */
	public static function register(): void {
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'arm' ) );
		add_action( self::HOOK, array( self::class, 'run' ), 1 );
		Jobs::when_ready( array( self::class, 'maybe_arm' ) );
	}

	/**
	 * Ask the next scheduling request to arm the job.
	 */
	public static function request_arm(): void {
		set_transient( self::ARM_TRANSIENT, 1, WEEK_IN_SECONDS );
	}

	/**
	 * Arm the job when an upgrade or activation asked for it and this request may schedule.
	 */
	public static function maybe_arm(): void {
		if ( ! Jobs::is_scheduling_request() || ! get_transient( self::ARM_TRANSIENT ) ) {
			return;
		}
		self::arm();
		delete_transient( self::ARM_TRANSIENT );
	}

	/**
	 * Make sure exactly one pending daily row exists.
	 */
	public static function arm(): void {
		Jobs::ensure_recurring( self::HOOK, time() + HOUR_IN_SECONDS, DAY_IN_SECONDS );
	}

	/**
	 * Fire the retention hooks that used to be their own daily events. Other sweeps listen on HOOK directly.
	 */
	public static function run(): void {
		/**
		 * Fires once a day to prune old MediaVerse log rows.
		 *
		 * @since 2.7.0
		 */
		do_action( 'mvs_prune_logs' );
		/**
		 * Fires once a day to purge view, activity and notification rows past their retention.
		 *
		 * @since 2.6.0
		 */
		do_action( 'mvs_purge_old_views' );
	}
}
