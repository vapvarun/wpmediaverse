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

/**
 * The form of a tag name that Explore's ?mvs_tag= finds.
 *
 * WordPress turns a space in a tag query var into "+" (its "all of these tags" form), so "lake district" was
 * looked up as "lake+district" and found nothing. Spaces become dashes, as in the slug WordPress made from the
 * name; the server's slug lookup sanitizes the rest (case, accents, punctuation) the same way it did then.
 *
 * @param {string} name Tag name as REST returns it.
 * @return {string} Slug form for the ?mvs_tag= filter.
 */
export function tagSlug( name ) {
	return String( name || '' )
		.trim()
		.replace( /\s+/g, '-' );
}
