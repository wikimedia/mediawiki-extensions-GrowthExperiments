<?php

namespace GrowthExperiments\NewcomerTasks\TaskSuggester;

use GrowthExperiments\NewcomerTasks\AddImage\ImageRecommendationSubmissionLogFactory;
use GrowthExperiments\NewcomerTasks\AddLink\LinkRecommendationSubmissionLogFactory;
use GrowthExperiments\NewcomerTasks\AddSectionImage\SectionImageRecommendationSubmissionLogFactory;
use GrowthExperiments\NewcomerTasks\CampaignConfig;
use GrowthExperiments\NewcomerTasks\ConfigurationLoader\ConfigurationLoader;
use GrowthExperiments\NewcomerTasks\NewcomerTasksUserOptionsLookup;
use GrowthExperiments\NewcomerTasks\Task\TaskSet;
use GrowthExperiments\NewcomerTasks\Task\TaskSetFilters;
use GrowthExperiments\NewcomerTasks\TaskType\ImageRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\ImageRecommendationTaskTypeHandler;
use GrowthExperiments\NewcomerTasks\TaskType\LinkRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\LinkRecommendationTaskTypeHandler;
use GrowthExperiments\NewcomerTasks\TaskType\SectionImageRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\SectionImageRecommendationTaskTypeHandler;
use MediaWiki\User\UserIdentity;
use Wikimedia\Stats\StatsFactory;

/**
 * A TaskSuggester decorator that injects data for task type "quality gates" into a TaskSet.
 *
 * With the excludeExceededQuotaTaskTypes option, it also removes the task types whose daily
 * limit the user reached from the filters before the search.
 */
class QualityGateDecorator implements TaskSuggester {
	private ?int $imageRecommendationCountForUser = null;
	private ?int $linkRecommendationCountForUser = null;
	private ?int $sectionImageRecommendationCountForUser = null;

	public function __construct(
		private readonly TaskSuggester $taskSuggester,
		private readonly ConfigurationLoader $configurationLoader,
		private readonly ImageRecommendationSubmissionLogFactory $imageRecommendationSubmissionLogFactory,
		private readonly SectionImageRecommendationSubmissionLogFactory $sectionImageRecommendationSubmissionLogFactory,
		private readonly LinkRecommendationSubmissionLogFactory $linkRecommendationSubmissionLogFactory,
		private readonly CampaignConfig $campaignConfig,
		private readonly NewcomerTasksUserOptionsLookup $newcomerTasksUserOptionsLookup,
		private readonly StatsFactory $statsFactory,
		private readonly string $wikiId
	) {
	}

	/**
	 * @inheritDoc
	 * @param array $options Same as in TaskSuggester::suggest(), and also:
	 *   - excludeExceededQuotaTaskTypes (bool, default false): do not suggest tasks of the
	 *     task types whose daily limit the user reached. The quality gate config of the
	 *     result still has these task types, so the caller can tell the user why.
	 *     TODO: Use this option for all requests when Special:Homepage is removed (T446575).
	 *     Then the cache can keep the result, and the search does not skip the cache.
	 */
	public function suggest(
		UserIdentity $user,
		TaskSetFilters $taskSetFilters,
		?int $limit = null,
		?int $offset = null,
		array $options = []
	) {
		$qualityGateConfig = $this->getQualityGateConfig( $user );

		if ( $options['excludeExceededQuotaTaskTypes'] ?? false ) {
			$exceededTaskTypes = array_keys( array_filter(
				$qualityGateConfig,
				static fn ( array $config ) => $config['dailyLimit'] === true
			) );
			// The search reads an empty list as all the task types that the user can get.
			// Expand it here, because an empty list after the removal must not mean all.
			// Use the same rule as SearchTaskSuggester::doSuggest(). Keep the two the same.
			$taskTypes = $taskSetFilters->getTaskTypeFilters() ?: $this->newcomerTasksUserOptionsLookup
				->filterTaskTypes( array_keys( $this->configurationLoader->getTaskTypes() ), $user );
			$allowedTaskTypes = array_values( array_diff( $taskTypes, $exceededTaskTypes ) );

			if ( !$allowedTaskTypes ) {
				$this->incrementDailyLimitReachedCounter( 'all' );
				$tasks = new TaskSet( [], 0, $offset ?? 0, $taskSetFilters );
				$this->setQualityGateConfig( $tasks, $qualityGateConfig );
				return $tasks;
			}
			if ( count( $allowedTaskTypes ) < count( $taskTypes ) ) {
				$taskSetFilters = new TaskSetFilters(
					$allowedTaskTypes,
					$taskSetFilters->getTopicFilters(),
					$taskSetFilters->getTopicFiltersMode(),
					$taskSetFilters->getInterestFilters()
				);
				// The cache holds one task set for each user. Other callers ask for all the
				// selected task types. Do not read or replace the cached task set with fewer
				// task types, because then each caller replaces it again.
				$options['useCache'] = false;
				$options['resetCache'] = false;
				$this->incrementDailyLimitReachedCounter( 'some' );
			}
		}

		$tasks = $this->taskSuggester->suggest( $user, $taskSetFilters, $limit, $offset, $options );
		if ( $tasks instanceof TaskSet ) {
			$this->setQualityGateConfig( $tasks, $qualityGateConfig );
		}
		return $tasks;
	}

