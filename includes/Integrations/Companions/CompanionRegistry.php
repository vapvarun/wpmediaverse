<?php
/**
 * WPMediaVerse companion registry.
 *
 * A single declarative, filterable catalog of the Wbcom plugins WPMediaVerse
 * integrates with (BuddyNext, Jetonomy, WB Gamification, …). Each entry is
 * DATA, not code - Pro and third parties extend the list via the
 * `mvs_companions` filter. Every UI + integration decision keys off
 * `status()` / `is_active()` (a runtime capability probe), never a hardcoded
 * plugin path, so "works standalone" and "no duplication" both hold:
 * capability present -> delegate; absent -> hide.
 *
 * Self-contained on purpose: this whole `includes/Integrations/Companions/`
 * wrapper is designed to copy cleanly into sibling Wbcom plugins (they all
 * bundle the identical EDD SL SDK the installer speaks to).
 *
 * @package WPMediaVerse\Integrations\Companions
 */

namespace WPMediaVerse\Integrations\Companions;

defined( 'ABSPATH' ) || exit;

final class CompanionRegistry {

	/**
	 * Resolve the companion catalog. Each entry:
	 *   label      string   Display name.
	 *   why        string   One-line value proposition.
	 *   detect     callable Returns true when the companion's capability is live.
	 *   free       array    { item_id, key, basename } for one-click free install.
	 *   pro        array    { item_id, basename } for the license-gated upgrade (optional).
	 *   store_url  string   Product page for the "Upgrade to Pro" link.
	 *   unlocks    string   What this turns on inside WPMediaVerse when connected.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		/**
		 * Filter the WPMediaVerse companion catalog. Pro + third-party plugins
		 * add their own entries here; the installer + admin screen render whatever
		 * this returns.
		 *
		 * @since 2.8.0 Replaces `wpmediaverse_companions` (1.8.0), which still runs but is deprecated.
		 *
		 * @param array<string, array<string, mixed>> $companions Slug => entry.
		 */
		$companions = (array) apply_filters(
			'mvs_companions',
			array(
				'buddynext'            => array(
					'label'     => __( 'BuddyNext', 'wpmediaverse' ),
					'why'       => __( 'Community engine - profiles, activity feeds, and member spaces.', 'wpmediaverse' ),
					'detect'    => static fn() => defined( 'BUDDYNEXT_VERSION' ),
					'free'      => array(
						'item_id'  => 1664401,
						'key'      => 'buddynext9a3c7e1d5f2b8a4c6e0d9b7f1a2c8e55',
						'basename' => 'buddynext/buddynext.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/buddynext/',
					'unlocks'   => __( 'Media uploads and albums visible on member profiles and in activity feeds.', 'wpmediaverse' ),
				),
				'jetonomy'             => array(
					'label'     => __( 'Jetonomy', 'wpmediaverse' ),
					'why'       => __( 'Threaded discussions and Q&A spaces for members.', 'wpmediaverse' ),
					'detect'    => static fn() => function_exists( 'jetonomy' ) || class_exists( '\\Jetonomy\\Plugin' ),
					'free'      => array(
						'item_id'  => 1660320,
						'key'      => 'wbcomfreec7e2a9b45d8f1c3e6a0b9d2f7c4e8a11',
						'basename' => 'jetonomy/jetonomy.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/jetonomy/',
					// No 'unlocks': MediaVerse adds nothing inside Jetonomy today. The
					// line promised attachments in discussion posts that no plugin
					// implements. Add it back with the feature.
				),
				'wb-gamification'      => array(
					'label'     => __( 'WB Gamification', 'wpmediaverse' ),
					'why'       => __( 'Points, badges, and leaderboards for activity.', 'wpmediaverse' ),
					'detect'    => static fn() => defined( 'WB_GAM_VERSION' ) || function_exists( 'wb_gam_submit_event' ),
					'free'      => array(
						'item_id'  => 1662147,
						'key'      => 'wbcomfree6e2a9c1d7b4f3c8a0e5d9b2f1a7c6e11',
						'basename' => 'wb-gamification/wb-gamification.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/wordpress-gamification-plugin/',
					'unlocks'   => __( 'Points for uploads, likes, comments and new followers.', 'wpmediaverse' ),
				),
				'learnomy'             => array(
					'label'     => __( 'Learnomy', 'wpmediaverse' ),
					'why'       => __( 'Full LMS - courses, lessons, quizzes, and certificates.', 'wpmediaverse' ),
					'detect'    => static fn() => defined( 'LEARNOMY_VERSION' ) || class_exists( '\\Learnomy\\Learnomy' ),
					'free'      => array(
						'item_id'  => 1662698,
						'key'      => 'wbcomfree5d8a1f3c7b2e9a4c6f0d1e8b3c9a7f25',
						'basename' => 'learnomy/learnomy.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/learnomy/',
					// No 'unlocks': no built-in integration yet (same as Jetonomy).
				),
				'wp-career-board'      => array(
					'label'     => __( 'WP Career Board', 'wpmediaverse' ),
					'why'       => __( 'Job listings and applicant management with employer profiles.', 'wpmediaverse' ),
					'detect'    => static fn() => defined( 'WCB_VERSION' ) || class_exists( '\\WCB\\Core\\Plugin' ),
					'free'      => array(
						'item_id'  => 1659888,
						'key'      => 'wbcomfree5b8c1e7a9d3f2a4c6e0d1b7f9c2a6e00',
						'basename' => 'wp-career-board/wp-career-board.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/wp-career-board/',
					// No 'unlocks': no built-in integration yet (same as Jetonomy).
				),
				'eventonomy'           => array(
					'label'     => 'Eventonomy',
					'why'       => __( 'Events, RSVPs and calendars.', 'wpmediaverse' ),
					'detect'    => static fn() => defined( 'EVENTONOMY_VERSION' ),
					'free'      => array(
						'item_id'  => 1666307,
						'key'      => 'eventonomyfree7a9c2e5d1f8b4c6a3e0d9b2f7c1a8e44',
						'basename' => 'eventonomy/eventonomy.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/eventonomy/',
				),
				'wb-listora'           => array(
					'label'     => __( 'Listora', 'wpmediaverse' ),
					'why'       => __( 'Member-submitted directory listings.', 'wpmediaverse' ),
					'detect'    => static fn() => defined( 'WB_LISTORA_VERSION' ),
					'free'      => array(
						'item_id'  => 1662779,
						'key'      => 'wbcomfree8a5d1c7e3f2b9a4c6e0d1b7f9c2a6e55',
						'basename' => 'wb-listora/wb-listora.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/listora/',
					// No 'unlocks': no built-in integration yet (same as Jetonomy).
				),
				'wbcom-demo-installer' => array(
					'label'     => 'Wbcom Assistant',
					'why'       => __( 'Sets up your site and fills it with sample people and content, then removes the samples in one click.', 'wpmediaverse' ),
					'detect'    => static fn(): bool => defined( 'WBCOM_DEMO_DIR' ),
					'free'      => array(
						'item_id'  => 1635604,
						'key'      => 'wbcomassistantfree9f2c8a4e7d1b6c3f0a5e8d2b4c7f1a69',
						'basename' => 'wbcom-demo-installer/wbcom-demo-installer.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/wbcom-demo-installer/',
					'screen'    => 'wbcom-demo',
					'logo'      => 'wbcom',
				),
			)
		);
		if ( has_filter( 'wpmediaverse_companions' ) ) {
			$companions = (array) apply_filters_deprecated( 'wpmediaverse_companions', array( $companions ), '2.8.0', 'mvs_companions' );
		}
		return $companions;
	}

	/**
	 * A single companion entry, or null when the slug is unknown.
	 *
	 * @param string $slug Companion slug.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $slug ): ?array {
		$all = self::all();
		return $all[ $slug ] ?? null;
	}

	/**
	 * Lifecycle status of a companion:
	 *   'active'             - its capability probe returns true (installed + on).
	 *   'installed_inactive' - the plugin file is present but not active.
	 *   'not_installed'      - absent.
	 *
	 * @param string $slug Companion slug.
	 */
	public static function status( string $slug ): string {
		$entry = self::get( $slug );
		if ( null === $entry ) {
			return 'not_installed';
		}

		$detect = $entry['detect'] ?? null;
		if ( is_callable( $detect ) && (bool) $detect() ) {
			return 'active';
		}

		// Capability absent - is the free plugin at least on disk (so we offer
		// "Activate" instead of "Install")?
		$basename = (string) ( $entry['free']['basename'] ?? '' );
		if ( '' !== $basename && self::plugin_file_exists( $basename ) ) {
			return 'installed_inactive';
		}

		return 'not_installed';
	}

	/**
	 * Whether a companion's capability is live. The single gate WPMediaVerse
	 * integration code should call before delegating to a companion.
	 *
	 * @param string $slug Companion slug.
	 */
	public static function is_active( string $slug ): bool {
		return 'active' === self::status( $slug );
	}

	/**
	 * Whether a plugin file exists under wp-content/plugins, without loading the
	 * (potentially expensive) full plugin list on every call when WP's helper
	 * isn't available yet.
	 *
	 * @param string $basename e.g. "buddynext/buddynext.php".
	 */
	private static function plugin_file_exists( string $basename ): bool {
		$path = trailingslashit( WP_PLUGIN_DIR ) . ltrim( $basename, '/' );
		return file_exists( $path );
	}
}
