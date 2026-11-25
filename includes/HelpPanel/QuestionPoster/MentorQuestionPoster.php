<?php

namespace GrowthExperiments\HelpPanel\QuestionPoster;

use GrowthExperiments\HomepageModules\Mentorship;
use GrowthExperiments\MentorDashboard\MentorTools\MentorStatusManager;
use GrowthExperiments\Mentorship\IMentorManager;
use GrowthExperiments\Mentorship\UserNotMentoredException;
use MediaWiki\Context\IContextSource;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Page\RedirectLookup;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserFactory;
use Wikimedia\Assert\Assert;
use Wikimedia\Stats\StatsFactory;

/**
 * QuestionPoster base class for asking a question from the assigned mentor.
 */
abstract class MentorQuestionPoster extends QuestionPoster {

	public function __construct(
		WikiPageFactory $wikiPageFactory,
		TitleFactory $titleFactory,
		RedirectLookup $redirectLookup,
		protected IMentorManager $mentorManager,
		protected MentorStatusManager $mentorStatusManager,
		PermissionManager $permissionManager,
		StatsFactory $statsFactory,
		protected UserFactory $userFactory,
		bool $assignSkipCaptchaToEveryone,
		bool $flowInstalled,
		IContextSource $context,
		MessageLocalizer $messageLocalizer,
		string $body,
		string $relevantTitleRaw = ''
	) {
		parent::__construct(
			$wikiPageFactory,
			$titleFactory,
			$redirectLookup,
			$permissionManager,
			$statsFactory,
			$assignSkipCaptchaToEveryone,
			$flowInstalled,
			$context,
			$messageLocalizer,
			$body,
			$relevantTitleRaw
		);
		$this->verifyCanPostQuestions();
	}

	/**
	 * Throw an exception if the question poster cannot post questions.
	 * @return void
	 * @throws UserNotMentoredException
	 */
	protected function verifyCanPostQuestions(): void {
		if ( !$this->userHasAMentor( $this->getContext() ) ) {
			throw new UserNotMentoredException( $this->getContext()->getUser()->getName() );
		}
	}

	protected function userHasAMentor( IContextSource $context ): bool {
		return (bool)$this->mentorManager->getEffectiveMentorForUserSafe( $context->getUser() );
	}

	/**
	 * @inheritDoc
	 */
	protected function getSectionHeaderTemplate() {
		if ( !$this->getWikitextLinkTarget() ) {
			return $this->messageLocalizer
				->msg( 'growthexperiments-homepage-mentorship-question-subject' )
				->plaintextParams( $this->getContext()->getUser()->getName() )
				->inContentLanguage()->plain();
		}
		$contentModel = $this->getLinkTargetContentModel();
		// T437928 - we want to display the description for Wikibase content models (e.g. item, property)
		// and the most straightforward way to do that is to have the wikitext for this message include a
		// Lua template to expand the description in the user language (e.g. {{Q|Q12}}). But we do not know
		// if such a template exists on the target wiki.
		// Let the community managing the target wiki take responsibility for the existence of a message
		// for the target content type (i.e. '...-subject-with-title-wikibase-item'), and ensuring that the
		// template mentioned in the translation also exists on the wiki.
		$titleMsg = 'growthexperiments-homepage-mentorship-question-subject-with-title-' . $contentModel;
		if ( !$this->messageLocalizer->msg( $titleMsg )->exists() ) {
			$titleMsg = 'growthexperiments-homepage-mentorship-question-subject-with-title';
		}
		/**
		 * Expected messages here are:
		 *  - growthexperiments-homepage-mentorship-question-subject-with-title
		 *  - growthexperiments-homepage-mentorship-question-subject-with-title-wikibase-item
		 *  - growthexperiments-homepage-mentorship-question-subject-with-title-wikibase-property
		 */
		return $this->messageLocalizer
				->msg( $titleMsg )
				->plaintextParams( $this->getContext()->getUser()->getName() )
				->params( $this->getWikitextLinkTarget() )
				->inContentLanguage()->plain();
	}

	/**
	 * @inheritDoc
	 */
	protected function getDirectTargetTitle() {
		$mentor = $this->mentorManager->getEffectiveMentorForUserSafe( $this->getContext()->getUser() );
		// TODO: This is actually not guaranteed by anything; invalid API calls will violate this
		// condition. See T386567.
		Assert::invariant( $mentor !== null, 'MentorQuestionPoster called without a mentor present' );
		return $this->userFactory->newFromUserIdentity( $mentor->getUserIdentity() )->getTalkPage();
	}

	/**
	 * @inheritDoc
	 */
	protected function getQuestionStoragePref() {
		return Mentorship::QUESTION_PREF;
	}

	/**
	 * @inheritDoc
	 */
	protected function prependContent( string $body ): string {
		$primaryMentor = $this->mentorManager->getMentorForUserSafe( $this->getContext()->getUser() );
		$mentorStatus = $this->mentorStatusManager->getMentorStatus( $primaryMentor->getUserIdentity() );
		if ( $mentorStatus === MentorStatusManager::STATUS_AWAY ) {
			$mentorUsername = $primaryMentor->getUserIdentity()->getName();
			$menteeUsername = $this->getContext()->getUser()->getName();
			return $this->addAwayDisclaimer( $body, $mentorUsername, $menteeUsername );
		}
		return $body;
	}

	/**
	 * Add a disclaimer informing the question is posted to a different mentor
	 * because the primary one is currently away.
	 */
	private function addAwayDisclaimer( string $body, string $mentorUsername, string $menteeUsername ): string {
		$disclaimer = $this->getAwayDisclaimerText( $mentorUsername, $menteeUsername );
		return ":''" . $disclaimer . "''\n" . $body;
	}

	private function wrapSystemMessage( string $message ): string {
		return $this->messageLocalizer
			->msg( 'growthexperiments-homepage-mentorship-system-message' )
			->plaintextParams( $message )
			->inContentLanguage()->plain();
	}

	private function getAwayDisclaimerText( string $mentorUsername, string $menteeUsername ): string {
		$disclaimer = $this->messageLocalizer
			->msg( 'growthexperiments-homepage-mentorship-question-disclaimer-mentor-away' )
			->plaintextParams( $menteeUsername, $mentorUsername )
			->inContentLanguage()->plain();
		return $this->wrapSystemMessage( $disclaimer );
	}
}
