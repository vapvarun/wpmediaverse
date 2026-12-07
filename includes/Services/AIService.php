<?php
/**
 * AI service.
 *
 * Orchestrates AI providers for media analysis, tagging, and moderation.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Orchestrates AI-powered media analysis via pluggable providers.
 */
class AIService {

	/**
	 * Canonical content-safety categories the AI moderation can flag. These are
	 * the keys the model returns in `flags` and the keys the admin enables via
	 * the `mvs_ai_moderation_categories` rule setting (all enabled by default).
	 *
	 * @var string[]
	 */
	const MODERATION_CATEGORIES = array( 'nudity', 'violence', 'hate', 'self-harm', 'drugs', 'spam' );

	/**
	 * The moderation categories currently enabled by the admin (the "rule").
	 *
	 * Falls back to every category so the rule is never blank — an empty setting
	 * would otherwise silently disable all flagging.
	 *
	 * @return string[]
	 */
	public static function get_enabled_moderation_categories(): array {
		$enabled = get_option( 'mvs_ai_moderation_categories', self::MODERATION_CATEGORIES );
		if ( ! is_array( $enabled ) || empty( $enabled ) ) {
			return self::MODERATION_CATEGORIES;
		}
		$enabled = array_values( array_intersect( $enabled, self::MODERATION_CATEGORIES ) );
		return empty( $enabled ) ? self::MODERATION_CATEGORIES : $enabled;
	}

	/**
	 * The full list of terms narrated to the AI as "what this community does not
	 * allow": the enabled built-in categories plus the site owner's custom terms
	 * (mvs_ai_moderation_custom_terms). Used to build the moderation prompt.
	 *
	 * Exposed to non-Free providers via the `mvs_ai_moderation_terms` filter so
	 * the Pro Anthropic provider can read it without touching Free options.
	 *
	 * @return string[]
	 */
	public static function get_moderation_terms(): array {
		$terms  = self::get_enabled_moderation_categories();
		$custom = (string) get_option( 'mvs_ai_moderation_custom_terms', '' );
		if ( '' !== $custom ) {
			foreach ( preg_split( '/\s*,\s*/', $custom ) as $term ) {
				$term = trim( (string) $term );
				if ( '' !== $term ) {
					$terms[] = $term;
				}
			}
		}
		return array_values( array_unique( $terms ) );
	}

	/**
	 * Suggestive keyword aliases per canonical category.
	 *
	 * The categories are guidance the admin gives the AI about what they don't
	 * want in their community, so matching a provider-reported flag to a category
	 * is intentionally fuzzy (case-insensitive substring), NOT an exact key
	 * match. This lets every provider vocabulary resolve to the same category the
	 * admin toggles — OpenAI "nudity", Google "adult"/"racy", Rekognition
	 * "Explicit Nudity" all map to `nudity`.
	 *
	 * @var array<string, string[]>
	 */
	const MODERATION_CATEGORY_ALIASES = array(
		'nudity'    => array( 'nudity', 'nude', 'adult', 'sexual', 'sex', 'racy', 'explicit', 'porn', 'nsfw', 'suggestive', 'erotic', 'lewd' ),
		'violence'  => array( 'violence', 'violent', 'gore', 'gory', 'blood', 'graphic', 'weapon', 'gun', 'fighting', 'disturbing', 'death', 'injury' ),
		'hate'      => array( 'hate', 'hateful', 'harass', 'racis', 'discrimin', 'offensive', 'slur', 'extremis', 'nazi', 'bully' ),
		'self-harm' => array( 'self-harm', 'self harm', 'selfharm', 'self-injur', 'self injur', 'suicide', 'cutting' ),
		'drugs'     => array( 'drug', 'narcotic', 'substance', 'alcohol', 'tobacco', 'smoking', 'cannabis', 'cocaine', 'marijuana' ),
		'spam'      => array( 'spam', 'scam', 'advertis', 'promotional', 'phishing', 'gambling', 'spoof', 'clickbait' ),
	);

