<?php
/**
 * Settings field render callbacks.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless utility class — all render_*_field() methods used as add_settings_field callbacks.
 */
class FieldRenderer {

	/**
	 * Render callbacks that emit exactly ONE control, and can therefore carry the
	 * row heading as that control's label.
	 *
	 * Everything else is deliberately absent: the checkbox renderers wrap their
	 * own <label>, and pointing the row heading at one member of a checkbox GROUP
	 * would name the group after its first item. A renderer added later gets no
	 * label until it is listed here, which is visible in this array rather than
	 * silently wrong on the page.
	 *
	 * @var string[]
	 */
	private const LABELLED_RENDERERS = array(
		'render_number_field',
		'render_size_field',
		'render_textarea_field',
		'render_select_field',
		'render_password_field',
		'render_text_field',
		'render_color_field',
		'render_page_dropdown_field',
	);

	/**
	 * Register a settings field, giving its control a real label.
	 *
	 * WordPress renders the row heading as a bare `<th scope="row">Title</th>`
	 * unless the field declares `label_for`, and a row header does not name a
	 * form control sitting inside the cell. Measured on the accessibility tree,
	 * the Max Upload Size input reported its value and NO name at all — a screen
	 * reader announced "spinbutton, 100" with nothing to say what it configures.
	 * Seven controls on the Settings screen were in that state.
	 *
	 * `label_for` is what core provides for this, so every registration goes
	 * through here rather than repeating the argument 46 times and missing some.
	 * The matching `id` is emitted by the render methods themselves.
	 *
	 * @param string   $id       Field ID.
	 * @param string   $title    Row heading.
	 * @param callable $callback Render callback. `callable`, not `array`: every
	 *                            call site passes a [class, method] pair today,
	 *                            but a Closure is a valid callback and narrowing
	 *                            the hint would turn that into a fatal on the
	 *                            settings screen rather than a missing label.
	 * @param string   $page     Settings page slug.
	 * @param string   $section  Section ID.
	 * @param array    $args     Field arguments.
	 */
	public static function add_field( string $id, string $title, $callback, string $page, string $section, array $args = array() ): void {
		$method = is_array( $callback ) && isset( $callback[1] ) ? $callback[1] : '';

		if ( ! isset( $args['label_for'] )
			&& ! empty( $args['option'] )
			&& in_array( $method, self::LABELLED_RENDERERS, true ) ) {
			$args['label_for'] = $args['option'];
		}

		add_settings_field( $id, $title, $callback, $page, $section, $args );
	}

