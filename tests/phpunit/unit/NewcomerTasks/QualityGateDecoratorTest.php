<?php

namespace GrowthExperiments\Tests\Unit;

use GrowthExperiments\NewcomerTasks\AddImage\ImageRecommendationSubmissionLogFactory;
use GrowthExperiments\NewcomerTasks\AddLink\LinkRecommendationSubmissionLogFactory;
use GrowthExperiments\NewcomerTasks\AddSectionImage\SectionImageRecommendationSubmissionLogFactory;
use GrowthExperiments\NewcomerTasks\CampaignConfig;
use GrowthExperiments\NewcomerTasks\ConfigurationLoader\StaticConfigurationLoader;
use GrowthExperiments\NewcomerTasks\NewcomerTasksLog;
use GrowthExperiments\NewcomerTasks\NewcomerTasksUserOptionsLookup;
use GrowthExperiments\NewcomerTasks\Task\TaskSet;
use GrowthExperiments\NewcomerTasks\Task\TaskSetFilters;
use GrowthExperiments\NewcomerTasks\TaskSuggester\QualityGateDecorator;
use GrowthExperiments\NewcomerTasks\TaskSuggester\TaskSuggester;
use GrowthExperiments\NewcomerTasks\TaskType\ImageRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\LinkRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\TaskType;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use StatusValue;
use Wikimedia\Stats\StatsFactory;
use Wikimedia\Stats\UnitTestingHelper;

/**
 * @covers \GrowthExperiments\NewcomerTasks\TaskSuggester\QualityGateDecorator
 */
class QualityGateDecoratorTest extends MediaWikiUnitTestCase {

	/** @var array{filters: TaskSetFilters, options: array}[] The calls to the inner suggester */
	private array $innerCalls = [];

	private UnitTestingHelper $statsHelper;

	private function getDecorator(
		int $imageCount,
		int $linkCount,
		TaskSet|StatusValue|null $innerResult = null,
		bool $skipImageLimit = false
	): QualityGateDecorator {
		$this->innerCalls = [];
		$this->statsHelper = StatsFactory::newUnitTestingHelper();
		$inner = $this->createMock( TaskSuggester::class );
		$inner->method( 'suggest' )->willReturnCallback(
			function ( $user, TaskSetFilters $filters, $limit, $offset, array $options ) use ( $innerResult ) {
				$this->innerCalls[] = [ 'filters' => $filters, 'options' => $options ];
				return $innerResult ?? new TaskSet( [], 10, 0, $filters );
			}
		);

		$configurationLoader = new StaticConfigurationLoader( [
			new TaskType( 'copyedit', TaskType::DIFFICULTY_EASY ),
			new ImageRecommendationTaskType( 'image-recommendation', TaskType::DIFFICULTY_MEDIUM,
				[ ImageRecommendationTaskType::FIELD_MAX_TASKS_PER_DAY => 2 ] ),
			new LinkRecommendationTaskType( 'link-recommendation', TaskType::DIFFICULTY_EASY,
				[ LinkRecommendationTaskType::FIELD_MAX_TASKS_PER_DAY => 2 ] ),
		] );

		$imageLogFactory = $this->createMock( ImageRecommendationSubmissionLogFactory::class );
		$imageLogFactory->method( 'newImageRecommendationSubmissionLog' )
			->willReturn( $this->getLog( $imageCount ) );
		$linkLogFactory = $this->createMock( LinkRecommendationSubmissionLogFactory::class );
		$linkLogFactory->method( 'newLinkRecommendationSubmissionLog' )
			->willReturn( $this->getLog( $linkCount ) );

		$campaignConfig = $this->createMock( CampaignConfig::class );
		$campaignConfig->method( 'shouldSkipImageRecommendationDailyTaskLimitForUser' )
			->willReturn( $skipImageLimit );

		$userOptionsLookup = $this->createMock( NewcomerTasksUserOptionsLookup::class );
		$userOptionsLookup->method( 'filterTaskTypes' )->willReturnArgument( 0 );

		return new QualityGateDecorator(
			$inner,
			$configurationLoader,
			$imageLogFactory,
			$this->createNoOpMock( SectionImageRecommendationSubmissionLogFactory::class ),
			$linkLogFactory,
			$campaignConfig,
			$userOptionsLookup,
			$this->statsHelper->getStatsFactory(),
			'testwiki'
		);
	}

	private function getLog( int $count ): NewcomerTasksLog {
		$log = $this->createMock( NewcomerTasksLog::class );
		$log->method( 'count' )->willReturn( $count );
		return $log;
	}

	public function testSuggestWithoutOption() {
		$decorator = $this->getDecorator( 2, 1 );
		$filters = new TaskSetFilters( [ 'copyedit', 'image-recommendation' ] );

		$tasks = $decorator->suggest( new UserIdentityValue( 1, 'Foo' ), $filters, null, null,
			[ 'useCache' => true ] );

		$this->assertCount( 1, $this->innerCalls );
		$this->assertSame( $filters, $this->innerCalls[0]['filters'] );
		$this->assertSame( [ 'useCache' => true ], $this->innerCalls[0]['options'] );
		$this->assertSame( [
			'image-recommendation' => [ 'dailyLimit' => true, 'dailyCount' => 2 ],
			'link-recommendation' => [ 'dailyLimit' => false, 'dailyCount' => 1 ],
		], $tasks->getQualityGateConfig() );
		$this->assertSame( [], $this->statsHelper->consumeAllFormatted() );
	}

