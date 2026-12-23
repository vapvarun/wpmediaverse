<?php
/**
 * Member search pages: page and totals, so an app can reach every match.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;

class UserSearchPagingTest extends WP_UnitTestCase {

	public function test_every_match_is_reachable_page_by_page(): void {
		$made = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$made[] = self::factory()->user->create( array( 'display_name' => "Pagetest Person $i", 'user_nicename' => "pagetest-person-$i" ) );
		}

		$page = function ( int $n ) {
			$r = new WP_REST_Request( 'GET', '/mvs/v1/users/search' );
			$r->set_query_params( array( 'q' => 'Pagetest', 'per_page' => 2, 'page' => $n ) );
			return rest_do_request( $r );
		};

		$first = $page( 1 );
		$this->assertSame( '5', $first->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $first->get_headers()['X-WP-TotalPages'] );

		$seen = array();
		foreach ( array( 1, 2, 3 ) as $n ) {
			foreach ( (array) $page( $n )->get_data() as $row ) {
				$seen[] = (int) $row['id'];
			}
		}
		sort( $seen );
		sort( $made );
		$this->assertSame( $made, $seen, 'Three pages hold all five, none twice.' );
		$this->assertSame( array(), $page( 4 )->get_data() );
	}

	public function test_blocked_either_way_suspended_and_spam_accounts_are_in_neither_list_nor_total(): void {
		global $wpdb;
		$make = static fn( string $n ) => self::factory()->user->create( array( 'display_name' => "Hidetest $n" ) );
		$me   = $make( 'Me' );
		$open = $make( 'Open' );
		list( $blocker, $blocked, $suspended, $spam ) = array_map( $make, array( 'Blocker', 'Blocked', 'Suspended', 'Spam' ) );

		$reports = \WPMediaVerse\Core\Plugin::container()->get( 'reports' );
		$reports->block_user( $blocker, $me );
		$reports->block_user( $me, $blocked );
		update_user_meta( $suspended, 'mvs_suspended', 1 );
		$wpdb->update( $wpdb->users, array( 'user_status' => 1 ), array( 'ID' => $spam ) );

		$search = static function () {
			$r = new WP_REST_Request( 'GET', '/mvs/v1/users/search' );
			$r->set_query_params( array( 'q' => 'Hidetest', 'per_page' => 20 ) );
			return rest_do_request( $r );
		};

		wp_set_current_user( $me );
		$response = $search();
		$this->assertEqualsCanonicalizing( array( $me, $open ), wp_list_pluck( $response->get_data(), 'id' ) );
		$this->assertSame( '2', (string) $response->get_headers()['X-WP-Total'] );

		// Someone outside the blocks still finds those two members, never the suspended or spam ones.
		wp_set_current_user( self::factory()->user->create( array( 'display_name' => 'Outsider' ) ) );
		$this->assertEqualsCanonicalizing( array( $me, $open, $blocker, $blocked ), wp_list_pluck( $search()->get_data(), 'id' ) );
	}
}
