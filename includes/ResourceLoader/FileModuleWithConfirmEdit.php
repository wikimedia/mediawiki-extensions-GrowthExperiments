<?php

declare( strict_types=1 );

namespace GrowthExperiments\ResourceLoader;

use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\ResourceLoader\Context;
use MediaWiki\ResourceLoader\FileModule;

/**
 * To denote a module that has access to CaptchaWidget if ConfirmEdit is enabled.
 *
 * The module needs to check whether the module is present via mw.loader.getState().
 */
class FileModuleWithConfirmEdit extends FileModule {

	/** @inheritDoc */
	public function getDependencies( ?Context $context = null ) {
		if (
			ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ) &&
			$this->getConfig()->get( 'GEQuestionPosterSupportsCaptcha' )
		) {
			$extraDependencies = [ 'ext.confirmEdit.CaptchaWidget' ];
		} else {
			$extraDependencies = [];
		}
		return array_merge( $extraDependencies, parent::getDependencies( $context ) );
	}
}
