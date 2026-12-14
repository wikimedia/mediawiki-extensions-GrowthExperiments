<?php

declare( strict_types = 1 );

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\FeatureManager;
use GrowthExperiments\GrowthExperimentsServices;
use GrowthExperiments\HomepageModules\SuggestedEdits;
use MediaWiki\Context\RequestContext;
use MediaWikiIntegrationTestCase;
use StatusValue;

/**
 * @covers \GrowthExperiments\NewcomerTasks\NewcomerTasksChangeTagsManager
 * @group Database
 */
class NewcomerTasksChangeTagsManagerTest extends MediaWikiIntegrationTestCase {
	public function testReturnsAddLinkTags(): void {
		$user = $this->getTestUser()->getUser();
		$ctx = RequestContext::getMain();
		$ctx->setUser( $user );
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, SuggestedEdits::ACTIVATED_PREF, true );
		$sut = GrowthExperimentsServices::wrap( $this->getServiceContainer() )->getNewcomerTasksChangeTagsManager();

		$status = $sut->getTags( 'link-recommendation', $user );

		$this->assertStatusGood( $status );
		$this->assertSame( [ 'newcomer task', 'newcomer task add link' ], $status->getValue() );
	}

	public function testReturnsAddLinkReadViewTags(): void {
		$user = $this->getTestUser()->getUser();
		$ctx = RequestContext::getMain();
		$ctx->setUser( $user );
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, SuggestedEdits::ACTIVATED_PREF, true );
		$sut = GrowthExperimentsServices::wrap( $this->getServiceContainer() )->getNewcomerTasksChangeTagsManager();

		$status = $sut->getTags( 'link-recommendation', $user, true );

		$this->assertStatusGood( $status );
		$this->assertSame(
			[
				'newcomer task',
				'newcomer task add link',
				'newcomer task read view suggestion',
			],
			$status->getValue()
		);
	}

	/**
	 * Special:Home offers tasks without setting the activated preference, for example to
	 * accounts that existed before Home was enabled on their wiki (T447849).
	 */
	public function testReturnsTagsForHomeUserWithoutActivatedPreference(): void {
		$status = $this->getTagsForUserWithoutActivatedPreference( true );

		$this->assertStatusGood( $status );
		$this->assertSame( [ 'newcomer task', 'newcomer task add link' ], $status->getValue() );
	}

	public function testReturnsErrorForUserWithoutActivatedPreferenceOrHome(): void {
		$status = $this->getTagsForUserWithoutActivatedPreference( false );

		$this->assertStatusError( 'Suggested edits are not enabled or activated for your user.', $status );
	}

	private function getTagsForUserWithoutActivatedPreference( bool $isHomeEnabledForUser ): StatusValue {
		$user = $this->getMutableTestUser()->getUser();
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, SuggestedEdits::ACTIVATED_PREF, 0 );
		$userOptionsManager->saveOptions( $user );
		$featureManager = $this->createMock( FeatureManager::class );
		$featureManager->method( 'isHomeEnabledForUser' )
			->with( $user )
			->willReturn( $isHomeEnabledForUser );
		$this->setService( 'GrowthExperimentsFeatureManager', $featureManager );
		RequestContext::getMain()->setUser( $user );
		$sut = GrowthExperimentsServices::wrap( $this->getServiceContainer() )->getNewcomerTasksChangeTagsManager();

		return $sut->getTags( 'link-recommendation', $user );
	}
}
