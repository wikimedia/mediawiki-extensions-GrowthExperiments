<?php

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\GrowthExperimentsServices;
use GrowthExperiments\MentorDashboard\MentorTools\IMentorWeights;
use GrowthExperiments\MentorDashboard\MentorTools\MentorStatusManager;
use GrowthExperiments\Mentorship\Provider\MentorProvider;
use MediaWiki\Extension\CommunityConfiguration\CommunityConfigurationServices;
use MediaWiki\Extension\CommunityConfiguration\Provider\IConfigurationProvider;
use MediaWiki\Extension\CommunityConfiguration\Tests\CommunityConfigurationTestHelpers;
use MediaWiki\Json\FormatJson;
use MediaWiki\User\UserIdentity;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;

/**
 * @covers \GrowthExperiments\Config\Providers\MentorListConfigProvider
 * @group Database
 */
class MentorListConfigProviderTest extends MediaWikiIntegrationTestCase {
	use CommunityConfigurationTestHelpers;

	public static function provideValidMentorList() {
		return [
			'empty object' => [ '{"Mentors": {}}' ],
		];
	}

	/**
	 * @dataProvider provideValidMentorList
	 */
	public function testValidMentorList( string $validMentorList ) {
		$status = $this->editPage(
			'MediaWiki:GrowthMentors.json',
			$validMentorList
		);
		$this->assertStatusOK( $status );
	}

	public static function provideInvalidMentors() {
		return [
			'too long message' => [
				[ 'username' => 'Mentor1', 'weight' => 0, 'message' => str_repeat( 'a', 1001 ) ],
			],
		];
	}

	/**
	 * @dataProvider provideInvalidMentors
	 */
	public function testInvalidMentors( array $invalidMentor ) {
		$status = $this->editPage(
			'MediaWiki:GrowthMentors.json',
			FormatJson::encode( [ 'Mentors' => [
				1 => $invalidMentor,
			] ] )
		);

		$this->assertStatusError( 'communityconfiguration-schema-validation-error', $status );
	}

	public function testLoadsEmptyPage() {
		$this->getNonexistingTestPage( 'MediaWiki:GrowthMentors.json' );
		$provider = CommunityConfigurationServices::wrap( $this->getServiceContainer() )
			->getConfigurationProviderFactory()
			->newProvider( 'GrowthMentorList' );

		$status = $provider->loadValidConfiguration();
		$this->assertStatusOK( $status );
		$this->assertStatusValue( [ 'Mentors' => [] ], $status );
	}

	public static function provideLoadsFromInvalid() {
		return [
			'empty array' => [ [], [ 'Mentors' => [] ] ],
		];
	}

	/**
	 * @param array $expectedMentorList
	 * @param mixed $storedConfig
	 * @dataProvider provideLoadsFromInvalid
	 */
	public function testLoadsFromInvalid( array $expectedMentorList, mixed $storedConfig ) {
		// Several WMF wikis have GrowthMentors.json with content that would be invalid under
		// jsonschema. Verify such content can be still loaded.
		$this->overrideProviderConfig( $storedConfig, 'GrowthMentorList' );

		$provider = CommunityConfigurationServices::wrap( $this->getServiceContainer() )
			->getConfigurationProviderFactory()
			->newProvider( 'GrowthMentorList' );
		$status = $provider->loadValidConfiguration();
		$this->assertStatusOK( $status );
		$this->assertStatusValue( [ 'Mentors' => $expectedMentorList ], $status );
	}

	private function getProvider(): IConfigurationProvider {
		return CommunityConfigurationServices::wrap( $this->getServiceContainer() )
			->getConfigurationProviderFactory()
			->newProvider( 'GrowthMentorList' );
	}

	private function getMentorProvider(): MentorProvider {
		return GrowthExperimentsServices::wrap( $this->getServiceContainer() )
			->getMentorProvider();
	}

	/**
	 * Edit the mentor list page directly, as an interface administrator does
	 */
	private function editMentorList( UserIdentity ...$mentors ): void {
		$mentorList = [];
		foreach ( $mentors as $mentor ) {
			$mentorList[$mentor->getId()] = [
				'username' => $mentor->getName(),
				'message' => null,
				'weight' => IMentorWeights::WEIGHT_NORMAL,
			];
		}
		$this->assertStatusOK( $this->editPage(
			'MediaWiki:GrowthMentors.json',
			FormatJson::encode( [ 'Mentors' => (object)$mentorList ] )
		) );
	}

	public function testManualEditInvalidatesMentorProviderInProcessCache() {
		// To ensure the test passes in CI
		$this->getServiceContainer()->getMainWANObjectCache()->useInterimHoldOffCaching( false );

		$oldMentor = $this->getMutableTestUser()->getUserIdentity();
		$newMentor = $this->getMutableTestUser()->getUserIdentity();
		$this->editMentorList( $oldMentor );

		$mentorProvider = $this->getMentorProvider();
		$this->assertTrue( $mentorProvider->isMentor( $oldMentor ) );
		$this->assertFalse( $mentorProvider->isMentor( $newMentor ) );

		$this->editMentorList( $newMentor );

		$this->assertFalse( $mentorProvider->isMentor( $oldMentor ) );
		$this->assertTrue( $mentorProvider->isMentor( $newMentor ) );
		$this->assertSame( [ $newMentor->getId() ], array_keys( $mentorProvider->getMentors() ) );
	}

	public function testManualEditPurgesSharedMentorListCache() {
		// Keep the same cache backend across the requests that resetServices() simulates

		$this->setMainCache( new HashBagOStuff() );
		$oldMentor = $this->getMutableTestUser()->getUserIdentity();
		$newMentor = $this->getMutableTestUser()->getUserIdentity();
		$this->editMentorList( $oldMentor );

		// Request 1 caches the list of mentors
		$this->resetServices();
		$this->assertTrue( $this->getMentorProvider()->isMentor( $oldMentor ) );

		// Request 2 edits the mentor list
		$this->resetServices();
		$this->editMentorList( $newMentor );

		// Request 3 reads the list of mentors
		$this->resetServices();
		// Necessary if CI is too fast and reuses the invalidated key
		$this->getServiceContainer()->getMainWANObjectCache()->useInterimHoldOffCaching( false );
		$mentorProvider = $this->getMentorProvider();
		$this->assertFalse( $mentorProvider->isMentor( $oldMentor ) );
		$this->assertTrue( $mentorProvider->isMentor( $newMentor ) );
	}

	public function testInvalidateCacheClearsAwayReasonOfAllMentors() {
		$mentors = [
			$this->getMutableTestUser()->getUserIdentity(),
			$this->getMutableTestUser()->getUserIdentity(),
		];
		$mentorStatusManager = GrowthExperimentsServices::wrap( $this->getServiceContainer() )
			->getMentorStatusManager();
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();

		foreach ( $mentors as $mentor ) {
			$this->assertNull( $mentorStatusManager->getAwayReason( $mentor ) );

			// Bypass MentorStatusManager, so that its cache keeps the old away reason
			$userOptionsManager->setOption(
				$mentor,
				MentorStatusManager::MENTOR_AWAY_TIMESTAMP_PREF,
				'22221231000000'
			);
			$userOptionsManager->saveOptions( $mentor );
			$this->assertNull( $mentorStatusManager->getAwayReason( $mentor ) );
		}

		$this->getProvider()->invalidateCache();

		foreach ( $mentors as $mentor ) {
			$this->assertSame(
				MentorStatusManager::AWAY_BECAUSE_TIMESTAMP,
				$mentorStatusManager->getAwayReason( $mentor )
			);
		}
	}
}
