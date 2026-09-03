<?php

declare( strict_types = 1 );

namespace GrowthExperiments\NewcomerTasks\MediaWikiEventIngress;

use GrowthExperiments\NewcomerTasks\ConfigurationLoader\ConfigurationLoader;
use GrowthExperiments\NewcomerTasks\NewcomerTasksUserOptionsLookup;
use GrowthExperiments\NewcomerTasks\TaskType\LinkRecommendationTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\LinkRecommendationTaskTypeHandler;
use GrowthExperiments\UserImpact\ExpensiveUserImpact;
use GrowthExperiments\UserImpact\UserImpactLookup;
use MediaWiki\Config\Config;
use MediaWiki\DomainEvent\DomainEventIngress;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\Notification\Types\AgentNotification;
use MediaWiki\Page\Event\PageLatestRevisionChangedEvent;
use MediaWiki\Page\Event\PageLatestRevisionChangedListener;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserIdentity;

/**
 * Handle newcomer milestone achievements
 *
 * Triggers notifications when newcomers reach editing thresholds for add-a-link tasks.
 * Criteria for notifications:
 * - User has exactly X edits.
 * - User completed at least 1 add-a-link task.
 * - User still has add-a-link task type selected.
 */
class NewcomerMilestoneIngress extends DomainEventIngress implements
	PageLatestRevisionChangedListener
{
	private UserEditTracker $userEditTracker;
	private NewcomerTasksUserOptionsLookup $userOptionsLookup;
	private UserImpactLookup $userImpactLookup;
	private Config $config;
	private ConfigurationLoader $configurationLoader;
	private NotificationService $notificationService;

	/**
	 * @param UserEditTracker $userEditTracker For edit count retrieval
	 * @param ConfigurationLoader $configurationLoader
	 * @param NewcomerTasksUserOptionsLookup $userOptionsLookup For task selection checking
	 * @param UserImpactLookup $userImpactLookup For computed impact data
	 * @param Config $config MediaWiki configuration
	 * @param NotificationService $notificationService
	 */
	public function __construct(
		UserEditTracker $userEditTracker,
		ConfigurationLoader $configurationLoader,
		NewcomerTasksUserOptionsLookup $userOptionsLookup,
		UserImpactLookup $userImpactLookup,
		Config $config,
		NotificationService $notificationService
	) {
		$this->userEditTracker = $userEditTracker;
		$this->configurationLoader = $configurationLoader;
		$this->userOptionsLookup = $userOptionsLookup;
		$this->userImpactLookup = $userImpactLookup;
		$this->config = $config;
		$this->notificationService = $notificationService;
	}

	public function handlePageLatestRevisionChangedEvent(
		PageLatestRevisionChangedEvent $event
	): void {
		// PageViewInfo is needed for adding the view count to the notification.
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'PageViewInfo' ) ) {
			return;
		}
		$user = $event->getPerformer();

		if (
			!$user->isRegistered() ||
			!$this->config->get( 'GENewcomerTasksLinkRecommendationsEnabled' ) ||
			$event->isRevert()
		) {
			return;
		}
		$editCount = $this->userEditTracker->getUserEditCount( $user );
		$milestoneThreshold = $this->getMilestoneThreshold();
		if ( $this->userMeetsCriteriaForNotification( $user, $editCount, $milestoneThreshold ) ) {
			$userImpact = $this->userImpactLookup->getExpensiveUserImpact( $user );
			if ( $userImpact === null ) {
				return;
			}
			$editCountByTaskType = $userImpact->getEditCountByTaskType();
			$addLinkEditCount = $editCountByTaskType[LinkRecommendationTaskTypeHandler::TASK_TYPE_ID] ?? 0;
			if ( $addLinkEditCount > 0 ) {
				if ( $milestoneThreshold !== null ) {
					$this->createMilestoneNotification( $user, $milestoneThreshold, $userImpact );
				}
			}
		}
	}

	/**
	 * Check milestone requirements.
	 */
	private function userMeetsCriteriaForNotification(
		UserIdentity $user,
		?int $editCount,
		?int $milestoneThreshold
	): bool {
		if ( $editCount === null ) {
			return false;
		}
		// REVIEW ensure how user_editcount is updated, $editCount + 1 only will work if
		// this event is handled AFTER the UserEditCountUpdate is processes
		if ( $milestoneThreshold === null || $editCount + 1 !== $milestoneThreshold ) {
			return false;
		}
		$hasAddLinkSelected = $this->hasAddLinkTaskSelected( $user );
		if ( !$hasAddLinkSelected ) {
			return false;
		}
		return true;
	}

	/**
	 * Get milestone threshold.
	 *
	 * @return int|null The milestone threshold or null if not configured
	 */
	private function getMilestoneThreshold(): ?int {
		$taskTypes = $this->configurationLoader->getTaskTypes();
		$taskTypeId = LinkRecommendationTaskTypeHandler::TASK_TYPE_ID;

		if ( !isset( $taskTypes[$taskTypeId] ) ) {
			return null;
		}

		$taskType = $taskTypes[$taskTypeId];
		if ( !( $taskType instanceof LinkRecommendationTaskType ) ) {
			return null;
		}
		return $taskType->getMaximumEditsTaskIsAvailable();
	}

	/**
	 * Check if user still has add-a-link selected.
	 */
	private function hasAddLinkTaskSelected( UserIdentity $user ): bool {
		$selectedTaskTypes = $this->userOptionsLookup->getTaskTypeFilter( $user );
		return in_array( LinkRecommendationTaskTypeHandler::TASK_TYPE_ID, $selectedTaskTypes, true );
	}

	/**
	 * Create milestone notification using Echo extension.
	 *
	 * @param UserIdentity $user The user to notify
	 * @param int $threshold The configured threshold to show as part of the message
	 * @param ExpensiveUserImpact $userImpact User impact data for stats
	 * @return void
	 */
	private function createMilestoneNotification(
		UserIdentity $user, int $threshold, ExpensiveUserImpact $userImpact
	): void {
		$this->notificationService->notify(
			new AgentNotification( 'newcomer-milestone-reached', $user, [
				'threshold' => $threshold,
				'views-count' => array_sum( $userImpact->getDailyTotalViews() ),
			] ),
			new RecipientSet( $user )
		);
	}
}
