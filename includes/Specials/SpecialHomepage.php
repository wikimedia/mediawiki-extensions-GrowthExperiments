<?php

namespace GrowthExperiments\Specials;

use GrowthExperiments\AccountSetup\AccountSetupHooks;
use GrowthExperiments\DashboardModule\IDashboardModule;
use GrowthExperiments\EventLogging\SpecialHomepageLogger;
use GrowthExperiments\FeatureManager;
use GrowthExperiments\Homepage\HomepageModuleRegistry;
use GrowthExperiments\HomepageHooks;
use GrowthExperiments\HomepageModules\BaseModule;
use GrowthExperiments\HomepageModules\ReadingRecommendations;
use GrowthExperiments\HomepageModules\SuggestedEdits;
use GrowthExperiments\IExperimentManager;
use GrowthExperiments\Mentorship\IMentorManager;
use GrowthExperiments\TourHooks;
use GrowthExperiments\Util;
use InvalidArgumentException;
use JsonException;
use MediaWiki\Config\Config;
use MediaWiki\Config\ConfigException;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\UserNotLoggedIn;
use MediaWiki\Extension\TestKitchen\Sdk\ExperimentManager;
use MediaWiki\Html\Html;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\Options\UserOptionsManager;
use MediaWiki\User\Options\UserOptionsUpdateJob;
use MediaWiki\Utils\MWCryptRand;
use MediaWiki\WikiMap\WikiMap;
use Throwable;
use Wikimedia\Stats\StatsFactory;

class SpecialHomepage extends SpecialPage {

	/**
	 * @var string Unique identifier for this specific rendering of Special:Homepage.
	 * Used by various EventLogging schemas to correlate events.
	 */
	private string $pageviewToken;
	private bool $isMobile;

	public function __construct(
		private readonly HomepageModuleRegistry $moduleRegistry,
		private readonly StatsFactory $statsFactory,
		private readonly IMentorManager $mentorManager,
		private readonly Config $wikiConfig,
		private readonly UserOptionsManager $userOptionsManager,
		private readonly TitleFactory $titleFactory,
		private readonly FeatureManager $featureManager,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly ?ExperimentManager $experimentManager,
	) {
		parent::__construct( 'Homepage' );
		$this->pageviewToken = $this->generatePageviewToken();
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'growth-tools';
	}

	/**
	 * Record visits to the Homepage for the "Special:Homepage impressions" guardrail metric
	 *
	 * Should only be called for real visits to the Homepage, not when we're merely showing the AccountSetup dialog
	 * over it.
	 *
	 * GrowthBook metrics read a single source table, so the account setup motivation has to travel on the
	 * `page_visit` event itself.
	 *
	 * @param string|null $motivation The visiting user's ACCOUNT_SETUP_MOTIVATION_PROP, if they have one.
	 */
	private function sendExperimentPageVisitEvent( ?string $motivation = null ): void {
		if ( !$this->experimentManager ) {
			return;
		}
		$experiment = $this->experimentManager->getExperiment(
			IExperimentManager::DE_1_3_1_SPECIALHOMEPAGE_ONBOARDING_AB_TEST
		);
		$interactionData = [];
		if ( in_array( $motivation, AccountSetupHooks::ACCOUNT_SETUP_MOTIVATIONS, true ) ) {
			$interactionData['action_context'] = json_encode( [ 'user_motivation' => $motivation ] );
		}
		$experiment->send( 'page_visit', $interactionData, [ 'page_namespace_id', 'page_title' ] );
	}

