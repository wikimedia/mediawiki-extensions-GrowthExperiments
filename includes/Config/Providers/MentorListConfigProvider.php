<?php

namespace GrowthExperiments\Config\Providers;

use GrowthExperiments\MentorDashboard\MentorTools\MentorStatusManager;
use GrowthExperiments\Mentorship\Provider\MentorProvider;
use MediaWiki\Extension\CommunityConfiguration\Provider\DataProvider;
use MediaWiki\Extension\CommunityConfiguration\Provider\ProviderServicesContainer;
use MediaWiki\Extension\CommunityConfiguration\Store\IConfigurationStore;
use MediaWiki\Extension\CommunityConfiguration\Validation\IValidator;
use MediaWiki\Json\FormatJson;
use MediaWiki\Permissions\Authority;
use StatusValue;

class MentorListConfigProvider extends DataProvider {

	public function __construct(
		ProviderServicesContainer $providerServicesContainer,
		string $providerId,
		array $options,
		IConfigurationStore $store,
		IValidator $validator,
		private MentorProvider $mentorProvider,
		private MentorStatusManager $mentorStatusManager
	) {
		parent::__construct( $providerServicesContainer, $providerId, $options, $store, $validator );
	}

	protected function finalizeLoadedStatus( StatusValue $status ): StatusValue {
		if ( $status->isOK() ) {
			$status->setResult(
				true,
				// needed to receive an associative array
				// REVIEW: Do we want to keep this? See T369608.
				FormatJson::decode( FormatJson::encode( $status->getValue() ), true )
			);
		}
		return $status;
	}

	/** @inheritDoc */
	public function storeValidConfiguration(
		$newConfig,
		Authority $authority,
		string $summary = '',
		?string $version = null
	): StatusValue {
		// needed, as CommunityConfiguration expects an object
		// REVIEW: Do we want to keep this? See T369608.
		$newConfig = FormatJson::decode( FormatJson::encode( $newConfig ), false );
		return parent::storeValidConfiguration( $newConfig, $authority, $summary, $version );
	}

	/** @inheritDoc */
	public function alwaysStoreValidConfiguration(
		$newConfig,
		Authority $authority,
		string $summary = '',
		?string $version = null,
	): StatusValue {
		// needed, as CommunityConfiguration expects an object
		// REVIEW: Do we want to keep this? See T369608.
		$newConfig = FormatJson::decode( FormatJson::encode( $newConfig ), false );
		return parent::alwaysStoreValidConfiguration( $newConfig, $authority, $summary, $version );
	}

	/** @inheritDoc */
	public function invalidateCache(): void {
		parent::invalidateCache();

		$this->mentorProvider->invalidateMentorsCache();
		$this->mentorStatusManager->invalidateAwayReasonCache();
	}
}
