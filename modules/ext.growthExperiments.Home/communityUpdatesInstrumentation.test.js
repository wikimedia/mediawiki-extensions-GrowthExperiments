'use strict';

jest.mock( './HomeInstrumentation.js', () => {
	const actual = jest.requireActual( './HomeInstrumentation.js' );
	return Object.assign( {}, actual, { useHomeInstrument: jest.fn() } );
} );

const { useHomeInstrument } = require( './HomeInstrumentation.js' );
const setupCommunityUpdatesInstrumentation = require( './communityUpdatesInstrumentation.js' );

/**
 * Stand-in for IntersectionObserver, which jsdom does not provide. The test fires the
 * callback by hand through trigger().
 */
class IntersectionObserverMock {
	constructor( callback ) {
		this.callback = callback;
		this.observe = jest.fn();
		this.unobserve = jest.fn();
		IntersectionObserverMock.instances.push( this );
	}

	trigger( intersectionRatio ) {
		this.callback( [ { intersectionRatio } ], this );
	}
}
IntersectionObserverMock.instances = [];

/**
 * Render the module markup like GrowthExperiments\PersonalDashboard\CommunityUpdates.
 *
 * @param {Object} [options]
 * @param {boolean} [options.cta=true] Render the call to action link
 * @param {boolean} [options.thumbnail=false] Render the thumbnail
 */
function renderModule( { cta = true, thumbnail = false } = {} ) {
	const thumbnailHtml = thumbnail ?
		'<div class="cdx-card__thumbnail"><div class="cdx-thumbnail__image"></div></div>' : '';
	const ctaHtml = cta ?
		'<a href="/wiki/Project:Event" class="ext-growthExperiments-CommunityUpdates__CallToAction__link" ' +
		'data-link-id="community-updates-cta" data-link-data="Project:Event"><span>Join</span></a>' : '';
	document.body.innerHTML = `
		<div id="ext.growthExperiments.communityUpdates" class="personal-dashboard-module">
			<div class="cdx-card"><div class="cdx-card-content">
				${ thumbnailHtml }
				<div class="cdx-card__text__title">Title</div>
				<div class="cdx-card__text__description">Body</div>
				${ ctaHtml }
			</div></div>
		</div>`;
}

/**
 * @param {Object} eventSender
 * @param {string} action
 * @return {Object}
 */
function actionContext( eventSender, action ) {
	const call = eventSender.send.mock.calls.find( ( [ sentAction ] ) => sentAction === action );
	return JSON.parse( call[ 1 ].action_context );
}

/**
 * Let the pending promise callbacks run.
 *
 * @return {Promise<void>}
 */
function settle() {
	return new Promise( ( resolve ) => {
		setTimeout( resolve, 0 );
	} );
}

/**
 * Run the setup and return an event sender registered with the instrumentation.
 *
 * @param {number|null} [firstContentfulPaint=346] The first contentful paint of the page
 * @return {Object}
 */
function setupAndRegisterSender( firstContentfulPaint = 346 ) {
	setupCommunityUpdatesInstrumentation( Promise.resolve( firstContentfulPaint ) );
	const instrumentation = useHomeInstrument.mock.calls[ 0 ][ 0 ];
	const eventSender = { send: jest.fn() };
	instrumentation( eventSender );
	return eventSender;
}

/**
 * @param {Object} eventSender
 * @return {string[]}
 */
function sentActions( eventSender ) {
	return eventSender.send.mock.calls.map( ( [ action ] ) => action );
}

