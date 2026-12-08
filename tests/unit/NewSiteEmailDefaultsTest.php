<?php
/**
 * A new site starts with the member emails a member needs; an update or a repair changes nothing.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Migrator;
use WPMediaVerse\Services\EmailService;

class NewSiteEmailDefaultsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		foreach ( EmailService::TYPES as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Run the v39 step as run() would after starting from the given version (-1: outside run(), as a repair does).
	 *
	 * @param int $started_from Version the run started from.
	 */
	private function migrate_39_from( int $started_from ): void {
		$migrator = new Migrator();
		$from     = new \ReflectionProperty( Migrator::class, 'started_from' );
		$step     = new \ReflectionMethod( Migrator::class, 'migrate_to_39' );
		if ( PHP_VERSION_ID < 80100 ) {
			$from->setAccessible( true );
			$step->setAccessible( true );
		}
		$from->setValue( $migrator, $started_from );
		$step->invoke( $migrator );
	}

	public function test_fresh_install_switches_on_the_four_and_leaves_new_follower_off(): void {
		$this->migrate_39_from( 0 );

		foreach ( EmailService::NEW_SITE_ON as $type ) {
			$this->assertSame( '1', get_option( EmailService::TYPES[ $type ] ), "$type should start on." );
		}
		$this->assertSame( array( 'battle_invite', 'document_shared', 'report_resolved', 'media_comment' ), EmailService::NEW_SITE_ON );
		$this->assertSame( '0', get_option( EmailService::TYPES['new_follower'] ), 'New follower stays bell-only.' );
	}

	public function test_a_repair_is_not_a_fresh_install(): void {
		$this->migrate_39_from( -1 );

		foreach ( EmailService::TYPES as $type => $option ) {
			$this->assertSame( '0', get_option( $option ), "A repair switched the $type email on." );
		}
	}

	public function test_run_remembers_where_it_started(): void {
		update_option( Migrator::VERSION_OPTION, Migrator::CURRENT_VERSION - 1 );
		$migrator = new Migrator();
		$migrator->run();
		$from = new \ReflectionProperty( Migrator::class, 'started_from' );
		if ( PHP_VERSION_ID < 80100 ) {
			$from->setAccessible( true );
		}
		$this->assertSame( Migrator::CURRENT_VERSION - 1, $from->getValue( $migrator ) );
	}
}
