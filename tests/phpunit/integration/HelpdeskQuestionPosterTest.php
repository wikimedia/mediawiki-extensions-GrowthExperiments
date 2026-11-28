<?php

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\GrowthExperimentsServices;
use GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserNotLoggedIn;
use MediaWiki\Extension\CommunityConfiguration\Tests\CommunityConfigurationTestHelpers;
use MediaWiki\MainConfigNames;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @group medium
 * @group Database
 */
class HelpdeskQuestionPosterTest extends MediaWikiIntegrationTestCase {
	use CommunityConfigurationTestHelpers;

	/**
	 * @var User|null
	 */
	private $mutableTestUser = null;

	/**
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster::__construct
	 */
	public function testConstruct() {
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => 'HelpDeskTest',
		], 'HelpPanel' );
		$context = $this->buildContext();
		$context->setUser( new User() );

		$this->expectException( UserNotLoggedIn::class );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'foo'
		);
	}

	/**
	 * @group Database
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster::submit
	 */
	public function testSubmitExistingTarget() {
		$title = Title::makeTitle( self::getDefaultWikitextNS(), 'HelpDeskTest' );
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => $title->getPrefixedDBkey(),
		], 'HelpPanel' );
		$this->insertPage( $title, '' );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$context = $this->buildContext();
		$questionPoster = new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'a great question'
		);
		$questionPoster->submit();
		$revision = $questionPoster->getRevisionId();
		$this->assertGreaterThan( 0, $revision );
		$this->assertStringNotContainsString( '##', $questionPoster->getResultUrl() );
		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $title );
		$this->assertMatchesRegularExpression(
			'/a great question/',
			$page->getContent()->getSection( 1 )->serialize()
		);
	}

	/**
	 * @group Database
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster::submit
	 * @dataProvider provideTestSectionHeader
	 */
	public function testSectionHeader( string $contentModel, string $expectedText, bool $translationExists ) {
		$this->overrideConfigValue( MainConfigNames::UseDatabaseMessages, true );
		if ( $translationExists ) {
			$this->insertPage(
				'MediaWiki:growthexperiments-help-panel-question-subject-template-with-title-' . $contentModel,
				$expectedText,
			);
		}
		$namespace = self::getDefaultWikitextNS();
		$namespaceName = $this->getServiceContainer()->getNamespaceInfo()->getCanonicalName( $namespace );
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => $namespaceName . ':HelpDeskTest',
		], 'HelpPanel' );
		$title = Title::newFromText( 'HelpDeskTest', self::getDefaultWikitextNS() );
		$this->insertPage( $title, '' );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$context = $this->buildContext();
		$questionPoster = new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'a great question'
		);
		$wrappedQuestionPoster = TestingAccessWrapper::newFromObject( $questionPoster );
		$wrappedQuestionPoster->relevantTitleRaw = 'title';
		$wrappedQuestionPoster->relevantTitle = $this->createMock( Title::class );
		$wrappedQuestionPoster->relevantTitle->method( 'getPrefixedText' )->willReturn( 'ArticleTitle' );
		$wrappedQuestionPoster->relevantTitle->method( 'getContentModel' )->willReturn( $contentModel );

		$questionPoster->submit();
		$revision = $questionPoster->getRevisionId();
		$this->assertGreaterThan( 0, $revision );
		$this->assertStringNotContainsString( '##', $questionPoster->getResultUrl() );
		$page = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $title );
		$this->assertStringContainsString(
			$expectedText,
			$page->getContent()->getSection( 1 )->serialize()
		);
	}

	/**
	 * @group Database
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster::submit
	 * @dataProvider provideTestSectionHeaderForUserPages
	 */
	public function testSectionHeaderForUserPages(
		int $namespace, ?string $pageName, string $expectedText, bool $expectLink
	) {
		$namespaceName = $this->getServiceContainer()->getNamespaceInfo()
			->getCanonicalName( self::getDefaultWikitextNS() );
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => $namespaceName . ':HelpDeskTest',
		], 'HelpPanel' );
		$title = Title::newFromText( 'HelpDeskTest', self::getDefaultWikitextNS() );
		$this->insertPage( $title, '' );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$context = $this->buildContext();
		$questionPoster = new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'a great question'
		);
		$wrappedQuestionPoster = TestingAccessWrapper::newFromObject( $questionPoster );
		$wrappedQuestionPoster->relevantTitleRaw = 'title';
		// A null page name stands for the asker's own user page
		$pageName ??= $context->getUser()->getName();
		$wrappedQuestionPoster->relevantTitle = Title::makeTitle( $namespace, $pageName );

		$questionPoster->submit();
		$section = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $title )->getContent()->getSection( 1 )->serialize();
		$heading = strtok( $section, "\n" );
		$this->assertStringContainsString( $expectedText, $heading );
		if ( $expectLink ) {
			$this->assertStringContainsString( '[[', $heading );
		} else {
			$this->assertStringNotContainsString( '[[', $heading );
		}
	}

	public static function provideTestSectionHeaderForUserPages() {
		return [
			'Another user\'s page is not linked (T440140)' => [
				NS_USER, 'Example', 'Help panel question on User:Example', false,
			],
			'User talk page stays linked' => [
				NS_USER_TALK, 'Example', 'User talk:Example', true,
			],
			'Sub-page of a user page stays linked' => [
				NS_USER, 'Example/Sandbox', 'User:Example/Sandbox', true,
			],
			'The asker\'s own user page stays linked' => [
				NS_USER, null, 'Help panel question on [[:User:', true,
			],
		];
	}

	public static function provideTestSectionHeader() {
		return [
			'Page is article' => [
				'article',
				'Help panel question on [[:ArticleTitle|ArticleTitle]]',
				false,
			],
			'Page is item' => [
				'wikibase-item',
				'Help panel question on {{Q|ArticleTitle}}',
				true,
			],
			'Page is unknown content model' => [
				'wikibase-unproperty',
				'Help panel question on [[:ArticleTitle|ArticleTitle]]',
				false,
			],
		];
	}

	/**
	 * @group Database
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster::submit
	 */
	public function testSubmitNewTarget() {
		$title = Title::makeTitle(
			self::getDefaultWikitextNS(),
			'TestSubmitNewTarget'
		);
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => $title->getPrefixedDBkey(),
		], 'HelpPanel' );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$context = $this->buildContext();
		$questionPoster = new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'a great question'
		);
		$questionPoster->submit();
		$revision = $questionPoster->getRevisionId();
		$this->assertGreaterThan( 0, $revision );
		$this->assertStringNotContainsString( '##', $questionPoster->getResultUrl() );
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );
		$this->assertMatchesRegularExpression(
			'/a great question/',
			$page->getContent()->getSection( 1 )->serialize()
		);
	}

	/**
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\HelpdeskQuestionPoster::validateRelevantTitle
	 */
	public function testValidateRelevantTitle() {
		$namespace = self::getDefaultWikitextNS();
		$namespaceName = $this->getServiceContainer()->getNamespaceInfo()->getCanonicalName( $namespace );
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => $namespaceName . ':sample',
		], 'HelpPanel' );
		$title = Title::newFromText( 'sample', $namespace );
		$this->insertPage( $title );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$context = $this->buildContext();
		$questionPoster = new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'blah',
			'sample'
		);
		$this->assertStatusOK( $questionPoster->validateRelevantTitle() );
		$context = $this->buildContext();
		$questionPoster = new HelpdeskQuestionPoster(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'blah',
			'>123'
		);
		$this->assertStatusError(
			'growthexperiments-help-panel-questionposter-invalid-title',
			$questionPoster->validateRelevantTitle()
		);
	}

	/**
	 * @covers \GrowthExperiments\HelpPanel\QuestionPoster\QuestionPoster::submit
	 */
	public function testResultUrlFragmentMatchesExpandedHeading() {
		$title = Title::makeTitle( self::getDefaultWikitextNS(), 'HelpDeskTest' );
		$this->overrideProviderConfig( [
			'GEHelpPanelHelpDeskTitle' => $title->getPrefixedDBkey(),
		], 'HelpPanel' );
		$this->insertPage( $title, '' );

		$geServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$context = $this->buildContext();
		$questionPoster = new class(
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFactory(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getPermissionManager(),
			$this->getServiceContainer()->getStatsFactory(),
			$geServices->getHelpPanel(),
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ),
			ExtensionRegistry::getInstance()->isLoaded( 'Flow' ),
			$context,
			$context,
			'a great question'
		) extends HelpdeskQuestionPoster {
			/** @inheritDoc */
			protected function getSectionHeaderTemplate() {
				return 'Question on {{lc:EXPANDED}}';
			}
		};
		$questionPoster->submit();

		$linkAnchor = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )
			->getParserOutput()->getTOCData()->getSections()[0]->linkAnchor;
		$this->assertStringContainsString( 'expanded', $linkAnchor );
		$this->assertSame( $linkAnchor, parse_url( $questionPoster->getResultUrl(), PHP_URL_FRAGMENT ) );
	}

	private function buildContext() {
		if ( $this->mutableTestUser === null ) {
			$this->mutableTestUser = $this->getMutableTestUser()->getUser();
		}
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setRequest( new FauxRequest( [], true ) );
		$context->setUser( $this->mutableTestUser );
		return $context;
	}

}