	/**
	 * Resolve a provider-reported flag to a canonical category by suggestive
	 * (case-insensitive substring) matching. Returns null when the flag matches
	 * no known category.
	 *
	 * @param string $flag Provider-reported flag label.
	 * @return string|null Canonical category key, or null.
	 */
	public static function match_moderation_category( string $flag ): ?string {
		$flag = strtolower( trim( $flag ) );
		if ( '' === $flag ) {
			return null;
		}
		foreach ( self::MODERATION_CATEGORY_ALIASES as $category => $aliases ) {
			foreach ( $aliases as $alias ) {
				if ( false !== strpos( $flag, $alias ) ) {
					return $category;
				}
			}
		}
		return null;
	}

	/**
	 * Registered AI providers.
	 *
	 * @var AIProviderInterface[]
	 */
	private $providers = array();

	/**
	 * Register an AI provider.
	 *
	 * @param AIProviderInterface $provider Provider instance.
	 */
	public function register_provider( AIProviderInterface $provider ): void {
		$this->providers[ $provider->get_id() ] = $provider;
	}

	/**
	 * Get the active provider based on settings.
	 *
	 * @return AIProviderInterface|null
	 */
	public function get_active_provider(): ?AIProviderInterface {
		$provider_id = get_option( 'mvs_ai_provider', 'openai' );

		// Back-compat: legacy stored value `google` predates the registered
		// provider id `google_vision`. Without this, an admin who picked Google
		// Vision silently got the OpenAI fallback below. Saved option values do
		// not re-run the sanitizer, so normalize on read too.
		if ( 'google' === $provider_id ) {
			$provider_id = 'google_vision';
		}

		if ( isset( $this->providers[ $provider_id ] ) && $this->providers[ $provider_id ]->is_available() ) {
			return $this->providers[ $provider_id ];
		}

		/**
		 * Whether to fall back to another configured provider when the selected
		 * one has no key.
		 *
		 * Default false since 2.6.0: an owner who chose Claude or Google was
		 * silently billed by OpenAI instead. With no fallback, AI pauses and the
		 * AI tab says why.
		 *
		 * @since 2.6.0
		 *
		 * @param bool   $fallback    Whether to fall back.
		 * @param string $provider_id Selected provider id.
		 */
		if ( apply_filters( 'mvs_ai_provider_fallback', false, $provider_id ) ) {
			foreach ( $this->providers as $provider ) {
				if ( $provider->is_available() ) {
					return $provider;
				}
			}
		}

		return null;
	}

