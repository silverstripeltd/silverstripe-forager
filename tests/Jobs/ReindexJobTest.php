<?php

namespace SilverStripe\Forager\Tests\Jobs;

use ReflectionProperty;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\DataObject\DataObjectFetchCreator;
use SilverStripe\Forager\DataObject\DataObjectFetcher;
use SilverStripe\Forager\Extensions\SearchServiceExtension;
use SilverStripe\Forager\Interfaces\IndexingInterface;
use SilverStripe\Forager\Jobs\ReindexJob;
use SilverStripe\Forager\Service\DocumentFetchCreatorRegistry;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\Forager\Tests\Fake\CountingServiceFake;
use SilverStripe\Forager\Tests\Fake\DataObjectFake;
use SilverStripe\Forager\Tests\Fake\DataObjectFakeAlternate;
use SilverStripe\Forager\Tests\Fake\DataObjectFetcherFake;
use SilverStripe\Forager\Tests\Fake\DataObjectSubclassFake;
use SilverStripe\Forager\Tests\Fake\DataObjectSubSubclassFake;
use SilverStripe\Forager\Tests\Fake\NonExcludingFetchCreatorFake;
use SilverStripe\Forager\Tests\Fake\OwnQueryFetchCreatorFake;
use SilverStripe\Forager\Tests\Fake\SubclassFetchCreatorFake;
use SilverStripe\Forager\Tests\SearchServiceTestTrait;
use SilverStripe\Security\Member;

class ReindexJobTest extends SapphireTest
{

    use SearchServiceTestTrait;

    protected $usesDatabase = true; // phpcs:ignore SlevomatCodingStandard.TypeHints

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
     * @var array
     */
    protected static $extra_dataobjects = [
        DataObjectFake::class,
        DataObjectFakeAlternate::class,
        DataObjectSubclassFake::class,
        DataObjectSubSubclassFake::class,
    ];

    public function testJob(): void
    {
        $config = $this->mockConfig(true);
        $config->set('use_sync_jobs', true);
        $this->loadDataObject(20);
        $this->loadDataObjectAlternate(10);

        $job = ReindexJob::create('index1', [DataObjectFake::class, DataObjectFakeAlternate::class]);
        $job->setConfiguration($config);

        $job->setup();
        $totalSteps = $job->getJobData()->totalSteps;
        // 20 DataObjectFake in batches of 75 = 1
        // 10 DataObjectFakeAlternate in batches of 5 = 2
        $this->assertEquals(3, $totalSteps);

        $fetchers = $job->getFetchers();

        // Quick sanity check to make sure we got both fetchers
        $this->assertCount(2, $fetchers);

        // We're expecting one fetcher for each class
        $expectedFetchers = [
            DataObjectFake::class => DataObjectFetcher::class,
            DataObjectFakeAlternate::class => DataObjectFetcher::class,
        ];

        $resultFetchers = [];

        foreach ($fetchers as $fetcher) {
            $reflectionProperty = new ReflectionProperty($fetcher, 'dataObjectClass');
            $reflectionProperty->setAccessible(true);

            $resultFetchers[$reflectionProperty->getValue($fetcher)] = $fetcher::class;
        }

        $this->assertEqualsCanonicalizing($expectedFetchers, $resultFetchers);
    }

    /**
     * A record is sent to the index once, whichever of its ancestors the index also configures
     */
    public function testJobSendsSubclassRecordsOnce(): void
    {
        $config = $this->mockConfigWithSubclasses();
        $this->writeRecords([
            DataObjectFake::class => 2,
            DataObjectSubclassFake::class => 2,
            DataObjectSubSubclassFake::class => 2,
        ]);
        $service = $this->mockCountingService();

        $job = $this->runJob(ReindexJob::create('index1'), $config);

        $this->assertCount(6, $service->addedIdentifiers);
        $this->assertSame([1], array_values(array_unique(array_count_values($service->addedIdentifiers))));

        // DataObjectFake is the only base class with records, and its fetcher also returns both subclasses
        $this->assertSame([DataObjectFake::class], $this->getFetcherClasses($job));
    }

    /**
     * A configured subclass with a lower batch size is fetched at that size, and left out of its parent's batches
     */
    public function testJobFetchesSubclassAtItsBatchSize(): void
    {
        $config = $this->mockConfigWithSubclasses(2);
        $this->writeRecords([
            DataObjectFake::class => 3,
            DataObjectSubclassFake::class => 3,
            DataObjectSubSubclassFake::class => 2,
        ]);
        $service = $this->mockCountingService();

        $job = $this->runJob(ReindexJob::create('index1'), $config);

        // DataObjectSubSubclassFake has no batch size of its own, so it is fetched with DataObjectSubclassFake
        $this->assertSame([DataObjectFake::class, DataObjectSubclassFake::class], $this->getFetcherClasses($job));
        $this->assertSame([DataObjectSubclassFake::class], $job->getFetcher(0)->getExcludedClasses());
        $this->assertSame(2, $job->getFetcher(1)->getBatchSize());

        // One send of 3 DataObjectFake records, then 5 subclass records in sends of 2, 2 and 1
        $this->assertSame(4, $service->addDocumentsCalls);
        $this->assertCount(8, $service->addedIdentifiers);
        $this->assertSame([1], array_values(array_unique(array_count_values($service->addedIdentifiers))));
    }

