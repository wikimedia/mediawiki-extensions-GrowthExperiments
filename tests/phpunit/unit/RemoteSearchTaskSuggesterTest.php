<?php

namespace GrowthExperiments\Tests\Unit;

use GrowthExperiments\NewcomerTasks\ConfigurationLoader\ConfigurationValidator;
use GrowthExperiments\NewcomerTasks\NewcomerTasksUserOptionsLookup;
use GrowthExperiments\NewcomerTasks\Task\Task;
use GrowthExperiments\NewcomerTasks\Task\TaskSet;
use GrowthExperiments\NewcomerTasks\Task\TaskSetFilters;
use GrowthExperiments\NewcomerTasks\TaskSuggester\RemoteSearchTaskSuggester;
use GrowthExperiments\NewcomerTasks\TaskSuggester\SearchStrategy\SearchStrategy;
use GrowthExperiments\NewcomerTasks\TaskSuggester\SearchTaskSuggester;
use GrowthExperiments\NewcomerTasks\TaskType\TaskType;
use GrowthExperiments\NewcomerTasks\TaskType\TaskTypeHandlerRegistry;
use GrowthExperiments\NewcomerTasks\TaskType\TemplateBasedTaskType;
use GrowthExperiments\NewcomerTasks\TaskType\TemplateBasedTaskTypeHandler;
use GrowthExperiments\NewcomerTasks\TemplateBasedTaskSubmissionHandler;
use GrowthExperiments\NewcomerTasks\Topic\InterestBasedTopic;
use GrowthExperiments\NewcomerTasks\Topic\OresBasedTopic;
use GrowthExperiments\NewcomerTasks\Topic\Topic;
use GrowthExperiments\Util;
use MediaWiki\Api\ApiRawMessage;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWiki\Page\LinkBatch;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Status\Status;
use MediaWiki\Status\StatusFormatter;
use MediaWiki\Title\MalformedTitleException;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\Title\TitleParser;
use MediaWiki\Title\TitleValue;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use StatusValue;
use TestLogger;

/**
 * @covers \GrowthExperiments\NewcomerTasks\TaskSuggester\RemoteSearchTaskSuggester
 * @covers \GrowthExperiments\NewcomerTasks\TaskSuggester\SearchTaskSuggester
 * @covers \GrowthExperiments\NewcomerTasks\TaskSuggester\SearchStrategy\SearchQuery
 * @covers \GrowthExperiments\NewcomerTasks\TaskSuggester\SearchStrategy\SearchStrategy
 * @covers \GrowthExperiments\Util::getApiUrl
 * @covers \GrowthExperiments\Util::getIteratorFromTraversable
 * @covers \GrowthExperiments\NewcomerTasks\TaskType\TaskTypeHandler::createTaskFromSearchResult
 */
class RemoteSearchTaskSuggesterTest extends MediaWikiUnitTestCase {

	/**
	 * See also GENewcomerTasksInterestBasedTaskPoolSize
	 */
	private const int DEFAULT_INTEREST_TASK_POOL_SIZE = 50;

	/**
	 * @dataProvider provideSuggest
	 * @param array[] $taskTypes All configured task types on the server. See getTaskTypes().
	 * @param array[] $topics All configured topics on the server. See getTopics().
	 * @param array $requests [ [ 'params' => [...], 'response' => ... ], ... ] where params is
	 *   a list of asserted query parameters (null means asserted to be not present), response is
	 *   JSON data (in PHP form) or a StatusValue with errors
	 * @param TaskSetFilters $taskSetFilters
	 * @param int|null $limit
	 * @param TaskSet|StatusValue $expectedTaskSet
	 */
	public function testSuggest(
		$taskTypes, $topics, $requests, $taskSetFilters, $limit, $expectedTaskSet
	) {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( $taskTypes );
		$topics = self::getTopics( $topics );

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$searchStrategy = $this->getMockSearchStrategy( $taskTypeHandlerRegistry );
		$newcomerTasksUserOptionsLookup = $this->getNewcomerTasksUserOptionsLookup();
		$linkBatchFactory = $this->getMockLinkBatchFactory();
		$statusFormatter = $this->createMock( StatusFormatter::class );
		$requestFactory = $this->getMockRequestFactory( $requests );
		$titleFactory = $this->getMockTitleFactory();

		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry, $searchStrategy,
			$newcomerTasksUserOptionsLookup, $linkBatchFactory, $statusFormatter,
			$this->getMockTitleParser(), $requestFactory, $titleFactory,
			'https://example.com', $taskTypes, $topics, new NullLogger() );

