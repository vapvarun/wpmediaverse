<?php
/**
 * Server-side render for the media-upload block.
 *
 * @package WPMediaVerse
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Block content.
 * @var WP_Block $block      Block instance.
 */

defined( 'ABSPATH' ) || exit;

// Logged-out: show a "Log in to upload" CTA instead of a blank gap on the page.
if ( ! is_user_logged_in() ) {
	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- render_block_empty_state() returns pre-escaped HTML; the __()/wp_login_url() values are data it escapes.
	echo \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_login_gate(
		'upload',
		__( 'Log in to upload', 'wpmediaverse' ),
		__( 'You need an account to share media.', 'wpmediaverse' )
	);
	// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	return;
}

// Signed in but not allowed to upload (Settings > General > Who can upload
// media): say so instead of a blank page (Coding Rule 11).
if ( ! \WPMediaVerse\Core\Abilities::can_upload() ) {
	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes.
	echo \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_block_empty_state(
		array(
			'icon'    => 'upload-cloud',
			'title'   => __( 'Uploading is not open to your account', 'wpmediaverse' ),
			'message' => __( 'Ask the site owner if you should be able to share media here.', 'wpmediaverse' ),
		)
	);
	// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	return;
}

$max_files     = isset( $attributes['maxFiles'] ) ? absint( $attributes['maxFiles'] ) : 10;
// Admin setting "Allow users to set privacy for their content" can force-hide
// the dropdown regardless of the block attribute (matches Dashboard + FAB modal behaviour).
$show_privacy  = ! empty( $attributes['showPrivacy'] ) && \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy();
$mvs_block_uid = ! empty( $attributes['uniqueId'] ) ? $attributes['uniqueId'] : '';
if ( empty( $mvs_shortcode_context ) ) {
	\WPMediaVerse\Blocks\MVS_CSS::add( $mvs_block_uid, $attributes );
}
$mvs_classes = trim(
	implode(
		' ',
		array_filter(
			array(
				'mvs-upload-block',
				$mvs_block_uid ? 'mvs-block-' . sanitize_html_class( $mvs_block_uid ) : '',
				\WPMediaVerse\Blocks\StandardAttributes::visibility_classes( $attributes ),
			)
		)
	)
);
$wrapper       = empty( $mvs_shortcode_context ) ? get_block_wrapper_attributes( array( 'class' => $mvs_classes ) ) : 'class="' . esc_attr( $mvs_classes ) . '"';
$rest_url      = esc_url( rest_url( 'mvs/v1/media' ) );
$nonce         = wp_create_nonce( 'wp_rest' );
$allowed_types = get_option( 'mvs_allowed_file_types', 'image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,audio/mpeg,audio/ogg' );
// Stories is a Pro feature, off by default. Show the "share as story" toggle
// only when the option is on AND Pro is actually active to honour it.
//
// The option check alone is not enough: deactivating Pro leaves
// mvs_stories_enabled at '1', so the toggle kept rendering on a Free-only site
// where nothing consumes it — the upload succeeds but no story is ever created,
// which reads as a broken feature rather than an absent one.
$mvs_stories_on = \WPMediaVerse\Core\TemplateHelpers::can_post_story();
// Pre-check the toggle when arriving from the "Your story" tile (?mvs_story=1). Display-only, no action.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$mvs_prefill_story = $mvs_stories_on && isset( $_GET['mvs_story'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['mvs_story'] ) );

// This uploader is for media (images, videos, audio); documents have their own
// uploader in the Documents library, with the folder/privacy/type controls a
// document needs. Rather than list a "Documents" category the input would
// reject, point members who have documents at the right place. Only when the
// feature is on AND this member may use it.
$mvs_docs_url = '';
if ( \WPMediaVerse\Core\Plugin::documents_enabled()
	&& \WPMediaVerse\Core\Plugin::user_can_use_documents( get_current_user_id() )
) {
	$mvs_docs_url = \WPMediaVerse\Core\DashboardSections::url( 'documents' );
}

