<?php
/**
 * Notification listener for messaging events.
 *
 * @package WPMediaVerse
 * @since   1.1.0
 */

namespace WPMediaVerse\Messaging;

defined( 'ABSPATH' ) || exit;

class NotificationListener {

	/**
	 * @var MessagingService
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param MessagingService $service Messaging service instance.
	 */
	public function __construct( MessagingService $service ) {
		$this->service = $service;
	}

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'mvs_message_sent', array( $this, 'on_message_sent' ), 10, 5 );
		add_action( 'mvs_message_deleted', array( $this, 'on_message_deleted' ) );

		$this->init_privacy();
	}

	/**
	 * A removed message no longer counts as unread for anyone in its conversation.
	 *
	 * @since 2.8.3
	 *
	 * @param int $message_id Message ID.
	 */
	public function on_message_deleted( int $message_id ): void {
		foreach ( $this->service->get_participants( $this->service->get_message_conversation_id( $message_id ) ) as $participant ) {
			delete_transient( 'mvs_dm_unread_' . $participant['id'] );
		}
	}

	/**
	 * GDPR export and erase of stored messages.
	 *
	 * Registered even while Messages is turned off: the conversations are kept,
	 * so a member can still ask for them or have them erased.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public function init_privacy(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Handle new message notification.
	 *
	 * @param int    $message_id      Message ID.
	 * @param int    $conversation_id Conversation ID.
	 * @param int    $sender_id       Sender user ID.
	 * @param int[]  $recipient_ids   Recipient user IDs.
	 * @param string $message_type    Message type; a 'system' line is never notified.
	 */
	public function on_message_sent( int $message_id, int $conversation_id, int $sender_id, array $recipient_ids, string $message_type = 'text' ): void {
		if ( 'system' === $message_type ) {
			return;
		}
		foreach ( $recipient_ids as $recipient_id ) {
			// Every message changes the unread count, also one the 30 second check below keeps quiet.
			delete_transient( 'mvs_dm_unread_' . $recipient_id );

			// Skip muted conversations — one shared check (expiry/auto-unmute
			// included) that a host bridge must also honour.
			if ( $this->service->is_conversation_muted( $conversation_id, $recipient_id ) ) {
				continue;
			}

			// Coalesce: one MVS notification per conversation per 30 seconds.
			$coalesce_key = "mvs_dm_notif_{$conversation_id}_{$recipient_id}";
			if ( get_transient( $coalesce_key ) ) {
				continue;
			}
			set_transient( $coalesce_key, true, MessagingService::COALESCE_SECONDS );

			// Always through create(): on a BuddyNext site new_message is host-owned there, so it stores no bell row
			// or email of its own but still pushes to the member's MediaVerse app (owner decision 8, 2.8.2).
			$notif_service = \WPMediaVerse\Core\Plugin::container()->get( 'notifications' );
			if ( $notif_service && method_exists( $notif_service, 'create' ) ) {
				// The conversation rides in the row's object slot, so a push can open the thread (2.8.2).
				$notif_service->create( $recipient_id, 'new_message', $sender_id, 0, (int) $conversation_id );
			}
		}
	}

	/**
	 * Register GDPR exporter.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['mvs-messages'] = array(
			'exporter_friendly_name' => 'WPMediaVerse Messages',
			'callback'               => array( $this, 'export_data' ),
		);
		return $exporters;
	}

	/**
	 * Register GDPR eraser.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['mvs-messages'] = array(
			'eraser_friendly_name' => 'WPMediaVerse Messages',
			'callback'             => array( $this, 'erase_data' ),
		);
		return $erasers;
	}

	/**
	 * GDPR export callback.
	 *
	 * @param string $email_address User email.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public function export_data( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		return array(
			'data' => $this->service->export_user_data( $user->ID ),
			'done' => true,
		);
	}

	/**
	 * GDPR erasure callback.
	 *
	 * @param string $email_address User email.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public function erase_data( string $email_address, int $page = 1 ): array {
		$hold = \WPMediaVerse\Services\AccountDeletionService::eraser_hold( $email_address, false ); // The member's own deletion is waiting.
		if ( $hold ) {
			return $hold;
		}
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array(
				'items_removed'  => 0,
				'items_retained' => 0,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$count = $this->service->erase_user_data( $user->ID );

		return array(
			'items_removed'  => $count,
			'items_retained' => 0,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
