<?php
/**
 * Admin media listing page.
 *
 * Custom admin page replacing the CPT edit.php listing.
 * Queries mvs_media_index directly - no wp_posts dependency.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin;

use WPMediaVerse\Core\MediaTypes;

defined( 'ABSPATH' ) || exit;

use WPMediaVerse\Core\Plugin;

/**
 * Renders the All Media admin page with filtering, search, and bulk actions.
 */
class MediaListPage {

	/**
	 * Render the media listing page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'upload_mvs_media' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpmediaverse' ) );
		}

		wp_enqueue_script(
			'mvs-admin-media-list',
			MVS_PLUGIN_URL . 'assets/js/admin/media-list.js',
			array( 'mvs-admin-confirm', 'mvs-toast' ),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/admin/media-list.js' ),
			array( 'in_footer' => true )
		);
		wp_localize_script(
			'mvs-admin-media-list',
			'mvsMediaList',
			array(
				'i18n' => array(
					'noMedia'       => __( 'No media selected.', 'wpmediaverse' ),
					'confirmDelete' => __( 'Permanently delete the selected media? This cannot be undone.', 'wpmediaverse' ),
				),
			)
		);

		// Row/bulk actions (and their redirects) run on the page's `load-` hook
		// in Plugin::register_admin_menu(), before any output. render() only
		// displays here.

		// Detail mini-page - read-only view + per-image actions.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'details' === $view ) {
			self::render_detail();
			return;
		}

		// AI Review mini-page - view/edit/accept/reject/re-run AI results.
		if ( 'ai-review' === $view ) {
			self::render_ai_review();
			return;
		}

		// Bulk-action success notice (shown after the redirect from
		// handle_bulk_action_apply()).
		if ( isset( $_GET['mvs_bulk_done'], $_GET['mvs_bulk_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$done   = absint( $_GET['mvs_bulk_done'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = sanitize_text_field( wp_unslash( $_GET['mvs_bulk_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$labels = array(
				'bulk_trash'   => /* translators: %d: count */ _n( '%d item moved to Trash.', '%d items moved to Trash.', $done, 'wpmediaverse' ),
				'bulk_restore' => /* translators: %d: count */ _n( '%d item restored.', '%d items restored.', $done, 'wpmediaverse' ),
				'bulk_delete'  => /* translators: %d: count */ _n( '%d item permanently deleted.', '%d items permanently deleted.', $done, 'wpmediaverse' ),
			);
			if ( isset( $labels[ $action ] ) && $done > 0 ) {
				printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( $labels[ $action ], $done ) ) );
			}
		}

		Notices::print_flash( 'mvs_repair_thumb_notice' );

		Notices::print_flash( 'mvs_optimize_notice' );

		// Filters.
		$search         = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type_filter    = isset( $_GET['media_type'] ) ? sanitize_text_field( wp_unslash( $_GET['media_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$status_filter  = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$privacy_filter = isset( $_GET['privacy'] ) ? sanitize_text_field( wp_unslash( $_GET['privacy'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		// Pagination.
		$per_page = 20;
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$offset   = ( $paged - 1 ) * $per_page;

		// The whole query - filters, page, total and the tab counts - lives in the
		// repository (Rule 7). It is its own method rather than `query()` because
		// this screen needs an exact `privacy` value and a "everything but trash"
		// default, neither of which a member-facing listing expresses. See
		// MediaRepository::admin_media_list().
		$listing = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->admin_media_list(
			array(
				'search'    => $search,
				'type'      => $type_filter,
				'status'    => $status_filter,
				'privacy'   => $privacy_filter,
				// A site moderator lists what is open to members or needs a decision; an admin lists everything.
				'open_only' => ! \WPMediaVerse\Services\PrivacyService::staff_sees( get_current_user_id() ),
				'per_page'  => $per_page,
				'offset'    => $offset,
			)
		);

		$items         = $listing['items'];
		$total         = $listing['total'];
		$status_counts = $listing['status_counts'];
		$total_pages   = (int) ceil( $total / $per_page );

		// Prefetch index + meta for every row on the page in 2 queries total,
		// instead of the mvs_media_meta queries each render_row() cell
		// (AI badge, thumbnail, permalink) fires per row.
		if ( ! empty( $items ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( wp_list_pluck( $items, 'media_id' ) );
		}

		$base_url    = admin_url( 'admin.php?page=mvs-media' );
		$mvs_columns = self::extra_columns();
		$mvs_out     = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
			array(
				'title'       => __( 'All Media', 'wpmediaverse' ),
				'icon'        => 'images',
				'description' => __( 'Manage all uploaded media across your community.', 'wpmediaverse' ),
			)
		);
		?>
		<div class="wrap wpmediaverse-admin">
			<?php echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper. ?>

			<?php self::render_status_tabs( $status_counts, $status_filter, $base_url ); ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="mvs-media" />
				<?php if ( $status_filter ) : ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( $status_filter ); ?>" />
				<?php endif; ?>

				<div class="mvs-admin-widget">
					<div class="mvs-widget-header mvs-widget-header--toolbar">
						<div class="alignleft actions bulkactions">
							<label for="mvs-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Select bulk action', 'wpmediaverse' ); ?></label>
							<select name="bulk_action" id="mvs-bulk-action">
								<option value=""><?php esc_html_e( 'Bulk actions', 'wpmediaverse' ); ?></option>
								<?php foreach ( self::bulk_actions( 'trash' === $status_filter ) as $mvs_value => $mvs_label ) : ?>
									<option value="<?php echo esc_attr( (string) $mvs_value ); ?>"><?php echo esc_html( (string) $mvs_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php submit_button( __( 'Apply', 'wpmediaverse' ), 'action', 'do_bulk', false, array( 'id' => 'mvs-do-bulk' ) ); ?>
							<?php wp_nonce_field( 'mvs_bulk_media', 'mvs_bulk_nonce' ); ?>
						</div>
						<div class="alignleft actions">
							<?php self::render_filter_selects( $type_filter, $privacy_filter ); ?>
							<?php submit_button( __( 'Filter', 'wpmediaverse' ), '', 'filter_action', false ); ?>
						</div>

						<p class="search-box">
							<input type="search" name="s" aria-label="<?php esc_attr_e( 'Search media', 'wpmediaverse' ); ?>" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search media...', 'wpmediaverse' ); ?>" />
							<?php submit_button( __( 'Search', 'wpmediaverse' ), '', '', false ); ?>
						</p>

						<?php self::render_pagination( $total, $total_pages, $paged ); ?>
					</div>

					<div class="mvs-widget-body mvs-widget-body--flush">
						<table class="wp-list-table widefat fixed striped table-view-list">
							<thead>
								<tr>
									<td class="manage-column column-cb check-column"><input type="checkbox" class="mvs-cb-select-all" aria-label="<?php esc_attr_e( 'Select all media', 'wpmediaverse' ); ?>" /></td>
									<th class="manage-column mvs-col-thumb"><?php esc_html_e( 'Thumb', 'wpmediaverse' ); ?></th>
									<th class="manage-column column-primary"><?php esc_html_e( 'Title', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Author', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Type', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Privacy', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Status', 'wpmediaverse' ); ?></th>
									<?php if ( self::show_ai_column() ) : ?>
									<th class="manage-column mvs-col-ai"><?php esc_html_e( 'AI', 'wpmediaverse' ); ?></th>
									<?php endif; ?>
									<?php self::render_extra_headers( $mvs_columns ); ?>
									<th class="manage-column"><?php esc_html_e( 'Date', 'wpmediaverse' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $items ) ) : ?>
									<?php
									$has_active_filters = ! empty( $search ) || ! empty( $type_filter ) || ! empty( $privacy_filter );
									$base_url           = admin_url( 'admin.php?page=mvs-media' );
									?>
									<tr class="no-items">
										<td class="colspanchange" colspan="<?php echo esc_attr( (string) ( ( self::show_ai_column() ? 9 : 8 ) + count( $mvs_columns ) ) ); ?>">
											<?php
											$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_empty_state(
												$has_active_filters
													? array(
														'icon'    => 'images',
														'title'   => __( 'No media matches your filters', 'wpmediaverse' ),
														'message' => __( 'Try a different search term or a different type / privacy filter.', 'wpmediaverse' ),
														'actions' => sprintf(
															'<a class="button" href="%1$s">%2$s</a>',
															esc_url( $base_url ),
															esc_html__( 'Clear filters', 'wpmediaverse' )
														),
													)
													: array(
														'icon'    => 'images',
														'title'   => __( 'No media yet', 'wpmediaverse' ),
														'message' => __( 'Once users upload media it will appear here.', 'wpmediaverse' ),
													)
											);
											echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes; 'actions' is built escaped here.
											?>
										</td>
									</tr>
								<?php else : ?>
									<?php foreach ( $items as $item ) : ?>
										<?php self::render_row( $item, $mvs_columns ); ?>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
							<tfoot>
								<tr>
									<td class="manage-column column-cb check-column"><input type="checkbox" class="mvs-cb-select-all" aria-label="<?php esc_attr_e( 'Select all media', 'wpmediaverse' ); ?>" /></td>
									<th class="manage-column mvs-col-thumb"><?php esc_html_e( 'Thumb', 'wpmediaverse' ); ?></th>
									<th class="manage-column column-primary"><?php esc_html_e( 'Title', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Author', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Type', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Privacy', 'wpmediaverse' ); ?></th>
									<th class="manage-column"><?php esc_html_e( 'Status', 'wpmediaverse' ); ?></th>
									<?php if ( self::show_ai_column() ) : ?>
									<th class="manage-column mvs-col-ai"><?php esc_html_e( 'AI', 'wpmediaverse' ); ?></th>
									<?php endif; ?>
									<?php self::render_extra_headers( $mvs_columns ); ?>
									<th class="manage-column"><?php esc_html_e( 'Date', 'wpmediaverse' ); ?></th>
								</tr>
							</tfoot>
						</table>
					</div>

					<div class="mvs-widget-footer">
						<?php self::render_pagination( $total, $total_pages, $paged, 'bottom' ); ?>
					</div>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * The type and privacy filters above the list.
	 *
	 * @since 2.8.3
	 *
	 * @param string $type_filter    Type being filtered on, or ''.
	 * @param string $privacy_filter Privacy level being filtered on, or ''.
	 */
	private static function render_filter_selects( string $type_filter, string $privacy_filter ): void {
		?>
		<select name="media_type" aria-label="<?php esc_attr_e( 'Filter by type', 'wpmediaverse' ); ?>">
			<option value=""><?php esc_html_e( 'All Types', 'wpmediaverse' ); ?></option>
			<?php
			// Documents are NOT offered here. They have their own menu
			// (page=mvs-documents), their own categorisation, and their own
			// listing that renders them as rows with a type chip - a media
			// grid draws pictures and a PDF has none. Owner, 2026-09-13:
			// "Documents categorization is different as we already have
			// different menu for it, do not mix files with media." Same
			// call as Activator's "documents get their OWN listing page,
			// not a corner of Explore" (2026-08-09).
			//
			// The one exception is an owner who ALREADY has the filter
			// applied: leaving it out of the list then would blank their
			// current view with no way back to it.
			$mvs_types = array( 'image', 'video', 'audio' );
			if ( 'document' === $type_filter ) {
				$mvs_types[] = 'document';
			}
			?>
			<?php foreach ( $mvs_types as $t ) : ?>
				<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $type_filter, $t ); ?>><?php echo esc_html( self::type_label( $t ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<select name="privacy" aria-label="<?php esc_attr_e( 'Filter by privacy', 'wpmediaverse' ); ?>">
			<option value=""><?php esc_html_e( 'All Privacy', 'wpmediaverse' ); ?></option>
			<?php
			// Only levels this site's media actually uses (plus the active filter).
			$mvs_privacy_in_use = \WPMediaVerse\Core\Plugin::container()->get( 'admin_aggregates' )->privacy_levels_in_use();
			if ( '' !== $privacy_filter ) {
				$mvs_privacy_in_use[] = $privacy_filter;
			}
			foreach ( array_unique( $mvs_privacy_in_use ) as $p ) :
				?>
				<option value="<?php echo esc_attr( $p ); ?>" <?php selected( $privacy_filter, $p ); ?>><?php echo esc_html( \WPMediaVerse\Core\TemplateHelpers::privacy_label( $p ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Render status filter tabs.
	 *
	 * @param object[] $status_counts Status counts keyed by status.
	 * @param string   $current       Current status filter.
	 * @param string   $base_url      Base page URL.
	 */
	private static function render_status_tabs( $status_counts, string $current, string $base_url ): void {
		$all_count = 0;
		foreach ( $status_counts as $mvs_status => $mvs_count ) {
			if ( 'trash' !== $mvs_status && 'story' !== $mvs_status ) {
				$all_count += (int) $mvs_count;
			}
		}

		$statuses = array(
			''        => array( __( 'All', 'wpmediaverse' ), $all_count, 'mvs-stat-card--accent' ),
			'publish' => array( self::status_label( 'publish' ), (int) ( $status_counts['publish'] ?? 0 ), 'mvs-stat-card--success' ),
			'pending' => array( self::status_label( 'pending' ), (int) ( $status_counts['pending'] ?? 0 ), 'mvs-stat-card--warning' ),
			'draft'   => array( self::status_label( 'draft' ), (int) ( $status_counts['draft'] ?? 0 ), '' ),
			'story'   => array( self::status_label( 'story' ), (int) ( $status_counts['story'] ?? 0 ), '' ),
			'trash'   => array( self::status_label( 'trash' ), (int) ( $status_counts['trash'] ?? 0 ), 'mvs-stat-card--danger' ),
		);
		?>
		<div class="mvs-admin-stats">
			<?php foreach ( $statuses as $key => $info ) : ?>
				<?php
				if ( 0 === $info[1] && '' !== $key ) {
					continue;
				}
				$url     = $key ? add_query_arg( 'status', $key, $base_url ) : $base_url;
				$variant = ( $current === $key ) ? $info[2] : '';
				$classes = 'mvs-stat-card' . ( $variant ? ' ' . $variant : '' );
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( $classes ); ?>">
					<span class="mvs-stat-number"><?php echo esc_html( number_format_i18n( $info[1] ) ); ?></span>
					<span class="mvs-stat-label"><?php echo esc_html( $info[0] ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>
		<?php if ( 'draft' === $current ) : ?>
			<p class="description"><?php esc_html_e( 'Drafts are not shown on the site. They are uploads held for moderation (approve them in the Moderation queue), or files a member added to an activity post they never sent. You can trash drafts you do not need.', 'wpmediaverse' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Extra columns for the All Media list, added by mvs_media_list_columns.
	 *
	 * @since 2.8.0
	 *
	 * @return array<string, string> Column key => label.
	 */
	private static function extra_columns(): array {
		/**
		 * Filters the extra columns on the All Media list.
		 *
		 * Add `key => label`; each cell is printed by mvs_media_list_custom_column.
		 * Shown before the Date column.
		 *
		 * @since 2.8.0
		 *
		 * @param array<string, string> $columns Column key => label. Empty by default.
		 */
		$columns = (array) apply_filters( 'mvs_media_list_columns', array() );

		$clean = array();
		foreach ( $columns as $key => $label ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key ) {
				$clean[ $key ] = (string) $label;
			}
		}

		return $clean;
	}

	/**
	 * Header cells of the extra columns, for the table head and foot.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string, string> $columns Extra columns (extra_columns()).
	 */
	private static function render_extra_headers( array $columns ): void {
		foreach ( $columns as $key => $label ) {
			printf( '<th class="manage-column column-%1$s">%2$s</th>', esc_attr( $key ), esc_html( $label ) );
		}
	}

	/**
	 * One row's cells of the extra columns.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string, string> $columns  Extra columns (extra_columns()).
	 * @param int                   $media_id Media ID.
	 */
	private static function render_extra_cells( array $columns, int $media_id ): void {
		foreach ( array_keys( $columns ) as $key ) {
			printf( '<td class="column-%s">', esc_attr( $key ) );
			/**
			 * Prints one cell of a column added by mvs_media_list_columns.
			 *
			 * @since 2.8.0
			 *
			 * @param string $column   Column key.
			 * @param int    $media_id Media ID.
			 */
			do_action( 'mvs_media_list_custom_column', $key, $media_id );
			echo '</td>';
		}
	}

	/**
	 * Row actions added by mvs_media_row_actions.
	 *
	 * @since 2.8.0
	 *
	 * @param int  $media_id Media ID.
	 * @param bool $trashed  Whether it is in the trash.
	 */
	private static function render_extra_row_actions( int $media_id, bool $trashed ): void {
		/**
		 * Filters extra row actions on the All Media list.
		 *
		 * Same shape as mvs_document_row_actions. Start each action with ` | `
		 * so it is separated from the one before.
		 *
		 * @since 2.8.0
		 *
		 * @param string $html     Markup, already escaped.
		 * @param int    $media_id Media ID.
		 * @param bool   $trashed  Whether it is in the trash.
		 */
		echo apply_filters( 'mvs_media_row_actions', '', $media_id, $trashed ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered markup, escaped by whoever adds it.
	}

	/**
	 * The bulk actions the toolbar offers.
	 *
	 * @since 2.8.0
	 *
	 * @param bool $trash Whether the Trash view is shown.
	 * @return array<string, string> Bulk action value => label.
	 */
	private static function bulk_actions( bool $trash ): array {
		$actions = $trash
			? array(
				'bulk_restore' => __( 'Restore', 'wpmediaverse' ),
				'bulk_delete'  => __( 'Delete permanently', 'wpmediaverse' ),
			)
			: array( 'bulk_trash' => __( 'Move to Trash', 'wpmediaverse' ) );

		/**
		 * Filters the bulk actions offered on the All Media list.
		 *
		 * Add `value => label`; the chosen action reaches mvs_media_bulk_action
		 * with the selected ids, after the list's own nonce and capability checks.
		 *
		 * @since 2.8.0
		 *
		 * @param array<string, string> $actions Bulk action value => label.
		 * @param bool                  $trash   Whether the Trash view is shown.
		 */
		return (array) apply_filters( 'mvs_media_bulk_actions', $actions, $trash );
	}

	/**
	 * Render a single media row.
	 *
	 * @param array                 $item    Media index row.
	 * @param array<string, string> $columns Extra columns (extra_columns()).
	 */
	private static function render_row( array $item, array $columns = array() ): void {
		$media_id = (int) $item['media_id'];
		$title    = $item['title'] ?: __( '(no title)', 'wpmediaverse' );
		$type     = $item['media_type'] ?: 'image';
		$privacy  = $item['privacy'] ?: 'public';
		$status   = $item['status'] ?: 'publish';
		$file_url = $item['file_url'] ?? '';
		$author   = get_userdata( (int) $item['post_author'] );

		$view_url = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $media_id );
		?>
		<tr>
			<th scope="row" class="check-column"><input type="checkbox" name="media_ids[]" value="<?php echo esc_attr( $media_id ); ?>" /></th>
			<td class="mvs-col-thumb">
				<?php
				$ml_su     = Plugin::container()->get( 'signed_urls' );
				$thumb_url = $ml_su
					? $ml_su->generate_thumbnail( $media_id, get_current_user_id(), 'thumbnail', 0, true )
					: \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_thumb_url( $media_id, 'thumbnail' );
				?>
				<?php if ( $thumb_url ) : ?>
					<img src="<?php echo esc_url( $thumb_url ); ?>" alt="<?php echo esc_attr( $title ); ?>" class="mvs-thumb" loading="lazy" />
				<?php else : ?>
					<?php
					$icons = array(
						'video'    => 'video',
						'audio'    => 'music',
						'document' => 'file-text',
						'image'    => 'image',
					);
					$icon  = $icons[ $type ] ?? 'file';
					?>
					<span class="mvs-thumb-placeholder"><i data-lucide="<?php echo esc_attr( $icon ); ?>"></i></span>
				<?php endif; ?>
			</td>
			<?php
			// No link to a document Free cannot render - the permalink returns a
			// branded 404 by design. Computed before the title, because the BOLD
			// TITLE is the primary click target in every WP list table; guarding
			// only the row-actions "View" span removed the link almost nobody
			// clicks and kept the one everybody does.
			$mvs_is_doc      = in_array( (string) $type, array( 'document', 'legacy_document' ), true );
			$mvs_can_view_it = ! $mvs_is_doc || \WPMediaVerse\Core\Plugin::documents_enabled();
			?>
			<td class="column-primary">
				<?php if ( $mvs_can_view_it ) : ?>
				<strong><a href="<?php echo esc_url( $view_url ); ?>" target="_blank"><?php echo esc_html( $title ); ?></a></strong>
				<?php else : ?>
				<strong><?php echo esc_html( $title ); ?></strong>
				<?php endif; ?>
				<div class="row-actions">
					<?php if ( $mvs_can_view_it ) : ?>
					<span class="view"><a href="<?php echo esc_url( $view_url ); ?>" target="_blank"><?php esc_html_e( 'View', 'wpmediaverse' ); ?></a></span> |
					<?php endif; ?>
					<?php
					$details_url = add_query_arg(
						array(
							'page'     => 'mvs-media',
							'view'     => 'details',
							'media_id' => $media_id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<span class="details"><a href="<?php echo esc_url( $details_url ); ?>"><?php esc_html_e( 'Details', 'wpmediaverse' ); ?></a></span>
					<?php
					// Same rule as the AI column: without a provider there is nothing to review or re-run.
					if ( self::show_ai_column() ) :
						$ai_review_url = add_query_arg(
							array(
								'page'     => 'mvs-media',
								'view'     => 'ai-review',
								'media_id' => $media_id,
							),
							admin_url( 'admin.php' )
						);
						?>
					| <span class="ai-review"><a href="<?php echo esc_url( $ai_review_url ); ?>"><?php esc_html_e( 'AI Review', 'wpmediaverse' ); ?></a></span>
					<?php endif; ?>
					<?php if ( 'trash' !== $status ) : ?>
						| <span class="trash"><a href="
						<?php
						echo esc_url(
							wp_nonce_url(
								add_query_arg(
									array(
										'action'   => 'trash',
										'media_id' => $media_id,
									),
									admin_url( 'admin.php?page=mvs-media' )
								),
								'mvs_trash_media_' . $media_id
							)
						);
						?>
														" class="submitdelete"><?php esc_html_e( 'Trash', 'wpmediaverse' ); ?></a></span>
					<?php else : ?>
						| <span class="untrash"><a href="
						<?php
						echo esc_url(
							wp_nonce_url(
								add_query_arg(
									array(
										'action'   => 'restore',
										'media_id' => $media_id,
									),
									admin_url( 'admin.php?page=mvs-media' )
								),
								'mvs_restore_media_' . $media_id
							)
						);
						?>
															"><?php esc_html_e( 'Restore', 'wpmediaverse' ); ?></a></span>
						| <span class="delete"><a href="
						<?php
						echo esc_url(
							wp_nonce_url(
								add_query_arg(
									array(
										'action'   => 'delete',
										'media_id' => $media_id,
									),
									admin_url( 'admin.php?page=mvs-media' )
								),
								'mvs_delete_media_' . $media_id
							)
						);
						?>
														" class="submitdelete" data-mvs-confirm="<?php esc_attr_e( 'Are you sure you want to permanently delete this media? This cannot be undone.', 'wpmediaverse' ); ?>"><?php esc_html_e( 'Delete Permanently', 'wpmediaverse' ); ?></a></span>
					<?php endif; ?>
					<?php self::render_extra_row_actions( $media_id, 'trash' === $status ); ?>
				</div>
			</td>
			<td><?php echo $author ? esc_html( $author->display_name ) : '—'; ?></td>
			<td><span class="mvs-media-badge mvs-media-badge--<?php echo esc_attr( $type ); ?>"><?php echo esc_html( self::type_label( $type ) ); ?></span></td>
			<?php $mvs_visibility = \WPMediaVerse\Core\TemplateHelpers::admin_visibility( $privacy, $status ); ?>
			<td><span class="mvs-media-badge mvs-media-badge--<?php echo esc_attr( $mvs_visibility['modifier'] ); ?>" title="<?php echo esc_attr( $mvs_visibility['label'] ); ?>"><?php echo esc_html( $mvs_visibility['short'] ); ?></span></td>
			<td><span class="mvs-media-badge mvs-media-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( self::status_label( $status ) ); ?></span></td>
			<?php if ( self::show_ai_column() ) : ?>
			<td class="mvs-col-ai"><?php self::render_ai_cell( $media_id ); ?></td>
			<?php endif; ?>
			<?php self::render_extra_cells( $columns, $media_id ); ?>
			<td><?php echo esc_html( \WPMediaVerse\Core\TemplateHelpers::date_label( $item['created_at'] ) ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Map a raw ai_status meta value to a human label + badge class.
	 *
	 * Shared by the AI column cell and the AI Review mini-page so the two
	 * surfaces never drift. Unknown / empty status renders as a neutral dash.
	 *
	 * @param string $ai_status Raw ai_status meta value.
	 * @return array{label: string, class: string}
	 */
	private static function ai_status_badge( string $ai_status ): array {
		switch ( $ai_status ) {
			case 'processing':
				return array(
					'label' => __( 'Processing', 'wpmediaverse' ),
					'class' => 'mvs-media-badge--warning',
				);
			case 'complete':
				return array(
					'label' => __( 'Complete', 'wpmediaverse' ),
					'class' => 'mvs-media-badge--success',
				);
			case 'accepted':
				return array(
					'label' => __( 'Accepted', 'wpmediaverse' ),
					'class' => 'mvs-media-badge--success',
				);
			case 'rejected':
				return array(
					'label' => __( 'Rejected', 'wpmediaverse' ),
					'class' => 'mvs-media-badge--neutral',
				);
			case 'failed':
				return array(
					'label' => __( 'Failed', 'wpmediaverse' ),
					'class' => 'mvs-media-badge--danger',
				);
			case 'pending':
				return array(
					'label' => __( 'Pending', 'wpmediaverse' ),
					'class' => 'mvs-media-badge--draft',
				);
			default:
				return array(
					'label' => '—',
					'class' => 'mvs-media-badge--neutral',
				);
		}
	}

	/**
	 * Decode the stored ai_tags meta into a flat string array.
	 *
	 * The ai_tags value is written by AIService::auto_tag() as a JSON-encoded
	 * array, but may also be a legacy plain string. Returns an empty array
	 * when absent.
	 *
	 * @param mixed $raw Raw ai_tags meta value.
	 * @return string[]
	 */
	private static function decode_ai_tags( $raw ): array {
		if ( is_array( $raw ) ) {
			return array_values( array_filter( array_map( 'strval', $raw ) ) );
		}
		$raw = (string) $raw;
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			return array_values( array_filter( array_map( 'strval', $decoded ) ) );
		}
		// Legacy / comma-separated fallback.
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );
	}

	/**
	 * The AI column shows only when an AI provider is set: otherwise every row reads a grey dash.
	 *
	 * @return bool
	 */
	private static function show_ai_column(): bool {
		static $show = null;

		if ( null === $show ) {
			$container = \WPMediaVerse\Core\Plugin::container();
			$show      = $container->has( 'ai' ) && (bool) $container->get( 'ai' )->get_active_provider();
		}

		return $show;
	}

	/**
	 * Render the AI column cell for one media row.
	 *
	 * Shows the ai_status badge and, when a description exists, a truncated
	 * preview so an admin can scan results without opening each item.
	 *
	 * @param int $media_id Media ID.
	 */
	private static function render_ai_cell( int $media_id ): void {
		$repo        = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$ai_status   = (string) $repo->get_raw( $media_id, 'ai_status' );
		$description = (string) $repo->get_raw( $media_id, 'ai_description' );
		$badge       = self::ai_status_badge( $ai_status );

		printf(
			'<span class="mvs-media-badge %s">%s</span>',
			esc_attr( $badge['class'] ),
			esc_html( $badge['label'] )
		);

		if ( '' !== $description ) {
			$preview = wp_trim_words( $description, 12, '…' );
			printf(
				'<span class="mvs-ai-preview" title="%s"><br />%s</span>',
				esc_attr( $description ),
				esc_html( $preview )
			);
		}
	}

	/**
	 * The screen for a media id that is missing or no longer exists.
	 *
	 * Rendered in place: the page has already started printing when a view
	 * runs, so a redirect from here fails and leaves a blank screen.
	 */
	private static function render_media_not_found(): void {
		$helpers = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' );
		echo '<div class="wrap wpmediaverse-admin">';
		$mvs_out = $helpers->render_admin_page_header(
			array(
				'title'       => __( 'Media not found', 'wpmediaverse' ),
				'icon'        => 'image-off',
				'description' => __( 'The media item this link points to is not in the library.', 'wpmediaverse' ),
			)
		);
		echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both helpers escape.
		$mvs_out = $helpers->render_admin_empty_state(
			array(
				'icon'    => 'image-off',
				'title'   => __( 'This media item does not exist', 'wpmediaverse' ),
				'message' => __( 'It may have been deleted, or the link is missing its id.', 'wpmediaverse' ),
				'actions' => '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=mvs-media' ) ) . '">' . esc_html__( 'Back to all media', 'wpmediaverse' ) . '</a>',
			)
		);
		echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both helpers escape.
		echo '</div>';
	}

	/**
	 * Render the AI Review mini-page for a single media item.
	 *
	 * Reachable via ?page=mvs-media&view=ai-review&media_id=X. Prepares and
	 * escapes all data, then hands off to templates/admin/ai-review.php for
	 * the markup (Coding Rule #4: Admin HTML lives in template files).
	 *
	 * Write actions (Accept / Reject / Re-run) are submitted from the template
	 * and processed in handle_bulk_actions(); each carries its own nonce and is
	 * gated by an inline capability check there.
	 */
	private static function render_ai_review(): void {
		$media_id = isset( $_GET['media_id'] ) ? (int) $_GET['media_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $media_id <= 0 ) {
			self::render_media_not_found();
			return;
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		if ( ! $repo || ! $repo->exists( $media_id ) || ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $media_id, get_current_user_id() ) ) {
			self::render_media_not_found();
			return;
		}

		$ai_status   = (string) $repo->get_raw( $media_id, 'ai_status' );
		$description = (string) $repo->get_raw( $media_id, 'ai_description' );
		$confidence  = (float) $repo->get_raw( $media_id, 'ai_confidence' );
		$tags        = self::decode_ai_tags( $repo->get_raw( $media_id, 'ai_tags' ) );
		$badge       = self::ai_status_badge( $ai_status );
		$reviewed    = in_array( $ai_status, array( 'accepted', 'rejected' ), true );

		$su        = \WPMediaVerse\Core\Plugin::container()->get( 'signed_urls' );
		$thumb_url = $su ? (string) $su->generate_thumbnail( $media_id, get_current_user_id(), 'thumbnail', 0, true ) : '';

		// Template variables (consumed by templates/admin/ai-review.php).
		$title        = (string) $repo->get( $media_id, 'title' );
		$tags_text    = implode( ', ', $tags );
		$status_label = $badge['label'];
		$status_class = $badge['class'];
		$list_url     = admin_url( 'admin.php?page=mvs-media' );

		$accept_url   = add_query_arg(
			array(
				'page'     => 'mvs-media',
				'view'     => 'ai-review',
				'action'   => 'ai_accept',
				'media_id' => $media_id,
			),
			admin_url( 'admin.php' )
		);
		$reject_url   = wp_nonce_url(
			add_query_arg(
				array(
					'page'     => 'mvs-media',
					'view'     => 'ai-review',
					'action'   => 'ai_reject',
					'media_id' => $media_id,
				),
				admin_url( 'admin.php' )
			),
			'mvs_ai_reject_' . $media_id
		);
		$rerun_url    = wp_nonce_url(
			add_query_arg(
				array(
					'page'     => 'mvs-media',
					'view'     => 'ai-review',
					'action'   => 'ai_rerun',
					'media_id' => $media_id,
				),
				admin_url( 'admin.php' )
			),
			'mvs_ai_rerun_' . $media_id
		);
		$accept_nonce = wp_nonce_field( 'mvs_ai_accept_' . $media_id, '_wpnonce', true, false );

		require MVS_PLUGIN_DIR . 'templates/admin/ai-review.php';
	}

	/**
	 * Render pagination controls.
	 *
	 * @param int $total       Total items.
	 * @param int $total_pages Total pages.
	 * @param int $paged       Current page.
	 */
	private static function render_pagination( int $total, int $total_pages, int $paged, string $which = 'top' ): void {
		if ( $total_pages <= 1 ) {
			// Wrapped in .tablenav: core's list-tables.css scopes every
			// .tablenav-pages rule to that ancestor, so without it this screen
			// rendered raw unstyled links.
			echo '<div class="tablenav ' . esc_attr( $which ) . '"><div class="tablenav-pages one-page"><span class="displaying-num">' . esc_html(
				sprintf(
				/* translators: %s: number of items, formatted for the current locale. */
					_n( '%s item', '%s items', $total, 'wpmediaverse' ),
					number_format_i18n( $total )
				)
			) . '</span></div></div>';
			return;
		}

		echo '<div class="tablenav ' . esc_attr( $which ) . '">' . \WPMediaVerse\Core\TemplateHelpers::render_admin_pager( $total, $total_pages, $paged ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_admin_pager().
	}

	/**
	 * Handle single-item and bulk actions.
	 *
	 * Capability gate: the menu page is registered with `manage_options`
	 * in {@see Plugin::register_admin_menu()}, so WordPress already blocks
	 * lower-privilege users from reaching this handler. We re-check here
	 * for defense-in-depth - a bug in page registration, role plugin, or
	 * future menu-cap change cannot expose destructive actions. Plugin
	 * Check requires this inline pairing alongside `check_admin_referer()`.
	 *
	 * Hooked on the page's `load-` action (see Plugin::register_admin_menu())
	 * so redirects fire before any output. Public for that callback.
	 */
	public static function handle_bulk_actions(): void {
		global $wpdb;

		// Entry gate: media moderators (moderate_mvs_media) reach this handler
		// for the AI-review actions; full admins (manage_options) reach every
		// action. Each case below ALSO re-checks the capability it requires
		// inline next to its nonce - the destructive non-AI actions still hard
		// require manage_options there, so relaxing this entry gate does not
		// widen access to trash/delete/optimize.
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'moderate_mvs_media' ) ) {
			return;
		}

		// Bulk path - new in 1.2.0. Toolbar dropdown + checkboxes; the
		// "Apply" submit button is named "do_bulk" so we know it was a
		// bulk submission (vs a Filter submit which has its own button).
		if ( isset( $_GET['do_bulk'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::handle_bulk_action_apply();
			return;
		}

		// Single-item legacy path - row-action links pass action+media_id
		// via GET with their own per-row nonce.
		$action   = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$media_id = isset( $_GET['media_id'] ) ? (int) $_GET['media_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification

		if ( ! $action || ! $media_id ) {
			return;
		}

		// Status writes go through the repository (Rule 7), which also invalidates
		// the row's request cache - a raw UPDATE did not, so a trash and a re-read
		// in the same request could disagree.
		$mvs_repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Cap + nonce pair per case. The function entry already gates on
		// manage_options, but the inline pair documents authorization at
		// each action and satisfies static analyzers that match per-block.
		switch ( $action ) {
			case 'trash':
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				check_admin_referer( 'mvs_trash_media_' . $media_id );
				// trash()/restore(), not set(): they are the funnel that fires
				// mvs_media_trashed / mvs_media_restored. Writing the column
				// directly here is why an admin trashing media left every
				// integration's mirror in place.
				$mvs_repo->trash( $media_id );
				break;

			case 'restore':
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				check_admin_referer( 'mvs_restore_media_' . $media_id );
				$mvs_repo->restore( $media_id );
				break;

			case 'delete':
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				check_admin_referer( 'mvs_delete_media_' . $media_id );
				self::permanently_delete_media( $media_id );
				break;

			case 'repair_thumb':
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				check_admin_referer( 'mvs_repair_thumb_' . $media_id );
				$repair_result = self::repair_media_thumb( $media_id );
				Notices::flash(
					'mvs_repair_thumb_notice',
					array(
						'type'     => $repair_result['ok'] ? 'success' : 'warning',
						'message'  => $repair_result['message'],
						'media_id' => $media_id,
					),
					60
				);
				break;

			case 'optimize':
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				check_admin_referer( 'mvs_optimize_media_' . $media_id );
				$opt_service = \WPMediaVerse\Core\Plugin::container()->get( 'image_optimization' );
				$opt_result  = $opt_service->optimize_media(
					$media_id,
					array(
						'force'            => true,
						'include_variants' => true,
					)
				);
				if ( ! empty( $opt_result['errors'] ) ) {
					$notice = array(
						'type'    => 'warning',
						'message' => sprintf(
							/* translators: 1: media id, 2: error code list */
							__( 'Could not optimize media #%1$d: %2$s', 'wpmediaverse' ),
							$media_id,
							implode( ', ', $opt_result['errors'] )
						),
					);
				} else {
					$notice = array(
						'type'    => 'success',
						'message' => sprintf(
							/* translators: 1: media id, 2: bytes before formatted, 3: bytes after formatted, 4: savings percentage */
							__( 'Optimized media #%1$d: %2$s to %3$s (saved %4$s%%).', 'wpmediaverse' ),
							$media_id,
							size_format( (int) $opt_result['bytes_before'] ),
							size_format( (int) $opt_result['bytes_after'] ),
							(string) $opt_result['saved_pct']
						),
					);
				}
				$notice['media_id'] = $media_id;
				Notices::flash( 'mvs_optimize_notice', $notice, 60 );
				break;

			case 'ai_accept':
				if ( ! \WPMediaVerse\Services\PrivacyService::staff_sees( get_current_user_id(), $media_id ) ) {
					return;
				}
				check_admin_referer( 'mvs_ai_accept_' . $media_id );
				self::handle_ai_accept( $media_id );
				break;

			case 'ai_reject':
				if ( ! \WPMediaVerse\Services\PrivacyService::staff_sees( get_current_user_id(), $media_id ) ) {
					return;
				}
				check_admin_referer( 'mvs_ai_reject_' . $media_id );
				self::handle_ai_reject( $media_id );
				break;

			case 'ai_rerun':
				if ( ! \WPMediaVerse\Services\PrivacyService::staff_sees( get_current_user_id(), $media_id ) ) {
					return;
				}
				check_admin_referer( 'mvs_ai_rerun_' . $media_id );
				self::handle_ai_rerun( $media_id );
				break;
		}

		// Preserve view=details / view=ai-review so the action redirects back
		// to the mini-page it was triggered from. Everywhere else goes to the
		// list.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $view, array( 'details', 'ai-review' ), true ) && $media_id > 0 ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'     => 'mvs-media',
						'view'     => $view,
						'media_id' => $media_id,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=mvs-media' ) );
		exit;
	}

	/**
	 * Repair a single media item's thumbnail.
	 *
	 * Non-destructive - only writes new meta when a regeneration succeeds.
	 * If no repair path is available for this media (e.g. a video with no
	 * embedded cover, or an image whose original is cloud-only), the existing
	 * meta is left untouched and the action returns ok=false so the user
	 * sees a clear "no repair path" message instead of silently losing a
	 * working thumbnail.
	 *
	 * Strategy:
	 *   1. For images, regenerate 3 size variants via wp_get_image_editor
	 *      from the local original. Each successful save overwrites the
	 *      thumb_<size> meta key.
	 *   2. Fire mvs_repair_media_thumb so Pro / third parties can do
	 *      type-specific work. Nothing in the suite shells out to FFmpeg -
	 *      that path was removed in 2.4.0 (Coding Rule 21); a video poster
	 *      comes from the file's own embedded cover atom, or not at all.
	 *   3. Report to the user. Never wipe meta as a side-effect - the
	 *      previous "clear meta then hope" approach killed working thumbs
	 *      on systems where the cloud URL was actually reachable.
	 *
	 * @param int $media_id Media ID to repair.
	 * @return array{ok: bool, message: string} Result for the admin notice.
	 */
	private static function repair_media_thumb( int $media_id ): array {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		if ( ! $repo || ! $repo->exists( $media_id ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Media not found.', 'wpmediaverse' ),
			);
		}

		$file_type   = (string) $repo->get( $media_id, 'file_type' );
		$file_path   = (string) $repo->get( $media_id, 'file_path' );
		$regenerated = 0;

		// Image: regenerate size variants through the shared generator so repair
		// produces exactly the same rungs as a fresh upload - including the
		// owner-configured "Large image size" (mvs_large_image_size). Hardcoding
		// its own 200/600/1280 sizes would both diverge
		// from the upload pipeline (1024 large) and ignore the setting + the
		// mvs_thumbnail_sizes filter. Routing through UploadService keeps
		// get_thumbnail_sizes() the single source of truth.
		if ( 0 === strpos( $file_type, 'image/' ) ) {
			$path = $repo->get_filesystem_path( $media_id );
			if ( null !== $path ) {
				$upload_service = \WPMediaVerse\Core\Plugin::container()->get( 'upload' );
				if ( $upload_service->generate_thumbnails( $media_id, $path, $file_type ) ) {
					$regenerated = count( \WPMediaVerse\Services\UploadService::get_thumbnail_sizes() );
				}
			}
		}

		/**
		 * Allow Pro / external code to do extra repair work (e.g. re-read a
		 * video's embedded cover and write the resulting local URLs into
		 * thumb_* meta). Listeners MUST be non-destructive - only write when
		 * they have a working replacement, and must not shell out to a binary
		 * (Coding Rule 21).
		 *
		 * @since 1.3.0
		 *
		 * @param int   $regenerated Size-variant count regenerated so far.
		 * @param int   $media_id    Media being repaired.
		 * @param array $context     file_type, file_path.
		 */
		$regenerated = (int) apply_filters(
			'mvs_repair_media_thumb',
			$regenerated,
			$media_id,
			array(
				'file_type' => $file_type,
				'file_path' => $file_path,
			)
		);

		if ( $regenerated > 0 ) {
			return array(
				'ok'      => true,
				'message' => sprintf(
					/* translators: 1: media id, 2: count of regenerated thumbs */
					_n(
						'Media #%1$d - regenerated %2$d size variant.',
						'Media #%1$d - regenerated %2$d size variants.',
						$regenerated,
						'wpmediaverse'
					),
					$media_id,
					$regenerated
				),
			);
		}

		return array(
			'ok'      => false,
			'message' => sprintf(
				/* translators: %d: media id */
				__( 'Media #%d - no repair path available. An image needs its original file on local disk; a video needs a cover image embedded in the file.', 'wpmediaverse' ),
				$media_id
			),
		);
	}

	/**
	 * Decide whether the Details view offers Repair thumbnails for a media.
	 *
	 * Returns true only when there's a real repair path for this media's
	 * type, so users never see a button that does nothing. Free votes yes
	 * for images on local disk, and for videos only when the file carries an
	 * embedded cover image - there is no frame extraction in either plugin.
	 *
	 * @param int    $media_id  Media ID.
	 * @param string $file_type MIME type.
	 * @return bool
	 */
	private static function can_repair_thumb( int $media_id, string $file_type ): bool {
		$file_path = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_path' );
		$can       = false;

		if ( 0 === strpos( $file_type, 'image/' ) && $file_path ) {
			$upload     = wp_upload_dir();
			$local_path = trailingslashit( (string) ( $upload['basedir'] ?? '' ) ) . 'wpmediaverse/' . ltrim( $file_path, '/' );
			$can        = file_exists( $local_path );
		}

		/**
		 * A repair path exists for this media. True for images with a local file
		 * (above); an integration may answer true for other types if it can
		 * actually regenerate them, but it must also subscribe to
		 * mvs_repair_media_thumb. MediaVerse itself no longer frame-grabs videos
		 * (no ffmpeg - it embeds media, it does not process it), so a cover-less
		 * video is not repairable by core and keeps its default poster.
		 *
		 * @since 1.3.0
		 *
		 * @param bool   $can       Whether a repair path exists.
		 * @param int    $media_id  Media ID.
		 * @param string $file_type MIME type.
		 * @param string $file_path Repository file_path (relative to wpmediaverse/).
		 */
		return (bool) apply_filters( 'mvs_can_repair_thumb', $can, $media_id, $file_type, $file_path );
	}

	/**
	 * Apply a bulk action submitted from the Media list toolbar.
	 *
	 * Validates capability + nonce, then dispatches to per-action handlers.
	 * Allowed actions: bulk_trash | bulk_restore | bulk_delete.
	 */
	private static function handle_bulk_action_apply(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform bulk actions.', 'wpmediaverse' ) );
		}
		check_admin_referer( 'mvs_bulk_media', 'mvs_bulk_nonce' );

		$action = isset( $_GET['bulk_action'] ) ? sanitize_text_field( wp_unslash( $_GET['bulk_action'] ) ) : '';
		$ids    = isset( $_GET['media_ids'] ) ? array_map( 'absint', (array) $_GET['media_ids'] ) : array();
		$ids    = array_filter( array_unique( $ids ) );

		if ( ! $action || empty( $ids ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=mvs-media' ) );
			exit;
		}

		if ( ! in_array( $action, array( 'bulk_trash', 'bulk_restore', 'bulk_delete' ), true ) ) {
			/**
			 * Fires for a bulk action added by mvs_media_bulk_actions.
			 *
			 * Runs after the list's nonce and capability checks. Redirect and exit
			 * here to show your own notice; otherwise the list reloads.
			 *
			 * @since 2.8.0
			 *
			 * @param string $action    Bulk action value.
			 * @param int[]  $media_ids Selected media IDs.
			 */
			do_action( 'mvs_media_bulk_action', $action, array_values( $ids ) );
		}

		global $wpdb;

		// Same repository path as the single-row actions above (Rule 7).
		$mvs_repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		$count = 0;
		foreach ( $ids as $media_id ) {
			$media_id = (int) $media_id;
			if ( $media_id <= 0 ) {
				continue;
			}

			switch ( $action ) {
				case 'bulk_trash':
					// Same funnel as the row action above.
					$ok = $mvs_repo->trash( $media_id );
					if ( false !== $ok ) {
						++$count;
					}
					break;

				case 'bulk_restore':
					$ok = $mvs_repo->restore( $media_id );
					if ( false !== $ok ) {
						++$count;
					}
					break;

				case 'bulk_delete':
					self::permanently_delete_media( $media_id );
					++$count;
					break;
			}
		}

		// Add a query arg so render() can show a success notice on redirect.
		$redirect = add_query_arg(
			array(
				'page'            => 'mvs-media',
				'mvs_bulk_done'   => $count,
				'mvs_bulk_action' => $action,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Accept the AI result for a media item.
	 *
	 * Reads the (possibly edited) description + tags from the submitted form,
	 * copies the description into the media's own `description` field, applies
	 * the tags to the mvs_tag taxonomy, mirrors them onto the media's `tags`
	 * field, stores the edited ai_description/ai_tags back, and marks the
	 * result reviewed via ai_status='accepted'.
	 *
	 * Capability + nonce are already verified by the ai_accept case in
	 * handle_bulk_actions() before this runs.
	 *
	 * @param int $media_id Media ID.
	 */
	private static function handle_ai_accept( int $media_id ): void {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Edited values come from the AI Review form POST. Nonce already checked.
		$description = isset( $_POST['ai_description'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? sanitize_textarea_field( wp_unslash( $_POST['ai_description'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			: (string) $repo->get_raw( $media_id, 'ai_description' );

		$tags_raw = isset( $_POST['ai_tags'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? sanitize_text_field( wp_unslash( $_POST['ai_tags'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			: '';
		$tags     = '' !== $tags_raw
			? array_values( array_filter( array_map( 'trim', explode( ',', $tags_raw ) ) ) )
			: self::decode_ai_tags( $repo->get_raw( $media_id, 'ai_tags' ) );

		$before = $repo->edit_snapshot( $media_id );

		// Persist any edits back to the AI fields so they stay in sync.
		$repo->set( $media_id, 'ai_description', $description );
		$repo->set( $media_id, 'ai_tags', $tags );

		// Copy the description into the media's own field (used as alt text).
		$repo->set( $media_id, 'description', $description );

		// Apply tags to the taxonomy and mirror onto the media's tags field.
		if ( ! empty( $tags ) ) {
			wp_set_object_terms( $media_id, $tags, 'mvs_tag', true );
			// wp_get_object_terms, not get_the_terms: media rows live in
			// mvs_media_index, not wp_posts, and get_the_terms() opens with
			// get_post() and bails on a non-post. The write path uses the
			// post-agnostic wp_set_object_terms().
			$all_terms = wp_get_object_terms( $media_id, 'mvs_tag' );
			if ( $all_terms && ! is_wp_error( $all_terms ) ) {
				$repo->set( $media_id, 'tags', wp_json_encode( array_values( wp_list_pluck( $all_terms, 'name' ) ) ) );
			}
		}

		$repo->announce_edit( $media_id, $before, get_current_user_id() );

		// Mark reviewed so the admin can tell it was accepted.
		$repo->set( $media_id, 'ai_status', 'accepted' );
		$repo->set( $media_id, 'ai_reviewed', current_time( 'mysql', true ) );

		Notices::flash(
			'mvs_ai_review_notice',
			array(
				'type'    => 'success',
				'message' => sprintf(
					/* translators: %d: media id */
					__( 'AI result accepted for media #%d. The description was applied and tags were saved.', 'wpmediaverse' ),
					$media_id
				),
			),
			60
		);
	}

	/**
	 * Reject the AI result for a media item.
	 *
	 * Clears ai_description and ai_tags so the result is never used as alt
	 * text, and marks ai_status='rejected'. Does not touch the media's own
	 * description/tags.
	 *
	 * Capability + nonce are already verified by the ai_reject case in
	 * handle_bulk_actions() before this runs.
	 *
	 * @param int $media_id Media ID.
	 */
	private static function handle_ai_reject( int $media_id ): void {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		$repo->set( $media_id, 'ai_description', '' );
		$repo->set( $media_id, 'ai_tags', array() );
		$repo->set( $media_id, 'ai_status', 'rejected' );
		$repo->set( $media_id, 'ai_reviewed', current_time( 'mysql', true ) );

		Notices::flash(
			'mvs_ai_review_notice',
			array(
				'type'    => 'success',
				'message' => sprintf(
					/* translators: %d: media id */
					__( 'AI result rejected for media #%d. The AI description and tags were cleared.', 'wpmediaverse' ),
					$media_id
				),
			),
			60
		);
	}

	/**
	 * Re-run the AI pipeline for a media item.
	 *
	 * Re-queues the async mvs_ai_process_media Action Scheduler job, falling
	 * back to a synchronous AIService::process() when Action Scheduler is not
	 * available. Resets ai_status to 'processing' for immediate UI feedback.
	 *
	 * Capability + nonce are already verified by the ai_rerun case in
	 * handle_bulk_actions() before this runs.
	 *
	 * @param int $media_id Media ID.
	 */
	private static function handle_ai_rerun( int $media_id ): void {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$repo->set( $media_id, 'ai_status', 'processing' );

		if ( \WPMediaVerse\Core\Plugin::enqueue_ai( $media_id ) ) {
			$message = sprintf(
				/* translators: %d: media id */
				__( 'AI re-run queued for media #%d. Reload this page in a moment to see the new result.', 'wpmediaverse' ),
				$media_id
			);
		} else {
			\WPMediaVerse\Core\Plugin::container()->get( 'ai' )->process( $media_id );
			$message = sprintf(
				/* translators: %d: media id */
				__( 'AI re-run completed for media #%d.', 'wpmediaverse' ),
				$media_id
			);
		}

		Notices::flash(
			'mvs_ai_review_notice',
			array(
				'type'    => 'success',
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Delete a single media item from every related custom table. Shared
	 * between the single-item delete path and the bulk-delete loop so
	 * neither drifts away from the other on schema changes.
	 *
	 * @param int $media_id Media ID.
	 */
	private static function permanently_delete_media( int $media_id ): void {
		// delete_cascade() (via delete_all) already clears every child table.
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->delete_all( $media_id );
	}

	/**
	 * Render the read-only Details mini-page for a single media row.
	 *
	 * Reachable via ?page=mvs-media&view=details&media_id=X. Shows:
	 *  - File metadata (path, MIME, hash, dimensions, sizes)
	 *  - Optimization status + savings
	 *  - WebP variant URLs
	 *  - Every thumb_<size> URL
	 *  - Inline action buttons: Re-optimize, Repair thumb, Trash
	 *
	 * No field editing in 1.2.2 - titles/descriptions/privacy editing lands in 1.3.0.
	 */
	private static function render_detail(): void {
		$media_id = isset( $_GET['media_id'] ) ? (int) $_GET['media_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $media_id <= 0 ) {
			self::render_media_not_found();
			return;
		}

		global $wpdb;

		$item = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->get_batch( array( $media_id ) )[ $media_id ] ?? null;
		if ( ! $item || ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $media_id, get_current_user_id() ) ) {
			self::render_media_not_found();
			return;
		}

		$repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$mime   = (string) ( $item['file_type'] ?? '' );
		$is_img = 0 === strpos( $mime, 'image/' );

		$optimized_at = (int) $repo->get_raw( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_OPTIMIZED_AT );
		$failed_code  = (string) $repo->get_raw( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_OPTIMIZE_FAILED );
		$bytes_before = (int) $repo->get_raw( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_BYTES_BEFORE );
		$bytes_after  = (int) $repo->get_raw( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_BYTES_AFTER );
		$webp_orig    = (string) $repo->get_raw( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP );
		// Display URL for the "Open WebP copy" link below. `$webp_orig` stays the
		// raw meta because the badges around it only test existence.
		$webp_orig_url = \WPMediaVerse\Core\MediaUrl::variant_url( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP );
		$width         = (int) $repo->get_raw( $media_id, 'width' );
		$height        = (int) $repo->get_raw( $media_id, 'height' );
		$saved_pct     = ( $bytes_before > 0 ) ? round( ( $bytes_before - $bytes_after ) / $bytes_before * 100, 2 ) : 0;

		$optimize_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'     => 'mvs-media',
					'view'     => 'details',
					'action'   => 'optimize',
					'media_id' => $media_id,
				),
				admin_url( 'admin.php' )
			),
			'mvs_optimize_media_' . $media_id
		);
		$repair_url   = wp_nonce_url(
			add_query_arg(
				array(
					'page'     => 'mvs-media',
					'view'     => 'details',
					'action'   => 'repair_thumb',
					'media_id' => $media_id,
				),
				admin_url( 'admin.php' )
			),
			'mvs_repair_thumb_' . $media_id
		);
		$trash_url    = wp_nonce_url(
			add_query_arg(
				array(
					'page'     => 'mvs-media',
					'action'   => 'trash',
					'media_id' => $media_id,
				),
				admin_url( 'admin.php' )
			),
			'mvs_trash_media_' . $media_id
		);
		?>
		<div class="wrap wpmediaverse-admin">
			<?php
			$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
				array(
					/* translators: %d: media ID. */
					'title'   => sprintf( __( 'Media #%d', 'wpmediaverse' ), $media_id ),
					'icon'    => 'image',
					'actions' => '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=mvs-media' ) ) . '">&larr; ' . esc_html__( 'All media', 'wpmediaverse' ) . '</a>',
				)
			);
			echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
			?>

			<?php
			Notices::print_flash( 'mvs_optimize_notice' );
			Notices::print_flash( 'mvs_repair_thumb_notice' );
			?>

			<div class="mvs-admin-widget">
				<div class="mvs-widget-body">
					<h2><?php echo $is_img ? esc_html__( 'About this image', 'wpmediaverse' ) : esc_html__( 'About this file', 'wpmediaverse' ); ?></h2>
					<table class="form-table" role="presentation">
						<tbody>
							<tr><th><?php esc_html_e( 'Title', 'wpmediaverse' ); ?></th><td><?php echo esc_html( (string) $item['title'] ); ?></td></tr>
							<?php if ( $is_img && ( $width > 0 || $height > 0 ) ) : ?>
								<tr><th><?php esc_html_e( 'Image size', 'wpmediaverse' ); ?></th><td><?php echo esc_html( sprintf( '%d × %d', $width, $height ) ) . ' ' . esc_html__( 'pixels', 'wpmediaverse' ); ?></td></tr>
							<?php endif; ?>
							<tr><th><?php esc_html_e( 'File size', 'wpmediaverse' ); ?></th><td><?php echo esc_html( size_format( (int) $item['file_size'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Who can see it', 'wpmediaverse' ); ?></th><td><?php echo esc_html( \WPMediaVerse\Core\TemplateHelpers::admin_visibility( (string) $item['privacy'], (string) ( $item['status'] ?: 'publish' ) )['label'] ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Status', 'wpmediaverse' ); ?></th><td><?php echo esc_html( self::status_label( (string) $item['status'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Uploaded', 'wpmediaverse' ); ?></th><td><?php echo esc_html( \WPMediaVerse\Core\TemplateHelpers::date_label( (string) $item['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Preview', 'wpmediaverse' ); ?></th><td><a href="<?php echo esc_url( (string) $item['file_url'] ); ?>" target="_blank"><?php echo $is_img ? esc_html__( 'Open the original image', 'wpmediaverse' ) : esc_html__( 'Open the original file', 'wpmediaverse' ); ?> &rarr;</a></td></tr>
						</tbody>
					</table>

					<?php if ( $is_img ) : ?>
						<h2><?php esc_html_e( 'Optimization', 'wpmediaverse' ); ?></h2>
						<?php
						// When re-compression produced no size gain on this image, give the
						// admin one transparent line explaining why an
						// already-high-quality JPEG often cannot be shrunk on
						// PHP-GD environments. Mentions Imagick as the path
						// to real savings without scaring photographers.
						$show_gd_hint = false;
						if ( $optimized_at > 0 && 0 === $saved_pct && '' === $webp_orig ) {
							$abs_path = trailingslashit( wp_upload_dir()['basedir'] ) . 'wpmediaverse/' . (string) $item['file_path'];
							if ( file_exists( $abs_path ) ) {
								$probe = wp_get_image_editor( $abs_path );
								if ( ! is_wp_error( $probe ) && 'WP_Image_Editor_GD' === get_class( $probe ) ) {
									$show_gd_hint = true;
								}
							}
						}
						if ( $show_gd_hint ) :
							?>
							<p class="description mvs-admin-hint">
								<?php esc_html_e( 'Your server is using PHP-GD for image processing. GD is a weaker JPEG and WebP encoder than ImageMagick, so already-high-quality photos often cannot be shrunk further without losing visible quality. Ask your host to enable the ImageMagick PHP extension for better savings on large photos.', 'wpmediaverse' ); ?>
							</p>
							<?php
						endif;
						?>
						<table class="form-table" role="presentation">
							<tbody>
								<tr>
									<th><?php esc_html_e( 'Status', 'wpmediaverse' ); ?></th>
									<td>
										<?php
										if ( '' !== $failed_code ) :
											?>
											<span class="mvs-media-badge mvs-media-badge--danger"><?php esc_html_e( 'Could not optimize', 'wpmediaverse' ); ?></span>
											&nbsp;<?php esc_html_e( 'Try Re-optimize below. If it keeps failing, ask your developer to check the error logs.', 'wpmediaverse' ); ?>
											<?php
										elseif ( $optimized_at > 0 && $saved_pct > 0 ) :
											?>
											<span class="mvs-media-badge mvs-media-badge--success"><?php esc_html_e( 'Optimized', 'wpmediaverse' ); ?></span>
											&nbsp;
											<?php
											/* translators: %s: human-readable date and time */
											echo esc_html( sprintf( __( 'on %s', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $optimized_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) );
											?>
											<?php
										elseif ( $optimized_at > 0 && '' !== $webp_orig ) :
											?>
											<span class="mvs-media-badge mvs-media-badge--success"><?php esc_html_e( 'WebP copy created', 'wpmediaverse' ); ?></span>
											&nbsp;
											<?php
											/* translators: %s: human-readable date and time */
											echo esc_html( sprintf( __( 'on %s', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $optimized_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) );
											?>
											<?php
										elseif ( $optimized_at > 0 ) :
											?>
											<span class="mvs-media-badge mvs-media-badge--neutral"><?php esc_html_e( 'No size gain', 'wpmediaverse' ); ?></span>
											&nbsp;
											<?php
											/* translators: %s: human-readable date and time */
											echo esc_html( sprintf( __( 'checked on %s', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $optimized_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) );
											?>
											<?php
										else :
											?>
											<span class="mvs-media-badge mvs-media-badge--draft"><?php esc_html_e( 'Not optimized', 'wpmediaverse' ); ?></span>
											&nbsp;<?php esc_html_e( 'Click Re-optimize below to shrink this image.', 'wpmediaverse' ); ?>
											<?php
										endif;
										?>
									</td>
								</tr>
								<?php if ( $saved_pct > 0 ) : ?>
									<tr><th><?php esc_html_e( 'Original size', 'wpmediaverse' ); ?></th><td><?php echo esc_html( size_format( $bytes_before ) ); ?></td></tr>
									<tr><th><?php esc_html_e( 'After optimization', 'wpmediaverse' ); ?></th><td><?php echo esc_html( size_format( $bytes_after ) ); ?></td></tr>
									<tr>
										<th><?php esc_html_e( 'Space saved', 'wpmediaverse' ); ?></th>
										<td>
											<?php
											/* translators: 1: saved size in human-readable form, 2: saved percentage */
											echo esc_html( sprintf( __( '%1$s smaller (%2$s%% less)', 'wpmediaverse' ), size_format( max( 0, $bytes_before - $bytes_after ) ), (string) $saved_pct ) );
											?>
										</td>
									</tr>
								<?php elseif ( $bytes_before > 0 ) : ?>
									<tr>
										<th><?php esc_html_e( 'Result', 'wpmediaverse' ); ?></th>
										<td>
											<?php
											if ( '' !== $webp_orig ) {
												/* translators: %s: file size in human-readable form */
												echo wp_kses_post( sprintf( __( 'Re-compression could not shrink this %s image further. A smaller WebP copy was created instead, so visitors on modern browsers get a faster page load.', 'wpmediaverse' ), '<strong>' . esc_html( size_format( $bytes_before ) ) . '</strong>' ) );
											} else {
												/* translators: %s: file size in human-readable form */
												echo wp_kses_post( sprintf( __( 'This %s image was saved at a high quality level. Re-compressing it would have produced a LARGER file, so we kept your original untouched, and a WebP copy would also have been larger (so we did not create one). To reduce the file size further you can re-upload at a smaller resolution, or save it at a lower JPEG quality before uploading.', 'wpmediaverse' ), '<strong>' . esc_html( size_format( $bytes_before ) ) . '</strong>' ) );
											}
											?>
										</td>
									</tr>
								<?php endif; ?>
								<tr>
									<th><?php esc_html_e( 'WebP copy', 'wpmediaverse' ); ?></th>
									<td>
										<?php if ( '' !== $webp_orig ) : ?>
											<span class="mvs-media-badge mvs-media-badge--success"><?php esc_html_e( 'Available', 'wpmediaverse' ); ?></span>
											&nbsp;<a href="<?php echo esc_url( $webp_orig_url ); ?>" target="_blank"><?php esc_html_e( 'Open WebP copy', 'wpmediaverse' ); ?> &rarr;</a>
										<?php else : ?>
											<em><?php esc_html_e( 'Not created yet', 'wpmediaverse' ); ?></em>
										<?php endif; ?>
									</td>
								</tr>
							</tbody>
						</table>

						<h2><?php esc_html_e( 'Thumbnail sizes', 'wpmediaverse' ); ?></h2>
						<p class="description"><?php esc_html_e( 'MediaVerse keeps three smaller versions of every image so pages load fast.', 'wpmediaverse' ); ?></p>
						<table class="widefat striped">
							<thead><tr>
								<th><?php esc_html_e( 'Size', 'wpmediaverse' ); ?></th>
								<th><?php esc_html_e( 'Image', 'wpmediaverse' ); ?></th>
								<th><?php esc_html_e( 'WebP copy', 'wpmediaverse' ); ?></th>
							</tr></thead>
							<tbody>
								<?php
								$size_labels = array(
									'large'  => __( 'Large', 'wpmediaverse' ),
									'medium' => __( 'Medium', 'wpmediaverse' ),
									'thumb'  => __( 'Thumbnail', 'wpmediaverse' ),
								);
								foreach ( \WPMediaVerse\Services\ImageOptimizationService::variant_keys() as $size ) :
									// Resolve where the files actually live: on a CDN site the
									// legacy URL meta still points at the local uploads dir, which
									// MediaVerse locks with `Deny from all` -> the admin "View" link
									// 403s.
									$thumb_url      = \WPMediaVerse\Core\MediaUrl::variant_url( $media_id, 'thumb_' . $size );
									$thumb_webp_url = \WPMediaVerse\Core\MediaUrl::variant_url( $media_id, 'thumb_' . $size . '_webp' );
									$label          = $size_labels[ $size ] ?? $size;
									?>
									<tr>
										<td><?php echo esc_html( $label ); ?></td>
										<td>
											<?php if ( '' !== $thumb_url ) : ?>
												<a href="<?php echo esc_url( $thumb_url ); ?>" target="_blank"><?php esc_html_e( 'View', 'wpmediaverse' ); ?> &rarr;</a>
											<?php else : ?>
												<em><?php esc_html_e( 'Not available', 'wpmediaverse' ); ?></em>
											<?php endif; ?>
										</td>
										<td>
											<?php if ( '' !== $thumb_webp_url ) : ?>
												<a href="<?php echo esc_url( $thumb_webp_url ); ?>" target="_blank"><?php esc_html_e( 'View', 'wpmediaverse' ); ?> &rarr;</a>
											<?php else : ?>
												<em><?php esc_html_e( 'Not created', 'wpmediaverse' ); ?></em>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>

					<h2><?php esc_html_e( 'Actions', 'wpmediaverse' ); ?></h2>
					<p>
						<?php if ( $is_img ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $optimize_url ); ?>"><?php esc_html_e( 'Re-optimize', 'wpmediaverse' ); ?></a>
						<?php endif; ?>
						<?php if ( self::can_repair_thumb( $media_id, $mime ) ) : ?>
							<a class="button" href="<?php echo esc_url( $repair_url ); ?>"><?php esc_html_e( 'Repair thumbnails', 'wpmediaverse' ); ?></a>
						<?php endif; ?>
						<a class="button button-link-delete" href="<?php echo esc_url( $trash_url ); ?>"><?php esc_html_e( 'Move to Trash', 'wpmediaverse' ); ?></a>
					</p>
				</div>
			</div>
		</div>
		<?php
	}
	/**
	 * Translatable label for a media type slug (a raw ucfirst() slug was not translatable).
	 *
	 * @since 2.7.0
	 *
	 * @param string $type Media type slug.
	 * @return string
	 */
	private static function type_label( string $type ): string {
		$labels = array(
			'image'    => __( 'Image', 'wpmediaverse' ),
			'video'    => __( 'Video', 'wpmediaverse' ),
			'audio'    => __( 'Audio', 'wpmediaverse' ),
			'document' => __( 'Document', 'wpmediaverse' ),
		);
		return $labels[ $type ] ?? ucfirst( $type );
	}

	/**
	 * Translatable label for a media status slug.
	 *
	 * @since 2.7.0
	 *
	 * @param string $status Media status slug.
	 * @return string
	 */
	private static function status_label( string $status ): string {
		$labels = array(
			'publish' => __( 'Published', 'wpmediaverse' ),
			'pending' => __( 'Pending', 'wpmediaverse' ),
			'draft'   => __( 'Draft', 'wpmediaverse' ),
			'trash'   => __( 'Trash', 'wpmediaverse' ),
			'story'   => __( 'Story', 'wpmediaverse' ),
		);
		return $labels[ $status ] ?? ucfirst( $status );
	}
}
