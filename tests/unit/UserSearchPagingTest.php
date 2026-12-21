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
}
