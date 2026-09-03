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
class NotificationReEngageJob extends AbstractDelayedNotificationJob {

	private UserIdentityLookup $userIdentityLookup;
	private SpecialPageFactory $specialPageFactory;
	private LevelingUpManager $levelingUpManager;
	private NotificationService $notificationService;

	public const JOB_NAME = 'notificationReEngageJob';

	/**
	 * @inheritDoc
	 * Parameters:
	 * - userId: The relevant user ID.
	 */
	public function __construct(
		Title $title,
		$params,
		StatsFactory $statsFactory,
		UserIdentityLookup $userIdentityLookup,
		SpecialPageFactory $specialPageFactory,
		LevelingUpManager $levelingUpManager,
		NotificationService $notificationService
	) {
		parent::__construct(
			self::JOB_NAME, $params,
			$statsFactory
		);

		$this->userIdentityLookup = $userIdentityLookup;
		$this->specialPageFactory = $specialPageFactory;
		$this->levelingUpManager = $levelingUpManager;
		$this->notificationService = $notificationService;
		$this->params = $params;
	}

	/** @inheritDoc */
	public function run() {
		$userIdentity = $this->userIdentityLookup->getUserIdentityByUserId( $this->params['userId'] );
		if ( $userIdentity && $this->levelingUpManager->shouldSendReEngageNotification( $userIdentity ) ) {
			$this->notificationService->notify(
				new WikiNotification(
					're-engage',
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
