'use strict';

jest.mock( './codex.js', () => require( '@wikimedia/codex' ), { virtual: true } );
// CLiveRegion.vue and useSuggestedEditsCount.js are mapped in from other directories, so they
// do not exist here on disk.
jest.mock( './CLiveRegion.vue', () => require( '../vue-components/CLiveRegion.vue' ), { virtual: true } );
jest.mock(
	'./useSuggestedEditsCount.js',
	() => require( '../ext.growthExperiments.Homepage.SuggestedEdits/useSuggestedEditsCount.js' ),
	{ virtual: true },
);

const mockApi = { fetchTasks: jest.fn() };
const mockFilters = {
	getSelectedTaskTypes: jest.fn(),
	getSelectedInterests: jest.fn( () => [ 'Botany' ] ),
	setSelectedTaskTypes: jest.fn(),
	savePreferences: jest.fn(),
};
jest.mock( 'ext.growthExperiments.DataStore', () => ( {
	CONSTANTS: {
		ALL_TASK_TYPES: {
			copyedit: {
				id: 'copyedit',
				difficulty: 'easy',
				messages: { label: 'Copyedit' },
				iconData: {},
			},
			'link-recommendation': {
				id: 'link-recommendation',
				difficulty: 'easy',
				messages: { label: 'Add links' },
				iconData: {
					filterIcon: 'robot',
					descriptionMessageKey: 'growthexperiments-homepage-suggestededits-tasktype-machine-description',
				},
				disabled: true,
				unavailable: true,
				extraMessages: { unavailable: 'You have done enough of these.' },
			},
			'revise-tone': {
				id: 'revise-tone',
				difficulty: 'easy',
				messages: { label: 'Revise tone' },
				iconData: {
					filterIcon: 'robot',
					descriptionMessageKey: 'growthexperiments-homepage-suggestededits-tasktype-machine-description',
				},
			},
			expand: {
				id: 'expand',
				difficulty: 'hard',
				messages: { label: 'Expand' },
				iconData: {},
			},
		},
		AVAILABLE_TASK_TYPE_IDS: [ 'copyedit', 'revise-tone', 'expand' ],
	},
	newcomerTasks: { api: mockApi, filters: mockFilters },
} ), { virtual: true } );

const { mount, flushPromises } = require( '@vue/test-utils' );
const TaskTypesDialog = require( './TaskTypesDialog.vue' );

const FINDING_MESSAGE = 'growthexperiments-home-suggestededits-filters-finding';
const COUNT_MESSAGE = 'growthexperiments-home-suggestededits-difficulty-filters-subtitle-count';
const NONE_MESSAGE = 'growthexperiments-home-suggestededits-filters-none';
// The interest filters that the count requests send: the stored interests of mockFilters.
const STORED_INTERESTS = expect.objectContaining( { interests: [ 'Botany' ] } );

// Render the message as a link, so that the tests can click it.
const linkDirective = ( el, binding ) => {
	el.innerHTML = `<a href="${ binding.value[ 0 ] }">${ binding.arg }</a>`;
};

/**
 * @param {number} count Value the count request resolves with
 * @return {Object} An abortable jQuery promise, like GrowthTasksApi.fetchTasks returns
 */
function countResponse( count ) {
	return $.Deferred().resolve( { count, tasks: [] } ).promise( { abort: jest.fn() } );
}

/**
 * @param {string[]} storedTaskTypes
 * @param {Object} [props]
 * @return {Promise<Object>} the mounted wrapper, with the first count request settled
 */
async function mountOpen( storedTaskTypes, props = {} ) {
	mockFilters.getSelectedTaskTypes.mockReturnValue( storedTaskTypes );
	const wrapper = mount( TaskTypesDialog, {
		props: Object.assign( { open: true }, props ),
		global: {
			stubs: { teleport: true },
			directives: { 'i18n-html': linkDirective },
		},
	} );
	await flushPromises();
	return wrapper;
}

/**
 * @param {Object} wrapper
 * @param {string} id
 * @return {Object} the checkbox input for the given task type
 */
function checkbox( wrapper, id ) {
	return wrapper.find( 'input[value="' + id + '"]' );
}

/**
 * @param {Object} wrapper
 * @return {Object} the visible text of the count in the footer
 */
function countText( wrapper ) {
	return wrapper.find( '.cdx-dialog__footer__text .ext-growthExperiments-CLiveRegion__text' );
}

/**
 * @param {Object} wrapper
 * @return {Object} the primary (Done) button
 */