	/**
	 * Get the quality gate data of the task types that have a daily limit.
	 *
	 * @param UserIdentity $user
	 * @return array<string,array{dailyLimit:?bool,dailyCount:int}> Keyed by task type ID
	 */
	private function getQualityGateConfig( UserIdentity $user ): array {
		// TODO: Split out QualityGates methods into separate classes per task type.
		$qualityGateConfig = [];
		$taskTypes = $this->configurationLoader->getTaskTypes();

		$imageRecommendationTaskType = $taskTypes[ImageRecommendationTaskTypeHandler::TASK_TYPE_ID] ?? null;
		if ( $imageRecommendationTaskType instanceof ImageRecommendationTaskType ) {
			$qualityGateConfig[ImageRecommendationTaskTypeHandler::TASK_TYPE_ID] = [
				'dailyLimit' => $this->isImageRecommendationDailyTaskLimitExceeded(
					$user,
					$imageRecommendationTaskType
				),
				'dailyCount' => $this->getImageRecommendationTasksDoneByUserForCurrentDay( $user ),
			];
		}

		$sectionImageRecommendationTaskType =
			$taskTypes[SectionImageRecommendationTaskTypeHandler::TASK_TYPE_ID] ?? null;
		if ( $sectionImageRecommendationTaskType instanceof SectionImageRecommendationTaskType ) {
			$qualityGateConfig[SectionImageRecommendationTaskTypeHandler::TASK_TYPE_ID] = [
				'dailyLimit' => $this->isSectionImageRecommendationDailyTaskLimitExceeded(
					$user,
					$sectionImageRecommendationTaskType
				),
				'dailyCount' => $this->getSectionImageRecommendationTasksDoneByUserForCurrentDay( $user ),
			];
		}

		$linkRecommendationTaskType = $taskTypes[LinkRecommendationTaskTypeHandler::TASK_TYPE_ID] ?? null;
		if ( $linkRecommendationTaskType instanceof LinkRecommendationTaskType ) {
			$qualityGateConfig[LinkRecommendationTaskTypeHandler::TASK_TYPE_ID] = [
				'dailyLimit' => $this->isLinkRecommendationDailyTaskLimitExceeded(
					$user,
					$linkRecommendationTaskType
				),
				'dailyCount' => $this->getLinkRecommendationTasksDoneByUserForCurrentDay( $user ),
			];
		}

		return $qualityGateConfig;
	}

	/**
	 * Count the requests that ask for task types whose daily limit the user reached.
	 * Only requests with the excludeExceededQuotaTaskTypes option are counted.
	 *
	 * @param string $taskTypes 'some' when some of the task types reached the limit.
	 *   Then the search runs without the cache. 'all' when all of the task types
	 *   reached the limit. Then the search does not run.
	 */
	private function incrementDailyLimitReachedCounter( string $taskTypes ): void {
		$this->statsFactory->withComponent( 'GrowthExperiments' )
			->getCounter( 'quality_gate_daily_limit_reached_total' )
			->setLabel( 'wiki', $this->wikiId )
			->setLabel( 'task_types', $taskTypes )
			->increment();
	}

