<?php
/**
 * GET /mvs/v1/app/config carries the app contract every Wbcom app reads: product id, contract version, the
 * fail-closed app_enabled bit with its disabled reason, version floor, reactions, time, links and config_version.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\REST\Controller\ConfigController;

class AppConfigContractTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( 'mvs_app_enabled' );
		remove_all_filters( 'mvs_min_app_version' );
	}

	public function tear_down(): void {
		remove_all_filters( 'mvs_app_enabled' );
		remove_all_filters( 'mvs_min_app_version' );
		parent::tear_down();
	}

	private function config( array $headers = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/mvs/v1/app/config' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		return rest_do_request( $request );
	}

	public function test_contract_fields_are_present(): void {
		$data = $this->config()->get_data();

		$this->assertSame( 'mediaverse', $data['app'] );
		$this->assertSame( ConfigController::CONTRACT_VERSION, $data['contract_version'] );
		$this->assertSame( '', $data['min_app_version'] );
		$this->assertSame( array( 'site_timezone', 'gmt_offset' ), array_keys( $data['time'] ) );
		$this->assertSame( get_edit_profile_url( 0 ), $data['links']['account'] );
		$this->assertSame(
			array( 'like', 'love', 'haha', 'wow', 'sad', 'angry' ),
			array_column( $data['reaction_types'], 'value' )
		);
		$this->assertNotSame( '', $data['reaction_types'][0]['label'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $data['config_version'] );
		// The messaging feature key stays as it was.
		$this->assertArrayHasKey( 'messaging', $data['features'] );
	}

	public function test_free_alone_answers_app_disabled_with_a_reason(): void {
		$data = $this->config()->get_data();

		$this->assertFalse( $data['app_enabled'] );
		$this->assertSame( 'app_not_enabled', $data['disabled']['code'] );
		$this->assertNotSame( '', $data['disabled']['message'] );
	}

	public function test_only_a_strict_true_enables_the_app(): void {
		add_filter( 'mvs_app_enabled', static fn() => 1 );
		$this->assertFalse( $this->config()->get_data()['app_enabled'], 'A truthy non-bool must not open the app.' );

		remove_all_filters( 'mvs_app_enabled' );
		add_filter( 'mvs_app_enabled', '__return_true' );
		$data = $this->config()->get_data();
		$this->assertTrue( $data['app_enabled'] );
		$this->assertNull( $data['disabled'] );
	}

	public function test_config_version_and_etag_follow_the_payload(): void {
		$first = $this->config();
		$etag  = $first->get_headers()['ETag'];

		$this->assertSame( 304, $this->config( array( 'if_none_match' => $etag ) )->get_status() );

		add_filter( 'mvs_min_app_version', static fn() => '1.2.0' );
		$second = $this->config( array( 'if_none_match' => $etag ) );

		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( '1.2.0', $second->get_data()['min_app_version'] );
		$this->assertNotSame( $first->get_data()['config_version'], $second->get_data()['config_version'] );
	}

	public function test_schema_lists_the_contract_fields(): void {
		$schema = ( new ConfigController() )->get_item_schema();

		foreach ( array( 'app', 'contract_version', 'app_enabled', 'disabled', 'min_app_version', 'config_version', 'reaction_types', 'time', 'links' ) as $key ) {
			$this->assertArrayHasKey( $key, $schema['properties'], $key );
		}
	}
}