	/**
	 * @inheritDoc
	 * @param string|null $subPage
	 * @throws ConfigException
	 * @throws ErrorPageError
	 * @throws UserNotLoggedIn
	 */
	public function execute( $subPage = '' ) {
		$subPage ??= '';
		if ( $this->maybeRedirectToHome( $subPage ) ) {
			return;
		}
		$startTime = microtime( true );
		$this->requireNamedUser();
		parent::execute( $subPage );
		$this->handleDisabledPreference();
		// Redirect the user to the newcomer task if the page ID in $subPage can be used
		// to construct a Title object.
		if ( $this->handleNewcomerTask( $subPage ) ) {
			return;
		}

		$this->maybeSendExperimentEmailEvent();

		$out = $this->getContext()->getOutput();
		$out->setPageTitleMsg( $this->getPageTitleMsg() );
		$this->isMobile = Util::isMobile( $out->getSkin() );

		$user = $this->getUser();
		if (
			$this->featureManager->isEarlyOnboardingExperimentTreatment( $user )
		) {
			$out->addJsConfigVars(
				'wgGENewcomerTasksMaxInterestsForQueries',
				$this->getConfig()->get( 'GENewcomerTasksMaxInterestsForQueries' )
			);
			$accountSetupMotivation = $this->userOptionsManager->getOption(
				$user,
				AccountSetupHooks::ACCOUNT_SETUP_MOTIVATION_PROP,
			);

			if ( !$accountSetupMotivation ) {
				$out->addModuleStyles( 'ext.growthExperiments.AccountSetup.styles' );
				$out->addModules( 'ext.growthExperiments.AccountSetup' );
				$out->addHTML( Html::element( 'div', [ 'id' => 'growthexperiments-account_setup' ] ) );
			} else {
				$this->sendExperimentPageVisitEvent( $accountSetupMotivation );
				if ( $this->userOptionsManager->getOption( $user, TourHooks::TOUR_COMPLETED_HOMEPAGE_WELCOME ) === 0 ) {
					$this->jobQueueGroup->lazyPush( new UserOptionsUpdateJob( [
						'userId' => $user->getId(),
						'options' => [ TourHooks::TOUR_COMPLETED_HOMEPAGE_WELCOME => '0.5' ],
					] ) );
				}
			}

			$interestArticlesEncoded = $this->userOptionsManager->getOption(
				$user,
				AccountSetupHooks::INTEREST_ARTICLES_PROP,
			);
			if ( $interestArticlesEncoded ) {
				try {
					$interestArticles = json_decode( $interestArticlesEncoded, flags: JSON_THROW_ON_ERROR );
					if ( !is_array( $interestArticles ) || !array_reduce(
							$interestArticles,
							static fn ( $carry, $item ) => $carry && is_string( $item ),
							true
						) ) {
						// If this is not an array of strings, then the user has probably messed with it => ignore.
						$interestArticles = [];
					}
				} catch ( JsonException ) {
					$interestArticles = [];
				}
			} else {
				$interestArticles = [];
			}
			$out->addJsConfigVars( [
				'wgGEInterestArticles' => $interestArticles,
			] );
		} else {
			$this->sendExperimentPageVisitEvent();
		}

		$out->addJsConfigVars( [
			'wgGEHomepagePageviewToken' => $this->pageviewToken,
		] );
		$out->addModules( 'ext.growthExperiments.Homepage' );
		$out->enableOOUI();
		$out->addModuleStyles( [ 'ext.growthExperiments.Homepage.styles' ] );

		$out->addHTML( Html::openElement( 'div', [
			'class' => 'growthexperiments-homepage-container',
		] ) );
		$modules = $this->getModules( $this->isMobile, $subPage );

		if ( $this->isMobile ) {
			if (
				array_key_exists( $subPage, $modules ) &&
				$modules[$subPage]->supports( IDashboardModule::RENDER_MOBILE_DETAILS )
			) {
				$mode = IDashboardModule::RENDER_MOBILE_DETAILS;
				$this->renderMobileDetails( $modules[$subPage] );
			} else {
				$mode = IDashboardModule::RENDER_MOBILE_SUMMARY;
				$this->renderMobileSummary();
			}
		} else {
			$mode = IDashboardModule::RENDER_DESKTOP;
			if ( !$this->featureManager->isEarlyOnboardingExperimentTreatment( $user ) ) {
				Util::maybeAddGuidedTour(
					$out,
					TourHooks::TOUR_COMPLETED_HOMEPAGE_WELCOME,
					'ext.guidedTour.tour.homepage_welcome',
					$this->userOptionsManager
				);
			}
			$this->renderDesktop();
		}

		$out->addHTML( Html::closeElement( 'div' ) );
		$this->outputJsData( $mode, $modules );
		$platform = ( $this->isMobile ? 'mobile' : 'desktop' );
		$overallSsrTimeInSeconds = microtime( true ) - $startTime;
		$this->statsFactory->withComponent( 'GrowthExperiments' )
			->getTiming( 'special_homepage_server_side_render_seconds' )
			->setLabel( 'platform', $platform )
			->observeSeconds( $overallSsrTimeInSeconds );

		if ( ExtensionRegistry::getInstance()->isLoaded( 'EventLogging' ) &&
			count( $modules ) ) {
			$logger = new SpecialHomepageLogger(
				$this->pageviewToken,
				$this->getContext()->getUser(),
				$this->getRequest(),
				$this->isMobile,
				$modules
			);
			DeferredUpdates::addCallableUpdate( static function () use ( $logger ) {
				$logger->log();
			} );

		}
	}

