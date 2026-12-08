/**
 * Interactivity API store: mvs/profile-edit
 *
 * Profile editing — first name, last name, display name, bio, avatar upload.
 * Works both as standalone page and inline within the dashboard.
 *
 * @package
 * @since   1.1.0
 */

import { store, getContext, getElement } from '@wordpress/interactivity';

const { state, actions } = store( 'mvs/profile-edit', {
	state: {
		// The rule for the selected "who can message you" choice.
		get dmAccessHint() {
			const ctx = getContext();
			return ( ctx.dmAccessHints || {} )[ ctx.dmAccess ] || '';
		},
	},
	actions: {
		toggleProfileEdit() {
			const ctx = getContext();
			ctx.editingProfile = ! ctx.editingProfile;
			// Clear messages when toggling.
			ctx.profileMessage = '';
			ctx.profileError = '';
			ctx.savedMessage = '';
			ctx.errorMessage = '';
		},

		cancelProfileEdit() {
			// Discard unsaved edits and stay on the profile section. A reload
			// re-seeds the form from the server. Calling the dashboard's
			// toggleProfileEdit would flip to the media section, the same navigation bug
			// Save avoids.
			window.location.reload();
		},

		// Unblock a member from the "Blocked members" list. The list is
		// server-rendered (no data-wp-each), so the clicked button carries the
		// id via data-id and we remove its row from the DOM directly — keeps SSR
		// and hydration identical under any theme.
		async unblockMember() {
			const ctx = getContext();
			const { ref } = getElement();
			const id = ref && ref.dataset ? ref.dataset.id : '';
			if ( ! id ) {
				return;
			}
			try {
				await window.mvsRest.restFetch(
					ctx.restUrl + 'users/' + id + '/block',
					{ method: 'DELETE' }
				);
				const row = ref.closest( '.mvs-blocked-members__row' );
				const list = row ? row.parentElement : null;
				if ( row ) {
					row.remove();
				}
				// Show the empty state when the last block is removed.
				if (
					list &&
					! list.querySelector( '.mvs-blocked-members__row' )
				) {
					list.hidden = true;
					const empty = list.parentElement
						? list.parentElement.querySelector(
								'.mvs-blocked-members__empty'
						  )
						: null;
					if ( empty ) {
						empty.hidden = false;
					}
				}
			} catch ( e ) {
				// leave the row in place; the member can retry
			}
		},

		updateFirstName() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.firstName = ref.value;
		},

		updateLastName() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.lastName = ref.value;
		},

		updateDisplayName() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.displayName = ref.value;
		},

		updateBio() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.bio = ref.value;
		},

		updateDmAccess() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.dmAccess = ref.value;
		},

		updateOnlineStatus() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.onlineStatus = ref.value;
		},
		updateEmailActivity() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.emailActivity = ref.value;
		},

		*saveProfile( event ) {
			if ( event && event.preventDefault ) {
				event.preventDefault();
			}
			const ctx = getContext();
			ctx.savingProfile = true;
			ctx.saving = true;
			ctx.profileMessage = '';
			ctx.profileError = '';
			ctx.savedMessage = '';
			ctx.errorMessage = '';

			try {
				const res = yield window.mvsRest.restFetch(
					ctx.restUrl + 'me/profile',
					{
						method: 'PUT',
						body: {
							first_name: ctx.firstName,
							last_name: ctx.lastName,
							display_name: ctx.displayName,
							description: ctx.bio,
							dm_access: ctx.dmAccess,
							online_status: ctx.onlineStatus,
							email_activity: ctx.emailActivity,
						},
					}
				);

				const data = res.data;

				if ( ! res.ok ) {
					const msg =
						data.message ||
						t( 'profileFailed', 'Failed to save profile.' );
					ctx.profileError = msg;
					ctx.errorMessage = msg;
					return;
				}

				ctx.firstName = data.first_name;
				ctx.lastName = data.last_name;
				ctx.displayName = data.display_name;
				ctx.bio = data.bio;
				ctx.avatarUrl = data.avatar;

				const successMsg = t(
					'profileSaved',
					'Profile updated successfully.'
				);
				ctx.profileMessage = successMsg;
				ctx.savedMessage = successMsg;

				// Stay on the profile section. Since 2.4.0 the profile is its own
				// /my-media/profile/ section (shown while state.isProfileTab), not
				// an inline form to close — the fields above already show the saved
				// values and the success message is bound here. Calling the
				// dashboard's toggleProfileEdit flipped activeTab to 'media', which
				// hid this whole panel and the message with it. The rail is how the member leaves the section.
			} catch ( err ) {
				const errMsg = t(
					'networkError',
					'Network error. Please try again.'
				);
				ctx.profileError = errMsg;
				ctx.errorMessage = errMsg;
			} finally {
				ctx.savingProfile = false;
				ctx.saving = false;
			}
		},

		*uploadAvatar() {
			const ctx = getContext();
			const { ref } = getElement();
			const file = ref.files && ref.files[ 0 ];

			if ( ! file ) {
				return;
			}

			ctx.uploadingAvatar = true;
			ctx.profileMessage = '';
			ctx.profileError = '';
			ctx.savedMessage = '';
			ctx.errorMessage = '';

			try {
				const formData = new FormData();
				formData.append( 'avatar', file );

				const res = yield window.mvsRest.restFetch(
					ctx.restUrl + 'me/avatar',
					{
						method: 'POST',
						body: formData,
					}
				);

				const data = res.data;

				if ( ! res.ok ) {
					const msg =
						data.message ||
						t( 'avatarFailed', 'Failed to upload avatar.' );
					ctx.profileError = msg;
					ctx.errorMessage = msg;
					return;
				}

				ctx.avatarUrl = data.avatar_url;
				ctx.hasCustomAvatar = true;

				const successMsg = t( 'avatarSaved', 'Avatar updated.' );
				ctx.profileMessage = successMsg;
				ctx.savedMessage = successMsg;
			} catch ( err ) {
				const errMsg = t(
					'uploadFailed',
					'Upload failed. Please try again.'
				);
				ctx.profileError = errMsg;
				ctx.errorMessage = errMsg;
			} finally {
				ctx.uploadingAvatar = false;
				ref.value = '';
			}
		},

		// Removing the photo deletes the uploaded file for good, so it asks
		// first, through the same dialog every other destructive member action uses.
		deleteAvatar() {
			const ctx = getContext();
			store( 'mvs/shared-ui' ).actions.showConfirm(
				t(
					'removeAvatarConfirm',
					'Remove your profile photo? The uploaded file is deleted.'
				),
				() => removeAvatar( ctx ),
				t( 'removeAvatar', 'Remove' )
			);
		},
	},
} );

