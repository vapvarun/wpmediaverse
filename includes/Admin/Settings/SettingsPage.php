<?php
/**
 * Admin settings page orchestrator.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin settings page for WPMediaVerse.
 *
 * Registered as a submenu under the mvs_media CPT menu. Provides sidebar
 * navigation with grouped section cards. Delegates registration to
 * SettingsRegistrar, field rendering to FieldRenderer, sanitization to
 * Sanitizers, and permissions matrix to PermissionsManager.
 */
class SettingsPage {

	const PAGE_SLUG    = 'mvs-settings';
	const OPTION_GROUP = 'mvs_settings';

	/**
	 * Settings registrar instance.
	 *
	 * @var SettingsRegistrar
	 */
	private $registrar;

	/**
	 * Permissions manager instance.
	 *
	 * @var PermissionsManager
	 */
	private $permissions;

	/**
	 * Constructor. Hooks admin menu and settings registration.
	 */
	public function __construct() {
		$this->registrar   = new SettingsRegistrar();
		$this->permissions = new PermissionsManager();

		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		// Must run before options.php resolves its gate, which happens on
		// admin_init, so register these early rather than on admin_menu.
		add_action( 'admin_init', array( $this, 'register_option_page_capabilities' ), 1 );
		SettingsSaveGuard::register();
		add_action( 'admin_menu', array( $this, 'cleanup_admin_menu' ), 999 );
		add_action( 'admin_init', array( $this->registrar, 'register_all' ) );
		add_action( 'admin_init', array( $this, 'track_settings_changes' ) );
		add_action( 'admin_notices', array( $this, 'handle_settings_notices' ), 1 );

		$this->permissions->init();
	}

	/**
	 * Remove redundant submenu items for a cleaner admin menu.
	 *
	 * Pages remain accessible via direct URL — only the menu links are removed.
	 * Keeps: Overview, All Media, Albums, Collections, Moderation, Stats, Settings.
	 */
	public function cleanup_admin_menu(): void {
		// Pro hides its own pages by registering them with parent=null, not from here: CSS
		// naming Pro slugs would make Free know Pro.
		/**
		 * Filters the MediaVerse admin submenu slugs to hide.
		 *
		 * The pages stay reachable by URL; only the menu links go. Plugins can hide their own
		 * Free-side slugs here without re-implementing the prune.
		 *
		 * @since 1.1.3
		 *
		 * @param string[] $slugs Default empty.
		 */
		$hide_slugs = (array) apply_filters( 'mvs_hide_submenu_slugs', array() );
		if ( empty( $hide_slugs ) ) {
			return;
		}

		add_action(
			'admin_menu',
			static function () use ( $hide_slugs ): void {
				global $submenu;
				$parent = \WPMediaVerse\Core\Plugin::ADMIN_SLUG;
				if ( empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
					return;
				}
				foreach ( $submenu[ $parent ] as $key => $item ) {
					if ( isset( $item[2] ) && in_array( $item[2], $hide_slugs, true ) ) {
						unset( $submenu[ $parent ][ $key ] );
					}
				}
			},
			999
		);
	}