	private function maybeSendExperimentEmailEvent(): void {
		$user = $this->getUser();
		$email = $user->getEmail();
		if ( $email !== '' ) {
			$this->experimentManager
				?->getExperiment( IExperimentManager::DE_1_3_1_SPECIALHOMEPAGE_ONBOARDING_AB_TEST )
				->send( 'user_has_email' );
		}
	}

	/**
	 * On a wiki that has Home, send the user to Special:Home.
	 *
	 * The redirect keeps the query parameters and drops the subpage. Special:Home
	 * does the login and preference checks. The newcomertask route does not
	 * redirect, because the task cards on Home still link to it while T439433 is open.
	 *
	 * @param string $subPage
	 * @return bool True if the user is redirected
	 */
	private function maybeRedirectToHome( string $subPage ): bool {
		if (
			!$this->featureManager->isHomeAvailable() ||
			str_starts_with( $subPage, 'newcomertask/' )
		) {
			return false;
		}
		$query = $this->getRequest()->getQueryValuesOnly();
		unset( $query['title'] );
		$this->getOutput()->redirect(
			SpecialPage::getTitleFor( 'Home' )->getFullUrlForRedirect( $query )
		);
		return true;
	}

	/**
	 * @throws ConfigException
	 * @throws ErrorPageError
	 */
	private function handleDisabledPreference() {
		if ( !HomepageHooks::isHomepageEnabled( $this->getUser() ) ) {
			throw new ErrorPageError(
				'growthexperiments-homepage-tab',
				'growthexperiments-homepage-enable-preference'
			);
		}
	}

	/**
	 * @inheritDoc
	 * @see self::getPageTitleMsg(), for a h1-suitable header
	 */
	public function getDescription() {
		return $this->msg( 'growthexperiments-homepage-specialpage-list' );
	}

	/**
	 * Headline of the page suitable for the h1 tag
	 *
	 * This is intentionally different from getDescription(), which is used
	 * for description of this page from other places.
	 *
	 * @see self::getDescription()
	 */
	private function getPageTitleMsg(): Message {
		return $this->msg( 'growthexperiments-homepage-specialpage-title' )
			->params( $this->getUser()->getName() );
	}

	/**
	 * @param bool $isMobile
	 * @param string|null $par Path passed into SpecialHomepage::execute()
	 * @return BaseModule[]
	 */
	private function getModules( bool $isMobile, $par = '' ) {
		$mentorshipState = $this->mentorManager->getMentorshipStateForUser( $this->getUser() );
		$showReadingRecs = $this->featureManager->isEarlyOnboardingExperimentTreatment( $this->getUser() );

		$moduleConfig = array_filter( [
			'banner' => true,
			'welcomesurveyreminder' => true,
			'startemail' => !$this->getUser()->isEmailConfirmed(),
			// Only load start-startediting code (the uninitiated view of suggested edits) for desktop users who
			// haven’t activated SE yet.
			'start-startediting' => SuggestedEdits::isEnabledForAnyone(
				$this->getContext()->getConfig()
			) && ( !$par && !$isMobile &&
				!SuggestedEdits::isActivated( $this->getUser(), $this->userOptionsManager )
			),
			'suggested-edits' => SuggestedEdits::isEnabledForAnyone( $this->getConfig() ),
			'community-updates' => $this->getConfig()->get( 'GECommunityUpdatesEnabled' ),
			'impact' => true,
			'mentorship' => $this->wikiConfig->get( 'GEMentorshipEnabled' ) &&
				$mentorshipState === IMentorManager::MENTORSHIP_ENABLED,
			'mentorship-optin' => $this->wikiConfig->get( 'GEMentorshipEnabled' ) &&
				$mentorshipState === IMentorManager::MENTORSHIP_OPTED_OUT,
			ReadingRecommendations::MODULE_ID => $showReadingRecs,
			'help' => true,
		] );
		$modules = [];
		foreach ( $moduleConfig as $moduleId => $_ ) {
			$modules[$moduleId] = $this->moduleRegistry->get( $moduleId, $this->getContext() );
		}
		return $modules;
	}