	/**
	 * Render a number input field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_number_field( array $args ): void {
		$registered = get_registered_settings();
		$default    = isset( $registered[ $args['option'] ]['default'] )
			? $registered[ $args['option'] ]['default']
			: '';
		$value      = get_option( $args['option'], $default );
		printf(
			'<input type="number" name="%1$s" id="%1$s" value="%2$s" class="regular-text" min="0" />',
			esc_attr( $args['option'] ),
			esc_attr( $value )
		);
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a size field with MB suffix and server limit hint.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_size_field( array $args ): void {
		$server_max = wp_max_upload_size();
		$server_mb  = round( $server_max / MB_IN_BYTES );
		// A stored value above what the server allows (the 100 MB default on a smaller host) can never be uploaded,
		// and as the field's own value it fails the browser's max check, so the very first Save was blocked. Show
		// the largest value that works.
		$stored   = (int) get_option( $args['option'], \WPMediaVerse\Core\SettingsHelper::default_max_upload_size() );
		$bytes    = min( $stored, $server_max );
		$mb_value = round( $bytes / MB_IN_BYTES );

		printf(
			'<input type="number" name="%1$s" id="%1$s" value="%2$s" class="small-text" min="1" max="%3$s" step="1" /> <strong>MB</strong>',
			esc_attr( $args['option'] ),
			esc_attr( $mb_value ),
			esc_attr( $server_mb )
		);
		printf(
			'<p class="description">%s</p>',
			sprintf(
				/* translators: %s: server upload limit in MB */
				esc_html__( 'Maximum file size per upload. Server limit: %s MB.', 'wpmediaverse' ),
				esc_html( $server_mb )
			)
		);
		if ( $stored > $server_max ) {
			// Say why the field shows less than was saved, and where the real limit lives.
			printf(
				'<p class="description mvs-field-note">%s</p>',
				sprintf(
					/* translators: 1: saved size in MB, 2: server upload limit in MB */
					esc_html__( 'The saved value is %1$s MB, but your server accepts at most %2$s MB, so uploads stop at %2$s MB. To allow larger files, ask your host to raise upload_max_filesize and post_max_size.', 'wpmediaverse' ),
					esc_html( (string) round( $stored / MB_IN_BYTES ) ),
					esc_html( (string) $server_mb )
				)
			);
		}
	}

	/**
	 * Render the file types checkbox grid.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_file_types_field( array $args ): void {
		// Pass null so WordPress returns the registered default when the option
		// is absent on fresh installs. Previous empty-string fallback short-circuited
		// register_setting()'s default, leaving every checkbox unchecked.
		$current = get_option( $args['option'], null );
		if ( null === $current || '' === $current ) {
			$current = SettingsRegistrar::DEFAULT_ALLOWED_FILE_TYPES;
		}
		$selected = array_map( 'trim', explode( ',', (string) $current ) );

		$groups = array(
			__( 'Images', 'wpmediaverse' ) => array(
				'image/jpeg' => 'JPEG',
				'image/png'  => 'PNG',
				'image/gif'  => 'GIF',
				'image/webp' => 'WebP',
				/* translators: HEIC is the iPhone camera's photo format. */
				'image/heic' => __( 'HEIC (iPhone, saved as JPEG)', 'wpmediaverse' ),
			),
			__( 'Video', 'wpmediaverse' )  => array(
				'video/mp4'  => 'MP4',
				'video/webm' => 'WebM',
			),
			__( 'Audio', 'wpmediaverse' )  => array(
				'audio/mpeg' => 'MP3',
				'audio/ogg'  => 'OGG',
				'audio/mp4'  => __( 'M4A (voice memos)', 'wpmediaverse' ),
			),
			// Documents group (PDF) removed from the picker in 1.2.3 — see
			// SettingsRegistrar::DEFAULT_ALLOWED_FILE_TYPES note. The picker is
			// intentionally limited to the image/video/audio formats WordPress
			// supports natively; additional MIME types are added in code via the
			// `mvs_allowed_file_types` filter (see UploadService::get_allowed_types).
		);

		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description mvs-desc-mb">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
		// Hidden sentinel: proves this control was on the submitted page so the
		// sanitizer can tell "unchecked everything" (remove all) apart from
		// "field absent" (preserve). Without it a first all-unchecked save is
		// indistinguishable from a save that never touched this field.
		printf(
			'<input type="hidden" name="%s" value="1" />',
			esc_attr( Sanitizers::FILE_TYPES_PRESENT_FIELD )
		);

		$any_refused = false;
		echo '<div class="mvs-file-types-grid">';
		foreach ( $groups as $group_label => $mimes ) {
			printf( '<div class="mvs-file-types-group"><strong>%s</strong>', esc_html( $group_label ) );
			foreach ( $mimes as $mime => $label ) {
				$checked = in_array( $mime, $selected, true ) ? ' checked' : '';
				// A type WordPress itself refuses here (core, or a security plugin through upload_mimes) is never
				// offered to members whatever this box says, so the owner is told why.
				$refused = '';
				if ( ! \WPMediaVerse\Core\SettingsHelper::wordpress_allows( array( $mime ) ) ) {
					$any_refused = true;
					$refused     = sprintf( '<span class="mvs-file-type-refused">%s</span>', esc_html__( 'Blocked by WordPress', 'wpmediaverse' ) );
				}
				printf(
					'<label><input type="checkbox" name="%s[]" value="%s"%s /> %s%s</label>',
					esc_attr( $args['option'] ),
					esc_attr( $mime ),
					esc_attr( $checked ),
					esc_html( $label ),
					$refused // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html__() above.
				);
			}
			echo '</div>';
		}
		echo '</div>';
		if ( $any_refused ) {
			printf(
				'<p class="description">%s</p>',
				esc_html__( 'Blocked by WordPress: WordPress, or a security plugin, does not allow this type on this site, so members cannot upload it whatever this box says.', 'wpmediaverse' )
			);
		}
	}

	/**
	 * Render "Who can upload media": one box per role, ticked from the live
	 * upload_mvs_media capability (the option is only the transport).
	 *
	 * Administrators are shown ticked and locked: they can always upload, and
	 * a disabled box posts nothing, so the sanitizer never sees them.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_upload_roles_field( array $args ): void {
		// The capability the boxes show: uploads by default, or another per-role
		// capability a caller passes in `cap` (Pro's "Who can post stories").
		$cap = isset( $args['cap'] ) ? (string) $args['cap'] : 'upload_mvs_media';
		// Sentinel: with every box unticked the list still posts.
		printf( '<input type="hidden" name="%s[]" value="" />', esc_attr( $args['option'] ) );

		echo '<div class="mvs-file-types-grid">';
		foreach ( wp_roles()->get_names() as $slug => $label ) {
			$role  = get_role( (string) $slug );
			$admin = 'administrator' === $slug;
			printf(
				'<div class="mvs-file-types-group"><label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s[]" value="%3$s" %4$s %5$s /> %6$s</label></div>',
				esc_attr( $args['option'] . '-' . $slug ),
				esc_attr( $args['option'] ),
				esc_attr( (string) $slug ),
				checked( $admin || ( $role && $role->has_cap( $cap ) ), true, false ),
				disabled( $admin, true, false ),
				esc_html( translate_user_role( $label ) )
			);
		}
		echo '</div>';
		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
		}
	}

	/**
	 * Render a textarea field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_textarea_field( array $args ): void {
		$value = get_option( $args['option'], '' );
		printf(
			'<textarea name="%1$s" id="%1$s" rows="3" class="large-text">%2$s</textarea>',
			esc_attr( $args['option'] ),
			esc_textarea( $value )
		);
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a select field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_select_field( array $args ): void {
		$registered = get_registered_settings();
		$default    = isset( $registered[ $args['option'] ]['default'] )
			? $registered[ $args['option'] ]['default']
			: '';
		// 'value' lets a transport option show the state it writes elsewhere.
		$value   = $args['value'] ?? get_option( $args['option'], $default );
		$choices = $args['choices'] ?? array();

		printf( '<select name="%1$s" id="%1$s">', esc_attr( $args['option'] ) );
		foreach ( $choices as $key => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * The "Remove" link beside a saved key.
	 *
	 * The hidden input stays disabled (so it is not posted) until the owner
	 * clicks Remove; assets/js/admin/secret-fields.js flips it, and
	 * SettingsHelper::secret_removal_requested() reads it on save. Pro renders
	 * the same markup for its own secret fields.
	 *
	 * @param string $option Option name.
	 */
	public static function render_secret_remove_control( string $option ): void {
		printf(
			' <button type="button" class="button-link mvs-secret-remove" data-mvs-secret="%1$s" data-undo-label="%3$s">%2$s</button><input type="hidden" name="%4$s[]" value="%1$s" disabled />',
			esc_attr( $option ),
			esc_html__( 'Remove', 'wpmediaverse' ),
			esc_attr__( 'Undo', 'wpmediaverse' ),
			esc_attr( \WPMediaVerse\Core\SettingsHelper::REMOVE_SECRETS_FIELD )
		);
	}

	/**
	 * The show/hide (eye) button beside a credential field.
	 *
	 * Flips that field between type="password" and type="text", so the owner can
	 * check a pasted key before saving. It only shows what was typed on this
	 * page: a stored key is never printed into value=. assets/js/admin/secret-fields.js
	 * handles the click; Pro prints the same markup for its own secret fields.
	 *
	 * @param string $field_id Id of the input it reveals.
	 */
	public static function render_secret_reveal_toggle( string $field_id ): void {
		printf(
			'<button type="button" class="button mvs-secret-reveal" aria-controls="%1$s" aria-pressed="false" aria-label="%2$s" data-show-label="%2$s" data-hide-label="%3$s"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>',
			esc_attr( $field_id ),
			esc_attr__( 'Show value', 'wpmediaverse' ),
			esc_attr__( 'Hide value', 'wpmediaverse' )
		);
	}

	/**
	 * Render a password input field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_password_field( array $args ): void {
		// A key defined in wp-config.php wins (SettingsHelper), so the field is
		// only information: editing it here would change nothing.
		if ( ! empty( $args['constant'] ) && defined( $args['constant'] ) && '' !== (string) constant( $args['constant'] ) ) {
			printf(
				'<p class="description">%s</p>',
				/* translators: %s: PHP constant name. */
				esc_html( sprintf( __( 'Set in wp-config.php (%s).', 'wpmediaverse' ), $args['constant'] ) )
			);
			return;
		}

		$value   = get_option( $args['option'], '' );
		$display = '';
		if ( $value ) {
			$display = str_repeat( '*', max( 0, strlen( $value ) - 4 ) ) . substr( $value, -4 );
		}

		printf(
			'<span class="mvs-secret-field"><input type="password" name="%1$s" id="%1$s" value="%2$s" class="regular-text" autocomplete="off" placeholder="%3$s" />',
			esc_attr( $args['option'] ),
			'',
			/* translators: %s: masked form of the stored key. */
			esc_attr( $display ? sprintf( __( 'Current: %s', 'wpmediaverse' ), $display ) : '' )
		);
		self::render_secret_reveal_toggle( $args['option'] );
		echo '</span>';
		if ( $value ) {
			self::render_secret_remove_control( $args['option'] );
			echo '<p class="description">' . esc_html__( 'Leave empty to keep the current key.', 'wpmediaverse' ) . '</p>';
		}
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a checkbox field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_checkbox_field( array $args ): void {
		// Honor the `default` from `register_setting` instead of hardcoding
		// false. Without this, settings declared as `'default' => true`
		// (e.g. `mvs_optimize_originals`, `mvs_generate_webp`) appeared
		// unchecked on first visit; the first admin Save would then persist
		// them as false and silently disable the feature. 1.3.0 fix.
		$registered = get_registered_settings();
		$default    = isset( $registered[ $args['option'] ]['default'] )
			? $registered[ $args['option'] ]['default']
			: false;
		$value      = get_option( $args['option'], $default );
		if ( array_key_exists( 'locked', $args ) ) {
			// Another plugin decides this value: show its answer, and post the
			// stored one back unchanged so saving the page never rewrites it.
			printf(
				'<input type="hidden" name="%1$s" value="%2$s" /><label><input type="checkbox" id="%1$s" disabled %3$s /> %4$s</label>',
				esc_attr( $args['option'] ),
				esc_attr( $value ? '1' : '' ),
				checked( (bool) $args['locked'], true, false ),
				esc_html( $args['label'] ?? '' )
			);
		} else {
			printf(
				'<label><input type="checkbox" name="%s" value="1" %s /> %s</label>',
				esc_attr( $args['option'] ),
				checked( $value, true, false ),
				esc_html( $args['label'] ?? '' )
			);
		}
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a group of checkboxes bound to one array-valued option.
	 *
	 * Used for multi-select rules such as the AI moderation flag-criteria. The
	 * value is stored as an array of the checked choice keys; the option's
	 * register_setting `default` supplies the initial checked state.
	 *
	 * @param array $args Field arguments (option, choices, description).
	 */
	public static function render_checkbox_group_field( array $args ): void {
		$registered = get_registered_settings();
		$default    = isset( $registered[ $args['option'] ]['default'] ) && is_array( $registered[ $args['option'] ]['default'] )
			? $registered[ $args['option'] ]['default']
			: array();
		$value      = get_option( $args['option'], $default );
		$value      = is_array( $value ) ? array_map( 'strval', $value ) : array();
		$choices    = $args['choices'] ?? array();

		echo '<fieldset>';
		foreach ( $choices as $key => $label ) {
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label><br />',
				esc_attr( $args['option'] ),
				esc_attr( $key ),
				checked( in_array( (string) $key, $value, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a text input field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_text_field( array $args ): void {
		$value = get_option( $args['option'], '' );
		printf(
			'<input type="text" name="%1$s" id="%1$s" value="%2$s" class="regular-text" />',
			esc_attr( $args['option'] ),
			esc_attr( $value )
		);
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a color picker field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_color_field( array $args ): void {
		$value = get_option( $args['option'], '#ffffff' );
		printf(
			'<input type="color" name="%1$s" id="%1$s" value="%2$s" />',
			esc_attr( $args['option'] ),
			esc_attr( $value )
		);
		if ( ! empty( $args['description'] ) ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					$args['description'],
					array(
						'code'   => array(),
						'strong' => array(),
						'em'     => array(),
						'a'      => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				)
			);
		}
	}

	/**
	 * Render a page dropdown field.
	 *
	 * @param array $args Field arguments.
	 */
	public static function render_page_dropdown_field( array $args ): void {
		$selected = (int) get_option( $args['option'], 0 );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_pages escapes internally.
		wp_dropdown_pages(
			array(
				'name'              => $args['option'],
				'selected'          => $selected,
				'show_option_none'  => __( 'Select a page', 'wpmediaverse' ),
				'option_none_value' => 0,
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( $selected > 0 && 'publish' === get_post_status( $selected ) ) {
			printf(
				' <a href="%s" target="_blank" class="mvs-btn mvs-btn--sm mvs-status-inline"><i data-lucide="external-link" class="mvs-icon--sm"></i> %s</a>',
				esc_url( get_permalink( $selected ) ),
				esc_html__( 'View Page', 'wpmediaverse' )
			);
		}
	}

	/**
	 * Render the webhook configuration field.
	 *
	 * One block per stored webhook (or one empty block when there are none).
	 * Rendering only the first would mean that, because the save rebuilds the
	 * option from what was posted, every other webhook - ones added through
	 * the REST API or code - is deleted by the next Save on this tab.
	 */
	public static function render_webhook_field(): void {
		$webhooks = array_values( array_filter( (array) get_option( 'mvs_webhooks', array() ), 'is_array' ) );
		if ( empty( $webhooks ) ) {
			$webhooks = array(
				array(
					'url'    => '',
					'secret' => '',
					'events' => array( '*' ),
				),
			);
		}

		foreach ( $webhooks as $index => $webhook ) {
			self::render_webhook_row( (int) $index, $webhook );
		}
		?>
		<p class="description mvs-webhook-events-hint">
			<?php esc_html_e( 'Events are saved only when a destination URL is set above. Without a URL the webhook is removed and the event selection resets to "All events".', 'wpmediaverse' ); ?>
		</p>
		<?php
		$mvs_failures = array_slice( array_reverse( array_filter( (array) get_option( 'mvs_webhook_failures', array() ), 'is_array' ) ), 0, 10 );
		require MVS_PLUGIN_DIR . 'templates/admin/webhook-failures.php';
	}

	/**
	 * One webhook's URL, secret and events.
	 *
	 * The first row keeps the ids it always had (mvs-webhook-url, ...), so
	 * nothing that targets them changes.
	 *
	 * @param int   $index   Row index in mvs_webhooks.
	 * @param array $webhook Stored webhook.
	 */
	private static function render_webhook_row( int $index, array $webhook ): void {
		$all_events = \WPMediaVerse\Integrations\WebhookService::EVENTS;
		$suffix     = 0 === $index ? '' : '-' . $index;
		$name       = 'mvs_webhooks[' . $index . ']';
		$secret_id  = 'mvs_webhook_secret_' . $index;
		$wh_secret  = (string) ( $webhook['secret'] ?? '' );
		$wh_display = '' !== $wh_secret ? str_repeat( '*', max( 0, strlen( $wh_secret ) - 4 ) ) . substr( $wh_secret, -4 ) : '';
		$selected   = (array) ( $webhook['events'] ?? array( '*' ) );
		?>
		<fieldset class="mvs-webhook-row">
			<p>
				<?php // `for`, not a bare <label>: without it these two read as decorative text and the inputs had no accessible name at all. ?>
				<label for="mvs-webhook-url<?php echo esc_attr( $suffix ); ?>"><?php esc_html_e( 'URL:', 'wpmediaverse' ); ?></label><br />
				<input type="url" name="<?php echo esc_attr( $name ); ?>[url]" id="mvs-webhook-url<?php echo esc_attr( $suffix ); ?>" class="regular-text"
					value="<?php echo esc_attr( $webhook['url'] ?? '' ); ?>"
					placeholder="https://example.com/webhook"
				/>
			</p>
			<p>
				<label for="<?php echo esc_attr( $secret_id ); ?>"><?php esc_html_e( 'Secret:', 'wpmediaverse' ); ?></label><br />
				<span class="mvs-secret-field">
				<input type="password" name="<?php echo esc_attr( $name ); ?>[secret]" id="<?php echo esc_attr( $secret_id ); ?>" class="regular-text" autocomplete="off"
					value=""
					<?php /* translators: %s: masked form of the stored secret. */ ?>
					placeholder="<?php echo esc_attr( '' !== $wh_display ? sprintf( __( 'Current: %s', 'wpmediaverse' ), $wh_display ) : __( 'Shared secret for signing', 'wpmediaverse' ) ); ?>"
				/>
				<?php self::render_secret_reveal_toggle( $secret_id ); ?>
				</span>
				<?php if ( '' !== $wh_secret ) : ?>
					<?php self::render_secret_remove_control( $secret_id ); ?>
					<span class="description"><?php esc_html_e( 'Leave empty to keep the current secret.', 'wpmediaverse' ); ?></span>
				<?php endif; ?>
			</p>
			<p id="mvs-webhook-events<?php echo esc_attr( $suffix ); ?>" class="mvs-webhook-events">
				<label><?php esc_html_e( 'Events:', 'wpmediaverse' ); ?></label><br />
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[events][]" value="*"
						<?php checked( in_array( '*', $selected, true ) ); ?>
					/> <?php esc_html_e( 'All events', 'wpmediaverse' ); ?>
				</label><br />
				<?php foreach ( $all_events as $event ) : ?>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[events][]" value="<?php echo esc_attr( $event ); ?>"
							<?php checked( in_array( $event, $selected, true ) ); ?>
						/> <?php echo esc_html( self::webhook_event_label( $event ) ); ?>
					</label><br />
				<?php endforeach; ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Plain name for a webhook event. The stored value stays the event id.
	 *
	 * @param string $event Event id, e.g. media.uploaded.
	 * @return string
	 */
	private static function webhook_event_label( string $event ): string {
		$labels = array(
			'media.uploaded'  => __( 'Media uploaded', 'wpmediaverse' ),
			'media.deleted'   => __( 'Media deleted', 'wpmediaverse' ),
			'media.moderated' => __( 'Moderation status changed', 'wpmediaverse' ),
			'media.reaction'  => __( 'Someone reacted to media', 'wpmediaverse' ),
			'media.comment'   => __( 'Someone commented on media', 'wpmediaverse' ),
		);
		return $labels[ $event ] ?? $event;
	}

	/**
	 * Render a select field with Pro-locked options shown as disabled.
	 *
	 * @param array $args Field arguments: 'current' (active label), 'pro' (locked labels).
	 */
	public static function render_pro_select_field( array $args ): void {
		$current_label = $args['current'] ?? '';
		$pro_options   = $args['pro'] ?? array();

		echo '<select disabled>';
		printf( '<option selected>%s</option>', esc_html( $current_label ) );
		foreach ( $pro_options as $label ) {
			printf( '<option disabled>%s</option>', esc_html( $label ) );
		}
		echo '</select>';
		echo '<span class="mvs-pro-badge">' . esc_html__( 'Pro', 'wpmediaverse' ) . '</span>';
	}

	/**
	 * Render a disabled Pro-locked checkbox field.
	 *
	 * @param array $args Field arguments: 'label'.
	 */
	public static function render_pro_checkbox_field( array $args ): void {
		printf(
			'<div class="mvs-pro-field"><label><input type="checkbox" disabled /> %s</label></div>',
			esc_html( $args['label'] ?? '' )
		);
		echo '<span class="mvs-pro-badge">' . esc_html__( 'Pro', 'wpmediaverse' ) . '</span>';
	}
}
