'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );
const cypress = require( 'eslint-plugin-cypress/flat' );
const chaiFriendly = require( 'eslint-plugin-chai-friendly' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	modules: [ 'modules/**' ],
	apiTesting: [ 'tests/api-testing/**' ],
	qunit: [ 'tests/qunit/**' ],
};

const commaDangle = {
	'comma-dangle': [ 'error', 'always-multiline' ],
};

module.exports = defineConfig( [
	globalIgnores( [
		'modules/lib/',
		'modules/ext.growthExperiments.MentorDashboard.Vue/components/icons.json',
		'tests/qunit/__mocks__/',
		'vendor/',
		'coverage/',
		'docs/',
		'cypress/.cache/',

		// This is linted by the dedicated eslint run in that directory,
		// which then also has the dependencies installed
		'documentation/frontend/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json',
	] ),

	// jest.config.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ],
	},
	{
		files: [ 'jest.setup.js' ],
		extends: [ wikimedia( 'mediawiki' ) ],
	},
	{
		files: [ '**/*.js' ],
		ignores: Object.values( rootDirs ).flat(),
		rules: commaDangle,
	},
	{
		files: [ 'cypress/**' ],
		extends: [ cypress.configs.recommended, chaiFriendly.configs.recommendedFlat ],
		languageOptions: {
			// Cypress sets 2019, but eslintrc used the server config's 2022
			ecmaVersion: 2022,
			sourceType: 'module',
		},
		rules: {
			'n/no-missing-import': 'off',
		},
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.modules,
		extends: [ wikimedia( 'client', 'jquery', 'mediawiki' ) ],
		languageOptions: {
			globals: {
				ge: 'writable',
				ve: 'readonly',
			},
		},
		rules: {
			'max-len': 'off',
		},
		settings: {
			jsdoc: {
				preferredTypes: {
					EndOfQueueWidget: 'EndOfQueueWidget',
					ErrorCardWidget: 'ErrorCardWidget',
					Help: 'Help',
					'mw.libs.ge.GrowthTasksApi': 'mw.libs.ge.GrowthTasksApi',
					NoResultsWidget: 'NoResultsWidget',
					PostEditPanel: 'PostEditPanel',
					QuestionPosterDialog: 'QuestionPosterDialog',
					SuggestedEditCardWidget: 'SuggestedEditCardWidget',
					SuggestedEditSession: 'SuggestedEditSession',
					SuggestionWidget: 'SuggestionWidget',
				},
			},
		},
	},
	{
		files: [ 'modules/**/*.test.js' ],
		extends: [ wikimedia( 'server', 'jest' ) ],
		rules: {
			// TODO: Fix the tests for these rules
			'jest/expect-expect': 'off',
			'jest/no-conditional-expect': 'off',
			'jest/no-done-callback': 'off',
			'jest/no-mocks-import': 'off',
			'jest/valid-expect': 'off',
			'jest/valid-expect-in-promise': 'off',
		},
	},
	{
		files: [ 'modules/**/*.vue' ],
		rules: {
			'vue/component-name-in-template-casing': [ 'error', 'kebab-case' ],
			'vue/max-len': [ 'error', {
				code: 120,
				template: 120,
				comments: 120,
			} ],
			'vue/multi-word-component-names': [ 'error', {
				ignores: [ 'Impact' ],
			} ],
		},
	},
	{
		files: [ 'modules/**/*.js', 'modules/**/*.vue' ],
		rules: commaDangle,
	},

	// Tests
	{
		files: rootDirs.apiTesting,
		extends: [ wikimedia( 'server', 'mocha' ) ],
		rules: {
			camelcase: 'off',
			'comma-dangle': 'off',
		},
	},
	{
		files: rootDirs.qunit,
		extends: [ wikimedia( 'mediawiki/qunit' ) ],
	},
	{
		files: [ 'tests/qunit/**/*.js', 'tests/qunit/**/*.vue' ],
		rules: commaDangle,
	},
] );