describe( 'CommunityUpdates instrumentation', () => {
	beforeEach( () => {
		IntersectionObserverMock.instances = [];
		global.IntersectionObserver = IntersectionObserverMock;
		useHomeInstrument.mockClear();
		// The JS load time must not end up in ready_ms.
		jest.spyOn( performance, 'now' ).mockReturnValue( 789.4 );
	} );

	afterEach( () => {
		delete global.IntersectionObserver;
		document.body.innerHTML = '';
		jest.restoreAllMocks();
	} );

	it( 'does nothing when the module is not on the page', () => {
		setupCommunityUpdatesInstrumentation( Promise.resolve( 346 ) );

		expect( useHomeInstrument ).not.toHaveBeenCalled();
		expect( IntersectionObserverMock.instances ).toHaveLength( 0 );
	} );

	it( 'sends module_ready with the first contentful paint and the module context', async () => {
		renderModule();

		const eventSender = setupAndRegisterSender();
		await settle();

		expect( eventSender.send ).toHaveBeenCalledWith( 'module_ready', {
			// eslint-disable-next-line camelcase
			action_context: JSON.stringify( {
				// eslint-disable-next-line camelcase
				ready_ms: 346,
				// eslint-disable-next-line camelcase
				has_cta: true,
				// eslint-disable-next-line camelcase
				has_thumbnail: false,
				// eslint-disable-next-line camelcase
				cta_target: 'Project:Event',
			} ),
			// eslint-disable-next-line camelcase
			element_friendly_name: 'module_community_updates',
		}, [] );
	} );

	it( 'sends module_shown with the module context when half of the module is visible', () => {
		renderModule();
		const eventSender = setupAndRegisterSender();

		IntersectionObserverMock.instances[ 0 ].trigger( 0.5 );

		expect( eventSender.send ).toHaveBeenCalledWith( 'module_shown', {
			// eslint-disable-next-line camelcase
			element_friendly_name: 'module_community_updates',
			// eslint-disable-next-line camelcase
			action_context: JSON.stringify( {
				// eslint-disable-next-line camelcase
				has_cta: true,
				// eslint-disable-next-line camelcase
				has_thumbnail: false,
				// eslint-disable-next-line camelcase
				cta_target: 'Project:Event',
			} ),
		}, [] );
	} );

	it( 'sends module_ready only when the first contentful paint is known', () => {
		renderModule();

		const eventSender = setupAndRegisterSender();

		expect( sentActions( eventSender ) ).not.toContain( 'module_ready' );
	} );

	it( 'sends ready_ms as null when the page has no first contentful paint', async () => {
		renderModule();

		const eventSender = setupAndRegisterSender( null );
		await settle();

		expect( actionContext( eventSender, 'module_ready' ).ready_ms ).toBeNull();
	} );

	it( 'reports a thumbnail when the module has one', async () => {
		renderModule( { thumbnail: true } );

		const eventSender = setupAndRegisterSender();
		await settle();

		expect( actionContext( eventSender, 'module_ready' ).has_thumbnail ).toBe( true );
	} );

	it( 'reports no call to action and no target when the module has no call to action', async () => {
		renderModule( { cta: false } );

		const eventSender = setupAndRegisterSender();
		await settle();

		expect( actionContext( eventSender, 'module_ready' ) ).toEqual( {
			// eslint-disable-next-line camelcase
			ready_ms: 346,
			// eslint-disable-next-line camelcase
			has_cta: false,
			// eslint-disable-next-line camelcase
			has_thumbnail: false,
			// eslint-disable-next-line camelcase
			cta_target: null,
		} );
	} );

	it( 'sends a click when the user clicks the call to action', () => {
		renderModule();
		const eventSender = setupAndRegisterSender();
		// jsdom cannot follow the link. The module listener runs before this one.
		document.addEventListener( 'click', ( e ) => e.preventDefault(), { once: true } );

		document.querySelector( '.ext-growthExperiments-CommunityUpdates__CallToAction__link span' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true } ) );

		expect( eventSender.send ).toHaveBeenCalledWith( 'click', {
			// eslint-disable-next-line camelcase
			element_friendly_name: 'module_community_updates_cta',
			// eslint-disable-next-line camelcase
			action_context: JSON.stringify( { cta_target: 'Project:Event' } ),
		}, [] );
	} );

	it( 'does not send a click for other parts of the module', async () => {
		renderModule();
		const eventSender = setupAndRegisterSender();
		await settle();

		document.querySelector( '.cdx-card__text__description' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( sentActions( eventSender ) ).toEqual( [ 'module_ready' ] );
	} );
} );
