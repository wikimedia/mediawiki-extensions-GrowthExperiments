import Homepage from '../pageObjects/SpecialHomepage.page';
import KeepGoingModule from '../pageObjects/KeepGoing.module';

const homepage = new Homepage();
const keepGoingModule = new KeepGoingModule();

/* eslint-disable camelcase */
const negativeModelPrediction = {
	check_type: 'tone',
	details: {},
	language: 'en',
	model_name: 'edit-check',
	model_version: 'v1',
	page_title: 'Eldfjall',
	prediction: false,
	probability: 0.752,
	status_code: 200,
};
/* eslint-enable camelcase */

// The parts of the VE API that moveVECaretToEndOf() and replaceVEParagraph() use
interface VEWindow {
	ve: {
		init: { target: { getSurface(): {
			getModel(): {
				setLinearSelection( range: unknown ): void;
				getLinearFragment( range: unknown ): { insertContent( content: string ): void };
			};
			getView(): { focus(): void };
		}; }; };
		Range: new ( from: number, to?: number ) => unknown;
	};
	$: ( element: HTMLElement ) => {
		data( key: 'view' ): { getModel(): { getRange(): { start: number; end: number } } };
	};
}

function getVEContext( $paragraph: JQuery<HTMLElement> ): {
	win: VEWindow;
	range: { start: number; end: number };
} {
	const win = $paragraph[ 0 ].ownerDocument.defaultView as unknown as VEWindow;
	// Use the jQuery of the page, because VE keeps its data there.
	const range = win.$( $paragraph[ 0 ] ).data( 'view' ).getModel().getRange();
	return { win, range };
}

/**
 * Put the VE caret at the end of a paragraph in the VE surface, and focus the surface.
 *
 * VE can focus the surface before cy.type() runs. Then cy.type() does not click and types
 * at the VE caret, which is not always in the paragraph. The {moveToEnd} key does not help,
 * because it moves the caret to the end of the full document. See T449922.
 *
 * @param {jQuery} $paragraph The paragraph in the VE surface
 */
function moveVECaretToEndOf( $paragraph: JQuery<HTMLElement> ): void {
	const { win, range } = getVEContext( $paragraph );
	const surface = win.ve.init.target.getSurface();
	surface.getModel().setLinearSelection( new win.ve.Range( range.end ) );
	surface.getView().focus();
}

/**
 * Replace the content of a paragraph in the VE surface through the VE model.
 *
 * @param {jQuery} $paragraph The paragraph in the VE surface
 * @param {string} text The new content
 */
function replaceVEParagraph( $paragraph: JQuery<HTMLElement>, text: string ): void {
	const { win, range } = getVEContext( $paragraph );
	win.ve.init.target.getSurface().getModel()
		.getLinearFragment( new win.ve.Range( range.start, range.end ) ).insertContent( text );
}

// The VE toolbar is always in the viewport, because it floats when the page scrolls.
// Thus, do not let cy.click() scroll to the save button. When the page is only a little
// taller than the viewport, the scroll makes the toolbar float and stop floating again
// and again. Then cy.click() sees a moving button and times out. See T449922.
const saveButtonClickOptions = { scrollBehavior: false as const };