	/**
	 * Track setting changes before they are saved (for contextual notices).
	 */
	public function track_settings_changes(): void {
		// Only on settings save.
		if ( empty( $_POST ) || ! isset( $_POST['option_page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$option_page = sanitize_text_field( wp_unslash( $_POST['option_page'] ) );
		if ( strpos( $option_page, 'mvs_settings' ) !== 0 ) {
			return;
		}

		/**
		 * Fires before WPMediaVerse settings are saved.
		 *
		 * @since 1.0.0
		 *
		 * @param string $option_page The settings page being saved.
		 */
		do_action( 'mvs_settings_before_save', $option_page );

		$old_driver = get_option( 'mvs_storage_driver', 'local' );
		set_transient( 'mvs_old_storage_driver_' . get_current_user_id(), $old_driver, 30 );
	}

	/**
	 * Handle all settings page notices in a single callback.
	 *
	 * WordPress generates one "Settings saved." notice per option group via the
	 * settings_errors transient. Since our page has multiple option groups, this
	 * produces duplicate notices. We suppress them here and render a single
	 * notice below the Save button in the template instead.
	 *
	 * Contextual notices (storage driver change, permissions) are rendered here
	 * as standard admin notices since they convey unique information.
	 */
	public function handle_settings_notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( $screen->id ?? '', 'mvs-settings' ) ) {
			return;
		}

		// The Permissions tab saves through admin-post and comes back with `permissions-saved`, not
		// `settings-updated`; both are a save to report.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['settings-updated'] ) && ! isset( $_GET['permissions-saved'] ) ) {
			return;
		}

		// Suppress WP's duplicate "Settings saved." notices - one per option
		// group, and this page has many - but KEEP anything a sanitize callback
		// actually rejected. Clearing the whole array discarded every
		// add_settings_error() raised anywhere on this screen, Free's or Pro's,
		// so a refused value was silently reverted under a green "Settings
		// saved." The watermark type/image dependency was the first fix to
		// depend on this channel, which is how it surfaced.
		global $wp_settings_errors;

		$mvs_persisted = get_transient( 'settings_errors' );
		if ( is_array( $mvs_persisted ) ) {
			$wp_settings_errors = array_merge( (array) $wp_settings_errors, $mvs_persisted ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		delete_transient( 'settings_errors' );

		$wp_settings_errors = array_values( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			array_filter(
				(array) $wp_settings_errors,
				static function ( $mvs_notice ) {
					// 'updated' / 'success' are WP's own save confirmations; the
					// page prints its own. Everything else is a real message.
					return ! in_array( $mvs_notice['type'] ?? '', array( 'updated', 'success' ), true );
				}
			)
		);

		self::$has_settings_error = (bool) $wp_settings_errors;

		// Storage driver change notice.
		$user_id    = get_current_user_id();
		$old_driver = get_transient( 'mvs_old_storage_driver_' . $user_id );
		$new_driver = get_option( 'mvs_storage_driver', 'local' );

		delete_transient( 'mvs_old_storage_driver_' . $user_id );

		if ( false !== $old_driver && $old_driver !== $new_driver ) {
			$drivers = SettingsRegistrar::storage_driver_choices();
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				sprintf(
					/* translators: %s: where files are now stored, e.g. "Amazon S3" */
					esc_html__( 'New uploads now go to %s.', 'wpmediaverse' ),
					'<strong>' . esc_html( $drivers[ $new_driver ] ?? $new_driver ) . '</strong>'
				)
			);
		}

		// Permissions save notice.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$perms_saved = isset( $_GET['permissions-saved'] ) ? absint( $_GET['permissions-saved'] ) : -1;
		if ( $perms_saved > 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				sprintf(
					esc_html(
						// translators: %d: number of roles whose permissions were updated.
						_n(
							'Permissions updated for %d role.',
							'Permissions updated for %d roles.',
							$perms_saved,
							'wpmediaverse'
						)
					),
					esc_html( $perms_saved )
				)
			);
		} elseif ( 0 === $perms_saved ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Permissions saved. No changes were needed.', 'wpmediaverse' )
			);
		}
	}

	/**
	 * Whether a sanitize callback rejected part of the last submission.
	 *
	 * @since 2.4.2
	 * @var bool
	 */
	private static $has_settings_error = false;

	/**
	 * Guard so the error block renders once, not once per section form.
	 *
	 * @since 2.4.2
	 * @var bool
	 */
	private static $printed_settings_errors = false;

	/**
	 * Let a delegated role actually SAVE the settings screens it can open.
	 *
	 * The capability passed to add_submenu_page() governs opening a screen;
	 * core's options.php resolves its own gate as
	 * `option_page_capability_{$option_page}`, defaulting to manage_options.
	 * The plugin registered no such filter, so a role granted
	 * manage_mvs_settings got a screen it could read and fill in but not
	 * submit - the failure arriving as a bare "You need a higher level of
	 * permission" page after they had typed everything. That is worse than the
	 * 403 it replaced: the screen was honestly closed before, and is now open
	 * and misleading.
	 *
	 * Driven from get_registered_sections(), the same list that declares the
	 * groups, so a new section cannot forget to add itself here.
	 *
	 * @since 2.4.2
	 *
	 * @return void
	 */
	public function register_option_page_capabilities(): void {
		foreach ( $this->get_registered_sections() as $mvs_section ) {
			if ( empty( $mvs_section['option_group'] ) ) {
				continue;
			}

			add_filter(
				'option_page_capability_' . $mvs_section['option_group'],
				static function () {
					// The same meta cap the screens are registered with, so the
					// two can never drift apart.
					return 'mvs_settings_screen';
				}
			);
		}
	}

	/**
	 * Add settings page as submenu under WPMediaVerse (mvs_media CPT menu).
	 */
	public function add_menu_page(): void {
		add_submenu_page(
			\WPMediaVerse\Core\Plugin::ADMIN_SLUG,
			__( 'MediaVerse Settings', 'wpmediaverse' ),
			__( 'Settings', 'wpmediaverse' ),
			'mvs_settings_screen',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	// -------------------------------------------------------------------------
	// Section Registry
	// -------------------------------------------------------------------------

	/**
	 * Get all registered sidebar sections.
	 *
	 * Each section maps a sidebar nav item to its group, page slug, option group,
	 * and section IDs. Extensible via `mvs_settings_sections` filter.
	 *
	 * @return array<string,array>
	 */
	private function get_registered_sections(): array {
		$sections = array(
			'general'    => array(
				'group'        => 'general',
				'label'        => __( 'General', 'wpmediaverse' ),
				'icon'         => 'settings',
				'description'  => __( 'Uploads, privacy defaults, emails and pages.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_general',
				'page_slug'    => self::PAGE_SLUG . '-general',
				'section_ids'  => array( 'mvs_general', 'mvs_emails', 'mvs_pages' ),
				'is_pro'       => false,
				'priority'     => 10,
			),
			'display'    => array(
				'group'        => 'media',
				'label'        => __( 'Display', 'wpmediaverse' ),
				'icon'         => 'images',
				'description'  => __( 'How media grids look.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_display',
				'page_slug'    => self::PAGE_SLUG . '-display',
				'section_ids'  => array( 'mvs_display' ),
				'is_pro'       => false,
				'priority'     => 20,
			),
			'social'     => array(
				'group'        => 'general',
				'label'        => __( 'Messages', 'wpmediaverse' ),
				'icon'         => 'message-circle',
				'description'  => __( 'Who can message whom, and where the chat appears.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_social',
				'page_slug'    => self::PAGE_SLUG . '-social',
				'section_ids'  => array( 'mvs_messaging' ),
				'is_pro'       => false,
				'priority'     => 30,
			),
			'storage'    => array(
				'group'        => 'media',
				'label'        => __( 'Storage', 'wpmediaverse' ),
				'icon'         => 'database',
				'description'  => __( 'Choose where media files are stored.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_storage',
				'page_slug'    => self::PAGE_SLUG . '-storage',
				'section_ids'  => array( 'mvs_storage' ),
				'is_pro'       => false,
				'priority'     => 40,
			),
			'ai'         => array(
				'group'        => 'safety',
				'label'        => __( 'AI', 'wpmediaverse' ),
				'icon'         => 'sparkles',
				'description'  => __( 'AI providers, auto-analysis, and tagging.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_ai',
				'page_slug'    => self::PAGE_SLUG . '-ai',
				'section_ids'  => array( 'mvs_ai' ),
				'is_pro'       => false,
				'priority'     => 50,
			),
			'moderation' => array(
				'group'        => 'safety',
				'label'        => __( 'Moderation', 'wpmediaverse' ),
				'icon'         => 'shield',
				'description'  => __( 'Member reports, AI moderation and community guidelines.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_moderation',
				'page_slug'    => self::PAGE_SLUG . '-moderation',
				'section_ids'  => array( 'mvs_moderation' ),
				'is_pro'       => false,
				'priority'     => 55,
			),
			// No 'permissions' entry since 2.6.0: "Who can upload media" on
			// General answers the question owners ask. The matrix renderer
			// and its admin_post save handler stay for anything linking there.
			'app'        => array(
				'group'        => 'access',
				'label'        => __( 'Mobile App', 'wpmediaverse' ),
				'icon'         => 'smartphone',
				'description'  => __( 'App login and the links the mobile app shows.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_app',
				'page_slug'    => self::PAGE_SLUG . '-app',
				'section_ids'  => array( 'mvs_app' ),
				'is_pro'       => false,
				'priority'     => 72,
			),
			'webhooks'   => array(
				'group'        => 'access',
				'label'        => __( 'Webhooks', 'wpmediaverse' ),
				'icon'         => 'plug',
				'description'  => __( 'Send event notifications to external services.', 'wpmediaverse' ),
				'option_group' => self::OPTION_GROUP . '_webhooks',
				'page_slug'    => self::PAGE_SLUG . '-webhooks',
				'section_ids'  => array( 'mvs_webhooks' ),
				'is_pro'       => false,
				'priority'     => 80,
			),
		);

		/**
		 * Filter the settings sections for sidebar navigation.
		 *
		 * Pro plugins add sections here (S3, BunnyCDN, Feed Layout, Captions, etc.).
		 *
		 * @since 1.0.0
		 *
		 * @param array $sections Section definitions keyed by ID.
		 */
		$sections = apply_filters( 'mvs_settings_sections', $sections );

		// Sort by priority.
		uasort(
			$sections,
			function ( $a, $b ) {
				return ( $a['priority'] ?? 50 ) - ( $b['priority'] ?? 50 );
			}
		);

		return $sections;
	}

	/**
	 * Group sections by their group key.
	 *
	 * @param array $sections Flat sections array.
	 * @return array<string,array> Grouped sections.
	 */
	private function group_sections( array $sections ): array {
		$group_labels = array(
			'general'  => __( 'General', 'wpmediaverse' ),
			'media'    => __( 'Media', 'wpmediaverse' ),
			'safety'   => __( 'Safety', 'wpmediaverse' ),
			'access'   => __( 'Access & Integrations', 'wpmediaverse' ),
			// Legacy keys kept so older filters / Pro builds still resolve.
			'social'   => __( 'General', 'wpmediaverse' ),
			'storage'  => __( 'Media', 'wpmediaverse' ),
			'ai'       => __( 'Safety', 'wpmediaverse' ),
			'advanced' => __( 'Access & Integrations', 'wpmediaverse' ),
			'license'  => __( 'License', 'wpmediaverse' ),
		);

		/**
		 * Filter group labels for sidebar navigation.
		 *
		 * @since 1.0.0
		 *
		 * @param array $group_labels Group labels keyed by group ID.
		 */
		$group_labels = apply_filters( 'mvs_settings_group_labels', $group_labels );

		$grouped = array();
		foreach ( $sections as $id => $section ) {
			$group = $section['group'] ?? 'general';
			if ( ! isset( $grouped[ $group ] ) ) {
				$grouped[ $group ] = array(
					'label'    => $group_labels[ $group ] ?? ucfirst( $group ),
					'sections' => array(),
				);
			}
			$grouped[ $group ]['sections'][ $id ] = $section;
		}

		return $grouped;
	}

	// -------------------------------------------------------------------------
	// Page renderer
	// -------------------------------------------------------------------------

	/**
	 * Scripts of the settings screen.
	 */
	private function enqueue_scripts(): void {
		wp_enqueue_script(
			'mvs-settings-nav',
			MVS_PLUGIN_URL . 'assets/js/settings-nav.js',
			array(),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/settings-nav.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// "Remove" link beside saved keys (Free and Pro secret fields).
		wp_enqueue_script(
			'mvs-secret-fields',
			MVS_PLUGIN_URL . 'assets/js/admin/secret-fields.js',
			array( 'wp-i18n' ),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/secret-fields.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'mvs-secret-fields', 'wpmediaverse', MVS_PLUGIN_DIR . 'languages' );

		// Progressive disclosure for AI provider credentials (show only the
		// selected provider's key/model).
		wp_enqueue_script(
			'mvs-ai-provider-fields',
			MVS_PLUGIN_URL . 'assets/js/admin/ai-provider-fields.js',
			array(),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/ai-provider-fields.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Render the settings page with sidebar navigation.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_mvs_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpmediaverse' ) );
		}

		$sections = $this->get_registered_sections();
		$grouped  = $this->group_sections( $sections );

		$this->enqueue_scripts();
		?>
		<div class="wrap wpmediaverse-admin mvs-settings-page">
			<?php
			$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
				array(
					'title'       => __( 'Settings', 'wpmediaverse' ),
					'icon'        => 'settings',
					'description' => __( 'Choose how members upload, share and see media on your site.', 'wpmediaverse' ),
					'actions'     => '<a href="' . esc_url( admin_url( 'admin.php?page=mvs-setup' ) ) . '" class="mvs-btn"><i data-lucide="wand-2" class="mvs-icon--sm" aria-hidden="true"></i>' . esc_html__( 'Run Setup Wizard', 'wpmediaverse' ) . '</a>',
				)
			);
			echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
			?>

		<div class="mvs-settings-wrap">
			<!-- Sidebar -->
			<div class="mvs-settings-sidebar">
				<div class="mvs-settings-sidebar__brand">
					<span class="mvs-settings-sidebar__logo"><i data-lucide="images"></i></span>
					<div>
						<strong><?php esc_html_e( 'MediaVerse', 'wpmediaverse' ); ?></strong>
						<span><?php esc_html_e( 'SETTINGS', 'wpmediaverse' ); ?></span>
					</div>
				</div>

				<?php foreach ( $grouped as $group_id => $group ) : ?>
					<div class="mvs-settings-nav-group">
						<span class="mvs-settings-nav-group__label"><?php echo esc_html( $group['label'] ); ?></span>
						<?php foreach ( $group['sections'] as $section_id => $section ) : ?>
							<a class="mvs-settings-nav-item" href="#<?php echo esc_attr( $section_id ); ?>" data-section="<?php echo esc_attr( $section_id ); ?>">
								<i data-lucide="<?php echo esc_attr( $section['icon'] ); ?>"></i>
								<?php echo esc_html( $section['label'] ); ?>
								<?php if ( ! empty( $section['is_pro'] ) ) : ?>
									<span class="mvs-pro-badge"><?php esc_html_e( 'Pro', 'wpmediaverse' ); ?></span>
								<?php endif; ?>
							</a>
						<?php endforeach; ?>
						<?php if ( 'access' === $group_id ) : ?>
							<a class="mvs-settings-nav-item" href="<?php echo esc_url( admin_url( 'admin.php?page=' . \WPMediaVerse\Admin\IntegrationsPage::PAGE_SLUG ) ); ?>">
								<i data-lucide="puzzle"></i>
								<?php esc_html_e( 'Add-ons', 'wpmediaverse' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>

				<?php
				/**
				 * Fires after the settings sidebar sections.
				 *
				 * @since 1.0.0
				 */
				do_action( 'mvs_settings_sidebar_after' );
				?>
			</div>

			<!-- Content -->
			<div class="mvs-settings-content">

				<?php foreach ( $sections as $section_id => $section ) : ?>
					<div class="mvs-settings-section" id="section-<?php echo esc_attr( $section_id ); ?>">

						<?php if ( ! empty( $section['renderer'] ) ) : ?>
							<div class="mvs-settings-card">
								<div class="mvs-settings-card__head">
									<p class="mvs-settings-card__title">
										<?php echo esc_html( $section['label'] ); ?>
										<?php if ( ! empty( $section['is_pro'] ) ) : ?>
											<span class="mvs-pro-badge"><?php esc_html_e( 'Pro', 'wpmediaverse' ); ?></span>
										<?php endif; ?>
									</p>
									<p class="mvs-settings-card__desc"><?php echo esc_html( $section['description'] ); ?></p>
								</div>
								<div class="mvs-settings-card__body">
									<?php
									if ( 'permissions' === $section['renderer'] ) {
										$this->permissions->render_permissions_tab();
									} else {
										/**
										 * Fires to render custom settings section content.
										 *
										 * @since 1.0.0
										 * @param array $section Section configuration.
										 */
										do_action( 'mvs_settings_render_' . $section['renderer'], $section );
									}
									?>
								</div>
							</div>
						<?php elseif ( ! empty( $section['page_slug'] ) ) : ?>
							<form action="options.php" method="post">
								<?php
								// Show what a sanitize callback rejected. Once, not once per
								// section - this block sits inside the section loop and every
								// section renders its own form.
								if ( self::$has_settings_error && ! self::$printed_settings_errors ) {
									self::$printed_settings_errors = true;
									settings_errors();
								}
								// The confirmation sits at the top, where the page reloads;
								// below the Save button it would be far below the fold. Never claim success when part of the
								// submission was rejected.
								if ( isset( $_GET['settings-updated'] ) && ! self::$has_settings_error ) : // phpcs:ignore WordPress.Security.NonceVerification
									?>
									<div class="mvs-save-notice" role="status">
										<p><?php esc_html_e( 'Settings saved.', 'wpmediaverse' ); ?></p>
										<button type="button" class="mvs-save-notice__dismiss" aria-label="<?php esc_attr_e( 'Dismiss this notice', 'wpmediaverse' ); ?>">&times;</button>
									</div>
									<?php
								endif;
								?>
								<?php settings_fields( $section['option_group'] ); ?>
								<?php
								// Posts the names this form rendered, so a Save never resets a
								// setting that was not on screen (SettingsSaveGuard).
								SettingsSaveGuard::render_with_manifest(
									function () use ( $section, $section_id ) {
										$this->render_section_cards( $section, $section_id );
									}
								);
								?>
								<div class="mvs-settings-section__footer">
									<?php submit_button( __( 'Save Changes', 'wpmediaverse' ), 'primary', 'submit', false ); ?>
								</div>
							</form>
						<?php endif; ?>
						<?php
						if ( ! \WPMediaVerse\Core\Plugin::is_pro_active() ) {
							$this->render_pro_upsell( $section_id );
						}
						?>
					</div>
				<?php endforeach; ?>

			</div>
		</div>
		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Render settings as card-based sections.
	 *
	 * Each section_id gets its own card with a header band (title + description)
	 * and a form-table body. For sidebar items with a single section_id, the
	 * sidebar item's label is used. For multiple section_ids, each card uses
	 * the WP section title registered via add_settings_section().
	 *
	 * @param array  $section    Sidebar section config.
	 * @param string $section_key Sidebar section key.
	 */
	private function render_section_cards( array $section, string $section_key ): void {
		global $wp_settings_sections, $wp_settings_fields;

		$page_slug = $section['page_slug'];
		$ids       = $section['section_ids'];
		$is_pro    = ! empty( $section['is_pro'] );

		if ( count( $ids ) <= 1 ) {
			// Single card: use the sidebar item's label as card header.
			?>
			<div class="mvs-settings-card" data-section="<?php echo esc_attr( $ids[0] ?? '' ); ?>"<?php self::print_show_when( $wp_settings_sections[ $page_slug ][ $ids[0] ?? '' ]['show_when'] ?? '' ); ?>>
				<div class="mvs-settings-card__head">
					<p class="mvs-settings-card__title">
						<?php echo esc_html( $section['label'] ); ?>
						<?php if ( $is_pro ) : ?>
							<span class="mvs-pro-badge"><?php esc_html_e( 'Pro', 'wpmediaverse' ); ?></span>
						<?php endif; ?>
					</p>
					<p class="mvs-settings-card__desc"><?php echo esc_html( $section['description'] ); ?></p>
				</div>
				<table class="form-table" role="presentation">
					<?php $this->render_section_fields( $page_slug, $ids ); ?>
				</table>
			</div>
			<?php
			return;
		}

		// Multiple section_ids: each gets its own card.
		$is_first = true;
		foreach ( $ids as $sid ) {
			if ( empty( $wp_settings_fields[ $page_slug ][ $sid ] ) ) {
				continue;
			}

			$wp_section = $wp_settings_sections[ $page_slug ][ $sid ] ?? null;
			$title      = $wp_section ? $wp_section['title'] : $section['label'];

			// Get description: try WP section callback output, fall back to sidebar description for first card.
			$desc_html = '';
			if ( $wp_section && is_callable( $wp_section['callback'] ) && '__return_null' !== $wp_section['callback'] ) {
				ob_start();
				call_user_func( $wp_section['callback'], $wp_section );
				$desc_html = ob_get_clean();
			} elseif ( $is_first && ! empty( $section['description'] ) ) {
				$desc_html = '<p>' . esc_html( $section['description'] ) . '</p>';
			}
			?>
			<div class="mvs-settings-card" data-section="<?php echo esc_attr( $sid ); ?>"<?php self::print_show_when( $wp_section['show_when'] ?? '' ); ?>>
				<div class="mvs-settings-card__head">
					<p class="mvs-settings-card__title">
						<?php echo esc_html( $title ); ?>
						<?php if ( $is_pro ) : ?>
							<span class="mvs-pro-badge"><?php esc_html_e( 'Pro', 'wpmediaverse' ); ?></span>
						<?php endif; ?>
					</p>
					<?php if ( $desc_html ) : ?>
						<div class="mvs-settings-card__desc"><?php echo $desc_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $desc_html is constructed from wp_kses_post()-filtered settings copy and our own static strings; never raw user input. ?></div>
					<?php endif; ?>
				</div>
				<table class="form-table" role="presentation">
					<?php $this->render_section_fields( $page_slug, array( $sid ) ); ?>
				</table>
			</div>
			<?php
			$is_first = false;
		}
	}

	/**
	 * Render only specific section fields from a page slug.
	 *
	 * Uses WordPress globals to render fields for specific section IDs,
	 * allowing one sidebar item to show a subset of a page slug's fields.
	 *
	 * @param string   $page_slug   The settings page slug.
	 * @param string[] $section_ids Section IDs to render.
	 */
	private function render_section_fields( string $page_slug, array $section_ids ): void {
		global $wp_settings_fields;

		foreach ( $section_ids as $section_id ) {
			if ( empty( $wp_settings_fields[ $page_slug ][ $section_id ] ) ) {
				continue;
			}
			foreach ( $wp_settings_fields[ $page_slug ][ $section_id ] as $field ) {
				$class = '';
				if ( ! empty( $field['args']['class'] ) ) {
					$class = ' class="' . esc_attr( $field['args']['class'] ) . '"';
				}
				echo '<tr' . $class; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class is " class=\"...\"" assembled with esc_attr() above; no raw user input.
				self::print_show_when( $field['args']['show_when'] ?? '' );
				echo '>';
				if ( ! empty( $field['title'] ) ) {
					echo '<th scope="row">';
					if ( ! empty( $field['args']['label_for'] ) ) {
						echo '<label for="' . esc_attr( $field['args']['label_for'] ) . '">' . esc_html( $field['title'] ) . '</label>';
					} else {
						echo esc_html( $field['title'] );
					}
					echo '</th>';
				}
				echo '<td>';
				call_user_func( $field['callback'], $field['args'] );
				echo '</td></tr>';
			}
		}
	}

	/**
	 * Print a row's or card's show/hide rule for assets/js/admin/ai-provider-fields.js.
	 *
	 * A field declares it as the `show_when` arg, a section as the `show_when`
	 * key of add_settings_section()'s $args. Syntax: `name`, `name=value`, `a|b`.
	 *
	 * @param string $rule Rule, or '' for none.
	 */
	private static function print_show_when( string $rule ): void {
		if ( '' !== $rule ) {
			echo ' data-mvs-show-when="' . esc_attr( $rule ) . '"';
		}
	}

	// -------------------------------------------------------------------------
	// Settings Panels Renderer (General tab)
	// -------------------------------------------------------------------------

	/**
	 * Render the Pro upsell section below settings, tailored to the active tab.
	 *
	 * @param string $active_tab Current tab slug.
	 */
	private function render_pro_upsell( string $active_tab ): void {
		$features = $this->get_pro_features_for_tab( $active_tab );

		if ( empty( $features ) ) {
			return;
		}
		?>
		<div class="mvs-pro-section">
			<h3>
				<?php esc_html_e( 'Get more with MediaVerse Pro', 'wpmediaverse' ); ?>
				<span class="mvs-pro-badge"><?php esc_html_e( 'Pro', 'wpmediaverse' ); ?></span>
			</h3>
			<ul>
				<?php foreach ( $features as $feature ) : ?>
					<li><?php echo esc_html( $feature ); ?></li>
				<?php endforeach; ?>
			</ul>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . \WPMediaVerse\Admin\IntegrationsPage::COMPARE_SLUG ) ); ?>" class="mvs-pro-cta"><?php esc_html_e( 'See what Pro adds', 'wpmediaverse' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Get Pro feature list for a specific settings tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string[] Feature descriptions.
	 */
	private function get_pro_features_for_tab( string $tab ): array {
		$features = array(
			'storage' => array(
				__( 'Amazon S3 cloud storage for unlimited scalability', 'wpmediaverse' ),
				__( 'BunnyCDN integration for global content delivery', 'wpmediaverse' ),
				__( 'Image watermarking with custom position and opacity', 'wpmediaverse' ),
			),
			'display' => array(
				__( 'Video chapters and resume playback', 'wpmediaverse' ),
				__( 'Auto-generated video captions (Whisper AI)', 'wpmediaverse' ),
			),
			'ai'      => array(
				__( 'Google Vision AI provider', 'wpmediaverse' ),
				__( 'AWS Rekognition AI provider', 'wpmediaverse' ),
			),
		);

		return $features[ $tab ] ?? array();
	}
}
