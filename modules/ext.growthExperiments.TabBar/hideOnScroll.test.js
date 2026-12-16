'use strict';

const setupHideOnScroll = require( './hideOnScroll.js' );

describe( 'setupHideOnScroll', () => {
	const WINDOW_HEIGHT = 800;
	const PAGE_HEIGHT = 5000;
	const MAX_SCROLL_POSITION = PAGE_HEIGHT - WINDOW_HEIGHT;
	let root;

	/**
	 * Scroll the window, and send the scroll event.
	 *
	 * @param {number} position
	 */
	function scrollTo( position ) {
		window.scrollY = position;
		window.dispatchEvent( new Event( 'scroll' ) );
	}

	function isHidden() {
		return root.classList.contains( 'mw-ge-tab-bar-hidden' );
	}

	/**
	 * Add a tab bar, and set up the hide on scroll.
	 *
	 * @param {number} [startPosition] The scroll position of the page at the start
	 */
	function render( startPosition = 0 ) {
		window.scrollY = startPosition;
		root = document.createElement( 'div' );
		root.innerHTML =
			'<nav class="mw-ge-tab-bar">' +
			'<a class="mw-ge-tab-bar__tab mw-ge-tab-bar__tab--home" href="#home"></a>' +
			'</nav>';
		document.body.appendChild( root );
		setupHideOnScroll( root );
	}

	beforeEach( () => {
		window.innerHeight = WINDOW_HEIGHT;
		Object.defineProperty( document.documentElement, 'scrollHeight', {
			configurable: true,
			value: PAGE_HEIGHT,
		} );
		// Do the update of each frame immediately.
		jest.spyOn( window, 'requestAnimationFrame' ).mockImplementation( ( callback ) => {
			callback( 0 );
			return 0;
		} );
		jest.spyOn( window, 'addEventListener' );
	} );

	afterEach( () => {
		// Remove the scroll listener of the test.
		window.addEventListener.mock.calls
			.filter( ( [ type ] ) => type === 'scroll' )
			.forEach( ( [ type, listener ] ) => window.removeEventListener( type, listener ) );
		jest.restoreAllMocks();
		root.remove();
		document.documentElement.classList.remove( 'overlay-enabled' );
		document.body.removeAttribute( 'style' );
		delete document.documentElement.scrollHeight;
		window.scrollY = 0;
	} );

	it( 'shows the bar at the start', () => {
		render( 1000 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'hides the bar when the page scrolls down', () => {
		render();
		scrollTo( 10 );
		expect( isHidden() ).toBe( true );
	} );

	it( 'keeps the bar hidden when the page scrolls up by less than 16px', () => {
		render();
		scrollTo( 500 );
		scrollTo( 490 );
		scrollTo( 485 );
		expect( isHidden() ).toBe( true );
	} );

	it( 'shows the bar when the page scrolls up by 16px or more', () => {
		render();
		scrollTo( 500 );
		scrollTo( 490 );
		scrollTo( 484 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'counts the scroll up from the lowest position', () => {
		render();
		scrollTo( 500 );
		scrollTo( 490 );
		scrollTo( 495 );
		scrollTo( 484 );
		expect( isHidden() ).toBe( true );
		scrollTo( 479 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'hides the bar again when the page scrolls down after it shows', () => {
		render();
		scrollTo( 500 );
		scrollTo( 400 );
		scrollTo( 401 );
		expect( isHidden() ).toBe( true );
	} );

	it( 'shows the bar at the top of the page', () => {
		render( 100 );
		scrollTo( 110 );
		scrollTo( 0 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'does not show the bar when the page bounces past the end', () => {
		render( MAX_SCROLL_POSITION - 100 );
		scrollTo( MAX_SCROLL_POSITION + 60 );
		scrollTo( MAX_SCROLL_POSITION );
		expect( isHidden() ).toBe( true );
	} );

	it( 'does not change the bar when the window height changes', () => {
		render( 1000 );
		scrollTo( 2000 );
		// The address bar of the browser hides, and the window gets taller.
		window.innerHeight = WINDOW_HEIGHT + 50;
		scrollTo( 1950 );
		expect( isHidden() ).toBe( true );
		scrollTo( 1940 );
		expect( isHidden() ).toBe( true );
	} );

	it( 'does not change the bar when an overlay opens and closes', () => {
		render( 1000 );
		document.documentElement.classList.add( 'overlay-enabled' );
		scrollTo( 1 );
		expect( isHidden() ).toBe( false );
		document.documentElement.classList.remove( 'overlay-enabled' );
		scrollTo( 1000 );
		expect( isHidden() ).toBe( false );
		scrollTo( 1010 );
		expect( isHidden() ).toBe( true );
	} );

	it( 'does not change the bar when a Codex dialog locks the scroll on iOS', () => {
		render( 100 );
		scrollTo( 1000 );
		expect( isHidden() ).toBe( true );
		// The dialog opens. The body is fixed, and the page goes to the top.
		document.body.style.position = 'fixed';
		document.body.style.overflow = 'hidden';
		scrollTo( 0 );
		expect( isHidden() ).toBe( true );
		// The dialog closes, and scrolls back to the old position.
		document.body.style.removeProperty( 'position' );
		document.body.style.removeProperty( 'overflow' );
		scrollTo( 1000 );
		expect( isHidden() ).toBe( true );
		scrollTo( 984 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'does not hide the bar when it contains the keyboard focus', () => {
		render();
		root.querySelector( '.mw-ge-tab-bar__tab' ).focus();
		scrollTo( 100 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'hides the bar when a tab has the focus from a tap', () => {
		// jsdom matches :focus-visible for all focus. A tap gives a focus that
		// does not show.
		render();
		const tab = root.querySelector( '.mw-ge-tab-bar__tab' );
		jest.spyOn( tab, 'matches' ).mockImplementation(
			( selector ) => selector !== ':focus-visible',
		);
		tab.focus();
		scrollTo( 100 );
		expect( isHidden() ).toBe( true );
	} );

	it( 'does not hide the bar with focus when :focus-visible is not known', () => {
		render();
		const tab = root.querySelector( '.mw-ge-tab-bar__tab' );
		jest.spyOn( tab, 'matches' ).mockImplementation( () => {
			throw new SyntaxError( 'unknown pseudo-class' );
		} );
		tab.focus();
		scrollTo( 100 );
		expect( isHidden() ).toBe( false );
	} );

	it( 'does nothing without a tab bar', () => {
		root = document.createElement( 'div' );
		document.body.appendChild( root );
		setupHideOnScroll( root );
		scrollTo( 100 );
		expect( isHidden() ).toBe( false );
	} );
} );
