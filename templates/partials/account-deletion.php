<?php
/**
 * Delete account: the website's entry point (Account Deletion Standard).
 *
 * The warning opens first; the final confirm asks for the password (or, for a member without one, core emails its confirmation link). While the wait runs the
 * section shows the date and Cancel deletion instead. Plain forms to admin-post.php, so it works without JavaScript
 * and inside any interactive region. Shared by the profile-edit page and the dashboard's profile panel.
 *
 * @package WPMediaVerse
 * @version 2.8.3
 */

defined( 'ABSPATH' ) || exit;

$mvs_ad_user_id = get_current_user_id();
if ( $mvs_ad_user_id <= 0 || ! \WPMediaVerse\Services\AccountDeletionService::allowed() || current_user_can( 'manage_options' ) ) {
	return;
}

$mvs_ad_status = \WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' )->status( $mvs_ad_user_id );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the result of our own redirect, only shown.
$mvs_ad_result = isset( $_GET['mvs_deletion'] ) ? sanitize_key( wp_unslash( $_GET['mvs_deletion'] ) ) : '';
$mvs_ad_notes  = array(
	'cancelled'        => __( 'Your account deletion is cancelled. Your account works again.', 'wpmediaverse' ),
	'not_cancelled'    => __( 'The deletion could not be cancelled: it has already started.', 'wpmediaverse' ),
	'mvs_rate_limited' => __( 'Too many requests. Please try again later.', 'wpmediaverse' ),
	'mvs_bad_password' => __( 'That password is not right. Try again, or choose "I don\'t know my password".', 'wpmediaverse' ),
	'mvs_request_open' => __( 'The site owner is already handling a request to erase this account\'s data.', 'wpmediaverse' ),
	'link_sent'        => __( 'Check your email: open the link while signed in to confirm. Nothing changes until you do.', 'wpmediaverse' ),
);
?>
<section class="mvs-profile-edit__section mvs-account-deletion" id="mvs-account-deletion" aria-labelledby="mvs-account-deletion-title">
	<h2 class="mvs-account-deletion__title" id="mvs-account-deletion-title"><?php esc_html_e( 'Delete account', 'wpmediaverse' ); ?></h2>
	<?php if ( isset( $mvs_ad_notes[ $mvs_ad_result ] ) ) : ?>
		<p class="mvs-account-deletion__note" role="status"><?php echo esc_html( $mvs_ad_notes[ $mvs_ad_result ] ); ?></p>
	<?php endif; ?>

	<?php if ( 'active' !== $mvs_ad_status['status'] ) : ?>
		<p class="mvs-account-deletion__text"><?php echo esc_html( $mvs_ad_status['message'] ); ?></p>
		<?php if ( $mvs_ad_status['can_cancel'] ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mvs-account-deletion__form">
				<input type="hidden" name="action" value="mvs_cancel_account_deletion" />
				<?php wp_nonce_field( 'mvs_cancel_account_deletion' ); ?>
				<button type="submit" class="mvs-btn mvs-btn--primary"><?php esc_html_e( 'Cancel deletion', 'wpmediaverse' ); ?></button>
			</form>
		<?php endif; ?>
	<?php else : ?>
		<details class="mvs-account-deletion__confirm">
			<summary class="mvs-btn mvs-btn--secondary"><?php esc_html_e( 'Delete my account', 'wpmediaverse' ); ?></summary>
			<p class="mvs-account-deletion__text"><?php echo esc_html( \WPMediaVerse\Services\AccountDeletionService::notice( 0 ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mvs-account-deletion__form">
				<input type="hidden" name="action" value="mvs_request_account_deletion" />
				<?php wp_nonce_field( 'mvs_request_account_deletion' ); ?>
				<label for="mvs-account-deletion-password"><?php esc_html_e( 'Your password', 'wpmediaverse' ); ?></label>
				<input type="password" id="mvs-account-deletion-password" name="password" autocomplete="current-password" />
				<button type="submit" class="mvs-btn mvs-btn--danger"><?php esc_html_e( 'Delete my account', 'wpmediaverse' ); ?></button>
				<button type="submit" name="send_link" value="1" class="mvs-btn mvs-btn--text"><?php esc_html_e( 'I don\'t know my password', 'wpmediaverse' ); ?></button>
			</form>
		</details>
	<?php endif; ?>
</section>