		$taskSet = $suggester->suggest( $user, $taskSetFilters, $limit );
		if ( $expectedTaskSet instanceof StatusValue ) {
			$this->assertInstanceOf( StatusValue::class, $taskSet );
			$this->assertStatusMessagesExactly( $expectedTaskSet, $taskSet );
		} else {
			$this->assertInstanceOf( TaskSet::class, $taskSet );
			$this->assertSame( $expectedTaskSet->getOffset(), $taskSet->getOffset() );
			$this->assertSame( $expectedTaskSet->getTotalCount(), $taskSet->getTotalCount() );
			$this->assertSameSize( $expectedTaskSet, $taskSet );
			// Responses are shuffled due to T242057 so we need order-insensitive comparison.
			$expectedTaskData = $this->taskSetToArray( $expectedTaskSet );
			$actualTaskData = $this->taskSetToArray( $taskSet );
			$this->assertArrayEquals( $expectedTaskData, $actualTaskData, false, false );
		}
	}

	/**
	 * One query per task type, and an article can carry the templates of several task types.
	 * The duplicates must not use up the limit while distinct articles are still available.
	 */
	public function testSuggestFillsTheLimitWhenQueriesFindTheSameArticles() {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( [ 'copyedit' => [ 'Copy-1' ], 'link' => [ 'Link-1' ] ] );

		// Both queries find the same fifteen articles, so half of the thirty results are
		// duplicates of the other half.
		$articles = array_map(
			static fn ( int $i ) => [ 'ns' => 0, 'title' => "Article-$i" ],
			range( 1, SearchTaskSuggester::DEFAULT_LIMIT )
		);
		$requests = [];
		foreach ( [ 'Copy-1', 'Link-1' ] as $template ) {
			$requests[] = [
				'params' => [ 'srsearch' => 'hastemplate:"' . $template . '"' ],
				'response' => [
					'query' => [
						'search' => $articles,
						'searchinfo' => [ 'totalhits' => 1000 ],
					],
				],
			];
		}

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry,
			$this->getMockSearchStrategy( $taskTypeHandlerRegistry ),
			$this->getNewcomerTasksUserOptionsLookup(), $this->getMockLinkBatchFactory(),
			$this->createNoOpMock( StatusFormatter::class ), $this->getMockTitleParser(),
			$this->getMockRequestFactory( $requests ), $this->getMockTitleFactory(),
			'https://example.com', $taskTypes, [], new NullLogger() );

		$taskSet = $suggester->suggest( $user, new TaskSetFilters( [ 'copyedit', 'link' ] ) );

		$this->assertInstanceOf( TaskSet::class, $taskSet );
		$this->assertCount( SearchTaskSuggester::DEFAULT_LIMIT, $taskSet );
	}

	public function testSuggestWithInterests() {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( [ 'copyedit' => [ 'Copy-1' ] ] );

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$searchStrategy = $this->getMockSearchStrategy( $taskTypeHandlerRegistry );
		$requestFactory = $this->getMockRequestFactory( [
			[
				'params' => [
					'srsearch' => 'hastemplate:"Copy-1" morelikethis:"Albert_Einstein"',
					'srsort' => 'relevance',
				],
				'response' => [
					'query' => [
						'search' => [
							[ 'ns' => 0, 'title' => 'Foo' ],
						],
						'searchinfo' => [ 'totalhits' => 10 ],
					],
				],
			],
			[
				'params' => [
					'srsearch' => 'hastemplate:"Copy-1" morelikethis:"Coffee"',
					'srsort' => 'relevance',
				],
				'response' => [
					'query' => [
						'search' => [
							[ 'ns' => 0, 'title' => 'Bar' ],
						],
						'searchinfo' => [ 'totalhits' => 5 ],
					],
				],
			],
		] );

		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry, $searchStrategy,
			$this->getNewcomerTasksUserOptionsLookup(), $this->getMockLinkBatchFactory(),
			$this->createNoOpMock( StatusFormatter::class ), $this->getMockTitleParser(),
			$requestFactory, $this->getMockTitleFactory(),
			'https://example.com', $taskTypes, [], new NullLogger() );

		$taskSetFilters = new TaskSetFilters( [ 'copyedit' ], [], null,
			[ 'Albert Einstein', 'Coffee' ] );
		$taskSet = $suggester->suggest( $user, $taskSetFilters );

		$this->assertInstanceOf( TaskSet::class, $taskSet );
		$this->assertTrue( $taskSet->filtersEqual( $taskSetFilters ) );
		// The count is the size of the deduplicated set, not the sum of the hit counts.
		$this->assertSame( 2, $taskSet->getTotalCount() );
		// Every task is tagged with the interest that produced it.
		$interestsByTitle = [];
		foreach ( $taskSet as $task ) {
			$topics = $task->getTopics();
			$this->assertCount( 1, $topics );
			$this->assertInstanceOf( InterestBasedTopic::class, $topics[0] );
			$interestsByTitle[$task->getTitle()->getDBkey()] = $topics[0]->getId();
		}
		$this->assertSame( [
			'Foo' => 'Albert Einstein',
			'Bar' => 'Coffee',
		], $interestsByTitle );
	}

	public function testSuggestWithInterestsBalancesThePoolAcrossQueries() {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( [ 'copyedit' => [ 'Copy-1' ], 'link' => [ 'Link-1' ] ] );
		$interests = array_map( static fn ( int $i ) => "Interest $i", range( 1, 10 ) );

		// Ten interests times two task types is twenty queries for a pool of fifty, so each
		// query asks for its share of the pool plus slack, and each returns that many
		// distinct articles.
		$expectedQueryLimit = 5;
		$requests = [];
		foreach ( [ 'Copy-1', 'Link-1' ] as $template ) {
			foreach ( $interests as $interest ) {
				$requests[] = [
					'params' => [
						'srsearch' => 'hastemplate:"' . $template . '" morelikethis:"'
							. strtr( $interest, ' ', '_' ) . '"',
						'srlimit' => (string)$expectedQueryLimit,
					],
					'response' => [
						'query' => [
							'search' => array_map(
								static fn ( int $i ) => [ 'ns' => 0, 'title' => "$template-$interest-$i" ],
								range( 1, $expectedQueryLimit )
							),
							'searchinfo' => [ 'totalhits' => 1000 ],
						],
					],
				];
			}
		}

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry,
			$this->getMockSearchStrategy( $taskTypeHandlerRegistry ),
			$this->getNewcomerTasksUserOptionsLookup(), $this->getMockLinkBatchFactory(),
			$this->createNoOpMock( StatusFormatter::class ), $this->getMockTitleParser(),
			$this->getMockRequestFactory( $requests ), $this->getMockTitleFactory(),
			'https://example.com', $taskTypes, [], new NullLogger() );

		$taskSet = $suggester->suggest( $user,
			new TaskSetFilters( [ 'copyedit', 'link' ], [], null, $interests ),
			self::DEFAULT_INTEREST_TASK_POOL_SIZE );

		$this->assertInstanceOf( TaskSet::class, $taskSet );
		$this->assertCount( self::DEFAULT_INTEREST_TASK_POOL_SIZE, $taskSet );
		// Every interest reaches the pool, because the queries are read in turn.
		$interestsInPool = [];
		foreach ( $taskSet as $task ) {
			$interestsInPool[$task->getTopics()[0]->getId()] = true;
		}
		$this->assertSame( $interests, array_keys( $interestsInPool ) );
	}

	/**
	 * The same article is often similar to several interests. The pool must still reach its
	 * target size when enough distinct articles match.
	 */
	public function testSuggestWithInterestsFillsThePoolWhenInterestsOverlap() {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( [ 'copyedit' => [ 'Copy-1' ], 'link' => [ 'Link-1' ] ] );
		$interests = array_map( static fn ( int $i ) => "Interest $i", range( 1, 10 ) );

		// Interests come in pairs which find the same articles, so half of the results are
		// duplicates. Five distinct groups times five results times two task types is fifty
		// distinct articles, exactly the target pool size.
		$queryLimit = 5;
		$requests = [];
		foreach ( [ 'Copy-1', 'Link-1' ] as $template ) {
			foreach ( $interests as $index => $interest ) {
				$group = intdiv( $index, 2 );
				$requests[] = [
					'params' => [
						'srsearch' => 'hastemplate:"' . $template . '" morelikethis:"'
							. strtr( $interest, ' ', '_' ) . '"',
						'srlimit' => (string)$queryLimit,
					],
					'response' => [
						'query' => [
							'search' => array_map(
								static fn ( int $i ) => [ 'ns' => 0, 'title' => "$template-$group-$i" ],
								range( 1, $queryLimit )
							),
							'searchinfo' => [ 'totalhits' => 1000 ],
						],
					],
				];
			}
		}

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry,
			$this->getMockSearchStrategy( $taskTypeHandlerRegistry ),
			$this->getNewcomerTasksUserOptionsLookup(), $this->getMockLinkBatchFactory(),
			$this->createNoOpMock( StatusFormatter::class ), $this->getMockTitleParser(),
			$this->getMockRequestFactory( $requests ), $this->getMockTitleFactory(),
			'https://example.com', $taskTypes, [], new NullLogger() );

		$taskSet = $suggester->suggest( $user,
			new TaskSetFilters( [ 'copyedit', 'link' ], [], null, $interests ),
			self::DEFAULT_INTEREST_TASK_POOL_SIZE );

		$this->assertInstanceOf( TaskSet::class, $taskSet );
		$this->assertCount( self::DEFAULT_INTEREST_TASK_POOL_SIZE, $taskSet );
	}

	public function testSuggestWithInterestsSkipsInvalidTitles() {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( [ 'copyedit' => [ 'Copy-1' ] ] );

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$searchStrategy = $this->getMockSearchStrategy( $taskTypeHandlerRegistry );
		// The request factory mock asserts that exactly one request is made: neither
		// the malformed interest nor the non-main-namespace interest may become
		// a search query.
		$requestFactory = $this->getMockRequestFactory( [
			[
				'params' => [
					'srsearch' => 'hastemplate:"Copy-1" morelikethis:"Coffee"',
					'srsort' => 'relevance',
				],
				'response' => [
					'query' => [
						'search' => [
							[ 'ns' => 0, 'title' => 'Bar' ],
						],
						'searchinfo' => [ 'totalhits' => 5 ],
					],
				],
			],
		] );

		$logger = new TestLogger( true );
		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry, $searchStrategy,
			$this->getNewcomerTasksUserOptionsLookup(), $this->getMockLinkBatchFactory(),
			$this->createNoOpMock( StatusFormatter::class ), $this->getMockTitleParser(),
			$requestFactory, $this->getMockTitleFactory(),
			'https://example.com', $taskTypes, [], $logger );

		$taskSet = $suggester->suggest( $user,
			new TaskSetFilters( [ 'copyedit' ], [], null, [ '<bad>', 'Talk:Baz', 'Coffee' ] ) );

		$this->assertInstanceOf( TaskSet::class, $taskSet );
		$this->assertCount( 1, $taskSet );
		$task = iterator_to_array( $taskSet )[0];
		$this->assertSame( 'Coffee', $task->getTopics()[0]->getId() );
		$this->assertSame( [
			[ LogLevel::WARNING, 'Skipping malformed interest title: {interest}' ],
			[ LogLevel::WARNING, 'Skipping interest that is not a plain main-namespace title: {interest}' ],
		], $logger->getBuffer() );
	}

	public function testSuggestWithInterestsCountsDeduplicatedTasks() {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( [ 'copyedit' => [ 'Copy-1' ] ] );

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$searchStrategy = $this->getMockSearchStrategy( $taskTypeHandlerRegistry );
		// Both interests find the same article.
		$requestFactory = $this->getMockRequestFactory( [
			[
				'params' => [ 'srsearch' => 'hastemplate:"Copy-1" morelikethis:"Albert_Einstein"' ],
				'response' => [
					'query' => [
						'search' => [ [ 'ns' => 0, 'title' => 'Foo' ] ],
						'searchinfo' => [ 'totalhits' => 10 ],
					],
				],
			],
			[
				'params' => [ 'srsearch' => 'hastemplate:"Copy-1" morelikethis:"Coffee"' ],
				'response' => [
					'query' => [
						'search' => [ [ 'ns' => 0, 'title' => 'Foo' ] ],
						'searchinfo' => [ 'totalhits' => 5 ],
					],
				],
			],
		] );

		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry, $searchStrategy,
			$this->getNewcomerTasksUserOptionsLookup(), $this->getMockLinkBatchFactory(),
			$this->createNoOpMock( StatusFormatter::class ), $this->getMockTitleParser(),
			$requestFactory, $this->getMockTitleFactory(),
			'https://example.com', $taskTypes, [], new NullLogger() );

		$taskSet = $suggester->suggest( $user,
			new TaskSetFilters( [ 'copyedit' ], [], null, [ 'Albert Einstein', 'Coffee' ] ) );

		$this->assertInstanceOf( TaskSet::class, $taskSet );
		$this->assertCount( 1, $taskSet );
		$this->assertSame( 1, $taskSet->getTotalCount() );
	}

	public static function provideSuggest() {
		$makeTask = static function ( TaskType $taskType, string $titleText, array $topics = [] ) {
			$task = new Task( $taskType, new TitleValue( NS_MAIN, $titleText ) );
			$task->setTopics( array_map( static fn ( string $id ) => new Topic( $id ), array_keys( $topics ) ) );
			return $task;
		};

		$copyedit = new TaskType( 'copyedit', TaskType::DIFFICULTY_EASY );
		$link = new TaskType( 'link', TaskType::DIFFICULTY_EASY );
		return [
			'success' => [
				// all configured task types on the server (see getTaskTypes() for format)
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ] ],
				// all configured topics on the server (topic => ores topics)
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				// expectations + response for each request the suggester should make
				'requests' => [
					[
						// a list of asserted query parameters (null means asserted to be not present)
						'params' => [
							'action' => 'query',
							'list' => 'search',
							'srsearch' => 'hastemplate:"Copy-1|Copy-2"',
							'srnamespace' => '0',
						],
						// JSON data (in PHP form) or a StatusValue with errors
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Foo' ],
									[ 'ns' => 0, 'title' => 'Bar' ],
								],
								'searchinfo' => [
									'totalhits' => 100,
								],
							],
						],
					],
				],
				// parameters passed to the suggest() call
				'taskSetFilters' => new TaskSetFilters(),
				'limit' => null,
				// expected return value from suggest()
				'expectedTaskSet' => new TaskSet( [
					$makeTask( $copyedit, 'Foo' ),
					$makeTask( $copyedit, 'Bar' ),
				], 100, 0, new TaskSetFilters() ),
			],
			'multiple queries' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ], 'link' => [ 'Link-1' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [
							'srsearch' => 'hastemplate:"Copy-1|Copy-2"',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Foo' ],
									[ 'ns' => 0, 'title' => 'Bar' ],
									[ 'ns' => 0, 'title' => 'Baz' ],
									[ 'ns' => 0, 'title' => 'Boom' ],
								],
								'searchinfo' => [
									'totalhits' => 100,
								],
							],
						],
					],
					[
						'params' => [
							'srsearch' => 'hastemplate:"Link-1"',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Bang' ],
								],
								'searchinfo' => [
									'totalhits' => 50,
								],
							],
						],
					],
				],
				'taskSetFilters' => new TaskSetFilters(),
				'limit' => null,
				'expectedTaskSet' => new TaskSet( [
					$makeTask( $copyedit, 'Foo' ),
					$makeTask( $link, 'Bang' ),
					$makeTask( $copyedit, 'Bar' ),
					$makeTask( $copyedit, 'Baz' ),
					$makeTask( $copyedit, 'Boom' ),
				], 150, 0, new TaskSetFilters() ),
			],
			'limit' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ], 'link' => [ 'Link-1' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [
							'srlimit' => '2',
							'srsearch' => 'hastemplate:"Copy-1|Copy-2"',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Foo' ],
									[ 'ns' => 0, 'title' => 'Bar' ],
								],
								'searchinfo' => [
									'totalhits' => 100,
								],
							],
						],
					],
					[
						'params' => [
							'srlimit' => '2',
							'srsearch' => 'hastemplate:"Link-1"',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Baz' ],
									[ 'ns' => 0, 'title' => 'Boom' ],
								],
								'searchinfo' => [
									'totalhits' => 50,
								],
							],
						],
					],
				],
				'taskSetFilters' => new TaskSetFilters(),
				'limit' => 2,
				'expectedTaskSet' => new TaskSet( [
					$makeTask( $copyedit, 'Foo' ),
					$makeTask( $link, 'Baz' ),
				], 150, 0, new TaskSetFilters() ),
			],
			'task type filter' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ], 'link' => [ 'Link-1' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [
							'srsearch' => 'hastemplate:"Copy-1|Copy-2"',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Foo' ],
								],
								'searchinfo' => [
									'totalhits' => 100,
								],
							],
						],
					],
				],
				'taskSetFilters' => new TaskSetFilters( [ 'copyedit' ], [] ),
				'limit' => null,
				'expectedTaskSet' => new TaskSet( [
					$makeTask( $copyedit, 'Foo' ),
				], 100, 0, new TaskSetFilters() ),
			],
			'topic filter' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ], 'link' => [ 'Link-1' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [
							'srsearch' => 'hastemplate:"Copy-1|Copy-2" articletopic:visual-arts|stem',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Foo' ],
									[ 'ns' => 0, 'title' => 'Bar' ],
								],
								'searchinfo' => [
									'totalhits' => 100,
								],
							],
						],
					],
					[
						'params' => [
							'srsearch' => 'hastemplate:"Link-1" articletopic:visual-arts|stem',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'Baz' ],
									[ 'ns' => 0, 'title' => 'Boom' ],
								],
								'searchinfo' => [
									'totalhits' => 50,
								],
							],
						],
					],
				],
				'taskSetFilters' => new TaskSetFilters( [], [ 'art', 'science' ] ),
				'limit' => null,
				'expectedTaskSet' => new TaskSet( [
					// scores are faked for now, so they are just ( 100 / position in response )
					$makeTask( $copyedit, 'Foo', [ 'art' => 100 ] ),
					$makeTask( $copyedit, 'Bar', [ 'science' => 100 ] ),
					$makeTask( $link, 'Baz', [ 'art' => 100 ] ),
					$makeTask( $link, 'Boom', [ 'art' => 50 ] ),
				], 150, 0, new TaskSetFilters() ),
			],
			'dedupe' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1' ], 'link' => [ 'Link-1' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [
							'srsearch' => 'hastemplate:"Copy-1" articletopic:visual-arts|stem',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'T1' ],
									[ 'ns' => 0, 'title' => 'T2' ],
									[ 'ns' => 0, 'title' => 'T3' ],
									[ 'ns' => 0, 'title' => 'T4' ],
								],
								'searchinfo' => [
									'totalhits' => 50,
								],
							],
						],
					],
					[
						'params' => [
							'srsearch' => 'hastemplate:"Link-1" articletopic:visual-arts|stem',
						],
						'response' => [
							'query' => [
								'search' => [
									[ 'ns' => 0, 'title' => 'T1' ],
									[ 'ns' => 0, 'title' => 'T2' ],
									[ 'ns' => 0, 'title' => 'T4' ],
									[ 'ns' => 0, 'title' => 'T5' ],
									[ 'ns' => 0, 'title' => 'T6' ],
								],
								'searchinfo' => [
									'totalhits' => 50,
								],
							],
						],
					],
				],
				'taskSetFilters' => new TaskSetFilters( [], [ 'art', 'science' ] ),
				'limit' => null,
				'expectedTaskSet' => new TaskSet( [
					$makeTask( $copyedit, 'T1', [ 'art' ] ),
					$makeTask( $copyedit, 'T2', [ 'art' ] ),
					$makeTask( $copyedit, 'T3', [ 'art' ] ),
					$makeTask( $copyedit, 'T4', [ 'science' ] ),
					$makeTask( $link, 'T5', [ 'art' ] ),
					$makeTask( $link, 'T6', [ 'science' ] ),
				], 100, 0, new TaskSetFilters() ),
			],
			'http error' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [],
						'response' => StatusValue::newFatal( 'foo' ),
					],
				],
				'taskSetFilters' => new TaskSetFilters(),
				'limit' => null,
				'expectedTaskSet' => StatusValue::newFatal( 'foo' ),
			],
			'api error' => [
				'taskTypes' => [ 'copyedit' => [ 'Copy-1', 'Copy-2' ] ],
				'topics' => [ 'art' => [ 'visual-arts' ], 'science' => [ 'stem' ] ],
				'requests' => [
					[
						'params' => [],
						'response' => [
							'errors' => [
								[ 'text' => 'foo', 'code' => 'bar' ],
							],
						],
					],
				],
				'taskSetFilters' => new TaskSetFilters(),
				'limit' => null,
				'expectedTaskSet' => StatusValue::newFatal( new ApiRawMessage( 'foo', 'bar' ) ),
			],
		];
	}

	/**
	 * @dataProvider provideFilter
	 * @param array[] $taskTypes All configured task types on the server. See getTaskTypes().
	 * @param array[] $topics All configured topics on the server. See getTopics().
	 * @param TaskSet $taskSet
	 * @param array $pageIds Page IDs returned by the LinkBatch
	 * @param array $requests [ [ 'params' => [...], 'response' => ... ], ... ] where params is
	 *   a list of asserted query parameters (null means asserted to be not present), response is
	 *   JSON data (in PHP form) or a StatusValue with errors
	 * @param TaskSet|StatusValue $expectedTaskSet
	 */
	public function testFilter(
		array $taskTypes,
		array $topics,
		TaskSet $taskSet,
		array $pageIds,
		array $requests,
		$expectedTaskSet
	) {
		$user = new UserIdentityValue( 1, 'Foo' );
		$taskTypes = self::getTaskTypes( $taskTypes );
		$topics = self::getTopics( $topics );

		$taskTypeHandlerRegistry = $this->getMockTaskTypeHandlerRegistry();
		$searchStrategy = $this->getMockSearchStrategy( $taskTypeHandlerRegistry );
		$newcomerTasksUserOptionsLookup = $this->getNewcomerTasksUserOptionsLookup();
		$linkBatchFactory = $this->getMockLinkBatchFactory( $pageIds );
		$requestFactory = $this->getMockRequestFactory( $requests );
		$titleFactory = $this->getMockTitleFactory();
		$statusFormatter = $this->createMock( StatusFormatter::class );

		$suggester = new RemoteSearchTaskSuggester( $taskTypeHandlerRegistry, $searchStrategy,
			$newcomerTasksUserOptionsLookup, $linkBatchFactory, $statusFormatter,
			$this->getMockTitleParser(), $requestFactory, $titleFactory,
			'https://example.com', $taskTypes, $topics, new NullLogger() );

		$filteredTaskSet = $suggester->filter( $user, $taskSet );
		if ( $expectedTaskSet instanceof StatusValue ) {
			$this->assertInstanceOf( StatusValue::class, $filteredTaskSet );
			$this->assertStatusMessagesExactly( $expectedTaskSet, $filteredTaskSet );
		} else {
			$this->assertInstanceOf( TaskSet::class, $filteredTaskSet );
			$this->assertSame( $expectedTaskSet->getOffset(), $filteredTaskSet->getOffset() );
			$this->assertSame( $expectedTaskSet->getTotalCount(), $filteredTaskSet->getTotalCount() );
			$this->assertSameSize( $expectedTaskSet, $filteredTaskSet );
			for ( $i = 0; $i < count( $expectedTaskSet ); $i++ ) {
				$expectedTask = $expectedTaskSet[$i];
				$filteredTask = $filteredTaskSet[$i];
				$this->assertEquals( $expectedTask->getTaskType(), $filteredTask->getTaskType() );
				$this->assertSame( $expectedTask->getTitle()->getNamespace(),
					$filteredTask->getTitle()->getNamespace() );
				$this->assertSame( $expectedTask->getTitle()->getDBkey(),
					$filteredTask->getTitle()->getDBkey() );
				$this->assertEquals( $expectedTask->getTopics(), $filteredTask->getTopics() );
			}
		}
	}

	public static function provideFilter() {
		return [
			'found' => [
				'taskTypes' => [ 'type1' => [ 'MaintTempl' ] ],
				'topics' => [],
				'taskSet' => new TaskSet( [
					self::getTask( [ 'type1' => [ 'MaintTempl' ] ], 'Page1' ),
				], 100, 0, new TaskSetFilters( [ 'type1' ], [] ) ),
				'pageIds' => [ 1 ],
				'requests' => [ [
					'params' => [
						'srsearch' => 'hastemplate:"MaintTempl" pageid:1',
					],
					'response' => [
						'query' => [
							'search' => [
								[ 'ns' => 0, 'title' => 'Page1' ],
							],
							'searchinfo' => [
								'totalhits' => 10,
							],
						],
					],
				] ],
				'expectedTaskSet' => new TaskSet( [
					self::getTask( [ 'type1' => [ 'MaintTempl' ] ], 'Page1' ),
				], 100, 0, new TaskSetFilters( [ 'type1' ], [] ) ),
			],
			'not found' => [
				'taskTypes' => [ 'type1' => [ 'MaintTempl' ] ],
				'topics' => [],
				'taskSet' => new TaskSet( [
					self::getTask( [ 'type1' => [ 'MaintTempl' ] ], 'Page1' ),
				], 100, 0, new TaskSetFilters( [ 'type1' ], [] ) ),
				'pageIds' => [ 1 ],
				'requests' => [ [
					'params' => [
						'srsearch' => 'hastemplate:"MaintTempl" pageid:1',
					],
					'response' => [
						'query' => [
							'search' => [],
							'searchinfo' => [
								'totalhits' => 10,
							],
						],
					],
				] ],
				'expectedTaskSet' => new TaskSet( [], 99, 0,
					new TaskSetFilters( [ 'type1' ], [] ) ),
			],
			'topic' => [
				'taskTypes' => [ 'type1' => [ 'MaintTempl' ] ],
				'topics' => [ 'topic1' => [ 'foo' ] ],
				'taskSet' => new TaskSet( [
					self::getTask( [ 'type1' => [ 'MaintTempl' ] ], 'Page1',
						[ 'topic1' => [ 'foo' ] ], [ 'topic1' => 0.8 ] ),
				], 100, 0, new TaskSetFilters( [ 'type1' ], [ 'topic1' ] ) ),
				'pageIds' => [ 1 ],
				'requests' => [ [
					'params' => [
						'srsearch' => 'hastemplate:"MaintTempl" pageid:1',
					],
					'response' => [
						'query' => [
							'search' => [
								[ 'ns' => 0, 'title' => 'Page1' ],
							],
							'searchinfo' => [
								'totalhits' => 10,
							],
						],
					],
				] ],
				'expectedTaskSet' => new TaskSet( [
					self::getTask( [ 'type1' => [ 'MaintTempl' ] ], 'Page1',
						[ 'topic1' => [ 'foo' ] ], [ 'topic1' => 0.8 ] ),
				], 100, 0, new TaskSetFilters( [ 'type1' ], [] ) ),
			],
			'error' => [
				'taskTypes' => [ 'type1' => [ 'MaintTempl' ] ],
				'topics' => [],
				'taskSet' => new TaskSet( [
					self::getTask( [ 'type1' => [ 'MaintTempl' ] ], 'Page1' ),
				], 100, 0, new TaskSetFilters( [ 'type1' ], [] ) ),
				'pageIds' => [ 1 ],
				'requests' => [ [
					'params' => [],
					'response' => [
						'errors' => [
							[ 'text' => 'foo', 'code' => 'bar' ],
						],
					],
				] ],
				'expectedTaskSet' => StatusValue::newFatal( new ApiRawMessage( 'foo', 'bar' ) ),
			],
		];
	}

	/**
	 * @param array[] $taskTypeSpec Task type of the task. See getTaskTypes(); should have a single type.
	 * @param string $title Task page title (assumed to be in the mainspace).
	 * @param array[] $topicSpec Topics of the task. See getTopics().
	 * @return Task
	 */
	private static function getTask( $taskTypeSpec, $title, $topicSpec = [] ) {
		$taskTypes = self::getTaskTypes( $taskTypeSpec );
		$topics = self::getTopics( $topicSpec );
		$task = new Task( $taskTypes[0], new TitleValue( NS_MAIN, $title ) );
		$task->setTopics( $topics );
		return $task;
	}

	/**
	 * @return TaskTypeHandlerRegistry|MockObject
	 */
	private function getMockTaskTypeHandlerRegistry() {
		$registry = $this->createNoOpMock( TaskTypeHandlerRegistry::class, [ 'getByTaskType' ] );
		$registry->method( 'getByTaskType' )->willReturn(
			new TemplateBasedTaskTypeHandler(
				$this->createMock( ConfigurationValidator::class ),
				$this->createMock( TemplateBasedTaskSubmissionHandler::class ),
				$this->createNoOpMock( TitleParser::class )
			)
		);
		return $registry;
	}

	/**
	 * @param array $requests [ [ 'params' => [...], 'response' => ... ], ... ] where params is
	 *   a list of asserted query parameters (null means asserted to be not present), response is
	 *   JSON data (in PHP form) or a StatusValue with errors
	 * @return HttpRequestFactory|MockObject
	 */
	protected function getMockRequestFactory( array $requests ) {
		$requestFactory = $this->createNoOpMock( HttpRequestFactory::class,
			[ 'create', 'getUserAgent' ] );
		$requestFactory->method( 'getUserAgent' )->willReturn( 'Foo' );

		$numRequests = count( $requests );
		$numErrors = count( array_filter( $requests, static function ( $request ) {
			return $request['response'] instanceof StatusValue;
		} ) );
		$expectation = $numErrors ? $this->atMost( $numRequests - $numErrors + 1 )
			: $this->exactly( $numRequests );
		$requestFactory->expects( $expectation )
			->method( 'create' )
			->willReturnCallback( function ( $url ) use ( &$requests ) {
				$actualParams = wfCgiToArray( parse_url( $url )['query'] );
				$request = array_shift( $requests );
				foreach ( $request['params'] as $key => $expectedValue ) {
					if ( $expectedValue === null ) {
						$this->assertArrayNotHasKey( $key, $actualParams,
							"found URL parameter that should not have been present: $key "
							. "(with value >>$actualParams[$key]<<)" );
					} else {
						$this->assertArrayHasKey( $key, $actualParams, "expected URL parameter missing: $key" );
						$this->assertSame( $expectedValue, $actualParams[$key],
							"wrong URL parameter value for parameter $key: "
							. "expected >>$expectedValue<<, found >>$actualParams[$key]<<" );
					}
				}

				if ( $request['response'] instanceof StatusValue ) {
					$status = Status::wrap( $request['response'] );
					$response = '';
				} else {
					$status = StatusValue::newGood();
					$response = json_encode( $request['response'] );
				}

				$request = $this->createNoOpMock( MWHttpRequest::class, [ 'execute', 'getContent' ] );
				$request->method( 'execute' )->willReturn( $status );
				$request->method( 'getContent' )->willReturn( $response );
				return $request;
			} );
		return $requestFactory;
	}

	/**
	 * @return TitleFactory|MockObject
	 */
	protected function getMockTitleFactory() {
		$titleFactory = $this->createNoOpMock( TitleFactory::class, [ 'newFromText' ] );
		$titleFactory->method( 'newFromText' )->willReturnCallback( function ( $dbKey, $ns ) {
			$title = $this->createNoOpMock( Title::class, [ 'getNamespace', 'getDBkey' ] );
			$title->method( 'getNamespace' )->willReturn( $ns );
			$title->method( 'getDBkey' )->willReturn( $dbKey );
			return $title;
		} );
		return $titleFactory;
	}

	/**
	 * A parser which handles main-namespace and talk-namespace titles and
	 * throws for titles that start with '<'.
	 * @return TitleParser|MockObject
	 */
	private function getMockTitleParser() {
		// The real constructor calls wfMessage(), which needs services.
		$malformedTitleException = $this->createMock( MalformedTitleException::class );
		$titleParser = $this->createNoOpMock( TitleParser::class, [ 'parseTitle' ] );
		$titleParser->method( 'parseTitle' )->willReturnCallback(
			static function ( $text ) use ( $malformedTitleException ) {
				if ( str_starts_with( $text, '<' ) ) {
					throw $malformedTitleException;
				}
				$namespace = NS_MAIN;
				if ( str_starts_with( $text, 'Talk:' ) ) {
					$namespace = NS_TALK;
					$text = substr( $text, strlen( 'Talk:' ) );
				}
				return new TitleValue( $namespace, strtr( $text, ' ', '_' ) );
			}
		);
		return $titleParser;
	}

	/**
	 * @param TaskTypeHandlerRegistry $taskTypeHandlerRegistry
	 * @return SearchStrategy|MockObject
	 */
	private function getMockSearchStrategy(
		TaskTypeHandlerRegistry $taskTypeHandlerRegistry
	) {
		$searchStrategy = $this->getMockBuilder( SearchStrategy::class )
			->setConstructorArgs( [ $taskTypeHandlerRegistry ] )
			->onlyMethods( [ 'shuffleQueryOrder' ] )
			->getMock();
		$searchStrategy->method( 'shuffleQueryOrder' )
			->willReturnArgument( 0 );
		return $searchStrategy;
	}

	/**
	 * @return NewcomerTasksUserOptionsLookup|MockObject
	 */
	private function getNewcomerTasksUserOptionsLookup() {
		$lookup = $this->createNoOpMock( NewcomerTasksUserOptionsLookup::class, [ 'filterTaskTypes' ] );
		$lookup->method( 'filterTaskTypes' )->willReturnArgument( 0 );
		return $lookup;
	}

	/**
	 * @param array $pageIds Page IDs to return from LinkBatch::execute()
	 * @return LinkBatchFactory|MockObject
	 */
	private function getMockLinkBatchFactory( array $pageIds = [] ) {
		$linkBatch = $this->createNoOpMock( LinkBatch::class, [ 'setCaller', 'execute' ] );
		$linkBatch->method( 'execute' )->willReturn( array_combine( $pageIds, $pageIds ) );

		$factory = $this->createNoOpMock( LinkBatchFactory::class, [ 'newLinkBatch' ] );
		$factory->method( 'newLinkBatch' )->willReturn( $linkBatch );
		return $factory;
	}

	/**
	 * @param array[] $spec [ task type id => [ title, ... ], ... ]
	 * @return TemplateBasedTaskType[]
	 */
	private static function getTaskTypes( array $spec ) {
		$taskTypes = [];
		foreach ( $spec as $topicId => $titleNames ) {
			$titleValues = [];
			foreach ( $titleNames as $titleName ) {
				$titleValues[] = new TitleValue( NS_TEMPLATE, $titleName );
			}
			$taskTypes[] = new TemplateBasedTaskType( $topicId, TaskType::DIFFICULTY_EASY, [],
				$titleValues, [] );
		}
		return $taskTypes;
	}

	/**
	 * @param array[] $spec [ topic id => [ ores topic id, ... ], ... ]
	 * @return OresBasedTopic[]
	 */
	private static function getTopics( array $spec ) {
		$topics = [];
		foreach ( $spec as $topicId => $oresTopics ) {
			$topics[] = new OresBasedTopic( $topicId, null, $oresTopics );
		}
		return $topics;
	}

	private function taskSetToArray( TaskSet $taskSet ) {
		return array_map( static function ( Task $task ) {
			$taskData = [
				'taskType' => $task->getTaskType()->getId(),
				'titleNs' => $task->getTitle()->getNamespace(),
				'titleDbkey' => $task->getTitle()->getDBkey(),
			];
			return $taskData;
		}, iterator_to_array( Util::getIteratorFromTraversable( $taskSet ) ) );
	}

}
