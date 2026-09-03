<?php

namespace GrowthExperiments\Mentorship;

use GrowthExperiments\HelpPanel;
use GrowthExperiments\Mentorship\Store\MentorStore;
use MediaWiki\Notification\NotificationService;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use Psr\Log\LoggerInterface;
use Wikimedia\Rdbms\IConnectionProvider;

class ChangeMentorFactory {

	private LoggerInterface $logger;
	private IMentorManager $mentorManager;
	private MentorStore $mentorStore;
	private UserFactory $userFactory;
	private IConnectionProvider $connectionProvider;
	private HelpPanel $helpPanel;
	private NotificationService $notificationService;

	public function __construct(
		LoggerInterface $logger,
		IMentorManager $mentorManager,
		MentorStore $mentorStore,
		HelpPanel $helpPanel,
		UserFactory $userFactory,
		IConnectionProvider $connectionProvider,
		NotificationService $notificationService
	) {
		$this->logger = $logger;
		$this->mentorManager = $mentorManager;
		$this->mentorStore = $mentorStore;
		$this->helpPanel = $helpPanel;
		$this->userFactory = $userFactory;
		$this->connectionProvider = $connectionProvider;
		$this->notificationService = $notificationService;
	}

	public function newChangeMentor(
		UserIdentity $mentee,
		UserIdentity $performer
	): ChangeMentor {
		return new ChangeMentor(
			$mentee,
			$performer,
			$this->logger,
			$this->mentorManager->getMentorForUserIfExists( $mentee ),
			$this->mentorManager,
			$this->mentorStore,
			$this->helpPanel,
			$this->userFactory,
			$this->connectionProvider,
			$this->notificationService
		);
	}
}
