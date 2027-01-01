<?php
/**
 * Admin stats dashboard page.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin;

use WPMediaVerse\Core\MediaTypes;

defined( 'ABSPATH' ) || exit;

use WPMediaVerse\Services\AdminAggregatesService;
use WPMediaVerse\Services\AIService;

/**
 * Admin stats dashboard page.
 */
class StatsPage {

	const PAGE_SLUG = 'mvs-stats';

	/**
	 * AI service.
	 *
	 * @var AIService
	 */
	private $ai;

	/**
	 * Constructor.
	 *
	 * @param AIService $ai AI service.
	 */
	public function __construct( AIService $ai ) {
		$this->ai = $ai;
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_csv_export' ) );
	}

	/**
	 * Add stats page under Media menu.
	 */
	public function add_menu_page(): void {
		add_submenu_page(
			\WPMediaVerse\Core\Plugin::ADMIN_SLUG,
			__( 'Media Stats', 'wpmediaverse' ),
			__( 'Stats', 'wpmediaverse' ),
			'mvs_settings_screen',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Handle CSV export of top media stats.
	 */
	public function handle_csv_export(): void {
		if ( ! isset( $_GET['mvs_export_csv'] ) || ! isset( $_GET['_wpnonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'mvs_export_stats_csv' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_mvs_settings' ) ) {
			return;
		}

		// The export is the Stats page in CSV form, so it asks the SAME question
		// through the same method — if the two disagreed, an owner reconciling
		// the CSV against the dashboard would find rows the totals never counted.
		$top_media = \WPMediaVerse\Core\Plugin::container()->get( 'admin_aggregates' )
			->top_media_by_views( '', 100, MediaTypes::MEDIA_LIBRARY );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=wpmediaverse-stats-' . gmdate( 'Y-m-d' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		// Pass the $escape argument explicitly: PHP 8.1 deprecated relying on
		// its implicit default and PHP 8.4 will change it. Empty string keeps
		// values verbatim (no legacy escape-char rewriting).
		fputcsv( $output, array( 'ID', 'Title', 'Views', 'Reactions', 'Comments', 'Shares' ), ',', '"', '' );

		foreach ( $top_media as $item ) {
			fputcsv(
				$output,
				array(
					$item['media_id'],
					$item['post_title'],
					$item['views'],
					$item['reactions'],
					$item['comments'],
					$item['shares'],
				),
				',',
				'"',
				''
			);
		}

		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export to php://output requires native stream ops.
		exit;
	}

	/**
	 * Get the date-range cutoff datetime (UTC) for a given range key.
	 *
	 * @param string $range Date range key.
	 * @return string|null UTC datetime string (Y-m-d H:i:s) or null for "all".
	 */
	private function get_range_start( string $range ): ?string {
		switch ( $range ) {
			case 'today':
				return gmdate( 'Y-m-d 00:00:00' );
			case 'week':
				return gmdate( 'Y-m-d 00:00:00', strtotime( '-7 days' ) );
			case 'month':
				return gmdate( 'Y-m-d 00:00:00', strtotime( '-30 days' ) );
			default:
				return null;
		}
	}

	/**
	 * Render the stats page with tabs.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'upload_mvs_media' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpmediaverse' ) );
		}

		// Build tabs — Pro can inject "Video Analytics" via this filter.
		$tabs = array(
			'overview' => array(
				'label' => __( 'Overview', 'wpmediaverse' ),
			),
		);

		/**
		 * Filter stats page tabs.
		 *
		 * Pro plugin uses this to inject the "Video Analytics" tab.
		 * Each tab entry: 'slug' => array( 'label' => string, 'callback' => callable ).
		 *
		 * @since 1.1.0
		 *
		 * @param array $tabs Tab definitions.
		 */
		$tabs = apply_filters( 'mvs_stats_tabs', $tabs );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'overview';
		}

		$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
			array(
				'title'       => __( 'Media Stats', 'wpmediaverse' ),
				'icon'        => 'bar-chart-3',
				'description' => __( 'Track views, downloads, reactions, and AI usage across your media library.', 'wpmediaverse' ),
			)
		);
		?>
		<div class="wrap wpmediaverse-admin">
			<?php echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper. ?>

			<?php // Show tabs only when more than 1 tab exists. ?>
			<?php if ( count( $tabs ) > 1 ) : ?>
				<nav class="mvs-admin-tabs">
					<?php foreach ( $tabs as $slug => $tab ) : ?>
						<?php
						$tab_url   = add_query_arg(
							array(
								'page' => self::PAGE_SLUG,
								'tab'  => $slug,
							),
							admin_url( 'admin.php' )
						);
						$is_active = ( $slug === $active_tab );
						?>
						<a href="<?php echo esc_url( $tab_url ); ?>"
							class="mvs-admin-tab <?php echo $is_active ? 'is-active' : ''; ?>">
							<?php echo esc_html( $tab['label'] ); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<?php
			// Render the active tab content.
			if ( 'overview' === $active_tab ) {
				$this->render_overview_tab();
			} elseif ( isset( $tabs[ $active_tab ]['callback'] ) && is_callable( $tabs[ $active_tab ]['callback'] ) ) {
				call_user_func( $tabs[ $active_tab ]['callback'] );
			}
			?>
		</div>
		<?php
	}

