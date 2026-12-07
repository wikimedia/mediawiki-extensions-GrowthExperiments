<?php

declare( strict_types=1 );

namespace GrowthExperiments\ResourceLoader;

use MediaWiki\Config\Config;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\ResourceLoader\Context;
use MediaWiki\ResourceLoader\Module;

trait ModuleWithConfirmEditTrait {

	/**
	 * @see Module::getConfig()
	 * @return Config
	 */
	abstract private function getConfig();

	/** @see Module::getDependencies() */
	public function getDependencies( ?Context $context = null ): array {
		if (
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ) &&
			$this->getConfig()->get( 'GEQuestionPosterSupportsCaptcha' )
		) {
			$extraDependencies = [ 'ext.confirmEdit.CaptchaWidget' ];
		} else {
			$extraDependencies = [];
		}
		// @phan-suppress-next-line PhanTraitParentReference
		return array_merge( $extraDependencies, parent::getDependencies( $context ) );
	}
}
