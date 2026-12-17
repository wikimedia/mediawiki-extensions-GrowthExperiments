<?php

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\AccountSetup\AccountSetupHooks;
use GrowthExperiments\FeatureManager;
use GrowthExperiments\GrowthExperimentsServices;
use GrowthExperiments\HomeAvailability;
use GrowthExperiments\HomepageHooks;
use GrowthExperiments\HomepageModules\ReadingRecommendations;
use GrowthExperiments\Mentorship\StaticMentorManager;
use GrowthExperiments\Specials\SpecialHomepage;
use InvalidArgumentException;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\CommunityConfiguration\CommunityConfigurationServices;
use MediaWiki\Extension\TestKitchen\Sdk\ExperimentInterface;
use MediaWiki\Extension\TestKitchen\Sdk\ExperimentManager;
use MediaWiki\Http\MWHttpRequest;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;

/**
 * @group Database
 * @covers \GrowthExperiments\Specials\SpecialHomepage
 */
class SpecialHomepageTest extends SpecialPageTestBase {
	use \MockHttpTrait;

	private ?ExperimentManager $experimentManager = null;

	protected function setUp(): void {
		parent::setUp();
		// Special:Homepage redirects to Special:Home when Home is available.
		// Turn Home off, so that the result does not depend on the local settings.
		$this->overrideConfigValue( 'GEHomeEnabled', false );
	}

	/**
	 * @inheritDoc
	 */
	protected function newSpecialPage() {
		$this->setService( 'GrowthExperimentsMentorManager', new StaticMentorManager( [] ) );

		// Needed to avoid errors in DeferredUpdates from the SpecialHomepageLogger
		$mwHttpRequest = $this->createMock( MWHttpRequest::class );
		$mwHttpRequest->method( 'execute' )
			->willReturn( new \StatusValue() );
		$this->installMockHttp( $mwHttpRequest );

		$growthExperimentsServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$communityConfigServices = CommunityConfigurationServices::wrap( $this->getServiceContainer() );
		return new SpecialHomepage(
			$growthExperimentsServices->getHomepageModuleRegistry(),
			$this->getServiceContainer()->getStatsFactory(),
			$growthExperimentsServices->getMentorManager(),
			$communityConfigServices->getMediaWikiConfigRouter(),
			$this->getServiceContainer()->getUserOptionsManager(),
			$this->getServiceContainer()->getTitleFactory(),
			$growthExperimentsServices->getFeatureManager(),
			$growthExperimentsServices->getNewcomerTasksUserOptionsLookup(),
			$this->getServiceContainer()->getJobQueueGroup(),
			$growthExperimentsServices->getLogger(),
			$this->experimentManager,
		);
	}

	public function testHomepageDoesNotRenderWhenPreferenceIsDisabled() {
		$user = $this->getTestUser()->getUser();

		$this->expectException( ErrorPageError::class );
		$this->expectExceptionMessage( 'To enable the newcomer homepage, visit your' );

		$this->executeSpecialPage( '', null, null, $user );
	}

	public function testHomepageRendersWhenPreferenceIsEnabled() {
		$user = $this->enableHomepageForTesting();
		$response = $this->executeSpecialPage( '', null, null, $user );
		$this->assertStringContainsString( 'growthexperiments-homepage-container', $response[0] );
	}

	public function testReadingRecommendationsModuleRendersWhenInEarlyOnboardingTreatmentGroup() {
		$user = $this->enableHomepageForTesting();

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$context = RequestContext::getMain();
		$context->setAuthority( $user );
		$context->setLanguage( 'qqx' );
		$response = $this->executeSpecialPage( context: $context );
		$this->assertStringContainsString(
			'growthexperiments-homepage-module-reading-recommendations',
			$response[0]
		);
		// The Vue mount div renders even when the recommendations list is
		// empty, which it is here: no Featured category is configured.
		$this->assertStringContainsString( 'reading-recommendations-vue-root', $response[0] );

		$jsConfigVars = $context->getOutput()->getJsConfigVars();
		$this->assertArrayHasKey( 'homepagemodules', $jsConfigVars );
		$homepageModules = $jsConfigVars['homepagemodules'];
		$this->assertArrayHasKey( ReadingRecommendations::MODULE_ID, $homepageModules );
		$readingRecommendations = $homepageModules[ReadingRecommendations::MODULE_ID];
		$this->assertSame( [], $readingRecommendations['recommendations'] );
		$this->assertFalse( $readingRecommendations['hasInterests'] );
		$this->assertTrue( $jsConfigVars['wgGEEarlyOnboardingTreatment'] );
	}