describe( 'Revise Tone', () => {

	beforeEach( () => {
		for ( const title of [ 'Kristallsee', 'Eldfjall' ] ) {
			cy.readFile( `cypress/support/setupFixtures/pages/${ title }` ).then( ( text: string ) => {
				cy.task( 'MwApi:EditAsAdmin', { title, text, summary: 'Reset the Revise Tone test page' } );
			} );
		}
		cy.loginAsUser( 'GE-Alice' );
		// This spec tests Special:Homepage. Turn off Home, so that Special:Homepage
		// does not redirect to Special:Home. See GrowthExperiments.LocalSettings.php.
		// Set the cookie after cy.loginAsUser, because cy.session clears the cookies.
		cy.setCookie( 'GECypressNoHome', '1' );
		cy.setUserOptions( {
			'growthexperiments-revisetone-onboarding': '0',
			'growthexperiments-homepage-se-filters': JSON.stringify( [ 'revise-tone', 'image-recommendation' ] ),
			'growthexperiments-levelingup-tasktype-prompt-optouts': JSON.stringify( [ 'revise-tone' ] ),
		} );
	} );

	describe( 'On desktop', () => {

		it( 'Shows the Revise Tone Edit Check', () => {
			cy.visit( 'index.php?title=Special:Homepage' );
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Kristallsee' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsCardLink.click();

			cy.get( '.ext-growthExperiments-ReviseToneOnboarding' ).should( 'be.visible' );
			cy.get( '.close-all-button button' ).should( 'be.visible' ).click();

			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );
			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'have.length', 1 );
		} );

		it( 'Closes the Editor when declining Edits and suggests a new task', () => {
			cy.visit( 'index.php?title=Special:Homepage' );
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Kristallsee' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsCardLink.click();

			cy.get( '.ext-growthExperiments-ReviseToneOnboarding' ).should( 'be.visible' );
			cy.get( '.ext-growthExperiments-OnboardingDialog__header__top__button' ).click();

			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );
			cy.get( '.ve-ui-editCheckActionWidget' ).contains( 'a', 'Decline' ).click();
			cy.get( '.ve-ui-editCheckActionWidget' ).find( 'input[value=appropriate]' ).click();
			cy.get( '.ve-ui-editCheckActionWidget' ).contains( 'button', 'Submit' ).should( 'not.be.disabled' ).click();

			keepGoingModule.postEditDrawer.should( 'be.visible' );
			keepGoingModule.smallTaskCardLink.should( 'have.attr', 'href' );
		} );

		it( 'Shows the Revise Tone Edit Check and tags edits', () => {
			cy.visit( 'index.php?title=Special:Homepage' );
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Kristallsee' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsCardLink.click();

			cy.get( '.ext-growthExperiments-ReviseToneOnboarding', { timeout: 60000 } ).should( 'be.visible' );
			cy.get( '.ext-growthExperiments-OnboardingDialog__header__top__button' ).click();

			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );
			cy.get( '.ve-ui-editCheckActionWidget' ).contains( 'a', 'Revise' ).click();

			const response = { predictions: [ negativeModelPrediction ] };
			cy.intercept( 'POST', '**/models/edit-check:predict*', { body: response } ).as( 'getEditCheckPrediction' );
			const newParagraph = 'Kristallsee attracts approximately 25,000 visitors annually, primarily during the summer months from June to September.';
			cy.contains( '.ve-ce-surface h2', 'Tourism and Recreation' ).next( 'p' ).then( ( $p ) => replaceVEParagraph( $p, newParagraph ) );
			cy.contains( '.ve-ce-surface h2', 'Tourism and Recreation' ).next( 'p' ).should( 'have.text', newParagraph );

			cy.get( '.ve-ui-toolbar-saveButton' ).should( 'be.visible' ).click( saveButtonClickOptions );
			cy.get( '.ve-ui-mwSaveDialog .oo-ui-processDialog-actions-primary' ).should( 'be.visible' ).click();

			keepGoingModule.postEditDrawer.should( 'be.visible' );
			keepGoingModule.smallTaskCardLink.should( 'have.attr', 'href' );
			cy.assertTagsOfCurrentPageRevision( [ 'newcomer task', 'newcomer task revise tone' ] );

			cy.window().its( 'mw.config' ).invoke( 'get', 'wgCurRevisionId' ).then( ( taskRevisionId ) => {
				cy.scrollTo( 'top' );
				cy.get( '#ca-ve-edit' ).should( 'be.visible' ).click();
				cy.get( 'html.ve-active' );
				cy.contains( '.ve-ce-surface h2', 'Ecology' ).next( 'p' ).then( moveVECaretToEndOf ).type( ' Follow-up edit.' );
				cy.get( '.ve-ui-toolbar-saveButton' ).should( 'be.visible' ).click( saveButtonClickOptions );
				cy.get( '.ve-ui-mwSaveDialog .oo-ui-processDialog-actions-primary' ).should( 'be.visible' ).click();
				cy.window().its( 'mw.config' ).invoke( 'get', 'wgCurRevisionId' ).should( 'not.equal', taskRevisionId );
			} );
			cy.assertTagsOfCurrentPageRevision( [ 'visualeditor' ], [ 'newcomer task', 'newcomer task revise tone' ] );
		} );
	} );

	describe( 'On mobile', () => {

		it( 'Shows the Revise Tone Edit Check', () => {
			cy.viewport( 360, 780 );
			cy.visit( 'index.php?title=Special:Homepage/suggested-edits&mobileaction=toggle_view_mobile' );
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Kristallsee' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsNextButton.click();
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Eldfjall' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsCardLink.click();

			cy.get( '.ext-growthExperiments-ReviseToneOnboarding' ).should( 'be.visible' );
			cy.get( '.close-all-button button' ).should( 'be.visible' ).click();

			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );

			// assert that it did not blink out of existence again:
			// eslint-disable-next-line cypress/no-unnecessary-waiting
			cy.wait( 1000 );
			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );
			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'have.length', 1 );

			// assert that it was scrolled into view:
			cy.get( '.ve-ui-editCheck-gutter-action-warning .oo-ui-image-warning' ).should( 'be.visible' );
		} );

		it( 'Closes the Editor when declining Edits and suggests a new task', () => {
			cy.visit( 'index.php?title=Special:Homepage/suggested-edits&mobileaction=toggle_view_mobile' );
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Kristallsee' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsNextButton.click();
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Eldfjall' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsCardLink.click();

			cy.get( '.ext-growthExperiments-ReviseToneOnboarding' ).should( 'be.visible' );
			cy.get( '.ext-growthExperiments-OnboardingDialog__header__top__button' ).click();

			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );
			cy.get( '.ve-ui-editCheckActionWidget' ).contains( 'a', 'Decline' ).click();
			cy.get( '.ve-ui-editCheckActionWidget' ).find( 'input[value=appropriate]' ).click();

			/*
			 * In ve.ui.PositionedTargetToolbar.js:246:22 there is a timeout after which the surface
			 * is still accessed. So we need to wait for that timeout to resolve.
			 * The timeout is OO.ui.theme.getDialogTransitionDuration(), which is 250ms wikimediaui.
			 */
			// eslint-disable-next-line cypress/no-unnecessary-waiting
			cy.wait( 250 );
			cy.get( '.ve-ui-editCheckActionWidget' ).contains( 'button', 'Submit' ).should( 'not.be.disabled' ).click();

			keepGoingModule.postEditDrawer.should( 'be.visible' );
			keepGoingModule.smallTaskCardLink.should( 'have.attr', 'href' );
		} );

		it( 'Shows the Revise Tone Edit Check and tags edits', () => {
			cy.visit( 'index.php?title=Special:Homepage/suggested-edits&mobileaction=toggle_view_mobile' );
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Kristallsee' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsNextButton.click();
			homepage.suggestedEditsCardTitle.should( 'have.text', 'Eldfjall' );
			homepage.suggestedEditsCardLink.should( 'not.have.attr', 'href', '#' );
			homepage.suggestedEditsCardLink.click();

			cy.get( '.ext-growthExperiments-ReviseToneOnboarding' ).should( 'be.visible' );
			cy.get( '.close-all-button button' ).should( 'be.visible' ).click();

			cy.get( '.ve-ui-editCheckActionWidget' ).should( 'be.visible' );
			cy.get( '.ve-ui-editCheckActionWidget' ).contains( 'a', 'Revise' ).click();

			const response = { predictions: [ negativeModelPrediction ] };
			cy.intercept( 'POST', '**/models/edit-check:predict*', { body: response } ).as( 'getEditCheckPrediction' );
			const newParagraph = 'Eldfjall attracts approximately 25,000 visitors annually, primarily during the summer months from June to September.';
			cy.contains( '.ve-ce-surface h2', 'Tourism and Hiking' ).next( 'p' ).then( ( $p ) => replaceVEParagraph( $p, newParagraph ) );
			cy.contains( '.ve-ce-surface h2', 'Tourism and Hiking' ).next( 'p' ).should( 'have.text', newParagraph );

			cy.get( '.ve-ui-toolbar-saveButton' ).should( 'be.visible' ).click( saveButtonClickOptions );
			cy.get( '.ve-ui-mwSaveDialog .oo-ui-processDialog-actions-primary' ).should( 'be.visible' ).click();

			keepGoingModule.postEditDrawer.should( 'be.visible' );
			keepGoingModule.smallTaskCardLink.should( 'have.attr', 'href' );
			cy.assertTagsOfCurrentPageRevision( [ 'newcomer task', 'newcomer task revise tone' ] );
		} );
	} );
} );
