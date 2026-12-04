'use strict';

const setupSearchTab = require( './searchTab.js' );

describe( 'setupSearchTab', () => {
	let root, searchButtonClick;

	/**
	 * Add a tab bar and a Minerva header.
	 *
	 * @param {Object} options
	 * @param {boolean} [options.searchButton] Add the header search button
	 * @param {boolean} [options.searchButtonHidden] Hide the header search button,
	 *  as Minerva does on a screen of 640px or wider
	 * @param {boolean} [options.searchField] Add the header search field
	 */
	function render( { searchButton = false, searchButtonHidden = false, searchField = false } ) {
		root = document.createElement( 'div' );
		// The hash links prevent a jsdom navigation when a click is not cancelled.
		root.innerHTML =
			'<header class="minerva-header"><form class="minerva-search-form">' +
			( searchField ? '<input class="cdx-text-input__input" id="searchInput">' : '' ) +
			( searchButton ?
				'<button id="searchIcon"' + ( searchButtonHidden ? ' style="display: none;"' : '' ) +
				'></button>' : '' ) +
			'</form></header>' +
			'<nav class="mw-ge-tab-bar">' +
			'<a class="mw-ge-tab-bar__tab mw-ge-tab-bar__tab--home" href="#home">' +
			'<span class="mw-ge-tab-bar__icon"></span></a>' +
			'<a class="mw-ge-tab-bar__tab mw-ge-tab-bar__tab--search" href="#search">' +
			'<span class="mw-ge-tab-bar__icon"></span></a>' +
			'</nav>';
		searchButtonClick = jest.fn( ( event ) => event.preventDefault() );
		if ( searchButton ) {
			root.querySelector( '#searchIcon' ).addEventListener( 'click', searchButtonClick );
		}
		document.body.appendChild( root );
		setupSearchTab( root );
	}

	/**
	 * Click an element, and return the event.
	 *
	 * @param {string} selector
	 * @param {Object} [eventInit] More properties of the event, for example modifier keys
	 * @return {MouseEvent}
	 */
	function click( selector, eventInit = {} ) {
		const event = new MouseEvent( 'click', Object.assign( { bubbles: true, cancelable: true }, eventInit ) );
		root.querySelector( selector ).dispatchEvent( event );
		return event;
	}

	afterEach( () => {
		root.remove();
	} );

	it( 'sends a click on the Search tab to the header search button', () => {
		render( { searchButton: true, searchField: true } );

		const event = click( '.mw-ge-tab-bar__tab--search' );

		expect( searchButtonClick ).toHaveBeenCalledTimes( 1 );
		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).not.toBe( root.querySelector( '#searchInput' ) );
	} );

	it( 'sends a click on the icon of the Search tab to the header search button', () => {
		render( { searchButton: true } );

		const event = click( '.mw-ge-tab-bar__tab--search .mw-ge-tab-bar__icon' );

		expect( searchButtonClick ).toHaveBeenCalledTimes( 1 );
		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'focuses the header search field when the header search button is hidden', () => {
		render( { searchButton: true, searchButtonHidden: true, searchField: true } );

		const event = click( '.mw-ge-tab-bar__tab--search' );

		expect( searchButtonClick ).not.toHaveBeenCalled();
		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( root.querySelector( '#searchInput' ) );
	} );

	it( 'focuses the typeahead search input, which has no ID', () => {
		render( { searchButton: true, searchButtonHidden: true } );
		// The typeahead search replaces #searchInput with an input without the ID.
		const typeaheadInput = document.createElement( 'input' );
		typeaheadInput.className = 'cdx-text-input__input';
		root.querySelector( '.minerva-search-form' ).appendChild( typeaheadInput );

		const event = click( '.mw-ge-tab-bar__tab--search' );

		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( typeaheadInput );
	} );

	it( 'keeps the link without the header search button and search field', () => {
		render( {} );

		const event = click( '.mw-ge-tab-bar__tab--search' );

		expect( event.defaultPrevented ).toBe( false );
	} );

	it.each( [
		[ 'Ctrl', { ctrlKey: true } ],
		[ 'Meta', { metaKey: true } ],
		[ 'Shift', { shiftKey: true } ],
		[ 'Alt', { altKey: true } ],
		[ 'the middle button', { button: 1 } ],
	] )( 'keeps the link for a click with %s', ( _name, eventInit ) => {
		render( { searchButton: true, searchField: true } );

		const event = click( '.mw-ge-tab-bar__tab--search', eventInit );

		expect( searchButtonClick ).not.toHaveBeenCalled();
		expect( event.defaultPrevented ).toBe( false );
	} );

	it( 'gives the Search tab the button role and a dialog popup on a small screen', () => {
		render( { searchButton: true, searchField: true } );

		const searchTab = root.querySelector( '.mw-ge-tab-bar__tab--search' );
		expect( searchTab.getAttribute( 'role' ) ).toBe( 'button' );
		expect( searchTab.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
	} );

	it( 'gives the Search tab the button role without a popup on a wide screen', () => {
		render( { searchButton: true, searchButtonHidden: true, searchField: true } );

		const searchTab = root.querySelector( '.mw-ge-tab-bar__tab--search' );
		expect( searchTab.getAttribute( 'role' ) ).toBe( 'button' );
		expect( searchTab.hasAttribute( 'aria-haspopup' ) ).toBe( false );
	} );

	it( 'keeps the Search tab a link without the header search button and search field', () => {
		render( {} );

		expect( root.querySelector( '.mw-ge-tab-bar__tab--search' ).hasAttribute( 'role' ) ).toBe( false );
	} );

	it( 'opens the search for the Space key', () => {
		render( { searchButton: true } );
		const event = new KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } );

		root.querySelector( '.mw-ge-tab-bar__tab--search' ).dispatchEvent( event );

		expect( searchButtonClick ).toHaveBeenCalledTimes( 1 );
		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'does not change other keys', () => {
		render( { searchButton: true } );
		const event = new KeyboardEvent( 'keydown', { key: 'a', bubbles: true, cancelable: true } );

		root.querySelector( '.mw-ge-tab-bar__tab--search' ).dispatchEvent( event );

		expect( searchButtonClick ).not.toHaveBeenCalled();
		expect( event.defaultPrevented ).toBe( false );
	} );

	it( 'updates the popup when the screen width goes past the tablet breakpoint', () => {
		// jsdom does not have matchMedia.
		let onChange;
		window.matchMedia = jest.fn( () => ( {
			addEventListener: ( _type, listener ) => {
				onChange = listener;
			},
		} ) );
		try {
			render( { searchButton: true, searchField: true } );
			const searchTab = root.querySelector( '.mw-ge-tab-bar__tab--search' );
			expect( window.matchMedia ).toHaveBeenCalledWith( '(min-width: 640px)' );

			root.querySelector( '#searchIcon' ).style.display = 'none';
			onChange();
			expect( searchTab.hasAttribute( 'aria-haspopup' ) ).toBe( false );

			root.querySelector( '#searchIcon' ).style.display = '';
			onChange();
			expect( searchTab.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		} finally {
			delete window.matchMedia;
		}
	} );

	it( 'does not change a click on another tab', () => {
		render( { searchButton: true, searchField: true } );

		const event = click( '.mw-ge-tab-bar__tab--home' );

		expect( searchButtonClick ).not.toHaveBeenCalled();
		expect( event.defaultPrevented ).toBe( false );
	} );
} );
