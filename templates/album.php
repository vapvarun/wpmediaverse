<?php
/**
 * Template: Single Album.
 *
 * Album is still a CPT (mvs_album), but media items inside it are read from
 * mvs_media_index via mvs_album_items table -- not from wp_posts.
 *
 * Override by copying to your-theme/wpmediaverse/album.php
 *
 * @package WPMediaVerse
 * @version 2.8.3
 */

defined( 'ABSPATH' ) || exit;

\WPMediaVerse\Core\TemplateHelpers::site_header();

/** This action is documented in templates/404.php */
do_action( 'mvs_before_content' );

require MVS_PLUGIN_DIR . 'templates/partials/router-region-open.php';

// Archive URL (base media page).
$mvs_archive_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_url();
?>
<div class="mvs-single-album">
	<?php
	while ( have_posts() ) :
		the_post();

		// Privacy gate for the whole album. Single media is 404'd by
		// TemplateLoader::can_view_media before its template loads, but albums
		// had no equivalent gate — a members/private album's title, item count,
		// and every item title+link rendered to anyone, logged out included
		// (audit 2026-06-04). Mirror the single-media behaviour: a viewer who
		// can't see the album gets the branded 404, nothing else.
		$mvs_album_id = (int) get_the_ID();
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $mvs_album_id, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			status_header( 404 );
			echo '<div class="mvs-empty-state"><p>' . esc_html__( 'Album not found.', 'wpmediaverse' ) . '</p></div>';
			echo '</div>';
			include MVS_PLUGIN_DIR . 'templates/partials/router-region-close.php';
			/** This action is documented in templates/404.php */
			do_action( 'mvs_after_content' );
			\WPMediaVerse\Core\TemplateHelpers::site_footer();
			return;
		}

		// Post meta is authoritative for both. Reading the mvs_media_index row keyed
		// on the album's post ID returns whatever media item happens to share that
		// ID, which defaulted a private album to 'public' — and, because this value
		// seeds editPrivacy below, republished it on the next title edit.
		$mvs_albums         = \WPMediaVerse\Core\Plugin::container()->get( 'albums' );
		$album_privacy      = $mvs_albums->get_privacy( $mvs_album_id );
		$album_type         = $mvs_albums->get_album_type( $mvs_album_id );
		$mvs_is_album_owner = is_user_logged_in() && (int) get_the_author_meta( 'ID' ) === get_current_user_id();
		$mvs_is_playlist    = 'playlist' === $album_type;

		// A moderator may take someone else's album down, never edit it.
		$mvs_can_remove_album = \WPMediaVerse\Services\PrivacyService::may_remove_space( $mvs_album_id, get_current_user_id() );

		// Media items in album order, status=publish only. Routes through
		// AlbumService + MediaRepository::get_batch so the request-scope
		// cache + privacy invariants apply uniformly.
		//
		// Playlists render every track (a track list needs to be complete for
		// playback), but the grid is paginated: an album is unbounded, and
		// hydrating every item on every page load does not scale past a few
		// hundred (the "big-site" target for this plugin is 50k+ media).
		// GET /albums/{id}/items (the same route AlbumController already
		// exposes) serves the Load More button below. The true (privacy-
		// filtered) total is read separately — matches the same double-call
		// AlbumController::prepare_album_response() already makes for
		// media_count vs items.
		$mvs_album_per_page = absint( get_option( 'mvs_items_per_page', 12 ) );
		$mvs_album_total    = $mvs_is_playlist ? 0 : count( $mvs_albums->viewable_item_ids( $mvs_album_id ) );
		$items              = $mvs_albums->get_items_with_data( $mvs_album_id, 'publish', $mvs_is_playlist ? 0 : $mvs_album_per_page, 1 );

		$item_ids = array_column( $items, 'media_id' );
		?>

		<?php
		// data-album-id rides the markup INSIDE the router region so the album
		// scripts still know which album they are on after a client-side
		// navigation. A wp_localize_script() global from this template would
		// print outside the region and never arrive. See Core\Plugin, where the
		// static half of their config is localized at registration.
		?>
		<article id="mvs-album-<?php the_ID(); ?>" data-album-id="<?php echo esc_attr( (string) get_the_ID() ); ?>" <?php post_class( 'mvs-album-article' ); ?>>
			<?php \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_back_link( 'album', array( 'author_id' => (int) get_the_author_meta( 'ID' ) ) ); ?>

			<!-- Info Card -->
			<div class="mvs-collection-card-info">
				<h1 class="mvs-collection-card-title"><?php the_title(); ?></h1>
				<div class="mvs-collection-card-meta">
					<span class="mvs-collection-meta-author">
						<?php
						$mvs_author_id = (int) get_the_author_meta( 'ID' );
						// Platform-agnostic profile URL (BP / BuddyNext override via filter).
						$mvs_author_url    = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( $mvs_author_id );
						$mvs_author_avatar = get_avatar( $mvs_author_id, 24, '', '', array( 'class' => 'mvs-collection-avatar' ) );

						if ( $mvs_author_url ) :
							?>
						<a href="<?php echo esc_url( $mvs_author_url ); ?>" class="mvs-collection-author-link"><?php echo $mvs_author_avatar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar() returns safe markup ?><?php echo esc_html( get_the_author() ); ?></a>
						<?php else : ?>
							<?php echo $mvs_author_avatar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar() returns safe markup ?><span><?php echo esc_html( get_the_author() ); ?></span>
						<?php endif; ?>
					</span>
					<?php $mvs_display_count = $mvs_is_playlist ? count( $items ) : $mvs_album_total; ?>
					<span class="mvs-collection-meta-text">
						<?php
						printf(
							/* translators: %d: number of items. */
							esc_html( _n( '%d item', '%d items', $mvs_display_count, 'wpmediaverse' ) ),
							(int) $mvs_display_count
						);
						?>
					</span>
					<?php
					// Only what a viewer can use: "Playlist" when it is one, and the
					// privacy word when it is not public. "DEFAULT" and the raw slug
					// were internal values.
					if ( 'playlist' === $album_type ) :
						?>
						<span class="mvs-collection-type-badge"><?php esc_html_e( 'Playlist', 'wpmediaverse' ); ?></span>
					<?php endif; ?>
					<?php if ( 'public' !== $album_privacy ) : ?>
						<span class="mvs-privacy-badge"><?php echo esc_html( \WPMediaVerse\Core\TemplateHelpers::privacy_short_label( (string) $album_privacy ) ); ?></span>
					<?php endif; ?>

				</div>
				<?php if ( get_the_content() ) : ?>
					<div class="mvs-collection-card-desc"><?php echo \WPMediaVerse\Core\TemplateHelpers::description_html( get_post() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the_content output, as the_content() prints it. ?></div>
				<?php endif; ?>

				<?php if ( $mvs_can_remove_album ) : ?>
					<?php
					// The edit window gets the title and description as typed: both are saved as filtered HTML, so "&" is stored "&amp;".
					$mvs_edit_title = \WPMediaVerse\Core\TemplateHelpers::as_typed( (string) get_post()->post_title );
					$mvs_edit_desc  = \WPMediaVerse\Core\TemplateHelpers::as_typed( (string) get_post()->post_content );
					$mvs_album_ctx  = array(
						'mediaId'            => get_the_ID(),
						'restUrl'            => esc_url_raw( rest_url( 'mvs/v1/' ) ),
						'nonce'              => wp_create_nonce( 'wp_rest' ),
						'isLoggedIn'         => true,
						'isOwner'            => $mvs_is_album_owner,
						'type'               => 'album',
						'archiveUrl'         => esc_url( $mvs_archive_url ),
						'initialTitle'       => $mvs_edit_title,
						'initialDesc'        => $mvs_edit_desc,
						'initialPrivacy'     => $album_privacy,
						'initialTags'        => array(),
						'reactions'          => array(),
						'userReaction'       => '',
						'isFavorite'         => false,
						'comments'           => array(),
						'commentText'        => '',
						'viewCount'          => '',
						'editVisible'        => false,
						'editTitle'          => $mvs_edit_title,
						'editDesc'           => $mvs_edit_desc,
						'editPrivacy'        => $album_privacy,
						'privacyConfirmed'   => false,
						'editTags'           => array(),
						'tagInput'           => '',
						'tagResults'         => array(),
						'tagDropdownVisible' => false,
						'saving'             => false,
						// Plain text — the adjacent <i data-lucide="share-2"> supplies the icon.
						// A leading 🔗 emoji here renders alongside the lucide SVG as a
						// double-icon; media-single.php already dropped it (card #6).
						'shareLabel'         => __( 'Share', 'wpmediaverse' ),
					);
					\WPMediaVerse\Core\TemplateHelpers::media_social_i18n_state();
					?>
					<div class="mvs-social-wrapper"
						data-wp-interactive="mvs/media-social"
						<?php echo wp_interactivity_data_wp_context( $mvs_album_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						data-wp-init="callbacks.init">
						<div class="mvs-owner-actions">
							<?php if ( $mvs_is_album_owner ) : ?>
							<button class="mvs-btn mvs-btn--small mvs-btn--secondary mvs-btn--icon-collapse" type="button"
								data-wp-on--click="actions.toggleEdit"
								data-mvs-tooltip="<?php esc_attr_e( 'Edit album', 'wpmediaverse' ); ?>"
								aria-label="<?php esc_attr_e( 'Edit album', 'wpmediaverse' ); ?>">
								<i data-lucide="pencil" aria-hidden="true"></i>
								<span class="mvs-btn__label"><?php esc_html_e( 'Edit Album', 'wpmediaverse' ); ?></span>
							</button>
							<?php endif; ?>
							<button class="mvs-btn mvs-btn--small mvs-btn--danger mvs-btn--icon-collapse" type="button"
								data-wp-on--click="actions.confirmDelete"
								data-mvs-tooltip="<?php esc_attr_e( 'Delete album', 'wpmediaverse' ); ?>"
								aria-label="<?php esc_attr_e( 'Delete album', 'wpmediaverse' ); ?>">
								<i data-lucide="trash-2" aria-hidden="true"></i>
								<span class="mvs-btn__label"><?php esc_html_e( 'Delete Album', 'wpmediaverse' ); ?></span>
							</button>
						</div>
						<?php if ( $mvs_is_album_owner ) : ?>
						<div class="mvs-inline-edit" data-wp-bind--hidden="!context.editVisible">
							<div class="mvs-field">
								<label for="mvs-album-edit-title"><?php esc_html_e( 'Title', 'wpmediaverse' ); ?></label>
								<input id="mvs-album-edit-title" type="text" data-wp-bind--value="context.editTitle"
									data-wp-on--input="actions.updateEditTitle" />
							</div>
							<div class="mvs-field">
								<label for="mvs-album-edit-description"><?php esc_html_e( 'Description', 'wpmediaverse' ); ?></label>
								<textarea id="mvs-album-edit-description" data-wp-on--input="actions.updateEditDesc"
									data-wp-bind--value="context.editDesc"></textarea>
							</div>
							<?php // Hidden while the owner has locked privacy; Save re-sends the current level (context.editPrivacy), which the REST update accepts. Basecamp 10320619418. ?>
							<?php if ( \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy() ) : ?>
							<div class="mvs-field">
								<label for="mvs-album-edit-privacy"><?php esc_html_e( 'Privacy', 'wpmediaverse' ); ?></label>
								<select id="mvs-album-edit-privacy" data-wp-on--change="actions.updateEditPrivacy">
									<?php \WPMediaVerse\Core\TemplateHelpers::privacy_options( (string) $album_privacy ); // The one list every picker prints, with the album's own level selected. ?>
								</select>
							</div>
							<?php endif; ?>
							<div class="mvs-inline-edit-actions">
								<button class="mvs-btn mvs-btn--primary" type="button"
									data-wp-on--click="actions.saveEdit"
									data-wp-bind--disabled="context.saving">
									<span data-wp-bind--hidden="context.saving"><?php esc_html_e( 'Save', 'wpmediaverse' ); ?></span>
									<span data-wp-bind--hidden="!context.saving" hidden><?php esc_html_e( 'Saving...', 'wpmediaverse' ); ?></span>
								</button>
								<button class="mvs-btn mvs-btn--secondary" type="button"
									data-wp-on--click="actions.cancelEdit">
									<?php esc_html_e( 'Cancel', 'wpmediaverse' ); ?>
								</button>
							</div>
						</div>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>

			<?php if ( $mvs_is_album_owner ) : ?>
				<?php
				// Upload first, sort later: the member's existing media goes in through My Media's album window.
				$mvs_album_pick_url = \WPMediaVerse\Core\DashboardSections::album_pick_url( (int) get_the_ID() );
				?>
				<div class="mvs-album-upload-section">
					<div class="mvs-album-add-actions">
						<button type="button" id="mvs-album-upload-btn" class="mvs-btn mvs-btn--primary">
							<span class="mvs-icon"><i data-lucide="upload" aria-hidden="true"></i></span> <?php esc_html_e( 'Upload new', 'wpmediaverse' ); ?>
						</button>
						<?php if ( '' !== $mvs_album_pick_url ) : ?>
							<a class="mvs-btn mvs-btn--secondary" href="<?php echo esc_url( $mvs_album_pick_url ); ?>">
								<span class="mvs-icon"><i data-lucide="images" aria-hidden="true"></i></span> <?php esc_html_e( 'Choose from your media', 'wpmediaverse' ); ?>
							</a>
						<?php endif; ?>
						<?php if ( ! $mvs_is_playlist && count( $items ) > 1 ) : ?>
							<button type="button" class="mvs-btn mvs-btn--secondary" data-mvs-order-toggle aria-pressed="false">
								<span class="mvs-icon"><i data-lucide="arrow-left-right" aria-hidden="true"></i></span> <span data-mvs-order-label><?php esc_html_e( 'Reorder', 'wpmediaverse' ); ?></span>
							</button>
						<?php endif; ?>
					</div>
					<p class="mvs-album-order-status" data-mvs-order-status role="status"></p>
					<div id="mvs-album-upload-wrap" class="mvs-bp-upload-wrap" style="display:none;"
						data-album-id="<?php echo esc_attr( (string) get_the_ID() ); ?>">
						<?php
						$mvs_album_mimes = \WPMediaVerse\Services\UploadService::accept_attribute( array_values( array_diff( \WPMediaVerse\Core\SettingsHelper::get_allowed_file_types(), \WPMediaVerse\Services\UploadService::hard_refused_mimes() ) ) );
						?>
						<input type="file" multiple accept="<?php echo esc_attr( $mvs_album_mimes ); ?>" id="mvs-album-file-input" style="display:none" />
						<div class="mvs-bp-dropzone" id="mvs-album-dropzone">
							<span class="mvs-icon"><i data-lucide="upload-cloud" aria-hidden="true"></i></span>
							<span class="mvs-bp-dropzone-text"><?php esc_html_e( 'Drop files here or click to upload into this album', 'wpmediaverse' ); ?></span>
						</div>
						<div id="mvs-album-upload-preview" class="mvs-bp-upload-preview"></div>
						<div id="mvs-album-upload-status" class="mvs-bp-upload-status" style="display:none;"></div>
						<div class="mvs-bp-upload-form-actions">
							<button type="button" id="mvs-album-upload-cancel" class="mvs-btn mvs-btn--secondary"><?php esc_html_e( 'Cancel', 'wpmediaverse' ); ?></button>
						</div>
					</div>
				</div>
			<?php endif; ?>

			<?php
			$is_playlist = 'playlist' === $album_type;
			?>

			<?php if ( ! empty( $items ) && $is_playlist ) : ?>
				<?php
				// Playlist mode: sequential audio tracklist.
				// Items are already full index rows from the joined query above.
				$tracks  = array();
				$alb_su  = \WPMediaVerse\Core\Plugin::container()->get( 'signed_urls' );
				$alb_uid = get_current_user_id();
				foreach ( $items as $track_idx => $item_row ) {
					$track_media_id = (int) $item_row['media_id'];
					$track_art      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $track_media_id, 'artist' );
					$dur_label      = '';
					if ( ! empty( $item_row['duration'] ) ) {
						$d         = (float) $item_row['duration'];
						$dur_label = sprintf( '%d:%02d', floor( $d / 60 ), (int) $d % 60 );
					}
					$tracks[] = array(
						'id'         => $track_media_id,
						// album-playlist.js shows it with textContent, which has no entity step.
						'title'      => \WPMediaVerse\Core\TemplateHelpers::as_typed( (string) ( $item_row['title'] ?? '' ) ),
						'artist'     => $track_art ? $track_art : '',
						'url'        => $alb_su ? $alb_su->generate( $track_media_id, $alb_uid ) : '',
						'type'       => $item_row['file_type'] ?? '',
						'duration'   => $dur_label,
						'link'       => \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $track_media_id ),
						// album-playlist.js sets controlsList per track; the helper also loads the player guard.
						'nodownload' => '' !== \WPMediaVerse\Core\TemplateHelpers::player_download_attr( $track_media_id ),
					);
				}
				?>
				<div class="mvs-playlist" id="mvs-playlist-<?php the_ID(); ?>">
					<div class="mvs-playlist-player">
						<audio id="mvs-playlist-audio-<?php the_ID(); ?>" controls preload="metadata"></audio>
					</div>
					<div class="mvs-playlist-now-playing" id="mvs-playlist-now-<?php the_ID(); ?>"></div>
					<ol class="mvs-playlist-tracks">
						<?php foreach ( $tracks as $idx => $track ) : ?>
							<li class="mvs-playlist-track" data-track-index="<?php echo (int) $idx; ?>">
								<button type="button" class="mvs-playlist-track-btn" data-track-index="<?php echo (int) $idx; ?>">
									<span class="mvs-playlist-track-num"><?php echo (int) ( $idx + 1 ); ?></span>
									<span class="mvs-playlist-track-info">
										<span class="mvs-playlist-track-title"><?php echo esc_html( $track['title'] ); ?></span>
										<?php if ( $track['artist'] ) : ?>
											<span class="mvs-playlist-track-artist"><?php echo esc_html( $track['artist'] ); ?></span>
										<?php endif; ?>
									</span>
									<?php if ( $track['duration'] ) : ?>
										<span class="mvs-playlist-track-duration"><?php echo esc_html( $track['duration'] ); ?></span>
									<?php endif; ?>
								</button>
								<a href="<?php echo esc_url( $track['link'] ); ?>" class="mvs-playlist-track-link" title="<?php esc_attr_e( 'View details', 'wpmediaverse' ); ?>">&#8599;</a>
							</li>
						<?php endforeach; ?>
					</ol>
					<?php
					// Track data rides INSIDE the router region as JSON rather
					// than a wp_localize_script() global, which would print in
					// wp_footer outside the region and be stale (or absent)
					// after a client-side navigation into this album.
					?>
					<div class="mvs-playlist-data" data-tracks="<?php echo esc_attr( (string) wp_json_encode( $tracks ) ); ?>" hidden></div>
				</div>
			<?php elseif ( ! empty( $items ) ) : ?>
				<?php
				$mvs_grid_cols     = max( 2, min( 5, (int) get_option( 'mvs_grid_columns', 3 ) ) );
				$mvs_album_svc     = \WPMediaVerse\Core\Plugin::container()->get( 'albums' );
				$mvs_current_cover = $mvs_album_svc ? $mvs_album_svc->get_cover_media_id( get_the_ID() ) : 0;
					// Batch index + all meta for the page in 2 queries so each tile renders from the request cache. (1.7.0)
					$mvs_page_ids = array_map( 'intval', array_column( $items, 'media_id' ) );
					\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( $mvs_page_ids );
				?>
				<?php
				// Same emitter Explore and the media-grid block use, so Default
				// Layout reaches every grid instead of three of five. Its own
				// description has always named albums and collections; they were
				// the surfaces the 1.8.0 layout work missed.
				// Basecamp 10297763824.
				$mvs_layout_class = \WPMediaVerse\Core\SettingsHelper::grid_layout_class();
				?>
				<div class="mvs-media-grid mvs-cols-<?php echo (int) $mvs_grid_cols; ?><?php echo $mvs_layout_class ? ' ' . esc_attr( $mvs_layout_class ) : ''; ?>" data-mvs-grid-container<?php echo $mvs_is_album_owner ? ' data-mvs-order="' . esc_url( rest_url( 'mvs/v1/albums/' . $mvs_album_id . '/reorder' ) ) . '"' : ''; ?>>
					<?php
					foreach ( $items as $item_row ) :
						$media_id = (int) $item_row['media_id'];
						$is_image = isset( $item_row['media_type'] ) && 'image' === $item_row['media_type'];
						$is_cover = $media_id === $mvs_current_cover;
						if ( $mvs_is_album_owner ) {
							echo '<div class="mvs-album-item-wrap" data-media-id="' . esc_attr( (string) $media_id ) . '" data-mvs-order-item="' . esc_attr( (string) $media_id ) . '"' . \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->grid_item_ar_style( $item_row ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper returns an escaped style attribute.
						}
						\WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_grid_item(
							$media_id,
							array(),
							array(
								'show_author'  => false,
								'show_overlay' => false,
							)
						);
						if ( $mvs_is_album_owner ) {
							?>
							<span class="mvs-album-move">
								<button type="button" class="mvs-btn mvs-btn--secondary" data-mvs-move="back" aria-label="<?php esc_attr_e( 'Move earlier', 'wpmediaverse' ); ?>"><i data-lucide="arrow-left" aria-hidden="true"></i></button>
								<button type="button" class="mvs-btn mvs-btn--secondary" data-mvs-move="on" aria-label="<?php esc_attr_e( 'Move later', 'wpmediaverse' ); ?>"><i data-lucide="arrow-right" aria-hidden="true"></i></button>
							</span>
							<?php
							if ( $is_cover ) {
								?>
								<span class="mvs-album-cover-badge"><?php esc_html_e( 'Cover', 'wpmediaverse' ); ?></span>
								<?php
							} elseif ( $is_image ) {
								?>
								<button type="button" class="mvs-album-set-cover" data-media-id="<?php echo esc_attr( (string) $media_id ); ?>">
									<span class="mvs-icon"><i data-lucide="star" aria-hidden="true"></i></span>
									<span class="mvs-album-set-cover__label"><?php esc_html_e( 'Set as cover', 'wpmediaverse' ); ?></span>
								</button>
								<?php
							}
							echo '</div>';
						}
					endforeach;
					?>
				</div>
				<?php if ( $mvs_album_total > count( $items ) ) : ?>
					<?php
					// Load More items via GET /albums/{id}/items. For the owner the
					// button carries the "Set as cover" label, and load-more.js wraps
					// each appended image the way the loop above does, so every item
					// in the album stays pickable as the cover (album-cover.js is
					// delegated and picks the new buttons up).
					?>
					<div class="mvs-load-more">
						<button type="button" class="mvs-load-more-btn"
							data-rest-url="<?php echo esc_attr( rest_url( 'mvs/v1/' ) ); ?>"
							data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
							data-page="1"
							data-per-page="<?php echo esc_attr( $mvs_album_per_page ); ?>"
							data-endpoint="albums/<?php echo (int) $mvs_album_id; ?>/items"
							data-layout="grid"
							<?php if ( $mvs_is_album_owner ) : ?>
							data-set-cover="<?php esc_attr_e( 'Set as cover', 'wpmediaverse' ); ?>"
							<?php endif; ?>>
							<span class="mvs-load-more-label"><?php esc_html_e( 'Load More', 'wpmediaverse' ); ?></span>
							<span class="mvs-load-more-spinner"></span>
						</button>
					</div>
					<p class="mvs-load-more-end" hidden>
						<?php esc_html_e( "You're all caught up!", 'wpmediaverse' ); ?>
					</p>
				<?php endif; ?>
			<?php else : ?>
				<p class="mvs-no-media">
					<?php
					if ( $mvs_is_album_owner ) {
						esc_html_e( 'This album is empty. Upload new media, or choose from media you have already shared.', 'wpmediaverse' );
					} else {
						esc_html_e( 'This album is empty.', 'wpmediaverse' );
					}
					?>
				</p>
			<?php endif; ?>
		</article>

	<?php endwhile; ?>
</div>
<?php
if ( is_user_logged_in() && (int) get_the_author_meta( 'ID' ) === get_current_user_id() ) :
	wp_enqueue_style( 'mvs-frontend' );

	// Enqueue Interactivity API stores.
	$mvs_shared_asset_file = MVS_PLUGIN_DIR . 'build/blocks/shared-ui/view.asset.php';
	$mvs_shared_asset      = file_exists( $mvs_shared_asset_file ) ? require $mvs_shared_asset_file : array(
		'dependencies' => array(),
		'version'      => MVS_VERSION,
	);
	wp_enqueue_script_module(
		'mvs-shared-ui',
		MVS_PLUGIN_URL . 'build/blocks/shared-ui/view.js',
		$mvs_shared_asset['dependencies'],
		$mvs_shared_asset['version']
	);

	$mvs_social_asset_file = MVS_PLUGIN_DIR . 'build/blocks/media-social/view.asset.php';
	$mvs_social_asset      = file_exists( $mvs_social_asset_file ) ? require $mvs_social_asset_file : array(
		'dependencies' => array(),
		'version'      => MVS_VERSION,
	);
	wp_enqueue_script_module(
		'mvs-media-social',
		MVS_PLUGIN_URL . 'build/blocks/media-social/view.js',
		$mvs_social_asset['dependencies'],
		$mvs_social_asset['version']
	);
endif;

// Shared UI confirm dialog + toast are provided globally by
// shared-ui-frame.php in wp_footer — no per-template copy needed.
require MVS_PLUGIN_DIR . 'templates/partials/router-region-close.php';

/** This action is documented in templates/404.php */
do_action( 'mvs_after_content' );

\WPMediaVerse\Core\TemplateHelpers::site_footer();
