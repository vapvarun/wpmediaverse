<?php
/**
 * The two product pages every Wbcom plugin shares: Free vs Pro, and Add-ons.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin;

use WPMediaVerse\Integrations\Companions\CompanionRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Same markup and wording in every plugin; only the prefix and the rows differ.
 */
final class ProductPages {

	/** Line icons for the use cases (Lucide outlines, 24x24). */
	private const ICONS = array(
		'trophy' => 'M6 9H4a2 2 0 0 1-2-2V5h4 M18 9h2a2 2 0 0 0 2-2V5h-4 M6 3h12v7a6 6 0 0 1-12 0z M12 16v5 M8 21h8',
		'image'  => 'M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z M21 15l-5-5L5 21 M8.5 7a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3z',
		'folder' => 'M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8l-2-3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2z',
		'cloud'  => 'M17.5 19H9a7 7 0 1 1 6.7-9h1.8a4.5 4.5 0 1 1 0 9z',
		'chart'  => 'M3 3v18h18 M8 17V9 M13 17V5 M18 17v-4',
		'shield' => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z M9 12l2 2 4-4',
	);

	/**
	 * The Free vs Pro page: one next step that fits this site, what Pro is for, then every feature.
	 *
	 * @param string $buy_url Where Pro is sold.
	 * @return void
	 */
	public static function render_free_vs_pro( string $buy_url ): void {
		$page     = require __DIR__ . '/free-vs-pro.php';
		$pro      = $page['pro'];
		$activate = CollectionOffer::activate_pro_url();
		?>
		<div class="mvs-pages">
			<div class="mvs-pages__intro">
				<p>
					<?php
					/* translators: %s: Pro product name. */
					echo esc_html( '' !== $activate ? sprintf( __( '%s is installed but not active. Activate it to use everything on this page.', 'wpmediaverse' ), $pro ) : $page['intro'] );
					?>
				</p>
				<?php if ( '' !== $activate ) : ?>
					<?php /* translators: %s: Pro product name. */ ?>
					<a class="mvs-pages__button" href="<?php echo esc_url( $activate ); ?>"><?php echo esc_html( sprintf( __( 'Activate %s', 'wpmediaverse' ), $pro ) ); ?></a>
				<?php else : ?>
					<?php /* translators: %s: Pro product name. */ ?>
					<a class="mvs-pages__button" href="<?php echo esc_url( $buy_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Upgrade to %s', 'wpmediaverse' ), $pro ) ); ?></a>
				<?php endif; ?>
			</div>
			<?php
			if ( '' === $activate ) {
				CollectionOffer::render_pro_sale_line();
			}
			?>
			<?php /* translators: %s: Pro product name. */ ?>
			<h2 class="mvs-pages__group"><?php echo esc_html( sprintf( __( 'What you can do with %s', 'wpmediaverse' ), $pro ) ); ?></h2>
			<div class="mvs-pages__grid">
				<?php foreach ( $page['uses'] as list( $icon, $use, $text ) ) : ?>
					<div class="mvs-pages__card">
						<span class="mvs-pages__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?php echo esc_attr( self::ICONS[ $icon ] ); ?>" /></svg></span>
						<h3><?php echo esc_html( $use ); ?></h3>
						<p><?php echo esc_html( $text ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>

			<h2 class="mvs-pages__group"><?php esc_html_e( 'Every feature, and what it does for you', 'wpmediaverse' ); ?></h2>
			<div class="mvs-pages__panel">
				<table class="mvs-pages__table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Feature', 'wpmediaverse' ); ?></th>
							<th scope="col" class="mvs-pages__mark"><?php echo esc_html_x( 'Free', 'plugin edition, not a price', 'wpmediaverse' ); ?></th>
							<th scope="col" class="mvs-pages__mark"><?php esc_html_e( 'Pro', 'wpmediaverse' ); ?></th>
						</tr>
					</thead>
					<?php foreach ( $page['groups'] as list( $group, $rows ) ) : ?>
						<tbody>
							<tr><th scope="rowgroup" colspan="3" class="mvs-pages__group-row"><?php echo esc_html( $group ); ?></th></tr>
							<?php foreach ( $rows as $row ) : ?>
								<tr<?php echo isset( $row[3] ) ? ' id="' . esc_attr( $row[3] ) . '"' : ''; ?>>
									<th scope="row"><strong><?php echo esc_html( $row[0] ); ?></strong><span class="mvs-pages__desc"><?php echo esc_html( $row[1] ); ?></span></th>
									<td class="mvs-pages__mark"><?php self::render_mark( $row[2] ); ?></td>
									<td class="mvs-pages__mark"><?php self::render_mark( true ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					<?php endforeach; ?>
				</table>
			</div>
			<p class="mvs-pages__foot">
				<?php if ( '' === $activate ) : ?>
					<?php
					printf(
						/* translators: %s: link to the customer's account, "your account". */
						esc_html__( 'Already bought it? Download it from %s and upload it under Plugins > Add Plugin.', 'wpmediaverse' ),
						'<a href="https://wbcomdesigns.com/my-account/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'your account', 'wpmediaverse' ) . '</a>'
					);
					?>
				<?php endif; ?>
				<a href="<?php echo esc_url( $page['docs'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the docs', 'wpmediaverse' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * A tick or a dash, with words for screen readers.
	 *
	 * @param bool $included Whether the plan has the feature.
	 * @return void
	 */
	private static function render_mark( bool $included ): void {
		if ( $included ) {
			echo '<svg class="mvs-pages__tick" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text">' . esc_html__( 'Included', 'wpmediaverse' ) . '</span>';
			return;
		}
		echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'wpmediaverse' ) . '</span>';
	}

	/**
	 * The Add-ons page: the Collection card, then what this site already has, then what it can add.
	 *
	 * @param bool $offer Whether to show the Collection card.
	 * @return void
	 */
	public static function render_addons( bool $offer = true ): void {
		$groups = array(
			'here' => array(),
			'add'  => array(),
		);
		foreach ( CompanionRegistry::all() as $slug => $item ) {
			$item['status'] = CompanionRegistry::status( (string) $slug );
			$groups[ 'not_installed' === $item['status'] ? 'add' : 'here' ][ $slug ] = $item;
		}
		$titles = array(
			'here' => __( 'On this site', 'wpmediaverse' ),
			'add'  => __( 'Add to your site', 'wpmediaverse' ),
		);

		echo '<div class="mvs-pages">';
		if ( $offer ) {
			CollectionOffer::render_card();
		}
		foreach ( array_filter( $groups ) as $key => $items ) {
			echo '<h2 class="mvs-pages__group">' . esc_html( $titles[ $key ] ) . '</h2><div class="mvs-pages__grid">';
			foreach ( $items as $slug => $item ) {
				self::render_addon( (string) $slug, $item );
			}
			echo '</div>';
		}
		if ( $offer ) {
			self::render_themes();
		}
		echo '</div>';
	}

	/**
	 * Our three themes: the one in use, or how to get it.
	 *
	 * @return void
	 */
	private static function render_themes(): void {
		$themes = array(
			'buddyx'      => array( 'BuddyX', __( 'Free community theme. Our plugins follow its colors and its dark mode.', 'wpmediaverse' ), 'https://wbcomdesigns.com/downloads/buddyx-theme/' ),
			'buddyx-pro'  => array( 'BuddyX Pro', __( 'Everything in BuddyX, with more header, layout and color choices.', 'wpmediaverse' ), 'https://wbcomdesigns.com/downloads/buddyx-pro-theme/' ),
			'reign-theme' => array( 'Reign', __( 'Premium community theme with ready-made designs you can start from.', 'wpmediaverse' ), 'https://wbcomdesigns.com/downloads/reign-theme/' ),
		);
		echo '<h2 class="mvs-pages__group">' . esc_html__( 'Recommended themes', 'wpmediaverse' ) . '</h2><div class="mvs-pages__grid">';
		foreach ( $themes as $slug => list( $name, $why, $store ) ) {
			$active = get_template() === $slug;
			$here   = $active || wp_get_theme( $slug )->exists();
			$badge  = 'buddyx' === $slug ? __( 'Free', 'wpmediaverse' ) : __( 'Premium', 'wpmediaverse' );
			if ( $here ) {
				$badge = $active ? __( 'Active', 'wpmediaverse' ) : __( 'Installed, not active', 'wpmediaverse' );
			}
			?>
			<div class="mvs-pages__card">
				<div class="mvs-pages__head">
					<img src="<?php echo esc_url( MVS_PLUGIN_URL . 'assets/img/companions/' . ( 'reign-theme' === $slug ? $slug : 'buddyx' ) . '.svg' ); ?>" alt="" width="40" height="40" loading="lazy" />
					<h3><?php echo esc_html( $name ); ?></h3>
					<span class="mvs-pages__badge is-<?php echo $active ? 'active' : ( $here ? 'installed_inactive' : 'not_installed' ); ?>"><?php echo esc_html( $badge ); ?></span>
				</div>
				<p><?php echo esc_html( $why ); ?></p>
				<div class="mvs-pages__actions">
					<?php if ( $active && current_user_can( 'customize' ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'customize.php' ) ); ?>"><?php esc_html_e( 'Customize', 'wpmediaverse' ); ?></a>
					<?php elseif ( $here && current_user_can( 'switch_themes' ) ) : ?>
						<a class="mvs-pages__button" href="<?php echo esc_url( admin_url( 'themes.php?theme=' . $slug ) ); ?>"><?php esc_html_e( 'Preview and activate', 'wpmediaverse' ); ?></a>
					<?php elseif ( 'buddyx' === $slug && current_user_can( 'install_themes' ) ) : ?>
						<a class="mvs-pages__button" href="<?php echo esc_url( admin_url( 'theme-install.php?theme=buddyx' ) ); ?>"><?php esc_html_e( 'Install free', 'wpmediaverse' ); ?></a>
					<?php endif; ?>
					<a href="<?php echo esc_url( $store ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'wpmediaverse' ); ?><span class="screen-reader-text"> <?php echo esc_html( $name ); ?></span></a>
				</div>
			</div>
			<?php
		}
		echo '</div>';
	}

	/**
	 * One plugin card: what it is, whether it is here, and the one thing to do next.
	 *
	 * @param string               $slug Plugin slug.
	 * @param array<string, mixed> $item Registry entry plus its 'status'.
	 * @return void
	 */
	private static function render_addon( string $slug, array $item ): void {
		$badges  = array(
			// Only an entry that says what it adds is really connected; the others just run on the same site.
			'active'             => empty( $item['unlocks'] ) ? __( 'Active', 'wpmediaverse' ) : __( 'Connected', 'wpmediaverse' ),
			'installed_inactive' => __( 'Installed, not active', 'wpmediaverse' ),
			'not_installed'      => __( 'Not installed', 'wpmediaverse' ),
		);
		$status  = (string) $item['status'];
		$label   = (string) ( $item['label'] ?? $slug );
		$store   = (string) ( $item['store_url'] ?? '' );
		$unlocks = (string) ( $item['unlocks'] ?? '' );
		$adds    = '' !== $unlocks ? $unlocks : (string) ( $item['with_pro'] ?? '' );
		// Each of our plugins opens on the page named after its folder; Listora drops the prefix.
		$screen = 'active' === $status ? menu_page_url( (string) ( $item['screen'] ?? ( 'wb-listora' === $slug ? 'listora' : $slug ) ), false ) : '';
		// Without a store key there is nothing to install from: the store page has the free download.
		$get_it = 'not_installed' === $status && empty( $item['free']['key'] );
		?>
		<div class="mvs-pages__card">
			<div class="mvs-pages__head">
				<img src="<?php echo esc_url( MVS_PLUGIN_URL . 'assets/img/companions/' . sanitize_file_name( (string) ( $item['logo'] ?? $slug ) ) . '.svg' ); ?>" alt="" width="40" height="40" loading="lazy" />
				<h3><?php echo esc_html( $label ); ?></h3>
				<span class="mvs-pages__badge is-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $badges[ $status ] ); ?></span>
			</div>
			<p><?php echo esc_html( (string) ( $item['why'] ?? '' ) ); ?></p>
			<?php if ( '' !== $adds ) : ?>
				<p class="mvs-pages__unlocks<?php echo 'active' === $status && '' !== $unlocks ? ' is-active' : ''; ?>"><?php echo esc_html( $adds ); ?></p>
			<?php endif; ?>
			<div class="mvs-pages__actions">
				<?php if ( 'active' !== $status && ! $get_it && current_user_can( 'install_plugins' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="wpmediaverse_install_companion">
						<input type="hidden" name="companion" value="<?php echo esc_attr( $slug ); ?>">
						<?php wp_nonce_field( 'wpmediaverse_install_companion_' . $slug, '_wpnonce', true ); ?>
						<button type="submit" class="mvs-pages__button"><?php echo 'installed_inactive' === $status ? esc_html__( 'Activate', 'wpmediaverse' ) : esc_html__( 'Install free', 'wpmediaverse' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></button>
					</form>
				<?php endif; ?>
				<?php if ( '' !== $screen ) : ?>
					<a href="<?php echo esc_url( $screen ); ?>"><?php esc_html_e( 'Open', 'wpmediaverse' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></a>
				<?php endif; ?>
				<?php if ( '' !== $store ) : ?>
					<a<?php echo $get_it ? ' class="mvs-pages__button"' : ''; ?> href="<?php echo esc_url( $store ); ?>" target="_blank" rel="noopener noreferrer"><?php echo $get_it ? esc_html__( 'Get it free', 'wpmediaverse' ) : esc_html__( 'Learn more', 'wpmediaverse' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
