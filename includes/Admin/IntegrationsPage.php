<?php
/**
 * Integrations admin page - WPMediaVerse companion stack.
 *
 * Registers the "Integrations" submenu under the WPMediaVerse top-level menu,
 * enqueues no extra assets (the shared mvs-admin stylesheet registered by
 * OverviewPage::enqueue_admin_assets() already fires on every wpmediaverse/*
 * screen), handles the admin-post install action, and renders the cards view.
 *
 * @package WPMediaVerse\Admin
 */

namespace WPMediaVerse\Admin;

use WPMediaVerse\Integrations\Companions\CompanionRegistry;
use WPMediaVerse\Integrations\Companions\CompanionInstaller;

defined( 'ABSPATH' ) || exit;

class IntegrationsPage {

	/**
	 * Page slug - used as the ?page= value and for screen-id matching.
	 */
	const PAGE_SLUG = 'mvs-integrations';

	/**
	 * The Free vs Pro page slug.
	 */
	const COMPARE_SLUG = 'mvs-free-vs-pro';

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_submenu' ), 99 );
		add_action( 'admin_menu', array( $this, 'register_free_vs_pro' ), 100 );
		add_action( 'admin_post_wpmediaverse_install_companion', array( $this, 'handle_install_companion' ) );
	}

	/**
	 * Register the Add-ons page: the plugins and themes that work with MediaVerse.
	 */
	public function register_submenu(): void {
		add_submenu_page(
			'wpmediaverse',
			__( 'Add-ons', 'wpmediaverse' ),
			__( 'Add-ons', 'wpmediaverse' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Free vs Pro, last in the menu. With Pro on there is nothing left to compare.
	 */
	public function register_free_vs_pro(): void {
		if ( \WPMediaVerse\Core\Plugin::is_pro_active() ) {
			return;
		}
		add_submenu_page(
			'wpmediaverse',
			__( 'Free vs Pro', 'wpmediaverse' ),
			__( 'Free vs Pro', 'wpmediaverse' ),
			'manage_options',
			self::COMPARE_SLUG,
			array( $this, 'render_free_vs_pro' )
		);
	}

	/**
	 * Render the Free vs Pro page.
	 */
	public function render_free_vs_pro(): void {
		echo '<div class="wrap wpmediaverse-admin">';
		$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
			array(
				'title'       => __( 'Free vs Pro', 'wpmediaverse' ),
				'icon'        => 'sparkles',
				'description' => __( 'What you have today, and what Pro adds.', 'wpmediaverse' ),
			)
		);
		echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
		ProductPages::render_free_vs_pro( 'https://wbcomdesigns.com/downloads/mediaverse-pro/' );
		echo '</div>';
	}

	/**
	 * Compact companion summary for the Overview screen.
	 *
	 * One line per companion with its status, and a link to the full page.
	 * Deliberately no install buttons: installing happens on the Integrations
	 * page, which explains what each companion adds.
	 */
	public static function render_overview_card(): void {
		?>
		<div class="mvs-admin-widget mvs-widget-spaced">
			<div class="mvs-widget-header">
				<h2><?php esc_html_e( 'Add-ons', 'wpmediaverse' ); ?></h2>
			</div>
			<div class="mvs-widget-body">
				<ul class="mvs-status-list">
					<?php foreach ( CompanionRegistry::all() as $slug => $companion ) : ?>
						<?php
						$status = CompanionRegistry::status( $slug );
						if ( 'active' === $status ) {
							$status_class = 'mvs-status-ok';
							$status_label = empty( $companion['unlocks'] ) ? __( 'Active', 'wpmediaverse' ) : __( 'Connected', 'wpmediaverse' );
						} elseif ( 'installed_inactive' === $status ) {
							$status_class = 'mvs-status-warn';
							$status_label = __( 'Installed, not active', 'wpmediaverse' );
						} else {
							$status_class = '';
							$status_label = __( 'Not installed', 'wpmediaverse' );
						}
						?>
						<li>
							<span class="mvs-status-label"><?php echo esc_html( (string) ( $companion['label'] ?? $slug ) ); ?></span>
							<span class="mvs-status-value <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_label ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="mvs-widget-footer">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>">
					<?php esc_html_e( 'See all add-ons and themes', 'wpmediaverse' ); ?> &rarr;
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the integrations page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpmediaverse' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect-back status flags, no state change.
		$install_state = isset( $_GET['mvs_install'] ) ? sanitize_key( wp_unslash( $_GET['mvs_install'] ) ) : '';
		$install_msg   = isset( $_GET['mvs_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['mvs_msg'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap wpmediaverse-admin mvs-integrations-page">

			<?php
			$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
				array(
					'title'       => __( 'Add-ons', 'wpmediaverse' ),
					'icon'        => 'blocks',
					'description' => __( 'Plugins and themes that work with MediaVerse. Each one also works on its own.', 'wpmediaverse' ),
				)
			);
			echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
			?>

			<?php if ( 'ok' === $install_state ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Integration installed and activated.', 'wpmediaverse' ); ?></p>
				</div>
			<?php elseif ( 'error' === $install_state && '' !== $install_msg ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( $install_msg ); ?></p>
				</div>
			<?php endif; ?>

			<?php ProductPages::render_addons(); ?>
		</div>
		<?php
	}

	/**
	 * admin-post handler: install (or activate) a companion from the Integrations
	 * page. Caps + nonce gate every call; redirects back to the page with a status
	 * that the render method surfaces as an admin notice.
	 */
	public function handle_install_companion(): void {
		$slug = isset( $_POST['companion'] ) ? sanitize_key( wp_unslash( $_POST['companion'] ) ) : '';
		$tier = isset( $_POST['tier'] ) && 'pro' === $_POST['tier'] ? 'pro' : 'free';

		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to install plugins.', 'wpmediaverse' ), 403 );
		}
		check_admin_referer( 'wpmediaverse_install_companion_' . $slug );

		$license = isset( $_POST['license'] ) ? sanitize_text_field( wp_unslash( $_POST['license'] ) ) : '';
		$result  = CompanionInstaller::install( $slug, $tier, $license );

		$args = array( 'page' => self::PAGE_SLUG );
		if ( is_wp_error( $result ) ) {
			$args['mvs_install'] = 'error';
			$args['mvs_msg']     = rawurlencode( $result->get_error_message() );
		} else {
			$args['mvs_install'] = 'ok';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
