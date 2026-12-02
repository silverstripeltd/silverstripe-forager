<?php

namespace SilverStripe\Forager\Tests\Jobs;

use ReflectionProperty;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\DataObject\DataObjectFetcher;
use SilverStripe\Forager\Extensions\SearchServiceExtension;
use SilverStripe\Forager\Interfaces\IndexingInterface;
use SilverStripe\Forager\Jobs\ReindexJob;
use SilverStripe\Forager\Tests\Fake\CountingServiceFake;
use SilverStripe\Forager\Tests\Fake\DataObjectFake;
use SilverStripe\Forager\Tests\Fake\DataObjectFakeAlternate;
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
     * A class with no records does not end the job before the classes after it are sent
     */
    public function testJobSkipsClassWithNoRecords(): void
    {
        $config = $this->mockConfig(true);
        $config->set('use_sync_jobs', true);

        for ($i = 0; $i < 3; $i++) {
            DataObjectFake::create(['Title' => 'Dataobject ' . $i])->write();
        }

        $service = new CountingServiceFake();
        Injector::inst()->registerService($service, IndexingInterface::class);
        SearchServiceExtension::singleton()->setIndexService($service);

        $job = ReindexJob::create('index1', [DataObjectFakeAlternate::class, DataObjectFake::class]);
        $job->setConfiguration($config);
        $job->setup();

        while (!$job->jobFinished()) {
            $job->process();
        }

        $this->assertCount(3, $service->addedIdentifiers);
        $this->assertCount(1, $job->getFetchers());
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

}
