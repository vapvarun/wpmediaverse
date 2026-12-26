<?php
/**
 * Admin overview / dashboard page.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin;

defined( 'ABSPATH' ) || exit;


/**
 * Overview page — the landing page under WPMediaVerse admin menu.
 *
 * Shows at-a-glance stats, quick links, recent uploads, and the status of
 * companion integrations so a site owner can understand the site at once.
 */
class OverviewPage {

	const PAGE_SLUG = 'wpmediaverse';

	/**
	 * Constructor. Registers the admin submenu.
	 */
	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		// Phase 6 (1.2.0): retiring wp_ajax_mvs_* in favor of REST routes
		// under /mvs/v1/admin/. Welcome-dismiss already migrated; demo
		// import/cleanup waiting on the seeder refactor that converts the
		// 1,541-line seed-demo-data.php from "emit JSON mid-flight via
		// wp_send_json_*" to "return a structured array" so the same logic
		// is reusable from REST, WP-CLI, and unit tests.
		add_action( 'wp_ajax_mvs_import_demo_data', array( $this, 'ajax_import_demo_data' ) );
		add_action( 'wp_ajax_mvs_cleanup_demo_data', array( $this, 'handle_cleanup_demo' ) );
	}

	/**
	 * Whether an admin screen belongs to MediaVerse.
	 *
	 * The one definition used for loading admin assets and for showing
	 * MediaVerse-only notices, so the two cannot disagree.
	 *
	 * @since 2.6.0
	 *
	 * @param \WP_Screen|null $screen Current screen.
	 * @return bool
	 */
	public static function is_mvs_screen( $screen ): bool {
		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}

		$id = (string) $screen->id;

		return 'mvs_album' === $screen->post_type
			|| 'mvs_collection' === $screen->post_type
			|| false !== strpos( $id, 'wpmediaverse' )
			|| false !== strpos( $id, 'mvs-' );
	}

	/**
	 * Whether the current request is one of MediaVerse's own admin PAGES (menu pages, not the album and
	 * collection post screens). Read from the `page` slug first: submenu screen ids are built from the
	 * translated parent menu title, so an id test alone misses them on other locales.
	 *
	 * @since 2.8.0
	 *
	 * @return bool
	 */
	public static function is_mvs_page(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		if ( '' !== $page ) {
			return 'wpmediaverse' === $page || str_starts_with( $page, 'mvs-' );
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof \WP_Screen && '' === (string) $screen->post_type && self::is_mvs_screen( $screen );
	}

	/**
	 * Where plugin-housekeeping notices (licence activation, Pro too old) may show: the Plugins and Updates screens
	 * and MediaVerse's own screens, never the dashboard or another plugin's pages.
	 *
	 * @since 2.7.0
	 *
	 * @return bool
	 */
	public static function is_housekeeping_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof \WP_Screen
			&& ( in_array( $screen->id, array( 'plugins', 'plugins-network', 'update-core', 'update-core-network' ), true ) || self::is_mvs_screen( $screen ) );
	}

	/**
	 * Enqueue shared admin CSS on all WPMediaVerse admin pages.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		// Enqueue on any WPMediaVerse admin page.
		if ( self::is_mvs_screen( $screen ) ) {
			wp_enqueue_style(
				'mvs-admin',
				MVS_PLUGIN_URL . 'assets/css/admin.css',
				array(),
				\WPMediaVerse\Core\Plugin::asset_version( 'assets/css/admin.css' )
			);

			wp_enqueue_script(
				'lucide',
				MVS_PLUGIN_URL . 'assets/js/vendor/lucide.min.js',
				array(),
				'0.460.0',
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);

			wp_enqueue_script(
				'mvs-icons',
				MVS_PLUGIN_URL . 'assets/js/admin/icons.js',
				array( 'lucide' ),
				\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/icons.js' ),
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);

			wp_enqueue_script(
				'mvs-toast',
				MVS_PLUGIN_URL . 'assets/js/admin/toast.js',
				array(),
				\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/toast.js' ),
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);

			// Styled confirm modal + delegated handler for destructive
			// [data-mvs-confirm] admin links (replaces native onclick=confirm).
			wp_enqueue_style( 'mvs-admin-confirm', MVS_PLUGIN_URL . 'assets/css/mvs-confirm.css', array(), MVS_VERSION );
			wp_enqueue_script(
				'mvs-admin-confirm',
				MVS_PLUGIN_URL . 'assets/js/frontend/mvs-confirm.js',
				array(),
				\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/frontend/mvs-confirm.js' ),
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_enqueue_script(
				'mvs-admin-confirm-links',
				MVS_PLUGIN_URL . 'assets/js/admin/confirm-links.js',
				array( 'mvs-admin-confirm' ),
				\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/confirm-links.js' ),
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
	}

	/**
	 * Enqueue the overview-page script (demo import/cleanup + welcome dismiss).
	 *
	 * The shared mvs-admin-confirm modal handle is registered in
	 * enqueue_admin_assets() on every mvs screen, so we depend on it here for
	 * the cleanup confirmation. wp-api-fetch backs the welcome-banner dismiss.
	 */
	private function enqueue_overview_script(): void {
		wp_enqueue_script(
			'mvs-admin-overview',
			MVS_PLUGIN_URL . 'assets/js/admin/overview.js',
			array( 'mvs-admin-confirm', 'wp-api-fetch' ),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/overview.js' ),
			array( 'in_footer' => true )
		);

		$explore_page_id = (int) get_option( 'mvs_page_explore', 0 );
		$explore_url     = $explore_page_id ? get_permalink( $explore_page_id ) : '';

		wp_localize_script(
			'mvs-admin-overview',
			'mvsOverview',
			array(
				'exploreUrl' => $explore_url ? esc_url_raw( $explore_url ) : '',
				'i18n'       => array(
					'importing'            => __( 'Importing...', 'wpmediaverse' ),
					'importDemoData'       => __( 'Import Demo Data', 'wpmediaverse' ),
					'importFailedInvalid'  => __( 'Import failed. The server returned an invalid response. Please check wp-content/debug.log.', 'wpmediaverse' ),
					'redirectingToExplore' => __( 'Redirecting to Explore page...', 'wpmediaverse' ),
					'deleting'             => __( 'Deleting...', 'wpmediaverse' ),
					'deleteDemoData'       => __( 'Delete Demo Data', 'wpmediaverse' ),
					'cleanupFailedInvalid' => __( 'Cleanup failed. The server returned an invalid response. Please check wp-content/debug.log.', 'wpmediaverse' ),
					'cleanupConfirm'       => __( 'Delete all demo users and the media, albums, and collections they own? Your real user data will not be touched. This cannot be undone.', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * The number cards at the top of the overview.
	 *
	 * @param array<string, mixed> $stats Numbers from get_stats().
	 */
	private function render_stat_cards( array $stats ): void {
		?>
			<?php // --- Stat Cards --- ?>
			<div class="mvs-admin-stats">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-media' ) ); ?>" class="mvs-stat-card mvs-stat-card--accent">
					<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( $stats['total_media'] ) ); ?></span>
					<span class="mvs-stat-label"><?php esc_html_e( 'Published Media', 'wpmediaverse' ); ?></span>
				</a>
				<?php if ( \WPMediaVerse\Core\Plugin::documents_enabled() ) : // The Documents screen exists only then. ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . \WPMediaVerse\Admin\DocumentListPage::SLUG ) ); ?>" class="mvs-stat-card mvs-stat-card--accent">
					<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( $stats['total_documents'] ) ); ?></span>
					<span class="mvs-stat-label"><?php esc_html_e( 'Documents', 'wpmediaverse' ); ?></span>
				</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=mvs_album' ) ); ?>" class="mvs-stat-card mvs-stat-card--accent">
					<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( $stats['total_albums'] ) ); ?></span>
					<span class="mvs-stat-label"><?php esc_html_e( 'Albums', 'wpmediaverse' ); ?></span>
				</a>
				<?php
				$pending_class = $stats['pending_moderation'] > 0 ? 'mvs-stat-card--danger' : 'mvs-stat-card--success';
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-moderation' ) ); ?>" class="mvs-stat-card <?php echo esc_attr( $pending_class ); ?>">
					<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( $stats['pending_moderation'] ) ); ?></span>
					<span class="mvs-stat-label"><?php esc_html_e( 'Needs review', 'wpmediaverse' ); ?></span>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-stats' ) ); ?>" class="mvs-stat-card mvs-stat-card--accent">
					<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( $stats['total_views'] ) ); ?></span>
					<span class="mvs-stat-label"><?php esc_html_e( 'Total Views', 'wpmediaverse' ); ?></span>
				</a>
				<div class="mvs-stat-card mvs-stat-card--accent">
					<span class="mvs-stat-number"><?php echo esc_html( $stats['storage_used'] ); ?></span>
					<span class="mvs-stat-label"><?php esc_html_e( 'Storage Used', 'wpmediaverse' ); ?></span>
				</div>
			</div>
		<?php
	}

	/**
	 * Render the overview page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpmediaverse' ) );
		}

		$this->enqueue_overview_script();

		$stats        = $this->get_stats();
		$recent_media = $this->get_recent_media();
		$mvs_out      = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
			array(
				'title'       => __( 'MediaVerse', 'wpmediaverse' ),
				'icon'        => 'images',
				'badge'       => 'v' . MVS_VERSION,
				'description' => __( 'Your media sharing platform at a glance.', 'wpmediaverse' ),
			)
		);
		?>
		<div class="wrap wpmediaverse-admin">
			<?php echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper. ?>

			<?php $this->render_getting_started(); ?>

			<?php $this->render_stat_cards( $stats ); ?>

			<?php // --- Main Content Grid --- ?>
			<div class="mvs-admin-columns mvs-admin-columns--2">

				<?php // --- Left Column. ?>
				<div>
					<?php // Quick Links Widget. ?>
					<div class="mvs-admin-widget">
						<div class="mvs-widget-header">
							<h2><?php esc_html_e( 'Quick Links', 'wpmediaverse' ); ?></h2>
						</div>
						<div class="mvs-widget-body">
							<div class="mvs-quick-links">
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-media' ) ); ?>" class="mvs-btn mvs-btn--primary">
									<i data-lucide="images"></i>
									<?php esc_html_e( 'All Media', 'wpmediaverse' ); ?>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-settings' ) ); ?>" class="mvs-btn">
									<i data-lucide="settings"></i>
									<?php esc_html_e( 'Settings', 'wpmediaverse' ); ?>
								</a>
								<?php if ( current_user_can( 'moderate_mvs_media' ) ) : ?>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-moderation' ) ); ?>" class="mvs-btn">
										<i data-lucide="shield"></i>
										<?php esc_html_e( 'Moderation', 'wpmediaverse' ); ?>
										<?php if ( $stats['pending_moderation'] > 0 ) : ?>
											<span class="mvs-badge"><?php echo esc_html( $stats['pending_moderation'] ); ?></span>
										<?php endif; ?>
									</a>
								<?php endif; ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-stats' ) ); ?>" class="mvs-btn">
									<i data-lucide="bar-chart-3"></i>
									<?php esc_html_e( 'Stats', 'wpmediaverse' ); ?>
								</a>
							</div>

							<?php
							// Offer Delete when demo content is present, and Import only on a
							// site with no media at all.
							//
							// `mvs_demo_seeded` is the marker the seeder writes and the cleanup
							// removes, so it answers "is there demo data to delete". Import is a
							// separate question: demo members and media land beside real ones,
							// so it is offered on an empty site only (2.6.0). The count is read
							// live from the repository, not through the day-long aggregate
							// cache, so it cannot go stale. `mvs_show_demo_import` restores the
							// button on a site that already has media.
							$mvs_seeded      = (bool) get_option( 'mvs_demo_seeded' );
							$mvs_show_import = self::demo_import_offered();
							?>
							<?php if ( $mvs_show_import ) : ?>
								<div class="mvs-demo-import mvs-section-divider" id="mvs-demo-import">
									<h4 class="mvs-demo-title"><?php esc_html_e( 'Quick Start with Demo Content', 'wpmediaverse' ); ?></h4>
									<p class="mvs-demo-desc">
										<?php esc_html_e( 'Adds sample photos from demo members, with albums, collections, reactions and comments, so your explore page shows MediaVerse in use. Remove it all later from this page; your own content is not touched.', 'wpmediaverse' ); ?>
									</p>
									<button type="button" class="mvs-btn mvs-btn--primary" id="mvs-import-demo-btn"
										data-nonce="<?php echo esc_attr( wp_create_nonce( 'mvs_import_demo' ) ); ?>">
										<i data-lucide="download"></i>
										<?php esc_html_e( 'Import Demo Data', 'wpmediaverse' ); ?>
									</button>
									<span id="mvs-import-demo-status" class="mvs-status-inline"></span>
									<div class="mvs-import-progress mvs-progress-container mvs-hidden" id="mvs-import-progress">
										<div class="mvs-import-progress-bar mvs-progress-bar" id="mvs-import-progress-bar"></div>
									</div>
								</div>
							<?php endif; ?>
						</div>
					</div>

					<?php
					// Removing demo content is destructive, so it is not a Quick Link:
					// it gets its own widget that says what it removes.
					?>
					<?php if ( $mvs_seeded && current_user_can( 'manage_mvs_settings' ) ) : ?>
						<div class="mvs-admin-widget mvs-widget-spaced">
							<div class="mvs-widget-header">
								<h2><?php esc_html_e( 'Demo content', 'wpmediaverse' ); ?></h2>
							</div>
							<div class="mvs-widget-body mvs-demo-cleanup">
								<p class="mvs-demo-desc">
									<?php esc_html_e( 'Remove the sample members and media the demo import added. Your own content is not touched.', 'wpmediaverse' ); ?>
								</p>
								<button type="button" class="mvs-btn mvs-btn--danger" id="mvs-cleanup-demo-btn"
									data-nonce="<?php echo esc_attr( wp_create_nonce( 'mvs_cleanup_demo' ) ); ?>">
									<i data-lucide="trash-2"></i>
									<?php esc_html_e( 'Delete Demo Data', 'wpmediaverse' ); ?>
								</button>
								<span id="mvs-cleanup-demo-status" class="mvs-status-inline"></span>
							</div>
						</div>
					<?php endif; ?>

					<?php // Frontend Pages Widget. ?>
					<div class="mvs-admin-widget mvs-widget-spaced">
						<div class="mvs-widget-header">
							<h2><?php esc_html_e( 'Frontend Pages', 'wpmediaverse' ); ?></h2>
						</div>
						<div class="mvs-widget-body">
							<?php
							$pages = $this->frontend_pages();

							$all_ok = true;
							?>
							<ul class="mvs-status-list">
								<?php foreach ( $pages as $option_key => $page_info ) : ?>
									<?php
									$page_id  = (int) get_option( $option_key, 0 );
									$page_url = $page_id ? get_permalink( $page_id ) : '';
									$exists   = $page_id > 0 && 'publish' === get_post_status( $page_id );
									if ( ! $exists ) {
										$all_ok = false;
									}
									?>
									<li>
										<span class="mvs-status-label">
											<i data-lucide="<?php echo esc_attr( $page_info['icon'] ); ?>"></i>
											<?php echo esc_html( $page_info['label'] ); ?>
										</span>
										<span class="mvs-status-value">
											<?php if ( $exists && $page_url ) : ?>
												<a href="<?php echo esc_url( $page_url ); ?>" target="_blank" class="mvs-status-ok mvs-link-plain">
													<?php esc_html_e( 'Active', 'wpmediaverse' ); ?> &#8599;
												</a>
											<?php else : ?>
												<span class="mvs-status-bad"><?php esc_html_e( 'Missing', 'wpmediaverse' ); ?></span>
											<?php endif; ?>
										</span>
									</li>
								<?php endforeach; ?>
							</ul>

							<?php if ( ! $all_ok ) : ?>
								<div class="notice notice-warning inline mvs-notice-mt">
									<p>
										<?php esc_html_e( 'Some pages are missing. Deactivate and reactivate the plugin to create them, or add pages manually with shortcodes:', 'wpmediaverse' ); ?>
									</p>
									<ul class="mvs-bulleted-list">
										<?php foreach ( $pages as $option_key => $page_info ) : ?>
											<?php
											$page_id = (int) get_option( $option_key, 0 );
											if ( $page_id > 0 && 'publish' === get_post_status( $page_id ) ) {
												continue;
											}
											?>
											<li><code><?php echo esc_html( $page_info['code'] ); ?></code> &mdash; <?php echo esc_html( $page_info['label'] ); ?></li>
										<?php endforeach; ?>
									</ul>
								</div>
							<?php endif; ?>
						</div>
					</div>
				</div>

				<?php // --- Right Column. ?>
				<div>
					<?php // Recent Uploads Widget. ?>
					<div class="mvs-admin-widget">
						<div class="mvs-widget-header">
							<h2><?php esc_html_e( 'Recent Uploads', 'wpmediaverse' ); ?></h2>
						</div>
						<div class="mvs-widget-body mvs-widget-body--flush">
							<?php if ( empty( $recent_media ) ) : ?>
								<?php
								$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_empty_state(
									array(
										'icon'    => 'image',
										'message' => __( 'No media uploaded yet.', 'wpmediaverse' ),
										'actions' => sprintf(
											'<a href="%1$s" class="mvs-btn mvs-btn--primary">%2$s</a>',
											esc_url( admin_url( 'admin.php?page=mvs-media' ) ),
											esc_html__( 'Upload First Media', 'wpmediaverse' )
										),
									)
								);
								echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes; 'actions' is built escaped here.
								?>
							<?php else : ?>
								<table class="mvs-recent-table">
									<thead>
										<tr>
											<th class="column-thumb">&nbsp;</th>
											<th><?php esc_html_e( 'Title', 'wpmediaverse' ); ?></th>
											<th><?php esc_html_e( 'Author', 'wpmediaverse' ); ?></th>
											<th><?php esc_html_e( 'Date', 'wpmediaverse' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $recent_media as $item ) : ?>
											<?php
											$item_media_id = (int) ( $item['media_id'] ?? 0 );
											$item_title    = $item['title'] ?? '';
											$item_author   = (int) ( $item['post_author'] ?? 0 );
											$item_date     = $item['created_at'] ?? '';
											$thumb_url     = $item_media_id ? \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_thumb_url( $item_media_id, 'thumbnail' ) : '';
											$view_url      = $item_media_id ? \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $item_media_id ) : '';
											$link_url      = $view_url;
											?>
											<tr>
												<td>
													<?php if ( $thumb_url ) : ?>
														<img src="<?php echo esc_url( $thumb_url ); ?>"
															alt="<?php echo esc_attr( $item_title ); ?>"
															class="mvs-thumb"
															loading="lazy" />
													<?php else : ?>
														<span class="mvs-thumb-placeholder">
															<i data-lucide="image"></i>
														</span>
													<?php endif; ?>
												</td>
												<td>
													<?php if ( $link_url ) : ?>
														<a href="<?php echo esc_url( $link_url ); ?>">
															<?php echo esc_html( $item_title ? $item_title : __( '(no title)', 'wpmediaverse' ) ); ?>
														</a>
													<?php else : ?>
														<?php echo esc_html( $item_title ? $item_title : __( '(no title)', 'wpmediaverse' ) ); ?>
													<?php endif; ?>
												</td>
												<td><?php echo esc_html( get_the_author_meta( 'display_name', $item_author ) ); ?></td>
												<td>
													<time datetime="<?php echo esc_attr( $item_date ); ?>">
														<?php echo esc_html( $item_date ? human_time_diff( strtotime( $item_date ), time() ) : '' ); ?>
														<?php if ( $item_date ) : ?>
															<?php esc_html_e( 'ago', 'wpmediaverse' ); ?>
														<?php endif; ?>
													</time>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							<?php endif; ?>
						</div>
						<div class="mvs-widget-footer">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-media' ) ); ?>">
								<?php esc_html_e( 'View all media', 'wpmediaverse' ); ?> &rarr;
							</a>
						</div>
					</div>

					<?php
					// Integrations summary. The Integrations page left the sidebar in
					// 2.6.0; this card is its entry point. Installing plugins is an
					// admin job, so the card is too.
					if ( current_user_can( 'manage_options' ) ) {
						IntegrationsPage::render_overview_card();
					}
					?>
				</div>

			<?php
			/**
			 * Fires after the overview page widgets, for third-party dashboard widgets.
			 *
			 * @since 1.0.0
			 */
			do_action( 'mvs_dashboard_widgets' );
			?>

		</div>
	</div>
		<?php
	}

	/**
	 * Render a dismissible welcome banner for new installs.
	 */
	private function render_getting_started(): void {
		// Don't show if user already dismissed.
		if ( get_user_meta( get_current_user_id(), '_mvs_welcome_dismissed', true ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=mvs-settings' );
		// Step 2 says "Upload", so it goes to the Upload page; Explore only if that page is gone.
		$upload_page_id  = \WPMediaVerse\Core\SettingsHelper::get_page_id( 'upload' );
		$upload_url      = $upload_page_id && 'publish' === get_post_status( $upload_page_id ) ? (string) get_permalink( $upload_page_id ) : '';
		$explore_url_wb  = $upload_url ? $upload_url : \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_url();
		$permissions_url = admin_url( 'admin.php?page=mvs-settings#general' );
		?>
		<div class="mvs-welcome-banner" id="mvs-welcome-banner">
			<div class="mvs-welcome-banner__content">
				<h3><?php esc_html_e( 'Welcome to MediaVerse!', 'wpmediaverse' ); ?></h3>
				<p><?php esc_html_e( 'Your media sharing platform is ready. Follow these steps to get started:', 'wpmediaverse' ); ?></p>
				<div class="mvs-welcome-steps">
					<a href="<?php echo esc_url( $settings_url ); ?>" class="mvs-welcome-step">
						<span class="mvs-welcome-step__number">1</span>
						<span class="mvs-welcome-step__text">
							<strong><?php esc_html_e( 'Configure settings', 'wpmediaverse' ); ?></strong>
							<span><?php esc_html_e( 'Upload limits, privacy, file types', 'wpmediaverse' ); ?></span>
						</span>
					</a>
					<a href="<?php echo esc_url( $explore_url_wb ); ?>" class="mvs-welcome-step">
						<span class="mvs-welcome-step__number">2</span>
						<span class="mvs-welcome-step__text">
							<strong><?php esc_html_e( 'Upload your first media', 'wpmediaverse' ); ?></strong>
							<span><?php esc_html_e( 'Images, videos, or audio files', 'wpmediaverse' ); ?></span>
						</span>
					</a>
					<a href="<?php echo esc_url( $permissions_url ); ?>" class="mvs-welcome-step">
						<span class="mvs-welcome-step__number">3</span>
						<span class="mvs-welcome-step__text">
							<strong><?php esc_html_e( 'Customize permissions', 'wpmediaverse' ); ?></strong>
							<span><?php esc_html_e( 'Control who can upload and manage', 'wpmediaverse' ); ?></span>
						</span>
					</a>
				</div>
				<?php $this->render_pages_created_notice(); ?>
			</div>
			<button type="button" class="mvs-welcome-banner__dismiss" id="mvs-dismiss-welcome"
				aria-label="<?php esc_attr_e( 'Dismiss welcome banner', 'wpmediaverse' ); ?>">
				<i data-lucide="x"></i>
			</button>
		</div>
		<?php
	}

	/**
	 * Render success notice showing auto-created frontend pages.
	 */
	private function render_pages_created_notice(): void {
		$active_pages = array();
		foreach ( $this->frontend_pages() as $option_key => $page_info ) {
			$page_id = (int) get_option( $option_key, 0 );
			if ( $page_id > 0 && 'publish' === get_post_status( $page_id ) ) {
				$active_pages[] = array(
					'label' => $page_info['label'],
					'url'   => get_permalink( $page_id ),
				);
			}
		}

		if ( empty( $active_pages ) ) {
			return;
		}
		?>
		<div class="mvs-welcome-pages">
			<i data-lucide="check-circle" class="mvs-icon-success"></i>
			<span><?php esc_html_e( 'Frontend pages created:', 'wpmediaverse' ); ?></span>
			<?php foreach ( $active_pages as $page ) : ?>
				<a href="<?php echo esc_url( $page['url'] ); ?>" target="_blank">
					<?php echo esc_html( $page['label'] ); ?> &#8599;
				</a>
			<?php endforeach; ?>
		</div>
		<?php
	}

	// Phase 6: ajax_dismiss_welcome removed. Welcome-dismiss now goes through
	// POST /mvs/v1/admin/welcome/dismiss (AdminController). The button JS uses
	// wp.apiFetch.

	// -------------------------------------------------------------------------
	// Data helpers
	// -------------------------------------------------------------------------

	/**
	 * Every page MediaVerse creates, for the Overview's two page lists.
	 *
	 * From Activator::page_definitions(), the list activation creates, so a page
	 * added there shows here too. The label is the page's current title (what the
	 * owner sees in Pages and menus), else the title setup gives it.
	 *
	 * @since 2.8.0
	 *
	 * @return array<string, array{label:string, icon:string, code:string}>
	 */
	private function frontend_pages(): array {
		$icons = array(
			'mvs_page_explore'           => 'images',
			'mvs_page_dashboard'         => 'users',
			'mvs_page_upload'            => 'upload',
			'mvs_page_explore_documents' => 'file-text',
		);
		$pages = array();

		foreach ( \WPMediaVerse\Core\Activator::page_definitions() as $option_key => $definition ) {
			$page_id = (int) get_option( $option_key, 0 );
			$title   = $page_id > 0 ? get_the_title( $page_id ) : '';

			$pages[ $option_key ] = array(
				'label' => '' !== $title ? $title : $definition['title'],
				'icon'  => $icons[ $option_key ] ?? 'file',
				'code'  => $definition['shortcode'],
			);
		}

		return $pages;
	}

	/**
	 * Gather at-a-glance counts.
	 *
	 * @return array{total_media:int, total_documents:int, total_albums:int, pending_moderation:int, total_views:int, storage_used:string}
	 */
	private function get_stats(): array {
		// Single source of truth — see AdminAggregatesService::overview_cards.
		// Cache, invalidation, and query shape all live there per Coding Rule #16.
		return \WPMediaVerse\Core\Plugin::container()->get( 'admin_aggregates' )->overview_cards();
	}

	/**
	 * Fetch the 5 most recent published media items from custom table.
	 *
	 * @return array[] Array of media rows.
	 */
	private function get_recent_media(): array {
		// Single source of truth — see AdminAggregatesService::recent_media.
		return \WPMediaVerse\Core\Plugin::container()->get( 'admin_aggregates' )->recent_media();
	}

	/**
	 * Whether the demo import is on offer: no demo content yet, and a site with
	 * no published media (demo members and media would land beside real ones).
	 * The setup wizard asks the same question, so the two never disagree.
	 *
	 * @return bool
	 */
	public static function demo_import_offered(): bool {
		if ( get_option( 'mvs_demo_seeded' ) ) {
			return false;
		}

		/**
		 * Filters whether the demo import is offered. Return true to offer it on
		 * a site that already has media.
		 *
		 * @since 2.6.0
		 *
		 * @param bool $offer True when the site has no published media.
		 */
		return (bool) apply_filters(
			'mvs_show_demo_import',
			0 === \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->count_published()
		);
	}

	/**
	 * AJAX handler for demo data import.
	 */
	public function ajax_import_demo_data(): void {
		check_ajax_referer( 'mvs_import_demo', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_mvs_settings' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wpmediaverse' ) ) );
		}

		$seeder = MVS_PLUGIN_DIR . 'seed-demo-data.php';
		if ( ! file_exists( $seeder ) ) {
			wp_send_json_error( array( 'message' => __( 'Demo data seeder not found.', 'wpmediaverse' ) ) );
		}

		// Buffer and discard any stray output (PHP notices, DB errors with
		// WP_DEBUG_DISPLAY on, etc.) so the JSON response stays clean.
		ob_start();
		require_once $seeder;
		ob_end_clean();

		// The seeder always terminates via wp_send_json_success()/wp_die() when
		// DOING_AJAX is true (see seed-demo-data.php line 1533). If execution
		// reaches this line, the seeder returned without sending a response.
		wp_send_json_error( array( 'message' => __( 'Seeder did not return a response.', 'wpmediaverse' ) ) );
	}

	/**
	 * AJAX handler for demo data cleanup.
	 */
	public function handle_cleanup_demo(): void {
		check_ajax_referer( 'mvs_cleanup_demo', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_mvs_settings' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wpmediaverse' ) ) );
		}

		$cleanup = MVS_PLUGIN_DIR . 'cleanup-demo-data.php';
		if ( ! file_exists( $cleanup ) ) {
			wp_send_json_error( array( 'message' => __( 'Cleanup script not found.', 'wpmediaverse' ) ) );
		}

		// Buffer and discard stray output so the JSON response stays clean.
		ob_start();
		require_once $cleanup;
		ob_end_clean();

		// The cleanup script terminates via wp_send_json_success()/wp_die() when
		// DOING_AJAX is true. Reaching this point means the script is broken.
		wp_send_json_error( array( 'message' => __( 'Cleanup did not return a response.', 'wpmediaverse' ) ) );
	}
}
