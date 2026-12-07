<?php

declare( strict_types=1 );

namespace GrowthExperiments\ResourceLoader;

use MediaWiki\ResourceLoader\FileModule;

/**
 * To denote a module that has access to CaptchaWidget if ConfirmEdit is enabled.
 *
 * The module needs to check whether the module is present via mw.loader.getState().
 */
class FileModuleWithConfirmEdit extends FileModule {
	use ModuleWithConfirmEditTrait;
}
