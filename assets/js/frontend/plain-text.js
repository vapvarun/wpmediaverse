/**
 * Descriptions, and album and collection titles, are saved as filtered HTML (wp_kses_post), so an "&" a member
 * typed arrives from REST as "&amp;". Printing that as text shows "&amp;".
 *
 * plainText():    to show it as text: tags dropped, entities decoded.
 * editableText(): to put it back in an edit field: entities decoded, any tags kept as the member typed them.
 *
 * Both parse into inert nodes (a DOMParser document, a detached textarea), so nothing in the value runs or loads.
 */
/* global DOMParser */

export function plainText( html ) {
	return html
		? new DOMParser().parseFromString( String( html ), 'text/html' ).body
				.textContent
		: '';
}

export function editableText( html ) {
	if ( ! html ) {
		return '';
	}
	const area = document.createElement( 'textarea' );
	area.innerHTML = String( html );
	return area.value;
}
