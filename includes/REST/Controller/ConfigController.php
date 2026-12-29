<?php
/**
 * App config REST controller.
 *
 * @package WPMediaVerse
 * @since   1.9.0
 */

namespace WPMediaVerse\REST\Controller;

defined( 'ABSPATH' ) || exit;

use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Public, pre-login app configuration endpoint.
 *
 * The single call a native/headless client makes before theming itself and
 * deciding which feature surfaces to mount. Returns only what the core
 * `/wp-json/` index cannot express (branding + feature flags); site name,
 * description, icon and auth come from the core index, never restated here.
 *
 * Branding has no Free settings today, so it is filter-driven
 * (`mvs_app_config_branding`) — Pro / a white-label add-on supplies values.
 * Feature flags are the union of Free's always-on capabilities and whatever
 * Pro contributes through `mvs_app_config_features`, so the contract stays
 * additive: a new plugin joins the map without any change here.
 */
final class ConfigController extends WP_REST_Controller {

	/**
	 * App contract version. Raise it only when a field the app reads changes
	 * meaning or moves; new fields are additive and keep it.
	 *
	 * @since 2.8.2
	 * @var int
	 */
	public const CONTRACT_VERSION = 1;

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'mvs/v1';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'app';

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/config',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_config' ),
					'permission_callback' => '__return_true',
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Build the app config payload.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_config( $request ) {
		// The request WAS discarded here — nothing in the payload depended on it.
		// The ETag does: `If-None-Match` is the whole point of P4.4.
		$dm_access = get_option( 'mvs_dm_access', 'everyone' );

		/**
		 * App feature flags exposed to clients via /app/config.
		 *
		 * Free seeds its always-on capabilities plus the messaging gate. Pro
		 * filters in its own toggles (battles, challenges, tournaments, boosts,
		 * streaks, video, stories, ...). Keep values boolean.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string,bool> $features Feature flag map.
		 */
		$features = (array) apply_filters(
			'mvs_app_config_features',
			array(
				'messaging'        => \WPMediaVerse\Core\Plugin::messaging_enabled() && ! in_array( (string) $dm_access, array( 'nobody', 'disabled', 'none' ), true ),
				'reactions'        => true,
				'comments'         => true,
				'favorites'        => true,
				'albums'           => true,
				'collections'      => true,
				'follows'          => true,
				'notifications'    => true,
				'activity'         => true,

				// Safety. A native client cannot guess these, and it must not
				// render a Report control that will 403 — App Store guideline 1.2
				// wants a report path that works, and a blocked-list the member
				// can manage.
				'reporting'        => \WPMediaVerse\Social\ReportService::reports_enabled(),
				'blocking'         => true,

				// Guideline 5.1.1(v): an app that lets you create an account must
				// let you begin deleting it in-app. The client needs to know
				// whether this site's plugin is new enough to offer the endpoint,
				// so an older site degrades to a web fallback instead of showing a
				// button that 404s.
				'account_deletion' => \WPMediaVerse\Services\AccountDeletionService::allowed(),

				// May a member sign in by typing their WordPress password
				// (POST /auth/app-password), or must they go through the
				// interactive approval flow? Owner switch, default on. The
				// app needs to know BEFORE it renders the control, so it
				// never offers a path this site will refuse.
				'password_login'   => \WPMediaVerse\Auth\AppCredentials::is_enabled(),

				// Owner switches the app has to mirror, or it offers controls
				// the server overrides: a Download button that 403s, a privacy
				// picker whose choice is replaced by the site default.
				'downloads'        => (bool) get_option( 'mvs_allow_downloads', true ),
				'user_privacy'     => \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy(),
			)
		);

		/**
		 * White-label branding exposed to clients via /app/config.
		 *
		 * No Free settings drive this yet; Pro or a white-label add-on supplies
		 * values. An `app_name` set here names the app on sign-in; without one
		 * the site title is used.
		 *
		 * @since 1.9.0
		 *
		 * @param array $branding Branding values.
		 */
		$theme_logo = wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'medium' ) ?: null;
		$branding   = (array) apply_filters(
			'mvs_app_config_branding',
			array(
				'accent_color'      => null,
				// The site's own logo until an add-on names another.
				'logo_url'          => $theme_logo,
				'login_bg_url'      => null,
				'dark_mode_default' => false,
			)
		);

		/**
		 * Feed layout the site owner chose for presenting their media
		 * (grid|instagram|pinterest|flickr|dribbble). Pro supplies it from
		 * `mvs_pro_feed_layout`; Free defaults to grid. The app renders the
		 * matching presentation so the app mirrors the site owner's intent.
		 *
		 * @since 1.9.0
		 *
		 * @param string $layout Layout slug.
		 */
		$layout = (string) apply_filters( 'mvs_app_config_layout', 'grid' );

		// The owner's own app logo (Pro Mobile App Branding) is the app's light logo, with no dark logo so dark
		// mode shows the same tile. The theme's logos are used only while logo_url is still the theme's.
		$own_logo = (string) ( $branding['logo_url'] ?? '' );
		$own_logo = $own_logo !== (string) $theme_logo ? $own_logo : '';

		$config = self::app_contract() + array(
			'accent_color'      => $branding['accent_color'] ?? null,
			'logo_url'          => $branding['logo_url'] ?? null,
			'login_bg_url'      => $branding['login_bg_url'] ?? null,
			'dark_mode_default' => (bool) ( $branding['dark_mode_default'] ?? false ),

			// The shared app-config shape every Wbcom app reads on sign-in (Jetonomy and
			// BuddyNext send the same block). The top-level keys above stay for older readers.
			'branding'          => array(
				'app_name'             => (string) ( $branding['app_name'] ?? get_bloginfo( 'name' ) ),
				'accent_color'         => (string) ( $branding['accent_color'] ?? '' ),
				'logo_url'             => (string) ( $branding['logo_url'] ?? '' ),
				'login_bg_url'         => (string) ( $branding['login_bg_url'] ?? '' ),
				// The site's own marks for the app header and sign-in, the same three fields every Wbcom app reads.
				'site_icon_url'        => (string) get_site_icon_url( 512 ),
				'logo_light_url'       => '' !== $own_logo ? $own_logo : (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' ),
				'logo_dark_url'        => '' !== $own_logo ? '' : $this->dark_logo_url(),
				'color_scheme_default' => empty( $branding['dark_mode_default'] ) ? 'auto' : 'dark',
			),
			'layout'            => $layout,
			'pro_active'        => \WPMediaVerse\Core\Plugin::is_pro_active(),
			'features'          => array_map( 'boolval', $features ),
			'legal'             => $this->get_legal(),

			// How this SITE signs a member into the app (Wbcom App Auth
			// standard shape — one reader in the app serves every Wbcom
			// product). On combined sites `connect_url` is BuddyNext's
			// bridge; standalone it is empty and the app routes through
			// core's authorize screen or the credentials exchange
			// (`features.password_login` above is that switch).
			'auth'              => \WPMediaVerse\Auth\AppConnect::auth_block(),

			// What this member may upload where, from the same readers the server checks with, so the app never
			// sends a file only to be told 413 or "type not allowed" at the end. Pro adds `documents` alongside.
			'uploads'           => self::uploads_block( get_current_user_id() ),

			// The privacy levels a member may pick for a new upload, and the one it starts on. A new upload has no
			// item yet, so the per-item `privacy_options` cannot serve the picker; without this the app hardcoded
			// its own list and offered BuddyPress "friends" on sites without BuddyPress. Ignore both when
			// `features.user_privacy` is false: the server then applies the site default to every upload.
			'privacy_choices'   => array_map(
				static fn( $value, $label ) => array(
					'value' => (string) $value,
					'label' => (string) $label,
				),
				array_keys( \WPMediaVerse\Core\TemplateHelpers::privacy_choices() ),
				\WPMediaVerse\Core\TemplateHelpers::privacy_choices()
			),
			'default_privacy'   => \WPMediaVerse\Core\SettingsHelper::get_default_privacy(),

			// Limits a client shows before the server refuses (a refused pin answers mvs_pin_limit with the same number).
			'messaging'         => array(
				'max_pinned'    => \WPMediaVerse\Messaging\MessagingService::MAX_PINNED,
				'edit_window'   => \WPMediaVerse\Messaging\MessagingService::edit_window( get_current_user_id() ),
				'remove_for_me' => \WPMediaVerse\Messaging\MessagingService::can_remove_for_me( get_current_user_id() ),
			),
		);

		/**
		 * The whole app config, after Free has assembled its own.
		 *
		 * Pro adds its `documents` block here so the app never hardcodes the
		 * format list, the size ceiling or the preview tiers — a client that
		 * guesses those disagrees with the server the moment an owner changes a
		 * setting, and disagreeing about the size ceiling means uploading a file
		 * only to be told 413 at the end (design §9).
		 *
		 * @since 2.4.0
		 *
		 * @param array $config Assembled config payload.
		 */
		$config = (array) apply_filters( 'mvs_app_config', $config );

		// Changes whenever anything the app would receive changes, including a
		// filter's answer, so the app can tell "same config" without a diff.
		$config['config_version'] = md5( (string) wp_json_encode( $config ) );

		return \WPMediaVerse\REST\ETag::respond( rest_ensure_response( $config ), $request );
	}

	/**
	 * The app contract every Wbcom app reads first: which product this is, whether the app is on, the lowest
	 * supported app version, and the site's reactions, report reasons, clock and hand-off links.
	 *
	 * @since 2.8.2
	 *
	 * @return array<string, mixed>
	 */
	private static function app_contract(): array {
		// The app is Pro-only: one answer for this config and for sign-in.
		$app_enabled = \WPMediaVerse\Auth\AppCredentials::app_enabled();

		return array(
			// The app contract (the same shape every Wbcom app reads). `app`
			// names the product so a member who types another product's site
			// gets "not a MediaVerse site", not a half-working app.
			'app'              => 'mediaverse',
			'contract_version' => self::CONTRACT_VERSION,
			'app_enabled'      => $app_enabled,
			// Why the app is off, in the words members see. Null while it is on.
			'disabled'         => $app_enabled ? null : array(
				'code'    => 'app_not_enabled',
				'message' => __( 'This community has not turned on the app.', 'wpmediaverse' ),
			),

			/**
			 * Lowest app version this site supports, as semver. Empty means no
			 * floor. The app fails OPEN on an empty or malformed value, so a typo
			 * never walls every member out.
			 *
			 * @since 2.8.2
			 *
			 * @param string $version Minimum app version.
			 */
			'min_app_version'  => (string) apply_filters( 'mvs_min_app_version', '' ),

			// Reactions the site accepts, with the labels the web shows.
			'reaction_types'   => array_map(
				static fn( $type ) => array(
					'value' => $type,
					'label' => \WPMediaVerse\Core\TemplateHelpers::reaction_labels()[ $type ] ?? $type,
				),
				\WPMediaVerse\Social\ReactionService::TYPES
			),

			// Report reasons the site accepts (POST /media|comments|users|messages/{id}/report), with the labels the
			// web shows, so the app's picker never offers a reason the server rejects.
			'report_reasons'   => \WPMediaVerse\Social\ReportService::reason_labels(),

			// The site's clock, so the app shows times the way the web does. No
			// server timestamp here: it would change the ETag every second.
			'time'             => array(
				'site_timezone' => (string) get_option( 'timezone_string', '' ),
				'gmt_offset'    => (float) get_option( 'gmt_offset', 0 ),
			),

			// Website pages the app hands off to, so it never guesses a path.
			// `account` is core's profile URL, which BuddyPress and BuddyNext
			// already point at their own account settings.
			'links'            => array(
				'account' => get_edit_profile_url( get_current_user_id() ),
			),
		);
	}

	/**
	 * Upload limits per door, as the server enforces them.
	 *
	 * @param int $user_id Member.
	 * @return array<string, array{max_size:int, allowed_mimes:string[], accept:string}>
	 */
	private static function uploads_block( int $user_id ): array {
		$door = static fn( int $max, array $mimes ) => array(
			'max_size'      => $max,
			'allowed_mimes' => \WPMediaVerse\Services\UploadService::client_mimes( $mimes ),
			'accept'        => \WPMediaVerse\Services\UploadService::accept_attribute( $mimes ),
		);
		return array(
			'media'  => $door( \WPMediaVerse\Core\SettingsHelper::get_max_upload_size( $user_id ), \WPMediaVerse\Services\UploadService::picker_mimes() ),
			'chat'   => $door( \WPMediaVerse\Messaging\MessagingController::max_attachment_size(), \WPMediaVerse\Messaging\MessagingController::allowed_attachment_types() ),
			'avatar' => $door( \WPMediaVerse\Services\ProfileService::avatar_max_size( $user_id ), \WPMediaVerse\Services\ProfileService::avatar_types( $user_id ) ),
		);
	}

	/**
	 * The active theme's dark-mode logo, for the app's dark scheme.
	 *
	 * Reign keeps `reign_dark_mode_logo` (an attachment id or a URL); BuddyX and BuddyX Pro keep
	 * `dark_mode_logo` (a URL). Theme mods belong to the active theme, so only its key holds a value.
	 *
	 * @return string Absolute URL, or '' when the theme has none.
	 */
	private function dark_logo_url(): string {
		$logo = get_theme_mod( 'reign_dark_mode_logo' ) ?: get_theme_mod( 'dark_mode_logo' );
		$url  = is_numeric( $logo ) ? (string) wp_get_attachment_image_url( (int) $logo, 'full' ) : (string) $logo;

		/**
		 * Filter the dark-mode logo the app shows, so a theme MediaVerse does not know can supply its own.
		 *
		 * @since 2.8.3
		 * @param string $url Dark logo URL, or ''.
		 */
		return esc_url_raw( (string) apply_filters( 'mvs_app_dark_logo_url', $url ) );
	}

	/**
	 * The site's legal and safety surface, for a native client.
	 *
	 * App Store guideline 1.2 expects a UGC app to make its privacy policy
	 * reachable *inside* the app and to publish a contact for abuse reports.
	 * These belong to the community, not to us: each site owns its own data, its
	 * own moderators and its own terms, so a single hardcoded Wbcom policy would
	 * be a lie.
	 *
	 * `privacy_policy_url` defaults to WordPress core's own
	 * get_privacy_policy_url(). Every install already has that field, and most
	 * owners have filled it in — which is what makes this scale to thousands of
	 * sites with zero configuration.
	 *
	 * `abuse_contact_email` is only the address the owner typed. Anyone can read
	 * this endpoint, so a blank setting sends null and the app hides the row,
	 * rather than publishing the site admin's own address.
	 *
	 * @since 2.1.0
	 *
	 * @return array<string, string|null>
	 */
	private function get_legal(): array {
		$privacy = get_privacy_policy_url();

		$legal = array(
			'privacy_policy_url'       => '' !== $privacy ? $privacy : null,
			'terms_url'                => (string) get_option( 'mvs_terms_url', '' ),
			'eula_url'                 => (string) get_option( 'mvs_eula_url', '' ),
			'community_guidelines_url' => (string) get_option( 'mvs_guidelines_url', '' ),
			'abuse_contact_email'      => (string) get_option( 'mvs_abuse_contact_email', '' ),
			// The plugin's own words for Delete my account (the wait, what goes, what stays); the app shows them.
			'account_deletion_notice'  => \WPMediaVerse\Services\AccountDeletionService::notice( 0 ),
		);

		/**
		 * Filter the legal/safety URLs handed to native clients.
		 *
		 * A site with no privacy policy set returns null for it, and the client
		 * falls back to its own. Never return a placeholder: a policy link that
		 * goes nowhere is worse than one the client can substitute.
		 *
		 * @since 2.1.0
		 *
		 * @param array<string, string|null> $legal Legal URLs and the abuse contact.
		 */
		$legal = (array) apply_filters( 'mvs_app_config_legal', $legal );

		foreach ( array( 'privacy_policy_url', 'terms_url', 'eula_url', 'community_guidelines_url' ) as $key ) {
			$legal[ $key ] = ! empty( $legal[ $key ] ) ? esc_url_raw( (string) $legal[ $key ] ) : null;
		}

		$legal['abuse_contact_email'] = ! empty( $legal['abuse_contact_email'] )
			? sanitize_email( (string) $legal['abuse_contact_email'] )
			: null;

		return $legal;
	}

	/**
	 * Response schema.
	 *
	 * @return array
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'mvs_app_config',
			'type'       => 'object',
			'properties' => array(
				'accent_color'      => array(
					'type'    => array( 'string', 'null' ),
					'context' => array( 'view' ),
				),
				'logo_url'          => array(
					'type'    => array( 'string', 'null' ),
					'context' => array( 'view' ),
				),
				'login_bg_url'      => array(
					'type'    => array( 'string', 'null' ),
					'context' => array( 'view' ),
				),
				'dark_mode_default' => array(
					'type'    => 'boolean',
					'context' => array( 'view' ),
				),
				'branding'          => array(
					'description' => __( 'Name, logo and colours the app shows on sign-in, in the shape every Wbcom app reads.', 'wpmediaverse' ),
					'type'        => 'object',
					'context'     => array( 'view' ),
					'properties'  => array(
						'site_icon_url'  => array(
							'description' => __( 'The Site Icon at 512 px, or an empty string.', 'wpmediaverse' ),
							'type'        => 'string',
						),
						'logo_light_url' => array(
							'description' => __( 'The owner\'s own app logo when set, else the theme logo (Custom Logo) at full size, or an empty string.', 'wpmediaverse' ),
							'type'        => 'string',
						),
						'logo_dark_url'  => array(
							'description' => __( 'The active theme\'s dark-mode logo; an empty string when the owner\'s own app logo is used or the theme has none.', 'wpmediaverse' ),
							'type'        => 'string',
						),
					),
				),
				'app'               => array(
					'description' => __( 'Which app this site serves.', 'wpmediaverse' ),
					'type'        => 'string',
					'enum'        => array( 'mediaverse' ),
					'context'     => array( 'view' ),
				),
				'contract_version'  => array(
					'description' => __( 'App contract version.', 'wpmediaverse' ),
					'type'        => 'integer',
					'context'     => array( 'view' ),
				),
				'app_enabled'       => array(
					'description' => __( 'Whether the app may connect: Pro active with an active licence.', 'wpmediaverse' ),
					'type'        => 'boolean',
					'context'     => array( 'view' ),
				),
				'disabled'          => array(
					'description' => __( 'Why the app is not turned on (code and member-facing message); null when it is.', 'wpmediaverse' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view' ),
					'properties'  => array(
						'code'    => array( 'type' => 'string' ),
						'message' => array( 'type' => 'string' ),
					),
				),
				'min_app_version'   => array(
					'description' => __( 'Lowest supported app version (semver); empty for none.', 'wpmediaverse' ),
					'type'        => 'string',
					'context'     => array( 'view' ),
				),
				'config_version'    => array(
					'description' => __( 'Changes whenever the config changes.', 'wpmediaverse' ),
					'type'        => 'string',
					'context'     => array( 'view' ),
				),
				'reaction_types'    => array(
					'type'    => 'array',
					'context' => array( 'view' ),
					'items'   => array(
						'type'       => 'object',
						'properties' => array(
							'value' => array( 'type' => 'string' ),
							'label' => array( 'type' => 'string' ),
						),
					),
				),
				'report_reasons'    => array(
					'type'    => 'array',
					'context' => array( 'view' ),
					'items'   => array(
						'type'       => 'object',
						'properties' => array(
							'value' => array( 'type' => 'string' ),
							'label' => array( 'type' => 'string' ),
						),
					),
				),
				'time'              => array(
					'type'       => 'object',
					'context'    => array( 'view' ),
					'properties' => array(
						'site_timezone' => array( 'type' => 'string' ),
						'gmt_offset'    => array( 'type' => 'number' ),
					),
				),
				'links'             => array(
					'type'       => 'object',
					'context'    => array( 'view' ),
					'properties' => array(
						'account' => array(
							'type'   => 'string',
							'format' => 'uri',
						),
					),
				),
				'pro_active'        => array(
					'type'    => 'boolean',
					'context' => array( 'view' ),
				),
				'features'          => array(
					'type'                 => 'object',
					'context'              => array( 'view' ),
					'additionalProperties' => array( 'type' => 'boolean' ),
				),
				'messaging'         => array(
					'description' => __( 'Messaging limits: max_pinned, how many conversations a member may pin; edit_window, seconds a sent message can be edited (0 = off); remove_for_me, whether a member may remove a message from their own view.', 'wpmediaverse' ),
					'type'        => 'object',
					'context'     => array( 'view' ),
					'properties'  => array(
						'max_pinned'    => array( 'type' => 'integer' ),
						'edit_window'   => array( 'type' => 'integer' ),
						'remove_for_me' => array( 'type' => 'boolean' ),
					),
				),
				'uploads'           => array(
					'description'          => __( 'Upload limits per door (media, chat, avatar): max_size in bytes, allowed_mimes, accept.', 'wpmediaverse' ),
					'type'                 => 'object',
					'context'              => array( 'view' ),
					'additionalProperties' => array( 'type' => 'object' ),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}
}