    /**
     * A job for one class also gives its configured subclasses with a lower batch size their own fetcher
     */
    public function testJobOnlyClassFetchesSubclassAtItsBatchSize(): void
    {
        $config = $this->mockConfigWithSubclasses(2);
        $this->writeRecords([DataObjectFake::class => 1, DataObjectSubclassFake::class => 1]);
        $this->mockCountingService();

        $job = ReindexJob::create('index1', [DataObjectFake::class]);
        $job->setConfiguration($config);
        $job->setup();

        $this->assertSame([DataObjectFake::class, DataObjectSubclassFake::class], $this->getFetcherClasses($job));
    }

    /**
     * A subclass with a lower batch size stays with a parent fetcher that cannot leave its records out
     */
    public function testJobKeepsSubclassWithParentThatCannotExclude(): void
    {
        $config = $this->mockConfigWithSubclasses(2);
        $this->writeRecords([DataObjectFake::class => 1, DataObjectSubclassFake::class => 3]);
        $service = $this->mockCountingService();

        $job = ReindexJob::create('index1');
        $job->setRegistry(new DocumentFetchCreatorRegistry(new NonExcludingFetchCreatorFake()));
        $this->runJob($job, $config);

        $this->assertCount(1, $job->getFetchers());
        $this->assertCount(4, $service->addedIdentifiers);
        $this->assertSame([1], array_values(array_unique(array_count_values($service->addedIdentifiers))));
    }

    /**
     * A subclass stays with a parent fetcher whose own fetch() query might not leave its records out
     */
    public function testJobKeepsSubclassWithParentThatOverridesFetch(): void
    {
        $config = $this->mockConfigWithSubclasses();
        $indexes = IndexConfiguration::config()->get('indexes');
        $indexes['index1']['includeClasses'][DataObjectFake::class]['batch_size'] = 2;
        $indexes['index1']['includeClasses'][DataObjectSubclassFake::class]['batch_size'] = 1;
        IndexConfiguration::config()->set('indexes', $indexes);

        // The subclass records come first in ID order, so the parent's pages would include them
        $this->writeRecords([DataObjectSubclassFake::class => 2, DataObjectFake::class => 4]);
        $service = $this->mockCountingService();

        $job = ReindexJob::create('index1');
        $job->setRegistry(new DocumentFetchCreatorRegistry(new OwnQueryFetchCreatorFake()));
        $this->runJob($job, $config);

        $this->assertSame([1], array_values(array_unique(array_count_values($service->addedIdentifiers))));
        $this->assertCount(6, array_unique($service->addedIdentifiers));
        $this->assertCount(1, $job->getFetchers());
    }

    /**
     * A subclass with no records gets no fetcher, so its parent's fetcher still returns records added later
     */
    public function testJobKeepsSubclassWithNoRecords(): void
    {
        $config = $this->mockConfigWithSubclasses(2);
        $this->writeRecords([DataObjectFake::class => 1]);
        $this->mockCountingService();

        $job = ReindexJob::create('index1');
        $job->setConfiguration($config);
        $job->setup();

        $this->assertSame([DataObjectFake::class], $this->getFetcherClasses($job));
        $this->assertSame([], $job->getFetcher(0)->getExcludedClasses());
    }

    /**
     * A batch size another index sets for a subclass applies to the subclass's records in this index's reindex
     */
    public function testJobFetchesSubclassAtBatchSizeFromAnotherIndex(): void
    {
        $config = $this->mockConfig(true);
        $indexes = IndexConfiguration::config()->get('indexes');
        $indexes['index2']['includeClasses'][DataObjectSubclassFake::class] = ['batch_size' => 2];
        IndexConfiguration::config()->set('indexes', $indexes);

        $this->writeRecords([DataObjectFake::class => 1, DataObjectSubclassFake::class => 1]);
        $this->mockCountingService();

        $job = ReindexJob::create('index1');
        $job->setConfiguration($config);
        $job->setup();

        $this->assertSame([DataObjectFake::class, DataObjectSubclassFake::class], $this->getFetcherClasses($job));
    }

