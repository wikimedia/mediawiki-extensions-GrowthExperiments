<?php

declare( strict_types = 1 );

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\FeatureManager;
use GrowthExperiments\TabBarHooks;
use MediaWiki\Context\RequestContext;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Skin\Skin;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * The tab bar shows in read mode only. These tests send real requests through
 * the action resolution of core, so they cover each type of URL that the
 * server gets.
 *
 * The experiment gate is a mock. FeatureManagerTest covers the gate.
 *
 * @covers \GrowthExperiments\TabBarHooks
 * @group Database
 */
class TabBarHooksTest extends MediaWikiIntegrationTestCase {

	private function newSkin( Title $title, array $params ): Skin {
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( $params ) );
		$context->setTitle( $title );
		$context->setUser( $this->getTestUser()->getUser() );
		$context->setLanguage( 'qqx' );

		$skin = $this->getServiceContainer()->getSkinFactory()->makeSkin( 'fallback' );
		$skin->setContext( $context );
		return $skin;
	}

	private function newTabBarHooks( bool $isInTabBarGroup = true ): TabBarHooks {
		$featureManager = $this->createMock( FeatureManager::class );
		$featureManager->method( 'isHomeNavigationExperimentTabBar' )->willReturn( $isInTabBarGroup );
		return new TabBarHooks( $featureManager );
	}

	/**
	 * Run the two hooks of the tab bar. Return the modules (styles and
	 * scripts), the after-content HTML, the body classes and the html classes.
	 *
	 * @return array{0: string[], 1: string, 2: string[], 3: string[]}
	 */
	private function runHooks( Skin $skin, bool $isInTabBarGroup = true ): array {
		$hooks = $this->newTabBarHooks( $isInTabBarGroup );
		$out = $skin->getOutput();
		$hooks->onBeforePageDisplay( $out, $skin );
		$data = '';
		$hooks->onSkinAfterContent( $data, $skin );
		// OutputPage has no getter for the body classes and the html classes.
		$outWrapper = TestingAccessWrapper::newFromObject( $out );
		return [
			array_merge( $out->getModuleStyles(), $out->getModules() ),
			$data,
			$outWrapper->mAdditionalBodyClasses,
			$outWrapper->mAdditionalHtmlClasses,
		];
	}

	/**
	 * Get the attributes of each tab link, keyed by the tab name, in the
	 * order of the bar.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function getTabs( string $html ): array {
		preg_match_all( '/<a ([^>]*)>/', $html, $links );
		$tabs = [];
		foreach ( $links[1] as $attributeText ) {
			$attributes = Sanitizer::decodeTagAttributes( $attributeText );
			preg_match( '/mw-ge-tab-bar__tab--(home|saved|search)\b/', $attributes['class'], $match );
			$tabs[$match[1]] = $attributes;
		}
		return $tabs;
	}

	public function testUserNotInTheTabBarGroupGetsNoTabBar() {
		$title = $this->getExistingTestPage()->getTitle();

		[ $modules, $html, $bodyClasses, $htmlClasses ] = $this->runHooks(
			$this->newSkin( $title, [] ), false
		);

		$this->assertNotContains( 'ext.growthExperiments.TabBar.styles', $modules );
		$this->assertNotContains( 'ext.growthExperiments.TabBar', $modules );
		$this->assertSame( '', $html );
		$this->assertNotContains( 'mw-ge-tab-bar-enabled', $bodyClasses );
		$this->assertNotContains( 'mw-ge-tab-bar-enabled-html', $htmlClasses );
	}

	/**
	 * The control: a page in read mode gets the bar.
	 */
	public function testReadModeShowsTheTabBar() {
		// The bar links to Special:Home, which PersonalDashboard serves.
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->overrideConfigValue( 'GEHomeEnabled', true );
		$title = $this->getExistingTestPage()->getTitle();

		[ $modules, $html, $bodyClasses, $htmlClasses ] = $this->runHooks( $this->newSkin( $title, [] ) );

		$this->assertContains( 'ext.growthExperiments.TabBar.styles', $modules );
		$this->assertContains( 'ext.growthExperiments.TabBar', $modules );
		$this->assertContains( 'mw-ge-tab-bar-enabled', $bodyClasses );
		$this->assertContains( 'mw-ge-tab-bar-enabled-html', $htmlClasses );
		// The context language is qqx, so a message shows as its key.
		$this->assertSame( 1, preg_match( '/^<nav ([^>]*)>/', $html, $nav ), 'The bar is a nav element' );
		$this->assertSame(
			[ 'class' => 'mw-ge-tab-bar', 'aria-label' => '(growthexperiments-home-tab-bar-label)' ],
			Sanitizer::decodeTagAttributes( $nav[1] )
		);

		// ExtensionRegistry cannot be changed in a test, so check the case that
		// this environment has. ReadingLists defines Special:Saved.
		$expectedTabs = ExtensionRegistry::getInstance()->isLoaded( 'ReadingLists' ) ?
			[ 'home' => 'Home', 'saved' => 'Saved', 'search' => 'Search' ] :
			[ 'home' => 'Home', 'search' => 'Search' ];
		$tabs = $this->getTabs( $html );
		$this->assertSame( array_keys( $expectedTabs ), array_keys( $tabs ), 'The tabs and their order' );
		foreach ( $expectedTabs as $name => $specialPageName ) {
			// The Home tab tells the Home instrumentation that the user came from the bar.
			$query = $name === 'home' ? [ 'source' => 'tab-bar' ] : [];
			$this->assertSame(
				SpecialPage::getTitleFor( $specialPageName )->getLocalURL( $query ),
				$tabs[$name]['href'],
				"The link of the $name tab"
			);
			$this->assertSame(
				"(growthexperiments-home-tab-bar-$name)",
				$tabs[$name]['aria-label'],
				"The label of the $name tab"
			);
		}
	}

	/**
	 * Get the names of the tabs that have aria-current="page".
	 *
	 * @return string[]
	 */
	private function getSelectedTabs( string $html ): array {
		$names = [];
		foreach ( $this->getTabs( $html ) as $name => $attributes ) {
			$isSelected = ( $attributes['aria-current'] ?? null ) === 'page';
			// The selected class and aria-current must agree.
			$this->assertSame(
				$isSelected,
				in_array( 'mw-ge-tab-bar__tab--selected', explode( ' ', $attributes['class'] ), true ),
				"The selected class of the $name tab"
			);
			if ( $isSelected ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	public static function provideSelectedTab(): iterable {
		yield 'Special:Home selects Home' => [ 'Home', [ 'home' ] ];
		yield 'a subpage of Special:Home selects Home' => [ 'Home/Subpage', [ 'home' ] ];
		yield 'Special:Search selects Search' => [ 'Search', [ 'search' ] ];
		yield 'another special page selects no tab' => [ 'RecentChanges', [] ];
	}

	/**
	 * @dataProvider provideSelectedTab
	 */
	public function testSelectedTab( string $specialPage, array $expected ) {
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->overrideConfigValue( 'GEHomeEnabled', true );
		$title = Title::makeTitle( NS_SPECIAL, $specialPage );

		[ , $html ] = $this->runHooks( $this->newSkin( $title, [] ) );

		$this->assertSame( $expected, $this->getSelectedTabs( $html ) );
	}

	/**
	 * A tap on the selected Home tab must not count as a visit from the tab bar.
	 */
	public function testSelectedHomeTabHasNoSource() {
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->overrideConfigValue( 'GEHomeEnabled', true );
		$title = Title::makeTitle( NS_SPECIAL, 'Home' );

		[ , $html ] = $this->runHooks( $this->newSkin( $title, [] ) );

		$this->assertSame(
			SpecialPage::getTitleFor( 'Home' )->getLocalURL(),
			$this->getTabs( $html )['home']['href']
		);
	}

	public function testNoTabIsSelectedOnAnArticle() {
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->overrideConfigValue( 'GEHomeEnabled', true );
		$title = $this->getExistingTestPage()->getTitle();

		[ , $html ] = $this->runHooks( $this->newSkin( $title, [] ) );

		$this->assertSame( [], $this->getSelectedTabs( $html ) );
	}

	public function testSavedTabIsSelectedOnSpecialSaved() {
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		// ReadingLists defines Special:Saved. Without it, the bar has no Saved tab.
		$this->markTestSkippedIfExtensionNotLoaded( 'ReadingLists' );
		$this->overrideConfigValue( 'GEHomeEnabled', true );
		$title = Title::makeTitle( NS_SPECIAL, 'Saved' );

		[ , $html ] = $this->runHooks( $this->newSkin( $title, [] ) );

		$this->assertSame( [ 'saved' ], $this->getSelectedTabs( $html ) );
	}

	public static function provideEditEntryPoints(): iterable {
		// MobileFrontend takes over the request, and shows a page with the
		// "edit" action before it opens its editor overlay.
		yield 'action=edit, MobileFrontend editor' => [
			'wikitext', [ 'action' => 'edit' ],
		];
		yield 'action=edit of one section, MobileFrontend editor' => [
			'wikitext', [ 'action' => 'edit', 'section' => '1' ],
		];

		// MobileFrontend does not take over, and MediaWiki shows its own
		// edit form. See MobileFrontendEditorHooks::isSupportedEditRequest().
		yield 'action=submit, preview or edit conflict' => [
			'wikitext', [ 'action' => 'submit' ],
		];
		yield 'action=edit with section=new' => [
			'wikitext', [ 'action' => 'edit', 'section' => 'new' ],
		];
		yield 'action=edit with undo' => [
			'undo', [ 'action' => 'edit' ],
		];
		yield 'action=edit of a page that is not wikitext' => [
			'css', [ 'action' => 'edit' ],
		];
		yield 'action=edit with mfnoscript, the fallback without JavaScript' => [
			'wikitext', [ 'action' => 'edit', 'mfnoscript' => '1' ],
		];

		// The action is "view", but MobileFrontend opens its editor overlay
		// when the page loads.
		yield 'veaction=edit, VisualEditor' => [
			'wikitext', [ 'veaction' => 'edit' ],
		];
		yield 'veaction=editsource, the source mode of VisualEditor' => [
			'wikitext', [ 'veaction' => 'editsource' ],
		];
		yield 'veaction=edit of one section' => [
			'wikitext', [ 'veaction' => 'edit', 'section' => '1' ],
		];

		// DiscussionTools changes the action of these requests to "view", and
		// then opens its new topic form in the page. Without DiscussionTools,
		// MediaWiki shows its edit form. The bar must not show in either case.
		yield 'action=edit with section=new on a talk page' => [
			'talk', [ 'action' => 'edit', 'section' => 'new' ],
		];
		yield 'veaction=editsource with section=new on a talk page' => [
			'talk', [ 'veaction' => 'editsource', 'section' => 'new' ],
		];
	}

	/**
	 * @dataProvider provideEditEntryPoints
	 */
	public function testEditEntryPointsHideTheTabBar( string $page, array $params ) {
		if ( $page === 'css' ) {
			$title = Title::makeTitle( NS_MEDIAWIKI, 'Common.css' );
		} elseif ( $page === 'talk' ) {
			$title = Title::makeTitle( NS_TALK, 'TabBarHooksTest' );
		} else {
			$wikiPage = $this->getExistingTestPage();
			$title = $wikiPage->getTitle();
			if ( $page === 'undo' ) {
				$undoAfter = $wikiPage->getLatest();
				$undo = $this->editPage( $wikiPage, 'Second revision' )->getNewRevision()->getId();
				$params += [ 'undo' => $undo, 'undoafter' => $undoAfter ];
			}
		}

		[ $modules, $html ] = $this->runHooks( $this->newSkin( $title, $params ) );

		$this->assertNotContains( 'ext.growthExperiments.TabBar.styles', $modules );
		$this->assertNotContains( 'ext.growthExperiments.TabBar', $modules );
		$this->assertSame( '', $html );
	}

	public static function provideEditChangedToView(): iterable {
		yield 'action=edit with section=new, the new topic form' => [
			[ 'action' => 'edit', 'section' => 'new' ], false,
		];
		yield 'action=edit with redlink=1, a page in read mode' => [
			[ 'action' => 'edit', 'redlink' => '1' ], true,
		];
		yield 'action=edit with redlink=1 and section=new, the new topic form' => [
			[ 'action' => 'edit', 'redlink' => '1', 'section' => 'new' ], false,
		];
	}

	/**
	 * DiscussionTools changes the "edit" action to "view" on a talk page, for its
	 * new topic form and for its page for a red link. This hook does the same, so
	 * that the test does not need DiscussionTools.
	 *
	 * @dataProvider provideEditChangedToView
	 */
	public function testEditChangedToViewByAnExtension( array $params, bool $expectTabBar ) {
		if ( $expectTabBar ) {
			// The bar links to Special:Home, which PersonalDashboard serves.
			$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
			$this->overrideConfigValue( 'GEHomeEnabled', true );
		}
		$this->setTemporaryHook( 'GetActionName', static function ( $context, string &$action ) {
			if ( $action === 'edit' ) {
				$action = 'view';
			}
		} );
		$skin = $this->newSkin( Title::makeTitle( NS_TALK, 'TabBarHooksTest' ), $params );
		$this->assertSame( 'view', $skin->getActionName(), 'The hook changes the action' );

		[ , $html ] = $this->runHooks( $skin );

		if ( $expectTabBar ) {
			$this->assertStringContainsString( 'mw-ge-tab-bar', $html );
		} else {
			$this->assertSame( '', $html );
		}
	}
}
