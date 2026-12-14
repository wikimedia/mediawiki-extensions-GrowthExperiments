<?php

declare( strict_types = 1 );

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\PersonalDashboard\CommunityUpdates;
use MediaWiki\Config\HashConfig;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\CommunityConfiguration\Provider\ConfigurationProviderFactory;
use MediaWiki\Extension\CommunityConfiguration\Provider\IConfigurationProvider;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\User\User;
use MediaWiki\User\UserEditTracker;
use MediaWikiIntegrationTestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use StatusValue;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @group medium
 * @covers \GrowthExperiments\PersonalDashboard\CommunityUpdates
 */
class CommunityUpdatesTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'PersonalDashboard' );
		$this->markTestSkippedIfExtensionNotLoaded( 'CommunityConfiguration' );
	}

	/**
	 * A mocked LinkRenderer: the real one looks up if the page exists, and
	 * that needs the database. The test only needs the link attributes.
	 *
	 * @param string $ctaPageTitle The page title of the call to action
	 * @param array &$linkAttribs Receives the attributes of the call to action link
	 * @return CommunityUpdates
	 */
	private function newCommunityUpdatesModule( string $ctaPageTitle, array &$linkAttribs ): CommunityUpdates {
		$user = $this->createMock( User::class );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $user );

		$userEditTracker = $this->createMock( UserEditTracker::class );
		$userEditTracker->method( 'getUserEditCount' )->willReturn( 10 );

		$provider = $this->createMock( IConfigurationProvider::class );
		$provider->method( 'loadValidConfiguration' )->willReturn( StatusValue::newGood( (object)[
			'GEHomepageCommunityUpdatesEnabled' => true,
			'GEHomepageCommunityUpdatesMinEdits' => 0,
			'GEHomepageCommunityUpdatesContentTitle' => 'Title',
			'GEHomepageCommunityUpdatesContentBody' => 'Body',
			'GEHomepageCommunityUpdatesCallToAction' => (object)[
				'pageTitle' => $ctaPageTitle,
				'buttonText' => 'Join',
			],
			'GEHomepageCommunityUpdatesThumbnailFile' => (object)[ 'title' => '' ],
			'GEHomepageCommunityUpdatesThumbnailAddDarkModeBackground' => false,
		] ) );
		$providerFactory = $this->createMock( ConfigurationProviderFactory::class );
		$providerFactory->method( 'newProvider' )->willReturn( $provider );

		$linkRenderer = $this->createMock( LinkRenderer::class );
		$linkRenderer->method( 'makeLink' )->willReturnCallback(
			static function ( $target, $text, array $extraAttribs ) use ( &$linkAttribs ) {
				$linkAttribs = $extraAttribs;
				return '';
			}
		);

		return new CommunityUpdates(
			$context,
			$userEditTracker,
			$providerFactory,
			$linkRenderer,
			$this->getServiceContainer()->getTitleFactory(),
			WANObjectCache::newEmpty(),
			$this->createNoOpMock( HttpRequestFactory::class ),
			new HashConfig( [ 'GECommunityUpdatesEnabled' => true ] ),
			new NullLogger()
		);
	}

	/**
	 * The Home instrumentation reads data-link-data and sends it as cta_target.
	 * It must keep the namespace, so that the data can tell pages apart.
	 */
	public function testCallToActionLinkDataHasTheNamespace() {
		$linkAttribs = [];
		$module = $this->newCommunityUpdatesModule( 'Project:Editathon 2026', $linkAttribs );

		$this->assertTrue( ( new ReflectionMethod( $module, 'canRender' ) )->invoke( $module ) );
		( new ReflectionMethod( $module, 'getBody' ) )->invoke( $module );

		$projectNamespace = $this->getServiceContainer()->getContentLanguage()->getNsText( NS_PROJECT );
		$this->assertSame( $projectNamespace . ':Editathon_2026', $linkAttribs['data-link-data'] );
	}
}