	/**
	 * @param string[][][] $moduleGroups
	 * @phan-param array{main:array<array>,sidebar:array<array>} $moduleGroups
	 * @return string[][][]
	 */
	private function determineDesktopModuleOrderBasedOnExperiment( array $moduleGroups ): array {
		$readingMotivated = $this->userOptionsManager->getOption( $this->getUser(),
			AccountSetupHooks::ACCOUNT_SETUP_MOTIVATION_PROP ) == "reading";
		if ( $this->featureManager->isEarlyOnboardingExperimentTreatment( $this->getUser() ) && $readingMotivated ) {
			$mainSecondaryGroup = array_diff( $moduleGroups['main']['secondary'],
				[ ReadingRecommendations::MODULE_ID ] );
			array_unshift( $mainSecondaryGroup, ReadingRecommendations::MODULE_ID );
			$moduleGroups['main']['secondary'] = $mainSecondaryGroup;
		}
		return $moduleGroups;
	}

	/**
	 * @return string[][][]
	 */
	private function getModuleGroups(): array {
		$isSuggestedEditsEnabled = SuggestedEdits::isEnabledForAnyone(
			$this->getContext()->getConfig()
		);
		$moduleGroups = [
			'main' => [
				'primary' => [ 'banner', 'welcomesurveyreminder', 'startemail' ],
				'secondary' => $isSuggestedEditsEnabled ?
					[
						'start-startediting',
						'suggested-edits',
						ReadingRecommendations::MODULE_ID,
					] :
					[ 'impact', ReadingRecommendations::MODULE_ID ],
			],
			'sidebar' => [
				'primary' => array_merge(
					[ 'community-updates' ],
					$isSuggestedEditsEnabled ? [ 'impact' ] : []
				),
				'secondary' => [ 'mentorship', 'mentorship-optin', 'help' ],
			],
		];
		return $this->determineDesktopModuleOrderBasedOnExperiment( $moduleGroups );
	}

	/**
	 * Returns 32-character random string.
	 * The token is used for client-side logging and can be retrieved on Special:Homepage via the
	 * wgGEHomepagePageviewToken JS variable.
	 * @return string
	 */
	private function generatePageviewToken() {
		return \Wikimedia\base_convert( MWCryptRand::generateHex( 40 ), 16, 32, 32 );
	}

	private function renderDesktop() {
		$out = $this->getContext()->getOutput();
		$modules = $this->getModules( false );
		$out->addBodyClasses( 'growthexperiments-homepage-desktop' );
		foreach ( $this->getModuleGroups() as $group => $subGroups ) {
			$out->addHTML( Html::openElement( 'div', [
				'class' => "growthexperiments-homepage-group-$group",
			] ) );
			foreach ( $subGroups as $subGroup => $moduleNames ) {
				$out->addHTML( Html::openElement( 'div', [
					'class' => "growthexperiments-homepage-group-$group-subgroup-$subGroup",
				] ) );
				foreach ( $moduleNames as $moduleName ) {
					/** @var IDashboardModule $module */
					$module = $modules[$moduleName] ?? null;
					if ( !$module ) {
						continue;
					}

					$startTime = microtime( true );

					$module->setPageURL( $this->getPageTitle()->getLinkURL() );
					$html = $this->getModuleRenderHtmlSafe( $module, IDashboardModule::RENDER_DESKTOP );
					$out->addHTML( $html );

					$this->recordModuleRenderingTime(
						$moduleName,
						IDashboardModule::RENDER_DESKTOP,
						microtime( true ) - $startTime
					);
				}
				$out->addHTML( Html::closeElement( 'div' ) );
			}
			$out->addHTML( Html::closeElement( 'div' ) );
		}
	}

