/**
 * Album owner: put the items of an album in another order, by dragging or with the move buttons.
 *
 * The "Reorder" button switches the grid ([data-mvs-order], which carries the save URL) into arranging: every item
 * shows its two move buttons (keyboard and touch) and can be dragged. Each change saves itself.
 *
 * Everything is delegated and read at dispatch time, so a grid swapped in by client-side navigation works too.
 *
 * @package WPMediaVerse
 */
( function () {
	'use strict';

	var i18n = ( window.mvsAlbumOrder || {} ).i18n || {};
	var ITEM = '[data-mvs-order-item]';
	var dragged = null;
	var saving = Promise.resolve();
	var timer = 0;

	function items( list ) {
		return Array.prototype.slice.call( list.querySelectorAll( ':scope > ' + ITEM ) );
	}

	function ids( list ) {
		return items( list ).map( function ( el ) {
			return parseInt( el.dataset.mvsOrderItem, 10 );
		} );
	}

	function say( text ) {
		var status = document.querySelector( '[data-mvs-order-status]' );
		if ( status ) {
			status.textContent = text || '';
		}
	}

	// The first item cannot move back, the last cannot move on.
	function syncEnds( list ) {
		items( list ).forEach( function ( el, i, all ) {
			var buttons = el.querySelectorAll( '[data-mvs-move]' );
			buttons[ 0 ].disabled = 0 === i;
			buttons[ 1 ].disabled = i === all.length - 1;
		} );
	}

	function arrange( list, on ) {
		list.classList.toggle( 'is-arranging', on );
		items( list ).forEach( function ( el ) {
			el.draggable = on;
		} );
		if ( on ) {
			syncEnds( list );
			list.mvsSavedOrder = ids( list );
		}
	}

	// One save at a time, a moment after the last move, so quick moves send one request and never overtake each other.
	function save( list ) {
		syncEnds( list );
		window.clearTimeout( timer );
		timer = window.setTimeout( function () {
			saving = saving.then( function () {
				var order = ids( list );
				if ( order.join() === list.mvsSavedOrder.join() ) {
					return;
				}
				return window.mvsRest.restFetch( list.dataset.mvsOrder, { method: 'PUT', body: { order: order } } ).then( function ( res ) {
					if ( ! res.ok ) {
						throw new Error();
					}
					// Items that arrived while this was saving stay in the known order, after these.
					list.mvsSavedOrder = order.concat( list.mvsSavedOrder.filter( function ( id ) {
						return -1 === order.indexOf( id );
					} ) );
					// The lightbox steps through the page's order.
					window.mvsGridRegistry = order.slice();
					say( i18n.saved );
				} ).catch( function () {
					var byId = {};
					items( list ).forEach( function ( el ) {
						byId[ el.dataset.mvsOrderItem ] = el;
					} );
					list.mvsSavedOrder.forEach( function ( id ) {
						list.appendChild( byId[ id ] );
					} );
					syncEnds( list );
					say( i18n.failed );
				} );
			} );
		}, 500 );
	}

	document.addEventListener( 'click', function ( e ) {
		var toggle = e.target.closest( '[data-mvs-order-toggle]' );
		var list = document.querySelector( '[data-mvs-order]' );
		if ( toggle && list ) {
			var on = 'true' !== toggle.getAttribute( 'aria-pressed' );
			toggle.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			toggle.querySelector( '[data-mvs-order-label]' ).textContent = on ? i18n.done : i18n.reorder;
			arrange( list, on );
			say( on ? i18n.help : '' );
			return;
		}

		var button = e.target.closest( '[data-mvs-move]' );
		if ( ! button ) {
			return;
		}
		var item = button.closest( ITEM );
		var back = 'back' === button.dataset.mvsMove;
		var other = back ? item.previousElementSibling : item.nextElementSibling;
		if ( ! other ) {
			return;
		}
		item.parentElement.insertBefore( item, back ? other : other.nextElementSibling );
		save( item.parentElement );
		// Moving an element drops its focus; at an end the button that still works takes it.
		( button.disabled ? item.querySelector( '[data-mvs-move]:not(:disabled)' ) : button )?.focus();
		say( ( i18n.position || '' ).replace( '%1$s', items( item.parentElement ).indexOf( item ) + 1 ).replace( '%2$s', items( item.parentElement ).length ) );
	} );

	document.addEventListener( 'dragstart', function ( e ) {
		dragged = e.target.closest ? e.target.closest( '.is-arranging > ' + ITEM ) : null;
		if ( dragged ) {
			dragged.classList.add( 'is-dragging' );
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData( 'text/plain', dragged.dataset.mvsOrderItem );
		}
	} );
	document.addEventListener( 'dragover', function ( e ) {
		if ( ! dragged ) {
			return;
		}
		e.preventDefault();
		var over = e.target.closest( ITEM );
		if ( ! over || over === dragged || over.parentElement !== dragged.parentElement ) {
			return;
		}
		// Coming from before it: land after it, and the other way round. The same in every layout and writing direction.
		var after = dragged.compareDocumentPosition( over ) & window.Node.DOCUMENT_POSITION_FOLLOWING;
		over.parentElement.insertBefore( dragged, after ? over.nextElementSibling : over );
	} );
	document.addEventListener( 'drop', function ( e ) {
		if ( dragged ) {
			e.preventDefault();
		}
	} );
	document.addEventListener( 'dragend', function () {
		if ( dragged ) {
			dragged.classList.remove( 'is-dragging' );
			save( dragged.parentElement );
			dragged = null;
		}
	} );

	// Load More appended items while arranging: they join in at the end. The saved order only grows; taking it from
	// the page again would count a move that is still waiting to be saved as saved, and it would be lost.
	document.addEventListener( 'mvs:items-appended', function ( e ) {
		var list = e.target;
		if ( list.classList && list.classList.contains( 'is-arranging' ) ) {
			items( list ).forEach( function ( el ) {
				var id = parseInt( el.dataset.mvsOrderItem, 10 );
				el.draggable = true;
				if ( -1 === list.mvsSavedOrder.indexOf( id ) ) {
					list.mvsSavedOrder.push( id );
				}
			} );
			syncEnds( list );
		}
	} );
} )();
