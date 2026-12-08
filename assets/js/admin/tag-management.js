/**
 * Tag management admin: select-all checkbox toggle, and the row toggle's
 * aria-expanded. Replaces the former inline <script>. jQuery is a dependency
 * (the page already loads it in admin).
 *
 * @package WPMediaVerse
 */
jQuery( function ( $ ) {
	$( '#cb-select-all-1, #cb-select-all-2' ).on( 'change', function () {
		var checked = $( this ).prop( 'checked' );
		$( 'input[name="tag_ids[]"]' ).prop( 'checked', checked );
	} );

	// Core's common.js expands the row on phones but never tells a screen reader.
	// Flip the button's own state, so it is right whichever handler runs first.
	$( 'tbody' ).on( 'click', '.toggle-row', function () {
		var $btn = $( this );
		$btn.attr( 'aria-expanded', 'true' === $btn.attr( 'aria-expanded' ) ? 'false' : 'true' );
	} );
} );