	private function recordModuleRenderingTime( string $moduleName, string $mode, float $timeToRecordInSeconds ): void {
		$wiki = WikiMap::getCurrentWikiId();
		$this->statsFactory->withComponent( 'GrowthExperiments' )
			->getTiming( 'special_homepage_ssr_per_module_seconds' )
			->setLabel( 'wiki', $wiki )
			->setLabel( 'module', $moduleName )
			->setLabel( 'mode', $mode )
			->observeSeconds( $timeToRecordInSeconds );
	}

	private function renderMobileDetails( IDashboardModule $module ) {
		$out = $this->getContext()->getOutput();
		$out->addBodyClasses( 'growthexperiments-homepage-mobile-details' );
		$html = $this->getModuleRenderHtmlSafe( $module, IDashboardModule::RENDER_MOBILE_DETAILS );
		$this->getOutput()->addHTML( $html );
	}

	/**
	 * @return string[]
	 */
	private function determineMobileModuleOrderBasedOnExperiment(): array {
		$moduleGroups = $this->getModuleGroups();
		$moduleNames = [];

		array_push( $moduleNames, ...$moduleGroups['main']['primary'] );
		array_push( $moduleNames, ...$moduleGroups['main']['secondary'] );
		array_push( $moduleNames, ...$moduleGroups['sidebar']['primary'] );
		array_push( $moduleNames, ...$moduleGroups['sidebar']['secondary'] );

		return $moduleNames;
	}

	private function renderMobileSummary() {
		$out = $this->getContext()->getOutput();
		$modules = $this->getModules( true );
		$moduleNamesInOrder = $this->determineMobileModuleOrderBasedOnExperiment();
		$isOpeningOverlay = $this->getContext()->getRequest()->getFuzzyBool( 'overlay' );
		$out->addBodyClasses( [
			'growthexperiments-homepage-mobile-summary',
			$isOpeningOverlay ? 'growthexperiments-homepage-mobile-summary--opening-overlay' : '',
		] );
		foreach ( $moduleNamesInOrder as $moduleName ) {
			if ( !isset( $modules[ $moduleName ] ) ) {
				continue;
			}
			$startTime = microtime( true );

			$modules[$moduleName]->setPageURL( $this->getPageTitle()->getLinkURL() );
			$html = $this->getModuleRenderHtmlSafe( $modules[$moduleName], IDashboardModule::RENDER_MOBILE_SUMMARY );
			$this->getOutput()->addHTML( $html );

			$this->recordModuleRenderingTime(
				$moduleName,
				IDashboardModule::RENDER_MOBILE_SUMMARY,
				microtime( true ) - $startTime
			);
		}
	}

	/**
	 * Get the module render HTML for a particular mode, catching exceptions by default.
	 *
	 * If GEDeveloperSetup is on, then throw the exceptions.
	 * @param IDashboardModule $module
	 * @param string $mode
	 * @throws Throwable
	 * @return string
	 */
	private function getModuleRenderHtmlSafe( IDashboardModule $module, string $mode ): string {
		$html = '';
		try {
			$html = $module->render( $mode );
		} catch ( Throwable $throwable ) {
			if ( $this->getConfig()->get( 'GEDeveloperSetup' ) ) {
				throw $throwable;
			}
			Util::logException( $throwable, [ 'origin' => __METHOD__ ] );
		}
		return $html;
	}