	/**
	 * Analyze a media item's image.
	 *
	 * @param int $media_id Media post ID.
	 * @return array|WP_Error Analysis result or error.
	 */
	public function analyze( int $media_id ) {
		$provider = $this->get_active_provider();
		if ( ! $provider ) {
			return new WP_Error( 'mvs_no_ai_provider', __( 'No AI provider is configured.', 'wpmediaverse' ) );
		}

		if ( ! $this->check_budget() ) {
			return new WP_Error( 'mvs_ai_budget_exceeded', __( 'Monthly AI budget has been exceeded.', 'wpmediaverse' ) );
		}

		// External providers fetch the image over HTTP — must be a signed URL
		// that bypasses the .htaccess deny-all on /wp-content/uploads/wpmediaverse/.
		// A raw URL would 403 against the gate, so we don't fall back to one.
		$image_url = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_url' );
		if ( ! $image_url ) {
			return new WP_Error( 'mvs_no_image', __( 'Media item has no signed file URL.', 'wpmediaverse' ) );
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_status', 'processing' );

		$result = $provider->analyze_image( $image_url );

		if ( ! $result ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_status', 'failed' );
			$this->track_usage( $provider->get_id(), 'analyze', false );
			return new WP_Error( 'mvs_ai_failed', __( 'AI analysis failed.', 'wpmediaverse' ) );
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_description', sanitize_text_field( $result['description'] ) );
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_confidence', (float) $result['confidence'] );

		$this->track_usage( $provider->get_id(), 'analyze', true );

		return $result;
	}

	/**
	 * Auto-tag a media item using AI.
	 *
	 * @param int $media_id Media post ID.
	 * @return string[]|WP_Error Array of tags or error.
	 */
	public function auto_tag( int $media_id ) {
		$provider = $this->get_active_provider();
		if ( ! $provider ) {
			return new WP_Error( 'mvs_no_ai_provider', __( 'No AI provider is configured.', 'wpmediaverse' ) );
		}

		if ( ! $this->check_budget() ) {
			return new WP_Error( 'mvs_ai_budget_exceeded', __( 'Monthly AI budget has been exceeded.', 'wpmediaverse' ) );
		}

		// External providers (OpenAI Vision etc.) fetch the image over HTTP — must be a signed URL
		// that bypasses the .htaccess deny-all on /wp-content/uploads/wpmediaverse/.
		$image_url = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_url' );
		if ( ! $image_url ) {
			return new WP_Error( 'mvs_no_image', __( 'Media item has no signed file URL.', 'wpmediaverse' ) );
		}
		$description = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'ai_description' );

		$tags = $provider->generate_tags( $image_url, $description ? $description : '' );

		if ( ! empty( $tags ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_tags', $tags );

			// Apply tags to the mvs_tag taxonomy if auto-apply is enabled.
			if ( get_option( 'mvs_ai_auto_apply_tags', false ) ) {
				wp_set_object_terms( $media_id, $tags, 'mvs_tag', true );
				$all_terms = wp_get_object_terms( $media_id, 'mvs_tag' ); // Not get_the_terms(): media are not posts.
				if ( $all_terms && ! is_wp_error( $all_terms ) ) {
					\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'tags', wp_json_encode( array_values( wp_list_pluck( $all_terms, 'name' ) ) ) );
				}
			}
		}

		$this->track_usage( $provider->get_id(), 'tags', true );

		return $tags;
	}

	/**
	 * Moderate a media item using AI.
	 *
	 * @param int $media_id Media post ID.
	 * @return array|WP_Error Moderation result or error.
	 */
	public function moderate( int $media_id ) {
		$provider = $this->get_active_provider();
		if ( ! $provider ) {
			return new WP_Error( 'mvs_no_ai_provider', __( 'No AI provider is configured.', 'wpmediaverse' ) );
		}

		// Moderation is a billable provider call like analyze/auto_tag, so it
		// must respect the same monthly spend cap — otherwise auto-moderation
		// runs unbounded against the budget the owner set.
		if ( ! $this->check_budget() ) {
			return new WP_Error( 'mvs_ai_budget_exceeded', __( 'Monthly AI budget has been exceeded.', 'wpmediaverse' ) );
		}

		// External providers fetch the image over HTTP — must be a signed URL.
		$image_url = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_url' );
		if ( ! $image_url ) {
			return new WP_Error( 'mvs_no_image', __( 'Media item has no signed file URL.', 'wpmediaverse' ) );
		}

		$result = $provider->moderate_content( $image_url );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! is_array( $result ) || ! isset( $result['safe'] ) ) {
			return new WP_Error( 'mvs_moderation_failed', __( 'AI moderation returned an invalid response.', 'wpmediaverse' ) );
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_moderation', $result );

		/**
		 * Filters the AI moderation result before the flagging decision.
		 *
		 * @since 1.0.0
		 *
		 * @param array $result   Moderation result with 'safe' key.
		 * @param int   $media_id Media post ID.
		 */
		$result = apply_filters( 'mvs_ai_moderation_result', $result, $media_id );

		// Apply the admin's flag-criteria rule with suggestive matching. Each
		// provider-reported flag is fuzzily resolved to a canonical category
		// (OpenAI "nudity", Google "adult"/"racy", Rekognition "Explicit Nudity"
		// all map to `nudity`), then we flag only when a matched category is one
		// the admin still wants enforced. An unsafe verdict whose flags map to no
		// known category (or names none at all) is trusted as-is, so a provider
		// is never under-flagged.
		$enabled_categories = self::get_enabled_moderation_categories();
		$reported_flags     = ( isset( $result['flags'] ) && is_array( $result['flags'] ) ) ? $result['flags'] : array();

		if ( $result['safe'] ) {
			$should_flag = false;
		} elseif ( empty( $reported_flags ) ) {
			// Unsafe with no specific flag — trust the provider's verdict.
			$should_flag = true;
		} else {
			// A reported flag counts when it maps (suggestively) to an ENABLED
			// built-in category, OR to no built-in category at all — that covers
			// owner custom terms and any other concern the provider surfaces. We
			// only suppress when EVERY flag maps to a built-in category the owner
			// has disabled.
			$should_flag = false;
			foreach ( $reported_flags as $reported_flag ) {
				$category = self::match_moderation_category( (string) $reported_flag );
				if ( null === $category || in_array( $category, $enabled_categories, true ) ) {
					$should_flag = true;
					break;
				}
			}
		}

		if ( $should_flag ) {
			// Load the moderation service first: it registers the mvs_media_flagged listener that applies the owner's
			// auto-action (reject or delete). In a plain cron or Action Scheduler run nothing else had created it, so
			// the setting was ignored.
			\WPMediaVerse\Core\Plugin::container()->get( 'moderation' );
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'moderation_status', 'flagged' );

			/**
			 * Fires when AI flags media content.
			 *
			 * @since 1.0.0
			 *
			 * @param int   $media_id Media post ID.
			 * @param array $result   Moderation result.
			 */
			do_action( 'mvs_media_flagged', $media_id, $result );
		}

		$this->track_usage( $provider->get_id(), 'moderate', true );

		return $result;
	}

