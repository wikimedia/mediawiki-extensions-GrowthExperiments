<?php

declare( strict_types = 1 );

namespace GrowthExperiments;

use MediaWiki\Html\Html;
use MediaWiki\Output\Hook\BeforePageDisplayHook;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\WebRequest;
use MediaWiki\Skin\Hook\SkinAfterContentHook;
use MediaWiki\Skin\Skin;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\ArrayUtils\ArrayUtils;

/**
 * The tab bar of the Home navigation experiment (group "tab-bar").
 *
 * The bar is a fixed row of icon-only tabs at the bottom of the screen: Home,
 * Saved and Search. The Saved tab needs ReadingLists. The server renders the
 * bar, so it shows on the first paint.
 *
 * SkinAfterContent puts the bar after the content. In Minerva, this is in the
 * footer, inside #mw-mf-page-center. Overlays and drawers attach to the body,
 * so they show above the bar. The main menu is in #mw-mf-page-center too, and
 * it shows above the bar because of its higher z-index.
 *
 * @see https://phabricator.wikimedia.org/T446415
 */
class TabBarHooks implements BeforePageDisplayHook, SkinAfterContentHook {

	public function __construct(
		private readonly FeatureManager $featureManager,
	) {
	}

	/**
	 * The bar shows in read mode only.
	 *
	 * An action other than "view" (for example "edit", "submit" or "history")
	 * does not get the bar. On an action=edit URL, MobileFrontend shows a page
	 * with the "edit" action and then opens its editor overlay. When
	 * MobileFrontend does not take over, MediaWiki shows its own edit form.
	 *
	 * A veaction URL (for example veaction=edit or veaction=editsource) has the
	 * "view" action, but MobileFrontend opens its editor overlay when the page
	 * loads. Do not show the bar there, else the bar shows until the overlay opens.
	 *
	 * An extension can change the "edit" action to "view" with the
	 * GetActionName hook. For example, on a talk page, DiscussionTools does this
	 * for action=edit&section=new, and then opens its new topic form in the page.
	 * Thus, also look at the action parameter of the request.
	 */
	private function shouldShowTabBar( Skin $skin ): bool {
		$request = $skin->getRequest();
		return $skin->getActionName() === 'view'
			&& !$this->isEditRequest( $request )
			&& !$request->getRawVal( 'veaction' )
			&& $this->featureManager->isHomeNavigationExperimentTabBar( $skin );
	}

	/**
	 * Does the action parameter of the request ask for an editor?
	 *
	 * A red link to a page that does not exist has action=edit&redlink=1. For a
	 * talk page, DiscussionTools changes the action to "view", and shows a page
	 * in read mode that tells the user to start a discussion. This page is not an
	 * editor, so it gets the bar. Without DiscussionTools, the action stays
	 * "edit", and the bar does not show.
	 *
	 * With section=new, DiscussionTools also opens its new topic form, which is
	 * an editor.
	 */
	private function isEditRequest( WebRequest $request ): bool {
		if ( strtolower( $request->getRawVal( 'action' ) ?? '' ) !== 'edit' ) {
			return false;
		}
		return $request->getRawVal( 'redlink' ) !== '1'
			|| $request->getRawVal( 'section' ) === 'new';
	}

	/** @inheritDoc */
	public function onBeforePageDisplay( $out, $skin ): void {
		if ( !$this->shouldShowTabBar( $skin ) ) {
			return;
		}
		$out->addModuleStyles( 'ext.growthExperiments.TabBar.styles' );
		// The Search tab opens the Minerva search. The bar hides while the user
		// scrolls down.
		$out->addModules( 'ext.growthExperiments.TabBar' );
		$out->addBodyClasses( 'mw-ge-tab-bar-enabled' );
		// The page scrolls on the html element. The styles need a class on it to
		// keep space for the bar when the browser scrolls to an element.
		$out->addHtmlClasses( 'mw-ge-tab-bar-enabled-html' );
	}

	/** @inheritDoc */
	public function onSkinAfterContent( &$data, $skin ) {
		if ( !$this->shouldShowTabBar( $skin ) ) {
			return;
		}
		$data .= $this->getTabBarHtml( $skin );
	}

	private function getTabBarHtml( Skin $skin ): string {
		// Each tab links to a special page. The Search tab links to
		// Special:Search, so it also works without JavaScript.
		$tabs = [
			'home' => 'Home',
			'search' => 'Search',
		];
		// ReadingLists defines Special:Saved, and it is an optional dependency.
		// Show the Saved tab only when ReadingLists is loaded, after the Home tab.
		if ( ExtensionRegistry::getInstance()->isLoaded( 'ReadingLists' ) ) {
			$tabs = ArrayUtils::insertAfter( $tabs, [ 'saved' => 'Saved' ], 'home' );
		}

		$currentTitle = $skin->getTitle();
		$html = '';
		foreach ( $tabs as $name => $specialPageName ) {
			// A tab is selected on its page, and on the subpages of its page. The
			// Search tab is selected on Special:Search. The search overlay of the
			// Search tab covers the bar, so the overlay does not need a state.
			$isSelected = $currentTitle->isSpecial( $specialPageName );
			// The source parameter tells the Home instrumentation that the user came
			// from the tab bar. The analysis of the Home navigation experiment uses it
			// (T446358). On Home, the selected Home tab does not add the parameter, so a
			// tap on it does not count as a visit from the tab bar.
			$query = $name === 'home' && !$isSelected ? [ 'source' => 'tab-bar' ] : [];
			$html .= $this->getTabHtml(
				$skin, $name, SpecialPage::getTitleFor( $specialPageName ), $query, $isSelected
			);
		}

		return Html::rawElement(
			'nav',
			[
				'class' => 'mw-ge-tab-bar',
				'aria-label' => $skin->msg( 'growthexperiments-home-tab-bar-label' )->text(),
			],
			$html
		);
	}

	/**
	 * A tab is an icon-only quiet Codex button. The message for the accessible
	 * label and the CSS class for the icon come from the tab name.
	 *
	 * The selected tab gets aria-current, so that a screen reader tells the
	 * user that the tab is the current page.
	 */
	private function getTabHtml(
		Skin $skin, string $name, Title $title, array $query, bool $isSelected
	): string {
		// The following classes are used here:
		// * mw-ge-tab-bar__tab--home
		// * mw-ge-tab-bar__tab--saved
		// * mw-ge-tab-bar__tab--search

		// The following message keys are used here:
		// * growthexperiments-home-tab-bar-home
		// * growthexperiments-home-tab-bar-saved
		// * growthexperiments-home-tab-bar-search
		return Html::rawElement(
			'a',
			[
				'href' => $title->getLocalURL( $query ),
				'class' => [
					'cdx-button',
					'cdx-button--fake-button',
					'cdx-button--fake-button--enabled',
					'cdx-button--weight-quiet',
					'cdx-button--icon-only',
					'mw-ge-tab-bar__tab',
					"mw-ge-tab-bar__tab--$name",
					'mw-ge-tab-bar__tab--selected' => $isSelected,
				],
				'aria-label' => $skin->msg( "growthexperiments-home-tab-bar-$name" )->text(),
				'aria-current' => $isSelected ? 'page' : false,
			],
			Html::element( 'span', [
				'class' => [ 'cdx-button__icon', 'mw-ge-tab-bar__icon' ],
				'aria-hidden' => 'true',
			] )
		);
	}
}
