<?php
/**
 * Profile REST controller.
 *
 * Endpoints for editing own profile and managing avatar.
 * Works standalone — no BuddyPress dependency.
 *
 * @package    WPMediaVerse
 * @subpackage REST
 * @since      1.1.0
 */

namespace WPMediaVerse\REST\Controller;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPMediaVerse\Services\ProfileService;

/**
 * REST controller for profile management.
 */
class ProfileController extends WP_REST_Controller {

	/**
	 * @var string
	 */
	protected $namespace = 'mvs/v1';

	/**
	 * @var ProfileService
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param ProfileService $service Profile service.
	 */
	public function __construct( ProfileService $service ) {
		$this->service = $service;
	}

	/**
	 * Register routes.
	 *
	 * @since 1.1.0
	 */
	public function register_routes(): void {
		// GET /me/profile — get own profile.
		// PUT /me/profile — update own profile fields.
		register_rest_route(
			$this->namespace,
			'/me/profile',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_profile' ),
					'permission_callback' => array( $this, 'check_logged_in' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_profile' ),
					'permission_callback' => array( $this, 'check_logged_in' ),
					'args'                => array(
						'first_name'    => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'last_name'     => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'display_name'  => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'description'   => array(
							// Cleaned once, where it is stored (ProfileService), so a typed "<" is not encoded twice.
							'type' => 'string',
						),
						'dm_access'     => array(
							'type'              => 'string',
							'enum'              => ProfileService::META_VALUES['dm_access'],
							'sanitize_callback' => 'sanitize_key',
						),
						'online_status' => array(
							'type'              => 'string',
							'enum'              => ProfileService::META_VALUES['online_status'],
							'sanitize_callback' => 'sanitize_key',
						),
						'email_activity' => array(
							'type'              => 'string',
							'enum'              => ProfileService::META_VALUES['email_activity'],
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		// POST /me/avatar — upload custom avatar.
		register_rest_route(
			$this->namespace,
			'/me/avatar',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_avatar' ),
					'permission_callback' => array( $this, 'check_logged_in' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_avatar' ),
					'permission_callback' => array( $this, 'check_logged_in' ),
				),
			)
		);

		// POST /me/onboarding/complete — mark first-session onboarding done.
		register_rest_route(
			$this->namespace,
			'/me/onboarding/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_onboarding' ),
				'permission_callback' => array( $this, 'check_logged_in' ),
			)
		);
	}

	/**
	 * POST /me/onboarding/complete — flag the viewer as onboarded.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function complete_onboarding( $request ) {
		unset( $request );
		update_user_meta( get_current_user_id(), 'mvs_onboarded', 1 );
		return rest_ensure_response( array( 'onboarded' => true ) );
	}

	/**
	 * Permission check: user must be logged in.
	 *
	 * @return bool|WP_Error
	 */
	public function check_logged_in() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'mvs_unauthorized', __( 'You must be logged in.', 'wpmediaverse' ), array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Get own profile.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_profile( $request ) {
		$profile = $this->service->get_profile( get_current_user_id() );

		if ( ! $profile ) {
			return new WP_Error( 'mvs_profile_error', __( 'Could not load profile.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}

		// Surface onboarding state so the app shows the activation flow only once.
		if ( is_array( $profile ) ) {
			$profile['onboarded'] = (bool) get_user_meta( get_current_user_id(), 'mvs_onboarded', true );
			// Whether this member may start a group (filter mvs_can_create_group, e.g. a membership plan): the app
			// hides New group when not, as the website does with canCreateGroup.
			$profile['can_create_group'] = \WPMediaVerse\Messaging\MessagingController::can_create_group( get_current_user_id() );
		}

		return rest_ensure_response( $profile );
	}

	/**
	 * Update own profile fields.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_profile( $request ) {
		$user_id = get_current_user_id();
		$fields  = array();

		$accepted = array_merge( ProfileService::ALLOWED_FIELDS, array_keys( ProfileService::META_FIELDS ) );
		foreach ( $accepted as $field ) {
			$value = $request->get_param( $field );
			if ( null !== $value ) {
				$fields[ $field ] = $value;
			}
		}

		if ( empty( $fields ) ) {
			return new WP_Error( 'mvs_no_fields', __( 'No fields to update.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$result = $this->service->update_profile( $user_id, $fields );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Return updated profile.
		$profile = $this->service->get_profile( $user_id );

		return rest_ensure_response( $profile );
	}

	/**
	 * Upload a custom avatar.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_avatar( $request ) {
		$files = $request->get_file_params();

		$mvs_refusal = \WPMediaVerse\Services\UploadService::reject_upload_error( $files['avatar'] ?? null );
		if ( $mvs_refusal && 'mvs_no_file' === $mvs_refusal->get_error_code() ) {
			return new WP_Error( 'mvs_no_file', __( 'No avatar file uploaded. Send as "avatar" field.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		$user_id = get_current_user_id();
		$result  = $this->service->upload_avatar( $user_id, $files['avatar'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'avatar_id'  => $result,
				'avatar_url' => $this->service->get_custom_avatar_url( $user_id, 150 ),
			)
		);
	}

	/**
	 * Delete custom avatar (revert to Gravatar).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_avatar( $request ) {
		$user_id = get_current_user_id();
		$deleted = $this->service->delete_avatar( $user_id );

		if ( ! $deleted ) {
			return new WP_Error( 'mvs_no_avatar', __( 'No custom avatar to delete.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response(
			array(
				'deleted'    => true,
				'avatar_url' => get_avatar_url( $user_id, array( 'size' => 150 ) ),
			)
		);
	}
}