	/**
	 * The engagement totals for the chosen range, and how fresh they are.
	 *
	 * @since 2.8.3
	 *
	 * @param array<string, int> $totals total_views, total_reactions and total_downloads.
	 */
	private function render_engagement_cards( array $totals ): void {
		?>
		<div class="mvs-admin-stats">
			<div class="mvs-stat-card mvs-stat-card--accent">
				<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( (int) $totals['total_views'] ) ); ?></span>
				<span class="mvs-stat-label"><?php esc_html_e( 'Total Views', 'wpmediaverse' ); ?></span>
			</div>
			<div class="mvs-stat-card mvs-stat-card--accent">
				<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( (int) $totals['total_reactions'] ) ); ?></span>
				<span class="mvs-stat-label"><?php esc_html_e( 'Reactions', 'wpmediaverse' ); ?></span>
			</div>
			<div class="mvs-stat-card mvs-stat-card--accent">
				<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( (int) $totals['total_downloads'] ) ); ?></span>
				<span class="mvs-stat-label"><?php esc_html_e( 'Downloads', 'wpmediaverse' ); ?></span>
			</div>
		</div>
		<p class="description">
			<?php
			$mvs_minutes = (int) ( AdminAggregatesService::ENGAGEMENT_TTL / MINUTE_IN_SECONDS );
			/* translators: %s: number of minutes. */
			echo esc_html( sprintf( _n( 'These figures are updated every %s minute.', 'These figures are updated every %s minutes.', $mvs_minutes, 'wpmediaverse' ), number_format_i18n( $mvs_minutes ) ) );
			?>
		</p>
		<?php
	}

	/**
	 * Render the overview stats tab content.
	 */
	private function render_overview_tab(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$range       = isset( $_GET['range'] ) ? sanitize_text_field( wp_unslash( $_GET['range'] ) ) : 'all';
		$range_start = $this->get_range_start( $range );

		// Library totals live on the Overview screen. This tab shows what the date
		// range changes (engagement, leaderboard) through the aggregates service,
		// which owns site-wide aggregates and keeps the index join out of admin.
		$mvs_aggregates = \WPMediaVerse\Core\Plugin::container()->get( 'admin_aggregates' );
		$mvs_since      = $range_start ? (string) $range_start : '';

		$totals    = $mvs_aggregates->engagement_totals( $mvs_since );
		$top_media = $mvs_aggregates->top_media_by_views( $mvs_since, 10 );

		// AI usage.
		$ai_stats = $this->ai->get_usage_stats();

		?>
		<!-- Date Range Selector -->
		<div class="mvs-stats-toolbar">
			<div class="mvs-date-range-selector">
				<?php
				$ranges         = array(
					'today' => __( 'Today', 'wpmediaverse' ),
					'week'  => __( 'This Week', 'wpmediaverse' ),
					'month' => __( 'This Month', 'wpmediaverse' ),
					'all'   => __( 'All Time', 'wpmediaverse' ),
				);
				$base_stats_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
				foreach ( $ranges as $key => $label ) :
					$url       = add_query_arg( 'range', $key, $base_stats_url );
					$is_active = ( $range === $key );
					?>
					<a href="<?php echo esc_url( $url ); ?>"
						class="mvs-range-btn <?php echo $is_active ? 'active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</div>
			<?php if ( ! empty( $top_media ) ) : ?>
				<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'mvs_export_csv', '1', $base_stats_url ), 'mvs_export_stats_csv' ) ); ?>"
					class="mvs-btn mvs-btn--sm">
					<i data-lucide="download" class="mvs-icon--sm"></i>
					<?php esc_html_e( 'Export CSV', 'wpmediaverse' ); ?>
				</a>
			<?php endif; ?>
		</div>

		<?php $this->render_engagement_cards( $totals ); ?>

		<?php // --- Two Column Layout --- ?>
		<div class="mvs-admin-columns mvs-admin-columns--2-1">

			<?php // Top Media Widget. ?>
			<div class="mvs-admin-widget">
				<div class="mvs-widget-header">
					<h2><?php esc_html_e( 'Top Media by Views', 'wpmediaverse' ); ?></h2>
				</div>
				<div class="mvs-widget-body mvs-widget-body--flush">
					<?php if ( ! empty( $top_media ) ) : ?>
						<table class="mvs-recent-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Title', 'wpmediaverse' ); ?></th>
									<th><?php esc_html_e( 'Views', 'wpmediaverse' ); ?></th>
									<th><?php esc_html_e( 'Reactions', 'wpmediaverse' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $top_media as $item ) : ?>
									<?php
									$item_link = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( (int) $item['media_id'] );
									?>
									<tr>
										<td>
											<?php if ( $item_link ) : ?>
												<a href="<?php echo esc_url( $item_link ); ?>" target="_blank">
													<?php echo esc_html( $item['post_title'] ); ?>
												</a>
											<?php else : ?>
												<?php echo esc_html( $item['post_title'] ); ?>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( number_format_i18n( (int) $item['views'] ) ); ?></td>
										<td><?php echo esc_html( number_format_i18n( (int) $item['reactions'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php else : ?>
						<?php
						$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_empty_state(
							array(
								'icon'    => 'bar-chart-3',
								'title'   => __( 'No Stats Yet', 'wpmediaverse' ),
								'message' => __( 'Views will appear once users start browsing media.', 'wpmediaverse' ),
							)
						);
						echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
						?>
					<?php endif; ?>
				</div>
			</div>

			<?php // AI Usage Widget. ?>
			<div class="mvs-admin-widget">
				<div class="mvs-widget-header">
					<h2><?php esc_html_e( 'AI Usage (This Month)', 'wpmediaverse' ); ?></h2>
				</div>
				<div class="mvs-widget-body">
					<ul class="mvs-status-list">
						<li>
							<span class="mvs-status-label"><?php esc_html_e( 'API Calls', 'wpmediaverse' ); ?></span>
							<span class="mvs-status-value"><?php echo esc_html( number_format_i18n( $ai_stats['calls'] ) ); ?></span>
						</li>
						<li>
							<span class="mvs-status-label"><?php esc_html_e( 'Successful', 'wpmediaverse' ); ?></span>
							<span class="mvs-status-value mvs-status-ok"><?php echo esc_html( number_format_i18n( $ai_stats['success'] ) ); ?></span>
						</li>
						<li>
							<span class="mvs-status-label"><?php esc_html_e( 'Failed', 'wpmediaverse' ); ?></span>
							<span class="mvs-status-value <?php echo esc_attr( $ai_stats['failed'] > 0 ? 'mvs-status-bad' : '' ); ?>">
								<?php echo esc_html( number_format_i18n( $ai_stats['failed'] ) ); ?>
							</span>
						</li>
						<li>
							<span class="mvs-status-label"><?php esc_html_e( 'Cost', 'wpmediaverse' ); ?></span>
							<span class="mvs-status-value">$<?php echo esc_html( number_format( $ai_stats['cost'], 2 ) ); ?></span>
						</li>
						<?php if ( $ai_stats['budget'] > 0 ) : ?>
							<li>
								<span class="mvs-status-label"><?php esc_html_e( 'Budget', 'wpmediaverse' ); ?></span>
								<span class="mvs-status-value">
									$<?php echo esc_html( number_format( $ai_stats['budget'], 2 ) ); ?>
									<?php
									$pct       = round( ( $ai_stats['cost'] / $ai_stats['budget'] ) * 100 );
									$pct_class = $pct > 80 ? 'mvs-status-bad' : ( $pct > 50 ? 'mvs-status-warn' : 'mvs-status-ok' );
									?>
									<span class="<?php echo esc_attr( $pct_class ); ?>">
										(<?php echo esc_html( $pct ); ?>%)
									</span>
								</span>
							</li>
						<?php endif; ?>
					</ul>
				</div>
				<div class="mvs-widget-footer">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=mvs-settings' ) . '#ai' ); ?>">
						<?php esc_html_e( 'AI Settings', 'wpmediaverse' ); ?> &rarr;
					</a>
				</div>
			</div>

		</div>
		<?php
	}
}
