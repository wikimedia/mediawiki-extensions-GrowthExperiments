<?php

namespace GrowthExperiments\NewcomerTasks;

use Wikimedia\ObjectCache\WANObjectCache;

/**
 * A CachedSuggestionsInfo decorator which uses WANObjectCache to get/set information about tasks
 */
class CachedSuggestionsInfo implements NewcomerTasksInfo {

	/**
	 * @var SuggestionsInfo
	 */
	private $suggestionsInfo;

	/**
	 * @var WANObjectCache
	 */
	private $cache;

	public function __construct(
		SuggestionsInfo $suggestionsInfo,
		WANObjectCache $cache
	) {
		$this->suggestionsInfo = $suggestionsInfo;
		$this->cache = $cache;
	}

	/** @inheritDoc */
	public function getInfo( array $options = [] ) {
		$callback = function ( $oldValue, &$ttl ) {
			$data = $this->suggestionsInfo->getInfo();
			if ( !$data || isset( $data['error'] ) ) {
				$ttl = $this->cache::TTL_UNCACHEABLE;
			}
			return $data;
		};

		$builder = $this->cache->buildGetWithSetCallback()
			->key( 'growthexperiments-SuggestionsInfo' )
			->keepForAnHour()
			->callback( $callback );
		if ( $options[ 'resetCache' ] ?? false ) {
			// Force the value to be regenerated if the cached value should not be used
			$builder->lastModifiedCallback( static fn () => INF );
		}
		return $builder->fetch();
	}

}
