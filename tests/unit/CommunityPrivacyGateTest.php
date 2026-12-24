<?php
/**
 * The community-wide REST privacy gate.
 *
 * MediaVerse's mvs/v1 surface must become login-only when the host community is
 * marked private — driven by filters, so BuddyNext reuses its one existing
 * setting and standalone MediaVerse is unaffected.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;
use WPMediaVerse\REST\CommunityPrivacyGate;

class CommunityPrivacyGateTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'mvs_rest_require_auth' );
		remove_all_filters( 'mvs_rest_can_access' );
		remove_all_filters( 'mvs_rest_gated_route_prefixes' );
		remove_all_filters( 'mvs_rest_gate_exempt_route_prefixes' );
		remove_all_filters( 'mvs_community_gated_page' );
		set_query_var( 'mvs_media_archive', '' );
		set_query_var( 'mvs_media_slug', '' );
		parent::tear_down();
	}

	/**
	 * Default-open: with no host community driving it, the gate never fires.
	 *
	 * This is the standalone-MediaVerse guarantee — public routes stay public.
	 *
	 * @return void
	 */
	public function test_default_open_when_no_community_sets_the_filter(): void {
		wp_set_current_user( 0 );
		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/media' ) );
		$this->assertNull( $result, 'Without mvs_rest_require_auth set, a guest passes as before.' );
	}

	/**
	 * Private + logged out → 401 on mvs/v1.
	 *
	 * @return void
	 */
	public function test_private_blocks_guest_on_mvs_routes(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/media' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'mvs_community_private', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Private + logged in → passes. Private mode must not lock members out.
	 *
	 * @return void
	 */
	public function test_private_allows_logged_in_member(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( self::factory()->user->create() );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/media' ) );

		$this->assertNull( $result, 'A logged-in member is served normally under private mode.' );
	}

	/**
	 * The can-access filter can refine "logged in" — e.g. a membership plugin
	 * blocking a logged-in non-member.
	 *
	 * @return void
	 */
	public function test_can_access_filter_can_block_a_logged_in_non_member(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		add_filter( 'mvs_rest_can_access', '__return_false' );
		wp_set_current_user( self::factory()->user->create() );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/media' ) );

		$this->assertInstanceOf( \WP_Error::class, $result, 'A logged-in non-member is blocked when the membership filter says so.' );
	}

	/**
	 * The signed /serve route is EXEMPT from the gate — its credential is the
	 * HMAC signature in the URL, not the cookie session.
	 *
	 * Browsers fetch /serve as a subresource (<img>, <video>) which sends
	 * cookies but can never send X-WP-Nonce, and core anonymizes cookie-authed
	 * REST requests without a nonce. Gating /serve on is_user_logged_in()
	 * therefore 401s every media file for EVERY visitor, members included.
	 * serve_file()
	 * validates the signature and re-checks per-item privacy itself.
	 *
	 * @return void
	 */
	public function test_signed_serve_route_is_exempt_from_the_gate(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/serve' ) );

		$this->assertNull( $result, 'The signed serve route authenticates by URL signature; the session gate must not touch it.' );
	}

	/**
	 * The exemption is filterable both ways: a stricter site can re-gate
	 * /serve by removing it, and another plugin can exempt its own
	 * token-authenticated route (Pro does this for its payment webhook).
	 *
	 * @return void
	 */
	public function test_exempt_prefixes_are_filterable(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		// Removing every exemption puts /serve back behind the gate.
		add_filter( 'mvs_rest_gate_exempt_route_prefixes', '__return_empty_array' );
		$regated = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/serve' ) );
		$this->assertInstanceOf( \WP_Error::class, $regated, 'An emptied exemption list re-gates the serve route.' );
		remove_all_filters( 'mvs_rest_gate_exempt_route_prefixes' );

		// A gated namespace can exempt one of its own token-authenticated routes.
		add_filter(
			'mvs_rest_gated_route_prefixes',
			static function ( array $prefixes ): array {
				$prefixes[] = '/mvs-pro/v1/';
				return $prefixes;
			}
		);
		add_filter(
			'mvs_rest_gate_exempt_route_prefixes',
			static function ( array $prefixes ): array {
				$prefixes[] = '/mvs-pro/v1/credits/webhook';
				return $prefixes;
			}
		);
		$webhook = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'POST', '/mvs-pro/v1/credits/webhook' ) );
		$this->assertNull( $webhook, 'An HMAC-authenticated webhook exempted via the filter passes the gate.' );

		$still_gated = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs-pro/v1/tournaments/1/bracket' ) );
		$this->assertInstanceOf( \WP_Error::class, $still_gated, 'The rest of the exempting namespace stays gated.' );
	}

	/**
	 * Only mvs/v1 is touched — never WP core or another plugin's namespace.
	 *
	 * @return void
	 */
	public function test_non_mvs_namespaces_are_never_touched(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		foreach ( array( '/wp/v2/posts', '/buddynext/v1/members', '/' ) as $route ) {
			$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', $route ) );
			$this->assertNull( $result, "{$route} must be left to its own namespace's gate." );
		}
	}

	/**
	 * A namespace added via mvs_rest_gated_route_prefixes is gated too — this is
	 * the seam Pro uses to put /mvs-pro/v1/ behind the same gate.
	 *
	 * @return void
	 */
	public function test_prefix_filter_extends_the_gate_to_added_namespaces(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		add_filter(
			'mvs_rest_gated_route_prefixes',
			static function ( array $prefixes ): array {
				$prefixes[] = '/mvs-pro/v1/';
				return $prefixes;
			}
		);
		wp_set_current_user( 0 );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs-pro/v1/tournaments/1/bracket' ) );
		$this->assertInstanceOf( \WP_Error::class, $result, 'An added prefix (Pro namespace) is gated for guests.' );
		$this->assertSame( 'mvs_community_private', $result->get_error_code() );

		// The default Free namespace stays gated alongside the added one.
		$free = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/media' ) );
		$this->assertInstanceOf( \WP_Error::class, $free );
	}

	/**
	 * PAGE layer: with the gate armed, a guest on an MVS virtual page (the
	 * server-rendered /media/ explore, profiles, single media) must be sent to
	 * login. The REST gate alone is not enough — those pages server-render
	 * tiles with working signed URLs, so without the page gate a logged-out
	 * visitor reads the media of a private community straight from the HTML.
	 *
	 * @return void
	 */
	public function test_page_gate_blocks_guest_on_virtual_routes(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );
		set_query_var( 'mvs_media_archive', '1' );

		$this->assertTrue( CommunityPrivacyGate::page_needs_login(), 'A guest on /media/ must be sent to login when the community is private.' );
	}

	/**
	 * PAGE layer: members pass, and with the gate unarmed (standalone
	 * MediaVerse) guests pass too.
	 *
	 * @return void
	 */
	public function test_page_gate_passes_members_and_standalone_guests(): void {
		set_query_var( 'mvs_media_archive', '1' );

		wp_set_current_user( 0 );
		$this->assertFalse( CommunityPrivacyGate::page_needs_login(), 'Standalone MediaVerse: nobody arms the filter, guests browse as before.' );

		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( CommunityPrivacyGate::page_needs_login(), 'A logged-in member browses the private community normally.' );
	}

	/**
	 * PAGE layer: non-MVS requests are never touched, and the page filter is
	 * the seam Pro uses to put its compete pages behind the same gate.
	 *
	 * @return void
	 */
	public function test_page_gate_scope_is_mvs_pages_plus_filter(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$this->assertFalse( CommunityPrivacyGate::page_needs_login(), 'An ordinary WP request (no MVS query vars) is not MediaVerse\'s to gate.' );

		add_filter( 'mvs_community_gated_page', '__return_true' );
		$this->assertTrue( CommunityPrivacyGate::page_needs_login(), 'A host/Pro can declare additional pages gated via the filter.' );
	}

	/**
	 * A prior short-circuit result is respected — the gate never overrides another
	 * pre-dispatch decision.
	 *
	 * @return void
	 */
	public function test_existing_result_is_passed_through(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$prior  = new \WP_Error( 'something_else', 'x' );
		$result = CommunityPrivacyGate::gate( $prior, null, new WP_REST_Request( 'GET', '/mvs/v1/media' ) );

		$this->assertSame( $prior, $result );
	}
	/**
	 * /app/config stays reachable while the community is private.
	 *
	 * A BOOTSTRAP exemption, not a policy softening: that route is where a native
	 * client learns how to sign in. Gating it makes private-community mode
	 * unenterable from an app — the client needs the config to authenticate and
	 * would need to authenticate to read the config.
	 *
	 * Found while building P4.4's ETag check, where an armed gate returned 401 to
	 * an anonymous config request.
	 */
	public function test_app_config_is_exempt_so_an_app_can_still_sign_in(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/mvs/v1/app/config' ) );

		$this->assertNull( $result, 'A private community must still tell an app how to log in.' );
	}

	/**
	 * The SAME bootstrap exemption, one step later in
	 * the same flow: `/app/config` tells the app password login is available,
	 * but a Members Only community still 401'd the very next call that
	 * exchanges a password for the Application Password the app needs to do
	 * anything else. `/app/config` readable + `/auth/app-password` gated was
	 * a dead end, not a smaller hole.
	 */
	public function test_app_password_route_is_exempt_so_password_login_can_complete(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'POST', '/mvs/v1/auth/app-password' ) );

		$this->assertNull( $result, 'A private community must still let a member exchange a password for an Application Password.' );
	}

	/**
	 * Everything else on the namespace is still gated.
	 *
	 * The exemption must be a hole exactly one route wide.
	 */
	public function test_the_exemption_does_not_open_the_rest_of_the_namespace(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		foreach ( array( '/mvs/v1/media', '/mvs/v1/me/media', '/mvs/v1/app/configuration-ish' ) as $route ) {
			$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', $route ) );

			$this->assertInstanceOf( \WP_Error::class, $result, "{$route} should still be gated." );
			$this->assertSame( 'mvs_community_private', $result->get_error_code() );
		}
	}

	/**
	 * The gate is case-insensitive, because WordPress route matching is.
	 *
	 * Core matches a route with `preg_match( '@^' . $route . '$@i', $path )`,
	 * but `get_route()` returns the path exactly as it was sent. The gate
	 * compared case-sensitively, so `/MVS/v1/albums` dispatched to the real
	 * controller while the gate decided it was somebody else's namespace - and
	 * this gate is the only thing forcing auth on routes that are deliberately
	 * `__return_true`. A signed-out visitor read a private community's albums
	 * and media by changing the case of the namespace.
	 *
	 * Reported by kta1kri. CWE-863.
	 *
	 * @dataProvider mixed_case_routes
	 *
	 * @param string $route Route as an attacker would send it.
	 * @return void
	 */
	public function test_private_blocks_a_guest_whatever_the_case( string $route ): void {
		if ( false !== stripos( $route, '/mvs-pro/' ) && ! defined( 'MVS_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'The Pro namespace exists only when Pro is installed beside Free.' );
		}
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$result = CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', $route ) );

		$this->assertInstanceOf( \WP_Error::class, $result, $route . ' slipped past the private-community gate.' );
		$this->assertSame( 'mvs_community_private', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Spellings core will dispatch and the gate must therefore recognise.
	 *
	 * @return array<string, string[]>
	 */
	public function mixed_case_routes(): array {
		return array(
			'upper namespace'   => array( '/MVS/v1/albums' ),
			'upper version'     => array( '/mvs/V1/media' ),
			'shouting'          => array( '/MVS/V1/MEDIA' ),
			'title case'        => array( '/Mvs/v1/tags' ),
			'pro namespace'     => array( '/MVS-PRO/v1/challenges' ),
		);
	}

	/**
	 * An exemption still matches when the route arrives in another case.
	 *
	 * The exemption list is compared against the same normalised route, so it
	 * has to be normalised too - otherwise closing the bypass would have
	 * quietly started 401ing signed media URLs on a private community.
	 *
	 * @return void
	 */
	public function test_exemptions_survive_normalisation(): void {
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		wp_set_current_user( 0 );

		$this->assertNull(
			CommunityPrivacyGate::gate( null, null, new WP_REST_Request( 'GET', '/MVS/v1/serve' ) ),
			'The signed serve route must stay exempt whatever the case.'
		);
	}

	/**
	 * The short address (/?p=ID) of a hidden album does not send a visitor to the address with its name.
	 *
	 * @return void
	 */
	public function test_short_address_gives_no_hidden_name_away(): void {
		$owner   = self::factory()->user->create();
		$make    = function ( string $privacy ) use ( $owner ): int {
			$id = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $owner, 'post_status' => 'publish' ) );
			update_post_meta( $id, '_mvs_privacy', $privacy );
			return $id;
		};
		$open    = $make( 'public' );
		$members = $make( 'members' );
		$ask     = static function ( int $id ) {
			set_query_var( 'p', $id );
			$to = apply_filters( 'redirect_canonical', 'https://example.org/album/name/', 'https://example.org/?p=' . $id );
			set_query_var( 'p', '' );
			return $to;
		};

		wp_set_current_user( 0 );
		$this->assertNotFalse( $ask( $open ), 'Positive control: a public album keeps its short address.' );
		$this->assertFalse( $ask( $members ), 'A guest is not told the name of a members-only album.' );

		wp_set_current_user( $owner );
		$this->assertNotFalse( $ask( $members ), 'Its owner still gets there.' );

		wp_set_current_user( 0 );
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		$this->assertFalse( $ask( $open ), 'On a private community no album name is given to a guest.' );
	}

	/**
	 * The oEmbed card of an album or collection is answered for a signed-out visitor, whoever asks.
	 *
	 * WordPress saves an embed with the post that links to it and shows that copy to every reader, so an
	 * owner's or admin's answer would give the hidden name to all of them.
	 *
	 * @return void
	 */
	public function test_embed_card_never_names_a_hidden_space(): void {
		$owner   = self::factory()->user->create();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$make    = function ( string $type, string $privacy, string $title ) use ( $owner ): int {
			$id = self::factory()->post->create(
				array(
					'post_type'   => $type,
					'post_author' => $owner,
					'post_status' => 'publish',
					'post_title'  => $title,
				)
			);
			update_post_meta( $id, '_mvs_privacy', $privacy );
			return $id;
		};
		$open    = $make( 'mvs_album', 'public', 'Open harbour walk' );
		$private = $make( 'mvs_album', 'private', 'Secret family album' );
		$members = $make( 'mvs_collection', 'members', 'Members picks list' );
		$embed   = static function ( int $id ): int {
			$request = new WP_REST_Request( 'GET', '/oembed/1.0/embed' );
			$request->set_param( 'url', home_url( '/?p=' . $id ) );
			return rest_do_request( $request )->get_status();
		};

		wp_set_current_user( 0 );
		$this->assertSame( 200, $embed( $open ), 'Positive control: a public album still embeds.' );
		$this->assertSame( 404, $embed( $private ), 'A guest gets no card for a private album.' );
		$this->assertSame( 404, $embed( $members ), 'A guest gets no card for a members-only collection.' );

		wp_set_current_user( $owner );
		$this->assertSame( 404, $embed( $private ), 'Not even its owner: the card is answered as a visitor.' );

		// An admin draws a post with a bare link to the collection: the saved copy must not name it.
		wp_set_current_user( $admin );
		$blocked = static function () {
			return new \WP_Error( 'http_request_failed', 'No network in tests.' );
		};
		add_filter( 'pre_http_request', $blocked );
		$post            = self::factory()->post->create( array( 'post_author' => $admin ) );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP_Embed caches against the global post.
		$html            = $GLOBALS['wp_embed']->autoembed( home_url( '/?p=' . $members ) );
		$saved           = implode( ' ', array_map( 'maybe_serialize', get_post_meta( $post ) ) );
		$pre             = apply_filters( 'pre_oembed_result', null, home_url( '/?p=' . $members ), array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, asked as the editor's Embed block does.
		remove_filter( 'pre_http_request', $blocked );
		unset( $GLOBALS['post'] );
		$this->assertStringNotContainsString( 'Members picks list', $html, 'The drawn post shows no hidden name.' );
		$this->assertStringNotContainsString( 'Members picks list', $saved, 'The saved embed copy holds no hidden name.' );
		$this->assertNull( $pre, 'The editor Embed block gets no card for it either.' );

		wp_set_current_user( 0 );
		add_filter( 'mvs_rest_require_auth', '__return_true' );
		$this->assertSame( 404, $embed( $open ), 'On a private community no album has a card.' );
	}

	/**
	 * A card WordPress saved while the collection was public stops showing once it is hidden, for every reader,
	 * and comes back when it is public again: the saved copy is checked when drawn, never deleted.
	 *
	 * @return void
	 */
	public function test_saved_embed_card_hides_and_comes_back(): void {
		$owner  = self::factory()->user->create();
		$member = self::factory()->user->create();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$list   = self::factory()->post->create(
			array(
				'post_type'   => 'mvs_collection',
				'post_author' => $owner,
				'post_status' => 'publish',
				'post_title'  => 'Harbour lights picks',
			)
		);
		update_post_meta( $list, '_mvs_privacy', 'public' );
		$url     = home_url( '/?p=' . $list );
		$post    = self::factory()->post->create(
			array(
				'post_author'  => $admin,
				'post_content' => "Have a look:\n\n" . $url . "\n",
			)
		);
		$read    = static function () use ( $post ): string {
			$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the_content draws for the global post.
			setup_postdata( $GLOBALS['post'] );
			$html = (string) apply_filters( 'the_content', get_post_field( 'post_content', $post ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
			wp_reset_postdata();
			return $html;
		};
		$saved   = static function () use ( $post ): string {
			return implode( ' ', array_map( 'maybe_serialize', get_post_meta( $post ) ) );
		};
		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );

		wp_set_current_user( $admin );
		$this->assertStringContainsString( 'Harbour lights picks', $read(), 'Positive control: a public collection draws its card.' );
		$this->assertStringContainsString( 'Harbour lights picks', $saved(), 'WordPress saved the card with the post.' );

		update_post_meta( $list, '_mvs_privacy', 'members' );
		$privacy->flush_cache();
		$readers = array(
			'guest'  => 0,
			'owner'  => $owner,
			'member' => $member,
		);
		foreach ( $readers as $who => $user ) {
			wp_set_current_user( $user );
			$html = $read();
			$this->assertStringNotContainsString( 'Harbour lights picks', $html, "The {$who} sees no hidden name." );
			$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $html, "The {$who} gets a plain link." );
		}
		$this->assertStringContainsString( 'Harbour lights picks', $saved(), 'The saved copy was not deleted.' );

		update_post_meta( $list, '_mvs_privacy', 'public' );
		$privacy->flush_cache();
		wp_set_current_user( 0 );
		$this->assertStringContainsString( 'Harbour lights picks', $read(), 'Public again: the card comes back.' );
		unset( $GLOBALS['post'] );
	}

	/**
	 * A saved card is checked whatever form its address takes: www. or upper-case host, or a pretty address that
	 * no longer resolves because the album was renamed or trashed. Other sites and other pages are left alone.
	 *
	 * @return void
	 */
	public function test_saved_card_check_covers_every_address_form(): void {
		$owner   = self::factory()->user->create();
		$make    = static function ( string $privacy, string $slug ) use ( $owner ): int {
			$id = self::factory()->post->create(
				array(
					'post_type'   => 'mvs_album',
					'post_author' => $owner,
					'post_status' => 'publish',
					'post_name'   => $slug,
				)
			);
			update_post_meta( $id, '_mvs_privacy', $privacy );
			return $id;
		};
		$open    = $make( 'public', 'sunny-pier' );
		$hidden  = $make( 'members', 'quiet-cove' );
		$renamed = $make( 'members', 'old-name' );
		$trashed = $make( 'members', 'gone-album' );
		wp_update_post(
			array(
				'ID'        => $renamed,
				'post_name' => 'new-name',
			)
		);
		wp_trash_post( $trashed );
		$deleted = $make( 'members', 'wiped-album' );
		wp_delete_post( $deleted, true );
		// An attachment that took the renamed album's old slug, and a static front page, must not stand in for it.
		self::factory()->attachment->create(
			array(
				'post_name'  => 'old-name',
				'post_title' => 'Old name image',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		\WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->flush_cache();
		$card  = '<blockquote>Saved name</blockquote>';
		$draw  = static function ( string $url ) use ( $card ): string {
			return (string) apply_filters( 'embed_oembed_html', $card, $url, array(), 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		};
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$upper = str_replace( '://' . $host, '://WWW.' . strtoupper( $host ), home_url( '/?mvs_album=quiet-cove' ) );

		wp_set_current_user( 0 );
		$this->assertSame( $card, $draw( home_url( '/?mvs_album=sunny-pier' ) ), 'Positive control: a public album keeps its card.' );
		$this->assertSame( $card, $draw( home_url( '/album/sunny-pier/' ) ), 'Positive control: also by its pretty address.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/?mvs_album=quiet-cove' ) ), 'The album\'s own address is checked.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/album/quiet-cove/' ) ), 'Its pretty address too.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( $upper ), 'A www. or upper-case host is the same site.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/album/old-name/' ) ), 'A renamed album\'s old address shows no saved name.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/?mvs_album=gone-album' ) ), 'A trashed album\'s address shows no saved name.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/?mvs_album=old-name' ) ), 'An attachment with the old slug does not stand in for the album.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/?p=' . $deleted ) ), 'A deleted album\'s address shows no saved name.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/?p=' . $hidden . '&mvs_album=sunny-pier' ) ), 'A public album named beside a hidden one does not open the card.' );
		$this->assertStringNotContainsString( 'Saved name', $draw( home_url( '/album/quiet-cove/?mvs_album=sunny-pier' ) ), 'Neither does a public album in the query of a hidden one\'s address.' );
		$this->assertSame( $card, $draw( home_url( '/?p=' . $open ) ), 'Positive control: a public album by ?p= keeps its card.' );
		$this->assertSame( $card, $draw( home_url( '/some-other-page/' ) ), 'Another page of the site keeps its card.' );
		$this->assertSame( $card, $draw( 'https://www.youtube.com/watch?v=abc' ), 'Another site keeps its card.' );
	}

	/**
	 * Every list of albums and collections, and a tag page, asks a guest to log in.
	 */
	public function test_lists_and_feeds_are_gated(): void {
		$tag = self::factory()->term->create( array( 'taxonomy' => 'mvs_tag', 'slug' => 'harbour' ) );
		self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_status' => 'publish' ) );
		wp_set_object_terms( self::factory()->post->create(), array( $tag ), 'mvs_tag' );
		$lists = array(
			'?post_type=mvs_album',
			'?post_type=mvs_collection',
			'?feed=rss2&post_type=mvs_album',
			'?feed=rss2&post_type[]=mvs_album&post_type[]=post',
			'?mvs_tag=harbour',
		);

		foreach ( $lists as $list ) {
			$this->go_to( home_url( '/' . $list ) );
			$this->assertFalse( CommunityPrivacyGate::page_needs_login(), "Open community: {$list}" );
		}

		add_filter( 'mvs_rest_require_auth', '__return_true' );
		foreach ( $lists as $list ) {
			$this->go_to( home_url( '/' . $list ) );
			$this->assertTrue( CommunityPrivacyGate::page_needs_login(), "Closed community: {$list}" );
		}
		$this->go_to( home_url( '/?feed=rss2' ) );
		$this->assertFalse( CommunityPrivacyGate::page_needs_login(), 'The blog feed is not ours to gate.' );

		$this->assertSame( array( 0 ), apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_type' => 'mvs_album' ), 'mvs_album' )['post__in'] ?? null );

		wp_set_current_user( self::factory()->user->create() );
		$this->go_to( home_url( '/?post_type=mvs_album' ) );
		$this->assertFalse( CommunityPrivacyGate::page_needs_login(), 'A member sees the list.' );
	}

	/**
	 * WordPress's own media route names no member's profile picture to a guest, and still lists the site's files.
	 */
	public function test_core_media_route_leaves_out_profile_pictures(): void {
		$member = self::factory()->user->create();
		$logo   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$avatar = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_user_meta( $member, \WPMediaVerse\Services\ProfileService::AVATAR_META_KEY, $avatar );
		wp_set_current_user( 0 );
		$list = static function () {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) );
			return array( wp_list_pluck( $response->get_data(), 'id' ), (int) $response->get_headers()['X-WP-Total'] );
		};

		$this->assertEqualsCanonicalizing( array( $logo, $avatar ), $list()[0] );

		add_filter( 'mvs_rest_require_auth', '__return_true' );
		$this->assertSame( array( array( $logo ), 1 ), $list() );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/media/{$avatar}" ) )->get_status() );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/media/{$logo}" ) )->get_status() );

		wp_set_current_user( $member );
		$this->assertContains( $avatar, $list()[0], 'A member sees what they saw before.' );
	}
}