	/**
	 * AccountSetupHooks sends the exposure after the signup. The page must not send it again.
	 */
	public function testDoesNotSendExposureWhenAccountSetupIsShown(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'TestKitchen' );
		$user = $this->enableHomepageForTesting();
		$this->mockEarlyOnboardingTreatment();
		$this->experimentManager = $this->newExperimentManagerExpectingExposures( $this->never() );

		$response = $this->executeSpecialPage( '', null, null, $user );
		$this->assertStringContainsString( 'growthexperiments-account_setup', $response[0] );
	}

	private function mockEarlyOnboardingTreatment(): void {
		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );
	}

	/**
	 * Enable Home without PersonalDashboard. CI does not always load
	 * PersonalDashboard, and FeatureManager::isHomeEnabledForUser() requires it.
	 */
	private function mockHomeEnabledForUser(): void {
		$featureManager = $this->newFeatureManagerMock( HomeAvailability::Wikiwide );
		$featureManager->method( 'isHomeEnabledForUser' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );
	}

	/**
	 * HomepageHooks::onSpecialPage_initList() reads the Home availability from
	 * the service. PHPUnit cannot make up an enum return value.
	 */
	private function newFeatureManagerMock(
		HomeAvailability $homeAvailability = HomeAvailability::Unavailable
	): FeatureManager&MockObject {
		$featureManager = $this->createMock( FeatureManager::class );
		$featureManager->method( 'getHomeAvailability' )->willReturn( $homeAvailability );
		return $featureManager;
	}

	private function newExperimentManagerExpectingExposures(
		InvocationOrder $expectedExposures
	): ExperimentManager {
		$experiment = $this->createMock( ExperimentInterface::class );
		$experiment->expects( $expectedExposures )->method( 'sendExposure' );
		$experimentManager = $this->createMock( ExperimentManager::class );
		$experimentManager->method( 'getExperiment' )->willReturn( $experiment );
		return $experimentManager;
	}

	public function testReadingRecommendationsModuleHiddenWhenNotInEarlyOnboardingTreatmentGroup() {
		$user = $this->enableHomepageForTesting();

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( false );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$context = RequestContext::getMain();
		$context->setAuthority( $user );
		$response = $this->executeSpecialPage( context: $context );
		$this->assertStringNotContainsString( 'reading-recommendations', $response[0] );
		$this->assertFalse( $context->getOutput()->getJsConfigVars()['wgGEEarlyOnboardingTreatment'] );
	}

	public function testReadingRecommendationsModuleIsLaterWhenUserSelectsEditingOnDesktop() {
		$user = $this->enableHomepageForTesting();
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, AccountSetupHooks::ACCOUNT_SETUP_MOTIVATION_PROP, "editing" );
		$userOptionsManager->saveOptions( $user );

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$response = $this->executeSpecialPage( '', null, null, $user );

		$pageOutput = $response[0];
		$this->assertMatchesRegularExpression(
			self::buildRegexStringContainsInOrder( 'data-module-name="suggested-edits"',
				'data-module-name="reading-recommendations"' ),
			$pageOutput,
			'Reading recommendations appears after editing module'
		);
	}

	public function testReadingRecommendationsModuleIsLaterWhenUserSelectsEditingOnMobile() {
		$context = RequestContext::getMain();
		$user = $this->enableHomepageForTesting();
		$context->setAuthority( $user );
		$context->setLanguage( 'qqx' );
		$context->setTitle( Title::newFromText( 'Homepage' ) );
		$skinFactory = MediaWikiServices::getInstance()->getSkinFactory();
		$context->setSkin( $skinFactory->makeSkin( 'minerva' ) );

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$homepage = $this->newSpecialPage();

		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, AccountSetupHooks::ACCOUNT_SETUP_MOTIVATION_PROP, "editing" );
		$userOptionsManager->saveOptions( $user );

		$response = $this->executeSpecialPage( '', null, null, $user );

		$pageOutput = $response[0];
		$this->assertMatchesRegularExpression(
			self::buildRegexStringContainsInOrder( 'data-module-name="suggested-edits"',
				'data-module-name="reading-recommendations"' ),
			$pageOutput,
			'Reading recommendations appears after editing module'
		);
	}

	public function testHomepageLoadsCorrectModuleOrderOnMobileWhenCommunityUpdatesDisabled() {
		$this->overrideConfigValue( 'GECommunityUpdatesEnabled', false );
		$user = $this->enableHomepageForTestingWithReadingUser();
		$context = RequestContext::getMain();
		$context->setAuthority( $user );
		$context->setLanguage( 'qqx' );
		$context->setTitle( Title::newFromText( 'Homepage' ) );
		$skinFactory = MediaWikiServices::getInstance()->getSkinFactory();
		$context->setSkin( $skinFactory->makeSkin( 'minerva' ) );

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$response = $this->executeSpecialPage( '', null, null, $user, false, $context );

		$pageOutput = $response[0];
		$this->assertMatchesRegularExpression(
			self::buildRegexStringContainsInOrder( 'data-module-name="reading-recommendations"',
				'data-module-name="suggested-edits"', 'data-module-name="impact"', 'data-module-name="help"' ),
			$pageOutput,
			'Reading recommendations appears before other modules'
		);
	}

	public function testReadingRecommendationsModuleFirstWhenUserSelectedReadingAsAccountMotivationOnDesktop() {
		$user = $this->enableHomepageForTestingWithReadingUser();

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$response = $this->executeSpecialPage( '', null, null, $user );

		$pageOutput = $response[0];
		$this->assertMatchesRegularExpression(
			self::buildRegexStringContainsInOrder( 'data-module-name="reading-recommendations"',
				'data-module-name="suggested-edits"', 'data-module-name="impact"', 'data-module-name="help"' ),
			$pageOutput,
			'Reading recommendations appears before other modules'
		);
	}

	public function testReadingRecommendationsModuleFirstWhenUserSelectedReadingAsAccountMotivationOnMobile() {
		$user = $this->enableHomepageForTestingWithReadingUser();

		$featureManager = $this->newFeatureManagerMock();
		$featureManager->method( 'isEarlyOnboardingExperimentTreatment' )->willReturn( true );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );

		$context = RequestContext::getMain();
		$context->setAuthority( $user );
		$context->setLanguage( 'qqx' );
		$context->setTitle( Title::newFromText( 'Homepage' ) );
		$skinFactory = MediaWikiServices::getInstance()->getSkinFactory();
		$context->setSkin( $skinFactory->makeSkin( 'minerva' ) );

		$response = $this->executeSpecialPage( '', null, null, $user, false, $context );

		$pageOutput = $response[0];
		$this->assertMatchesRegularExpression(
			self::buildRegexStringContainsInOrder( 'data-module-name="reading-recommendations"',
				'data-module-name="suggested-edits"', 'data-module-name="impact"', 'data-module-name="help"' ),
			$pageOutput,
			'Reading recommendations appears before other modules'
		);
	}

	/**
	 * @dataProvider provideRedirectToHome
	 */
	public function testRedirectsToHomeWhenHomeIsEnabledForUser( string $subPage ) {
		$this->mockHomeEnabledForUser();
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( [ 'source' => 'personaltoolslink' ] ) );

		$this->executeSpecialPage( $subPage, null, null, null, false, $context );

		$this->assertSame(
			SpecialPage::getTitleFor( 'Home' )->getFullUrlForRedirect( [ 'source' => 'personaltoolslink' ] ),
			$context->getOutput()->getRedirect()
		);
	}

	public static function provideRedirectToHome(): array {
		return [
			'no subpage' => [ '' ],
			'mobile module subpage' => [ 'impact' ],
		];
	}

	public function testDoesNotRedirectToHomeWhenHomeIsNotEnabledForUser() {
		$this->overrideConfigValue( 'GEHomeEnabled', false );
		$user = $this->enableHomepageForTesting();
		$context = new RequestContext();
		$context->setAuthority( $user );

		$response = $this->executeSpecialPage( '', null, null, $user, false, $context );

		$this->assertSame( '', $context->getOutput()->getRedirect() );
		$this->assertStringContainsString( 'growthexperiments-homepage-container', $response[0] );
	}

	public function testDoesNotRedirectToHomeWhenTheUserHasNotEnabledTheBetaFeature() {
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->markTestSkippedIfExtensionNotLoaded( 'BetaFeatures' );
		$this->overrideConfigValues( [
			'GEHomeEnabled' => false,
			'GEHomeBetaFeatureEnabled' => true,
			'BetaFeaturesAllowList' => null,
		] );
		$user = $this->enableHomepageForTesting();
		$context = new RequestContext();
		$context->setAuthority( $user );

		$response = $this->executeSpecialPage( '', null, null, $user, false, $context );

		$this->assertSame( '', $context->getOutput()->getRedirect() );
		$this->assertStringContainsString( 'growthexperiments-homepage-container', $response[0] );
	}

	public function testRedirectsToHomeWhenTheUserHasEnabledTheBetaFeature() {
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->markTestSkippedIfExtensionNotLoaded( 'BetaFeatures' );
		$this->overrideConfigValues( [
			'GEHomeEnabled' => false,
			'GEHomeBetaFeatureEnabled' => true,
			'BetaFeaturesAllowList' => null,
		] );
		$user = $this->enableHomepageForTesting();
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, 'growthexperiments-home-betafeature', 1 );
		$userOptionsManager->saveOptions( $user );
		$context = new RequestContext();
		$context->setAuthority( $user );

		$this->executeSpecialPage( '', null, null, $user, false, $context );

		$this->assertSame(
			SpecialPage::getTitleFor( 'Home' )->getFullUrlForRedirect(),
			$context->getOutput()->getRedirect()
		);
	}

	public function testNewcomerTaskSubpageDoesNotRedirectToHome() {
		$this->mockHomeEnabledForUser();
		$page = $this->getExistingTestPage();
		$user = $this->enableHomepageForTesting();
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( [
			'geclickid' => 'abc',
			'genewcomertasktoken' => 'def',
			'getasktype' => 'copyedit',
		] ) );
		$context->setAuthority( $user );

		$this->executeSpecialPage(
			'newcomertask/' . $page->getId(), null, null, $user, false, $context
		);

		$redirect = $context->getOutput()->getRedirect();
		$this->assertStringContainsString( wfUrlencode( $page->getTitle()->getPrefixedDBkey() ), $redirect );
		$this->assertStringContainsString( 'gesuggestededit=1', $redirect );
	}

	/**
	 * @dataProvider provideTestMissingParametersToNewcomerTaskSubpath
	 * @param array $params
	 * @param array $expectedMissingParams
	 */
	public function testMissingParametersToNewcomerTaskSubpath(
		array $params, array $expectedMissingParams
	) {
		// Make sure that the title ID is valid
		$titleId = $this->getExistingTestPage()->getId();
		$this->overrideConfigValue( 'GEDeveloperSetup', true );
		$user = $this->enableHomepageForTesting();
		$request = new FauxRequest( $params );
		$this->expectException( InvalidArgumentException::class );
		$message = sprintf(
			'Invalid parameters passed to Special:Homepage/newcomertask. Missing params: %s',
			implode( ',', $expectedMissingParams )
		);
		$this->expectExceptionMessage( $message );
		$this->executeSpecialPage( 'newcomertask/' . $titleId, $request, null, $user );
	}

	private function enableHomepageForTestingWithReadingUser(): User {
		$this->overrideConfigValues( [
			'GEHelpPanelHelpDeskTitle' => 'HelpDeskTitle',
		] );
		$user = $this->getMutableTestUser()->getUser();
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, HomepageHooks::HOMEPAGE_PREF_ENABLE, 1 );
		$userOptionsManager->setOption( $user, HomepageHooks::HOMEPAGE_PREF_PT_LINK, 1 );
		$userOptionsManager->setOption( $user, AccountSetupHooks::ACCOUNT_SETUP_MOTIVATION_PROP, "reading" );
		$userOptionsManager->saveOptions( $user );

		return $user;
	}

	private function enableHomepageForTesting(): User {
		$this->overrideConfigValues( [
			'GEHelpPanelHelpDeskTitle' => 'HelpDeskTitle',
		] );
		$user = $this->getMutableTestUser()->getUser();
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, HomepageHooks::HOMEPAGE_PREF_ENABLE, 1 );
		$userOptionsManager->setOption( $user, HomepageHooks::HOMEPAGE_PREF_PT_LINK, 1 );
		$userOptionsManager->saveOptions( $user );
		return $user;
	}

	public static function provideTestMissingParametersToNewcomerTaskSubpath(): array {
		return [
			'missing click id' => [
				[
					'genewcomertasktoken' => 2,
					'getasktype' => 'links',
				],
				[
					'geclickid',
				],
			],
			'null click id' => [
				[
					'geclickid' => null,
					'genewcomertasktoken' => 2,
					'getasktype' => 'copyedit',
				],
				[
					'geclickid',
				],
			],
			'missing token' => [
				[
					'geclickid' => 1,
					'getasktype' => 'copyedit',
				],
				[
					'genewcomertasktoken',
				],
			],
			'null token' => [
				[
					'genewcomertasktoken' => null,
					'geclickid' => 1,
					'getasktype' => 'copyedit',
				],
				[
					'genewcomertasktoken',
				],
			],
			'missing task type' => [
				[
					'genewcomertasktoken' => 2,
					'geclickid' => 1,
				],
				[
					'getasktype',
				],
			],
			'null task type' => [
				[
					'genewcomertasktoken' => 2,
					'geclickid' => 1,
					'getasktype' => null,
				],
				[
					'getasktype',
				],
			],
		];
	}

	private static function buildRegexStringContainsInOrder( string ...$strings ): string {
		return '/\b' . implode( '.*\b', $strings ) . '/s';
	}
}
