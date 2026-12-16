<?php
/**
 * On a community host's site, a declared type the owner emails about is emailed by the host, exactly once.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class CommunityEmailFlagTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mvs_community_notification_types', array( $this, 'declare' ) );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_community_notification_types', array( $this, 'declare' ) );
		remove_all_filters( 'mvs_buddynext_active' );
		remove_all_filters( 'mvs_email_types' );
		delete_option( 'mvs_email_battle_invite' );
		parent::tear_down();
	}

	/** A Pro-style declaration: one emailable type, one that already answers itself. */
	public function declare( array $types ): array {
		$types['battle_invite'] = array( 'label' => 'Invites' );
		$types['custom_ping']   = array(
			'label' => 'Ping',
			'email' => true,
		);
		return $types;
	}

	private function declared(): array {
		return (array) apply_filters( 'mvs_community_notification_types', array() );
	}

	public function test_host_emails_a_declared_type_while_the_owner_switch_is_on(): void {
		add_filter( 'mvs_buddynext_active', '__return_true' );
		update_option( 'mvs_email_battle_invite', '1' );
		$this->assertTrue( $this->declared()['battle_invite']['email'] ?? null );

		update_option( 'mvs_email_battle_invite', '0' );
		$this->assertFalse( $this->declared()['battle_invite']['email'] ?? null, 'Owner switch off: no email.' );
	}

	public function test_no_host_email_when_the_plugin_sends_it_itself(): void {
		update_option( 'mvs_email_battle_invite', '1' );
		$this->assertFalse( $this->declared()['battle_invite']['email'] ?? null, 'No host: this plugin emails, the host must not.' );

		add_filter( 'mvs_buddynext_active', '__return_true' );
		add_filter(
			'mvs_email_types',
			static function ( array $types ): array {
				$types['battle_invite']['host_owned'] = false;
				return $types;
			}
		);
		$this->assertFalse( $this->declared()['battle_invite']['email'] ?? null, 'Plugin-sent type: the host must not email a second copy.' );
	}

	public function test_an_explicit_answer_and_media_types_are_left_alone(): void {
		add_filter( 'mvs_buddynext_active', '__return_true' );
		$declared = $this->declared();
		$this->assertTrue( $declared['custom_ping']['email'] );
		$this->assertArrayNotHasKey( 'email', $declared['media_reaction'], 'A type with no owner email switch gets no flag.' );
	}
}
