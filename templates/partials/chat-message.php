<?php
/**
 * Chat message bubble — text, media, voice, system, reply-to, reactions.
 *
 * Used inside data-wp-each="state.displayMessages" template.
 * Context: context.item = message object with pre-computed boolean flags,
 * plus timeLabel / dayLabel / showDayHeader derived by the displayMessages
 * getter (NOT by enrichMessage, so they stay correct as the clock rolls over).
 *
 * IMPORTANT: Interactivity API does not track underscore-prefixed properties
 * on context.item inside data-wp-each. All flags use plain camelCase names
 * (e.g. notDeleted, notText) set by enrichMessage() in messaging.js.
 *
 * @package WPMediaVerse
 * @version 2.8.3
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;
?>
<?php
// Single root element: data-wp-each renders one root per item, so the day
// separator and the bubble are wrapped together. .mvs-chat-msg-row is
// display:contents, so both children still lay out as direct children of the
// thread and no existing spacing changes.
?>
<div class="mvs-chat-msg-row">
<div class="mvs-chat-day-separator" data-wp-bind--hidden="context.item.hideDayHeader">
	<span class="mvs-chat-day-separator__label" data-wp-text="context.item.dayLabel"></span>
</div>
<div
	class="mvs-chat-msg"
	data-wp-class--mvs-chat-msg--sent="context.item.isSent"
	data-wp-class--mvs-chat-msg--received="context.item.isReceived"
	data-wp-class--mvs-chat-msg--system="context.item.isSystem"
	data-wp-class--mvs-chat-msg--deleted="context.item.isDeleted"
	data-wp-on--contextmenu="actions.showContextMenu"
>
	<!-- Sender name — group threads only, and only when it changed from the
		previous message (showSenderName computed by displayMessages getter). -->
	<div class="mvs-chat-msg__sender" data-wp-bind--hidden="context.item.hideSenderName" data-wp-text="context.item.sender_name"></div>

	<!-- Context Menu (reactions + actions) -->
	<div class="mvs-chat-msg__context-menu" data-wp-bind--hidden="context.item.noMenu">
		<?php
		// Reaction name => what a screen reader announces, as in the lightbox.
		$quick_reactions = array(
			'love'  => __( 'React with Love', 'wpmediaverse' ),
			'haha'  => __( 'React with Haha', 'wpmediaverse' ),
			'wow'   => __( 'React with Wow', 'wpmediaverse' ),
			'sad'   => __( 'React with Sad', 'wpmediaverse' ),
			'angry' => __( 'React with Angry', 'wpmediaverse' ),
			'like'  => __( 'React with Like', 'wpmediaverse' ),
		);
		foreach ( $quick_reactions as $mvs_reaction => $mvs_reaction_label ) :
			?>
			<button
				class="mvs-chat-msg__context-btn"
				data-wp-on--click="actions.addReaction"
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_interactivity_data_wp_context() handles its own escaping.
				echo wp_interactivity_data_wp_context( array( 'emoji' => $mvs_reaction ) );
				?>
				type="button"
				aria-label="<?php echo esc_attr( $mvs_reaction_label ); ?>"
			>
				<img src="<?php echo esc_url( \WPMediaVerse\Core\TemplateHelpers::emoji_url( $mvs_reaction ) ); ?>" alt="" width="20" height="20" />
			</button>
		<?php endforeach; ?>
		<button class="mvs-chat-msg__context-btn" data-wp-on--click="actions.setReplyTo" type="button" title="<?php esc_attr_e( 'Reply', 'wpmediaverse' ); ?>" aria-label="<?php esc_attr_e( 'Reply', 'wpmediaverse' ); ?>">
			<svg viewBox="0 0 24 24" width="16" height="16" xmlns="http://www.w3.org/2000/svg"><path d="M10 9V5l-7 7 7 7v-4.1c5 0 8.5 1.6 11 5.1-1-5-4-10-11-11z" fill="currentColor"/></svg>
		</button>
		<button class="mvs-chat-msg__context-btn" data-wp-on--click="actions.startEdit" data-wp-bind--hidden="state.hideEdit" type="button" title="<?php esc_attr_e( 'Edit', 'wpmediaverse' ); ?>" aria-label="<?php esc_attr_e( 'Edit message', 'wpmediaverse' ); ?>">
			<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
		</button>
		<button class="mvs-chat-msg__context-btn" data-wp-on--click="actions.removeMessage" data-wp-bind--hidden="state.hideRemoveForMe" type="button" title="<?php esc_attr_e( 'Remove for me', 'wpmediaverse' ); ?>" aria-label="<?php esc_attr_e( 'Remove for me', 'wpmediaverse' ); ?>">
			<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 10 8 10 8a18.5 18.5 0 0 1-2.16 3.19"/><path d="M6.61 6.61A18.4 18.4 0 0 0 2 12s3 8 10 8a9.1 9.1 0 0 0 5.39-1.61"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="m2 2 20 20"/></svg>
		</button>
		<button class="mvs-chat-msg__context-btn mvs-chat-msg__context-btn--delete" data-wp-on--click="actions.deleteMessage" data-wp-bind--hidden="state.hideDeleteMessage" type="button" title="<?php esc_attr_e( 'Delete for everyone', 'wpmediaverse' ); ?>" aria-label="<?php esc_attr_e( 'Delete for everyone', 'wpmediaverse' ); ?>">
			<svg viewBox="0 0 24 24" width="16" height="16" xmlns="http://www.w3.org/2000/svg"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z" fill="currentColor"/></svg>
		</button>
		<button class="mvs-chat-msg__context-btn" data-wp-on--click="actions.reportMessage" data-wp-bind--hidden="state.hideReportMessage" type="button" title="<?php esc_attr_e( 'Report', 'wpmediaverse' ); ?>" aria-label="<?php esc_attr_e( 'Report message', 'wpmediaverse' ); ?>">
			<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" x2="4" y1="22" y2="15"/></svg>
		</button>
		<button class="mvs-chat-msg__context-btn mvs-chat-msg__context-btn--unsend" data-wp-on--click="actions.unsendMessage" data-wp-bind--hidden="state.hideUnsend" type="button" title="<?php esc_attr_e( 'Unsend for everyone', 'wpmediaverse' ); ?>" aria-label="<?php esc_attr_e( 'Unsend for everyone', 'wpmediaverse' ); ?>">
			<svg viewBox="0 0 24 24" width="16" height="16" xmlns="http://www.w3.org/2000/svg"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11H7v-2h10v2z" fill="currentColor"/></svg>
		</button>
	</div>

	<div class="mvs-chat-msg__bubble" data-wp-on--click="actions.showContextMenu">
		<button type="button" class="mvs-chat-msg__more" data-wp-bind--hidden="context.item.noMoreButton" data-wp-class--mvs-chat-msg__more--beside="context.item.moreOnHover" data-wp-on--click="actions.showContextMenu" data-wp-bind--aria-expanded="context.item.showMenu" aria-label="<?php esc_attr_e( 'Message options', 'wpmediaverse' ); ?>" hidden>
			<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
		</button>
		<!-- Reply-to preview -->
		<div class="mvs-chat-msg__reply" data-wp-bind--hidden="context.item.noReply">
			<div class="mvs-chat-msg__reply-sender" data-wp-text="context.item.parent_preview.sender"></div>
			<div data-wp-text="context.item.parentText"></div>
		</div>

		<!-- Deleted message -->
		<span data-wp-bind--hidden="context.item.notDeleted"><?php esc_html_e( 'This message was deleted', 'wpmediaverse' ); ?></span>

		<!-- Text content (shown for text-only messages AND attachment messages with text) -->
		<span class="mvs-chat-msg__text" data-wp-bind--hidden="context.item.noTextContent" data-wp-text="context.item.text"></span>

		<!-- Image attachment: opens full size; the bubble's menu stays on the rest of the bubble. -->
		<a
			class="mvs-chat-msg__image-link"
			data-wp-bind--hidden="context.item.notImage"
			data-wp-bind--href="context.item.attachment.url"
			data-wp-on--click="actions.openChatImage"
			target="_blank"
			rel="noopener"
			aria-label="<?php esc_attr_e( 'Open the image full size', 'wpmediaverse' ); ?>"
		>
			<img
				class="mvs-chat-msg__image"
				data-wp-bind--src="context.item.attachment.thumbnail"
				alt="" data-wp-bind--alt="context.item.attachmentName"
				loading="lazy"
			/>
		</a>

		<!-- Video attachment -->
		<video
			class="mvs-chat-msg__video"
			data-wp-bind--hidden="context.item.notVideo"
			data-wp-bind--src="context.item.attachment.url"
			data-wp-bind--poster="context.item.attachment.thumbnail"
			controls
			preload="metadata"
		></video>

		<!-- Audio file (a voice note is recorded in the chat and drawn below) -->
		<audio
			class="mvs-chat-msg__audio"
			data-wp-bind--hidden="context.item.notAudio"
			data-wp-bind--src="context.item.attachment.url"
			controls
			preload="metadata"
		></audio>

		<!-- Voice message -->
		<div class="mvs-chat-msg__voice" data-wp-bind--hidden="context.item.notVoice">
			<button class="mvs-chat-msg__voice-play" data-wp-on--click="actions.toggleVoicePlayback" type="button" aria-label="<?php esc_attr_e( 'Play or pause voice message', 'wpmediaverse' ); ?>">
				<svg viewBox="0 0 24 24" width="16" height="16" xmlns="http://www.w3.org/2000/svg"><path d="M8 5v14l11-7z" fill="currentColor"/></svg>
			</button>
			<div class="mvs-chat-msg__voice-waveform">
				<canvas width="140" height="32"></canvas>
			</div>
			<span class="mvs-chat-msg__voice-duration" data-wp-text="state.messageDuration"></span>
			<button class="mvs-chat-msg__voice-speed" data-wp-on--click="actions.setVoiceSpeed" data-wp-text="state.voiceSpeedLabel" type="button">1x</button>
		</div>

		<!-- File attachment -->
		<a
			class="mvs-chat-msg__file"
			data-wp-bind--hidden="context.item.notFile"
			data-wp-bind--href="context.item.attachment.url"
			target="_blank"
			rel="noopener"
		>
			<span class="mvs-chat-msg__file-icon">&#128196;</span>
			<span>
				<span class="mvs-chat-msg__file-name" data-wp-text="context.item.attachmentName"></span>
				<span class="mvs-chat-msg__file-size" data-wp-text="context.item.attachmentInfo"></span>
			</span>
		</a>

		<!-- Media share card -->
		<div data-wp-bind--hidden="context.item.notMediaShare">
			<?php require __DIR__ . '/chat-media-card.php'; ?>
		</div>

		<!-- The file this message carried no longer exists -->
		<span class="mvs-chat-msg__gone" data-wp-bind--hidden="context.item.noFileGone"><?php esc_html_e( 'Attachment no longer available', 'wpmediaverse' ); ?></span>
	</div>

	<!-- Timestamp + send status / read receipt -->
	<div class="mvs-chat-msg__meta" data-wp-bind--hidden="context.item.isSystem">
		<span data-wp-text="context.item.timeLabel"></span>
		<span data-wp-bind--hidden="context.item.notEdited"><?php esc_html_e( 'Edited', 'wpmediaverse' ); ?></span>
		<span class="mvs-chat-msg__sending" data-wp-bind--hidden="context.item.notSending" title="<?php esc_attr_e( 'Sending…', 'wpmediaverse' ); ?>" aria-hidden="true">&#128338;</span>
		<button class="mvs-chat-msg__retry" data-wp-bind--hidden="context.item.hideRetry" data-wp-on--click="actions.retrySend" type="button">
			<span aria-hidden="true">&#9888;</span> <?php esc_html_e( 'Not sent - Retry', 'wpmediaverse' ); ?>
		</button>
		<span class="mvs-chat-msg__retry" role="alert" data-wp-bind--hidden="context.item.hideFailReason"><span aria-hidden="true">&#9888;</span> <span data-wp-text="context.item.failReason"></span></span>
		<span class="mvs-chat-msg__check" data-wp-bind--hidden="context.item.hideCheck">&#10003;&#10003;</span>
	</div>

	<!-- Reactions -->
	<div class="mvs-chat-msg__reactions" data-wp-bind--hidden="context.item.noReactions">
		<template data-wp-each="context.item.reactions">
			<button
				class="mvs-chat-msg__reaction"
				data-wp-class--mvs-chat-msg__reaction--mine="context.item.mine"
				data-wp-on--click="actions.toggleReaction"
				data-wp-bind--title="context.item.reactedByLabel"
				data-wp-bind--aria-pressed="context.item.mine"
				data-wp-bind--aria-label="context.item.ariaLabel"
				type="button"
			>
				<img class="mvs-chat-msg__reaction-icon" data-wp-bind--src="context.item.icon" data-wp-bind--hidden="context.item.noIcon" alt="" width="16" height="16" />
				<span data-wp-text="context.item.emoji" data-wp-bind--hidden="context.item.icon"></span>
				<span class="mvs-chat-msg__reaction-count" data-wp-text="context.item.count"></span>
			</button>
		</template>
	</div>
</div>
</div>