	public function testSuggestExcludesExceededTaskTypes() {
		$decorator = $this->getDecorator( 2, 1 );
		$filters = new TaskSetFilters(
			[ 'copyedit', 'image-recommendation', 'link-recommendation' ],
			[],
			null,
			[ 'Cat' ]
		);

		$tasks = $decorator->suggest( new UserIdentityValue( 1, 'Foo' ), $filters, 15, null, [
			'excludeExceededQuotaTaskTypes' => true,
			'resetCache' => true,
		] );

		$this->assertCount( 1, $this->innerCalls );
		$innerFilters = $this->innerCalls[0]['filters'];
		$this->assertSame( [ 'copyedit', 'link-recommendation' ], $innerFilters->getTaskTypeFilters() );
		$this->assertSame( [ 'Cat' ], $innerFilters->getInterestFilters() );
		$this->assertFalse( $this->innerCalls[0]['options']['useCache'] );
		$this->assertFalse( $this->innerCalls[0]['options']['resetCache'] );
		// The caller's filters do not change.
		$this->assertSame(
			[ 'copyedit', 'image-recommendation', 'link-recommendation' ],
			$filters->getTaskTypeFilters()
		);
		$this->assertTrue( $tasks->getQualityGateConfig()['image-recommendation']['dailyLimit'] );
		$this->assertSame(
			[ 'mediawiki.GrowthExperiments.quality_gate_daily_limit_reached_total:1|c|' .
				'#wiki:testwiki,task_types:some' ],
			$this->statsHelper->consumeAllFormatted()
		);
	}

	public function testSuggestKeepsCacheWhenNoSelectedTaskTypeIsExceeded() {
		$decorator = $this->getDecorator( 2, 1 );
		$filters = new TaskSetFilters( [ 'copyedit', 'link-recommendation' ] );
		$options = [ 'excludeExceededQuotaTaskTypes' => true ];

		$decorator->suggest( new UserIdentityValue( 1, 'Foo' ), $filters, null, null, $options );

		$this->assertSame( $filters, $this->innerCalls[0]['filters'] );
		$this->assertSame( $options, $this->innerCalls[0]['options'] );
		$this->assertSame( [], $this->statsHelper->consumeAllFormatted() );
	}

	public function testSuggestWhenAllSelectedTaskTypesAreExceeded() {
		$decorator = $this->getDecorator( 2, 2 );
		$filters = new TaskSetFilters( [ 'image-recommendation', 'link-recommendation' ] );

		$tasks = $decorator->suggest( new UserIdentityValue( 1, 'Foo' ), $filters, null, null,
			[ 'excludeExceededQuotaTaskTypes' => true ] );

		$this->assertSame( [], $this->innerCalls );
		$this->assertInstanceOf( TaskSet::class, $tasks );
		$this->assertCount( 0, $tasks );
		$this->assertSame( 0, $tasks->getTotalCount() );
		$this->assertTrue( $tasks->getQualityGateConfig()['image-recommendation']['dailyLimit'] );
		$this->assertTrue( $tasks->getQualityGateConfig()['link-recommendation']['dailyLimit'] );
		$this->assertSame(
			[ 'mediawiki.GrowthExperiments.quality_gate_daily_limit_reached_total:1|c|' .
				'#wiki:testwiki,task_types:all' ],
			$this->statsHelper->consumeAllFormatted()
		);
	}

	public function testSuggestExpandsEmptyTaskTypeFilters() {
		$decorator = $this->getDecorator( 2, 1 );

		$decorator->suggest( new UserIdentityValue( 1, 'Foo' ), new TaskSetFilters(), null, null,
			[ 'excludeExceededQuotaTaskTypes' => true ] );

		$this->assertSame(
			[ 'copyedit', 'link-recommendation' ],
			$this->innerCalls[0]['filters']->getTaskTypeFilters()
		);
	}

	public function testSuggestKeepsImageTasksWhenCampaignSkipsTheLimit() {
		$decorator = $this->getDecorator( 2, 1, null, true );
		$filters = new TaskSetFilters( [ 'copyedit', 'image-recommendation' ] );
		$options = [ 'excludeExceededQuotaTaskTypes' => true ];

		$tasks = $decorator->suggest( new UserIdentityValue( 1, 'Foo' ), $filters, null, null, $options );

		$this->assertSame( $filters, $this->innerCalls[0]['filters'] );
		$this->assertSame( $options, $this->innerCalls[0]['options'] );
		$this->assertFalse( $tasks->getQualityGateConfig()['image-recommendation']['dailyLimit'] );
	}

	public function testSuggestPassesErrorThrough() {
		$error = StatusValue::newFatal( 'foo' );
		$decorator = $this->getDecorator( 2, 1, $error );

		$result = $decorator->suggest( new UserIdentityValue( 1, 'Foo' ),
			new TaskSetFilters( [ 'copyedit', 'image-recommendation' ] ), null, null,
			[ 'excludeExceededQuotaTaskTypes' => true ] );

		$this->assertSame( $error, $result );
	}

}
