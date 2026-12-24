<?php
/**
 * Every door that takes a file reads PHP's upload outcome and the blocked extensions the same way, and chat follows
 * the owner's upload settings.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Messaging\MessagingController;
use WPMediaVerse\Services\UploadService;

class UploadDoorsTest extends WP_UnitTestCase {

	private string $tmp;

	public function set_up(): void {
		parent::set_up();
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		delete_option( 'mvs_allowed_file_types' );
		delete_option( 'mvs_max_upload_size' );
		$this->tmp = wp_tempnam( 'mvs-doors' );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		unset( $_SERVER['CONTENT_LENGTH'] );
		delete_option( 'mvs_allowed_file_types' );
		@unlink( $this->tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		parent::tear_down();
	}

	private function jpeg( string $name ): array {
		copy( dirname( __DIR__ ) . '/fixtures/test-image-1.jpg', $this->tmp );
		return array(
			'name'     => $name,
			'tmp_name' => $this->tmp,
			'type'     => 'image/jpeg',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $this->tmp ),
		);
	}

	public function test_blocked_extension_anywhere_in_the_name(): void {
		$this->assertNull( UploadService::reject_blocked_extension( 'holiday.photo.jpg' ) );
		$this->assertSame( 'mvs_blocked_extension', UploadService::reject_blocked_extension( 'image.php.jpg' )->get_error_code() );
		$this->assertSame( 'mvs_blocked_extension', UploadService::reject_blocked_extension( 'SHELL.PHP' )->get_error_code() );
	}

	public function test_upload_error_reading(): void {
		$this->assertSame( 413, UploadService::reject_upload_error( array( 'error' => UPLOAD_ERR_INI_SIZE ) )->get_error_data()['status'] );
		$this->assertSame( 'mvs_upload_error', UploadService::reject_upload_error( array( 'error' => UPLOAD_ERR_PARTIAL ) )->get_error_code() );
		$this->assertSame( 'mvs_no_file', UploadService::reject_upload_error( null )->get_error_code() );
		$this->assertNull( UploadService::reject_upload_error( $this->jpeg( 'a.jpg' ) ) );

		// A body over post_max_size reaches PHP with no file at all: that is "too big", not "no file".
		$_SERVER['CONTENT_LENGTH'] = (string) ( wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) + 1 );
		$this->assertSame( 413, UploadService::reject_upload_error( null )->get_error_data()['status'] );
	}

	private function replace_with( array $file ): \WP_REST_Response {
		$id = Plugin::container()->get( 'upload' )->handle( $this->jpeg( 'first.jpg' ), get_current_user_id() );
		$this->assertIsInt( $id );
		$this->tmp = wp_tempnam( 'mvs-doors' );
		$req       = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $id . '/replace' );
		$req->set_file_params( array( 'file' => $file ) );
		// The door is under test, not edit rights (other tests change role caps in memory).
		add_filter( 'mvs_can_edit_media', '__return_true' );
		$res = rest_do_request( $req );
		remove_filter( 'mvs_can_edit_media', '__return_true' );
		return $res;
	}

	public function test_replace_refuses_a_blocked_double_extension(): void {
		$res = $this->replace_with( $this->jpeg( 'image.php.jpg' ) );
		$this->assertSame( 'mvs_blocked_extension', $res->get_data()['code'] ?? '', (string) wp_json_encode( $res->get_data() ) );
	}

	public function test_replace_says_too_big_for_a_file_over_the_php_limit(): void {
		$res = $this->replace_with(
			array(
				'name'     => 'big.jpg',
				'tmp_name' => '',
				'type'     => '',
				'error'    => UPLOAD_ERR_INI_SIZE,
				'size'     => 0,
			)
		);
		$this->assertSame( 413, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
	}

	public function test_chat_follows_the_owner_types_and_size_but_keeps_voice_notes(): void {
		update_option( 'mvs_allowed_file_types', 'image/jpeg,image/png' );
		$types = MessagingController::allowed_attachment_types();
		$this->assertContains( 'image/jpeg', $types );
		$this->assertNotContains( 'video/mp4', $types, 'Video switched off for uploads is off in chat.' );
		$this->assertContains( 'audio/webm', $types, 'A recorded voice note still sends.' );

		update_option( 'mvs_max_upload_size', MB_IN_BYTES );
		$this->assertSame( MB_IN_BYTES, MessagingController::max_attachment_size() );
	}

	public function test_chat_upload_with_no_file_is_a_coded_error(): void {
		$res = rest_do_request( new \WP_REST_Request( 'POST', '/mvs/v1/messages/upload' ) );
		$this->assertSame( 'mvs_no_file', $res->get_data()['code'] ?? '' );
	}

	public function test_avatar_rules_and_hint_come_from_one_place(): void {
		$this->assertSame( 'JPEG, PNG, GIF, WebP. Max 2 MB.', \WPMediaVerse\Services\ProfileService::avatar_hint() );

		update_option( 'mvs_allowed_file_types', 'image/jpeg,video/mp4' );
		add_filter( 'mvs_avatar_max_size', static fn() => 5 * MB_IN_BYTES );
		update_option( 'mvs_max_upload_size', MB_IN_BYTES );
		$hint = \WPMediaVerse\Services\ProfileService::avatar_hint( get_current_user_id() );
		remove_all_filters( 'mvs_avatar_max_size' );

		$this->assertSame( 'JPEG. Max 1 MB.', $hint, 'The hint follows the owner types and never promises more than the upload limit.' );
	}

	public function test_avatar_refuses_a_type_the_owner_switched_off(): void {
		update_option( 'mvs_allowed_file_types', 'image/png' );
		$res = Plugin::container()->get( 'profile' )->upload_avatar( get_current_user_id(), $this->jpeg( 'me.jpg' ) );
		$this->assertSame( 'mvs_invalid_avatar_type', is_wp_error( $res ) ? $res->get_error_code() : '' );
	}

	public function test_app_config_publishes_each_upload_door(): void {
		update_option( 'mvs_max_upload_size', MB_IN_BYTES );
		$uploads = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/app/config' ) )->get_data()['uploads'] ?? array();

		$this->assertSame( MB_IN_BYTES, $uploads['media']['max_size'] ?? 0 );
		$this->assertContains( 'audio/x-m4a', $uploads['media']['allowed_mimes'] ?? array() );
		$this->assertContains( 'audio/webm', $uploads['chat']['allowed_mimes'] ?? array() );
		$this->assertSame( MB_IN_BYTES, $uploads['avatar']['max_size'] ?? 0 );
	}

	public function test_app_config_publishes_the_privacy_picker(): void {
		update_option( 'mvs_default_privacy', 'members' );
		$data = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/app/config' ) )->get_data();
		delete_option( 'mvs_default_privacy' );

		$this->assertSame(
			array_keys( \WPMediaVerse\Core\TemplateHelpers::privacy_choices() ),
			array_values( array_diff( array_column( $data['privacy_choices'] ?? array(), 'value' ), array( 'custom' ) ) ), // Pro adds Specific People.
			'The app offers exactly the levels the website pickers offer, in the same order.'
		);
		$this->assertNotContains( 'friends', array_column( $data['privacy_choices'] ?? array(), 'value' ), 'Friends only with BuddyPress Friends.' );
		$this->assertSame( 'members', $data['default_privacy'] ?? '' );
	}

	public function test_a_chat_video_gets_the_poster_its_sender_captured(): void {
		$video = wp_tempnam( 'mvs-chat-video' );
		copy( dirname( __DIR__ ) . '/fixtures/m4v-brand.mp4', $video );
		$req = new \WP_REST_Request( 'POST', '/mvs/v1/messages/upload' );
		$req->set_file_params(
			array(
				'file'      => array(
					'name'     => 'clip.mp4',
					'tmp_name' => $video,
					'type'     => 'video/mp4',
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $video ),
				),
				'thumbnail' => $this->jpeg( 'video-thumb.jpg' ),
			)
		);
		$res = rest_do_request( $req );
		$id  = (int) ( $res->get_data()['id'] ?? 0 );

		$this->assertGreaterThan( 0, $id, (string) wp_json_encode( $res->get_data() ) );
		$this->assertMatchesRegularExpression( '#\.(jpe?g|webp)#', (string) Plugin::container()->get( 'media_repository' )->get_raw( $id, 'thumb_large' ) );
	}

	public function test_a_type_wordpress_no_longer_takes_is_not_offered(): void {
		$this->assertContains( 'audio/mp4', \WPMediaVerse\Core\SettingsHelper::get_allowed_file_types(), 'M4A stays: WordPress files it under audio/mpeg.' );

		$no_webp = static function ( $mimes ) {
			unset( $mimes['webp'] );
			return $mimes;
		};
		add_filter( 'upload_mimes', $no_webp );
		$types = \WPMediaVerse\Core\SettingsHelper::get_allowed_file_types();
		remove_filter( 'upload_mimes', $no_webp );

		$this->assertNotContains( 'image/webp', $types );
		$this->assertContains( 'image/jpeg', $types );
	}

	public function test_settings_picker_says_when_wordpress_refuses_a_type(): void {
		$no_webp = static function ( $mimes ) {
			unset( $mimes['webp'] );
			return $mimes;
		};
		add_filter( 'upload_mimes', $no_webp );
		ob_start();
		\WPMediaVerse\Admin\Settings\FieldRenderer::render_file_types_field( array( 'option' => 'mvs_allowed_file_types' ) );
		$html = (string) ob_get_clean();
		remove_filter( 'upload_mimes', $no_webp );

		$this->assertMatchesRegularExpression( '#value="image/webp"[^<]*/> WebP<span class="mvs-file-type-refused">Blocked by WordPress#', $html );
		$this->assertDoesNotMatchRegularExpression( '#value="image/png"[^<]*/> PNG<span#', $html );
		$this->assertStringContainsString( 'Blocked by WordPress: WordPress, or a security plugin', $html );
	}

	public function test_a_sound_only_recording_is_audio_and_a_clip_stays_video(): void {
		$dir = dirname( __DIR__ ) . '/fixtures/';
		$this->assertSame( 'audio/webm', \WPMediaVerse\Core\MediaTypes::sniff( $dir . 'opus-voice-note.webm' ), 'Chrome voice note' );
		$this->assertSame( 'audio/mp4', \WPMediaVerse\Core\MediaTypes::sniff( $dir . 'aac-voice-note.mp4' ), 'Safari voice note' );
		$this->assertSame( 'video/webm', \WPMediaVerse\Core\MediaTypes::sniff( $dir . 'vp9-clip.webm' ), 'WebM with picture' );
		$this->assertSame( 'video/mp4', \WPMediaVerse\Core\MediaTypes::canonical_mime( \WPMediaVerse\Core\MediaTypes::sniff( $dir . 'm4v-brand.mp4' ) ) );
	}

	public function test_a_video_never_passes_as_audio_when_its_track_list_is_in_doubt(): void {
		$dir = dirname( __DIR__ ) . '/fixtures/';
		$this->assertSame( 'video/mp4', \WPMediaVerse\Core\MediaTypes::audio_only_container( 'video/mp4', $dir . 'av-clip.mp4' ), 'picture and sound' );
		$this->assertSame( 'video/webm', \WPMediaVerse\Core\MediaTypes::audio_only_container( 'video/webm', $dir . 'vp9-clip.webm' ), 'picture and sound' );
		// A voice note's header with the audio-only Tracks marker written into a Void element ahead of a cut-off file.
		$voice = (string) file_get_contents( $dir . 'opus-voice-note.webm' );
		$tmp   = wp_tempnam( 'qa272.webm' );
		file_put_contents( $tmp, substr( $voice, 0, 40 ) . "\xEC\x8A\x16\x54\xAE\x6B\x84A_OP" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'video/webm', \WPMediaVerse\Core\MediaTypes::audio_only_container( 'video/webm', $tmp ), 'unreadable stays video' );
		unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}

	public function test_chat_takes_a_voice_note_with_video_off_and_media_keeps_it_under_webm(): void {
		$upload = \WPMediaVerse\Core\Plugin::container()->get( 'upload' );
		$video_off = static fn() => array( 'image/jpeg', 'audio/mpeg' );
		add_filter( 'mvs_allowed_file_types', $video_off );
		$chat = $upload->reject_disallowed_type( 'audio/webm', 1, true );
		$media = $upload->reject_disallowed_type( 'audio/webm', 1 );
		remove_filter( 'mvs_allowed_file_types', $video_off );
		$this->assertNull( $chat, 'chat voice note with video off' );
		$this->assertInstanceOf( \WP_Error::class, $media, 'media follows the WebM tick' );
		$this->assertNull( $upload->reject_disallowed_type( 'audio/webm', 1 ), 'WebM ticked by default' );
		$this->assertSame( 'audio', $upload->get_media_type_public( 'audio/webm' ) );
	}
}