	/**
	 * @param string $mode One of RENDER_DESKTOP, RENDER_MOBILE_SUMMARY, RENDER_MOBILE_DETAILS
	 * @param IDashboardModule[] $modules
	 */
	private function outputJsData( $mode, array $modules ) {
		$out = $this->getContext()->getOutput();

		$data = [];
		$html = '';
		foreach ( $modules as $moduleName => $module ) {
			try {
				$data[$moduleName] = $module->getJsData( $mode );
				if ( isset( $data[$moduleName]['overlay'] ) ) {
					$html .= $data[$moduleName]['overlay'];
					unset( $data[$moduleName]['overlay'] );
				}
			} catch ( Throwable $throwable ) {
				if ( $this->getConfig()->get( 'GEDeveloperSetup' ) ) {
					throw $throwable;
				}
				Util::logException( $throwable, [ 'origin' => __METHOD__ ] );
			}
		}
		$out->addJsConfigVars( 'homepagemodules', $data );

		if ( $mode === IDashboardModule::RENDER_MOBILE_SUMMARY ) {
			$out->addJsConfigVars( 'homepagemobile', true );
			$out->addModules( 'ext.growthExperiments.Homepage.mobile' );
			$out->addHTML( Html::rawElement(
				'div',
				[ 'class' => 'growthexperiments-homepage-overlay-container' ],
				$html
			) );
		}
	}

	/**
	 * @param string|null $par The URL path arguments after Special:Homepage
	 * @return bool
	 */
	private function handleNewcomerTask( ?string $par = null ): bool {
		if ( !$par ||
			!str_starts_with( $par, 'newcomertask/' ) ||
			!SuggestedEdits::isEnabledForAnyone( $this->getConfig() )
		) {
			return false;
		}
		$titleId = (int)explode( '/', $par )[1];
		if ( !$titleId ) {
			return false;
		}
		$title = $this->titleFactory->newFromID( $titleId );
		if ( !$title ) {
			// Will bring the user back to Special:Homepage, since we couldn’t load a title.
			return false;
		}

		$request = $this->getRequest();
		$clickId = $request->getVal( 'geclickid' );
		$newcomerTaskToken = $request->getVal( 'genewcomertasktoken' );
		$taskTypeId = $request->getVal( 'getasktype', '' );
		$missing = [];
		if ( !$clickId ) {
			$missing[] = 'geclickid';
		}
		if ( !$newcomerTaskToken ) {
			$missing[] = 'genewcomertasktoken';
		}
		if ( !$taskTypeId ) {
			$missing[] = 'getasktype';
		}
		if ( count( $missing ) ) {
			// Something is broken in our client-side code; these params should always be present.
			$errorMessage = sprintf(
				'Invalid parameters passed to Special:Homepage/newcomertask. Missing params: %s',
				implode( ',', $missing )
			);
			LoggerFactory::getInstance( 'GrowthExperiments' )->error( $errorMessage );
			if ( $this->getConfig()->get( 'GEDeveloperSetup' ) ) {
				// For developer setup wikis (local + beta/CI), throw an exception so we can
				// catch the issue in testing/CI. For production, we should
				// let the user go on to the task, even if we lose analytics for that interaction.
				throw new InvalidArgumentException( $errorMessage );
			}
		}

		$suggestedEdits = $this->getModules( Util::isMobile( $this->getSkin() ) )[ 'suggested-edits' ];
		$redirectParams = array_merge(
			[
				'getasktype' => $request->getVal( 'getasktype' ),
				// This query parameter allows us to load the help panel for the suggested edit session,
				// even if the user has the preference (probably unknowingly) disabled.
				'gesuggestededit' => 1,
				'geclickid' => $clickId,
				'genewcomertasktoken' => $newcomerTaskToken,
				// Query parameter to show the onboarding Vue dialog
				'new-onboarding' => $request->getVal( 'new-onboarding' ),
				'gerecommendationid' => $request->getVal( 'gerecommendationid' ),
				'surfaced' => $request->getVal( 'surfaced' ),
				'mpo' => $request->getVal( 'mpo' ),
			],
			$suggestedEdits instanceof SuggestedEdits ? $suggestedEdits->getRedirectParams( $taskTypeId ) : []
		);

		$statsAction = 'Click';
		$wiki = WikiMap::getCurrentWikiId();
		$this->statsFactory->withComponent( 'GrowthExperiments' )
				->getCounter( 'newcomertask_total' )
				->setLabel( 'taskType', $taskTypeId ?? '' )
				->setLabel( 'wiki', $wiki )
				->setLabel( 'action', $statsAction )
				->increment();

		$this->getOutput()->redirect(
			$title->getFullUrlForRedirect( $redirectParams )
		);
		return true;
	}
}