	private function setQualityGateConfig( TaskSet $tasks, array $qualityGateConfig ): void {
		foreach ( $qualityGateConfig as $taskTypeId => $config ) {
			$tasks->setQualityGateConfigForTaskType( $taskTypeId, $config );
		}
	}

	/** @inheritDoc */
	public function filter( UserIdentity $user, TaskSet $taskSet ) {
		return $this->taskSuggester->filter( $user, $taskSet );
	}

	/**
	 * Check if daily limit of image recommendation is exceeded for a user.
	 *
	 * TODO: Move this into a image-recommendation specific class.
	 *
	 * @param UserIdentity $user
	 * @param ImageRecommendationTaskType $imageRecommendationTaskType
	 * @return bool|null
	 */
	private function isImageRecommendationDailyTaskLimitExceeded(
		UserIdentity $user,
		ImageRecommendationTaskType $imageRecommendationTaskType
	): ?bool {
		if ( $this->campaignConfig->shouldSkipImageRecommendationDailyTaskLimitForUser( $user ) ) {
			return false;
		}
		return $this->getImageRecommendationTasksDoneByUserForCurrentDay( $user )
			>= $imageRecommendationTaskType->getMaxTasksPerDay();
	}

	private function getImageRecommendationTasksDoneByUserForCurrentDay(
		UserIdentity $user
	): int {
		if ( $this->imageRecommendationCountForUser !== null ) {
			return $this->imageRecommendationCountForUser;
		}
		$imageRecommendationSubmissionLog =
			$this->imageRecommendationSubmissionLogFactory
				->newImageRecommendationSubmissionLog( $user );
		$this->imageRecommendationCountForUser = $imageRecommendationSubmissionLog->count();
		return $this->imageRecommendationCountForUser;
	}

	/**
	 * Check if daily limit of link recommendation is exceeded for a user.
	 *
	 * TODO: Move this into a link-recommendation specific class.
	 *
	 * @param UserIdentity $user
	 * @param LinkRecommendationTaskType $linkRecommendationTaskType
	 * @return bool|null
	 */
	private function isLinkRecommendationDailyTaskLimitExceeded(
		UserIdentity $user,
		LinkRecommendationTaskType $linkRecommendationTaskType
	): ?bool {
		return $this->getLinkRecommendationTasksDoneByUserForCurrentDay( $user )
			>= $linkRecommendationTaskType->getMaxTasksPerDay();
	}

	private function getLinkRecommendationTasksDoneByUserForCurrentDay(
		UserIdentity $user
	): int {
		if ( $this->linkRecommendationCountForUser !== null ) {
			return $this->linkRecommendationCountForUser;
		}
		$linkRecommendationSubmissionLog =
			$this->linkRecommendationSubmissionLogFactory
				->newLinkRecommendationSubmissionLog( $user );
		$this->linkRecommendationCountForUser = $linkRecommendationSubmissionLog->count();
		return $this->linkRecommendationCountForUser;
	}

	/**
	 * Check if daily limit of section image recommendation is exceeded for a user.
	 *
	 * TODO: Move this into a section-image-recommendation specific class.
	 *
	 * @param UserIdentity $user
	 * @param SectionImageRecommendationTaskType $sectionImageRecommendationTaskType
	 * @return bool|null
	 */
	private function isSectionImageRecommendationDailyTaskLimitExceeded(
		UserIdentity $user,
		SectionImageRecommendationTaskType $sectionImageRecommendationTaskType
	): ?bool {
		return $this->getSectionImageRecommendationTasksDoneByUserForCurrentDay( $user )
			>= $sectionImageRecommendationTaskType->getMaxTasksPerDay();
	}

	private function getSectionImageRecommendationTasksDoneByUserForCurrentDay(
		UserIdentity $user
	): int {
		if ( $this->sectionImageRecommendationCountForUser !== null ) {
			return $this->sectionImageRecommendationCountForUser;
		}
		$sectionImageRecommendationSubmissionLog =
			$this->sectionImageRecommendationSubmissionLogFactory
				->newSectionImageRecommendationSubmissionLog( $user );
		$this->sectionImageRecommendationCountForUser = $sectionImageRecommendationSubmissionLog->count();
		return $this->sectionImageRecommendationCountForUser;
	}

}
