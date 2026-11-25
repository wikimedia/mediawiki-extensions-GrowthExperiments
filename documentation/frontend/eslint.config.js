'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

module.exports = defineConfig( [
	{
		extends: [ wikimedia( 'mediawiki', 'client' ) ],
		languageOptions: {
			ecmaVersion: 2020,
			sourceType: 'module'
		}
	},
	{
		files: [ '**/*.vue' ],
		rules: {
			'vue/component-name-in-template-casing': [ 'error', 'kebab-case' ],
			'vue/no-unsupported-features': [
				'error',
				{ version: '^3.2.27', ignores: [] }
			]
		}
	},
	{
		files: [ 'vite.components.config.js', 'vitest.config.js' ],
		extends: [ wikimedia( 'selenium', 'language/es2020' ) ],
		languageOptions: {
			sourceType: 'script'
		},
		rules: {
			'n/no-missing-require': [
				'error',
				{ allowModules: [ 'vite', '@vitejs/plugin-vue' ] }
			]
		}
	},
	{
		files: [ '{component-demos,components}/**/*.test.js' ],
		extends: [ wikimedia( 'server' ) ],
		languageOptions: {
			ecmaVersion: 2020,
			sourceType: 'module'
		}
	},
	globalIgnores( [
		// The wikimedia config ignores directories which start with a dot
		'!docs/.vitepress/',
		'docs/.vitepress/cache/',
		'coverage/'
	] )
] );