	/**
	 * Run full AI pipeline on a media item (analyze + tag + moderate).
	 *
	 * @param int  $media_id Media post ID.
	 * @param bool $auto     True for the automatic upload path, where the
	 *                       owner's Auto-Analyze switch decides whether
	 *                       description and tags are generated at all. False
	 *                       (default) for a deliberate run - the admin re-run
	 *                       button, `wp mvs ai`, the REST analyze route - where
	 *                       the person asked for it, so the switch does not
	 *                       apply.
	 * @return array{description: string|null, tags: string[], moderation: array|null}
	 */
	public function process( int $media_id, bool $auto = false ): array {
		$output = array(
			'description' => null,
			'tags'        => array(),
			'moderation'  => null,
		);

		/**
		 * Filters whether AI analysis should run on a media item.
		 *
		 * Return false to skip AI processing entirely.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $should_analyze Whether to analyze the media.
		 * @param int  $media_id       Media post ID.
		 */
		if ( ! apply_filters( 'mvs_should_ai_analyze', true, $media_id ) ) {
			return $output;
		}

		// Per-feature owner control: description and tag generation are each
		// opt-out (default on) UNDER the auto-analyze master switch - and on the
		// automatic path that switch is now actually honoured.
		//
		// It was not, and the label calls it "master switch for the two options
		// below". maybe_queue_ai() queues when auto-analyze OR auto-moderate is
		// on, and these two gates default open, so an owner who enabled only
		// moderation silently bought a description and a tag call on every
		// upload: three provider calls instead of one, plus AI text written onto
		// media they never asked to have described.
		$generate = ! $auto || get_option( 'mvs_ai_auto_analyze', false );

		if ( $generate && get_option( 'mvs_ai_auto_describe', true ) ) {
			$analysis = $this->analyze( $media_id );
			if ( ! is_wp_error( $analysis ) ) {
				$output['description'] = $analysis['description'];
			}
		}

		if ( $generate && get_option( 'mvs_ai_auto_tag', true ) ) {
			$tags = $this->auto_tag( $media_id );
			if ( ! is_wp_error( $tags ) ) {
				$output['tags'] = $tags;
			}
		}

		if ( get_option( 'mvs_ai_auto_moderate', false ) ) {
			$moderation = $this->moderate( $media_id );
			if ( ! is_wp_error( $moderation ) ) {
				$output['moderation'] = $moderation;
			}
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'ai_status', 'complete' );

		/**
		 * Filters the combined AI processing result before returning.
		 *
		 * @since 1.0.0
		 *
		 * @param array $output   Combined AI results (description, tags, moderation).
		 * @param int   $media_id Media post ID.
		 */
		return apply_filters( 'mvs_ai_result', $output, $media_id );
	}

