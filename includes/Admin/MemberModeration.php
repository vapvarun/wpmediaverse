<?php
/**
 * Suspend a member from the WordPress admin.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin;

defined( 'ABSPATH' ) || exit;

use WPMediaVerse\Services\MemberSuspension;

/**
 * The trigger for the suspension gate.
 *
 * RestGuards::deny_if_suspended() enforces `mvs_suspended` on every write, which
 * is the only thing that can stop a member holding a valid Application Password
 * (core skips the `authenticate` filter chain for those, so a login gate cannot
 * touch them). But enforcement without a trigger is a half-feature: before this,
 * nothing in the admin could set the flag, so a moderator could read a report,
 * resolve it, and still have no way to act on the person who caused it.
 *
 * Two surfaces, because moderators work in two places:
 *  - the Users list (see who is suspended, suspend/restore in one click)
 *  - the user's own profile screen (with the context to make the call)
 *
 * Suspension is reversible and deliberately not a ban: the member keeps their
 * account and their content, and can still read. They just cannot post, comment,
 * react, or message while suspended.
 *
 * @since 2.1.0
 */
class MemberModeration {

	/**
	 * Query arg used by the row action.
	 */
	const ACTION = 'mvs_suspend';

	/**
	 * Hook the admin surfaces.
	 */
	public function __construct() {
		add_action( 'show_user_profile', array( $this, 'render_field' ) );
		add_action( 'edit_user_profile', array( $this, 'render_field' ) );
		add_action( 'personal_options_update', array( $this, 'save_field' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_field' ) );

		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_column' ), 10, 3 );
		add_filter( 'user_row_actions', array( $this, 'add_row_action' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'handle_row_action' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_filter( 'views_users', array( $this, 'add_pending_view' ) );
		add_action( 'pre_get_users', array( $this, 'filter_pending_view' ) );
	}

	/**
	 * When the member's own account deletion is due, or 0.
	 *
	 * A deletion request also suspends the member, so the two states overlap;
	 * the screens show the deletion as its own state so a moderator does not
	 * "restore" someone without knowing their account is about to be deleted.
	 *
	 * @param int $user_id Member.
	 * @return int Unix timestamp, or 0.
	 */
	private function deletion_at( int $user_id ): int {
		return (int) \WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' )->scheduled_at( $user_id );
	}

	/**
	 * Row-action URL for this screen's actions.
	 *
	 * @param int    $user_id Member.
	 * @param string $action  suspend | restore | cancel_deletion.
	 * @return string
	 */
	private function action_url( int $user_id, string $action ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					self::ACTION => $action,
					'user_id'    => $user_id,
				),
				admin_url( 'users.php' )
			),
			'mvs_suspend_user_' . $user_id
		);
	}

	/**
	 * Render the suspend checkbox on the profile screen.
	 *
	 * @param \WP_User $user The user being edited.
	 */
	public function render_field( $user ): void {
		if ( ! MemberSuspension::can_suspend( (int) $user->ID ) ) {
			return;
		}

		$suspended = MemberSuspension::is_suspended( (int) $user->ID );
		?>
		<h2><?php esc_html_e( 'MediaVerse Moderation', 'wpmediaverse' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Suspend member', 'wpmediaverse' ); ?></th>
				<td>
					<?php wp_nonce_field( 'mvs_suspend_user_' . (int) $user->ID, 'mvs_suspend_nonce' ); ?>
					<label>
						<input type="checkbox" name="mvs_suspended" value="1" <?php checked( $suspended ); ?> />
						<?php esc_html_e( 'Suspended', 'wpmediaverse' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'A suspended member cannot upload, comment, react, or send messages, on the website or in the app. They keep their account and content, and can still browse. This is reversible.', 'wpmediaverse' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mvs_storage_limit_mb"><?php esc_html_e( 'Storage limit for this member (MB)', 'wpmediaverse' ); ?></label></th>
				<td>
					<?php $mvs_own_limit = get_user_meta( (int) $user->ID, \WPMediaVerse\Services\StorageLimitService::USER_META, true ); ?>
					<input type="number" min="0" id="mvs_storage_limit_mb" name="mvs_storage_limit_mb" class="small-text" value="<?php echo esc_attr( (string) $mvs_own_limit ); ?>" />
					<p class="description">
						<?php
						$mvs_used = \WPMediaVerse\Core\Plugin::container()->get( 'storage_limit' )->used_bytes( (int) $user->ID );
						/* translators: %s: storage the member uses now, e.g. "48 MB". */
						echo esc_html( sprintf( __( 'Leave blank to use the site limit, or 0 for no limit. Using %s now.', 'wpmediaverse' ), size_format( $mvs_used ? $mvs_used : 0, 1 ) ) );
						?>
					</p>
				</td>
			</tr>
			<?php $mvs_deletion_at = $this->deletion_at( (int) $user->ID ); ?>
			<?php if ( $mvs_deletion_at ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Account deletion', 'wpmediaverse' ); ?></th>
					<td>
						<strong>
							<?php
							/* translators: %s: date */
							echo esc_html( sprintf( __( 'Deletion scheduled for %s', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $mvs_deletion_at ) ) );
							?>
						</strong>
						<a href="<?php echo esc_url( $this->action_url( (int) $user->ID, 'cancel_deletion' ) ); ?>"><?php esc_html_e( 'Cancel deletion', 'wpmediaverse' ); ?></a>
						<p class="description"><?php esc_html_e( 'The member asked to delete their account. It is paused until then: they cannot post, and others cannot see them or their media.', 'wpmediaverse' ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * Save the suspend checkbox.
	 *
	 * @param int $user_id Member being saved.
	 */
	public function save_field( $user_id ): void {
		$user_id = (int) $user_id;

		if ( ! MemberSuspension::can_suspend( $user_id ) ) {
			return;
		}

		if ( ! isset( $_POST['mvs_suspend_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['mvs_suspend_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'mvs_suspend_user_' . $user_id ) ) {
			return;
		}

		MemberSuspension::set( $user_id, isset( $_POST['mvs_suspended'] ) );

		// Per-member storage limit: blank = the site limit, 0 = no limit.
		$mvs_limit = isset( $_POST['mvs_storage_limit_mb'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['mvs_storage_limit_mb'] ) ) ) : '';
		if ( '' === $mvs_limit || ! is_numeric( $mvs_limit ) ) {
			delete_user_meta( $user_id, \WPMediaVerse\Services\StorageLimitService::USER_META );
		} else {
			update_user_meta( $user_id, \WPMediaVerse\Services\StorageLimitService::USER_META, absint( $mvs_limit ) );
		}
	}

	/**
	 * "Deletion pending (N)" on the Users screen: the members waiting for their own deletion, soonest first,
	 * paged like every Users view, each with Cancel in its MediaVerse column.
	 *
	 * @param array<string, string> $views Views.
	 * @return array<string, string>
	 */
	public function add_pending_view( $views ): array {
		$count = count( \WPMediaVerse\Services\AccountDeletionService::paused_ids() );
		if ( ! $count ) {
			return (array) $views;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only list filter.
		$current                  = isset( $_GET['mvs_deletion'] ) && 'pending' === $_GET['mvs_deletion'];
		$views['mvs_pending_del'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( 'mvs_deletion', 'pending', admin_url( 'users.php' ) ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Deletion pending', 'wpmediaverse' ),
			esc_html( number_format_i18n( $count ) )
		);
		return (array) $views;
	}

	/**
	 * Narrow the Users screen to that view.
	 *
	 * @param \WP_User_Query $query Query.
	 */
	public function filter_pending_view( $query ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only list filter.
		if ( ! is_admin() || ! isset( $_GET['mvs_deletion'] ) || 'pending' !== $_GET['mvs_deletion'] || 'users' !== ( get_current_screen()->id ?? '' ) ) {
			return;
		}
		global $wpdb;
		$query->set( 'meta_key', $wpdb->get_blog_prefix() . \WPMediaVerse\Services\AccountDeletionService::PAUSE_OPTION ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed meta_key.
		$query->set( 'orderby', 'meta_value_num' );
		$query->set( 'order', 'ASC' );
	}

	/**
	 * Cancel a pending account deletion (clears its suspension too).
	 *
	 * @param int $user_id Member.
	 * @return bool True when a deletion was pending and is now cancelled.
	 */
	private function cancel_deletion( int $user_id ): bool {
		if ( ! $this->deletion_at( $user_id ) ) {
			return false;
		}
		return ! is_wp_error( \WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' )->cancel( $user_id ) );
	}

	/**
	 * Add a Status column to the Users list.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_column( $columns ): array {
		$columns = (array) $columns;

		$columns['mvs_status'] = __( 'MediaVerse', 'wpmediaverse' );

		return $columns;
	}

	/**
	 * Render the Status column.
	 *
	 * @param string $output      Existing output.
	 * @param string $column_name Column key.
	 * @param int    $user_id     Member.
	 * @return string
	 */
	public function render_column( $output, $column_name, $user_id ): string {
		if ( 'mvs_status' !== $column_name ) {
			return (string) $output;
		}

		// This renders inside WordPress's core Users list table, where the
		// plugin's admin stylesheet (and its design tokens) is not enqueued, so we
		// lean on core-native semantics instead of inline colour: plain text for
		// Active, bold for the state that matters. The red destructive cue lives on
		// the row action below via core's own `submitdelete` class.
		$deletion_at = $this->deletion_at( (int) $user_id );
		if ( $deletion_at ) {
			$cancel = MemberSuspension::can_suspend( (int) $user_id )
				? ' <a href="' . esc_url( $this->action_url( (int) $user_id, 'cancel_deletion' ) ) . '">' . esc_html__( 'Cancel', 'wpmediaverse' ) . '</a>'
				: '';
			return '<strong>' . esc_html(
				/* translators: %s: date */
				sprintf( __( 'Deletion scheduled for %s', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $deletion_at ) )
			) . '</strong>' . $cancel;
		}

		if ( ! MemberSuspension::is_suspended( (int) $user_id ) ) {
			return esc_html__( 'Active', 'wpmediaverse' );
		}

		return '<strong>' . esc_html__( 'Suspended', 'wpmediaverse' ) . '</strong>';
	}

	/**
	 * Add a suspend/restore row action.
	 *
	 * @param array    $actions Row actions.
	 * @param \WP_User $user    The row's user.
	 * @return array
	 */
	public function add_row_action( $actions, $user ): array {
		$actions = (array) $actions;
		$user_id = (int) $user->ID;

		if ( ! MemberSuspension::can_suspend( $user_id ) ) {
			return $actions;
		}

		$suspended = MemberSuspension::is_suspended( $user_id );

		$url = $this->action_url( $user_id, $suspended ? 'restore' : 'suspend' );

		// Suspend is destructive → core's `submitdelete` class (renders red, the
		// WP convention for a row's destructive action). Restore is a plain link
		// (default admin-link blue). No inline colour, no hardcoded hex.
		$actions['mvs_suspend'] = sprintf(
			'<a href="%s"%s>%s</a>',
			esc_url( $url ),
			$suspended ? '' : ' class="submitdelete"',
			$suspended ? esc_html__( 'Restore', 'wpmediaverse' ) : esc_html__( 'Suspend', 'wpmediaverse' )
		);

		return $actions;
	}

	/**
	 * Handle the suspend/restore row action.
	 */
	public function handle_row_action(): void {
		if ( ! isset( $_GET[ self::ACTION ], $_GET['user_id'] ) ) {
			return;
		}

		$user_id = absint( $_GET['user_id'] );

		check_admin_referer( 'mvs_suspend_user_' . $user_id );

		if ( ! MemberSuspension::can_suspend( $user_id ) ) {
			wp_die( esc_html__( 'You are not allowed to suspend this member.', 'wpmediaverse' ), 403 );
		}

		$action = sanitize_key( wp_unslash( $_GET[ self::ACTION ] ) );

		if ( 'cancel_deletion' === $action ) {
			$notice = $this->cancel_deletion( $user_id ) ? 'deletion_cancelled' : 'deletion_gone';
		} else {
			MemberSuspension::set( $user_id, 'suspend' === $action );
			$notice = 'suspend' === $action ? 'suspended' : 'restored';
		}

		wp_safe_redirect( add_query_arg( 'mvs_suspended_notice', $notice, admin_url( 'users.php' ) ) );
		exit;
	}

	/**
	 * Confirm the action to the moderator.
	 */
	public function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only, no state change.
		if ( ! isset( $_GET['mvs_suspended_notice'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only, no state change.
		$notice = sanitize_key( wp_unslash( $_GET['mvs_suspended_notice'] ) );

		$messages = array(
			'suspended'          => __( 'Member suspended. They can still browse, but cannot post, comment, react, or message - on the website or in the app.', 'wpmediaverse' ),
			'restored'           => __( 'Member restored. They can post again.', 'wpmediaverse' ),
			'deletion_cancelled' => __( 'Account deletion cancelled. The member is active again.', 'wpmediaverse' ),
			'deletion_gone'      => __( 'That account is no longer scheduled for deletion.', 'wpmediaverse' ),
		);
		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}
		$message = $messages[ $notice ];

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( $message )
		);
	}
}