    /**
     * A class given in a different case still finds the subclasses that need their own fetcher
     */
    public function testJobOnlyClassInDifferentCase(): void
    {
        $config = $this->mockConfigWithSubclasses(2);
        $this->writeRecords([DataObjectFake::class => 1, DataObjectSubclassFake::class => 1]);
        $this->mockCountingService();

        $job = ReindexJob::create('index1', [strtolower(DataObjectFake::class)]);
        $job->setConfiguration($config);
        $job->setup();

        $this->assertCount(2, $job->getFetchers());
        $this->assertSame([DataObjectSubclassFake::class], $job->getFetcher(0)->getExcludedClasses());
    }

    /**
     * A configured subclass that the registry gives a different fetcher keeps that fetcher
     */
    public function testJobUsesSubclassFetcher(): void
    {
        $config = $this->mockConfigWithSubclasses();
        $this->writeRecords([
            DataObjectFake::class => 1,
            DataObjectSubclassFake::class => 1,
            DataObjectSubSubclassFake::class => 1,
        ]);
        $service = $this->mockCountingService();

        $job = ReindexJob::create('index1');
        $job->setRegistry(
            new DocumentFetchCreatorRegistry(new SubclassFetchCreatorFake(), new DataObjectFetchCreator())
        );
        $this->runJob($job, $config);

        // The registry gives DataObjectSubSubclassFake a DataObjectFetcher, which differs from its parent's fetcher
        $this->assertSame(
            [DataObjectFake::class, DataObjectSubclassFake::class, DataObjectSubSubclassFake::class],
            $this->getFetcherClasses($job)
        );
        $this->assertInstanceOf(DataObjectFetcherFake::class, $job->getFetcher(1));
        $this->assertCount(3, $service->addedIdentifiers);
        $this->assertSame([1], array_values(array_unique(array_count_values($service->addedIdentifiers))));
    }

    /**
     * A class with no records does not end the job before the classes after it are sent
     */
    public function testJobSkipsClassWithNoRecords(): void
    {
        $config = $this->mockConfig(true);
        $this->writeRecords([DataObjectFake::class => 3]);
        $service = $this->mockCountingService();

        $job = $this->runJob(
            ReindexJob::create('index1', [DataObjectFakeAlternate::class, DataObjectFake::class]),
            $config
        );

        $this->assertCount(3, $service->addedIdentifiers);
        $this->assertSame([DataObjectFake::class], $this->getFetcherClasses($job));
    }

    /**
     * Classes given to the job that extend another class given to it get no fetcher of their own
     */
    public function testJobOnlyClassesWithParent(): void
    {
        $config = $this->mockConfigWithSubclasses();
        $this->writeRecords([DataObjectSubclassFake::class => 1]);
        $this->mockCountingService();

        $job = ReindexJob::create('index1', [DataObjectSubclassFake::class, DataObjectFake::class]);
        $job->setConfiguration($config);
        $job->setup();

        $this->assertSame([DataObjectFake::class], $this->getFetcherClasses($job));
    }

    public function testConstruct(): void
    {
        $this->mockConfig(true);

        $job = ReindexJob::create('index1');

        $this->assertEquals([], $job->getOnlyClasses());
        $this->assertEquals('index1', $job->getIndexSuffix());
    }

    public function testConstructOnlyClasses(): void
    {
        $this->mockConfig(true);

        $job = ReindexJob::create('index1', [DataObjectFake::class]);

        $this->assertEquals([DataObjectFake::class], $job->getOnlyClasses());
        $this->assertEquals('index1', $job->getIndexSuffix());

        $job = ReindexJob::create('index1', [Member::class]);

        $this->assertEquals([Member::class], $job->getOnlyClasses());
        $this->assertEquals('index1', $job->getIndexSuffix());
    }

    /**
     * @param array<string, int> $counts The number of records to write for each class
     */
    private function writeRecords(array $counts): void
    {
        foreach ($counts as $class => $count) {
            for ($i = 0; $i < $count; $i++) {
                $class::create(['Title' => $class . ' ' . $i])->write();
            }
        }
    }

    /**
     * Register a service that records the documents that the job sends after this call
     */
    private function mockCountingService(): CountingServiceFake
    {
        $service = new CountingServiceFake();
        Injector::inst()->registerService($service, IndexingInterface::class);
        SearchServiceExtension::singleton()->setIndexService($service);

        return $service;
    }

    private function runJob(ReindexJob $job, IndexConfiguration $config): ReindexJob
    {
        $config->set('use_sync_jobs', true);
        $job->setConfiguration($config);
        $job->setup();

        while (!$job->jobFinished()) {
            $job->process();
        }

        return $job;
    }

    /**
     * The class each of the job's fetchers fetches, in the order the job runs them
     *
     * @return string[]
     */
    private function getFetcherClasses(ReindexJob $job): array
    {
        return array_map(function (DataObjectFetcher $fetcher): string {
            return (new ReflectionProperty(DataObjectFetcher::class, 'dataObjectClass'))->getValue($fetcher);
        }, $job->getFetchers());
    }

}
