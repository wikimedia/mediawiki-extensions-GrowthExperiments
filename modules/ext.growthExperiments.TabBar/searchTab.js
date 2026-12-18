'use strict';

const router = require( 'mediawiki.router' );

// The min-width-breakpoint-tablet token. At this width, Minerva hides the header
// search button, and shows the header search field.
const TABLET_MEDIA_QUERY = '(min-width: 640px)';
// The route of the search dialog, as in enableSearchDialog() of mediawiki.page.ready.
const SEARCH_ROUTE = /\/search/;

/**
 * Does the screen show the header search field, and not the search dialog?
 *
 * @param {Window} view
 * @return {boolean}
 */
function isTabletWidth( view ) {
	return !!view.matchMedia && view.matchMedia( TABLET_MEDIA_QUERY ).matches;
}

/**
 * Get the search button in the Minerva header. On a small screen, the styles
 * of the tab bar hide this button, but it stays in the page.
 *
 * @param {Document} doc
 * @return {HTMLElement|null}
 */
function getSearchButton( doc ) {
	return doc.getElementById( 'searchIcon' );
}

/**
 * Get the search field in the Minerva header.
 *
 * The search field is #searchInput until the typeahead search loads. Then the
 * input of the typeahead search replaces it, without the ID. Both inputs have
 * the Codex class.
 *
 * @param {Document} doc
 * @return {HTMLInputElement|null}
 */
function getSearchField( doc ) {
	return doc.querySelector( '.minerva-header .minerva-search-form .cdx-text-input__input' );
}

/**
 * Make the Search tab of the tab bar open the Minerva search.
 *
 * On a small screen, Minerva has a search button in the header (#searchIcon).
 * Minerva connects this button to the search dialog with enableSearchDialog()
 * of mediawiki.page.ready. A second call for the Search tab replaces the search
 * route, and then the search dialog can fail to open. Thus, the Search tab
 * sends its click to the header button. The styles of the tab bar hide the
 * header button, because the Search tab replaces it.
 *
 * When the search dialog closes, enableSearchDialog() moves the focus back to
 * the header button. The button is hidden, and cannot get the focus. Thus, the
 * Search tab gets the focus.
 *
 * On a screen of 640px or wider, Minerva hides the header button, and shows a
 * search field in the header. The search dialog does not open at this width.
 * Thus, the Search tab moves the focus to the search field.
 *
 * The click and the focus must occur in the same event as the tap of the user.
 * Then iOS opens the on-screen keyboard.
 *
 * With JavaScript, the Search tab does an action in the page, and does not go
 * to a different page. Thus, it gets the button role, and it also works with
 * the Space key. On a small screen, it also gets aria-haspopup="dialog".
 *
 * Without the header button and the search field, the Search tab stays a link
 * to Special:Search. A click with a modifier key, or with a button other than
 * the primary button, also follows the link. For example, Ctrl+click opens
 * Special:Search in a new tab.
 *
 * @param {HTMLElement} root The element that contains the tab bar
 */
function setupSearchTab( root ) {
	const doc = root.ownerDocument;
	const view = doc.defaultView;
	let isSearchOpenedByTab = false;

	root.addEventListener( 'click', ( event ) => {
		const target = /** @type {Element} */ ( event.target );
		if ( !target.closest( '.mw-ge-tab-bar__tab--search' ) ) {
			return;
		}
		if (
			event.defaultPrevented || event.button !== 0 ||
			event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
		) {
			return;
		}

		if ( !isTabletWidth( view ) ) {
			const searchButton = getSearchButton( doc );
			if ( searchButton ) {
				event.preventDefault();
				isSearchOpenedByTab = true;
				searchButton.click();
			}
			return;
		}

		const searchField = getSearchField( doc );
		if ( searchField ) {
			event.preventDefault();
			searchField.focus();
		}
	} );

	const searchTab = root.querySelector( '.mw-ge-tab-bar__tab--search' );
	if ( !searchTab || ( !getSearchButton( doc ) && !getSearchField( doc ) ) ) {
		return;
	}

	// Move the focus only when the search route closes. The click on the header
	// button can fail to open the search dialog. Then a different route must not
	// move the focus.
	router.on( 'route', ( routeEvent ) => {
		if (
			isSearchOpenedByTab &&
			SEARCH_ROUTE.test( routeEvent.oldPath ) &&
			!SEARCH_ROUTE.test( routeEvent.path )
		) {
			isSearchOpenedByTab = false;
			// Do this after the search dialog closes, as enableSearchDialog() does.
			view.requestAnimationFrame( () => {
				searchTab.focus();
			} );
		}
	} );

	searchTab.setAttribute( 'role', 'button' );
	// A link does a click for the Enter key. A button also does a click for the
	// Space key.
	searchTab.addEventListener( 'keydown', ( event ) => {
		if ( event.key === ' ' ) {
			event.preventDefault();
			searchTab.click();
		}
	} );

	const updatePopup = () => {
		if ( !isTabletWidth( view ) && getSearchButton( doc ) ) {
			searchTab.setAttribute( 'aria-haspopup', 'dialog' );
		} else {
			searchTab.removeAttribute( 'aria-haspopup' );
		}
	};
	updatePopup();
	// The search dialog is available only below the tablet breakpoint. The
	// screen width can go past it, for example when the user turns the device.
	if ( view.matchMedia ) {
		view.matchMedia( TABLET_MEDIA_QUERY ).addEventListener( 'change', updatePopup );
	}
}

module.exports = setupSearchTab;
