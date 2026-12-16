'use strict';

// The design shows the bar again when the user scrolls up by this distance.
const SHOW_SCROLL_DISTANCE = 16;
const HIDDEN_CLASS = 'mw-ge-tab-bar-hidden';

/**
 * Hide the tab bar while the user scrolls down, and show it again when the user
 * scrolls up.
 *
 * The bar hides when the page scrolls down. It shows again when the page
 * scrolls up by 16px or more, or when the page is at the top. The server
 * renders the bar visible, so every new page starts with the bar visible.
 *
 * The scroll position stays between the top and the end of the page. On iOS,
 * the page can bounce past the end, and then come back. This movement is not
 * a scroll up by the user.
 *
 * Some changes of the scroll position are not a scroll by the user. These
 * changes only set a new start position, and the bar does not change:
 * - When the browser shows or hides its address bar, the height of the
 *   window changes. At the end of the page, the scroll position also changes.
 * - When MobileFrontend opens an overlay, it scrolls to the top of the page.
 *   When it closes the overlay, it scrolls back to the old position. The
 *   overlay covers the bar, and the bar keeps its state.
 * - When a Codex dialog or sheet opens, it locks the scroll of the page. It
 *   sets overflow: hidden on the body element. On iOS, it also sets
 *   position: fixed on the body element, and then the page goes to the top.
 *   When it closes, it scrolls back to the old position. The bar keeps its
 *   state.
 *
 * The bar does not hide when it contains the keyboard focus. If it hides, the
 * focus goes out of the bar. Chrome also gives the focus to a link when the
 * user taps it. When the user goes back to the page, the browser can restore
 * the page from the back/forward cache, and the link keeps this focus. This
 * focus does not show, so the bar can hide.
 *
 * The class on the root element hides the bar. The styles do the transition.
 *
 * @param {HTMLElement} root The element that contains the tab bar
 */
function setupHideOnScroll( root ) {
	const bar = root.querySelector( '.mw-ge-tab-bar' );
	if ( !bar ) {
		return;
	}
	const doc = root.ownerDocument;
	const view = doc.defaultView;
	const html = doc.documentElement;

	const getScrollPosition = () => {
		const maxScrollPosition = Math.max( 0, html.scrollHeight - view.innerHeight );
		return Math.min( Math.max( view.scrollY, 0 ), maxScrollPosition );
	};

	let lastScrollPosition = getScrollPosition();
	// The lowest position of the page since the last scroll down. The user
	// scrolls up from this position.
	let turnScrollPosition = lastScrollPosition;
	let lastWindowHeight = view.innerHeight;
	let wasScrollLocked = false;
	let isFrameRequested = false;

	// Is an overlay or a dialog open, with the scroll of the page locked?
	const isScrollLocked = () => html.classList.contains( 'overlay-enabled' ) ||
		doc.body.style.overflow === 'hidden';

	// Does the bar contain a focus that shows, for example from the keyboard?
	const hasVisibleFocus = () => {
		const focusedElement = doc.activeElement;
		if ( !focusedElement || !bar.contains( focusedElement ) ) {
			return false;
		}
		try {
			return focusedElement.matches( ':focus-visible' );
		} catch ( e ) {
			// The browser does not know :focus-visible (Safari before 15.4).
			return true;
		}
	};

	const update = () => {
		if ( isScrollLocked() ) {
			wasScrollLocked = true;
			return;
		}

		const scrollPosition = getScrollPosition();
		const isNewStart = wasScrollLocked || view.innerHeight !== lastWindowHeight;
		wasScrollLocked = false;
		lastWindowHeight = view.innerHeight;

		if ( scrollPosition <= 0 ) {
			root.classList.remove( HIDDEN_CLASS );
		} else if ( isNewStart ) {
			// Do not change the bar.
		} else if ( scrollPosition > lastScrollPosition ) {
			if ( !hasVisibleFocus() ) {
				root.classList.add( HIDDEN_CLASS );
			}
		} else if ( turnScrollPosition - scrollPosition >= SHOW_SCROLL_DISTANCE ) {
			root.classList.remove( HIDDEN_CLASS );
		}

		if ( isNewStart || scrollPosition > lastScrollPosition ) {
			turnScrollPosition = scrollPosition;
		}
		lastScrollPosition = scrollPosition;
	};

	// The browser can send many scroll events in one frame. Do the update one
	// time in each frame.
	view.addEventListener( 'scroll', () => {
		if ( isFrameRequested ) {
			return;
		}
		isFrameRequested = true;
		view.requestAnimationFrame( () => {
			isFrameRequested = false;
			update();
		} );
	}, { passive: true } );
}

module.exports = setupHideOnScroll;
