<?php
/**
 * Member-initiated account deletion over REST.
 *
 * @package WPMediaVerse
 * @since   2.1.0
 */

namespace WPMediaVerse\REST\Controller;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPMediaVerse\Services\AccountDeletionService;

/**
 * A member deletes their own account (Account Deletion Standard).
 *
 * `POST /account/delete` with `password` starts the 7-day wait (200 scheduled, 403 mvs_bad_password, 429); with
 * `method=email` core emails its privacy confirmation link, which starts it when opened (200 pending, 429).
 * `GET /account/delete` says where it stands; `POST /account/delete/cancel` takes it back. A legacy `confirm`
 * field is ignored.
 * `DELETE /me` and `GET|DELETE /me/deletion` are the same calls under their 2.1 names, for apps already installed.
 * The rules live in AccountDeletionService; this class only maps HTTP onto it.
 */
class AccountController {

	/**
	 * Namespace.
	 *
	 * @var string
	 */
	protected string $namespace = 'mvs/v1';

	/**
	 * Deletion service.
	 *
	 * @var AccountDeletionService
	 */
	private AccountDeletionService $service;

	/**
	 * Constructor.
	 *
	 * @param AccountDeletionService $service Deletion service.
	 */
	public function __construct( AccountDeletionService $service ) {
		$this->service = $service;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$auth = array( $this, 'auth_check' );
		register_rest_route(
			$this->namespace,
			'/account/delete',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'delete_account' ),
					'permission_callback' => $auth,
					'args'                => $this->password_arg(),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => $auth,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/account/delete/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_deletion' ),
				'permission_callback' => $auth,
			)
		);

		// The 2.1 names, kept for apps already installed: the same calls.
		register_rest_route(
			$this->namespace,
			'/me',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_account' ),
				'permission_callback' => $auth,
				'args'                => $this->password_arg(),
			)
		);
		register_rest_route(
			$this->namespace,
			'/me/deletion',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel_deletion' ),
					'permission_callback' => $auth,
				),
			)
		);
	}

	/**
	 * Only a signed-in member may act on their own account.
	 *
	 * @return bool
	 */
	public function auth_check(): bool {
		return is_user_logged_in();
	}

	/**
	 * The account password the final confirm asks for.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function password_arg(): array {
		return array(
			'password' => array(
				'type'        => 'string',
				'description' => __( 'The account password.', 'wpmediaverse' ),
			),
			'method'   => array(
				'type'        => 'string',
				'enum'        => array( 'password', 'email' ),
				'default'     => 'password',
				'description' => __( 'email: for a member who does not know a password, core emails a confirmation link instead.', 'wpmediaverse' ),
			),
		);
	}

	/**
	 * Start the wait with the account password, or (method=email) have core email its confirmation link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error 200 with the status: scheduled, or pending for the email.
	 */
	public function delete_account( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		$result  = 'email' === $request->get_param( 'method' )
			? $this->service->send_link( $user_id )
			: $this->service->request( $user_id, (string) $request->get_param( 'password' ) );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * Where the member's deletion stands: active, scheduled (with the date and Cancel) or deleting.
	 *
	 * @return WP_REST_Response
	 */
	public function get_status(): WP_REST_Response {
		return new WP_REST_Response( $this->service->status( get_current_user_id() ), 200 );
	}

	/**
	 * Cancel a pending deletion: the account works again at once.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel_deletion() {
		$result = $this->service->cancel( get_current_user_id() );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}
}
