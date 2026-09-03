<?php

namespace GrowthExperiments\LevelingUp;

use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\Notification\Types\WikiNotification;
use MediaWiki\SpecialPage\SpecialPageFactory;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentityLookup;
use Wikimedia\Stats\StatsFactory;

/**
 * Job class for sending a "get started" notification to new users.
 *
 * Business rules for when to send the notification are contained in
 * HomepageHooks::LocalUserCreated and LevelingUpManager.
 */
class NotificationGetStartedJob extends AbstractDelayedNotificationJob {

	public const JOB_NAME = 'notificationGetStartedJob';

	/**
	 * @inheritDoc
	 * Parameters:
	 * - userId: The relevant user ID.
	 */
	public function __construct(
		Title $title,
		$params,
		StatsFactory $statsFactory,
		private UserIdentityLookup $userIdentityLookup,
		private SpecialPageFactory $specialPageFactory,
		private LevelingUpManager $levelingUpManager,
		private NotificationService $notificationService
	) {
		parent::__construct(
			self::JOB_NAME, $params,
			$statsFactory
		);

		$this->params = $params;
	}

	/** @inheritDoc */
	public function run() {
		$userIdentity = $this->userIdentityLookup->getUserIdentityByUserId( $this->params['userId'] );
		if ( $userIdentity && $this->levelingUpManager->shouldSendGetStartedNotification( $userIdentity ) ) {
			$this->notificationService->notify(
				new WikiNotification(
					// Prior versions of the job did not have the param 'eventType', add some fallback (T405514)
					$this->params['eventType'] ?? 'get-started',
					$this->specialPageFactory->getTitleForAlias( 'Homepage' ),
					$userIdentity
				),
				new RecipientSet( $userIdentity )
			);
			$this->measureNotificationDelay();
		}
		return true;
	}
}