/**
 * A message translated in PHP (TemplateHelpers::enqueue_profile_edit()), with
 * the English original as a fallback for a theme's older template.
 *
 * @param {string} key      i18n key.
 * @param {string} fallback English text.
 * @return {string} Message.
 */
function t( key, fallback ) {
	return state.i18n?.[ key ] || fallback;
}

/**
 * Delete the member's uploaded avatar (the confirm callback runs outside the
 * action's scope, so the context is passed in).
 *
 * @param {Object} ctx Profile-edit context.
 */
async function removeAvatar( ctx ) {
	ctx.profileMessage = '';
	ctx.profileError = '';
	ctx.savedMessage = '';
	ctx.errorMessage = '';

	try {
		const res = await window.mvsRest.restFetch( ctx.restUrl + 'me/avatar', {
			method: 'DELETE',
		} );

		const data = res.data;

		if ( ! res.ok ) {
			const msg =
				data.message ||
				t( 'avatarRemoveFailed', 'Failed to remove avatar.' );
			ctx.profileError = msg;
			ctx.errorMessage = msg;
			return;
		}

		ctx.avatarUrl = data.avatar_url;
		ctx.hasCustomAvatar = false;

		const successMsg = t(
			'avatarRemoved',
			'Avatar removed. Using Gravatar.'
		);
		ctx.profileMessage = successMsg;
		ctx.savedMessage = successMsg;
	} catch ( err ) {
		const errMsg = t( 'networkError', 'Network error. Please try again.' );
		ctx.profileError = errMsg;
		ctx.errorMessage = errMsg;
	}
}