// i18n for the mvs/media-upload store. It is a script MODULE (viewScriptModule), so
// wp_set_script_translations() can't reach it and window.wp.i18n.__() falls
// through to English. Seed PHP-translated strings into interactivity state; the
// store reads state.i18n.<key> with an English fallback.
wp_interactivity_state(
	'mvs/media-upload',
	array(
		'i18n' => array(
			'uploading'          => __( 'Uploading...', 'wpmediaverse' ),
			'uploadOneFile'      => __( 'Upload 1 file', 'wpmediaverse' ),
			/* translators: %d: number of files. */
			'uploadNFiles'       => __( 'Upload %d files', 'wpmediaverse' ),
			/* translators: %d: number of files. */
			'uploadingNFilesOne' => _n( 'Uploading %d file...', 'Uploading %d files...', 1, 'wpmediaverse' ),
			/* translators: %d: number of files. */
			'uploadingNFiles'    => _n( 'Uploading %d file...', 'Uploading %d files...', 2, 'wpmediaverse' ),
			/* translators: %1$d: current file number, %2$d: total number of files. */
			'uploadingProgress'  => __( 'Uploading %1$d of %2$d...', 'wpmediaverse' ),
			/* translators: %s: file name. */
			'uploadFailedFor'    => __( 'Upload failed for %s.', 'wpmediaverse' ),
			/* translators: %s: file name. */
			'networkError'       => __( 'Network error uploading %s.', 'wpmediaverse' ),
			/* translators: %d: number of files uploaded. */
			'uploadSuccessOne'   => _n( '%d file uploaded successfully!', '%d files uploaded successfully!', 1, 'wpmediaverse' ),
			/* translators: %d: number of files uploaded. */
			'uploadSuccess'      => _n( '%d file uploaded successfully!', '%d files uploaded successfully!', 2, 'wpmediaverse' ),
			/* translators: %d: number of files uploaded and waiting for a moderator */
			'uploadHeldOne'      => _n( '%d file uploaded. It will appear after a moderator approves it.', '%d files uploaded. They will appear after a moderator approves them.', 1, 'wpmediaverse' ),
			/* translators: %d: number of files uploaded and waiting for a moderator */
			'uploadHeld'         => _n( '%d file uploaded. It will appear after a moderator approves it.', '%d files uploaded. They will appear after a moderator approves them.', 2, 'wpmediaverse' ),
			/* translators: %1$d: number uploaded, %2$d: total number of files. */
			'uploadPartialOne'   => _n( '%1$d of %2$d file uploaded.', '%1$d of %2$d files uploaded.', 1, 'wpmediaverse' ),
			/* translators: %1$d: number uploaded, %2$d: total number of files. */
			'uploadPartial'      => _n( '%1$d of %2$d file uploaded.', '%1$d of %2$d files uploaded.', 2, 'wpmediaverse' ),
			/* translators: %d: number of files picked. */
			'appliesToAll'       => _n( 'These details apply to all %d files.', 'These details apply to all %d files.', 2, 'wpmediaverse' ),
			'kindImage'          => __( 'Photo', 'wpmediaverse' ),
			'kindVideo'          => __( 'Video', 'wpmediaverse' ),
			'kindAudio'          => __( 'Audio', 'wpmediaverse' ),
			'kindFile'           => __( 'File', 'wpmediaverse' ),
			/* translators: %s: file name. */
			'removeFile'         => __( 'Remove %s', 'wpmediaverse' ),
			'allowedFallback'    => __( 'images, videos, and audio files', 'wpmediaverse' ),
			'movLabel'           => __( 'MOV (iPhone video)', 'wpmediaverse' ),
			/* translators: %1$s: rejected file names, %2$s: supported formats. */
			'fileTypeNotAllowed' => __( 'File type not allowed: %1$s. Supported formats: %2$s.', 'wpmediaverse' ),
			/* translators: 1: storage used, 2: storage limit, e.g. "48 MB of 500 MB". */
			'storageUsed'        => __( 'Used %1$s of %2$s', 'wpmediaverse' ),
		),
	)
);
?>
<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	data-wp-interactive="mvs/media-upload"
	data-wp-context='
	<?php
	echo wp_json_encode(
		array(
			'maxFiles'       => $max_files,
			'restUrl'        => $rest_url,
			'nonce'          => $nonce,
			'uploading'      => false,
			'uploadPercent'  => 0,
			'uploadError'    => '',
			'successMessage' => '',
			'lastLink'       => '',
			'duplicateLink'  => '',
			'pendingItems'   => array(),
			'myMediaUrl'     => get_option( 'mvs_page_dashboard' ) ? (string) get_permalink( (int) get_option( 'mvs_page_dashboard' ) ) : '',
			'hasPending'     => false,
			'pendingCount'   => 0,
			'files'          => array(),
			'privacy'        => $show_privacy ? get_option( 'mvs_default_privacy', 'public' ) : '',
			'isStory'        => $mvs_prefill_story,
			'allowedTypes'   => \WPMediaVerse\Services\UploadService::client_mimes( array_map( 'trim', explode( ',', $allowed_types ) ) ),
		)
	);
	?>
	'
