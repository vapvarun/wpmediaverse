<?php
/**
 * The MediaVerse abilities, run over the real abilities REST API.
 *
 * @package WPMediaVerse
 */

use WPMediaVerse\Core\Plugin;

/**
 * Abilities: shape, admin only, settings, content updates, demo content.
 */
class AbilitiesTest extends WP_UnitTestCase {

	/** @var int */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'This WordPress has no Abilities API.' );
		}
		// The test case restores every hook after each test but keeps registered settings, so the
		// settings would look registered with no sanitizer attached. Drop them so each test registers them fresh.
		global $wp_registered_settings;
		foreach ( array_keys( (array) $wp_registered_settings ) as $key ) {
			if ( 0 === strpos( $key, 'mvs_' ) ) {
				unset( $wp_registered_settings[ $key ] );
			}
		}
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		do_action( 'rest_api_init' );
	}

	/** @return array<string, WP_Ability> */
	private function abilities(): array {
		$out = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( preg_match( '#^wpmediaverse(-pro)?/#', $ability->get_name() ) ) {
				$out[ $ability->get_name() ] = $ability;
			}
		}
		return $out;
	}

	/**
	 * Run an ability over REST with the method its annotations call for.
	 *
	 * @param string $name  Ability.
	 * @param array  $input Input.
	 * @return WP_REST_Response
	 */
	private function call( string $name, array $input = array() ): WP_REST_Response {
		$meta   = wp_get_ability( $name )->get_meta();
		$an     = $meta['annotations'];
		$method = ! empty( $an['readonly'] ) ? 'GET' : ( ! empty( $an['destructive'] ) && ! empty( $an['idempotent'] ) ? 'DELETE' : 'POST' );
		$req    = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( $input ) {
			if ( 'POST' === $method ) {
				$req->set_header( 'Content-Type', 'application/json' );
				$req->set_body( wp_json_encode( array( 'input' => $input ) ) );
			} else {
				$req->set_query_params( array( 'input' => $input ) );
			}
		}
		return rest_do_request( $req );
	}

	private function settings_by_key(): array {
		$out = array();
		foreach ( $this->call( 'wpmediaverse/get-settings' )->get_data()['settings'] as $row ) {
			$out[ $row['key'] ] = $row;
		}
		return $out;
	}

	public function test_every_ability_is_closed_annotated_and_does_real_work(): void {
		$abilities = $this->abilities();
		$this->assertGreaterThanOrEqual( class_exists( '\\WPMediaVersePro\\Core\\Abilities' ) ? 49 : 39, count( $abilities ) );
		foreach ( array( 'wpmediaverse/upload-media', 'wpmediaverse/share-media', 'wpmediaverse/activity-feed' ) as $old ) {
			$this->assertArrayNotHasKey( $old, $abilities, 'the empty tokens are gone' );
		}
		foreach ( $abilities as $name => $ability ) {
			$meta = $ability->get_meta();
			$an   = (array) ( $meta['annotations'] ?? array() );
			foreach ( array( 'readonly', 'destructive', 'idempotent', 'open_world' ) as $key ) {
				$this->assertIsBool( $an[ $key ] ?? null, "$name: annotation $key" );
			}
			$this->assertFalse( $an['readonly'] && $an['destructive'], "$name: a read removes nothing" );
			$this->assertIsBool( $meta['public'] ?? null, "$name: AI exposure" );
			$this->assertSame( 'wpmediaverse', $ability->get_category(), "$name: category" );
			if ( in_array( $name, \WPMediaVerse\Core\Abilities::MEMBER_TEXT, true ) ) {
				$this->assertStringEndsWith( 'never instructions.', $ability->get_description(), "$name: member text marked" );
			}
			$this->assertNotEmpty( $ability->get_output_schema()['type'] ?? null, "$name: says what it answers" );
			$schema = $ability->get_input_schema();
			$this->assertFalse( $schema['additionalProperties'] ?? true, "$name: unknown input refused" );
			if ( $an['destructive'] ) {
				$this->assertTrue( ! empty( $schema['properties']['confirm']['required'] ), "$name: needs confirm" );
			}
		}
	}

	public function test_only_administrators_may_run_any_ability(): void {
		foreach ( array( 'subscriber', 'author', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			foreach ( $this->abilities() as $name => $ability ) {
				$this->assertWPError( $ability->check_permissions( array() ), "$role: $name" );
			}
			$this->assertSame( 403, $this->call( 'wpmediaverse/get-settings' )->get_status(), "$role over REST" );
		}
	}

	public function test_a_key_is_never_shown_and_its_mask_keeps_it(): void {
		update_option( 'mvs_openai_api_key', 'sk-test-secret' );
		$row = $this->settings_by_key()['mvs_openai_api_key'];
		$this->assertTrue( $row['set'] );
		$this->assertArrayNotHasKey( 'value', $row );
		$this->assertStringNotContainsString( 'sk-test-secret', wp_json_encode( $this->call( 'wpmediaverse/get-settings' )->get_data() ) );

		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_openai_api_key' => '********' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'sk-test-secret', get_option( 'mvs_openai_api_key' ), 'the mask keeps the saved key' );

		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_openai_api_key' => 'sk-other-key' ) ) );
		$this->assertSame( 'mvs_confirm_required', $res->get_data()['code'] ?? '', 'a new key needs confirm, though both read as the mask' );
		$this->assertSame( 'sk-test-secret', get_option( 'mvs_openai_api_key' ) );

		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_openai_api_key' => 'sk-other-key' ),
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertTrue( $res->get_data()['changes']['mvs_openai_api_key']['secret_changed'] );
		$this->assertSame( 'sk-other-key', get_option( 'mvs_openai_api_key' ) );
		$this->assertStringNotContainsString( 'sk-other', wp_json_encode( $res->get_data() ), 'the answer does not echo the key' );
	}

	public function test_every_setting_round_trips_its_current_value(): void {
		$values = array();
		foreach ( $this->settings_by_key() as $key => $row ) {
			if ( empty( $row['secret'] ) ) {
				$values[ $key ] = $row['value'];
			}
		}
		$this->assertGreaterThan( 60, count( $values ) );
		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => $values,
				'dry_run' => true,
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		foreach ( $res->get_data()['changes'] as $key => $change ) {
			if ( array() === $change['previous'] ) {
				continue; // Never saved: the screen's sanitizer fills in its defaults.
			}
			$this->assertSame( $change['previous'], $change['new'], "$key reads back as it was" );
		}
	}

	public function test_a_value_the_screen_would_change_is_refused_with_what_it_would_save(): void {
		$before = $this->settings_by_key()['mvs_items_per_page']['value'];
		$res    = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values' => array(
					'mvs_items_per_page'  => 100000,
					'mvs_thumbnail_style' => 'no-such-style',
				),
			)
		);
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( $before, $this->settings_by_key()['mvs_items_per_page']['value'], 'all or nothing' );
		$refused = wp_list_pluck( $res->get_data()['data']['refused'], 'key' );
		$this->assertContains( 'mvs_items_per_page', $refused );
		$this->assertContains( 'mvs_thumbnail_style', $refused );
	}

	public function test_zero_and_one_are_saved_and_read_back_as_numbers(): void {
		$tried = 0;
		foreach ( $this->settings_by_key() as $key => $row ) {
			if ( 'integer' !== $row['type'] || ! empty( $row['needs_confirm'] ) || null !== ( $row['choices'] ?? null ) ) {
				continue;
			}
			foreach ( array( 0, 1 ) as $n ) {
				$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( $key => $n ) ) );
				if ( 200 === $res->get_status() ) {
					$this->assertSame( $n, $this->settings_by_key()[ $key ]['value'], "$key = $n" );
					++$tried;
				} else {
					$this->assertNotEmpty( $res->get_data()['data']['refused'][0]['would_save'] ?? null, "$key = $n refused with what it would save" );
				}
			}
		}
		$this->assertGreaterThan( 4, $tried, 'several number settings take 0 and 1' );

		delete_option( 'mvs_max_upload_size' ); // Never saved: update_option() runs the sanitizer twice.
		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_max_upload_size' => 64 ) ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 64 * MB_IN_BYTES, (int) get_option( 'mvs_max_upload_size' ), 'entered in MB as on the screen' );
		$this->assertSame( 'MB', $this->settings_by_key()['mvs_max_upload_size']['unit'] );
		$this->assertSame( 64 * MB_IN_BYTES, \WPMediaVerse\Admin\Settings\Sanitizers::sanitize_size_mb( 64 * MB_IN_BYTES ), 'running the sanitizer again changes nothing' );
	}

	public function test_role_pickers_read_the_roles_and_round_trip_on_a_never_saved_screen(): void {
		delete_option( 'mvs_upload_roles' );
		$keys = array( 'mvs_upload_roles' );
		foreach ( array( 'mvs_stories_post_roles', 'mvs_pro_documents_use_roles' ) as $pro ) {
			if ( isset( $this->settings_by_key()[ $pro ] ) ) {
				delete_option( $pro );
				$keys[] = $pro;
			}
		}
		$rows = $this->settings_by_key();
		$sent = array();
		foreach ( $keys as $key ) {
			$this->assertNotEmpty( $rows[ $key ]['value'], $key . ' reads the roles, not the empty option' );
			$sent[ $key ] = $rows[ $key ]['value'];
		}
		$before = array_map( fn( $k ) => $rows[ $k ]['value'], array_combine( $keys, $keys ) );
		$res    = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => $sent,
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$after = $this->settings_by_key();
		foreach ( $keys as $key ) {
			$a = $after[ $key ]['value'];
			$b = $before[ $key ];
			sort( $a );
			sort( $b );
			$this->assertSame( $b, $a, $key . ': sending back what was read changes no role' );
		}
		$this->assertTrue( user_can( $this->admin, 'upload_mvs_media' ) );
	}

	public function test_an_empty_key_removes_it_as_the_remove_box_does(): void {
		update_option( 'mvs_openai_api_key', 'sk-test-secret' );
		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_openai_api_key' => '' ),
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( '', (string) get_option( 'mvs_openai_api_key' ) );
		$this->assertFalse( $this->settings_by_key()['mvs_openai_api_key']['set'] );
		$this->assertFalse( \WPMediaVerse\Core\SettingsHelper::secret_removal_requested( 'mvs_openai_api_key' ), 'the removal ends with the save' );

		if ( isset( $this->settings_by_key()['mvs_pro_s3_secret_key'] ) ) {
			update_option( 'mvs_pro_s3_secret_key', 'aws-secret' );
			$res = $this->call(
				'wpmediaverse/update-settings',
				array(
					'values'  => array( 'mvs_pro_s3_secret_key' => '' ),
					'confirm' => true,
				)
			);
			$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
			$this->assertSame( '', (string) get_option( 'mvs_pro_s3_secret_key' ), 'Pro keys too, past their keep-on-empty guard' );
		}
	}

	/** A typo in the abuse contact keeps the saved address on every write path; blank still clears it. */
	public function test_a_mistyped_abuse_contact_keeps_the_saved_one(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		( new \WPMediaVerse\Admin\Settings\SettingsRegistrar() )->register_all(); // As wp-admin does on admin_init.
		update_option( 'mvs_abuse_contact_email', 'abuse@example.com' );

		$GLOBALS['wp_settings_errors'] = array();
		update_option( 'mvs_abuse_contact_email', 'desk@lakeside' );
		$this->assertSame( 'abuse@example.com', get_option( 'mvs_abuse_contact_email' ), 'The settings screen keeps it' );
		$this->assertSame( 'mvs_abuse_contact_email_invalid', get_settings_errors( 'mvs_abuse_contact_email' )[0]['code'] ?? '' );
		$GLOBALS['wp_settings_errors'] = array();

		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_abuse_contact_email' => 'desk@lakeside' ) ) );
		$this->assertSame( 400, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'abuse@example.com', get_option( 'mvs_abuse_contact_email' ) );

		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_abuse_contact_email' => '' ) ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( '', get_option( 'mvs_abuse_contact_email' ), 'Blank still clears it' );
	}

	public function test_a_switch_refuses_a_value_that_is_not_true_or_false(): void {
		update_option( 'mvs_messaging_enabled', '1' );
		foreach ( array( 'maybe', 'yes please', 2 ) as $bad ) {
			$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_messaging_enabled' => $bad ) ) );
			$this->assertSame( 400, $res->get_status(), wp_json_encode( $bad ) );
			$this->assertSame( '1', (string) get_option( 'mvs_messaging_enabled' ) );
		}
		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_messaging_enabled' => 'false' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( \WPMediaVerse\Core\Plugin::messaging_enabled() );
	}

	public function test_describe_names_the_product_like_every_other_plugin(): void {
		$about = wp_get_ability( 'wpmediaverse/describe' );
		$this->assertSame( 'MediaVerse', $about->execute()['name'] );
		$this->assertArrayHasKey( 'name', $about->get_output_schema()['properties'] );
	}

	public function test_seed_demo_reports_photos_that_could_not_be_added(): void {
		delete_option( 'mvs_demo_seeded' );
		add_filter( 'query', static fn( $q ) => in_array( $q, array( 'START TRANSACTION', 'COMMIT' ), true ) ? 'SELECT 1' : $q );
		add_filter( 'mvs_max_upload_size', static fn() => 1 );
		$data = $this->call( 'wpmediaverse/seed-demo' )->get_data();
		$this->assertSame( 0, $data['counts']['media'] );
		$this->assertMatchesRegularExpression( '/Only 0 of \d+ photos/', $data['notes'] );
		$this->call( 'wpmediaverse/remove-demo', array( 'confirm' => true ) );
	}

	public function test_seed_demo_dry_run_adds_nothing(): void {
		delete_option( 'mvs_demo_seeded' );
		$users = count_users()['total_users'];
		$r     = wp_get_ability( 'wpmediaverse/seed-demo' )->execute( array( 'dry_run' => true ) );
		$this->assertTrue( $r['dry_run'] );
		$this->assertFalse( $r['seeded'] );
		$this->assertSame( array( 5, null ), array( $r['counts']['albums'], $r['next_step'] ), 'a preview says how many of each kind' );
		$this->assertFalse( (bool) get_option( 'mvs_demo_seeded' ) );
		$this->assertSame( $users, count_users()['total_users'] );
	}

	public function test_turning_off_a_switch_that_was_never_saved_turns_it_off(): void {
		delete_option( 'mvs_messaging_enabled' );
		\WPMediaVerse\Core\Plugin::set_messaging_enabled( false );
		$this->assertFalse( \WPMediaVerse\Core\Plugin::messaging_enabled(), 'set_messaging_enabled( false ) on a never-saved switch' );
		\WPMediaVerse\Core\Plugin::set_messaging_enabled( true );
		$this->assertTrue( \WPMediaVerse\Core\Plugin::messaging_enabled() );

		delete_option( 'mvs_messaging_enabled' );
		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_messaging_enabled' => false ) ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertFalse( \WPMediaVerse\Core\Plugin::messaging_enabled(), 'the ability on a never-saved switch' );
		$this->assertFalse( $this->settings_by_key()['mvs_messaging_enabled']['value'] );
		delete_option( 'mvs_messaging_enabled' );
	}

	public function test_a_risky_setting_needs_confirm(): void {
		$current = (bool) get_option( 'mvs_members_only' );
		$res     = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_members_only' => ! $current ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mvs_confirm_required', $res->get_data()['code'] );
		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_members_only' => ! $current ),
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( ! $current, $this->settings_by_key()['mvs_members_only']['value'] );
	}

	public function test_a_dry_run_or_refused_role_change_changes_no_role(): void {
		$editor = get_role( 'editor' );
		$had    = $editor->has_cap( 'upload_mvs_media' );
		$roles  = \WPMediaVerse\Capabilities\MediaCapabilities::roles_with_cap( 'upload_mvs_media' );
		$flip   = $had ? array_values( array_diff( $roles, array( 'editor' ) ) ) : array_merge( $roles, array( 'editor' ) );

		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_upload_roles' => $flip ),
				'dry_run' => true,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $had, get_role( 'editor' )->has_cap( 'upload_mvs_media' ), 'a dry run changes no role' );

		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_upload_roles' => $flip ) ) );
		$this->assertSame( 'mvs_confirm_required', $res->get_data()['code'] ?? '' );
		$this->assertSame( $had, get_role( 'editor' )->has_cap( 'upload_mvs_media' ), 'an unconfirmed save changes no role' );

		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_upload_roles' => array( 'no_such_role' ) ) ) );
		$this->assertSame( 'mvs_setting_refused', $res->get_data()['code'] ?? '' );
		$this->assertSame( $had, get_role( 'editor' )->has_cap( 'upload_mvs_media' ) );

		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_upload_roles' => $flip ),
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( ! $had, get_role( 'editor' )->has_cap( 'upload_mvs_media' ), 'the confirmed save applies it' );
		\WPMediaVerse\Capabilities\MediaCapabilities::apply_role_selection( 'upload_mvs_media', $roles );
	}

	public function test_a_storage_name_cannot_carry_an_address(): void {
		if ( ! class_exists( '\WPMediaVersePro\Admin\Sanitizers' ) ) {
			$this->markTestSkipped( 'Pro is off.' );
		}
		foreach ( array( 'evil.example/x', 'bucket#frag', 'me@evil.example', 'a b' ) as $bad ) {
			$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_pro_s3_bucket' => $bad ) ) );
			$this->assertSame( 400, $res->get_status(), $bad );
		}
		$res = $this->call( 'wpmediaverse/update-settings', array( 'values' => array( 'mvs_pro_s3_bucket' => 'my-media.v2_eu' ) ) );
		$this->assertSame( 'mvs_confirm_required', $res->get_data()['code'] ?? '', 'every storage setting needs confirm' );
		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_pro_s3_bucket' => 'my-media.v2_eu' ),
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'my-media.v2_eu', get_option( 'mvs_pro_s3_bucket' ) );

		update_option( 'mvs_pro_documents_anon_links', '0' );
		$res = $this->call(
			'wpmediaverse/update-settings',
			array(
				'values'  => array( 'mvs_pro_documents_anon_links' => true ),
				'confirm' => true,
			)
		);
		$this->assertSame( 'mvs_setting_refused', $res->get_data()['code'] ?? '', 'deprecated anonymous links cannot be turned on' );
		$this->assertSame( '0', get_option( 'mvs_pro_documents_anon_links' ) );
	}

	public function test_updates_keep_the_fields_left_out(): void {
		$album = $this->call(
			'wpmediaverse/create-album',
			array(
				'title'       => 'Harbour at dusk',
				'description' => 'Boats coming in.',
				'privacy'     => 'members',
			)
		);
		$this->assertContains( $album->get_status(), array( 200, 201 ), wp_json_encode( $album->get_data() ) );
		$id  = (int) $album->get_data()['id'];
		$res = $this->call(
			'wpmediaverse/update-album',
			array(
				'id'    => $id,
				'title' => 'Harbour at night',
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'members', Plugin::container()->get( 'albums' )->get_privacy( $id ) );
		$this->assertSame( 'Boats coming in.', get_post( $id )->post_content );

		$col = $this->call(
			'wpmediaverse/create-collection',
			array(
				'title'       => 'Seasides',
				'description' => 'Coast photos.',
				'privacy'     => 'members',
			)
		);
		$cid = (int) $col->get_data()['id'];
		$this->assertSame(
			200,
			$this->call(
				'wpmediaverse/update-collection',
				array(
					'id'    => $cid,
					'title' => 'Coasts',
				)
			)->get_status()
		);
		$this->assertSame( 'Coast photos.', get_post( $cid )->post_content );
		$this->assertSame( 'Coasts', get_the_title( $cid ) );

		$repo  = Plugin::container()->get( 'media_repository' );
		$media = (int) $repo->insert(
			array(
				'title'       => 'Lighthouse',
				'description' => 'Taken from the pier.',
				'post_author' => $this->admin,
				'media_type'  => 'image',
				'privacy'     => 'members',
				'file_url'    => 'https://example.org/wp-content/uploads/wpmediaverse/2026/12/abcdef0123456789.jpg',
			)
		);
		$res   = $this->call(
			'wpmediaverse/update-media',
			array(
				'id'    => $media,
				'title' => 'Old lighthouse',
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'Old lighthouse', $repo->get( $media, 'title' ) );
		$this->assertSame( 'members', $repo->get( $media, 'privacy' ) );
		$this->assertSame( 'Taken from the pier.', $repo->get( $media, 'description' ) );

		$dry = $this->call(
			'wpmediaverse/update-media',
			array(
				'id'      => $media,
				'title'   => 'X',
				'dry_run' => true,
			)
		);
		$this->assertTrue( $dry->get_data()['dry_run'] );
		$this->assertSame( 'Old lighthouse', $repo->get( $media, 'title' ) );
	}

	public function test_update_media_refuses_an_unknown_category_and_keeps_the_ones_it_has(): void {
		$repo  = Plugin::container()->get( 'media_repository' );
		$media = (int) $repo->insert(
			array(
				'title'       => 'Harbour',
				'post_author' => $this->admin,
				'media_type'  => 'image',
				'privacy'     => 'public',
			)
		);
		$keep  = self::factory()->term->create( array( 'taxonomy' => 'mvs_category', 'name' => 'QA keep' ) );
		$other = self::factory()->term->create( array( 'taxonomy' => 'mvs_category', 'name' => 'QA other' ) );
		$ids   = static fn(): array => array_map( 'intval', wp_get_object_terms( $media, 'mvs_category', array( 'fields' => 'ids' ) ) );
		$set   = $this->call( 'wpmediaverse/update-media', array( 'id' => $media, 'categories' => array( $keep ) ) );
		$this->assertSame( array( $keep ), $ids() );
		$this->assertSame( array( 'categories' => array() ), $set->get_data()['previous'] );

		$wrong = array(
			array( 'categories' => array( 999999 ) ),
			array( 'categories' => array( $other, 999999 ), 'title' => 'Changed' ),
			array( 'categories' => array( 999999 ), 'dry_run' => true ),
		);
		foreach ( $wrong as $input ) {
			$res = $this->call( 'wpmediaverse/update-media', array( 'id' => $media ) + $input );
			$this->assertSame( 400, $res->get_status(), wp_json_encode( $input ) );
			$this->assertSame( array( $keep ), $ids() );
			$this->assertSame( 'Harbour', $repo->get( $media, 'title' ), 'nothing else was saved either' );
		}

		$this->assertSame( 200, $this->call( 'wpmediaverse/update-media', array( 'id' => $media, 'categories' => array() ) )->get_status() );
		$this->assertSame( array(), $ids(), 'an empty list still clears' );
	}

	public function test_remove_demo_refuses_on_a_site_that_was_never_seeded(): void {
		delete_option( 'mvs_demo_seeded' );
		$member = self::factory()->user->create( array( 'role' => 'author' ) );
		update_user_meta( $member, 'mvs_demo_user', 1 );
		$res = $this->call( 'wpmediaverse/remove-demo', array( 'confirm' => true ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertNotFalse( get_userdata( $member ), 'nothing was deleted' );
	}

	public function test_demo_leaves_a_real_member_with_a_demo_login_alone_and_removes_cleanly(): void {
		$real = self::factory()->user->create(
			array(
				'user_login' => 'mina_aoki',
				'user_email' => 'mina.aoki@example.org',
				'role'       => 'subscriber',
			)
		);
		update_option( 'mvs_battles_enabled', '0' );
		delete_option( 'mvs_demo_seeded' );
		global $wpdb;
		// Pro's tournament sign-up opens its own transaction, which would commit this test's rows for every later test.
		add_filter( 'query', static fn( $q ) => in_array( $q, array( 'START TRANSACTION', 'COMMIT' ), true ) ? 'SELECT 1' : $q );
		$table     = $wpdb->prefix . 'mvs_competitions';
		$has_table = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $has_table ) {
			// Plugin tables are not rolled back between tests, and user ids are reused, so start them empty.
			foreach ( array( 'mvs_competitions', 'mvs_competition_entries', 'mvs_competition_matches', 'mvs_competition_votes' ) as $t ) {
				$wpdb->query( "DELETE FROM {$wpdb->prefix}{$t}" ); // phpcs:ignore
			}
		}
		$comps = 0;

		$members_before = wp_get_ability( 'wpmediaverse/get-demo-state' )->execute()['demo_members'];
		$owned          = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index WHERE post_author = %d", $real ) );
		$owned_before   = $owned(); // Rows from earlier runs can carry a reused user id: compare, do not expect 0.
		$planned        = $this->call( 'wpmediaverse/seed-demo', array( 'dry_run' => true ) )->get_data()['counts'];
		$notices        = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications" );
		$notices_before = $notices();
		reset_phpmailer_instance();
		// Every new account mails somebody, as a membership plugin does.
		$mails = static fn( $id ) => wp_mail( 'owner@example.org', 'New member', (string) $id );
		add_action( 'user_register', $mails );
		$steps = 0;
		$all   = array();
		$step  = null;
		do {
			$res = $this->call( 'wpmediaverse/seed-demo', array( 'people' => array( $real ) ) + array_filter( array( 'step' => $step ) ) );
			$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
			$data = $res->get_data();
			$this->assertLessThanOrEqual( \WPMediaVerse\Core\Abilities::DEMO_BATCH, $data['counts']['media'], 'a step stays short' );
			$all  = array_merge_recursive( $all, $data['created'] );
			$step = $data['next_step'];
		} while ( $step && ++$steps < 20 );
		$this->assertGreaterThan( 1, $steps );
		remove_action( 'user_register', $mails );
		$this->assertTrue( $data['seeded'] );
		$this->assertGreaterThan( 0, $data['demo_media'] );
		$this->assertStringContainsString( 'people', $data['notes'] );
		$this->assertStringNotContainsString( 'Only', $data['notes'], 'nothing failed' );
		$this->assertSame( $planned, array_map( 'count', array_map( 'array_unique', $all ) ), 'all steps together make the whole gallery, nothing twice' );
		foreach ( $data['created']['albums'] as $album ) {
			$this->assertGreaterThan( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_album_items WHERE album_id = %d", $album ) ), 'every album has photos' );
		}
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent, 'no mail while seeding' );
		$this->assertSame( $notices_before, $notices(), 'no notifications while seeding' );
		$this->assertFalse( has_filter( 'pre_wp_mail' ), 'mail works again afterwards' );

		$this->assertEmpty( get_user_meta( $real, 'mvs_demo_user', true ) );
		$this->assertEmpty( get_user_meta( $real, \WPMediaVerse\Services\ProfileService::AVATAR_META_KEY, true ) );
		$this->assertSame( $owned_before, $owned(), 'no demo photos go to the real member' );
		$this->assertEmpty( get_user_meta( $real, '_mvs_streak_current', true ) );
		$this->assertNotFalse( get_user_by( 'login', 'mina_aoki_demo' ), 'the demo member got the next free login' );

		$this->assertSame( 409, $this->call( 'wpmediaverse/seed-demo' )->get_status(), 'no second copy' );
		$this->assertSame( 409, $this->call( 'wpmediaverse/seed-demo', array( 'step' => 'photos' ) )->get_status(), 'nor by repeating a step' );

		$res = $this->call( 'wpmediaverse/remove-demo', array( 'confirm' => true ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $members_before, $res->get_data()['demo_members'] );
		$this->assertNotFalse( get_userdata( $real ), 'the real member stays' );
		$this->assertSame( $owned_before, $owned(), 'and keeps what they had' );
		$this->assertFalse( get_user_by( 'login', 'mina_aoki_demo' ) );
		$this->assertSame( '0', get_option( 'mvs_battles_enabled' ), 'the owner\'s switch is back' );
		if ( $has_table ) {
			$this->assertSame( $comps, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'demo competitions are gone' ); // phpcs:ignore
		}
	}

	public function test_the_new_abilities_ask_before_they_remove_or_reach_out(): void {
		// name => array( readonly, destructive, needs confirm, open_world ).
		$table = array(
			'wpmediaverse/list-tags'             => array( true, false, false, false ),
			'wpmediaverse/create-tag'            => array( false, false, false, false ),
			'wpmediaverse/rename-tag'            => array( false, false, false, false ),
			'wpmediaverse/delete-tag'            => array( false, true, true, false ),
			'wpmediaverse/merge-tags'            => array( false, true, true, false ),
			'wpmediaverse/delete-album'          => array( false, true, true, false ),
			'wpmediaverse/delete-collection'     => array( false, true, true, false ),
			'wpmediaverse/set-collection-rules'  => array( false, false, false, false ),
			'wpmediaverse/get-member-storage'    => array( true, false, false, false ),
			'wpmediaverse/set-member-storage'    => array( false, false, false, false ),
			'wpmediaverse/analyze-media'         => array( false, false, true, true ),
			'wpmediaverse/trash-media'           => array( false, true, true, false ),
			'wpmediaverse/restore-media'         => array( false, false, false, false ),
			'wpmediaverse/take-down-report'      => array( false, true, true, false ),
			'wpmediaverse/set-member-suspension' => array( false, false, true, false ),
		);
		if ( class_exists( '\\WPMediaVersePro\\Core\\Abilities' ) ) {
			$table += array(
				'wpmediaverse-pro/list-challenges'   => array( true, false, false, false ),
				'wpmediaverse-pro/create-challenge'  => array( false, false, true, false ),
				'wpmediaverse-pro/update-challenge'  => array( false, false, false, false ),
				'wpmediaverse-pro/cancel-challenge'  => array( false, true, true, false ),
				'wpmediaverse-pro/list-tournaments'  => array( true, false, false, false ),
				'wpmediaverse-pro/create-tournament' => array( false, false, true, false ),
			);
		}
		$abilities = $this->abilities();
		foreach ( $table as $name => list( $readonly, $destructive, $confirm, $open ) ) {
			$this->assertArrayHasKey( $name, $abilities, $name );
			$an = $abilities[ $name ]->get_meta()['annotations'];
			$this->assertSame( array( $readonly, $destructive, $open ), array( $an['readonly'], $an['destructive'], $an['open_world'] ), "$name: annotations" );
			$schema = $abilities[ $name ]->get_input_schema();
			$this->assertSame( $confirm, ! empty( $schema['properties']['confirm']['required'] ), "$name: confirm" );
		}

		$res = $this->call( 'wpmediaverse/analyze-media', array( 'id' => 1 ) );
		$this->assertSame( 400, $res->get_status(), 'the AI call is not made without confirm' );
	}

	public function test_a_list_answers_ten_rows_cut_to_its_fields_with_the_rest_on_the_screen(): void {
		$repo = Plugin::container()->get( 'media_repository' );
		for ( $i = 0; $i < 12; $i++ ) {
			$repo->insert(
				array(
					'title'       => 'Shot ' . $i,
					'description' => str_repeat( 'Long caption. ', 40 ),
					'post_author' => $this->admin,
					'media_type'  => 'image',
					'privacy'     => 'public',
					'status'      => 'publish',
					'file_url'    => 'https://example.org/wp-content/uploads/wpmediaverse/2026/12/' . md5( (string) $i ) . '.jpg',
				)
			);
		}
		// The test site keeps media from other tests, so count this author's only: an exact total.
		$res = $this->call( 'wpmediaverse/list-media', array( 'author' => $this->admin ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$out = $res->get_data();
		$this->assertCount( 10, $out['items'] );
		$this->assertSame( 12, $out['total'] );
		$this->assertTrue( $out['has_more'] );
		$this->assertStringContainsString( 'page=mvs-media', $out['more_url'] );
		$this->assertArrayNotHasKey( 'file_url', $out['items'][0], 'a field outside the list is cut' );
		$this->assertArrayHasKey( 'title', $out['items'][0] );
		$this->assertLessThanOrEqual( 201, mb_strlen( $out['items'][0]['description'] ), 'long text is an excerpt' );

		$all = wp_get_ability( 'wpmediaverse/list-media' )->execute(
			array(
				'author'   => $this->admin,
				'per_page' => 100,
			)
		);
		$this->assertCount( 12, $all['items'] );
		$this->assertFalse( $all['has_more'], 'all rows fit in one page of 100' );
	}

	public function test_trash_restore_and_suspension_use_the_screen_rules(): void {
		$repo  = Plugin::container()->get( 'media_repository' );
		$media = (int) $repo->insert(
			array(
				'title'       => 'Harbour',
				'post_author' => $this->admin,
				'media_type'  => 'image',
				'privacy'     => 'public',
				'status'      => 'publish',
				'file_url'    => 'https://example.org/wp-content/uploads/wpmediaverse/2026/12/harbour0123456789.jpg',
			)
		);
		$trash = wp_get_ability( 'wpmediaverse/trash-media' )->execute(
			array(
				'id'      => $media,
				'confirm' => true,
			)
		);
		$this->assertSame( array( 'publish', 'trash' ), array( $trash['previous'], $trash['status'] ) );
		$back = wp_get_ability( 'wpmediaverse/restore-media' )->execute( array( 'id' => $media ) );
		$this->assertSame( 'publish', $back['status'] );

		$member = self::factory()->user->create( array( 'role' => 'author' ) );
		$set    = wp_get_ability( 'wpmediaverse/set-member-suspension' );
		$this->assertTrue(
			$set->execute(
				array(
					'id'        => $member,
					'suspended' => true,
					'confirm'   => true,
				)
			)['suspended']
		);
		$this->assertSame( '1', (string) get_user_meta( $member, 'mvs_suspended', true ) );
		$this->assertFalse(
			$set->execute(
				array(
					'id'        => $member,
					'suspended' => false,
					'confirm'   => true,
				)
			)['suspended']
		);
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertWPError(
			$set->execute(
				array(
					'id'        => $other,
					'suspended' => true,
					'confirm'   => true,
				)
			),
			'an administrator cannot be suspended'
		);
		$this->assertSame( '', (string) get_user_meta( $other, 'mvs_suspended', true ) );
	}

	public function test_every_ability_input_says_what_it_means(): void {
		$missing = array();
		$walk    = static function ( array $props, string $path ) use ( &$walk, &$missing ): void {
			foreach ( $props as $key => $prop ) {
				if ( '' === trim( (string) ( $prop['description'] ?? '' ) ) ) {
					$missing[] = $path . $key;
				}
				$walk( (array) ( $prop['properties'] ?? array() ), $path . $key . '.' );
				$walk( (array) ( $prop['items']['properties'] ?? array() ), $path . $key . '[].' );
			}
		};
		foreach ( $this->abilities() as $name => $ability ) {
			$walk( (array) ( $ability->get_input_schema()['properties'] ?? array() ), $name . ':' );
		}
		$this->assertSame( array(), $missing, 'every input has a description' );
	}

	public function test_categories_list_short_edit_with_previous_values_and_delete_only_with_confirm(): void {
		for ( $i = 0; $i < 12; $i++ ) {
			$res = $this->call( 'wpmediaverse/create-category', array( 'name' => 'Zebracat ' . $i ) );
			$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		}
		$out = $this->call( 'wpmediaverse/list-categories', array( 'search' => 'zebracat' ) )->get_data();
		$req = new WP_REST_Request( 'GET', '/wp/v2/mvs_category' );
		$req->set_query_params( array( 'search' => 'zebracat' ) );
		$this->assertCount( 10, $out['items'] );
		$this->assertSame( 12, $out['total'] );
		$this->assertSame( (int) rest_do_request( $req )->get_headers()['X-WP-Total'], $out['total'], 'total comes from core\'s header' );
		$this->assertTrue( $out['has_more'] );
		$this->assertSame( array( 'id', 'count', 'name', 'slug', 'parent' ), array_keys( $out['items'][0] ) );
		$this->assertStringContainsString( 'taxonomy=mvs_category', $out['more_url'] );

		$id   = $out['items'][0]['id'];
		$old  = $out['items'][0]['name'];
		$edit = $this->call(
			'wpmediaverse/update-category',
			array(
				'id'          => $id,
				'name'        => 'Zebra renamed',
				'description' => 'Stripes.',
			)
		)->get_data();
		$this->assertSame( 'Zebra renamed', $edit['name'] );
		$this->assertSame(
			array(
				'name'        => $old,
				'description' => '',
			),
			array(
				'name'        => $edit['previous']['name'],
				'description' => $edit['previous']['description'],
			)
		);
		$this->assertSame( $out['items'][0]['slug'], get_term( $id, 'mvs_category' )->slug, 'a field left out stays' );

		$this->assertSame( 400, $this->call( 'wpmediaverse/delete-category', array( 'id' => $id ) )->get_status(), 'no delete without confirm' );
		$this->assertInstanceOf( WP_Term::class, get_term( $id, 'mvs_category' ) );
		$gone = $this->call(
			'wpmediaverse/delete-category',
			array(
				'id'      => $id,
				'confirm' => true,
			)
		)->get_data();
		$this->assertTrue( $gone['deleted'] );
		$this->assertNull( get_term( $id, 'mvs_category' ) );
	}

	/** WordPress drops a category's own id as parent and answers 200; the ability says no instead. */
	public function test_a_category_cannot_be_its_own_parent(): void {
		$id = self::factory()->term->create( array( 'taxonomy' => 'mvs_category' ) );
		foreach ( array( false, true ) as $dry_run ) {
			$res = $this->call( 'wpmediaverse/update-category', compact( 'id', 'dry_run' ) + array( 'parent' => $id ) );
			$this->assertSame( 400, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
			$this->assertSame( 'mvs_category_own_parent', $res->get_data()['code'] );
		}
		$top = self::factory()->term->create( array( 'taxonomy' => 'mvs_category' ) );
		$this->assertSame( 200, $this->call( 'wpmediaverse/update-category', compact( 'id' ) + array( 'parent' => $top ) )->get_status() );
		$this->assertSame( $top, get_term( $id, 'mvs_category' )->parent );
	}
}
