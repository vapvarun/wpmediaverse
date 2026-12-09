/**
 * Lightbox stepping between grid tiles and into galleries.
 */

/**
 * The grid tile the lightbox steps to from the open one.
 *
 * Skips the open post's own gallery items: a list that shows each of them as a
 * tile (My Media) would otherwise step back into the gallery just left.
 *
 * @param {number[]} gridIds  Tile ids in screen order.
 * @param {number}   tileId   The tile the lightbox was opened from.
 * @param {number[]} groupIds Ids of the open post's gallery items (empty for a single item).
 * @param {number}   step     1 for Next, -1 for Previous.
 * @return {number} The tile id, or 0 at either end.
 */
export function neighbourTile( gridIds, tileId, groupIds, step ) {
	let i = gridIds.indexOf( tileId );
	if ( i < 0 ) {
		return 0;
	}
	for ( i += step; i >= 0 && i < gridIds.length; i += step ) {
		if ( ! groupIds.includes( gridIds[ i ] ) ) {
			return gridIds[ i ];
		}
	}
	return 0;
}

/**
 * Where a gallery opens: on the clicked photo, or at an edge when the lightbox
 * stepped into it from a neighbouring tile.
 *
 * @param {Object[]} items   The gallery's items.
 * @param {number}   mediaId The id the lightbox was asked to open.
 * @param {string}   enterAt 'start' or 'end' when stepped into, '' for a click.
 * @return {number} Index of the item to show.
 */
export function groupStart( items, mediaId, enterAt = '' ) {
	if ( 'end' === enterAt ) {
		return items.length - 1;
	}
	if ( 'start' === enterAt ) {
		return 0;
	}
	const at = items.findIndex( ( item ) => Number( item.id ) === Number( mediaId ) );
	return at > 0 ? at : 0;
}

/**
 * A gallery's items in the order the grid shows them.
 *
 * A list that shows each gallery photo as its own tile (My Media, newest first)
 * must step through them in screen order, or the first tile opens at the last
 * photo and Next jumps past the tiles beside it. A list with one tile per
 * gallery keeps the gallery's own order.
 *
 * @param {Object[]} items   The gallery's items.
 * @param {number[]} gridIds Tile ids in screen order.
 * @return {Object[]} The items, reordered only when two or more are tiles.
 */
export function orderLikeGrid( items, gridIds ) {
	const grid = gridIds.map( Number );
	const at = ( item ) => grid.indexOf( Number( item.id ) );
	if ( items.filter( ( item ) => at( item ) >= 0 ).length < 2 ) {
		return items;
	}
	const shown = items.filter( ( item ) => at( item ) >= 0 ).sort( ( a, b ) => at( a ) - at( b ) );
	return shown.concat( items.filter( ( item ) => at( item ) < 0 ) );
}
