<?php

declare( strict_types=1 );

namespace GrowthExperiments\ResourceLoader;

use MediaWiki\ResourceLoader\CodexModule;

class CodexModuleWithConfirmEdit extends CodexModule {
	use ModuleWithConfirmEditTrait;
}
