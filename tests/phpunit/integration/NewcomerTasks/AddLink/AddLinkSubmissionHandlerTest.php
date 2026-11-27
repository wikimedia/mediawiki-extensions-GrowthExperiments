<?php

namespace GrowthExperiments\Tests\Integration;

use GrowthExperiments\GrowthExperimentsServices;
use GrowthExperiments\NewcomerTasks\AddLink\LinkRecommendation;
use GrowthExperiments\NewcomerTasks\AddLink\LinkRecommendationLink;
use GrowthExperiments\NewcomerTasks\AddLink\LinkRecommendationMetadata;
use GrowthExperiments\NewcomerTasks\TaskType\LinkRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\TaskType;
use MediaWikiIntegrationTestCase;
use StatusValue;

/**
 * @covers \GrowthExperiments\NewcomerTasks\AddLink\AddLinkSubmissionHandler
 * @group Database
 */
class AddLinkSubmissionHandlerTest extends MediaWikiIntegrationTestCase {

	private function assertFatalWithExistingMessage( string $expectedKey, StatusValue $status ): void {
		$this->assertStatusNotOK( $status );
		$this->assertStatusError( $expectedKey, $status );
		foreach ( $status->getMessages() as $message ) {
			$this->assertTrue(
				wfMessage( $message->getKey() )->exists(),
				'Message "' . $message->getKey() . '" should exist'
			);
		}
	}

	private function getTaskType(): TaskType {
		return new LinkRecommendationTaskType( 'link-recommendation', TaskType::DIFFICULTY_EASY );
	}

	public function testHandleWithoutLinkRecommendation(): void {
		$page = $this->getExistingTestPage( 'AddLinkSubmissionHandlerTest no recommendation' );
		$user = $this->getTestUser()->getUser();
		$handler = GrowthExperimentsServices::wrap( $this->getServiceContainer() )
			->getAddLinkSubmissionHandler();

		$status = $handler->handle(
			$this->getTaskType(),
			$page,
			$user,
			$page->getLatest(),
			null,
			[ 'acceptedTargets' => [], 'rejectedTargets' => [], 'skippedTargets' => [] ]
		);
		$this->assertFatalWithExistingMessage( 'apierror-growthexperiments-addlink-handler-notfound', $status );
	}

	public function testHandleWithUnexpectedTargets(): void {
		$page = $this->getExistingTestPage( 'AddLinkSubmissionHandlerTest wrong targets' );
		$user = $this->getTestUser()->getUser();
		$growthServices = GrowthExperimentsServices::wrap( $this->getServiceContainer() );
		$growthServices->getLinkRecommendationStore()->insertExistingLinkRecommendation(
			new LinkRecommendation(
				$page->getTitle(),
				$page->getId(),
				$page->getLatest(),
				[ new LinkRecommendationLink( 'Foo', 'Foo', 0, 0, 0.9, '', '', 0 ) ],
				new LinkRecommendationMetadata( 'v1', 1, [], 1577865600 )
			)
		);

		$status = $growthServices->getAddLinkSubmissionHandler()->handle(
			$this->getTaskType(),
			$page,
			$user,
			$page->getLatest(),
			null,
			[ 'acceptedTargets' => [ 'Bar' ], 'rejectedTargets' => [], 'skippedTargets' => [] ]
		);
		$this->assertFatalWithExistingMessage(
			'apierror-growthexperiments-addlink-handler-wrongtargets', $status
		);
	}

}