	/**
	 * Check if the monthly AI budget allows more requests.
	 *
	 * @return bool
	 */
	private function check_budget(): bool {
		// Fallback 10, matching the registered default and what activation writes.
		// A fallback of 0 would mean "no cap" two lines down -
		// so any install missing the row (restored backup, copy-in-place deploy,
		// an activation hook that never ran) would switch the cap off silently, in the
		// expensive direction.
		$budget = (float) get_option( 'mvs_ai_monthly_budget', 10 );
		if ( $budget <= 0 ) {
			return true; // No budget limit set.
		}

		$spent = (float) get_option( self::usage_field_option( 'cost', gmdate( 'Y-m' ) ), 0 );

		return $spent < $budget;
	}

	/**
	 * Per-month, per-field usage counter option name.
	 *
	 * Usage is one small autoload=false row per field rather than one nested
	 * array under a single `mvs_ai_usage` option (autoloaded, read-modify-write
	 * on every AI call): each counter can be incremented atomically instead of
	 * racing a get/update_option round trip, and the counters stay out of the
	 * autoloaded-options blob every request pays for.
	 *
	 * @since 2.6.0
	 *
	 * @param string $field 'calls' | 'success' | 'failed' | 'cost'.
	 * @param string $month 'Y-m'.
	 * @return string
	 */
	private static function usage_field_option( string $field, string $month ): string {
		return 'mvs_ai_usage_' . $month . '_' . $field;
	}

	/**
	 * Atomically add `$delta` to a numeric, autoload=false wp_options row.
	 *
	 * `get_option()` then `update_option()` is a read-modify-write: two
	 * concurrent AI calls can both read count 41 and both write back 42,
	 * silently losing an increment. `option_value = option_value + %f` is a
	 * single UPDATE, atomic at the database layer under concurrency.
	 *
	 * @since 2.6.0
	 *
	 * @param string $option Option name.
	 * @param float  $delta  Amount to add.
	 */
	private static function atomic_increment_option( string $option, float $delta ): void {
		global $wpdb;

		// No-op if the row already exists; creates it autoload=false otherwise.
		add_option( $option, 0, '', false );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value + %f WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$delta,
				$option
			)
		);

		wp_cache_delete( $option, 'options' );
	}

	/**
	 * Track AI API usage for cost monitoring.
	 *
	 * @param string $provider_id Provider identifier.
	 * @param string $action      Action type (analyze, tags, moderate).
	 * @param bool   $success     Whether the call succeeded.
	 */
	private function track_usage( string $provider_id, string $action, bool $success ): void {
		$month = gmdate( 'Y-m' );

		self::atomic_increment_option( self::usage_field_option( 'calls', $month ), 1 );

		if ( ! $success ) {
			self::atomic_increment_option( self::usage_field_option( 'failed', $month ), 1 );
			return;
		}

		self::atomic_increment_option( self::usage_field_option( 'success', $month ), 1 );

		// Estimated cost per call — plugin-defaulted (no settings field). Devs can
		// override per provider/model via the filter; budget tracking uses it.
		/**
		 * Filter the estimated per-call AI cost used for budget tracking.
		 *
		 * @since 1.0.0
		 *
		 * @param float  $cost_per_call Estimated USD cost per AI call.
		 * @param string $provider_id   Active provider id (e.g. openai, anthropic).
		 */
		$cost_per_call = (float) apply_filters(
			'mvs_ai_cost_per_call',
			(float) get_option( 'mvs_ai_cost_per_call', 0.01 ),
			$provider_id
		);

		self::atomic_increment_option( self::usage_field_option( 'cost', $month ), $cost_per_call );
	}

	/**
	 * Get usage stats for the current month.
	 *
	 * @return array{calls: int, success: int, failed: int, cost: float, budget: float}
	 */
	public function get_usage_stats(): array {
		$month = gmdate( 'Y-m' );

		return array(
			'calls'   => (int) get_option( self::usage_field_option( 'calls', $month ), 0 ),
			'success' => (int) get_option( self::usage_field_option( 'success', $month ), 0 ),
			'failed'  => (int) get_option( self::usage_field_option( 'failed', $month ), 0 ),
			'cost'    => (float) get_option( self::usage_field_option( 'cost', $month ), 0 ),
			'budget'  => (float) get_option( 'mvs_ai_monthly_budget', 10 ),
		);
	}
}
