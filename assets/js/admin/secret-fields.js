/**
 * Credential fields on the settings page (Free and Pro): the "Remove" link and
 * the show/hide (eye) button.
 *
 * Show/hide flips the field between password and text so the owner can check a
 * pasted key before saving. It only ever shows what was typed on this page: a
 * stored key is never printed into the field.
 *
 * "Remove" link beside a saved API key or secret on the settings page.
 *
 * A saved key is never printed back into the form, so an empty field means
 * "keep it" and there was no way to clear one. Clicking Remove enables a hidden
 * input naming the option; the save then clears it
 * (SettingsHelper::secret_removal_requested). Clicking again (Undo) restores.
 *
 * @package WPMediaVerse
 */
( function () {
	'use strict';

	var i18n = window.wp && window.wp.i18n ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function ( text ) {
		return text;
	};

	document.addEventListener( 'click', function ( event ) {
		var reveal = event.target.closest( '.mvs-secret-reveal' );
		if ( reveal ) {
			var input = document.getElementById( reveal.getAttribute( 'aria-controls' ) );
			if ( ! input ) {
				return;
			}
			var show = 'password' === input.type;
			var icon = reveal.querySelector( '.dashicons' );
			input.type = show ? 'text' : 'password';
			reveal.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
			reveal.setAttribute( 'aria-label', reveal.getAttribute( show ? 'data-hide-label' : 'data-show-label' ) );
			if ( icon ) {
				icon.classList.toggle( 'dashicons-visibility', ! show );
				icon.classList.toggle( 'dashicons-hidden', show );
			}
			return;
		}

		var button = event.target.closest( '.mvs-secret-remove' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();

		var option = button.getAttribute( 'data-mvs-secret' );
		var marker = button.nextElementSibling;
		var field = document.getElementById( option ) || document.querySelector( '[name="' + option + '"]' );
		var removing = marker.disabled;

		if ( ! button.dataset.removeLabel ) {
			button.dataset.removeLabel = button.textContent;
			if ( field ) {
				button.dataset.placeholder = field.getAttribute( 'placeholder' ) || '';
			}
		}

		marker.disabled = ! removing;
		button.textContent = removing ? button.getAttribute( 'data-undo-label' ) : button.dataset.removeLabel;

		if ( field ) {
			field.value = '';
			field.disabled = removing;
			field.setAttribute(
				'placeholder',
				removing ? __( 'Will be removed when you save', 'wpmediaverse' ) : button.dataset.placeholder
			);
		}
	} );
} )();