function doneButton( wrapper ) {
	return wrapper.find( '.cdx-dialog__footer__primary-action' );
}

describe( 'TaskTypesDialog', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockApi.fetchTasks.mockImplementation( () => countResponse( 42 ) );
	} );

	it( 'groups task types by difficulty and leaves out empty groups', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		const legends = wrapper.findAll( 'legend' ).map( ( legend ) => legend.text() );
		expect( legends ).toEqual( [
			'growthexperiments-homepage-startediting-dialog-difficulty-level-easy-label',
			'growthexperiments-homepage-startediting-dialog-difficulty-level-hard-label',
		] );
	} );

	it( 'disables an unavailable task type and explains why', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		expect( checkbox( wrapper, 'link-recommendation' ).attributes() ).toHaveProperty( 'disabled' );
		expect( wrapper.text() ).toContain( 'You have done enough of these.' );
	} );

	it( 'labels machine suggestions', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		expect( wrapper.text() ).toContain( 'growthexperiments-homepage-suggestededits-tasktype-machine-description' );
	} );

	describe( 'the hint for a task type over its daily limit', () => {
		const HINT = 'growthexperiments-home-suggestededits-tasktype-dailylimit-description';
		const MACHINE = 'growthexperiments-homepage-suggestededits-tasktype-machine-description';

		/**
		 * @param {Object} wrapper
		 * @param {string} id Task type ID
		 * @return {string} The text of the checkbox of the task type, with its description
		 */
		function checkboxText( wrapper, id ) {
			return checkbox( wrapper, id ).element.closest( '.cdx-checkbox' ).textContent;
		}

		it( 'replaces the machine suggestions label', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ], { exceededTaskTypes: [ 'revise-tone' ] } );

			expect( checkboxText( wrapper, 'revise-tone' ) ).toContain( HINT );
			expect( checkboxText( wrapper, 'revise-tone' ) ).not.toContain( MACHINE );
		} );

		it( 'does not show for the other task types', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ], { exceededTaskTypes: [ 'revise-tone' ] } );

			expect( checkboxText( wrapper, 'copyedit' ) ).not.toContain( HINT );
		} );

		it( 'does not replace the reason why a task type is unavailable', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ], { exceededTaskTypes: [ 'link-recommendation' ] } );

			expect( checkboxText( wrapper, 'link-recommendation' ) ).toContain( 'You have done enough of these.' );
			expect( checkboxText( wrapper, 'link-recommendation' ) ).not.toContain( HINT );
		} );

		it( 'keeps the task type enabled', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ], { exceededTaskTypes: [ 'revise-tone' ] } );

			expect( checkbox( wrapper, 'revise-tone' ).attributes() ).not.toHaveProperty( 'disabled' );
		} );

		it( 'updates when the task types over their daily limit change', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ], { exceededTaskTypes: [ 'revise-tone' ] } );

			await wrapper.setProps( { exceededTaskTypes: [] } );

			expect( checkboxText( wrapper, 'revise-tone' ) ).toContain( MACHINE );
			expect( checkboxText( wrapper, 'revise-tone' ) ).not.toContain( HINT );
		} );
	} );

	it( 'starts from the stored selection', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		expect( checkbox( wrapper, 'copyedit' ).element.checked ).toBe( true );
		expect( checkbox( wrapper, 'expand' ).element.checked ).toBe( false );
		expect( mockApi.fetchTasks ).toHaveBeenLastCalledWith(
			[ 'copyedit' ], STORED_INTERESTS, expect.anything(),
		);
	} );

	it( 'shows the count in a live region in the footer, not in the header', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		expect( wrapper.find( '.cdx-dialog__header__subtitle' ).exists() ).toBe( false );
		expect( wrapper.find( '.cdx-dialog__footer__text [role="status"]' ).exists() ).toBe( true );
		expect( countText( wrapper ).text() ).toBe( COUNT_MESSAGE );
	} );

	it( 'shows that it is finding suggested edits, not the old count, when it opens again', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation( () => $.Deferred().promise( { abort: jest.fn() } ) );

		await wrapper.setProps( { open: false } );
		await wrapper.setProps( { open: true } );
		await flushPromises();

		expect( countText( wrapper ).text() ).toBe( FINDING_MESSAGE );
	} );

	it( 'counts again when the selection changes', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();

		expect( mockApi.fetchTasks ).toHaveBeenLastCalledWith(
			[ 'copyedit', 'expand' ], STORED_INTERESTS, expect.anything(),
		);
	} );

	it( 'sends the interests, so that the API does not replace its cached suggestions', async () => {
		await mountOpen( [ 'copyedit' ] );

		const filters = mockApi.fetchTasks.mock.lastCall[ 1 ];
		expect( filters.hasSelection() ).toBe( true );
		expect( filters.getInterests() ).toEqual( [ 'Botany' ] );
	} );

	it( 'leaves out the task types over their daily limit from the count, as the feed does', async () => {
		await mountOpen( [ 'copyedit' ] );

		expect( mockApi.fetchTasks.mock.lastCall[ 2 ].excludeExceededQuotaTaskTypes ).toBe( true );
	} );

	it( 'shows that it is finding suggested edits while the next count loads', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation( () => $.Deferred().promise( { abort: jest.fn() } ) );

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();

		expect( countText( wrapper ).text() ).toBe( FINDING_MESSAGE );
	} );

	it( 'hides the count when counting fails', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation(
			() => $.Deferred().reject( 'http' ).promise( { abort: jest.fn() } ),
		);

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();

		expect( countText( wrapper ).element.textContent ).toBe( '\u00a0' );
	} );

	it( 'keeps Done enabled when counting fails', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation(
			() => $.Deferred().reject( 'cirrussearch-too-busy-error' ).promise( { abort: jest.fn() } ),
		);

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();

		expect( doneButton( wrapper ).attributes() ).not.toHaveProperty( 'disabled' );
	} );

	describe( 'when nothing is selected', () => {
		// All task types that the user can select. The unavailable one is not in the list.
		const ALL_IDS = [ 'copyedit', 'revise-tone', 'expand' ];

		it( 'counts all task types, and shows no error', async () => {
			const wrapper = await mountOpen( [] );

			expect( mockApi.fetchTasks ).toHaveBeenLastCalledWith(
				ALL_IDS, STORED_INTERESTS, expect.anything(),
			);
			expect( countText( wrapper ).text() ).toBe( COUNT_MESSAGE );
			expect( wrapper.find( '.cdx-message--error' ).exists() ).toBe( false );
			expect( doneButton( wrapper ).attributes() ).not.toHaveProperty( 'disabled' );
		} );

		it( 'counts all task types when the user clears the last one', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ] );
			mockApi.fetchTasks.mockImplementation(
				() => $.Deferred().promise( { abort: jest.fn() } ),
			);

			await checkbox( wrapper, 'copyedit' ).setValue( false );

			expect( mockApi.fetchTasks ).toHaveBeenLastCalledWith(
				ALL_IDS, STORED_INTERESTS, expect.anything(),
			);
			expect( countText( wrapper ).text() ).toBe( FINDING_MESSAGE );
			expect( wrapper.find( '.cdx-message--error' ).exists() ).toBe( false );
			expect( doneButton( wrapper ).attributes() ).not.toHaveProperty( 'disabled' );
		} );

		it( 'stores all task types on Done', async () => {
			const wrapper = await mountOpen( [ 'copyedit' ] );

			await checkbox( wrapper, 'copyedit' ).setValue( false );
			await flushPromises();
			await doneButton( wrapper ).trigger( 'click' );

			expect( mockFilters.setSelectedTaskTypes ).toHaveBeenCalledWith( ALL_IDS );
			expect( wrapper.emitted( 'saved' ) ).toHaveLength( 1 );
		} );
	} );

	it( 'shows only the status when no task matches', async () => {
		mockApi.fetchTasks.mockImplementation( () => countResponse( 0 ) );
		const wrapper = await mountOpen( [ 'copyedit' ] );

		expect( countText( wrapper ).text() ).toBe( NONE_MESSAGE );
		expect( wrapper.find( '.cdx-dialog__footer__text a' ).exists() ).toBe( false );
	} );

	it( 'keeps Done enabled when no task matches', async () => {
		mockApi.fetchTasks.mockImplementation( () => countResponse( 0 ) );
		const wrapper = await mountOpen( [ 'copyedit' ] );

		expect( doneButton( wrapper ).attributes() ).not.toHaveProperty( 'disabled' );
	} );

	it( 'keeps Done enabled while the count loads', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation( () => $.Deferred().promise( { abort: jest.fn() } ) );

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();

		expect( countText( wrapper ).text() ).toBe( FINDING_MESSAGE );
		expect( doneButton( wrapper ).attributes() ).not.toHaveProperty( 'disabled' );
	} );

	it( 'ignores a count that arrives for an older selection', async () => {
		const older = $.Deferred();
		mockApi.fetchTasks.mockImplementation( () => older.promise( { abort: jest.fn() } ) );
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation( () => $.Deferred().promise( { abort: jest.fn() } ) );

		await checkbox( wrapper, 'expand' ).setValue( true );
		older.resolve( { count: 5, tasks: [] } );
		await flushPromises();

		expect( countText( wrapper ).text() ).toBe( FINDING_MESSAGE );
	} );

	it( 'ignores an aborted count request', async () => {
		const pending = $.Deferred();
		const abort = jest.fn( () => pending.reject( 'http' ) );
		mockApi.fetchTasks.mockImplementation( () => pending.promise( { abort } ) );
		const wrapper = await mountOpen( [ 'copyedit' ] );
		mockApi.fetchTasks.mockImplementation( () => countResponse( 42 ) );

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();

		expect( abort ).toHaveBeenCalled();
		expect( countText( wrapper ).text() ).toBe( COUNT_MESSAGE );
		expect( doneButton( wrapper ).attributes() ).not.toHaveProperty( 'disabled' );
	} );

	it( 'stores the selection on Done and reports it', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		await checkbox( wrapper, 'expand' ).setValue( true );
		await flushPromises();
		await doneButton( wrapper ).trigger( 'click' );

		expect( mockFilters.setSelectedTaskTypes ).toHaveBeenCalledWith( [ 'copyedit', 'expand' ] );
		expect( mockFilters.savePreferences ).toHaveBeenCalled();
		expect( wrapper.emitted( 'saved' ) ).toHaveLength( 1 );
		expect( wrapper.emitted( 'update:open' ) ).toEqual( [ [ false ] ] );
	} );

	describe( 'when the parent has the count of the stored selection', () => {
		it( 'shows that count when it opens, without a request', async () => {
			const getSavedCount = jest.fn( () => Promise.resolve( { count: 0 } ) );
			const wrapper = await mountOpen( [ 'copyedit' ], { getSavedCount } );

			expect( mockApi.fetchTasks ).not.toHaveBeenCalled();
			expect( countText( wrapper ).text() ).toBe( NONE_MESSAGE );
		} );

		it( 'asks for the count when the selection changes', async () => {
			const getSavedCount = jest.fn( () => Promise.resolve( { count: 0 } ) );
			const wrapper = await mountOpen( [ 'copyedit' ], { getSavedCount } );

			await checkbox( wrapper, 'expand' ).setValue( true );
			await flushPromises();

			expect( mockApi.fetchTasks ).toHaveBeenCalledTimes( 1 );
			expect( countText( wrapper ).text() ).toBe( COUNT_MESSAGE );
		} );

		it( 'shows that count again when it opens again', async () => {
			const getSavedCount = jest.fn( () => Promise.resolve( { count: 0 } ) );
			const wrapper = await mountOpen( [ 'copyedit' ], { getSavedCount } );
			await checkbox( wrapper, 'expand' ).setValue( true );
			await flushPromises();

			await wrapper.setProps( { open: false } );
			await wrapper.setProps( { open: true } );
			await flushPromises();

			expect( getSavedCount ).toHaveBeenCalledTimes( 2 );
			expect( mockApi.fetchTasks ).toHaveBeenCalledTimes( 1 );
			expect( countText( wrapper ).text() ).toBe( NONE_MESSAGE );
		} );
	} );

	it( 'asks for the count when it opens and the parent does not have it', async () => {
		const getSavedCount = jest.fn( () => null );
		const wrapper = await mountOpen( [ 'copyedit' ], { getSavedCount } );

		expect( getSavedCount ).toHaveBeenCalled();
		expect( mockApi.fetchTasks ).toHaveBeenCalledTimes( 1 );
		expect( countText( wrapper ).text() ).toBe( COUNT_MESSAGE );
	} );

	it( 'leaves the store alone on Cancel', async () => {
		const wrapper = await mountOpen( [ 'copyedit' ] );

		await checkbox( wrapper, 'expand' ).setValue( true );
		await wrapper.find( '.cdx-dialog__footer__default-action' ).trigger( 'click' );

		expect( mockFilters.setSelectedTaskTypes ).not.toHaveBeenCalled();
		expect( mockFilters.savePreferences ).not.toHaveBeenCalled();
		expect( wrapper.emitted( 'saved' ) ).toBeUndefined();
		expect( wrapper.emitted( 'update:open' ) ).toEqual( [ [ false ] ] );
	} );
} );
