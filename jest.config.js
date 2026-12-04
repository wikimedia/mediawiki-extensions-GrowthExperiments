'use strict';
/*
 * For a detailed explanation regarding each configuration property, visit:
 * https://jestjs.io/docs/configuration
 */

module.exports = {
	// Vue-jest specific global options (described here: https://github.com/vuejs/vue-jest#global-jest-options)
	globals: {
		babelConfig: false,
		hideStyleWarn: true,
		experimentalCssCompile: true,
	},
	// This and "transform" below are the most crucial for vue-jest:
	// https://github.com/vuejs/vue-jest#setup
	moduleFileExtensions: [
		'js',
		'json',
		'vue',
	],
	transform: {
		'.*\\.(vue)$': '<rootDir>/node_modules/@vue/vue3-jest',
	},
	testEnvironment: 'jsdom',
	testEnvironmentOptions: {
		customExportConditions: [ 'node', 'node-addons' ],
	},
	// Indicates whether the coverage information should be collected while executing the test
	collectCoverage: true,
	collectCoverageFrom: [
		'modules/ext.growthExperiments.MentorDashboard/**/*.(js|vue)',
		'modules/ext.growthExperiments.Home/**/*.js',
		'modules/ext.growthExperiments.TabBar/**/*.js',
		'modules/ext.growthExperiments.Homepage.Impact/**/*.(js|vue)',
		'modules/ext.growthExperiments.StructuredTask.PreEdit/**/*.(js|vue)',
		'modules/utils/**/*.js',
		'modules/vue-components/**/*.(js|vue)',
	],
	// The directory where Jest should output its coverage files
	coverageDirectory: 'coverage',
	// Thresholds specified as a positive number are taken to be the minimum percentage required.
	// Thresholds specified as a negative number represent the maximum number of uncovered
	// entities allowed.
	coverageThreshold: {
		global: {
			branches: 30,
			functions: 32,
			lines: 42,
		},
	},
	// A list of paths to directories that Jest should use to search for files in.
	roots: [
		'./modules/ext.growthExperiments.DataStore',
		'./modules/ext.growthExperiments.Home',
		'./modules/ext.growthExperiments.MentorDashboard',
		'./modules/ext.growthExperiments.Homepage.Impact',
		'./modules/ext.growthExperiments.Homepage.ReadingRecommendations',
		'./modules/ext.growthExperiments.Homepage.SuggestedEdits',
		'./modules/ext.growthExperiments.StructuredTask.PreEdit',
		'./modules/ext.growthExperiments.TabBar',
		'./modules/ext.growthExperiments.PersonalDashboard.SuggestedEdits',
		'./modules/utils',
		'./modules/vue-components',
	],
	setupFiles: [
		'./jest.setup.js',
	],
	setupFilesAfterEnv: [
		'./jest.setupAfterEnv.js',
	],
};