>
	<?php \WPMediaVerse\Core\TemplateHelpers::render_storage_usage(); ?>
	<div class="mvs-upload-dropzone"
		role="button" tabindex="0"
		aria-label="<?php esc_attr_e( 'Upload media files', 'wpmediaverse' ); ?>"
		data-wp-on--click="actions.handleClick"
		data-wp-on--keydown="actions.handleKeydown"
		data-wp-on--dragover="actions.handleDragOver"
		data-wp-on--dragleave="actions.handleDragLeave"
		data-wp-on--drop="actions.handleDrop"
		data-wp-class--mvs-dragover="state.isDragOver"
	>
		<div class="mvs-upload-icon">
			<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
				<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
				<polyline points="17 8 12 3 7 8"></polyline>
				<line x1="12" y1="3" x2="12" y2="15"></line>
			</svg>
		</div>
		<p class="mvs-upload-text" data-wp-bind--hidden="state.hasPending"><?php esc_html_e( 'Drag & drop files here or click to browse', 'wpmediaverse' ); ?></p>
		<ul class="mvs-upload-picked-list" hidden data-wp-bind--hidden="!state.hasPending">
			<template data-wp-each="context.pendingItems" data-wp-each-key="context.item.key">
				<li class="mvs-upload-picked-item">
					<img class="mvs-upload-picked-thumb" alt="" data-wp-bind--hidden="!context.item.thumb" data-wp-bind--src="context.item.thumb" />
					<span class="mvs-upload-picked-kind" data-wp-bind--hidden="context.item.thumb" data-wp-text="context.item.kind"></span>
					<span class="mvs-upload-picked-name" data-wp-text="context.item.name"></span>
					<button type="button" class="mvs-upload-picked-remove" data-wp-on--click="actions.removePending" data-wp-bind--aria-label="context.item.removeLabel">
						<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z" fill="currentColor"/></svg>
					</button>
				</li>
			</template>
		</ul>
		<input type="file" class="mvs-upload-input" multiple
			aria-label="<?php esc_attr_e( 'Choose files to upload', 'wpmediaverse' ); ?>"
			data-wp-on--change="actions.handleFileSelect"
			accept="<?php echo esc_attr( \WPMediaVerse\Services\UploadService::accept_attribute( array_map( 'trim', explode( ',', $allowed_types ) ) ) ); ?>"
		/>
		<?php
		if ( $show_privacy ) :
			$default_privacy = get_option( 'mvs_default_privacy', 'public' );
			?>
			<?php // The same list every picker prints (TemplateHelpers::privacy_choices()). ?>
			<select class="mvs-upload-privacy" data-wp-on--change="actions.setPrivacy" aria-label="<?php esc_attr_e( 'Who can see this media', 'wpmediaverse' ); ?>">
				<?php \WPMediaVerse\Core\TemplateHelpers::privacy_options( (string) $default_privacy ); ?>
			</select>
		<?php elseif ( ! empty( $attributes['showPrivacy'] ) ) : ?>
			<?php echo \WPMediaVerse\Core\TemplateHelpers::fixed_privacy_note(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper. ?>
		<?php endif; ?>
	</div>
	<?php if ( '' !== $mvs_docs_url ) : ?>
		<p class="mvs-upload-docs-pointer">
			<?php
			printf(
				/* translators: %s: link to the member's Documents library. */
				esc_html__( 'Looking to upload a document? Use your %s.', 'wpmediaverse' ),
				'<a href="' . esc_url( $mvs_docs_url ) . '">' . esc_html__( 'Documents library', 'wpmediaverse' ) . '</a>'
			);
			?>
		</p>
	<?php endif; ?>
	<!-- Optional metadata fields: they appear once a file is picked. -->
	<div class="mvs-upload-fields" data-wp-bind--hidden="!state.hasPending" hidden>
		<p class="mvs-upload-fields-hint" hidden data-wp-bind--hidden="!state.isMultiple" data-wp-text="state.appliesToAllLabel"></p>
		<input type="text" class="mvs-upload-title-input"
			placeholder="<?php esc_attr_e( 'Title (optional)', 'wpmediaverse' ); ?>"
			aria-label="<?php esc_attr_e( 'Title (optional)', 'wpmediaverse' ); ?>"
			data-wp-on--change="actions.setTitle" />
		<textarea class="mvs-upload-desc-input" rows="2"
			placeholder="<?php esc_attr_e( 'Description (optional)', 'wpmediaverse' ); ?>"
			aria-label="<?php esc_attr_e( 'Description (optional)', 'wpmediaverse' ); ?>"
			data-wp-on--change="actions.setDescription"></textarea>
		<input type="text" class="mvs-upload-tags-input"
			placeholder="<?php esc_attr_e( 'Tags (comma separated)', 'wpmediaverse' ); ?>"
			aria-label="<?php esc_attr_e( 'Tags (comma separated)', 'wpmediaverse' ); ?>"
			data-wp-on--change="actions.setTags" />
		<?php \WPMediaVerse\Core\TemplateHelpers::story_toggle( 'actions.toggleStory', $mvs_prefill_story ); ?>
	</div>
	<!-- Review step: shown after files are selected so the user can fill the
	     details above before the upload starts. -->
	<div class="mvs-upload-review" data-wp-bind--hidden="!state.hasPending" hidden>
		<p class="mvs-upload-review-hint"><?php esc_html_e( 'Add details above (optional), then upload.', 'wpmediaverse' ); ?></p>
		<div class="mvs-upload-review-actions">
			<button type="button" class="mvs-upload-confirm" data-wp-on--click="actions.confirmUpload" data-wp-text="state.pendingLabel"></button>
			<button type="button" class="mvs-upload-cancel" data-wp-on--click="actions.cancelPending"><?php esc_html_e( 'Cancel', 'wpmediaverse' ); ?></button>
		</div>
	</div>
	<div class="mvs-upload-error" data-wp-bind--hidden="!state.hasError" hidden>
		<p role="alert" data-wp-text="state.errorMessage"></p>
		<button type="button" class="mvs-upload-error__dismiss" data-wp-on--click="actions.dismissError" aria-label="<?php esc_attr_e( 'Dismiss error', 'wpmediaverse' ); ?>">&times;</button>
	</div>
	<div class="mvs-upload-progress" data-wp-bind--hidden="!state.isUploading" hidden>
		<p role="status" data-wp-text="state.uploadStatus"></p>
		<progress class="mvs-upload-progress__bar" max="100" value="0" data-wp-bind--value="context.uploadPercent" aria-label="<?php esc_attr_e( 'Upload progress', 'wpmediaverse' ); ?>"></progress>
		<span class="mvs-upload-progress__percent" aria-hidden="true" data-wp-text="state.uploadPercentText"></span>
	</div>
	<div class="mvs-upload-success" data-wp-bind--hidden="!state.hasSuccess" hidden>
		<p role="status" data-wp-text="state.successText"></p>
		<p class="mvs-upload-success__next">
			<a data-wp-bind--href="context.lastLink" data-wp-bind--hidden="!context.lastLink" hidden><?php esc_html_e( 'View it', 'wpmediaverse' ); ?></a>
			<a data-wp-bind--href="context.duplicateLink" data-wp-bind--hidden="!context.duplicateLink" hidden><?php esc_html_e( 'See the earlier copy', 'wpmediaverse' ); ?></a>
			<a data-wp-bind--href="context.myMediaUrl" data-wp-bind--hidden="!context.myMediaUrl" hidden><?php esc_html_e( 'Go to My Media', 'wpmediaverse' ); ?></a>
		</p>
	</div>
</div>
