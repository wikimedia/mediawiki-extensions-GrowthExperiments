const {
	createHomeModuleInstrumentation,
	useHomeInstrument,
} = require( './HomeInstrumentation.js' );

// GrowthExperiments\PersonalDashboard\CommunityUpdates renders this markup on the server.
// The module has no behavior module of its own, so the Home module instruments it.
const MODULE_ELEMENT_ID = 'ext.growthExperiments.communityUpdates';
const CALL_TO_ACTION_SELECTOR = '.ext-growthExperiments-CommunityUpdates__CallToAction__link';

/**
 * Send the CommunityUpdates module events when the module is on the page.
 *
 * @param {Promise<number|null>} firstContentfulPaint The first contentful paint of the page
 */
function setupCommunityUpdatesInstrumentation( firstContentfulPaint ) {
	const moduleElement = document.getElementById( MODULE_ELEMENT_ID );
	if ( !moduleElement ) {
		return;
	}
	const instrumentation = createHomeModuleInstrumentation(
		MODULE_ELEMENT_ID,
		'module_community_updates',
	);
	const callToAction = moduleElement.querySelector( CALL_TO_ACTION_SELECTOR );
	// The server puts the DB key of the call to action page in data-link-data.
	const ctaTarget = callToAction ? callToAction.dataset.linkData : null;
	const context = {
		// eslint-disable-next-line camelcase
		has_cta: callToAction !== null,
		// eslint-disable-next-line camelcase
		has_thumbnail: moduleElement.querySelector( '.cdx-card__thumbnail' ) !== null,
		// eslint-disable-next-line camelcase
		cta_target: ctaTarget,
	};

	moduleElement.addEventListener( 'click', ( e ) => {
		if ( e.target.closest( CALL_TO_ACTION_SELECTOR ) ) {
			// eslint-disable-next-line camelcase
			instrumentation.sendClick( 'module_community_updates_cta', { cta_target: ctaTarget } );
		}
	} );

	// The server renders the full module, so the user can use it from the first paint.
	// The time when this code runs is only the JS load time.
	firstContentfulPaint.then( ( readyMs ) => {
		// eslint-disable-next-line camelcase
		instrumentation.sendModuleReady( Object.assign( { ready_ms: readyMs }, context ) );
	} );
	instrumentation.recordModuleShownAfterVisibleOnce( context );
	useHomeInstrument( instrumentation );
}

module.exports = setupCommunityUpdatesInstrumentation;
