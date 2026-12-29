<?php
/**
 * REST controller for messaging.
 *
 * @package WPMediaVerse
 * @since   1.1.0
 */

namespace WPMediaVerse\Messaging;

defined( 'ABSPATH' ) || exit;

use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

class MessagingController extends WP_REST_Controller {

	/**
	 * @var string
	 */
	protected $namespace = 'mvs/v1';

	/**
	 * @var MessagingService
	 */
	private $service;

	/**
	 * @var TransportInterface
	 */
	private $transport;

	/**
	 * Constructor.
	 *
	 * @param MessagingService   $service   Messaging service.
	 * @param TransportInterface $transport Transport adapter.
	 */
	public function __construct( MessagingService $service, TransportInterface $transport ) {
		$this->service   = $service;
		$this->transport = $transport;
	}

	/**
	 * Whether a member may start a group conversation.
	 *
	 * Groups are Pro's. This is the one answer every surface reads: the "New group" entry in the chat, Pro's
	 * POST mvs-pro/v1/groups, and a host such as BuddyNext (through the filter, to apply a plan or a role).
	 *
	 * @since 2.8.0
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function can_create_group( int $user_id ): bool {
		if ( $user_id <= 0 || ! \WPMediaVerse\Core\Plugin::is_pro_active() ) {
			return false;
		}

		/**
		 * Filters whether a member may start a group conversation.
		 *
		 * Return false to hide "New group" for this member and refuse POST mvs-pro/v1/groups.
		 *
		 * @since 2.8.0
		 *
		 * @param bool $allowed Default true.
		 * @param int  $user_id Member.
		 */
		return (bool) apply_filters( 'mvs_can_create_group', true, $user_id );
	}

	/**
	 * Largest file a message attachment may be, in bytes.
	 *
	 * @since 2.6.1
	 *
	 * @return int
	 */
	public static function max_attachment_size(): int {
		/**
		 * Filter the largest file a message attachment may be, in bytes.
		 *
		 * @since 1.0.0
		 *
		 * @param int $bytes Default 10 MB.
		 */
		$bytes = (int) apply_filters( 'mvs_dm_max_upload_size', 10 * MB_IN_BYTES );

		// Never above the owner's upload limit for this member: a chat must not be a way round it.
		return min( $bytes, \WPMediaVerse\Core\SettingsHelper::get_max_upload_size( get_current_user_id() ) );
	}

	/**
	 * What a member is told when an attachment is over the limit. Shared by the
	 * server check and the browser's check before upload, so both say the same.
	 *
	 * @since 2.6.1
	 *
	 * @return string
	 */
	public static function attachment_too_large_message(): string {
		return sprintf(
			/* translators: %s: size limit, e.g. "10 MB". */
			__( 'That file is too big to send in a message. The limit is %s.', 'wpmediaverse' ),
			size_format( self::max_attachment_size() )
		);
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$this->register_conversation_routes();
		$this->register_thread_routes();
		$this->register_message_action_routes();
		$this->register_request_and_upload_routes();
	}

	/**
	 * Conversation routes: list, create, read, update and delete a conversation.
	 */
	private function register_conversation_routes(): void {
		// GET /me/conversations, and the same list at /conversations beside its POST.
		foreach ( array( '/me/conversations', '/conversations' ) as $route ) {
			register_rest_route(
				$this->namespace,
				$route,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_conversations' ),
					'permission_callback' => array( $this, 'check_auth' ),
					'args'                => array(
						'tab'      => array(
							'type'    => 'string',
							'default' => 'all',
							'enum'    => array( 'all', 'unread', 'requests', 'archived', 'channels' ),
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 50,
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
					),
				)
			);
		}

		// POST /conversations
		register_rest_route(
			$this->namespace,
			'/conversations',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_conversation' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'recipient_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'as_request'   => array(
						'type'        => 'boolean',
						'required'    => false,
						'default'     => false,
						'description' => 'Create the conversation as a pending message request (recipient must accept) instead of an active thread.',
					),
				),
			)
		);

		// GET /conversations/{id}
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_conversation' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// PATCH /conversations/{id}
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'update_conversation' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// DELETE /conversations/{id}
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_conversation' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);
	}

	/**
	 * A conversation's messages: the history, search, shared media and sending.
	 */
	private function register_thread_routes(): void {
		// GET /conversations/{id}/messages
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/messages',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_messages' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'before'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'after'    => array(
						'description' => 'Messages newer than this message id (the X-MVS-Newer-Cursor of a page).',
						'type'        => 'integer',
						'default'     => 0,
						'minimum'     => 0,
					),
					'around'   => array(
						'description' => 'A page centred on this message id, for jumping to a search hit.',
						'type'        => 'integer',
						'default'     => 0,
						'minimum'     => 0,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 30,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			)
		);

		// GET /conversations/{id}/messages/search
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/messages/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_messages' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'q'        => array(
						'type'     => 'string',
						'required' => true,
					),
					'before'   => array(
						'description' => 'Matches older than this message id (the X-MVS-Next-Cursor of the previous page).',
						'type'        => 'integer',
						'default'     => 0,
						'minimum'     => 0,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			)
		);

		// GET /conversations/{id}/media
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/media',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_conversation_media' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'before'   => array(
						'description' => 'Items older than this message id (the X-MVS-Next-Cursor of the previous page).',
						'type'        => 'integer',
						'default'     => 0,
						'minimum'     => 0,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 60,
						'minimum' => 1,
						'maximum' => 200,
					),
				),
			)
		);

		// POST /conversations/{id}/messages
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/messages',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send_message' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'content'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'message_type'  => array(
						'type'    => 'string',
						'default' => 'text',
					),
					'attachment_id' => array( 'type' => 'integer' ),
					'media_id'      => array( 'type' => 'integer' ),
					'parent_id'     => array( 'type' => 'integer' ),
					'metadata'      => array( 'type' => 'object' ),
				) + \WPMediaVerse\REST\Idempotency::args(),
			)
		);
	}

	/**
	 * What a member does with messages and threads: edit, delete, unsend, read, typing, reactions, the poll and
	 * the unread count.
	 */
	private function register_message_action_routes(): void {
		// PATCH /messages/{id} edits it; DELETE /messages/{id} deletes it for everyone, or with for=me from the caller's own view.
		register_rest_route(
			$this->namespace,
			'/messages/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'edit_message' ),
					'permission_callback' => array( $this, 'check_auth' ),
					'args'                => array(
						'content' => array(
							'description' => __( 'The new text.', 'wpmediaverse' ),
							'type'        => 'string',
							'required'    => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_message' ),
					'permission_callback' => array( $this, 'check_auth' ),
					'args'                => array(
						'for' => array(
							'description' => __( 'everyone deletes the message; me removes it from your own view only.', 'wpmediaverse' ),
							'type'        => 'string',
							'enum'        => array( 'everyone', 'me' ),
							'default'     => 'everyone',
						),
					),
				),
			)
		);

		// DELETE /messages/{id}/unsend
		register_rest_route(
			$this->namespace,
			'/messages/(?P<id>\d+)/unsend',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'unsend_message' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// POST /conversations/{id}/read
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/read',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'mark_read' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// POST /conversations/{id}/typing
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/typing',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'typing' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// POST /messages/{id}/reactions
		register_rest_route(
			$this->namespace,
			'/messages/(?P<id>\d+)/reactions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_reaction' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'emoji' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		// DELETE /messages/{id}/reactions
		register_rest_route(
			$this->namespace,
			'/messages/(?P<id>\d+)/reactions',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'remove_reaction' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// GET /messages/poll
		register_rest_route(
			$this->namespace,
			'/messages/poll',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'poll' ),
				'permission_callback' => array( $this, 'check_auth' ),
				'args'                => array(
					'since'           => array(
						'type'     => 'string',
						'required' => true,
					),
					'conversation_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		// GET /me/messages/unread-count
		register_rest_route(
			$this->namespace,
			'/me/messages/unread-count',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'unread_count' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);
	}

	/**
	 * Message requests (accept, decline) and the attachment upload.
	 */
	private function register_request_and_upload_routes(): void {
		// POST /conversations/{id}/accept
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/accept',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'accept_request' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// POST /conversations/{id}/decline
		register_rest_route(
			$this->namespace,
			'/conversations/(?P<id>\d+)/decline',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'decline_request' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);

		// POST /messages/upload — file upload for DM attachments (any logged-in user).
		register_rest_route(
			$this->namespace,
			'/messages/upload',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_attachment' ),
				'permission_callback' => array( $this, 'check_auth' ),
			)
		);
	}

	/**
	 * Permission callback: require logged-in user.
	 *
	 * @return bool|WP_Error
	 */
	public function check_auth() {
		if ( ! is_user_logged_in() ) {
			// `mvs_unauthorized` (not core's `rest_not_logged_in`): a plugin
			// should not emit codes in core's `rest_*` namespace, and every
			// other Free endpoint already returns this code for this exact
			// condition. A client should not have to special-case messaging.
			return new WP_Error(
				'mvs_unauthorized',
				__( 'You must be logged in.', 'wpmediaverse' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// Conversation endpoints
	// -------------------------------------------------------------------------

	/**
	 * GET /me/conversations
	 */
	public function list_conversations( WP_REST_Request $request ): WP_REST_Response {
		$user_id  = get_current_user_id();
		$tab      = $request->get_param( 'tab' );
		$per_page = (int) $request->get_param( 'per_page' );
		$results  = $this->service->get_conversations(
			$user_id,
			$tab,
			$per_page,
			(int) $request->get_param( 'page' )
		);

		$response = new WP_REST_Response( $results, 200 );

		// Honest pagination. A bare page with no total would leave a client
		// unable to distinguish a short page from the last page, and the mobile
		// app unable to size an infinite list
		// (big-site checklist items 1 and 4; Coding Rule 18 requires the API to
		// be fully drivable on its own).
		$total = $this->service->count_conversations( $user_id, $tab );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $per_page > 0 ? (int) ceil( $total / $per_page ) : 0 ) );

		return $response;
	}

	/**
	 * POST /conversations
	 */
	public function create_conversation( WP_REST_Request $request ): WP_REST_Response {
		$user_id      = get_current_user_id();
		$recipient_id = (int) $request->get_param( 'recipient_id' );
		$as_request   = (bool) $request->get_param( 'as_request' );

		if ( ! get_userdata( $recipient_id ) ) {
			return new WP_REST_Response(
				array(
					'error'   => 'invalid_recipient',
					'message' => $this->service->denial_message( 'invalid_recipient' ),
				),
				400
			);
		}

		// Block check: prevent DM if either user has blocked the other.
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( $container->has( 'reports' ) ) {
			$report_svc = $container->get( 'reports' );
			if ( $report_svc->is_blocked_either_way( $user_id, $recipient_id ) ) {
				return new WP_REST_Response(
					array(
						'error'   => 'blocked',
						'message' => $this->service->denial_message( 'blocked' ),
					),
					403
				);
			}
		}

		$result = $this->service->find_or_create_conversation(
			$user_id,
			$recipient_id,
			array( 'force_request' => $as_request )
		);

		if ( ! $result['conversation_id'] ) {
			// invalid_recipient answers 400, as for a recipient that does not exist above.
			$status = array(
				'rate_limited'      => 429,
				'invalid_recipient' => 400,
			)[ $result['status'] ] ?? 403;
			return new WP_REST_Response(
				array(
					'error'   => $result['status'],
					'message' => $this->service->denial_message( $result['status'] ),
				),
				$status
			);
		}

		// Return full conversation data.
		$conv = $this->service->get_conversation( $result['conversation_id'], $user_id );

		return new WP_REST_Response(
			array(
				'conversation' => $conv,
				'created'      => $result['created'],
			),
			$result['created'] ? 201 : 200
		);
	}

	/**
	 * GET /conversations/{id}
	 */
	public function get_conversation( WP_REST_Request $request ): WP_REST_Response {
		$conv = $this->service->get_conversation( (int) $request['id'], get_current_user_id() );

		if ( ! $conv ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		return new WP_REST_Response( $conv, 200 );
	}

	/**
	 * PATCH /conversations/{id}
	 */
	public function update_conversation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Verify access.
		$conv = $this->service->get_conversation( $conv_id, $user_id );
		if ( ! $conv ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$data = array();
		$json = $request->get_json_params();

		if ( isset( $json['is_muted'] ) ) {
			$data['is_muted'] = (int) (bool) $json['is_muted'];
			if ( $data['is_muted'] && isset( $json['muted_until'] ) ) {
				$data['muted_until'] = sanitize_text_field( $json['muted_until'] );
			} elseif ( ! $data['is_muted'] ) {
				$data['muted_until'] = null;
			}
		}

		if ( isset( $json['is_pinned'] ) ) {
			$data['is_pinned'] = (int) (bool) $json['is_pinned'];
		}

		if ( isset( $json['is_archived'] ) ) {
			$data['is_archived'] = (int) (bool) $json['is_archived'];
		}

		$result = $this->service->update_participant( $conv_id, $user_id, $data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_REST_Response( array( 'error' => 'update_failed' ), 400 );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * DELETE /conversations/{id}
	 */
	public function delete_conversation( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Coding Rule 20 — a refusal is never a success response. Without this,
		// a NON-PARTICIPANT got 204 from a call that updated zero rows: a silent
		// no-op wearing a success status, while every neighbouring route on the
		// same conversation answered 404. Same guard, and
		// deliberately the same 404 `not_found`, as list_messages() — a refusal
		// must not confirm that the conversation exists.
		if ( ! $this->service->get_conversation( $conv_id, $user_id ) ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$result = $this->service->leave_conversation( $conv_id, $user_id );

		if ( ! $result ) {
			return new WP_REST_Response( array( 'error' => 'delete_failed' ), 400 );
		}

		return new WP_REST_Response( null, 204 );
	}

	// -------------------------------------------------------------------------
	// Message endpoints
	// -------------------------------------------------------------------------

	/**
	 * GET /conversations/{id}/messages
	 */
	public function list_messages( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Verify access.
		$conv = $this->service->get_conversation( $conv_id, $user_id );
		if ( ! $conv ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$per_page = (int) $request->get_param( 'per_page' );
		$after    = (int) $request->get_param( 'after' );
		$around   = (int) $request->get_param( 'around' );

		if ( $around > 0 ) {
			// The message and the older half (before = around + 1 includes it), then the newer half.
			$older_n  = (int) ceil( $per_page / 2 );
			$newer_n  = $per_page - $older_n;
			$older    = $this->service->get_messages( $conv_id, $user_id, $around + 1, $older_n );
			$newer    = $newer_n > 0 ? $this->service->get_messages( $conv_id, $user_id, 0, $newer_n, $around ) : array();
			$response = new WP_REST_Response( array_merge( $older, $newer ), 200 );
			$this->set_cursor_headers( $response, $older, $older_n, null, 0 );
			$last = $newer ? (int) end( $newer )->id : $around;
			$response->header( 'X-MVS-Newer-Cursor', $this->service->get_messages( $conv_id, $user_id, 0, 1, $last ) ? (string) $last : '' );
			return $response;
		}

		$messages = $this->service->get_messages(
			$conv_id,
			$user_id,
			(int) $request->get_param( 'before' ),
			$per_page,
			$after
		);

		$response = new WP_REST_Response( $messages, 200 );
		$this->set_cursor_headers( $response, $messages, $per_page, $after > 0 ? $messages : null, $per_page );
		if ( $after > 0 ) {
			// How full the page is says nothing about the older side: ask.
			$first = $messages ? (int) reset( $messages )->id : $after + 1;
			$response->header( 'X-MVS-Next-Cursor', $this->service->get_messages( $conv_id, $user_id, $first, 1 ) ? (string) $first : '' );
		}
		return $response;
	}

	/**
	 * Cursor headers for a thread page (oldest first, as get_messages returns it). X-MVS-Next-Cursor is the `before` for older messages,
	 * empty on the oldest page; X-MVS-Newer-Cursor (pages read with after or around) is the `after` for newer
	 * ones, empty once the newest is reached. Message ids only grow, so a new message mid-scroll never shifts a page.
	 *
	 * @param WP_REST_Response        $response Response.
	 * @param array<int, object>      $older    The page's older part (all of it for a plain page).
	 * @param int                     $older_n  How many were asked for in that part.
	 * @param array<int, object>|null $newer    The newer part, or null when the page was not read forward.
	 * @param int                     $newer_n  How many were asked for in that part.
	 */
	private function set_cursor_headers( WP_REST_Response $response, array $older, int $older_n, ?array $newer, int $newer_n ): void {
		$older_full = $older_n > 0 && count( $older ) === $older_n;
		$response->header( 'X-MVS-Next-Cursor', $older_full ? (string) (int) reset( $older )->id : '' );
		if ( null !== $newer ) {
			$newer_full = $newer_n > 0 && count( $newer ) === $newer_n;
			$response->header( 'X-MVS-Newer-Cursor', $newer_full ? (string) (int) end( $newer )->id : '' );
		}
	}

	/**
	 * GET /conversations/{id}/messages/search
	 */
	public function search_messages( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Verify access before searching.
		$conv = $this->service->get_conversation( $conv_id, $user_id );
		if ( ! $conv ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$next    = 0;
		$results = $this->service->search_messages(
			$conv_id,
			$user_id,
			(string) $request->get_param( 'q' ),
			(int) $request->get_param( 'per_page' ),
			(int) $request->get_param( 'before' ),
			$next
		);

		$response = new WP_REST_Response( array( 'results' => $results ), 200 );
		$response->header( 'X-MVS-Next-Cursor', $next ? (string) $next : '' );
		return $response;
	}

	/**
	 * GET /conversations/{id}/media
	 *
	 * Returns media shared in the conversation (newest first) so web and app
	 * render the "shared media" panel from one REST source instead of scraping
	 * the DOM of already-loaded bubbles.
	 */
	public function list_conversation_media( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Verify participation before listing.
		$conv = $this->service->get_conversation( $conv_id, $user_id );
		if ( ! $conv ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$next    = 0;
		$results = $this->service->get_conversation_media(
			$conv_id,
			$user_id,
			(int) $request->get_param( 'per_page' ),
			(int) $request->get_param( 'before' ),
			$next
		);

		$response = new WP_REST_Response( array( 'results' => $results ), 200 );
		$response->header( 'X-MVS-Next-Cursor', $next ? (string) $next : '' );
		return $response;
	}

	/**
	 * POST /conversations/{id}/messages
	 *
	 * A retry with the same idempotency key returns the first message, not a second one (2.8.2).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_message( WP_REST_Request $request ) {
		$conv_id = (int) $request['id'];
		return \WPMediaVerse\REST\Idempotency::run(
			'message:' . $conv_id,
			$request,
			fn() => $this->send_message_once( $request ),
			function ( int $message_id ) use ( $conv_id ) {
				$message = $this->sent_message( $conv_id, get_current_user_id(), $message_id );
				return $message && get_current_user_id() === (int) $message->sender_id ? $message : null;
			}
		);
	}

	/**
	 * One message of a conversation, shaped for this viewer, or null.
	 *
	 * @since 2.8.2
	 *
	 * @param int $conv_id    Conversation id.
	 * @param int $user_id    Viewer.
	 * @param int $message_id Message id.
	 * @return object|null
	 */
	private function sent_message( int $conv_id, int $user_id, int $message_id ): ?object {
		$rows    = $this->service->get_messages( $conv_id, $user_id, $message_id + 1, 1 );
		$message = $rows ? end( $rows ) : null;
		return $message && (int) $message->id === $message_id ? $message : null;
	}

	/**
	 * Send one message (send_message() runs it once per idempotency key).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	private function send_message_once( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Blocks are send_message()'s answer: they close a one-to-one chat, never a whole group for two of its members.
		$result = $this->service->send_message(
			$conv_id,
			$user_id,
			array(
				'content'       => $request->get_param( 'content' ),
				// System lines ("Aisha added Ben") are written by the server only; normalised as send_message() does.
				'message_type'  => 'system' === sanitize_text_field( (string) $request->get_param( 'message_type' ) ) ? 'text' : $request->get_param( 'message_type' ),
				'attachment_id' => $request->get_param( 'attachment_id' ),
				'media_id'      => $request->get_param( 'media_id' ),
				'parent_id'     => $request->get_param( 'parent_id' ),
				'metadata'      => $request->get_param( 'metadata' ),
			)
		);

		if ( ! $result['success'] ) {
			// New reason codes now reachable here because send_message() re-checks
			// can_message() on every send, not just at
			// conversation creation — see MessagingService::send_message().
			$status_map = array(
				'not_participant'        => 403,
				'channel_read_only'      => 403,
				'request_declined'       => 403,
				'rate_limited'           => 429,
				'dms_disabled'           => 403,
				'blocked'                => 403,
				'account_too_new'        => 403,
				'mutual_follow_required' => 403,
				'cannot_message_self'    => 400,
				'attachment_unavailable' => 403,
			);
			$status     = $status_map[ $result['error'] ] ?? 400;
			return new WP_REST_Response(
				array(
					'error'   => $result['error'],
					'message' => $this->service->denial_message( (string) $result['error'], (string) ( $result['message'] ?? '' ) ),
				),
				$status
			);
		}

		// The message just sent, not the conversation's newest: another member may have posted in between.
		return new WP_REST_Response( $this->sent_message( $conv_id, $user_id, (int) $result['message_id'] ), 201 );
	}

	/**
	 * PATCH /messages/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response The message as the caller now sees it.
	 */
	public function edit_message( WP_REST_Request $request ): WP_REST_Response {
		$id      = (int) $request['id'];
		$user_id = get_current_user_id();
		$result  = $this->service->edit_message( $id, $user_id, (string) $request['content'] );
		if ( ! $result['success'] ) {
			return $this->refused( $result );
		}
		return new WP_REST_Response( $this->sent_message( $this->service->get_message_conversation_id( $id ), $user_id, $id ), 200 );
	}

	/**
	 * A refused edit or removal: its reason code, and the words for it.
	 *
	 * @param array{error:string,message?:string} $result Service result.
	 * @return WP_REST_Response
	 */
	private function refused( array $result ): WP_REST_Response {
		$status = array(
			'not_found'        => 404,
			'window_expired'   => 410,
			'rate_limited'     => 429,
			'empty_content'    => 400,
			'content_too_long' => 400,
			'db_error'         => 500,
		);
		return new WP_REST_Response(
			array(
				'error'   => $result['error'],
				'message' => $this->service->denial_message( $result['error'], (string) ( $result['message'] ?? '' ) ),
			),
			$status[ $result['error'] ] ?? 403
		);
	}

	/**
	 * DELETE /messages/{id}
	 */
	public function delete_message( WP_REST_Request $request ): WP_REST_Response {
		if ( 'me' === $request['for'] ) {
			$removed = $this->service->remove_message_for( (int) $request['id'], get_current_user_id() );
			return $removed['success'] ? new WP_REST_Response( array( 'success' => true ), 200 ) : $this->refused( $removed );
		}

		$result = $this->service->delete_message( (int) $request['id'], get_current_user_id() );

		if ( ! empty( $result['success'] ) ) {
			return new WP_REST_Response( array( 'success' => true ), 200 );
		}

		$status_map = array(
			'not_found'  => 404,
			'not_sender' => 403,
			'db_error'   => 500,
		);
		$error      = isset( $result['error'] ) ? (string) $result['error'] : 'delete_failed';

		return new WP_REST_Response( array( 'error' => $error ), $status_map[ $error ] ?? 400 );
	}

	/**
	 * DELETE /messages/{id}/unsend
	 */
	public function unsend_message( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->service->unsend_message( (int) $request['id'], get_current_user_id() );

		if ( ! $result['success'] ) {
			$status_map = array(
				'not_found'      => 404,
				'not_sender'     => 403,
				'window_expired' => 410,
			);
			return new WP_REST_Response( array( 'error' => $result['error'] ), $status_map[ $result['error'] ] ?? 400 );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * POST /conversations/{id}/read
	 */
	public function mark_read( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Coding Rule 20, same as delete_conversation() above: the read-watermark
		// update matched no participant row and this still answered
		// `{"success":true}`.
		if ( ! $this->service->get_conversation( $conv_id, $user_id ) ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$this->service->mark_read( $conv_id, $user_id );
		// Invalidate unread cache.
		delete_transient( 'mvs_dm_unread_' . $user_id );
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * POST /conversations/{id}/typing
	 */
	public function typing( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$conv_id = (int) $request['id'];

		// Same Rule 20 shape as the other gates in this file: `set_typing()` UPDATEs
		// the participant row, so for a non-participant it matches nothing and
		// this would still answer `{"success":true}`.
		$conversation = $this->service->get_conversation( $conv_id, $user_id );
		if ( ! $conversation ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$this->service->set_typing( $conv_id, $user_id );

		/**
		 * Fires while a member types in a conversation, at most every few seconds.
		 *
		 * @since 2.8.3
		 *
		 * @param int    $conversation_id Conversation ID.
		 * @param int    $user_id         Member typing.
		 * @param string $type            Conversation type: direct, group or channel.
		 */
		do_action( 'mvs_message_typing', $conv_id, $user_id, (string) $conversation->type );
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	// -------------------------------------------------------------------------
	// Reaction endpoints
	// -------------------------------------------------------------------------

	/**
	 * POST /messages/{id}/reactions
	 */
	public function add_reaction( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->service->add_reaction(
			(int) $request['id'],
			get_current_user_id(),
			$request->get_param( 'emoji' )
		);

		// 404, not 400: a member who is not in this conversation must get the
		// same answer as for a message that does not exist, or ids are probeable.
		return new WP_REST_Response(
			$result ? array( 'success' => true ) : array( 'error' => 'not_found' ),
			$result ? 200 : 404
		);
	}

	/**
	 * DELETE /messages/{id}/reactions
	 */
	public function remove_reaction( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->service->remove_reaction( (int) $request['id'], get_current_user_id() );

		// 404 for the same reason as add_reaction() above.
		return new WP_REST_Response(
			$result ? array( 'success' => true ) : array( 'error' => 'not_found' ),
			$result ? 200 : 404
		);
	}

	// -------------------------------------------------------------------------
	// Polling & Status endpoints
	// -------------------------------------------------------------------------

	/**
	 * GET /messages/poll
	 */
	public function poll( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();

		// Update online status.
		$this->service->update_online_status( $user_id );

		$since    = $request->get_param( 'since' );
		$conv_id  = (int) $request->get_param( 'conversation_id' );
		$messages = $this->transport->poll( $user_id, $since );

		// Reactions on already-delivered messages don't move created_at, so poll()
		// above never sees them. This companion list carries them so the other
		// participant's chat updates live instead of only after a reload
		// Additive — a client that ignores the key is unchanged.
		$reaction_updates = $this->service->poll_reaction_updates( $user_id, (string) $since );

		// Per-conversation typing + presence requires the viewer to actually
		// be a participant. Without this gate any logged-in user could iterate
		// conversation_id values and harvest participant lists, presence, and
		// live typing for every private conversation. `list_messages()` already gates the same way via
		// get_conversation(); we mirror that here.
		$typing       = array();
		$online_users = array();
		if ( $conv_id ) {
			$conversation = $this->service->get_conversation( $conv_id, $user_id );
			if ( ! $conversation ) {
				// Either the conversation doesn't exist OR the viewer is not
				// a participant. Same response shape either way — don't leak
				// existence via differing 404 vs 403 vs empty.
				return new WP_REST_Response(
					array(
						'messages'         => $messages,
						'reaction_updates' => $reaction_updates,
						'typing'           => array(),
						'online_users'     => array(),
						'server_time'      => gmdate( 'c' ),
					),
					200
				);
			}

			if ( Channels::TYPE === $conversation->type ) {
				$messages         = array_merge( $messages, $this->service->poll( $user_id, $since, $conv_id ) );
				$reaction_updates = array_merge( $reaction_updates, $this->service->poll_reaction_updates( $user_id, (string) $since, $conv_id ) );
			}

			$typing = $this->service->get_typing_users( $conv_id, $user_id );

			$participants = $this->service->mask_blocked_presence( $this->service->get_participants( $conv_id ), $user_id );
			foreach ( $participants as $p ) {
				if ( $p['id'] !== $user_id ) {
					// last_read_at lets a client refresh "Seen" from the poll alone, without
					// reading the conversation again each tick. Masked across a block, as above.
					$online_users[ $p['id'] ] = array(
						'is_online'    => $p['is_online'],
						'last_active'  => $p['last_active'],
						'last_read_at' => $p['last_read_at'],
					);
					if ( array_key_exists( 'last_read_at_gmt', $p ) ) {
						$online_users[ $p['id'] ]['last_read_at_gmt'] = $p['last_read_at_gmt'];
					}
				}
			}
		}

		return new WP_REST_Response(
			array(
				'messages'         => $messages,
				'reaction_updates' => $reaction_updates,
				'typing'           => $typing,
				'online_users'     => $online_users,
				'server_time'      => gmdate( 'c' ),
			),
			200
		);
	}

	/**
	 * GET /me/messages/unread-count
	 *
	 * Response: { unread: int, requests: int }.
	 */
	public function unread_count( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$this->service->update_online_status( $user_id );

		return new WP_REST_Response(
			array(
				'unread'   => $this->service->get_total_unread( $user_id ),
				// Pending message requests, for the badge on the Requests tab: requests are kept out
				// of 'unread' so they never ring the bell, and the list loads one tab at a time.
				'requests' => $this->service->count_conversations( $user_id, 'requests' ),
			),
			200
		);
	}

	// -------------------------------------------------------------------------
	// Message Request endpoints
	// -------------------------------------------------------------------------

	/**
	 * POST /conversations/{id}/accept
	 */
	public function accept_request( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->service->accept_request( (int) $request['id'], get_current_user_id() );

		return new WP_REST_Response(
			$result ? array( 'success' => true ) : array( 'error' => 'accept_failed' ),
			$result ? 200 : 400
		);
	}

	/**
	 * POST /conversations/{id}/decline
	 */
	public function decline_request( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->service->decline_request( (int) $request['id'], get_current_user_id() );

		return new WP_REST_Response(
			$result ? array( 'success' => true ) : array( 'error' => 'decline_failed' ),
			$result ? 200 : 400
		);
	}

	// -------------------------------------------------------------------------
	// File upload
	// -------------------------------------------------------------------------

	/**
	 * POST /messages/upload
	 *
	 * Allows any logged-in user to upload DM attachments (images, audio, files)
	 * without requiring the `upload_files` capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function upload_attachment( WP_REST_Request $request ) {
		$mvs_rate = \WPMediaVerse\REST\RateLimiter::check( 'dm_upload', 30, MINUTE_IN_SECONDS );
		if ( is_wp_error( $mvs_rate ) ) {
			return $mvs_rate;
		}
		$files       = $request->get_file_params();
		$file        = $files['file'] ?? null;
		$mvs_refusal = \WPMediaVerse\Services\UploadService::reject_upload_error( $file );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		// Stored as conversation-scoped 'dm' media, like the app and BuddyNext
		// chat: protected folder, random name, URLs signed per participant. A
		// plain WordPress attachment under its original name in the public
		// uploads folder would be listed by /wp/v2/media. handle() runs the chat
		// type list, the chat size limit and the member's storage limit.
		// The chat size limit holds for every chat file, also one an extension stores.
		if ( (int) filesize( (string) $file['tmp_name'] ) > self::max_attachment_size() ) {
			return new \WP_Error( 'mvs_file_too_large', self::attachment_too_large_message(), array( 'status' => 400 ) );
		}
		/**
		 * Lets an extension store a chat file MediaVerse itself does not take (a document).
		 *
		 * Return the new item's id (stored with the 'dm' privacy), a WP_Error to refuse the
		 * file, or null to leave it to MediaVerse. Its links come from `mvs_message_media_share`.
		 *
		 * @since 2.8.3
		 *
		 * @param int|\WP_Error|null $media_id Default null.
		 * @param array              $file     The uploaded file (a `$_FILES` entry).
		 * @param int                $user_id  Sender.
		 */
		$media_id = apply_filters( 'mvs_dm_store_file', null, $file, get_current_user_id() );
		if ( null === $media_id ) {
			$media_id = \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->handle(
				$file,
				get_current_user_id(),
				array(
					'privacy'     => 'dm',
					'_dm_context' => true,
				)
			);
		}
		if ( is_wp_error( $media_id ) ) {
			return $media_id;
		}
		\WPMediaVerse\Core\Plugin::container()->get( 'upload' )->apply_client_poster( (int) $media_id, $files );
		$real_mime = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( (int) $media_id, 'file_type' );

		$share = (array) $this->service->media_share_for( (int) $media_id, get_current_user_id() );
		$url   = (string) ( $share['url'] ?? '' );
		$thumb = 'image' === ( $share['type'] ?? '' ) ? (string) ( $share['thumbnail'] ?? '' ) : '';

		return new WP_REST_Response(
			array(
				'id'         => (int) $media_id,
				'media_id'   => (int) $media_id,
				'source_url' => $url,
				'thumbnail'  => '' !== $thumb ? $thumb : null,
				'type'       => $real_mime,
			),
			201
		);
	}

	/**
	 * What a message may carry, on one line: "JPG, PNG, PDF up to 10 MB", as the upload route checks it.
	 *
	 * @since 2.8.3
	 *
	 * @return string Plain text, or '' when no type is allowed.
	 */
	public static function attachment_limits_text(): string {
		return \WPMediaVerse\Core\TemplateHelpers::upload_limits_text( self::allowed_attachment_types(), size_format( self::max_attachment_size() ) );
	}

	/**
	 * The file types a message attachment may be: the media types (image, video,
	 * audio, voice notes), plus documents when Pro adds them. One list for this route
	 * and for UploadService when it stores 'dm' media.
	 *
	 * @since 2.6.2
	 *
	 * @return string[]
	 */
	public static function allowed_attachment_types(): array {
		// The owner's photo, video and audio types (a type switched off for uploads is off in chat too), plus the
		// formats a browser records a voice note in.
		$media = array_filter(
			\WPMediaVerse\Core\SettingsHelper::get_allowed_file_types(),
			static fn( $mime ) => (bool) preg_match( '#^(image|video|audio)/#', (string) $mime )
		);
		/**
		 * Filters the MIME types allowed as direct message attachments.
		 *
		 * Since 2.2.0 the default is media only (image, video, audio); add a type here to allow it.
		 *
		 * @since 2.8.0
		 *
		 * @param string[] $types Default: the allowed image, video and audio types plus recorded voice.
		 */
		return (array) apply_filters( 'mvs_dm_allowed_file_types', array_values( array_unique( array_merge( $media, array( 'audio/webm', 'audio/mp4' ) ) ) ) );
	}
}
