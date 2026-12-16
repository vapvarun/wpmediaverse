<?php
/**
 * Every hook Free hands to the scheduler is in a Deactivator list (2.8.1).
 *
 * Deactivate cancels or keeps a job, and uninstall deletes its rows, only by these lists. mvs_purge_edge_copy shipped
 * in neither, so a purge that ran while MediaVerse was off found no handler and its rows outlived uninstall.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Activator;
use WPMediaVerse\Core\Deactivator;
use WPMediaVerse\Core\Jobs;
use WPMediaVerse\Services\StorageService;

class ScheduledHooksListedTest extends WP_UnitTestCase {

	/**
	 * Hook => first call site, for every Jobs:: / Action Scheduler / WP-Cron scheduling call in includes/.
	 *
	 * @return array<string, string>
	 */
	private function scheduled_hooks(): array {
		$pattern = '/(?:Jobs::(?:async|async_once|at|at_once|ensure_recurring)|as_enqueue_async_action|as_schedule_single_action|as_schedule_recurring_action|wp_schedule_single_event|wp_schedule_event)\(\s*(?:[^,;]*?,\s*){0,2}?((?:self|static|\\\\?[A-Za-z_\\\\]+)::[A-Z_]+|\'mvs_[a-z_]+\')/';
		$found   = array();
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );

		foreach ( $files as $file ) {
			// Core/Jobs.php is the scheduler itself: it passes its callers' hooks through as variables.
			if ( '.php' !== substr( (string) $file, -4 ) || str_ends_with( (string) $file, '/Core/Jobs.php' ) ) {
				continue;
			}
			$src = (string) file_get_contents( (string) $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$src = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', $src );
			preg_match( '/^namespace\s+([^;]+);/m', $src, $ns );
			preg_match( '/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $src, $cl );
			$self = ( $ns[1] ?? '' ) . '\\' . ( $cl[1] ?? '' );
			preg_match_all( '/^use\s+([\\\\\w]+?)(?:\s+as\s+(\w+))?;/m', $src, $uses, PREG_SET_ORDER );
			$imports = array();
			foreach ( $uses as $use ) {
				$imports[ $use[2] ?? substr( (string) strrchr( '\\' . $use[1], '\\' ), 1 ) ] = $use[1];
			}

			if ( ! preg_match_all( $pattern, $src, $m ) ) {
				continue;
			}
			foreach ( $m[1] as $token ) {
				if ( "'" === $token[0] ) {
					$hook = trim( $token, "'" );
				} else {
					list( $class, $const ) = explode( '::', $token );
					if ( in_array( $class, array( 'self', 'static' ), true ) ) {
						$class = $self;
					} elseif ( '\\' === $class[0] ) {
						$class = ltrim( $class, '\\' );
					} elseif ( isset( $imports[ $class ] ) ) {
						$class = $imports[ $class ];
					} elseif ( ! class_exists( $class ) ) {
						$class = ( $ns[1] ?? '' ) . '\\' . $class;
					}
					$this->assertTrue( defined( "{$class}::{$const}" ), "Could not resolve {$token} in {$file}." );
					$hook = (string) constant( "{$class}::{$const}" );
				}
				$found[ $hook ] = $found[ $hook ] ?? basename( (string) $file );
			}
		}

		return $found;
	}

	public function test_every_scheduled_hook_is_cancelled_or_kept_by_deactivate(): void {
		$listed = array_merge( Deactivator::CRON_HOOKS, Deactivator::JOB_HOOKS );
		$found  = $this->scheduled_hooks();

		$this->assertContains( 'mvs_purge_edge_copy', array_keys( $found ), 'The scan must see the CDN purge job; a scan that finds nothing proves nothing.' );
		$this->assertGreaterThan( 10, count( $found ), 'The scan found too few scheduling calls to be trusted.' );

		$missing = array();
		foreach ( $found as $hook => $where ) {
			if ( ! in_array( $hook, $listed, true ) ) {
				$missing[] = "{$hook} ({$where})";
			}
		}

		$this->assertSame( array(), $missing, 'Scheduled hooks missing from Deactivator::CRON_HOOKS / JOB_HOOKS: ' . implode( ', ', $missing ) );
	}

	public function test_kept_jobs_are_also_cleared_on_uninstall(): void {
		$this->assertSame( array(), array_values( array_diff( Deactivator::STATE_JOB_HOOKS, Deactivator::JOB_HOOKS ) ), 'A STATE_JOB_HOOKS entry not in JOB_HOOKS is never deleted by uninstall.' );
		$this->assertContains( 'mvs_purge_edge_copy', Deactivator::STATE_JOB_HOOKS, 'The purge carries deleted files\' paths; deactivate must leave it pending.' );
	}

	private function purge_status( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id = %d", $id ) );
	}

	public function test_a_cdn_purge_survives_deactivation_is_queued_again_and_goes_on_uninstall(): void {
		global $wpdb;
		$args = array( array( '2026/12/gone.jpg', '2026/12/gone.webp' ), 'bunny' );
		$id   = as_enqueue_async_action( StorageService::PURGE_HOOK, $args, 'mvs' );

		$this->setExpectedDeprecated( Deactivator::class . '::clear_scheduled' );
		Deactivator::clear_scheduled( false );
		$this->assertSame( 'pending', $this->purge_status( $id ), 'Deactivation cancelled a CDN purge: the paths live only in that row.' );

		$listeners = $GLOBALS['wp_filter'][ StorageService::PURGE_HOOK ] ?? null;
		remove_all_actions( StorageService::PURGE_HOOK );
		\ActionScheduler::runner()->process_action( $id );
		$this->assertSame( 'failed', $this->purge_status( $id ), 'Fixture: with MediaVerse off nothing handles the purge.' );

		add_action( StorageService::PURGE_HOOK, '__return_null', 10, 2 );
		set_current_screen( 'dashboard' );
		set_transient( Activator::REQUEUE_TRANSIENT, 1, DAY_IN_SECONDS );
		Jobs::requeue_after_activation( Activator::REQUEUE_TRANSIENT, Deactivator::STATE_JOB_HOOKS );
		set_current_screen( 'front' );
		$this->assertSame( array( $args ), Jobs::pending_args( StorageService::PURGE_HOOK ), 'Reactivation did not queue the purge again.' );

		Deactivator::clear_scheduled( true );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = %s AND status = 'pending'", StorageService::PURGE_HOOK ) ), 'Uninstall left a pending purge row.' );

		remove_all_actions( StorageService::PURGE_HOOK );
		if ( $listeners ) {
			$GLOBALS['wp_filter'][ StorageService::PURGE_HOOK ] = $listeners; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		delete_transient( Activator::REQUEUE_TRANSIENT );
	}
}
